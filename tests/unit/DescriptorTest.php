<?php
namespace JET_AI_Search\Tests\Unit;

use JET_AI_Search\Plugin;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * AC-01 Registered descriptor.
 */
class DescriptorTest extends TestCase {

	public function test_admin_snapshot_lists_mysql_vector_with_its_descriptor() {

		$snapshot = Plugin::instance()->vector_index->get_admin_snapshot();
		$rows     = array_values( array_filter( $snapshot['adapters'], function ( $row ) {
			return 'mysql_vector' === $row['id'];
		} ) );

		$this->assertCount( 1, $rows );
		$row = $rows[0];

		$this->assertTrue( $row['implemented'], 'mysql_vector must be implemented' );
		$this->assertSame( 'MySQL native vector storage (MySQL 9+)', $row['name'] );
		$this->assertNotSame( '', trim( $row['description'] ) );
		$this->assertIsArray( $row['setup'] );

		$setup = implode( "\n", $row['setup'] );

		$this->assertStringContainsString( 'MySQL 9.0', $setup );
		$this->assertStringContainsString( 'DISTANCE()', $setup );
		$this->assertStringContainsString( 'Community', $setup );
		$this->assertMatchesRegularExpression( '/HeatWave|MySQL AI/', $setup );

		foreach ( [ 'SELECT', 'INSERT', 'UPDATE', 'DELETE', 'CREATE' ] as $privilege ) {
			$this->assertMatchesRegularExpression( '/\b' . $privilege . '\b/', $setup, "Setup must name the $privilege privilege" );
		}

	}

	public function test_setup_names_exactly_the_privileges_the_probe_checks() {

		$adapter = Plugin::instance()->vector_index->get( 'mysql_vector' );
		$this->assertNotNull( $adapter );

		$setup = implode( "\n", $adapter->get_setup_instructions() );

		foreach ( $adapter->get_required_privileges() as $privilege ) {
			$this->assertMatchesRegularExpression( '/\b' . $privilege . '\b/', $setup );
		}

	}

}
