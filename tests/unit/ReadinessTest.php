<?php
namespace JET_AI_Search\Tests\Unit;

use JET_AI_Search\Tests\Fake_Wpdb;
use JET_AI_Search\Tests\Tidb_Test_Case;
use JET_AI_Search\Vector_Index\Adapters\Mysql_Vector\Adapter;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * AC-06 Readiness status, for answers a real cluster cannot be made to give on demand.
 */
class ReadinessTest extends TestCase {

	/**
	 * A just-prepared generation 3 of site wptests_: metadata row and table exist.
	 *
	 * @return Fake_Wpdb
	 */
	private function prepared() {
		$db = ProbeTest::capable();
		$db->on( '/jet_ai_vec_meta/', [ [
				'generation'     => '3',
				'schema_version' => '1',
				'model'          => 'text-embedding-ada-002',
				'dimension'      => '1536',
				'state'          => 'staging',
			] ] )
			->on( '/SHOW TABLES LIKE/', function ( $sql ) {
				return false !== strpos( str_replace( '\\', '', $sql ), 'jet_ai_vec_g3' ) ? [ [ 't' => 'wptests_jet_ai_vec_g3' ] ] : [ [ 't' => 'wptests_jet_ai_vec_meta' ] ];
			} )
			->on( '/TIFLASH_REPLICA/', [ [ 'AVAILABLE' => '1', 'PROGRESS' => '1' ] ] )
			->on( '/TIFLASH_INDEXES/', [ [ 'ERROR_MESSAGE' => '', 'ROWS_STABLE_NOT_INDEXED' => '0' ] ] )
			->on( '/^EXPLAIN/', [ [ 'operator info' => 'keep order:false, annIndex:L2(embedding..[0], limit:32)' ] ] );
		return $db;
	}

	public function test_pending_with_progress_while_replica_unavailable_and_never_failed_by_time() {

		$db = $this->prepared()->on( '/TIFLASH_REPLICA/', [ [ 'AVAILABLE' => '0', 'PROGRESS' => '0.4' ] ] );
		$adapter = new Adapter( $db );

		// The status has no clock input: repeated checks over any span stay pending.
		for ( $i = 0; $i < 3; $i++ ) {
			$status = $adapter->get_target_status( 3 );
			$this->assertSame( 'pending', $status['status'] );
			$this->assertStringContainsString( '40%', $status['progress'] );
		}

	}

	public function test_ready_while_index_build_still_has_unindexed_rows() {
		$db = $this->prepared()->on( '/TIFLASH_INDEXES/', [ [ 'ERROR_MESSAGE' => '', 'ROWS_STABLE_NOT_INDEXED' => '1000' ] ] );
		$this->assertSame( 'ready', ( new Adapter( $db ) )->get_target_status( 3 )['status'] );
	}

	public function test_pending_when_plan_does_not_use_the_ann_index() {
		$db = $this->prepared()->on( '/^EXPLAIN/', [ [ 'operator info' => 'keep order:false' ] ] );
		$this->assertSame( 'pending', ( new Adapter( $db ) )->get_target_status( 3 )['status'] );
	}

	public function test_failed_on_index_build_error_with_safe_reason() {

		$raw = 'raw-server-error: vector index build failed at segment 7';
		$db  = $this->prepared()->on( '/TIFLASH_INDEXES/', [ [ 'ERROR_MESSAGE' => $raw, 'ROWS_STABLE_NOT_INDEXED' => '5' ] ] );

		$status = ( new Adapter( $db ) )->get_target_status( 3 );

		$this->assertSame( 'failed', $status['status'] );
		Tidb_Test_Case::assertSafeMessage( $status['reason'], [ $raw ] );
		$this->assertInstanceOf( \WP_Error::class, $status['error'] );
		$this->assertStringContainsString( $raw, wp_json_encode( $status['error']->get_error_data() ) );

	}

	public function test_failed_when_metadata_missing() {
		$db = $this->prepared()->on( '/jet_ai_vec_meta/', [] );
		$this->assertSame( 'failed', ( new Adapter( $db ) )->get_target_status( 3 )['status'] );
	}

}
