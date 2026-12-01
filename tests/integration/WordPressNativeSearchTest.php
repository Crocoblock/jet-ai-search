<?php
namespace JET_AI_Search\Tests\Integration;

use JET_AI_Search\Data;
use JET_AI_Search\Plugin;
use JET_AI_Search\Settings;
use JET_AI_Search\Tests\Mysql_Test_Case;
use JET_AI_Search\Tests\Search_Fixtures as F;
use JET_AI_Search\Tests\Search_Wpdb;
use JET_AI_Search\Tests\Test_DB;
use JET_AI_Search\Vector_Index\Adapters\Mysql_Vector\Index;
use JET_AI_Search\Vector_Index\Registry;

/**
 * Real WordPress queries with a controlled embedding provider and a generation fixture.
 */
class WordPressNativeSearchTest extends Mysql_Test_Case {

	/** @var array Original plugin services. */
	private $services;

	/** @var array|false Original settings option. */
	private $saved_settings;

	/** @var int Original user ID. */
	private $user_id;

	/** @var int[] Fixture post IDs for cleanup. */
	private $posts = [];

	/** Replace the fixture services and establish an anonymous WordPress request. */
	protected function set_up() {
		parent::set_up();
		$plugin = Plugin::instance();
		$this->services = [ $plugin->settings, $plugin->data, $plugin->vector_index ];
		$this->saved_settings = get_option( $plugin->slug() );
		$this->user_id = get_current_user_id();
		wp_set_current_user( 0 );
		$this->db = Test_DB::connect( $this->prefix, null, Search_Wpdb::class );
		$plugin->data = new class extends Data {
			/** @var array[] Embedding requests in call order. */
			public $requests = [];

			/**
			 * Supply a deterministic query vector without external requests.
			 *
			 * @param array $inputs Texts passed to the provider.
			 * @return float[][] One vector for this test request.
			 */
			public function get_embeddings( array $inputs, $dimension = null ) {
				$this->requests[] = $inputs;
				return [ F::vector() ];
			}
		};
		update_option( Registry::ACTIVE_OPTION, 'mysql_vector' );
	}

	/** Restore the disposable site's fixtures, settings and plugin services. */
	protected function tear_down() {
		$plugin = Plugin::instance();
		foreach ( $this->posts as $post_id ) {
			wp_delete_post( $post_id, true );
		}
		$this->posts = [];
		if ( false === $this->saved_settings ) {
			delete_option( $plugin->slug() );
		} else {
			update_option( $plugin->slug(), $this->saved_settings );
		}
		[ $plugin->settings, $plugin->data, $plugin->vector_index ] = $this->services;
		wp_set_current_user( $this->user_id );
		parent::tear_down();
	}

	/**
	 * Persist settings and refresh the request-local settings service.
	 *
	 * @param array $options Settings overrides.
	 */
	private function settings( array $options = [] ) {
		$plugin = Plugin::instance();
		$plugin->settings = new Settings();
		$plugin->settings->update_settings( $options + [ 'api_key' => 'test-key', 'mode' => 'all' ] );
	}

	/**
	 * Insert a visible test post with an optional password.
	 *
	 * @param int $id Fixed fixture ID.
	 * @param string $title Post title.
	 * @param string $password Optional password.
	 */
	private function post( $id, $title, $password = '' ) {
		$result = wp_insert_post( [
			'import_id' => $id,
			'post_title' => $title,
			'post_status' => 'publish',
			'post_password' => $password,
		], true );
		$this->assertNotWPError( $result );
		$this->posts[] = $result;
		$this->assertSame( $id, $result );
	}

	/**
	 * Seed a native generation and attach the ordinary active-strategy resolver.
	 *
	 * @param array[] $rows Rows to index.
	 * @param bool $native Select SQL ranking when true.
	 * @return \JET_AI_Search\Vector_Index\Index_Interface Live strategy for subsequent fixture writes.
	 */
	private function live( array $rows, $native = false ) {
		$index = $this->make_live();
		$this->assertTrue( F::seed( $index, $rows ) );
		F::select_path( $this->db, $native, $rows, F::vector() );
		Plugin::instance()->vector_index = F::registry( $this->db );
		return $index;
	}

	/**
	 * Query through pre_get_posts and return real WordPress results.
	 *
	 * @param array $options WP_Query arguments.
	 * @return int[] Post IDs in WordPress order.
	 */
	private function query( array $options ) {
		$query = new \WP_Query( $options + [ 'fields' => 'ids', 'post_type' => 'post', 'posts_per_page' => 20 ] );
		return array_map( 'intval', $query->posts );
	}

	/** AC-16: rank the permitted IDs while retaining the unrelated query's keyword clause. */
	public function test_ranked_wordpress_query_preserves_visibility_and_query_scope() {
		$this->post( 10, 'Visible first' );
		$this->post( 20, 'Visible second' );
		$this->post( 30, 'Protected result', 'fixture-password' );
		$this->post( 40, 'Excluded result' );
		$this->post( 60, 'separatekeyword' );
		$this->settings( [ 'mode' => 'none' ] );
		$this->live( F::ordered( [ 40, 30, 20, 10 ] ) );

		$separate = null;
		$interleave = function ( $sql ) use ( &$separate, &$interleave ) {
			remove_filter( 'posts_search', $interleave, 5 );
			$separate = $this->query( [ 's' => 'separatekeyword' ] );
			return $sql;
		};
		add_filter( 'posts_search', $interleave, 5 );
		try {
			$args = apply_filters( 'jet-search/ajax-search/query-args', [ 's' => 'semanticword', 'post__in' => [ 10, 20, 30 ] ] );
			$this->assertSame( [ 20, 10 ], $this->query( $args ) );
			$this->assertSame( [ 60 ], $separate );
		} finally {
			remove_filter( 'posts_search', $interleave, 5 );
		}
	}

	/** AC-17 and AC-24: preserve keyword results and distinguish error, empty and disjoint outcomes. */
	public function test_wordpress_fallback_and_failure_action() {
		$this->post( 10, 'fallbackkeyword' );
		$this->post( 20, 'Semantic match' );
		$this->settings();
		$this->live( [ [ 20, 0, 'post', [ 0.125 ] ] ] );
		$handler = Plugin::instance()->search_handler;
		$failures = [];
		$record = static function ( $error ) use ( &$failures ) {
			$failures[] = $error;
		};
		add_action( 'jet-ai-search/search-failed', $record );

		try {
			$this->db->fail_on( '/^\s*SELECT.*HEX\(embedding\)/is' );
			$this->assertSame( [ 10 ], $this->query( [ 's' => 'fallbackkeyword' ] ) );
			$this->assertCount( 1, $failures );
			$this->assertSame( $failures[0], $handler->get_last_error() );

			$this->assertSame( [ 10 ], $this->query( [ 's' => 'fallbackkeyword', 'post_type' => 'any', 'post__in' => [ 10 ] ] ) );
			$this->assertCount( 1, $failures );
			$this->assertNull( $handler->get_last_error() );

			$this->assertTrue( Plugin::instance()->vector_index->resolve()->clear() );
			$this->assertSame( [ 10 ], $this->query( [ 's' => 'fallbackkeyword' ] ) );
			$this->assertCount( 1, $failures );
			$this->assertNull( $handler->get_last_error() );
		} finally {
			remove_action( 'jet-ai-search/search-failed', $record );
		}
	}

	/** AC-23: the WordPress and JetSearch entry points pass the live index the normalized options. */
	public function test_wordpress_and_jetsearch_pass_search_options() {
		$this->settings( [ 'strictness' => '0.45', 'limit' => '4' ] );
		$this->live( [] );
		$plugin = Plugin::instance();
		$strategy = $this->createMock( Index::class );
		$strategy->expects( $this->exactly( 2 ) )->method( 'search' )->with(
			$this->identicalTo( F::vector() ),
			$this->identicalTo( [ 'post_types' => [ 'post' ], 'threshold' => 0.45, 'limit' => 4 ] )
		)->willReturn( [] );
		$registry = $this->getMockBuilder( Registry::class )->onlyMethods( [ 'resolve' ] )->getMock();
		$registry->method( 'resolve' )->willReturn( $strategy );
		$plugin->vector_index = $registry;

		$this->query( [ 's' => 'ordinary' ] );
		$this->settings( [ 'mode' => 'none', 'strictness' => '0.45', 'limit' => '4' ] );
		$this->query( apply_filters( 'jet-search/ajax-search/query-args', [ 's' => 'jetsearch' ] ) );
		$this->assertSame( [ [ 'ordinary' ], [ 'jetsearch' ] ], $plugin->data->requests );
	}

	/**
	 * Select each retrieval path.
	 *
	 * @return array Named capability states.
	 */
	public function paths() {
		return [ 'PHP' => [ false ], 'SQL' => [ true ] ];
	}

	/**
	 * AC-26: a persisted zero result limit returns all eleven ranked WordPress posts.
	 *
	 * @dataProvider paths
	 * @param bool $native Whether to use SQL ranking.
	 */
	public function test_legacy_unlimited_wordpress_search( $native ) {
		$ids = range( 81, 91 );
		foreach ( $ids as $id ) {
			$this->post( $id, 'Search fixture ' . $id );
		}
		$this->settings( [ 'limit' => 0, 'strictness' => 0.5 ] );
		$this->live( F::ordered( $ids ), $native );
		$this->assertSame( $ids, $this->query( [ 's' => 'unlimitedkeyword', 'posts_per_page' => 11 ] ) );
		$this->assertSame( 0, get_option( Plugin::instance()->slug() )['limit'] );
	}

}
