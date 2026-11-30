<?php
namespace JET_AI_Search\Tests\Unit;

use JET_AI_Search\Tests\Fake_Wpdb;
use JET_AI_Search\Tests\Mysql_Test_Case;
use JET_AI_Search\Vector_Index\Adapters\Mysql_Vector\Adapter;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * AC-06 Readiness status, with scripted metadata and table answers.
 */
class ReadinessTest extends TestCase {

	/**
	 * Generation 3 of site wptests_ with the given metadata state; its table exists unless told otherwise.
	 *
	 * @param  string $state
	 * @param  bool   $table_exists
	 * @return Fake_Wpdb
	 */
	public static function generation( $state = 'staging', $table_exists = true ) {
		$db = ProbeTest::capable();
		$db->on( '/jet_ai_vec_meta/', [ [
				'generation'     => '3',
				'schema_version' => '1',
				'model'          => 'text-embedding-ada-002',
				'dimension'      => '1536',
				'state'          => $state,
			] ] )
			->on( '/SHOW TABLES LIKE/', function ( $sql ) use ( $table_exists ) {
				$sql = str_replace( '\\', '', $sql );
				if ( false !== strpos( $sql, 'jet_ai_vec_g3' ) ) {
					return $table_exists ? [ [ 't' => 'wptests_jet_ai_vec_g3' ] ] : [];
				}
				return false !== strpos( $sql, 'jet_ai_vec_meta' ) ? [ [ 't' => 'wptests_jet_ai_vec_meta' ] ] : [];
			} );
		return $db;
	}

	public function test_ready_once_metadata_and_table_exist_and_stays_ready() {
		$adapter = new Adapter( self::generation() );
		for ( $i = 0; $i < 3; $i++ ) {
			$this->assertSame( 'ready', $adapter->get_target_status( 3 )['status'] );
		}
	}

	public function test_failed_when_table_missing_with_safe_reason() {

		$status = ( new Adapter( self::generation( 'staging', false ) ) )->get_target_status( 3 );

		$this->assertSame( 'failed', $status['status'] );
		Mysql_Test_Case::assertSafeMessage( $status['reason'] );
		$this->assertInstanceOf( \WP_Error::class, $status['error'] );

	}

	public function test_failed_when_metadata_missing() {
		$db = self::generation()->on( '/jet_ai_vec_meta/', [] );
		$this->assertSame( 'failed', ( new Adapter( $db ) )->get_target_status( 3 )['status'] );
	}

	public function test_failed_when_provisioning_failed() {
		$this->assertSame( 'failed', ( new Adapter( self::generation( 'failed' ) ) )->get_target_status( 3 )['status'] );
	}

}
