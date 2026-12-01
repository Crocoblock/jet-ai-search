<?php
namespace JET_AI_Search\Tests\Integration;

use JET_AI_Search\Data;
use JET_AI_Search\Plugin;
use JET_AI_Search\Settings;
use JET_AI_Search\Tests\MariaDB_Search_Wpdb;
use JET_AI_Search\Tests\MariaDB_Vector_Test_Case;
use JET_AI_Search\Tests\Search_Fixtures as F;
use JET_AI_Search\Tests\Test_DB;
use JET_AI_Search\Vector_Index\Adapters\Mariadb_Vector\Index;
use JET_AI_Search\Vector_Index\Registry;

/**
 * SEARCH-004 AC-20 through pre_get_posts on a WordPress test install that runs on MariaDB 11.8.
 *
 * @group mariadb-vector
 */
class MariaDBVectorWordPressSearchTest extends MariaDB_Vector_Test_Case {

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
		$this->db = Test_DB::connect( $this->prefix, null, MariaDB_Search_Wpdb::class );
		$plugin->data = new class extends Data {
			/**
			 * Supply a deterministic query vector without an outbound API request.
			 *
			 * @param string[] $inputs Text supplied by search.
			 * @return float[][] One vector for this request.
			 */
			public function get_embeddings( array $inputs, $dimension = null ) {
				return [ F::vector() ];
			}
		};
		update_option( Registry::ACTIVE_OPTION, 'mariadb_vector' );
	}

	/** Restore posts, settings and plugin services. */
	protected function tear_down() {
		if ( $this->services ) {
			$plugin = Plugin::instance();
			foreach ( $this->posts as $post_id ) {
				wp_delete_post( $post_id, true );
			}
			if ( false === $this->saved_settings ) {
				delete_option( $plugin->slug() );
			} else {
				update_option( $plugin->slug(), $this->saved_settings );
			}
			[ $plugin->settings, $plugin->data, $plugin->vector_index ] = $this->services;
			wp_set_current_user( $this->user_id );
		}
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
		$plugin->settings->update_settings( $options + [ 'api_key' => 'fixture-key', 'mode' => 'all' ] );
	}

	/**
	 * Insert a published post with a fixed ID.
	 *
	 * @param int $id Fixture ID.
	 * @param string $title Post title.
	 */
	private function post( $id, $title ) {
		$result = wp_insert_post( [ 'import_id' => $id, 'post_title' => $title, 'post_status' => 'publish', 'post_type' => 'post' ], true );
		$this->assertNotWPError( $result );
		$this->posts[] = $result;
		$this->assertSame( $id, $result );
	}

	/**
	 * Seed a live generation with one fragment per row.
	 *
	 * @param array[] $rows Post ID, post type and leading coordinates.
	 * @return \JET_AI_Search\Vector_Index\Adapter Fixture adapter.
	 */
	private function live( array $rows ) {
		$adapter = $this->adapter( $this->db );
		$index = $this->make_live( $adapter );
		foreach ( $rows as [ $id, $type, $coordinates ] ) {
			$this->assertTrue( $index->replace_post_fragments( $id, [ [
				'post_title' => "Post $id",
				'post_url'   => "https://example.org/?p=$id",
				'fragment'   => "Fragment of post $id",
				'source'     => $type,
				'embedding'  => F::vector( ...$coordinates ),
			] ] ) );
		}
		return $adapter;
	}

	/**
	 * Registry that resolves the fixture adapter for the active MariaDB selection.
	 *
	 * @param \JET_AI_Search\Vector_Index\Adapter $adapter Fixture adapter.
	 * @return Registry Default registry with the fixture connection.
	 */
	private static function registry( $adapter ) {
		return new class( $adapter ) extends Registry {
			/** @var \JET_AI_Search\Vector_Index\Adapter Fixture adapter. */
			private $fixture;

			/** @param \JET_AI_Search\Vector_Index\Adapter $adapter Fixture adapter. */
			public function __construct( $adapter ) {
				$this->fixture = $adapter;
				parent::__construct();
			}

			/**
			 * Use the fixture connection for MariaDB.
			 *
			 * @param string $id Registered ID.
			 * @return \JET_AI_Search\Vector_Index\Adapter|null Descriptor.
			 */
			public function get( $id ) {
				return 'mariadb_vector' === $id ? $this->fixture : parent::get( $id );
			}
		};
	}

	/**
	 * Run a WordPress search through pre_get_posts.
	 *
	 * @param string $s Search string.
	 * @return int[] Post IDs in WordPress order.
	 */
	private function query( $s ) {
		$query = new \WP_Query( [ 's' => $s, 'post_type' => 'post', 'fields' => 'ids', 'posts_per_page' => 20 ] );
		return array_map( 'intval', $query->posts );
	}

	/** AC-20: the live strategy receives the normalized arguments and WordPress keeps its rank order. */
	public function test_ac20_wordpress_ranking() {
		foreach ( [ 10, 20, 30, 40, 60 ] as $id ) {
			$this->post( $id, "Semantic fixture $id" );
		}
		$this->settings( [ 'strictness' => '0.45', 'limit' => '4' ] );
		$adapter = $this->live( [
			[ 30, 'post', [ 0.125 ] ], [ 10, 'post', [ 0.25 ] ], [ 40, 'post', [ 0.375 ] ], [ 20, 'post', [ 0.4 ] ],
			[ 50, 'page', [ 0.0625 ] ], [ 60, 'post', [ 0.45 ] ],
		] );
		$live = $adapter->create_index();
		$calls = [];
		$strategy = $this->createMock( Index::class );
		$strategy->method( 'search' )->willReturnCallback( static function ( ...$args ) use ( $live, &$calls ) {
			$calls[] = $args;
			return $live->search( ...$args );
		} );
		$registry = $this->getMockBuilder( Registry::class )->onlyMethods( [ 'resolve' ] )->getMock();
		$registry->method( 'resolve' )->willReturn( $strategy );
		Plugin::instance()->vector_index = $registry;

		$this->assertSame( [ 30, 10, 40, 20 ], $this->query( 'semanticterm' ) );
		$this->assertCount( 1, $calls );
		$this->assertSame( F::vector(), $calls[0][0] );
		$this->assertSame( [ 'post_types' => [ 'post' ], 'threshold' => 0.45, 'limit' => 4 ], $calls[0][1] );
		$this->assertSame( [ 32 ], $this->db->limits() );
	}

	/** AC-20: an empty result or a retrieval error keeps keyword search, and only the error fires the action. */
	public function test_ac20_wordpress_fallback() {
		$this->post( 10, 'jasfallbackkeyword' );
		$this->settings( [ 'strictness' => '0.45', 'limit' => '4' ] );
		$adapter = $this->live( [ [ 20, 'post', [ 0.125 ] ] ] );
		Plugin::instance()->vector_index = self::registry( $adapter );
		$handler = Plugin::instance()->search_handler;
		$failures = [];
		$record = static function ( $error ) use ( &$failures ) {
			$failures[] = $error;
		};
		add_action( 'jet-ai-search/search-failed', $record );
		try {
			$this->db->fail_on( '/^(?!\s*EXPLAIN\b).*\bVEC_DISTANCE_EUCLIDEAN\b.*\bLIMIT\s+\d+\s*$/is' );
			$this->assertSame( [ 10 ], $this->query( 'jasfallbackkeyword' ) );
			$this->assertCount( 1, $failures );
			$this->assertInstanceOf( \WP_Error::class, $failures[0] );
			$this->assertSame( 'mariadb_vector', $failures[0]->get_error_data()['backend'] );
			$this->assertNotEmpty( $failures[0]->get_error_data()['db_error'] ?? '' );
			$this->assertSame( $failures[0], $handler->get_last_error() );

			$this->assertTrue( $adapter->create_index()->clear() );
			$this->assertSame( [ 10 ], $this->query( 'jasfallbackkeyword' ) );
			$this->assertCount( 1, $failures );
			$this->assertNull( $handler->get_last_error() );
		} finally {
			remove_action( 'jet-ai-search/search-failed', $record );
		}
	}
}
