<?php
namespace JET_AI_Search\Tests\Integration;

use JET_AI_Search\Tests\Test_DB;
use JET_AI_Search\Tests\Mysql_Test_Case;
use JET_AI_Search\Tests\Vectors;

/**
 * Shared operations on one live generation: AC-09, AC-11, AC-13, AC-14, AC-15, AC-16, AC-17, AC-20.
 *
 * The live generation is built once per class (readiness takes seconds) and emptied with
 * direct SQL before each test.
 */
class OperationsTest extends Mysql_Test_Case {

	/**
	 * @var string|null
	 */
	private static $site = null;

	/**
	 * @var int
	 */
	private static $generation;

	/**
	 * @var \JET_AI_Search\Vector_Index\Index_Interface
	 */
	private $index;

	protected function set_up() {

		parent::set_up();

		if ( null === self::$site ) {
			self::$site = $this->prefix;
			$this->make_live();
			self::$generation = array_keys( wp_list_filter( $this->metadata(), [ 'state' => 'live' ] ) )[0];
		}

		// Keep the shared site out of the per-test cleanup.
		$this->prefixes = array_values( array_diff( $this->prefixes, [ self::$site ] ) );
		$this->prefix   = self::$site;
		$this->db       = Test_DB::connect( self::$site );
		$this->db->query( 'DELETE FROM `' . $this->table() . '`' );
		$this->index = $this->adapter()->create_index();

	}

	public static function tear_down_after_class() {
		if ( self::$site ) {
			Test_DB::drop_prefix_tables( Test_DB::connect( self::$site ), self::$site );
			self::$site = null;
		}
		parent::tear_down_after_class();
	}

	/**
	 * @return string
	 */
	private function table() {
		return $this->generation_table( self::$generation );
	}

	public function test_ac09_repeated_replacement_keeps_only_the_last_set() {

		$this->assertTrue( $this->index->replace_post_fragments( 10, Vectors::set( 10, 'post', 3, 1 ) ) );
		$this->assertTrue( $this->index->replace_post_fragments( 10, Vectors::set( 10, 'post', 2, 20 ) ) );
		$c = Vectors::set( 10, 'post', 4, 40 );
		$this->assertTrue( $this->index->replace_post_fragments( 10, $c ) );

		$batch = $this->index->read_post_batch( 9, 1 );
		$this->assertSame( [ 10 ], array_keys( $batch['posts'] ) );
		$this->assertFragmentsEqual( $batch['posts'][10], $c, 10 );
		$this->assertSame( [ '0', '1', '2', '3' ], wp_list_pluck( $this->raw_rows( $this->table() ), 'ordinal' ) );

	}

	public function test_ac11_invalid_sets_keep_both_posts() {

		$a = Vectors::set( 10, 'post', 2, 1 );
		$x = Vectors::set( 11, 'page', 2, 50 );
		$this->assertTrue( $this->index->replace_post_fragments( 10, $a ) );
		$this->assertTrue( $this->index->replace_post_fragments( 11, $x ) );

		$cases = [
			'1535 numbers' => function ( &$f ) { array_pop( $f['embedding'] ); },
			'NaN'          => function ( &$f ) { $f['embedding'][3] = NAN; },
			'INF'          => function ( &$f ) { $f['embedding'][3] = INF; },
			'1e39'         => function ( &$f ) { $f['embedding'][3] = 1e39; },
			'non-numeric'  => function ( &$f ) { $f['embedding'][3] = '1,5'; },
			'no embedding' => function ( &$f ) { unset( $f['embedding'] ); },
		];

		foreach ( $cases as $name => $change ) {
			$set = Vectors::set( 10, 'post', 3, 900 );
			$change( $set[2] );
			$result = $this->index->replace_post_fragments( 10, $set );
			$this->assertWPError( $result, $name );
			self::assertSafeMessage( $result->get_error_message() );
			$this->assertPostHolds( $this->index, 10, $a );
			$this->assertPostHolds( $this->index, 11, $x );
		}

	}

	public function test_ac13_empty_replacement_and_repeated_deletion() {

		$x = Vectors::set( 11, 'post', 2, 50 );
		$this->assertTrue( $this->index->replace_post_fragments( 10, Vectors::set( 10, 'post', 2, 1 ) ) );
		$this->assertTrue( $this->index->replace_post_fragments( 11, $x ) );

		$this->assertTrue( $this->index->replace_post_fragments( 10, [] ) );
		$this->assertSame( [ 11 ], array_keys( $this->index->read_post_batch( 0, 10 )['posts'] ) );
		$this->assertPostHolds( $this->index, 11, $x );

		$this->assertTrue( $this->index->delete_post( 10 ) );
		$this->assertTrue( $this->index->delete_post( 10 ) );
		$this->assertPostHolds( $this->index, 11, $x );

	}

	public function test_ac14_distinct_counts_by_type() {

		$this->assertSame( [], $this->index->count_indexed_posts_by_type() );

		$this->assertTrue( $this->index->replace_post_fragments( 10, Vectors::set( 10, 'post', 3, 1 ) ) );
		$this->assertTrue( $this->index->replace_post_fragments( 11, Vectors::set( 11, 'post', 1, 10 ) ) );
		$this->assertTrue( $this->index->replace_post_fragments( 12, Vectors::set( 12, 'page', 2, 20 ) ) );

		$counts = $this->index->count_indexed_posts_by_type();
		ksort( $counts );
		$this->assertSame( [ 'page' => 1, 'post' => 2 ], $counts );

	}

	public function test_ac15_clear_empties_and_stays_ready() {

		$this->assertTrue( $this->index->replace_post_fragments( 10, Vectors::set( 10, 'post', 3, 1 ) ) );
		$this->assertTrue( $this->index->replace_post_fragments( 12, Vectors::set( 12, 'page', 2, 20 ) ) );

		$this->assertTrue( $this->index->clear() );
		$this->assertSame( [], $this->index->count_indexed_posts_by_type() );
		$this->assertSame( 'ready', $this->wait_ready( $this->adapter(), self::$generation, 60 )['status'] );
		$this->assertTrue( $this->index->replace_post_fragments( 10, Vectors::set( 10, 'post', 1, 1 ) ), 'Generation stays usable after clear' );

	}

	public function test_ac16_export_across_page_boundaries() {

		$empty = $this->index->read_post_batch( 0, 2 );
		$this->assertSame( [ 'posts' => [], 'next_cursor' => 0, 'done' => true ], $empty );

		$sets = [];
		foreach ( [ 3 => 1, 5 => 3, 8 => 2, 13 => 1, 21 => 3 ] as $post => $count ) {
			$sets[ $post ] = Vectors::set( $post, 0 === $post % 2 ? 'page' : 'post', $count, $post * 100 );
			$this->assertTrue( $this->index->replace_post_fragments( $post, $sets[ $post ] ) );
		}

		$pages = [
			[ 0, [ 3, 5 ], 5, false ],
			[ 5, [ 8, 13 ], 13, false ],
			[ 13, [ 21 ], 21, true ],
			[ 21, [], 21, true ],
		];

		foreach ( $pages as list( $cursor, $posts, $next, $done ) ) {
			$batch = $this->index->read_post_batch( $cursor, 2 );
			$this->assertNotWPError( $batch );
			$this->assertSame( $posts, array_keys( $batch['posts'] ), "Batch after $cursor" );
			$this->assertSame( $next, $batch['next_cursor'] );
			$this->assertSame( $done, $batch['done'] );
			foreach ( $posts as $post ) {
				$this->assertFragmentsEqual( $batch['posts'][ $post ], $sets[ $post ], $post );
			}
		}

	}

	public function test_ac17_corrupt_rows_fail_the_whole_batch() {

		foreach ( [ 3, 8, 13 ] as $post ) {
			$this->assertTrue( $this->index->replace_post_fragments( $post, Vectors::set( $post, 'post', 2, $post ) ) );
		}

		$corruptions = [
			'NULL post_title'  => '`post_title` = NULL',
			'NULL fragment'    => '`fragment` = NULL',
			'NULL source'      => '`source` = NULL',
			'short embedding'  => "`embedding` = STRING_TO_VECTOR('[1,2,3]')",
		];

		foreach ( $corruptions as $column => $set ) {
			$this->db->query( "UPDATE `{$this->table()}` SET $set WHERE post_id = 8 AND ordinal = 1" );
			$this->assertSame( '', $this->db->last_error );

			$result = $this->index->read_post_batch( 0, 10 );
			$this->assertWPError( $result, $column );
			$this->assertSame( [], $result->get_error_data()['posts'] ?? [] );
			$this->assertStringContainsString( '8', $result->get_error_message() );
			self::assertSafeMessage( $result->get_error_message() );

			$this->assertTrue( $this->index->replace_post_fragments( 8, Vectors::set( 8, 'post', 2, 8 ) ) );
		}

	}

	public function test_ac20_special_characters_round_trip() {

		$tricky = "It's \"quoted\" \\ back; -- comment ' OR 1=1; DROP TABLE x; --";
		$set    = [
			Vectors::fragment( 10, 'post', 1, [
				'post_title' => $tricky,
				'post_url'   => 'https://example.org/?q=' . $tricky,
				'fragment'   => "Line one\n" . $tricky . "\0tail ünïcode",
			] ),
		];

		$this->assertTrue( $this->index->replace_post_fragments( 10, $set ) );
		$this->assertPostHolds( $this->index, 10, $set );

	}

}
