<?php
namespace JET_AI_Search\Tests\Integration;

use JET_AI_Search\Tests\Mysql_Test_Case;
use JET_AI_Search\Tests\Search_Fixtures as F;
use JET_AI_Search\Tests\Vectors;
use JET_AI_Search\Vector_Index\Adapters\Mysql_Vector\Adapter;

/**
 * AC-18 retrieval-only timings on the disposable database edition under test.
 *
 * @group slow
 */
class NativeVectorSearchBenchmarkTest extends Mysql_Test_Case {

	/**
	 * Required corpus sizes.
	 *
	 * @return array
	 */
	public function sizes() {
		return [ [ 1000 ], [ 10000 ], [ 100000 ] ];
	}

	/**
	 * Measure the detected path after warming four precomputed query vectors.
	 *
	 * @dataProvider sizes
	 * @param int $size Number of eligible fragments.
	 */
	public function test_retrieval_latency( $size ) {
		$index = $this->make_live();
		$capability = get_option( Adapter::CAPABILITIES_OPTION );
		$native = $capability['distance'];
		if ( '1' === getenv( 'JET_AI_SEARCH_TEST_NATIVE_DISTANCE' ) ) {
			$this->assertTrue( $native, 'The opt-in server must provide working DISTANCE()' );
		}
		$generation = (int) array_key_last( $this->metadata() );
		$this->seed_corpus( $index, $this->generation_table( $generation ), $size );

		$queries = [];
		for ( $i = 1; $i <= 4; $i++ ) {
			$queries[] = array_fill( 0, Vectors::D, $i / 16384 );
		}
		$options = [ 'post_types' => [ 'post' ], 'threshold' => 0.5, 'limit' => 10 ];
		$expected = range( 1, 10 );
		foreach ( $queries as $query ) {
			$hits = $index->search( $query, $options );
			$this->assertNotWPError( $hits );
			$this->assertSame( $expected, array_column( $hits, 'post_id' ) );
		}

		$timings = [];
		$fragment_pages = 0;
		$observe_pages = static function ( $sql ) use ( &$fragment_pages ) {
			$fragment_pages += (int) (bool) preg_match( '/^\s*SELECT\b.*\bHEX\(embedding\)/is', $sql );
			return $sql;
		};
		add_filter( 'query', $observe_pages );
		try {
			for ( $round = 0; $round < 20; $round++ ) {
				$query = $queries[ $round % count( $queries ) ];
				$start = hrtime( true );
				$hits = $index->search( $query, $options );
				$timings[] = ( hrtime( true ) - $start ) / 1e6;
				$this->assertNotWPError( $hits );
				$this->assertSame( $expected, array_column( $hits, 'post_id' ) );
			}
		} finally {
			remove_filter( 'query', $observe_pages );
		}

		sort( $timings, SORT_NUMERIC );
		fwrite( STDERR, sprintf(
			"\nAC-18 %s %s, %d rows, 20 samples: p50 %.2f ms, p95 %.2f ms, %d fragment pages\n",
			$this->db->db_server_info(),
			$native ? 'SQL' : 'PHP',
			$size,
			$timings[9],
			$timings[18],
			$fragment_pages
		) );
	}

	/**
	 * Seed eleven dense qualifying rows and enough dense filler rows to reach the target size.
	 *
	 * @param \JET_AI_Search\Vector_Index\Index_Interface $index Live strategy.
	 * @param string $table Fixture generation table.
	 * @param int $size Target row count.
	 */
	private function seed_corpus( $index, $table, $size ) {
		$rows = [];
		for ( $id = 1; $id <= 100; $id++ ) {
			$value = $id <= 11 ? ( $id + 1 ) / 1024 : $id / 512;
			$rows[] = [ $id, 0, 'post', array_fill( 0, Vectors::D, $value ) ];
		}
		$this->assertTrue( F::seed( $index, $rows ) );
		for ( $count = count( $rows ); $count < $size; $count += $copied ) {
			$copied = min( $count - 11, $size - $count );
			$this->assertSame( $copied, $this->db->query( $this->db->prepare(
				"INSERT INTO `$table` (post_id, ordinal, source, embedding)
				 SELECT post_id + %d, ordinal, source, embedding FROM `$table`
				 WHERE post_id > %d ORDER BY post_id LIMIT %d",
				$count - 11, 11, $copied
			) ) );
		}
		$this->assertSame( $size, (int) $this->db->get_var( "SELECT COUNT(*) FROM `$table`" ) );
	}

}
