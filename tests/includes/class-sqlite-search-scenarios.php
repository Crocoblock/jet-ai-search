<?php
namespace JET_AI_Search\Tests;

use JET_AI_Search\Data;
use JET_AI_Search\Plugin;
use JET_AI_Search\Secret_Box;
use JET_AI_Search\Settings;
use JET_AI_Search\Tests\Sqlite_Search_Fixtures as F;
use JET_AI_Search\Vector_Index\Registry;
use PHPUnit\Framework\Assert as A;

/** Search acceptance scenarios in a disposable WordPress request. */
class Sqlite_Search_Scenarios extends Sqlite_Operations_Scenarios {

	/** @return mixed Run the selected search or storage fixture. */
	protected function scenario() {
		switch ( $this->mode ) {
			case 'search-exact-control':
				return $this->exact_control();
			case 'search-isolation':
				return $this->search_isolation();
			case 'search-staging':
				return $this->search_staging();
			case 'search-transaction':
				return $this->search_transaction();
			case 'search-wordpress':
				return $this->search_wordpress();
			case 'search-benchmark':
				return Sqlite_Search_Benchmark::run( $this->private, (int) $this->args[0] );
		}
		return parent::scenario();
	}

	/**
	 * Compare a result to exact ordered fixture hits with the error visible on failure.
	 *
	 * @param array $pairs Expected IDs and distances.
	 * @param array|\WP_Error $result Strategy result.
	 */
	private function assert_hits( array $pairs, $result ): void {
		A::assertSame( F::hits( $pairs ), $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
	}

	/** AC-02. Confirm post 10 is within the exact cutoff but outside the SQLite probe radius. */
	private function exact_control() {
		return Sqlite_Search_Benchmark::with_stock( function ( $stock ) {
			F::probe( $stock );
			$exact = $stock->search( F::vector(), [ 'threshold' => 0.5, 'limit' => 0 ] );
			$this->assert_hits( [ [ 30, 0.125 ], [ 20, 0.1875 ], [ 10, 0.25 ], [ 40, 0.375 ] ], $exact );
			return true;
		} );
	}

	/** AC-22. Resolve the selected index across two actual WordPress sites. */
	private function search_isolation() {
		A::assertTrue( is_multisite() );
		$adapter = Sqlite_Fixture::adapter();
		F::generation( $adapter, $this->private );
		F::write( $adapter->create_index(), 11, 'post', F::vector( 0.125 ) );
		F::generation( $adapter, $this->private );
		F::write( $adapter->create_index(), 12, 'post', F::vector( 0.125 ) );
		[ $staging ] = F::generation( $adapter, $this->private, true, false );
		F::write( $adapter->get_target_index( $staging ), 13, 'post', F::vector( 0.125 ) );

		$site = wp_insert_site( [
			'domain' => WP_TESTS_DOMAIN,
			'path' => '/sqlite-search-' . bin2hex( random_bytes( 4 ) ) . '/',
			'network_id' => get_current_network_id(),
		] );
		A::assertIsInt( $site );
		$registry = new Registry();
		$other = null;
		$options = [ 'threshold' => 0.5, 'limit' => 0 ];
		try {
			switch_to_blog( $site );
			try {
				F::generation( $adapter, $this->private );
				$other = $registry->resolve();
				F::write( $other, 14, 'post', F::vector( 0.125 ) );
			} finally {
				restore_current_blog();
			}
			$this->assert_hits( [ [ 12, 0.125 ] ], $registry->resolve()->search( F::vector(), $options ) );
			$this->assert_hits( [ [ 14, 0.125 ] ], $other->search( F::vector(), $options ) );
		} finally {
			wp_delete_site( $site );
		}
		return true;
	}

	/** AC-23. Explicit staging and active resolution stay bound to distinct generations. */
	private function search_staging() {
		$adapter = Sqlite_Fixture::adapter();
		F::generation( $adapter, $this->private );
		$active = ( new Registry() )->resolve();
		F::write( $active, 10, 'post', F::vector( 0.125 ) );
		[ $staging ] = F::generation( $adapter, $this->private, true, false );
		$target = $adapter->get_target_index( $staging );
		F::write( $target, 20, 'post', F::vector( 0.25 ) );
		$staging_result = $target->search( F::vector() );
		$active_result = $active->search( F::vector() );
		$this->assert_hits( [ [ 20, 0.25 ] ], $staging_result );
		$this->assert_hits( [ [ 10, 0.125 ] ], $active_result );
		return true;
	}

	/** AC-24. SQLite search stays independent of an existing WordPress transaction. */
	private function search_transaction() {
		global $wpdb;
		F::generation( Sqlite_Fixture::adapter(), $this->private );
		$index = ( new Registry() )->resolve();
		F::shared( $index );
		$table = $wpdb->prefix . 'sqlite_search_scratch_' . bin2hex( random_bytes( 4 ) );
		A::assertNotFalse( $wpdb->query( "CREATE TABLE $table (id INT PRIMARY KEY) ENGINE=InnoDB" ) );
		$queries = [];
		$capture = static function ( $sql ) use ( &$queries ) {
			$queries[] = $sql;
			return $sql;
		};
		try {
			A::assertNotFalse( $wpdb->query( 'START TRANSACTION' ) );
			A::assertSame( 1, $wpdb->query( "INSERT INTO $table (id) VALUES (1)" ) );
			add_filter( 'query', $capture );
			try {
				$result = $index->search( F::vector(), [ 'threshold' => 0.5, 'limit' => 3 ] );
			} finally {
				remove_filter( 'query', $capture );
				$wpdb->query( 'ROLLBACK' );
			}
			A::assertSame( [], $queries );
			A::assertSame( 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM $table" ) );
			$this->assert_hits( [ [ 10, 0.125 ], [ 20, 0.125 ], [ 30, 0.25 ] ], $result );
		} finally {
			$wpdb->query( "DROP TABLE $table" );
		}
		return true;
	}

	/** AC-25. Observe actual SQLite calls and both fallback paths through pre_get_posts. */
	private function search_wordpress() {
		$adapter = Sqlite_Fixture::adapter();
		[ $generation, $file ] = F::generation( $adapter, $this->private );
		$index = ( new Registry() )->resolve();
		$plugin = Plugin::instance();
		$previous_settings = get_option( $plugin->slug() );
		update_option( $plugin->slug(), [ 'api_key' => Secret_Box::encrypt( 'sqlite-search-fixture' ), 'strictness' => '0.45', 'limit' => '4', 'mode' => 'all' ] );
		$plugin->settings = new Settings();
		$plugin->data = new class extends Data {
			/**
			 * Supply a controlled embedding without an external call.
			 *
			 * @param array $inputs Query strings.
			 * @return array One fixture embedding per input.
			 */
			public function get_embeddings( array $inputs, $dimension = null ) {
				return array_fill( 0, count( $inputs ), F::vector() );
			}
		};
		$spy = new class( $index ) {
			/** @var object Resolved SQLite strategy. */
			private $index;
			/** @var array Forwarded input pairs. */
			public $calls = [];

			/** @param object $index Strategy that receives observed calls. */
			public function __construct( $index ) {
				$this->index = $index;
			}

			/**
			 * Observe and forward a search on the active generation.
			 *
			 * @param array $embedding Query vector.
			 * @param array $options Retrieval options.
			 * @return array|\WP_Error SQLite result.
			 */
			public function search( array $embedding, array $options = [] ) {
				$this->calls[] = [ $embedding, $options ];
				return $this->index->search( $embedding, $options );
			}

			/** @return int|null|\WP_Error The strategy's dimension, for the embedding status (API-002). */
			public function get_dimension() {
				return $this->index->get_dimension();
			}

			/** @return bool|\WP_Error */
			public function is_complete() {
				return $this->index->is_complete();
			}
		};
		$plugin->vector_index = new class( $spy ) extends Registry {
			/** @var object Spy forwarding to the resolved active strategy. */
			private $spy;

			/** @param object $spy Forwarding search spy. */
			public function __construct( $spy ) {
				$this->spy = $spy;
			}

			/** @return object Forwarding spy for the real active strategy. */
			public function resolve() {
				return $this->spy;
			}
		};
		$errors = [];
		$listener = static function ( $error ) use ( &$errors ) {
			$errors[] = $error;
		};
		$keyword = 'sqlitekeyword' . bin2hex( random_bytes( 3 ) );
		$posts = [];
		wp_set_current_user( 0 );
		add_action( 'jet-ai-search/search-failed', $listener );
		try {
			foreach ( [ $keyword, 'Distance quarter', 'Distance eighth' ] as $title ) {
				$id = wp_insert_post( [ 'post_title' => $title, 'post_status' => 'publish' ], true );
				A::assertIsInt( $id );
				$posts[] = $id;
			}
			F::write( $index, $posts[1], 'post', F::vector( 0.25 ) );
			F::write( $index, $posts[2], 'post', F::vector( 0.125 ) );
			$args = [ 's' => $keyword, 'post_type' => 'post', 'fields' => 'ids', 'posts_per_page' => 10 ];
			$ranked = ( new \WP_Query( $args ) )->posts;
			$ranking_errors = $errors;
			$db = Sqlite_Fixture::db( $file );
			$plane = $db->query( 'SELECT coordinates FROM planes WHERE plane_set = 0 AND plane_index = 0' )->fetchColumn();
			$db->exec( 'DELETE FROM planes WHERE plane_set = 0 AND plane_index = 0' );
			$error_hits = ( new \WP_Query( $args ) )->posts;
			$last_error = $plugin->search_handler->get_last_error();
			$error_calls = array_slice( $errors, count( $ranking_errors ) );
			$restore = $db->prepare( 'INSERT INTO planes (plane_set, plane_index, coordinates) VALUES (0, 0, ?)' );
			$restore->bindValue( 1, $plane, \PDO::PARAM_LOB );
			$restore->execute();
			A::assertTrue( $index->clear() );
			$empty_hits = ( new \WP_Query( $args ) )->posts;

			$expected_call = [ F::vector(), [ 'post_types' => [ 'post' ], 'threshold' => 0.45, 'limit' => 4 ] ];
			A::assertSame( array_fill( 0, 3, $expected_call ), $spy->calls );
			A::assertSame( [ $posts[0] ], array_map( 'intval', $error_hits ) );
			A::assertCount( 1, $error_calls );
			A::assertSame( $error_calls[0], $last_error );
			Sqlite_Fixture::error( $last_error, $generation );
			A::assertSame( [ $posts[2], $posts[1] ], array_map( 'intval', $ranked ), 'WordPress did not return the SQLite hits in rank order.' );
			A::assertSame( [], $ranking_errors );
			A::assertSame( $error_calls, $errors );
			A::assertSame( [ $posts[0] ], array_map( 'intval', $empty_hits ) );
			A::assertNull( $plugin->search_handler->get_last_error() );
		} finally {
			remove_action( 'jet-ai-search/search-failed', $listener );
			foreach ( $posts as $id ) {
				wp_delete_post( $id, true );
			}
			if ( false === $previous_settings ) {
				delete_option( $plugin->slug() );
			} else {
				update_option( $plugin->slug(), $previous_settings );
			}
		}
		return true;
	}
}
