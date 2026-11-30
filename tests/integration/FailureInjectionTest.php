<?php
namespace JET_AI_Search\Tests\Integration;

use JET_AI_Search\Tests\Failing_Wpdb;
use JET_AI_Search\Tests\Test_DB;
use JET_AI_Search\Tests\Mysql_Test_Case;
use JET_AI_Search\Tests\Vectors;

/**
 * Injected storage failures on the real cluster: AC-12, AC-14 and AC-15 failure paths, AC-21 data.
 */
class FailureInjectionTest extends Mysql_Test_Case {

	/**
	 * @var Failing_Wpdb
	 */
	protected $db;

	protected function set_up() {
		parent::set_up();
		$this->db = Test_DB::connect( $this->prefix, null, Failing_Wpdb::class );
	}

	public function test_ac12_rejected_second_insert_preserves_previous_rows() {

		$index = $this->make_live();
		$a     = Vectors::set( 10, 'post', 2, 1 );
		$this->assertTrue( $index->replace_post_fragments( 10, $a ) );

		$this->db->fail_on( '/^\s*INSERT\b/i', 2 );
		$result = $index->replace_post_fragments( 10, Vectors::set( 10, 'post', 3, 30 ) );

		$this->assertStorageError( $result );
		$this->assertPostHolds( $index, 10, $a );

	}

	public function test_ac14_failed_count_is_an_error_not_zero() {

		$index = $this->make_live();
		$this->assertTrue( $index->replace_post_fragments( 10, Vectors::set( 10, 'post', 1, 1 ) ) );

		$this->db->fail_on( '/COUNT\(\s*DISTINCT/i' );
		$this->assertStorageError( $index->count_indexed_posts_by_type() );

	}

	public function test_ac15_failed_clear_is_an_error() {

		$index = $this->make_live();
		$this->assertTrue( $index->replace_post_fragments( 10, Vectors::set( 10, 'post', 1, 1 ) ) );

		$this->db->fail_on( '/^\s*DELETE\b/i' );
		$this->assertStorageError( $index->clear() );

	}

}
