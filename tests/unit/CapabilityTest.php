<?php
namespace JET_AI_Search\Tests\Unit;

use JET_AI_Search\Tests\Fake_Error;
use JET_AI_Search\Vector_Index\Adapters\Mysql_Vector\Adapter;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * AC-23 Saved distance capability, with scripted DISTANCE() answers.
 */
class CapabilityTest extends TestCase {

	protected function tear_down() {
		delete_option( Adapter::CAPABILITIES_OPTION );
		parent::tear_down();
	}

	public function test_working_distance_is_detected() {
		$db = ProbeTest::capable()->on( '/DISTANCE\(/', [ [ 'd' => '5' ] ] );
		$this->assertTrue( ( new Adapter( $db ) )->detect_capabilities()['distance'] );
	}

	public function test_missing_or_wrong_distance_is_not_detected() {
		$missing = ProbeTest::capable()->on( '/DISTANCE\(/', new Fake_Error( 'FUNCTION DISTANCE does not exist' ) );
		$wrong   = ProbeTest::capable()->on( '/DISTANCE\(/', [ [ 'd' => '25' ] ] );
		$this->assertFalse( ( new Adapter( $missing ) )->detect_capabilities()['distance'] );
		$this->assertFalse( ( new Adapter( $wrong ) )->detect_capabilities()['distance'] );
	}

	public function test_detection_is_read_only() {
		$db = ProbeTest::capable()->on( '/DISTANCE\(/', [ [ 'd' => '5' ] ] );
		( new Adapter( $db ) )->detect_capabilities();
		$this->assertSame( [], $db->queries_matching( '/^\s*(CREATE|ALTER|DROP|INSERT|UPDATE|DELETE)\b/i' ) );
	}

	public function test_current_record_is_reused_without_detection() {

		$db = ReadinessTest::generation( 'live' )->on( '/DISTANCE\(/', [ [ 'd' => '5' ] ] );
		update_option( Adapter::CAPABILITIES_OPTION, [ 'server_version' => $db->db_server_info(), 'distance' => true, 'checked_at' => 1 ] );

		$index = ( new Adapter( $db ) )->create_index();

		$this->assertSame( [], $db->queries_matching( '/DISTANCE\(/' ) );
		$this->assertTrue( $index->get_capabilities()['distance'] );

	}

	public function test_record_of_another_server_version_is_detected_again_and_saved() {

		$db = ReadinessTest::generation( 'live' )->on( '/DISTANCE\(/', [ [ 'd' => '5' ] ] );
		update_option( Adapter::CAPABILITIES_OPTION, [ 'server_version' => '9.0.0-old', 'distance' => false, 'checked_at' => 1 ] );

		$index = ( new Adapter( $db ) )->create_index();

		$this->assertCount( 1, $db->queries_matching( '/DISTANCE\(/' ) );
		$this->assertTrue( $index->get_capabilities()['distance'] );
		$saved = get_option( Adapter::CAPABILITIES_OPTION );
		$this->assertSame( $db->db_server_info(), $saved['server_version'] );
		$this->assertTrue( $saved['distance'] );

	}

}
