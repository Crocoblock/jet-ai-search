<?php
namespace JET_AI_Search\Tests;

use JET_AI_Search\Vector_Index\Adapters\Mysql_Vector\Adapter;
use JET_AI_Search\Vector_Index\Registry;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Base class for integration tests on the disposable MySQL 9 server.
 *
 * Deliberately not WP_UnitTestCase: that class wraps each test in a transaction and turns
 * CREATE TABLE into temporary tables, which hides DDL and other connections.
 * Each test gets its own table prefix (its own "site") and drops its tables afterwards.
 */
abstract class Mysql_Test_Case extends TestCase {

	/**
	 * @var string
	 */
	protected $prefix;

	/**
	 * @var \wpdb Connection of this test's site.
	 */
	protected $db;

	/**
	 * @var string[] Prefixes to drop in tear_down.
	 */
	protected $prefixes = [];

	protected function set_up() {
		parent::set_up();
		$this->prefix = $this->new_prefix();
		$this->db     = Test_DB::connect( $this->prefix );
		delete_option( Registry::ACTIVE_OPTION );
		delete_option( Adapter::CAPABILITIES_OPTION );
	}

	protected function tear_down() {
		foreach ( $this->prefixes as $prefix ) {
			Test_DB::drop_prefix_tables( $this->db, $prefix );
		}
		delete_option( Registry::ACTIVE_OPTION );
		delete_option( Adapter::CAPABILITIES_OPTION );
		parent::tear_down();
	}

	/**
	 * A fresh site prefix that is dropped after the test.
	 *
	 * @return string
	 */
	protected function new_prefix() {
		$prefix           = 'jt' . substr( md5( uniqid( '', true ) ), 0, 8 ) . '_';
		$this->prefixes[] = $prefix;
		return $prefix;
	}

	/**
	 * Adapter bound to a connection (default: this test's site).
	 *
	 * @param  \wpdb|null $db
	 * @return Adapter
	 */
	protected function adapter( $db = null ) {
		return new Adapter( $db ? $db : $this->db );
	}

	/**
	 * Poll readiness until it is ready, failing the test after $timeout seconds.
	 *
	 * @param Adapter $adapter
	 * @param int     $target
	 * @param int     $timeout
	 * @return array Last status.
	 */
	protected function wait_ready( Adapter $adapter, $target, $timeout = 30 ) {

		$until = time() + $timeout;

		do {
			$status = $adapter->get_target_status( $target );
			if ( 'ready' === $status['status'] ) {
				return $status;
			}
			$this->assertNotSame( 'failed', $status['status'], 'Readiness failed: ' . ( $status['reason'] ?? '' ) );
			sleep( 2 );
		} while ( time() < $until );

		$this->fail( 'Target did not become ready within ' . $timeout . 's: ' . wp_json_encode( $status ) );

	}

	/**
	 * Prepare, wait and activate a generation; returns the live strategy.
	 *
	 * @param  Adapter|null $adapter
	 * @return \JET_AI_Search\Vector_Index\Index_Interface
	 */
	protected function make_live( $adapter = null ) {

		$adapter = $adapter ? $adapter : $this->adapter();
		$target  = $adapter->prepare_target();

		$this->assertIsInt( $target, is_wp_error( $target ) ? $target->get_error_message() . ' ' . wp_json_encode( $target->get_error_data() ) : '' );
		$this->wait_ready( $adapter, $target );
		$this->assertTrue( $adapter->activate_target( $target ) );

		$index = $adapter->create_index();
		$this->assertNotWPError( $index );

		return $index;

	}

	/**
	 * Name of the fragment table of a generation, from the metadata table.
	 *
	 * @param  int        $generation
	 * @param  \wpdb|null $db
	 * @param  string     $prefix
	 * @return string
	 */
	protected function generation_table( $generation, $db = null, $prefix = null ) {
		$prefix = $prefix ? $prefix : $this->prefix;
		return $prefix . 'jet_ai_vec_g' . (int) $generation;
	}

	/**
	 * Metadata rows of a site, keyed by generation.
	 *
	 * @param  \wpdb|null  $db
	 * @param  string|null $prefix
	 * @return array
	 */
	protected function metadata( $db = null, $prefix = null ) {
		$db     = $db ? $db : $this->db;
		$prefix = $prefix ? $prefix : $this->prefix;
		$rows   = $db->get_results( "SELECT * FROM `{$prefix}jet_ai_vec_meta` ORDER BY generation", ARRAY_A );
		$result = [];
		foreach ( (array) $rows as $row ) {
			$result[ (int) $row['generation'] ] = $row;
		}
		return $result;
	}

	/**
	 * Raw rows of a generation table, for fixtures that bypass the strategy.
	 *
	 * @param  string     $table
	 * @param  \wpdb|null $db
	 * @return array
	 */
	protected function raw_rows( $table, $db = null ) {
		$db = $db ? $db : $this->db;
		return (array) $db->get_results( "SELECT post_id, ordinal, source, post_title, post_url, fragment, HEX(embedding) AS embedding FROM `$table` ORDER BY post_id, ordinal", ARRAY_A );
	}

	/**
	 * Assert that an export holds exactly $set for $post_id: same count, order, metadata,
	 * and float32-equal embeddings.
	 *
	 * @param array $fragments Exported fragments of one post.
	 * @param array $set       Submitted fragments.
	 * @param int   $post_id
	 */
	protected function assertFragmentsEqual( array $fragments, array $set, $post_id ) {

		$this->assertCount( count( $set ), $fragments, "Post $post_id fragment count" );

		foreach ( array_values( $set ) as $i => $expected ) {
			$actual = $fragments[ $i ];
			$this->assertSame( $post_id, $actual['post_id'] );
			$this->assertSame( $expected['post_title'], $actual['post_title'] );
			$this->assertSame( $expected['post_url'], $actual['post_url'] );
			$this->assertSame( $expected['fragment'], $actual['fragment'] );
			$this->assertSame( $expected['source'], $actual['source'] );
			$this->assertCount( Vectors::D, $actual['embedding'] );
			$this->assertSame( Vectors::f32_all( $expected['embedding'] ), $actual['embedding'], "Post $post_id fragment $i embedding" );
		}

	}

	/**
	 * Assert that post $post_id currently holds exactly $set in $index.
	 *
	 * @param \JET_AI_Search\Vector_Index\Index_Interface $index
	 * @param int   $post_id
	 * @param array $set
	 */
	protected function assertPostHolds( $index, $post_id, array $set ) {
		$batch = $index->read_post_batch( $post_id - 1, 1 );
		$this->assertNotWPError( $batch );
		$this->assertArrayHasKey( $post_id, $batch['posts'], "Post $post_id missing from export" );
		$this->assertFragmentsEqual( $batch['posts'][ $post_id ], $set, $post_id );
	}

	/**
	 * Assert a WP_Error.
	 *
	 * @param mixed  $value
	 * @param string $message
	 */
	protected function assertWPError( $value, $message = '' ) {
		$this->assertInstanceOf( \WP_Error::class, $value, $message ? $message : 'Expected a WP_Error, got ' . wp_json_encode( $value ) );
	}

	/**
	 * Assert not a WP_Error, showing its message otherwise.
	 *
	 * @param mixed $value
	 */
	protected function assertNotWPError( $value ) {
		$this->assertNotInstanceOf( \WP_Error::class, $value, is_wp_error( $value ) ? $value->get_error_message() . ' ' . wp_json_encode( $value->get_error_data() ) : '' );
	}

	/**
	 * AC-21: a message safe to show. No SQL, table names, credentials or raw server errors.
	 *
	 * @param string   $message
	 * @param string[] $forbidden Extra fragments that must not appear (raw error text, table names).
	 */
	public static function assertSafeMessage( $message, array $forbidden = [] ) {
		self::assertNotSame( '', trim( $message ), 'Message must not be empty' );
		self::assertDoesNotMatchRegularExpression( '/\b(SELECT|INSERT|UPDATE|DELETE|CREATE|ALTER|DROP|TRUNCATE|EXPLAIN|SHOW)\s+[A-Z`(*]/', $message, 'Message contains SQL' );
		self::assertDoesNotMatchRegularExpression( '/jet_ai_vec|wptests_|jt[0-9a-f]{8}_/', $message, 'Message contains a table name' );
		self::assertDoesNotMatchRegularExpression( '/password|Error \d{4}|ERROR \d{4}|Injected failure|SQLSTATE/i', $message, 'Message contains credentials or raw server error text' );
		foreach ( $forbidden as $fragment ) {
			if ( '' !== $fragment ) {
				self::assertStringNotContainsString( $fragment, $message );
			}
		}
	}

	/**
	 * AC-21 for storage failures: safe message plus the raw server error in data.
	 *
	 * @param \WP_Error $error
	 */
	protected function assertStorageError( $error ) {
		$this->assertWPError( $error );
		self::assertSafeMessage( $error->get_error_message() );
		$data = $error->get_error_data();
		$this->assertIsArray( $data );
		$this->assertSame( 'mysql_vector', $data['backend'] ?? null );
		$this->assertArrayHasKey( 'generation', $data );
		$this->assertNotEmpty( $data['db_error'] ?? '', 'Raw server error must be in the error data' );
	}

}
