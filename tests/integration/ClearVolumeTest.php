<?php
namespace JET_AI_Search\Tests\Integration;

use JET_AI_Search\Tests\Mysql_Test_Case;
use JET_AI_Search\Tests\Vectors;

/**
 * AC-15 volume: clear a generation of 100,000 fragments at D = 1536.
 *
 * @group slow
 */
class ClearVolumeTest extends Mysql_Test_Case {

	public function test_clear_100k_fragments() {

		$index = $this->make_live();
		$gen   = array_keys( wp_list_filter( $this->metadata(), [ 'state' => 'live' ] ) )[0];
		$table = $this->generation_table( $gen );

		// 1,000 seed rows through the strategy, then 99 server-side copies with shifted post IDs.
		for ( $post = 1; $post <= 250; $post++ ) {
			$this->assertTrue( $index->replace_post_fragments( $post, Vectors::set( $post, 'post', 4, $post ) ) );
		}
		for ( $copy = 1; $copy < 100; $copy++ ) {
			$offset = $copy * 1000;
			$this->assertNotFalse( $this->db->query(
				"INSERT INTO `$table` (post_id, ordinal, source, post_title, post_url, fragment, embedding) SELECT post_id + $offset, ordinal, source, post_title, post_url, fragment, embedding FROM `$table` WHERE post_id <= 250"
			), $this->db->last_error );
		}
		$this->assertSame( '100000', $this->db->get_var( "SELECT COUNT(*) FROM `$table`" ) );

		$this->assertTrue( $index->clear() );
		$this->assertSame( '0', $this->db->get_var( "SELECT COUNT(*) FROM `$table`" ) );
		$this->assertSame( [], $index->count_indexed_posts_by_type() );

	}

}
