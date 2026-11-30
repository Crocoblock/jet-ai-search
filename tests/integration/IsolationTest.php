<?php
namespace JET_AI_Search\Tests\Integration;

use JET_AI_Search\Tests\Test_DB;
use JET_AI_Search\Tests\Mysql_Test_Case;
use JET_AI_Search\Tests\Vectors;

/**
 * AC-19 Site and generation isolation.
 */
class IsolationTest extends Mysql_Test_Case {

	public function test_live_strategy_touches_only_its_own_generation() {

		// Site A live generation.
		$adapter_a = $this->adapter();
		$live_a    = $this->make_live( $adapter_a );
		$this->assertTrue( $live_a->replace_post_fragments( 10, Vectors::set( 10, 'post', 2, 1 ) ) );
		$this->assertTrue( $live_a->replace_post_fragments( 11, Vectors::set( 11, 'post', 1, 5 ) ) );

		// Site A staging generation.
		$staging_a = $adapter_a->prepare_target();
		$this->assertTrue( $adapter_a->get_target_index( $staging_a )->replace_post_fragments( 10, Vectors::set( 10, 'page', 3, 30 ) ) );

		// Site B live generation (another prefix).
		$prefix_b = $this->new_prefix();
		$db_b     = Test_DB::connect( $prefix_b );
		$live_b   = $this->make_live( $this->adapter( $db_b ) );
		$this->assertTrue( $live_b->replace_post_fragments( 10, Vectors::set( 10, 'page', 2, 70 ) ) );

		$others = function () use ( $staging_a, $db_b, $prefix_b ) {
			$b_live = array_keys( wp_list_filter( $this->metadata( $db_b, $prefix_b ), [ 'state' => 'live' ] ) )[0];
			return [
				$this->raw_rows( $this->generation_table( $staging_a ) ),
				$this->raw_rows( $this->generation_table( $b_live, null, $prefix_b ), $db_b ),
			];
		};

		$before = $others();
		$strategy = $this->adapter()->create_index();

		$new = Vectors::set( 10, 'post', 1, 99 );
		$this->assertTrue( $strategy->replace_post_fragments( 10, $new ) );
		$this->assertSame( $before, $others() );

		$this->assertSame( [ 'post' => 2 ], $strategy->count_indexed_posts_by_type() );

		$batch = $strategy->read_post_batch( 0, 10 );
		$this->assertSame( [ 10, 11 ], array_keys( $batch['posts'] ) );
		$this->assertFragmentsEqual( $batch['posts'][10], $new, 10 );

		$this->assertTrue( $strategy->delete_post( 10 ) );
		$this->assertSame( $before, $others() );
		$this->assertSame( [ 11 ], array_keys( $strategy->read_post_batch( 0, 10 )['posts'] ) );

		$this->assertTrue( $strategy->clear() );
		$this->assertSame( $before, $others() );
		$this->assertSame( [], $strategy->count_indexed_posts_by_type() );

	}

}
