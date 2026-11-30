<?php
namespace JET_AI_Search\Tests\Integration;

use JET_AI_Search\Tests\Mysql_Test_Case;
use JET_AI_Search\Vector_Index\Adapters\Mysql_Vector\Adapter;

/**
 * AC-23 Saved distance capability on MySQL Community 9.x.
 */
class CapabilityTest extends Mysql_Test_Case {

	public function test_prepare_saves_community_capability() {

		$this->assertFalse( get_option( Adapter::CAPABILITIES_OPTION ) );
		$this->assertIsInt( $this->adapter()->prepare_target() );

		$saved = get_option( Adapter::CAPABILITIES_OPTION );
		$this->assertSame( $this->db->db_server_info(), $saved['server_version'] );
		$this->assertFalse( $saved['distance'] );

	}

	public function test_changed_server_version_is_detected_again() {

		$this->make_live();
		update_option( Adapter::CAPABILITIES_OPTION, [ 'server_version' => '9.0.0-old', 'distance' => true, 'checked_at' => 1 ] );

		$index = $this->adapter()->create_index();

		$saved = get_option( Adapter::CAPABILITIES_OPTION );
		$this->assertSame( $this->db->db_server_info(), $saved['server_version'] );
		$this->assertFalse( $saved['distance'] );
		$this->assertSame( $saved, $index->get_capabilities() );

	}

}
