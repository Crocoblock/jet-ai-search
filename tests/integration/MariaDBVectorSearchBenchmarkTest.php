<?php
namespace JET_AI_Search\Tests\Integration;

use JET_AI_Search\Tests\MariaDB_Search_Wpdb;
use JET_AI_Search\Tests\MariaDB_Vector_Test_Case;
use JET_AI_Search\Tests\Test_DB;
use JET_AI_Search\Tests\Vectors;
use JET_AI_Search\Vector_Index\Adapters\Mysql_Scan\Index as Scan_Index;

/**
 * SEARCH-004 AC-21: recall against the stock exact scan, candidate rounds and retrieval latency.
 *
 * The numbers are printed and recorded; they do not decide pass or fail.
 *
 * @group slow
 * @group mariadb-vector
 */
class MariaDBVectorSearchBenchmarkTest extends MariaDB_Vector_Test_Case {

	private const FRAGMENTS_PER_POST = 4;
	private const CLUSTERS = 32;
	private const QUERIES = 5;
	private const TIMED_CALLS = 20;
	private const THRESHOLD = 1000.0;

	/** @var float[][] Cluster centers, generated once per test. */
	private $centers = [];

	/**
	 * Required corpus sizes.
	 *
	 * @return array[] Fragment counts.
	 */
	public function sizes() {
		return [ '1k' => [ 1000 ], '10k' => [ 10000 ], '100k' => [ 100000 ] ];
	}

	/**
	 * Deterministic clustered embedding of one fragment.
	 *
	 * @param int $seed Fragment seed.
	 * @return float[] D coordinates.
	 */
	private function embedding( $seed ) {
		$center = $this->centers[ $seed % self::CLUSTERS ];
		$noise = Vectors::make( 500000 + $seed );
		foreach ( $center as $i => $value ) {
			$center[ $i ] = $value + 0.15 * $noise[ $i ];
		}
		return $center;
	}

	/**
	 * Seed the same corpus into the live MariaDB generation and the stock index.
	 *
	 * @param \JET_AI_Search\Vector_Index\Index_Interface $native Live MariaDB strategy.
	 * @param Scan_Index $stock Stock exact-scan strategy for the same site.
	 * @param int $size Fragment count.
	 */
	private function seed( $native, Scan_Index $stock, $size ) {
		for ( $post = 1; $post <= $size / self::FRAGMENTS_PER_POST; $post++ ) {
			$fragments = [];
			for ( $ordinal = 0; $ordinal < self::FRAGMENTS_PER_POST; $ordinal++ ) {
				$seed = ( $post - 1 ) * self::FRAGMENTS_PER_POST + $ordinal;
				$fragments[] = [
					'post_id'    => $post,
					'post_title' => "Post $post",
					'post_url'   => "https://example.org/?p=$post",
					'fragment'   => "Fragment $ordinal of post $post",
					'source'     => 0 === $post % 4 ? 'page' : 'post',
					'embedding'  => $this->embedding( $seed ),
				];
			}
			$this->assertTrue( $native->replace_post_fragments( $post, $fragments ) );
			$this->assertTrue( $stock->replace_post_fragments( $post, $fragments ) );
		}
	}

	/**
	 * Exact top-10 posts from the stock index's stored embeddings, read in pages.
	 *
	 * Scan_Index::search() loads every row at once, which does not fit in memory at 100,000
	 * fragments. This applies its exact distance and ranking rules page by page instead.
	 *
	 * @param Scan_Index $stock Stock strategy.
	 * @param float[][] $queries Query vectors.
	 * @param string[]|null $types Post-type filter, or null for none.
	 * @return int[][] Reference IDs per query.
	 */
	private function reference( Scan_Index $stock, array $queries, $types ) {
		$best = array_fill( 0, count( $queries ), [] );
		$cursor = 0;
		do {
			$batch = $stock->read_post_batch( $cursor, 250 );
			$this->assertNotWPError( $batch );
			foreach ( $batch['posts'] as $post_id => $fragments ) {
				foreach ( $fragments as $fragment ) {
					if ( null !== $types && ! in_array( $fragment['source'], $types, true ) ) {
						continue;
					}
					foreach ( $queries as $q => $query ) {
						$distance = Scan_Index::distance( $fragment['embedding'], $query );
						if ( $distance < self::THRESHOLD && ( ! isset( $best[ $q ][ $post_id ] ) || $distance < $best[ $q ][ $post_id ] ) ) {
							$best[ $q ][ $post_id ] = $distance;
						}
					}
				}
			}
			$cursor = $batch['next_cursor'];
		} while ( ! $batch['done'] );

		return array_map( static function ( $distances ) {
			$ids = array_keys( $distances );
			usort( $ids, static function ( $a, $b ) use ( $distances ) {
				return [ $distances[ $a ], $a ] <=> [ $distances[ $b ], $b ];
			} );
			return array_slice( $ids, 0, 10 );
		}, $best );
	}

	/**
	 * Nearest-rank percentile.
	 *
	 * @param float[] $values Sorted samples.
	 * @param int $p Percentile.
	 * @return float Sample at that rank.
	 */
	private static function percentile( array $values, $p ) {
		return $values[ max( 0, (int) ceil( $p / 100 * count( $values ) ) - 1 ) ];
	}

	/**
	 * Measure recall at 10, rounds, candidate rows and retrieval latency for one corpus size.
	 *
	 * @dataProvider sizes
	 * @param int $size Fragment count.
	 */
	public function test_ac21_recall_and_latency( $size ) {
		ini_set( 'memory_limit', '2048M' );
		for ( $c = 0; $c < self::CLUSTERS; $c++ ) {
			$this->centers[ $c ] = Vectors::make( 1000 + $c );
		}
		$db = Test_DB::connect( $this->prefix, null, MariaDB_Search_Wpdb::class );
		$adapter = $this->adapter( $db );
		$stock = $this->stock( [] );
		$this->seed( $this->make_live( $adapter ), $stock, $size );
		$native = $adapter->create_index();

		$queries = [];
		for ( $q = 0; $q < self::QUERIES; $q++ ) {
			$queries[] = $this->embedding( 900000 + $q * self::CLUSTERS + $q );
		}
		$modes = [ 'unfiltered' => null, 'filtered' => [ 'page' ] ];

		foreach ( $modes as $mode => $types ) {
			$options = [ 'threshold' => self::THRESHOLD, 'limit' => 10 ] + ( $types ? [ 'post_types' => $types ] : [] );
			$reference = $this->reference( $stock, $queries, $types );
			if ( 1000 === $size ) {
				// Cross-check the paged reference with the stock search itself where it fits in memory.
				foreach ( $queries as $q => $query ) {
					$this->assertSame( $reference[ $q ], array_column( $stock->search( $query, $options ), 'post_id' ) );
				}
			}

			$recall = [];
			foreach ( $queries as $q => $query ) {
				$hits = $native->search( $query, $options );
				$this->assertNotWPError( $hits );
				$this->assertLessThanOrEqual( 10, count( $hits ) );
				foreach ( $hits as $hit ) {
					$this->assertLessThan( self::THRESHOLD, $hit['distance'] );
					if ( $types ) {
						$this->assertSame( 0, $hit['post_id'] % 4, 'Filtered hits are pages.' );
					}
				}
				$recall[] = count( array_intersect( array_column( $hits, 'post_id' ), $reference[ $q ] ) ) / max( 1, count( $reference[ $q ] ) );
			}

			$timings = [];
			$rounds = [];
			$candidates = [];
			$fetched = [];
			for ( $call = 0; $call < self::TIMED_CALLS; $call++ ) {
				$db->retrievals = [];
				$start = hrtime( true );
				$hits = $native->search( $queries[ $call % self::QUERIES ], $options );
				$timings[] = ( hrtime( true ) - $start ) / 1e6;
				$this->assertNotWPError( $hits );
				$rounds[] = count( $db->retrievals );
				// Distinct candidates are the last (widest) window; fetched rows count every round's work.
				$candidates[] = (int) end( $db->retrievals )['rows'];
				$fetched[] = array_sum( array_column( $db->retrievals, 'rows' ) );
			}
			sort( $timings );
			fwrite( STDERR, sprintf(
				"\nAC-21 %s size=%d %s: recall@10=%.3f (min %.1f) rounds=%.2f (max %d) candidate_rows=%.1f (max %d) fetched_rows=%.1f (max %d) p50=%.2fms p95=%.2fms\n",
				$db->db_server_info(), $size, $mode,
				array_sum( $recall ) / count( $recall ), min( $recall ),
				array_sum( $rounds ) / count( $rounds ), max( $rounds ),
				array_sum( $candidates ) / count( $candidates ), max( $candidates ),
				array_sum( $fetched ) / count( $fetched ), max( $fetched ),
				self::percentile( $timings, 50 ), self::percentile( $timings, 95 )
			) );
		}
	}
}
