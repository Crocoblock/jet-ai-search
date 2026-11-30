<?php
namespace JET_AI_Search\Tests\Integration;

use JET_AI_Search\Tests\MariaDB_Vector_Test_Case;
use JET_AI_Search\Tests\Vectors;

/**
 * STORE-004 AC-16 high-volume clear with a real native vector index.
 *
 * @group mariadb-vector
 * @group slow
 */
class MariaDBVectorClearVolumeTest extends MariaDB_Vector_Test_Case {

	/** Clear 100,000 D=1536 fragments and verify that the same generation remains usable. */
	public function test_ac16_clear_one_hundred_thousand_fragments() {
		$adapter = $this->adapter();
		$index = $this->make_live( $adapter );
		$table = $this->generation_table( 1 );
		for ( $post_id = 1; $post_id <= 250; ++$post_id ) {
			$this->assertTrue( $index->replace_post_fragments( $post_id, Vectors::set( $post_id, 'post', 4, $post_id * 4 ) ) );
		}
		for ( $copy = 1; $copy < 100; ++$copy ) {
			$offset = $copy * 250;
			$this->assertSame( 1000, $this->db->query(
				"INSERT INTO `$table` (post_id, ordinal, source, post_title, post_url, fragment, embedding)
				SELECT post_id + $offset, ordinal, source, post_title, post_url, fragment, embedding
				FROM `$table` WHERE post_id <= 250"
			), $this->db->last_error );
		}
		$this->assertSame( '100000', $this->db->get_var( "SELECT COUNT(*) FROM `$table`" ) );
		$this->assertTrue( $index->clear() );
		$this->assertSame( '0', $this->db->get_var( "SELECT COUNT(*) FROM `$table`" ) );
		$this->assertSame( [], $index->count_indexed_posts_by_type() );
		$this->assertEuclideanTable( $table );
		$this->assertSame( 'ready', $adapter->get_target_status( 1 )['status'] );
		$set = Vectors::set( 10, 'post', 2, 10 );
		$this->assertTrue( $index->replace_post_fragments( 10, $set ) );
		$this->assertPostHolds( $index, 10, $set );
	}
}
