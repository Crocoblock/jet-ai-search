<?php
namespace JET_AI_Search\Tests\Unit;

use JET_AI_Search\Tests\Fake_Error;
use JET_AI_Search\Tests\Fake_Wpdb;
use JET_AI_Search\Tests\Mysql_Test_Case;
use JET_AI_Search\Tests\Search_Fixtures as F;
use JET_AI_Search\Tests\Vectors;
use JET_AI_Search\Vector_Index\Adapters\Mysql_Vector\Adapter;
use JET_AI_Search\Vector_Index\Adapters\Mysql_Vector\Index;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Search routing, preparation and failure behavior at the wpdb boundary.
 */
class NativeVectorSearchTest extends TestCase {

	/** Restore the disposable site's capability option. */
	protected function tear_down() {
		delete_option( Adapter::CAPABILITIES_OPTION );
		parent::tear_down();
	}

	/** AC-01: the separated page hit is consumed directly from the native ranking statement. */
	public function test_sql_ranking_consumes_the_prepared_hit() {
		$db = new class extends Fake_Wpdb {
			/** @var array Ranking preparation template and arguments. */
			public $ranking;

			/**
			 * Capture preparation inputs before wpdb escapes them.
			 *
			 * @param string $query SQL template.
			 * @param mixed ...$args Values supplied to prepare().
			 * @return string|void Prepared SQL.
			 */
			public function prepare( $query, ...$args ) {
				if ( false !== strpos( $query, 'DISTANCE(' ) ) {
					$this->ranking = [ $query, is_array( $args[0] ) ? $args[0] : $args ];
				}
				return parent::prepare( $query, ...$args );
			}
		};
		$db->on( '/DISTANCE\(/', [ [ 'post_id' => '30', 'distance' => '0.25' ] ] );
		$saved = [ 'server_version' => $db->db_server_info(), 'distance' => true, 'checked_at' => 1 ];
		update_option( Adapter::CAPABILITIES_OPTION, $saved );
		$index = new Index( $db, [ 'generation' => 3, 'dimension' => Vectors::D ], null, $saved );

		$result = $index->search( F::vector(), [ 'post_types' => [ 'page' ], 'threshold' => 0.5, 'limit' => 2 ] );

		$this->assertCount( 1, $db->queries_matching( '/DISTANCE\(/' ) );
		$this->assertSame( [], $db->queries_matching( '/^\s*SELECT.*HEX\(embedding\)/is' ) );
		$this->assertStringContainsString( "'EUCLIDEAN'", $db->ranking[0] );
		$this->assertContains( 'page', $db->ranking[1] );
		$decoded = [];
		foreach ( $db->ranking[1] as $argument ) {
			if ( is_string( $argument ) && '[' === substr( $argument, 0, 1 ) ) {
				$decoded = json_decode( $argument, true );
				break;
			}
		}
		$this->assertCount( Vectors::D, $decoded );
		foreach ( $decoded as $coordinate ) {
			$this->assertTrue( is_int( $coordinate ) || is_float( $coordinate ) );
			$this->assertEquals( 0, $coordinate );
		}
		$this->assertSame( F::hits( [ 30 => 0.25 ] ), $result );
		$this->assertSame( $saved, get_option( Adapter::CAPABILITIES_OPTION ) );
	}

	/** AC-02: false and missing capability records use only native-byte reads. */
	public function test_php_ranking_uses_native_bytes_without_detection() {
		foreach ( [ [ 'distance' => false ], [] ] as $capabilities ) {
			$db = new Fake_Wpdb();
			$db->on( '/^\s*SELECT.*HEX\(embedding\)/is', [ [
				'post_id' => '10',
				'ordinal' => '0',
				'embedding' => bin2hex( pack( 'g*', ...F::vector( 0.125 ) ) ),
			] ] );
			$index = new Index( $db, [ 'generation' => 3, 'dimension' => Vectors::D ], null, $capabilities );
			$result = $index->search( F::vector() );
			$this->assertCount( 1, $db->queries_matching( '/^\s*SELECT.*HEX\(embedding\)/is' ) );
			$this->assertSame( [], $db->queries_matching( '/DISTANCE\(/' ) );
			$this->assertSame( F::hits( [ 10 => 0.125 ] ), $result );
		}
	}

	/** AC-07: reject incorrect dimensions, nonnumeric values and out-of-range coordinates before SQL. */
	public function test_invalid_query_embedding_is_rejected_without_sql() {
		$query = F::vector();
		$invalid = [ array_slice( $query, 1 ), array_merge( $query, [ 0 ] ) ];
		foreach ( [ NAN, INF, -INF, 1e39, '0.125', false, null, [] ] as $coordinate ) {
			$invalid[] = array_replace( $query, [ 2 => $coordinate ] );
		}
		foreach ( [ false, true ] as $native ) {
			$db = new Fake_Wpdb();
			$index = new Index( $db, [ 'generation' => 3, 'dimension' => Vectors::D ], null, [ 'distance' => $native ] );
			foreach ( $invalid as $embedding ) {
				$this->assertInstanceOf( \WP_Error::class, $index->search( $embedding ) );
			}
			$this->assertSame( [], $db->log );
			$this->assertSame( [], $index->search( $query ) );
		}
	}

	/** AC-12: a valid hit followed by malformed hex or non-finite bytes yields only an error. */
	public function test_corrupt_bytes_fail_both_ranking_paths() {
		foreach ( [ str_repeat( 'zz', 4 * Vectors::D ), bin2hex( pack( 'g*', ...F::vector( INF ) ) ) ] as $corrupt ) {
			foreach ( [ false, true ] as $native ) {
				$db = new Fake_Wpdb();
				$db->on( '/DISTANCE\(/', [ [ 'status' => 'verify' ] ] );
				$db->on( '/^\s*SELECT.*HEX\(embedding\)/is', [ [
					'post_id' => '10', 'ordinal' => '0', 'embedding' => bin2hex( pack( 'g*', ...F::vector( 0.125 ) ) ),
				], [
					'post_id' => '10', 'ordinal' => '1', 'embedding' => $corrupt,
				] ] );
				$index = new Index( $db, [ 'generation' => 3, 'dimension' => Vectors::D ], null, [ 'distance' => $native ] );
				$result = $index->search( F::vector() );
				$this->assertCount( 1, $db->queries_matching( '/^\s*SELECT.*HEX\(embedding\)/is' ) );
				$this->assertInstanceOf( \WP_Error::class, $result );
			}
		}
	}

	/** AC-14, AC-21: a failed ranking query is ranked in PHP, and later resolutions stay on PHP without probing. */
	public function test_sql_failure_falls_back_to_php_and_disables_native_ranking() {
		$db = ReadinessTest::generation( 'live' );
		$db->on( '/DISTANCE\(/', new Fake_Error( 'Injected failure: ranking statement rejected' ) );
		$db->on( '/^\s*SELECT.*HEX\(embedding\)/is', [ [
			'post_id' => '10', 'ordinal' => '0', 'embedding' => bin2hex( pack( 'g*', ...F::vector( 0.375 ) ) ),
		] ] );
		update_option( Adapter::CAPABILITIES_OPTION, [ 'server_version' => $db->db_server_info(), 'distance' => true, 'checked_at' => 1 ] );
		$adapter = new Adapter( $db );

		$result = $adapter->create_index()->search( F::vector( 0.25 ) );

		$this->assertSame( F::hits( [ 10 => 0.125 ] ), $result );
		$this->assertCount( 1, $db->queries_matching( '/DISTANCE\(/' ) );
		$this->assertCount( 1, $db->queries_matching( '/^\s*SELECT.*HEX\(embedding\)/is' ) );
		$this->assertCount( 2, $db->queries_matching( '/^START TRANSACTION READ ONLY/' ) );
		$saved = get_option( Adapter::CAPABILITIES_OPTION );
		$this->assertSame( [ $db->db_server_info(), false, true ], [ $saved['server_version'], $saved['distance'], $saved['ranking_failed'] ] );

		$next = $adapter->create_index();
		$this->assertSame( F::hits( [ 10 => 0.125 ] ), $next->search( F::vector( 0.25 ) ) );
		$this->assertCount( 1, $db->queries_matching( '/DISTANCE\(/' ), 'No probe and no ranking statement after the failure' );
	}

	/** AC-13, AC-22: when the PHP retry also fails, the error is safe and native ranking stays off. */
	public function test_failed_retry_after_sql_failure_preserves_safe_diagnostics() {
		$db = ReadinessTest::generation( 'live' );
		$raw = "Injected failure: SELECT from wptests_jet_ai_vec_g3, password=test, vector=[0.25,0]";
		$db->on( '/DISTANCE\(/', new Fake_Error( 'Injected failure: ranking statement rejected' ) );
		$db->on( '/^\s*SELECT.*HEX\(embedding\)/is', new Fake_Error( $raw ) );
		update_option( Adapter::CAPABILITIES_OPTION, [ 'server_version' => $db->db_server_info(), 'distance' => true, 'checked_at' => 1 ] );

		$result = ( new Adapter( $db ) )->create_index()->search( F::vector( 0.25 ) );

		$this->assertInstanceOf( \WP_Error::class, $result );
		Mysql_Test_Case::assertSafeMessage( $result->get_error_message(), [ $raw, '[0.25,0]' ] );
		$data = $result->get_error_data();
		$this->assertSame( [ 'mysql_vector', 3, $raw ], [ $data['backend'], $data['generation'], $data['db_error'] ] );
		$this->assertFalse( get_option( Adapter::CAPABILITIES_OPTION )['distance'] );
	}

	/** AC-15: an unsafe site prefix is rejected before it reaches SQL. */
	public function test_unsafe_prefix_is_rejected_without_sql() {
		$db = new Fake_Wpdb( 'invalid`prefix_' );
		$index = ( new Adapter( $db ) )->create_index();
		$this->assertSame( 'jet_ai_search_vector_unavailable', $index->search( F::vector() )->get_error_code() );
		$this->assertSame( [], $db->log );
	}

}
