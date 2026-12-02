<?php
namespace JET_AI_Search\Tests;

use JET_AI_Search\Auto_Fetch;
use JET_AI_Search\Data;
use JET_AI_Search\Plugin;
use JET_AI_Search\Secret_Box;
use JET_AI_Search\Settings;
use JET_AI_Search\Vector_Index\Index_Interface;
use JET_AI_Search\Vector_Index\Registry;
use JET_AI_Search\Vector_Index\Switch_Job;
use PHPUnit\Framework\Assert as A;

/** Thrown by the test wp_die handler to end a dispatched admin request. An Error, so handlers that catch Exception let it through. */
class Ajax_Stop extends \Error {}

/**
 * Index decorator that records search() calls, used to prove when search() runs and with what vector.
 */
class Recording_Index implements Index_Interface {

	/** @var Index_Interface */
	private $inner;

	/** @var Api_002_Scenarios */
	private $scenario;

	/**
	 * @param Index_Interface   $inner
	 * @param Api_002_Scenarios $scenario Receives the recorded calls.
	 */
	public function __construct( $inner, $scenario ) {
		$this->inner    = $inner;
		$this->scenario = $scenario;
	}

	public function replace_post_fragments( $post_id, array $fragments ) { return $this->inner->replace_post_fragments( $post_id, $fragments ); }
	public function read_post_batch( $after_post_id, $limit ) { return $this->inner->read_post_batch( $after_post_id, $limit ); }
	public function delete_post( $post_id ) { return $this->inner->delete_post( $post_id ); }
	public function count_indexed_posts_by_type() { return $this->inner->count_indexed_posts_by_type(); }
	public function clear() { return $this->inner->clear(); }
	public function get_dimension() { return $this->inner->get_dimension(); }
	public function is_complete() { return $this->inner->is_complete(); }

	public function search( array $embedding, array $options = [] ) {
		$this->scenario->search_calls[] = $embedding;
		return $this->inner->search( $embedding, $options );
	}

	public function __call( $name, $arguments ) {
		return call_user_func_array( [ $this->inner, $name ], $arguments );
	}

}

/**
 * API-002 acceptance scenarios. Each runs in a fresh WordPress request on the disposable test install
 * (see tests/bin/api-002-worker.php), with a loopback fake embeddings provider.
 */
class Api_002_Scenarios {

	const OPTION        = 'jet-ai-search';
	const SCAN_RECORD   = 'jet_ai_search_mysql_scan_dimension';
	const SQLITE_RECORD = 'jet_ai_search_sqlite_buckets';
	const DIMENSIONS    = [ 256, 512, 768, 1024, 1536 ];

	const VALIDATION    = 'Choose an embedding dimension of 256, 512, 768, 1024 or 1536.';
	const PENDING       = 'Wait for the current index switch or re-index to finish before changing the embedding dimension.';
	const FETCH_REFUSED = 'Re-index all content before fetching: the index uses a different embedding dimension.';
	const INCOMPLETE    = 'The last re-index did not finish. Re-index all content to turn AI search back on.';
	const ENABLE_REASON = 'The current index uses a different embedding dimension, so the new backend must be built from WordPress posts.';
	const BUSY          = 'Another switch is already in progress.';

	/**
	 * Queries a `ready` mysql_scan search ran before API-002 (measured at the baseline, see the record).
	 */
	const BASELINE_SEARCH_QUERIES = 1;

	/** @var string */
	private $scenario;
	/** @var string */
	private $backend;
	/** @var string */
	private $root;
	/** @var string[] */
	private $args;
	/** @var Fake_Provider|null */
	private $provider;
	/** @var string[] Search failure codes in order. */
	public $failures = [];
	/** @var array[] Vectors passed to search(), when the recording registry is installed. */
	public $search_calls = [];
	/** @var string[] SQL recorded by log_queries(). */
	private $queries = [];
	/** @var bool */
	private $logging = false;
	/** @var array Facts collected for the result. */
	private $facts = [];

	/**
	 * @param string   $scenario
	 * @param string   $backend
	 * @param string   $root Private fixture directory.
	 * @param string[] $args
	 */
	public function __construct( $scenario, $backend, $root, array $args = [] ) {
		$this->scenario = $scenario;
		$this->backend  = $backend;
		$this->root     = $root;
		$this->args     = $args;

		foreach ( [ $root . '/private', $root . '/uploads', $root . '/provider' ] as $dir ) {
			if ( ! is_dir( $dir ) ) {
				mkdir( $dir, 0700, true );
			}
		}

		if ( ! defined( 'JET_AI_SEARCH_SQLITE_DIR' ) ) {
			define( 'JET_AI_SEARCH_SQLITE_DIR', $root . '/private' );
		}
		add_filter( 'upload_dir', function ( $upload ) {
			$upload['basedir'] = $this->root . '/uploads';
			$upload['baseurl'] = 'http://example.test/media';
			return $upload;
		} );

		register_post_type( 'product', [ 'public' => true, 'label' => 'Products' ] );

		// The spec's fixtures index pages, but stock WordPress registers them as not publicly queryable,
		// which keeps them out of Data::get_fetchable_post_types(). Make them fetchable for these scenarios.
		global $wp_post_types;
		$wp_post_types['page']->publicly_queryable = true;

		// These scenarios need the real fresh-site default (512), not the 1536 the older suites use.
		remove_all_filters( 'default_option_' . self::OPTION );

		// Failed statements are part of several scenarios; keep their HTML out of JSON responses.
		global $wpdb;
		$wpdb->show_errors( false );
		$wpdb->suppress_errors( true );

		add_action( 'jet-ai-search/search-failed', function ( $error ) {
			$this->failures[] = $error->get_error_code();
		} );
		add_filter( 'query', function ( $sql ) {
			if ( $this->logging ) {
				$this->queries[] = $sql;
			}
			return $sql;
		} );
	}

	/**
	 * Run the scenario and always restore the disposable site.
	 *
	 * @return mixed
	 */
	public function run() {
		if ( 0 === strpos( $this->scenario, 'race-' ) ) {
			return $this->race_worker();
		}
		wp_set_current_user( 1 );
		// WordPress stores generated salts on first use; do it now so no-write checks see only plugin writes.
		wp_create_nonce( 'jet-ai-search' );
		$this->reset();
		$this->provider = new Fake_Provider( $this->root . '/provider' );
		try {
			$method = 'scenario_' . str_replace( '-', '_', $this->scenario );
			A::assertTrue( method_exists( $this, $method ), "Unknown scenario {$this->scenario}" );
			$this->$method();
			return $this->facts ? $this->facts : true;
		} finally {
			$this->provider->stop();
			$this->reset();
		}
	}

	/* ------------------------------------------------------------------
	 * Fixture helpers
	 * ---------------------------------------------------------------- */

	/** Remove plugin options, plugin tables and fixture posts, and refresh the plugin services. */
	private function reset() {
		global $wpdb;
		foreach ( [
			self::OPTION, Registry::ACTIVE_OPTION, Switch_Job::STATE_OPTION, Switch_Job::ERROR_OPTION,
			Switch_Job::LOST_OPTION, self::SCAN_RECORD, self::SQLITE_RECORD,
			\JET_AI_Search\Vector_Index\Adapters\Mysql_Vector\Adapter::CAPABILITIES_OPTION,
		] as $option ) {
			delete_option( $option );
		}
		$tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'jet_ai' ) . '%' ) );
		foreach ( (array) $tables as $table ) {
			$wpdb->query( "DROP TABLE IF EXISTS `$table`" );
		}
		$ids = $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_type IN ('post','page','product')" );
		foreach ( $ids as $id ) {
			wp_delete_post( (int) $id, true );
		}
		foreach ( glob( $this->root . '/private/jet-ai-search-*' ) as $file ) {
			unlink( $file );
		}
		wp_cache_flush();
		// Tables were dropped behind the plugin's back: forget cached adapters and table checks.
		Plugin::instance()->vector_index = new Registry();
		$this->refresh();
	}

	/** Fresh request-local services after options changed. */
	private function refresh() {
		$plugin = Plugin::instance();
		$plugin->settings = new Settings();
		$plugin->data     = new Data();
		$plugin->vector_index->flush();
	}

	/**
	 * Run one admin dispatcher action as an AJAX request and return the decoded JSON answer.
	 *
	 * @param string      $action  Dispatcher action, e.g. settings.dispatch_update.
	 * @param array       $request Request fields.
	 * @param string|null $nonce   Nonce to send; null sends a valid one.
	 * @return array|null
	 */
	public function dispatch( $action, array $request = [], $nonce = null ) {
		$_GET['nonce'] = null === $nonce ? wp_create_nonce( 'jet-ai-search' ) : $nonce;
		$_REQUEST      = $request + [ 'dispatch' => $action ];
		$handler       = static function () {
			return static function () {
				throw new Ajax_Stop();
			};
		};
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', $handler );
		ob_start();
		try {
			Plugin::instance()->dispatcher->dispatch_action();
		} catch ( Ajax_Stop $stop ) {
			// The response was sent.
		} finally {
			$out = ob_get_clean();
			remove_filter( 'wp_doing_ajax', '__return_true' );
			remove_filter( 'wp_die_ajax_handler', $handler );
			$_REQUEST = [];
		}
		$this->refresh();
		return json_decode( (string) $out, true );
	}

	/**
	 * Save settings through settings.dispatch_update.
	 *
	 * @param array       $settings Overrides of the fixture defaults; null values are sent as null.
	 * @param string|null $nonce
	 * @return array|null
	 */
	private function save( array $settings = [], $nonce = null ) {
		$defaults = [ 'api_key' => 'test-key', 'mode' => 'all', 'strictness' => 1.2, 'limit' => 10, 'auto_fetch' => [] ];
		return $this->dispatch( 'settings.dispatch_update', [ 'settings' => array_merge( $defaults, $settings ) ], $nonce );
	}

	/** @return array|false The stored settings option. */
	private function option() {
		wp_cache_delete( self::OPTION, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		return get_option( self::OPTION );
	}

	/**
	 * Insert a fixture post.
	 *
	 * @param string $type
	 * @param string $title
	 * @param string $content
	 * @param string $status
	 * @return int
	 */
	private function post( $type, $title, $content, $status = 'publish' ) {
		$id = wp_insert_post( [ 'post_type' => $type, 'post_title' => $title, 'post_content' => $content, 'post_status' => $status ], true );
		A::assertIsInt( $id );
		return $id;
	}

	/**
	 * The spec's populated index: three posts and one page.
	 *
	 * @return int[] apple, banana, cherry, durian (page)
	 */
	private function posts() {
		return [
			'apple'  => $this->post( 'post', 'Apple orchard', 'apple orchard harvest' ),
			'banana' => $this->post( 'post', 'Banana smoothie', 'banana smoothie recipe' ),
			'cherry' => $this->post( 'post', 'Cherry blossom', 'cherry blossom festival' ),
			'durian' => $this->post( 'page', 'Durian market', 'durian market guide' ),
		];
	}

	/**
	 * Fetch all posts of a type through data.dispatch_fetch.
	 *
	 * @param string $type
	 * @return array|null Last response.
	 */
	private function fetch( $type ) {
		// Post counts are cached per request; fixture posts were inserted after earlier reads.
		wp_cache_delete( 'jet_ai_search_posts_count_' . $type, 'counts' );
		$chunk = 1;
		do {
			$response = $this->dispatch( 'data.dispatch_fetch', [ 'post_type' => $type, 'chunk' => $chunk ] );
			$chunk++;
		} while ( ! empty( $response['success'] ) && ! empty( $response['data']['has_next'] ) && $chunk < 50 );
		return $response;
	}

	/**
	 * Make the scenario backend active with a live index built through the Enable action.
	 */
	private function activate_backend() {
		if ( 'mysql_scan' === $this->backend ) {
			return;
		}
		$response = $this->dispatch( 'vector_index.dispatch_enable', [ 'id' => $this->backend ] );
		A::assertNotEmpty( $response['success'], 'Enable failed: ' . wp_json_encode( $response ) );
		$this->steps();
		A::assertSame( $this->backend, Plugin::instance()->vector_index->get_active_id() );
	}

	/**
	 * Advance the pending job until it ends.
	 *
	 * @return array|null Last step response.
	 */
	private function steps() {
		$response = null;
		for ( $i = 0; $i < 120; $i++ ) {
			if ( null === Plugin::instance()->vector_index->switch_job()->get_state() ) {
				break;
			}
			$response = $this->dispatch( 'vector_index.dispatch_switch_step' );
			if ( null !== Plugin::instance()->vector_index->switch_job()->get_state() ) {
				usleep( 250000 );
			}
		}
		A::assertNull( Plugin::instance()->vector_index->switch_job()->get_state(), 'The job did not finish' );
		return $response;
	}

	/**
	 * Populate the scenario backend at dimension D: three posts and one page, fetched through the admin action.
	 *
	 * @param int   $dimension
	 * @param array $settings Extra settings.
	 * @return int[]
	 */
	private function populate( $dimension, array $settings = [] ) {
		$saved = $this->save( [ 'embedding_dimension' => $dimension ] + $settings );
		A::assertNotEmpty( $saved['success'], 'Save failed: ' . wp_json_encode( $saved ) );
		$this->activate_backend();
		$posts = $this->posts();
		foreach ( [ 'post', 'page' ] as $type ) {
			$response = $this->fetch( $type );
			A::assertNotEmpty( $response['success'], 'Fetch failed: ' . wp_json_encode( $response ) );
		}
		$this->assertIndexDimension( $dimension );
		return $posts;
	}

	/**
	 * Every stored vector of the active index has the given length.
	 *
	 * @param int $dimension
	 */
	private function assertIndexDimension( $dimension ) {
		$vectors = $this->index_posts();
		A::assertNotEmpty( $vectors, 'The index is empty' );
		foreach ( $vectors as $post_id => $fragments ) {
			foreach ( $fragments as $fragment ) {
				A::assertCount( $dimension, $fragment['embedding'], "Post $post_id stored vector length" );
			}
		}
	}

	/**
	 * All indexed posts of the active backend, read through its own strategy.
	 *
	 * @return array post_id => fragments
	 */
	private function index_posts() {
		$registry = Plugin::instance()->vector_index;
		$index    = $registry->create_raw( $registry->get_active_id() );
		A::assertNotInstanceOf( \WP_Error::class, $index );
		$posts  = [];
		$cursor = 0;
		do {
			$batch = $index->read_post_batch( $cursor, 100 );
			A::assertIsArray( $batch, is_wp_error( $batch ) ? $batch->get_error_message() : '' );
			$posts += $batch['posts'];
			$cursor = $batch['next_cursor'];
		} while ( empty( $batch['done'] ) && $batch['posts'] );
		ksort( $posts );
		return $posts;
	}

	/** @return array post_type => count */
	private function counts() {
		$result = Plugin::instance()->vector_index->resolve()->count_indexed_posts_by_type();
		A::assertIsArray( $result );
		ksort( $result );
		return array_map( 'intval', $result );
	}

	/**
	 * Settings page data, as the page script receives it.
	 *
	 * @return array
	 */
	private function page_data() {
		wp_deregister_script( 'jet-ai-search' );
		Plugin::instance()->admin_page->assets();
		$data = wp_scripts()->get_data( 'jet-ai-search', 'data' );
		A::assertMatchesRegularExpression( '/var JetAISearchData = (.*);\s*$/s', (string) $data );
		preg_match( '/var JetAISearchData = (.*);\s*$/s', $data, $match );
		return json_decode( $match[1], true );
	}

	/** @return array JetAISearchData.embedding */
	private function embedding() {
		$data = $this->page_data();
		A::assertArrayHasKey( 'embedding', $data, 'JetAISearchData has no embedding snapshot' );
		return $data['embedding'];
	}

	/**
	 * Run a front-end search through WP_Query.
	 *
	 * Semantic checks search for a post's own phrase ("banana smoothie recipe"): sqlite_buckets
	 * retrieval is approximate (SEARCH-005) and can miss a distant one-word query by design.
	 *
	 * @param string $search
	 * @param array  $args
	 * @return array { ids: int[], ranked: bool }
	 */
	private function search( $search, array $args = [] ) {
		$this->failures = [];
		$query = new \WP_Query( $args + [ 's' => $search, 'post_type' => [ 'post', 'page' ], 'fields' => 'ids', 'posts_per_page' => 20 ] );
		return [ 'ids' => array_map( 'intval', $query->posts ), 'ranked' => 'post__in' === $query->get( 'orderby' ) ];
	}

	/**
	 * The same search with the plugin's search handler unhooked (the plugin deactivated for search).
	 *
	 * @param string $search
	 * @param array  $args
	 * @return int[]
	 */
	private function keyword( $search, array $args = [] ) {
		$handler = Plugin::instance()->search_handler;
		remove_action( 'pre_get_posts', [ $handler, 'handle_search' ] );
		try {
			$query = new \WP_Query( $args + [ 's' => $search, 'post_type' => [ 'post', 'page' ], 'fields' => 'ids', 'posts_per_page' => 20 ] );
			return array_map( 'intval', $query->posts );
		} finally {
			add_action( 'pre_get_posts', [ $handler, 'handle_search' ] );
		}
	}

	/** Replace the registry with one whose resolved strategy records search() calls. */
	private function record_searches() {
		$scenario = $this;
		$this->search_calls = [];
		Plugin::instance()->vector_index = new class( $scenario ) extends Registry {
			/** @var Api_002_Scenarios */
			private $scenario;
			/** @param Api_002_Scenarios $scenario */
			public function __construct( $scenario ) {
				parent::__construct();
				$this->scenario = $scenario;
			}
			/** @return Index_Interface|\WP_Error */
			public function resolve() {
				$index = parent::resolve();
				return is_wp_error( $index ) ? $index : new Recording_Index( $index, $this->scenario );
			}
		};
	}

	/**
	 * Generation records of the active native backend: number => { state, dimension, exists }.
	 *
	 * @param string|null $backend
	 * @return array
	 */
	private function generations( $backend = null ) {
		global $wpdb;
		$backend = $backend ? $backend : $this->backend;
		$result  = [];
		if ( 'sqlite_buckets' === $backend ) {
			$record = get_option( self::SQLITE_RECORD );
			foreach ( (array) ( $record['generations'] ?? [] ) as $number => $state ) {
				$file = Sqlite_Fixture::path( $this->root . '/private', $number );
				$dimension = null;
				if ( file_exists( $file ) ) {
					$dimension = (int) Sqlite_Fixture::db( $file )->query( 'SELECT dimension FROM metadata' )->fetchColumn();
				}
				$result[ $number ] = [ 'state' => $state, 'dimension' => $dimension, 'exists' => file_exists( $file ) ];
			}
			return $result;
		}
		$base = 'mysql_vector' === $backend ? 'jet_ai_vec_' : 'jet_ai_mdb_vec_';
		$rows = $wpdb->get_results( "SELECT generation, state, dimension FROM `{$wpdb->prefix}{$base}meta` ORDER BY generation", ARRAY_A );
		foreach ( (array) $rows as $row ) {
			$table = $wpdb->prefix . $base . 'g' . $row['generation'];
			$result[ (int) $row['generation'] ] = [
				'state'     => $row['state'],
				'dimension' => (int) $row['dimension'],
				'exists'    => $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ),
			];
		}
		return $result;
	}

	/** @return array The live generation record. */
	private function live_generation() {
		foreach ( $this->generations() as $number => $generation ) {
			if ( 'live' === $generation['state'] ) {
				return [ 'number' => $number ] + $generation;
			}
		}
		A::fail( 'No live generation' );
	}

	/** Start recording SQL. */
	private function log_queries() {
		$this->queries = [];
		$this->logging = true;
	}

	/** @return string[] Stop recording and return the SQL. */
	private function logged() {
		$this->logging = false;
		return $this->queries;
	}

	/**
	 * Assert that none of the statements writes.
	 *
	 * @param string[] $queries
	 * @param string   $pattern Table pattern the writes would target.
	 */
	private static function assertNoWrites( array $queries, $pattern = '.' ) {
		foreach ( $queries as $sql ) {
			if ( preg_match( '/^\s*(INSERT|UPDATE|DELETE|REPLACE|CREATE|ALTER|DROP|TRUNCATE)\b/i', $sql ) && preg_match( '/' . $pattern . '/i', $sql ) ) {
				A::fail( 'Unexpected write: ' . substr( $sql, 0, 200 ) );
			}
		}
	}

	/**
	 * The scenario's re-index flow up to the mismatch: index at 512, setting 256.
	 *
	 * @param array $settings
	 * @return int[]
	 */
	private function mismatch( array $settings = [] ) {
		$posts = $this->populate( 512, $settings );
		$saved = $this->save( [ 'embedding_dimension' => 256 ] + $settings );
		A::assertNotEmpty( $saved['success'], wp_json_encode( $saved ) );
		A::assertSame( 'reindex_required', $saved['data']['embedding']['status'] ?? null, 'Save response status' );
		A::assertSame( 512, $saved['data']['embedding']['index_dimension'] ?? null );
		A::assertSame( 256, $saved['data']['embedding']['dimension'] ?? null );
		return $posts;
	}

	/* ------------------------------------------------------------------
	 * Setting: AC-02 to AC-06
	 * ---------------------------------------------------------------- */

	/** AC-02: a fresh site resolves 512 and the first indexing request sends it. */
	private function scenario_settings_fresh() {
		A::assertTrue( method_exists( Data::class, 'get_embedding_dimension' ), 'Data::get_embedding_dimension() is missing' );
		A::assertSame( 512, Data::get_embedding_dimension() );
		A::assertSame( 512, $this->page_data()['settings']['embedding_dimension'] ?? null );
		$response = $this->dispatch( 'settings.dispatch_update', [ 'settings' => [ 'api_key' => 'test-key' ] ] );
		A::assertNotEmpty( $response['success'] );
		A::assertSame( 512, $this->option()['embedding_dimension'] ?? null );
		$this->posts();
		$this->fetch( 'post' );
		A::assertSame( 512, $this->provider->requests()[0]['dimensions'] ?? null );
	}

	/** AC-03: a legacy option resolves 1536 without writing, and a save keeps 1536. */
	private function scenario_settings_legacy() {
		update_option( self::OPTION, [ 'api_key' => Secret_Box::encrypt( 'test-key' ), 'mode' => 'all', 'strictness' => 0.7, 'limit' => 10, 'auto_fetch' => [] ], false );
		$this->refresh();
		$this->log_queries();
		$resolved = method_exists( Data::class, 'get_embedding_dimension' ) ? Data::get_embedding_dimension() : null;
		$data     = $this->page_data();
		self::assertNoWrites( $this->logged() );
		A::assertSame( 1536, $resolved );
		A::assertSame( 1536, $data['settings']['embedding_dimension'] ?? null );
		A::assertSame( 'ready', $data['embedding']['status'] ?? null );
		$response = $this->dispatch( 'settings.dispatch_update', [ 'settings' => [ 'api_key' => 'test-key', 'limit' => 5 ] ] );
		A::assertNotEmpty( $response['success'] );
		A::assertSame( 1536, $this->option()['embedding_dimension'] ?? null );
	}

	/** AC-04: invalid dimensions reject the whole save; numeric strings are stored as integers. */
	private function scenario_settings_validation() {
		$this->save( [ 'embedding_dimension' => 512 ] );
		$before = $this->option();
		A::assertSame( 512, $before['embedding_dimension'] ?? null );
		foreach ( [ 0, 100, 2048, 512.5, '', 'abc', null ] as $value ) {
			$response = $this->save( [ 'api_key' => 'changed-key', 'limit' => 3, 'embedding_dimension' => $value ] );
			A::assertFalse( $response['success'] ?? null, 'Accepted ' . var_export( $value, true ) );
			A::assertSame( self::VALIDATION, $response['data'] ?? null, 'Message for ' . var_export( $value, true ) );
			A::assertSame( $before, $this->option(), 'Option changed for ' . var_export( $value, true ) );
		}
		foreach ( [ '768', 768 ] as $value ) {
			$this->save( [ 'embedding_dimension' => 512 ] );
			$response = $this->save( [ 'embedding_dimension' => $value ] );
			A::assertNotEmpty( $response['success'] );
			A::assertSame( 768, $this->option()['embedding_dimension'] ?? null );
		}
	}

	/** AC-05: no dimension change while a switch or re-index is pending. */
	private function scenario_settings_pending() {
		$this->save( [ 'embedding_dimension' => 512 ] );
		foreach ( [ 'switch', 'reindex' ] as $kind ) {
			update_option( Switch_Job::STATE_OPTION, [
				'token' => 'fixturetoken' . $kind, 'site' => 1, 'source' => 'mysql_scan',
				'target_id' => 'switch' === $kind ? 'mysql_vector' : 'mysql_scan', 'target' => null,
				'mode' => 'switch' === $kind ? 'copy' : 'recovery', 'scope' => [ 'post' ], 'phase' => 'prepare',
				'cursor' => 0, 'log_cursor' => 0, 'copied' => 0, 'total' => 0, 'progress' => '',
				'owner' => '', 'owner_expires' => 0, 'started' => time(), 'kind' => $kind, 'dimension' => 512,
			], false );
			$before   = $this->option();
			$response = $this->save( [ 'embedding_dimension' => 1024 ] );
			A::assertFalse( $response['success'] ?? null, "$kind: dimension change accepted" );
			A::assertSame( self::PENDING, $response['data'] ?? null );
			A::assertSame( $before, $this->option() );
			$response = $this->save( [ 'embedding_dimension' => 512, 'limit' => 5 ] );
			A::assertNotEmpty( $response['success'], "$kind: limit-only save rejected" );
			A::assertSame( 5, (int) $this->option()['limit'] );
			delete_option( Switch_Job::STATE_OPTION );
			$this->save( [ 'embedding_dimension' => 512 ] );
		}
	}

	/** AC-06: invalid nonce or missing capability changes nothing. */
	private function scenario_settings_unauthorized() {
		$this->save( [ 'embedding_dimension' => 512 ] );
		$before = $this->option();
		$response = $this->save( [ 'embedding_dimension' => 1024 ], 'invalid-nonce' );
		A::assertFalse( $response['success'] ?? null );
		A::assertSame( $before, $this->option() );
		$user = wp_insert_user( [ 'user_login' => 'api002sub' . wp_rand(), 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ] );
		A::assertIsInt( $user );
		wp_set_current_user( $user );
		try {
			$response = $this->save( [ 'embedding_dimension' => 1024 ] );
			A::assertFalse( $response['success'] ?? null );
			A::assertSame( $before, $this->option() );
		} finally {
			wp_set_current_user( 1 );
			require_once ABSPATH . 'wp-admin/includes/user.php';
			wp_delete_user( $user );
		}
	}

	/* ------------------------------------------------------------------
	 * Snapshot: AC-01, AC-31, AC-17
	 * ---------------------------------------------------------------- */

	/**
	 * Assert the snapshot shape.
	 *
	 * @param array $embedding
	 */
	private static function assertSnapshot( array $embedding ) {
		A::assertSame( [ 'options', 'default', 'dimension', 'index_dimension', 'status', 'reason' ], array_keys( $embedding ) );
		A::assertSame( self::DIMENSIONS, $embedding['options'] );
		A::assertSame( 512, $embedding['default'] );
		A::assertIsString( $embedding['reason'] );
		Mysql_Test_Case::assertSafeMessage( $embedding['reason'] ? $embedding['reason'] : 'empty' );
	}

	/** AC-01 (data), AC-31: snapshot in every status, and pending.kind of a re-index. Backend: mysql_vector. */
	private function scenario_snapshot() {
		$this->populate( 512 );
		$e = $this->embedding();
		self::assertSnapshot( $e );
		A::assertSame( [ 512, 512, 'ready', '' ], [ $e['dimension'], $e['index_dimension'], $e['status'], $e['reason'] ] );

		$this->save( [ 'embedding_dimension' => 256 ] );
		$e = $this->embedding();
		self::assertSnapshot( $e );
		A::assertSame( [ 256, 512, 'reindex_required', '' ], [ $e['dimension'], $e['index_dimension'], $e['status'], $e['reason'] ] );

		$response = $this->dispatch( 'vector_index.dispatch_reindex', [ 'scope' => [ 'post', 'page' ] ] );
		A::assertNotEmpty( $response['success'], wp_json_encode( $response ) );
		$data = $this->page_data();
		$e    = $data['embedding'];
		self::assertSnapshot( $e );
		A::assertSame( [ 256, 'reindexing' ], [ $e['dimension'], $e['status'] ] );
		A::assertMatchesRegularExpression( '/^Re-indexing at 256 dimensions: 0 of 4 posts$|^Preparing/', $e['reason'] );
		A::assertSame( 'reindex', $data['vector_index']['pending']['kind'] ?? null );

		delete_option( Switch_Job::STATE_OPTION );
		global $wpdb;
		$wpdb->query( "DELETE FROM `{$wpdb->prefix}jet_ai_vec_meta` WHERE state = 'live'" );
		$this->refresh();
		$e = $this->embedding();
		self::assertSnapshot( $e );
		A::assertSame( [ 256, null, 'unavailable' ], [ $e['dimension'], $e['index_dimension'], $e['status'] ] );
		A::assertNotSame( '', $e['reason'] );
		A::assertStringNotContainsString( 'jet_ai_vec', wp_json_encode( $e ) );
	}

	/** AC-17: unreadable index dimension. Backend: mysql_vector. */
	private function scenario_unreadable() {
		$this->populate( 512 );
		global $wpdb;
		$wpdb->query( "DELETE FROM `{$wpdb->prefix}jet_ai_vec_meta` WHERE state = 'live'" );
		$this->refresh();
		$e = $this->embedding();
		A::assertSame( 'unavailable', $e['status'] );
		A::assertNull( $e['index_dimension'] );
		$result = $this->search( 'banana smoothie recipe' );
		A::assertFalse( $result['ranked'] );
		A::assertCount( 1, $this->failures );
		A::assertNotSame( 'jet_ai_search_reindex_required', $this->failures[0] );
		A::assertSame( $this->keyword( 'banana smoothie recipe' ), $result['ids'] );
	}

	/* ------------------------------------------------------------------
	 * Embedding requests: AC-10 to AC-12, AC-03 per backend
	 * ---------------------------------------------------------------- */

	/** AC-10: manual fetch, auto-fetch save and search each send the model and dimensions. */
	private function scenario_transport_dimensions() {
		foreach ( self::DIMENSIONS as $dimension ) {
			$this->reset();
			$this->save( [ 'embedding_dimension' => $dimension, 'auto_fetch' => [ 'post' ] ] );
			$posts = $this->posts();
			$auto  = new Auto_Fetch( [ 'post' ] );
			$checks = [];
			$start = $this->provider->count();
			$this->fetch( 'post' );
			$checks['fetch'] = array_slice( $this->provider->requests(), $start );
			$start = $this->provider->count();
			wp_update_post( [ 'ID' => $posts['apple'], 'post_content' => 'apple orchard pie' ] );
			$checks['auto-fetch'] = array_slice( $this->provider->requests(), $start );
			$start = $this->provider->count();
			$this->search( 'banana smoothie recipe' );
			$checks['search'] = array_slice( $this->provider->requests(), $start );
			remove_action( 'save_post_post', [ $auto, 'fetch_post' ], 10 );
			remove_action( 'delete_post', [ $auto, 'clear_auto_fetched' ], 10 );
			foreach ( $checks as $path => $requests ) {
				A::assertNotEmpty( $requests, "$dimension $path: no request" );
				foreach ( $requests as $body ) {
					A::assertSame( 'text-embedding-3-small', $body['model'], "$dimension $path model" );
					A::assertArrayHasKey( 'dimensions', $body, "$dimension $path: dimensions omitted" );
					A::assertSame( $dimension, $body['dimensions'], "$dimension $path dimensions" );
				}
			}
		}
	}

	/** Review: a direct fetch sends no embedding request while the status is unavailable. */
	private function scenario_fetch_unavailable() {
		$this->populate( 512 );
		update_option( self::SCAN_RECORD, 'corrupt', true );
		$this->refresh();
		A::assertSame( 'unavailable', $this->embedding()['status'] );
		$requests = $this->provider->count();
		$response = $this->dispatch( 'data.dispatch_fetch', [ 'post_type' => 'post', 'chunk' => 1 ] );
		A::assertFalse( $response['success'] ?? null );
		A::assertNotSame( '', (string) ( $response['data'] ?? '' ) );
		A::assertSame( $requests, $this->provider->count() );
	}

	/**
	 * Review fixes on the index and job boundaries: the mysql_scan record follows the index's own
	 * connection; Clear and settings saves wait for their locks; a cleared target is ready; activating
	 * the same target twice succeeds.
	 */
	private function scenario_review_fixes() {
		global $wpdb;

		// Record on a separately bound site (its own prefix and options table).
		$prefix = 'jtapi002_';
		$other  = Test_DB::connect( $prefix );
		Test_DB::create_options_table( $other );
		$db = new class( $other ) extends \JET_AI_Search\Vector_Index\Adapters\Mysql_Scan\DB {
			/** @var \wpdb */
			private $connection;
			/** @param \wpdb $connection */
			public function __construct( \wpdb $connection ) {
				$this->connection = $connection;
			}
			/** @return \wpdb */
			public function wpdb() {
				return $this->connection;
			}
		};
		try {
			$bound = new \JET_AI_Search\Vector_Index\Adapters\Mysql_Scan\Index( $db );
			A::assertTrue( $bound->replace_post_fragments( 1, self::fragments( 1, 256 ) ) );
			A::assertSame( 256, $bound->get_dimension() );
			A::assertNotNull( $other->get_var( "SELECT option_value FROM `{$prefix}options` WHERE option_name = '" . self::SCAN_RECORD . "'" ) );
			A::assertFalse( $this->scan_record(), 'The bound site wrote the main site record' );
			A::assertTrue( $bound->clear() );
			A::assertNull( $other->get_var( "SELECT option_value FROM `{$prefix}options` WHERE option_name = '" . self::SCAN_RECORD . "'" ) );
		} finally {
			Test_DB::drop_prefix_tables( $other, $prefix );
		}

		// Clear waits for a replacement holding the site's index lock.
		$index = Plugin::instance()->vector_index->create_raw( 'mysql_scan' );
		A::assertTrue( $index->replace_post_fragments( 1, self::fragments( 1, 512 ) ) );
		$holder = Test_DB::connect( $wpdb->prefix );
		$lock   = 'jet_ai_scan_' . md5( $wpdb->dbname . '.' . $wpdb->prefix . 'jet_ai_embeddings_index' );
		A::assertSame( '1', (string) $holder->get_var( $holder->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) );
		$cleared = $index->clear();
		$holder->query( $holder->prepare( 'DO RELEASE_LOCK(%s)', $lock ) );
		A::assertInstanceOf( \WP_Error::class, $cleared, 'Clear ran while a replacement held the lock' );
		A::assertSame( [ 'dimension' => 512, 'complete' => true ], $this->scan_record() );
		A::assertSame( [ 'post' => 1 ], $index->count_indexed_posts_by_type() );

		// A settings save waits for the dimension lock that starting a job holds.
		$this->save( [ 'embedding_dimension' => 512 ] );
		$dimension_lock = 'jet_ai_search_dimension_' . md5( $wpdb->options );
		A::assertSame( '1', (string) $holder->get_var( $holder->prepare( 'SELECT GET_LOCK(%s, 0)', $dimension_lock ) ) );
		$response = $this->save( [ 'embedding_dimension' => 1024 ] );
		$holder->query( $holder->prepare( 'DO RELEASE_LOCK(%s)', $dimension_lock ) );
		A::assertFalse( $response['success'] ?? null );
		A::assertSame( 512, $this->option()['embedding_dimension'] );

		// A switch target that replayed Clear is empty and still ready for the job's dimension.
		update_option( Registry::ACTIVE_OPTION, 'mysql_vector' );
		$scan   = ( new Registry() )->get( 'mysql_scan' );
		$target = $scan->prepare_target( 512 );
		A::assertNotInstanceOf( \WP_Error::class, $target );
		A::assertTrue( $scan->get_target_index( $target )->clear() );
		A::assertSame( 'ready', $scan->get_target_status( $target, 512 )['status'] );
		delete_option( Registry::ACTIVE_OPTION );

		// Activating the job's own, already promoted generation again succeeds.
		$native = ( new Registry() )->get( 'mysql_vector' );
		$target = $native->prepare_target( 512 );
		A::assertIsInt( $target );
		A::assertTrue( $native->activate_target( $target ) );
		A::assertTrue( $native->activate_target( $target ), 'Re-activating the promoted target failed' );
	}

	/** AC-11: wrong-length provider response. */
	private function scenario_transport_wrong_length() {
		$this->save( [ 'embedding_dimension' => 512 ] );
		$this->posts();
		$this->provider->script( [ 'length' => 1536 ] );
		$response = $this->fetch( 'post' );
		A::assertFalse( $response['success'] ?? null );
		A::assertSame( 'The embedding service returned 1536 numbers instead of 512.', $response['data'] ?? null );
		A::assertSame( [], $this->counts() );
		$result = $this->search( 'banana smoothie recipe' );
		A::assertFalse( $result['ranked'] );
		A::assertSame( [ 'jet_ai_search_embedding_dimension' ], $this->failures );
		A::assertSame( $this->keyword( 'banana smoothie recipe' ), $result['ids'] );
	}

	/** AC-03 per backend: a legacy index at 1536 keeps working without a re-index. */
	private function scenario_legacy() {
		update_option( self::OPTION, [ 'api_key' => Secret_Box::encrypt( 'test-key' ), 'mode' => 'all', 'strictness' => 1.2, 'limit' => 10, 'auto_fetch' => [] ], false );
		$this->refresh();
		$this->activate_backend();
		$posts = $this->posts();
		$index = Plugin::instance()->vector_index->resolve();
		foreach ( $posts as $id ) {
			$post = get_post( $id );
			$text = $post->post_title . ' ' . $post->post_content;
			A::assertTrue( $index->replace_post_fragments( $id, [ [
				'post_id' => $id, 'post_title' => $post->post_title, 'post_url' => get_permalink( $id ),
				'fragment' => $text, 'source' => $post->post_type, 'embedding' => Fake_Provider::vector( $text, 1536 ),
			] ] ) );
		}
		delete_option( self::SCAN_RECORD );
		$this->refresh();
		$this->log_queries();
		$e = $this->embedding();
		self::assertNoWrites( $this->logged() );
		A::assertSame( [ 1536, 1536, 'ready' ], [ $e['dimension'], $e['index_dimension'], $e['status'] ] );
		$result = $this->search( 'banana smoothie recipe' );
		A::assertSame( 1536, $this->provider->last()['dimensions'] ?? null );
		A::assertTrue( $result['ranked'] );
		A::assertSame( [ $posts['banana'] ], $result['ids'] );
		$response = $this->dispatch( 'settings.dispatch_update', [ 'settings' => [ 'api_key' => 'test-key', 'mode' => 'all', 'strictness' => 1.2, 'limit' => 5 ] ] );
		A::assertNotEmpty( $response['success'] );
		A::assertSame( 1536, $this->option()['embedding_dimension'] ?? null );
	}

	/** AC-12 per backend: a 768 index gets 768-number queries. */
	private function scenario_roundtrip_768() {
		$posts = $this->populate( 768 );
		$this->record_searches();
		$result = $this->search( 'banana smoothie recipe' );
		A::assertSame( 768, $this->provider->last()['dimensions'] ?? null );
		A::assertCount( 1, $this->search_calls );
		A::assertCount( 768, $this->search_calls[0] );
		A::assertTrue( $result['ranked'] );
		A::assertSame( [ $posts['banana'] ], $result['ids'] );
	}

	/* ------------------------------------------------------------------
	 * Mismatch: AC-08, AC-09, AC-13 to AC-16
	 * ---------------------------------------------------------------- */

	/** AC-13 per backend: keyword fallback without embedding or search(). */
	private function scenario_mismatch_search() {
		$this->mismatch();
		$this->record_searches();
		foreach ( [ 'front-end' => [ 'all', [] ], 'is_ai' => [ 'none', [ 'is_ai' => true ] ] ] as $label => [ $mode, $args ] ) {
			$this->save( [ 'embedding_dimension' => 256, 'mode' => $mode ] );
			$this->record_searches();
			$requests = $this->provider->count();
			$result   = $this->search( 'banana smoothie recipe', $args );
			A::assertSame( $requests, $this->provider->count(), "$label: embedding requested" );
			A::assertSame( [], $this->search_calls, "$label: search() called" );
			A::assertSame( [ 'jet_ai_search_reindex_required' ], $this->failures, "$label: search-failed" );
			A::assertFalse( $result['ranked'] );
			A::assertSame( $this->keyword( 'banana smoothie recipe', $args ), $result['ids'], "$label: keyword results" );
		}
	}

	/** AC-14 per backend: manual fetch is refused. */
	private function scenario_mismatch_fetch() {
		$this->mismatch();
		$counts   = $this->counts();
		$requests = $this->provider->count();
		$response = $this->dispatch( 'data.dispatch_fetch', [ 'post_type' => 'post', 'chunk' => 1 ] );
		A::assertFalse( $response['success'] ?? null );
		A::assertSame( self::FETCH_REFUSED, $response['data'] ?? null );
		A::assertSame( $requests, $this->provider->count() );
		A::assertSame( $counts, $this->counts() );
	}

	/** AC-15 per backend: auto-fetch saves are skipped, permanent deletion still removes. */
	private function scenario_mismatch_autofetch() {
		$posts = $this->mismatch( [ 'auto_fetch' => [ 'post' ] ] );
		new Auto_Fetch( [ 'post' ] );
		$before   = $this->index_posts();
		$requests = $this->provider->count();
		wp_update_post( [ 'ID' => $posts['apple'], 'post_content' => 'apple orchard changed' ] );
		A::assertSame( $requests, $this->provider->count() );
		A::assertSame( $before[ $posts['apple'] ], $this->index_posts()[ $posts['apple'] ] );
		wp_delete_post( $posts['banana'], true );
		A::assertArrayNotHasKey( $posts['banana'], $this->index_posts() );
	}

	/** AC-16 per backend: administration works during a mismatch. */
	private function scenario_mismatch_admin() {
		$this->mismatch();
		$row = null;
		foreach ( $this->page_data()['vector_index']['adapters'] as $adapter ) {
			if ( $this->backend === $adapter['id'] ) {
				$row = $adapter;
			}
		}
		A::assertTrue( $row['supported'], 'Probe: ' . ( $row['reason'] ?? '' ) );
		A::assertSame( '', $row['reason'] );
		A::assertSame( [ 'page' => 1, 'post' => 3 ], $this->counts() );
		$this->assertIndexDimension( 512 );
		$response = $this->dispatch( 'data.dispatch_clear' );
		A::assertNotEmpty( $response['success'], wp_json_encode( $response ) );
		$e = $this->embedding();
		if ( 'mysql_scan' === $this->backend ) {
			A::assertSame( [ 'ready', null ], [ $e['status'], $e['index_dimension'] ] );
		} else {
			A::assertSame( [ 'reindex_required', 512 ], [ $e['status'], $e['index_dimension'] ] );
		}
	}

	/** AC-08, AC-09 per backend: the notice persists, and saving the index D back restores search. */
	private function scenario_mismatch_restore() {
		$posts = $this->mismatch();
		A::assertSame( 'reindex_required', $this->embedding()['status'] );
		$saved = $this->save( [ 'embedding_dimension' => 512 ] );
		A::assertSame( 'ready', $saved['data']['embedding']['status'] ?? null );
		A::assertSame( 'ready', $this->embedding()['status'] );
		$result = $this->search( 'banana smoothie recipe' );
		A::assertTrue( $result['ranked'] );
		A::assertSame( [ $posts['banana'] ], $result['ids'] );
		A::assertSame( 512, $this->provider->last()['dimensions'] ?? null );
		A::assertNotEmpty( $this->fetch( 'post' )['success'] );
	}

	/* ------------------------------------------------------------------
	 * Re-index: AC-18 to AC-22
	 * ---------------------------------------------------------------- */

	/** AC-18: rejections write no job; a valid request writes the re-index job. */
	private function scenario_reindex_start() {
		$this->mismatch();
		$state = function () {
			wp_cache_delete( Switch_Job::STATE_OPTION, 'options' );
			return Plugin::instance()->vector_index->switch_job()->get_state();
		};
		$request = [ 'scope' => [ 'post', 'page' ] ];
		$cases = [
			'nonce'     => [ $request, 'invalid-nonce' ],
			'empty'     => [ [ 'scope' => [] ], null ],
			'unknown'   => [ [ 'scope' => [ 'post', 'no_such_type' ] ], null ],
			'unfetched' => [ [ 'scope' => [ 'attachment' ] ], null ],
			'malformed' => [ [ 'scope' => [ 'post', true ] ], null ],
		];
		foreach ( $cases as $label => [ $fields, $nonce ] ) {
			$response = $this->dispatch( 'vector_index.dispatch_reindex', $fields, $nonce );
			A::assertFalse( $response['success'] ?? null, "$label accepted" );
			A::assertNull( $state(), "$label wrote a job" );
		}
		$user = wp_insert_user( [ 'user_login' => 'api002sub' . wp_rand(), 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ] );
		wp_set_current_user( $user );
		$response = $this->dispatch( 'vector_index.dispatch_reindex', $request );
		wp_set_current_user( 1 );
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $user );
		A::assertFalse( $response['success'] ?? null, 'subscriber accepted' );
		A::assertNull( $state() );

		Plugin::instance()->vector_index->switch_job()->start( 'mysql_vector', Switch_Job::MODE_COPY );
		$busy = $state();
		$response = $this->dispatch( 'vector_index.dispatch_reindex', $request );
		A::assertFalse( $response['success'] ?? null, 'accepted while pending' );
		A::assertSame( self::BUSY, $response['data']['message'] ?? null );
		A::assertSame( $busy['token'], $state()['token'] );
		delete_option( Switch_Job::STATE_OPTION );

		$response = $this->dispatch( 'vector_index.dispatch_reindex', $request );
		A::assertNotEmpty( $response['success'], wp_json_encode( $response ) );
		$job = $state();
		A::assertSame(
			[ 'recovery', 'mysql_scan', 'reindex', 256, [ 'post', 'page' ] ],
			[ $job['mode'], $job['target_id'], $job['kind'] ?? null, $job['dimension'] ?? null, $job['scope'] ]
		);
		A::assertSame( 'reindexing', $this->embedding()['status'] );
	}

	/**
	 * Twelve posts and one page so the rebuild runs in two batches, a draft, and a product.
	 *
	 * @return int[]
	 */
	private function reindex_posts() {
		$posts = [
			'apple'  => $this->post( 'post', 'Apple orchard', 'apple orchard harvest' ),
			'cherry' => $this->post( 'post', 'Cherry blossom', 'cherry blossom festival' ),
			'banana' => $this->post( 'post', 'Banana smoothie', 'banana smoothie recipe' ),
		];
		for ( $i = 1; $i <= 9; $i++ ) {
			$posts[ "filler$i" ] = $this->post( 'post', "Filler $i", "filler text number$i" );
		}
		$posts['durian']  = $this->post( 'page', 'Durian market', 'durian market guide' );
		$posts['draft']   = $this->post( 'post', 'Draft fig', 'fig draft', 'draft' );
		$posts['product'] = $this->post( 'product', 'Grape product', 'grape product' );
		return $posts;
	}

	/**
	 * Populate the scenario backend at 512 with the re-index fixture, then save 256.
	 *
	 * @param array $settings
	 * @return int[]
	 */
	private function reindex_fixture( array $settings = [] ) {
		$this->save( [ 'embedding_dimension' => 512 ] + $settings );
		$this->activate_backend();
		$posts = $this->reindex_posts();
		foreach ( [ 'post', 'page', 'product' ] as $type ) {
			A::assertNotEmpty( $this->fetch( $type )['success'] );
		}
		$this->save( [ 'embedding_dimension' => 256 ] + $settings );
		A::assertSame( 'reindex_required', $this->embedding()['status'] );
		return $posts;
	}

	/** @return int[] Published, passwordless post and page IDs. */
	private function eligible() {
		$ids = get_posts( [ 'post_type' => [ 'post', 'page' ], 'post_status' => 'publish', 'has_password' => false, 'fields' => 'ids', 'posts_per_page' => -1, 'orderby' => 'ID', 'order' => 'ASC' ] );
		return array_map( 'intval', $ids );
	}

	/** AC-19, AC-20, AC-21, AC-22 (progress) per backend. */
	private function scenario_reindex() {
		$posts  = $this->reindex_fixture( [ 'auto_fetch' => [ 'page' ] ] );
		$active = Plugin::instance()->vector_index->get_active_id();
		$before = 'mysql_scan' === $this->backend ? [] : $this->live_generation();
		new Auto_Fetch( [ 'page' ] );
		$mid  = null;
		$self = $this;
		add_filter( 'jet-ai-search/post-fragments', function ( $fragments ) use ( &$mid, $self, $posts ) {
			$state = Plugin::instance()->vector_index->switch_job()->get_state();
			if ( null !== $mid || ! $state || 'rebuild' !== $state['phase'] || (int) $state['copied'] < 10 ) {
				return $fragments;
			}
			$mid = [];
			// AC-20: search during the job.
			$requests = $self->provider_count();
			$result   = $self->search_for_job( 'banana smoothie recipe' );
			$mid['requests'] = $self->provider_count() - $requests;
			$mid['failures'] = $self->failures;
			$mid['ranked']   = $result['ranked'];
			$mid['same']     = $result['ids'] === $self->keyword_for_job( 'banana smoothie recipe' );
			$mid['progress'] = $self->pending_status();
			// AC-21: changes during the job.
			wp_update_post( [ 'ID' => $posts['apple'], 'post_content' => 'apple zucchini orchard' ] );
			$mid['kiwi']  = wp_insert_post( [ 'post_type' => 'page', 'post_title' => 'Kiwi grove', 'post_content' => 'kiwi grove', 'post_status' => 'publish' ] );
			wp_trash_post( $posts['cherry'] );
			$mid['lemon'] = wp_insert_post( [ 'post_type' => 'post', 'post_title' => 'Lemon tart', 'post_content' => 'lemon tart', 'post_status' => 'publish' ] );
			return $fragments;
		} );

		$response = $this->dispatch( 'vector_index.dispatch_reindex', [ 'scope' => [ 'post', 'page' ] ] );
		A::assertNotEmpty( $response['success'], wp_json_encode( $response ) );
		$this->steps();

		A::assertNotNull( $mid, 'The rebuild did not reach a second batch' );
		A::assertSame( 0, $mid['requests'], 'AC-20: search embedded during the re-index' );
		A::assertSame( [ 'jet_ai_search_reindex_required' ], $mid['failures'] );
		A::assertFalse( $mid['ranked'] );
		A::assertTrue( $mid['same'], 'AC-20: keyword results differ' );
		A::assertMatchesRegularExpression( '/^Re-indexing at 256 dimensions: 10 of 13 posts$/', $mid['progress'] );

		$indexed = $this->index_posts();
		A::assertSame( $this->eligible(), array_keys( $indexed ), 'AC-19/21: indexed posts' );
		A::assertContains( $mid['kiwi'], array_keys( $indexed ) );
		A::assertContains( $mid['lemon'], array_keys( $indexed ) );
		A::assertArrayNotHasKey( $posts['cherry'], $indexed );
		A::assertArrayNotHasKey( $posts['draft'], $indexed );
		A::assertArrayNotHasKey( $posts['product'], $indexed );
		A::assertStringContainsString( 'zucchini', wp_json_encode( $indexed[ $posts['apple'] ] ) );
		$this->assertIndexDimension( 256 );
		A::assertSame( 256, Plugin::instance()->vector_index->resolve()->get_dimension() );
		A::assertSame( 'ready', $this->embedding()['status'] );
		A::assertSame( $active, Plugin::instance()->vector_index->get_active_id() );
		$result = $this->search( 'kiwi grove' );
		A::assertTrue( $result['ranked'] );
		A::assertSame( [ $mid['kiwi'] ], $result['ids'] );
		A::assertSame( 256, $this->provider->last()['dimensions'] ?? null );
		if ( $before ) {
			$generations = $this->generations();
			A::assertSame( 'retired', $generations[ $before['number'] ]['state'] );
			A::assertTrue( $generations[ $before['number'] ]['exists'] );
			A::assertSame( 512, $generations[ $before['number'] ]['dimension'] );
			A::assertSame( 256, $this->live_generation()['dimension'] );
		}
	}

	/** AC-22 per backend: a failed re-index keeps its error and can be retried. */
	private function scenario_reindex_failure() {
		$this->reindex_fixture();
		$before = 'mysql_scan' === $this->backend ? [] : $this->live_generation();
		$this->provider->script( [ 'fail_on' => $this->provider->count() + 2 ] );
		$response = $this->dispatch( 'vector_index.dispatch_reindex', [ 'scope' => [ 'post', 'page' ] ] );
		A::assertNotEmpty( $response['success'], wp_json_encode( $response ) );
		$last = $this->steps();
		// A step answers with the matrix; the terminal failure is its last_switch_error (STORE-001).
		A::assertStringContainsString( 'Injected provider outage.', $last['data']['vector_index']['last_switch_error']['message'] ?? '' );
		$data = $this->page_data();
		A::assertStringContainsString( 'Injected provider outage.', $data['vector_index']['last_switch_error']['message'] ?? '' );
		A::assertSame( 'reindex_required', $data['embedding']['status'] );
		if ( 'mysql_scan' === $this->backend ) {
			A::assertSame( self::INCOMPLETE, $data['embedding']['reason'] );
		} else {
			A::assertSame( 512, $data['embedding']['index_dimension'] );
			A::assertSame( $before['number'], $this->live_generation()['number'] );
		}
		$this->provider->script( [] );
		$response = $this->dispatch( 'vector_index.dispatch_reindex', [ 'scope' => [ 'post', 'page' ] ] );
		A::assertNotEmpty( $response['success'], wp_json_encode( $response ) );
		$this->steps();
		A::assertSame( 'ready', $this->embedding()['status'] );
		A::assertSame( $this->eligible(), array_keys( $this->index_posts() ) );
		$this->assertIndexDimension( 256 );
	}

	/** @return int Provider requests so far (for callbacks). */
	public function provider_count() {
		return $this->provider->count();
	}

	/**
	 * @param string $search
	 * @return array
	 */
	public function search_for_job( $search ) {
		return $this->search( $search );
	}

	/**
	 * @param string $search
	 * @return int[]
	 */
	public function keyword_for_job( $search ) {
		return $this->keyword( $search );
	}

	/** @return string The pending job's status text from the page data (a page reload). */
	public function pending_status() {
		return (string) ( $this->page_data()['vector_index']['pending']['status'] ?? '' );
	}

	/* ------------------------------------------------------------------
	 * Switching backends: AC-24, AC-25
	 * ---------------------------------------------------------------- */

	/** AC-24: Enable during a mismatch requires a rebuild. Backend: mysql_scan, target sqlite_buckets. */
	private function scenario_enable_mismatch() {
		$posts    = $this->mismatch();
		$response = $this->dispatch( 'vector_index.dispatch_enable', [ 'id' => 'sqlite_buckets' ] );
		A::assertFalse( $response['success'] ?? null );
		A::assertTrue( $response['data']['requires_recovery'] ?? false );
		A::assertSame( self::ENABLE_REASON, $response['data']['message'] ?? null );
		A::assertNull( Plugin::instance()->vector_index->switch_job()->get_state() );
		A::assertSame( 'mysql_scan', Plugin::instance()->vector_index->get_active_id() );

		$response = $this->dispatch( 'vector_index.dispatch_enable', [ 'id' => 'sqlite_buckets', 'recovery' => [ 'post', 'page' ] ] );
		A::assertNotEmpty( $response['success'], wp_json_encode( $response ) );
		$this->steps();
		A::assertSame( 'sqlite_buckets', Plugin::instance()->vector_index->get_active_id() );
		A::assertSame( 256, $this->live_generation_of( 'sqlite_buckets' ) );
		A::assertSame( 'ready', $this->embedding()['status'] );
		$result = $this->search( 'banana smoothie recipe' );
		A::assertTrue( $result['ranked'] );
		A::assertSame( [ $posts['banana'] ], $result['ids'] );
	}

	/**
	 * Dimension of another backend's live generation.
	 *
	 * @param string $backend
	 * @return int|null
	 */
	private function live_generation_of( $backend ) {
		foreach ( $this->generations( $backend ) as $generation ) {
			if ( 'live' === $generation['state'] ) {
				return $generation['dimension'];
			}
		}
		return null;
	}

	/** AC-25 per generation backend: a matching copy reuses vectors; a 511-number row fails the copy. */
	private function scenario_enable_copy() {
		$target = $this->backend;
		$this->backend = 'mysql_scan';
		$posts = $this->populate( 512 );

		global $wpdb;
		$table = $wpdb->prefix . 'jet_ai_embeddings_index';
		$wpdb->query( $wpdb->prepare( "UPDATE `$table` SET embedding = %s WHERE post_id = %d", wp_json_encode( array_fill( 0, 511, 0.01 ) ), $posts['banana'] ) );
		$response = $this->dispatch( 'vector_index.dispatch_enable', [ 'id' => $target ] );
		if ( ! empty( $response['success'] ) ) {
			$response = $this->steps();
		}
		A::assertFalse( $response['success'] ?? null );
		A::assertStringStartsWith( sprintf( 'Post #%d could not be copied:', $posts['banana'] ), $response['data']['message'] ?? '' );
		A::assertSame( 'mysql_scan', Plugin::instance()->vector_index->get_active_id() );

		// The lowest-ID post is read by Enable's one-post preflight: still the copy error, no recovery offer.
		A::assertNotEmpty( $this->fetch( 'post' )['success'] );
		$wpdb->query( $wpdb->prepare( "UPDATE `$table` SET embedding = %s WHERE post_id = %d", wp_json_encode( array_fill( 0, 511, 0.01 ) ), $posts['apple'] ) );
		$response = $this->dispatch( 'vector_index.dispatch_enable', [ 'id' => $target ] );
		A::assertFalse( $response['success'] ?? null );
		A::assertArrayNotHasKey( 'requires_recovery', $response['data'] ?? [] );
		A::assertStringStartsWith( sprintf( 'Post #%d could not be copied:', $posts['apple'] ), $response['data']['message'] ?? '' );
		A::assertNull( Plugin::instance()->vector_index->switch_job()->get_state() );

		A::assertNotEmpty( $this->fetch( 'post' )['success'] );
		$requests = $this->provider->count();
		$counts   = $this->counts();
		$response = $this->dispatch( 'vector_index.dispatch_enable', [ 'id' => $target ] );
		A::assertNotEmpty( $response['success'], wp_json_encode( $response ) );
		$this->steps();
		A::assertSame( $requests, $this->provider->count(), 'The copy requested embeddings' );
		A::assertSame( $target, Plugin::instance()->vector_index->get_active_id() );
		A::assertSame( 512, $this->live_generation_of( $target ) );
		A::assertSame( $counts, $this->counts() );
	}

	/* ------------------------------------------------------------------
	 * Backends: AC-26 to AC-30
	 * ---------------------------------------------------------------- */

	/**
	 * @param int $post_id
	 * @param int $length
	 * @param int $count
	 * @return array
	 */
	private static function fragments( $post_id, $length, $count = 2 ) {
		$set = [];
		for ( $i = 0; $i < $count; $i++ ) {
			$set[] = Vectors::fragment( $post_id, 'post', $post_id * 10 + $i, [ 'embedding' => Vectors::make( $post_id * 10 + $i, $length ) ] );
		}
		return $set;
	}

	/** @return mixed The stored mysql_scan record, read from the database. */
	private function scan_record() {
		wp_cache_delete( self::SCAN_RECORD, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		return get_option( self::SCAN_RECORD );
	}

	/** AC-26: mysql_scan dimension record. */
	private function scenario_scan_record() {
		global $wpdb;
		$registry = Plugin::instance()->vector_index;
		$index    = $registry->create_raw( 'mysql_scan' );
		A::assertTrue( $index->replace_post_fragments( 1, self::fragments( 1, 512 ) ) );
		A::assertSame( [ 'dimension' => 512, 'complete' => true ], $this->scan_record() );
		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", self::SCAN_RECORD ) );
		A::assertContains( $autoload, [ 'yes', 'on', 'auto-on', 'auto' ], 'record is autoloaded' );

		$rows = $index->read_post_batch( 0, 10 );
		$this->log_queries();
		$result = $index->replace_post_fragments( 1, self::fragments( 1, 256 ) );
		$queries = $this->logged();
		A::assertInstanceOf( \WP_Error::class, $result );
		self::assertNoWrites( $queries, 'jet_ai_embeddings_index' );
		A::assertSame( $rows, $index->read_post_batch( 0, 10 ) );

		A::assertTrue( $index->clear() );
		A::assertFalse( $this->scan_record(), 'clear() keeps the record' );

		A::assertTrue( $index->replace_post_fragments( 2, self::fragments( 2, 1536 ) ) );
		delete_option( self::SCAN_RECORD );
		$this->refresh();
		$this->log_queries();
		$probe     = $registry->get( 'mysql_scan' )->probe();
		$dimension = method_exists( $index, 'get_dimension' ) ? $registry->create_raw( 'mysql_scan' )->get_dimension() : null;
		$queries   = $this->logged();
		A::assertTrue( $probe['supported'] );
		A::assertSame( 1536, $dimension );
		self::assertNoWrites( $queries, $wpdb->options );
		A::assertFalse( $this->scan_record() );

		// Concurrent first replacements.
		A::assertTrue( $index->clear() );
		delete_option( self::SCAN_RECORD );
		$a = Sqlite_Process::start( [ 'race-replace', 'mysql_scan', $this->root, '101', '512' ], 'api-002-worker.php' );
		$b = Sqlite_Process::start( [ 'race-replace', 'mysql_scan', $this->root, '102', '256' ], 'api-002-worker.php' );
		Sqlite_Process::ready( $a );
		Sqlite_Process::ready( $b );
		Sqlite_Process::signal( $a );
		Sqlite_Process::signal( $b );
		$results = [ 512 => Sqlite_Process::finish( $a ), 256 => Sqlite_Process::finish( $b ) ];
		$won     = array_keys( array_filter( $results, static function ( $r ) { return true === $r; } ) );
		A::assertCount( 1, $won, 'Exactly one first replacement succeeds: ' . wp_json_encode( $results ) );
		$record = $this->scan_record();
		A::assertSame( [ 'dimension' => $won[0], 'complete' => true ], $record );
		$loser = 512 === $won[0] ? 102 : 101;
		$batch = $registry->create_raw( 'mysql_scan' )->read_post_batch( $loser - 1, 1 );
		A::assertArrayNotHasKey( $loser, $batch['posts'] );
	}

	/** Race worker: wait for GO, then replace one post's fragments at the given length. */
	private function race_worker() {
		$index = Plugin::instance()->vector_index->create_raw( 'mysql_scan' );
		echo "READY\n";
		fflush( STDOUT );
		fgets( STDIN );
		$result = $index->replace_post_fragments( (int) $this->args[0], self::fragments( (int) $this->args[0], (int) $this->args[1] ) );
		return is_wp_error( $result ) ? $result->get_error_message() : $result;
	}

	/**
	 * Save a settings option with only the dimension changed, as if edited by hand.
	 *
	 * @param int $dimension
	 */
	private function set_dimension( $dimension ) {
		update_option( self::OPTION, [ 'api_key' => Secret_Box::encrypt( 'test-key' ), 'mode' => 'all', 'strictness' => 1.2, 'limit' => 10, 'auto_fetch' => [], 'embedding_dimension' => $dimension ], false );
		$this->refresh();
	}

	/**
	 * Prepare, wait for and activate a target of the scenario backend at D.
	 *
	 * @param int $dimension
	 * @return int|mixed Target handle.
	 */
	private function make_live( $dimension ) {
		$adapter = ( new Registry() )->get( $this->backend );
		$target  = $adapter->prepare_target( $dimension );
		A::assertNotInstanceOf( \WP_Error::class, $target, is_wp_error( $target ) ? $target->get_error_message() : '' );
		$this->wait_ready( $adapter, $target, $dimension );
		A::assertTrue( $adapter->activate_target( $target ) );
		update_option( Registry::ACTIVE_OPTION, $this->backend );
		$this->refresh();
		return $target;
	}

	/**
	 * @param object $adapter
	 * @param mixed  $target
	 * @param int    $dimension
	 * @return array
	 */
	private function wait_ready( $adapter, $target, $dimension ) {
		for ( $i = 0; $i < 60; $i++ ) {
			$status = $adapter->get_target_status( $target, $dimension );
			if ( 'pending' !== $status['status'] ) {
				return $status;
			}
			sleep( 1 );
		}
		A::fail( 'Target stayed pending' );
	}

	/** AC-27 (mysql_vector), AC-28 (mariadb_vector): every allowed dimension and a mismatched live generation. */
	private function scenario_native_dimensions() {
		global $wpdb;
		$base = 'mysql_vector' === $this->backend ? 'jet_ai_vec_' : 'jet_ai_mdb_vec_';
		foreach ( self::DIMENSIONS as $dimension ) {
			$this->set_dimension( $dimension );
			$this->make_live( $dimension );
			$live = $this->live_generation();
			A::assertSame( $dimension, $live['dimension'], "$dimension metadata" );
			$ddl = $wpdb->get_row( "SHOW CREATE TABLE `{$wpdb->prefix}{$base}g{$live['number']}`", ARRAY_N )[1];
			A::assertMatchesRegularExpression( "/`embedding` vector\\($dimension\\) NOT NULL/i", $ddl );
			if ( 'mariadb_vector' === $this->backend ) {
				A::assertSame( 1, preg_match_all( '/\bVECTOR (?:KEY|INDEX)\b/i', $ddl ) );
				A::assertMatchesRegularExpression( '/VECTOR (?:KEY|INDEX) [^(]+\s*\(`embedding`\).*`?DISTANCE`?\s*=\s*[\x27\x22]?euclidean/i', $ddl );
			}
			$index = Plugin::instance()->vector_index->resolve();
			$set   = self::fragments( 1, $dimension );
			A::assertTrue( $index->replace_post_fragments( 1, $set ), "$dimension replace" );
			$batch = $index->read_post_batch( 0, 10 );
			A::assertSame( Vectors::f32_all( $set[1]['embedding'] ), $batch['posts'][1][1]['embedding'], "$dimension export" );
			$hits = $index->search( $set[0]['embedding'], [ 'threshold' => 0.001, 'limit' => 5 ] );
			A::assertIsArray( $hits, is_wp_error( $hits ) ? $hits->get_error_message() : '' );
			A::assertSame( 1, $hits[0]['post_id'] ?? null, "$dimension search" );
		}

		$this->set_dimension( 512 );
		$this->make_live( 512 );
		$index = Plugin::instance()->vector_index->resolve();
		A::assertTrue( $index->replace_post_fragments( 1, self::fragments( 1, 512 ) ) );
		A::assertTrue( $index->replace_post_fragments( 2, self::fragments( 2, 512 ) ) );
		$this->set_dimension( 1024 );
		$adapter = ( new Registry() )->get( $this->backend );
		$probe   = $adapter->safe_probe();
		A::assertTrue( $probe['supported'], 'Mismatched live generation reported unsupported: ' . $probe['reason'] );
		$index = Plugin::instance()->vector_index->resolve();
		A::assertSame( [ 'post' => 2 ], $index->count_indexed_posts_by_type() );
		$batch = $index->read_post_batch( 0, 10 );
		A::assertIsArray( $batch, is_wp_error( $batch ) ? $batch->get_error_message() : '' );
		A::assertCount( 512, $batch['posts'][1][0]['embedding'] );
		A::assertTrue( $index->delete_post( 2 ) );
		A::assertInstanceOf( \WP_Error::class, $index->replace_post_fragments( 1, self::fragments( 1, 1024 ) ) );
		A::assertInstanceOf( \WP_Error::class, $index->search( Vectors::make( 5, 1024 ), [ 'threshold' => 2 ] ) );
		A::assertTrue( $index->clear() );

		$this->set_dimension( 512 );
		$adapter = ( new Registry() )->get( $this->backend );
		$target  = $adapter->prepare_target( 512 );
		$this->set_dimension( 1024 );
		A::assertSame( 'ready', $this->wait_ready( $adapter, $target, 512 )['status'], 'Job target judged by a later setting' );
		$wpdb->query( $wpdb->prepare( "UPDATE `{$wpdb->prefix}{$base}meta` SET dimension = 768 WHERE generation = %d", $target ) );
		A::assertSame( 'failed', $adapter->get_target_status( $target, 512 )['status'], 'Edited metadata dimension accepted' );
	}

	/** AC-29: sqlite_buckets at every allowed dimension. */
	private function scenario_sqlite_dimensions() {
		foreach ( self::DIMENSIONS as $dimension ) {
			$this->set_dimension( $dimension );
			$target = $this->make_live( $dimension );
			$db = Sqlite_Fixture::db( Sqlite_Fixture::path( $this->root . '/private', $target ) );
			A::assertSame( $dimension, (int) $db->query( 'SELECT dimension FROM metadata' )->fetchColumn() );
			A::assertSame( [ [ 48, 4 * $dimension, 4 * $dimension ] ], array_map( 'array_values', array_map( static function ( $r ) { return array_map( 'intval', $r ); }, $db->query( 'SELECT COUNT(*), MIN(LENGTH(coordinates)), MAX(LENGTH(coordinates)) FROM planes' )->fetchAll( \PDO::FETCH_NUM ) ) ) );
			$index = Plugin::instance()->vector_index->resolve();
			A::assertTrue( $index->replace_post_fragments( 1, self::fragments( 1, $dimension ) ), "$dimension replace" );
			A::assertSame( [ 4 * $dimension ], array_map( 'intval', array_unique( $db->query( 'SELECT LENGTH(embedding) FROM fragments' )->fetchAll( \PDO::FETCH_COLUMN ) ) ) );
			unset( $db );
		}

		$this->set_dimension( 512 );
		$target = $this->make_live( 512 );
		$index  = Plugin::instance()->vector_index->resolve();
		A::assertTrue( $index->replace_post_fragments( 1, self::fragments( 1, 512 ) ) );
		A::assertTrue( $index->replace_post_fragments( 2, self::fragments( 2, 512 ) ) );
		$this->set_dimension( 256 );
		$probe = ( new Registry() )->get( 'sqlite_buckets' )->probe();
		A::assertTrue( $probe['supported'], 'Mismatched live generation reported unusable: ' . $probe['reason'] );
		$index = Plugin::instance()->vector_index->resolve();
		A::assertSame( [ 'post' => 2 ], $index->count_indexed_posts_by_type() );
		$batch = $index->read_post_batch( 0, 10 );
		A::assertIsArray( $batch, is_wp_error( $batch ) ? $batch->get_error_message() : '' );
		A::assertCount( 512, $batch['posts'][1][0]['embedding'] );
		A::assertTrue( $index->delete_post( 2 ) );
		A::assertInstanceOf( \WP_Error::class, $index->replace_post_fragments( 1, self::fragments( 1, 256 ) ) );
		A::assertTrue( $index->clear() );

		$file = Sqlite_Fixture::path( $this->root . '/private', $target );
		foreach ( [ 'UPDATE metadata SET dimension = 300' => 'UPDATE metadata SET dimension = 512', 'UPDATE planes SET coordinates = randomblob(1024)' => null ] as $damage => $repair ) {
			$db = Sqlite_Fixture::db( $file );
			$db->exec( $damage );
			unset( $db );
			$probe = ( new Registry() )->get( 'sqlite_buckets' )->probe();
			A::assertFalse( $probe['supported'], "$damage reported usable" );
			if ( $repair ) {
				$db = Sqlite_Fixture::db( $file );
				$db->exec( $repair );
				unset( $db );
			}
		}
	}

	/** AC-30: ranking is the same at 256 and 1536. Backends: mysql_scan, mysql_vector. */
	private function scenario_ranking() {
		$results = [];
		foreach ( [ 1536, 256 ] as $dimension ) {
			$this->set_dimension( $dimension );
			if ( 'mysql_scan' === $this->backend ) {
				Plugin::instance()->vector_index->create_raw( 'mysql_scan' )->clear();
				delete_option( self::SCAN_RECORD );
				$this->refresh();
			} else {
				$this->make_live( $dimension );
			}
			$index = Plugin::instance()->vector_index->resolve();
			$posts = [];
			foreach ( Search_Fixtures::ranking() as [ $id, $ordinal, $type, $coordinates ] ) {
				$posts[ $id ][ $ordinal ] = Vectors::fragment( $id, $type, $id + $ordinal, [ 'embedding' => array_pad( $coordinates, $dimension, 0.0 ) ] );
			}
			foreach ( $posts as $id => $fragments ) {
				A::assertTrue( $index->replace_post_fragments( $id, $fragments ), "$dimension seed $id" );
			}
			$query = array_pad( [ 0.0 ], $dimension, 0.0 );
			foreach ( [ [ 0.375, 10 ], [ 0.375, 2 ], [ 0.25, 0 ], [ 1.0, 0 ] ] as [ $threshold, $limit ] ) {
				$hits = $index->search( $query, [ 'threshold' => $threshold, 'limit' => $limit ] );
				A::assertIsArray( $hits, is_wp_error( $hits ) ? $hits->get_error_message() : '' );
				$results[ $dimension ][] = $hits;
			}
		}
		A::assertNotEmpty( $results[1536][0] );
		A::assertSame( $results[1536], $results[256] );
	}

	/** AC-32: a ready mysql_scan search costs at most one more query; no HTTP while re-index is required. */
	private function scenario_cost() {
		global $wpdb;
		// Populate without the length assertion, so the unchanged code still yields its query count.
		$this->save( [ 'embedding_dimension' => 512 ] );
		$this->posts();
		$this->fetch( 'post' );
		$this->fetch( 'page' );
		$handler = Plugin::instance()->search_handler;
		$handler->get_results( 'cherry' );
		$before = $wpdb->num_queries;
		$ids    = $handler->get_results( 'banana smoothie recipe' );
		$this->facts['search_queries'] = $wpdb->num_queries - $before;
		fwrite( STDERR, 'AC-32 search_queries=' . $this->facts['search_queries'] . "\n" );
		A::assertNotEmpty( $ids );
		if ( null !== self::BASELINE_SEARCH_QUERIES ) {
			A::assertLessThanOrEqual( self::BASELINE_SEARCH_QUERIES + 1, $this->facts['search_queries'] );
		}
		$this->save( [ 'embedding_dimension' => 256 ] );
		$requests = $this->provider->count();
		A::assertFalse( Plugin::instance()->search_handler->get_results( 'banana smoothie recipe' ) );
		A::assertSame( $requests, $this->provider->count() );
		A::assertNotNull( self::BASELINE_SEARCH_QUERIES, 'Baseline query count not recorded yet: ' . $this->facts['search_queries'] );
	}

}
