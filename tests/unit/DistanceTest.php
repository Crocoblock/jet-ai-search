<?php
namespace JET_AI_Search\Tests\Unit;

use JET_AI_Search\Data;
use JET_AI_Search\Tests\Vectors;
use JET_AI_Search\Vector_Index\Adapters\Mysql_Scan\Index;
use JET_AI_Search\Vector_Index\Distance;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Early-cutoff distance shared by mysql_scan (SEARCH-002) and sqlite_buckets (SEARCH-005): every
 * qualifying vector gets exactly the full Index::distance() value, and membership follows the
 * strict threshold exactly as before.
 */
class DistanceTest extends TestCase {

	/** @return array<string, array{0: int}> */
	public function dimensions() {
		$cases = [];
		foreach ( Data::EMBEDDING_DIMENSIONS as $dimension ) {
			$cases[ "D=$dimension" ] = [ $dimension ];
		}
		// Not a multiple of the block size: the last partial block is summed too.
		$cases['D=100'] = [ 100 ];
		return $cases;
	}

	/**
	 * Matches carry the bit-identical full distance, for 0- and 1-based arrays.
	 *
	 * @dataProvider dimensions
	 * @param int $dimension
	 */
	public function test_matches_equal_full_distance( $dimension ) {
		for ( $seed = 1; $seed <= 20; $seed++ ) {
			$u        = Vectors::make( $seed, $dimension );
			$v        = Vectors::make( $seed + 1000, $dimension );
			$expected = Index::distance( $u, $v );
			$cutoff   = Distance::cutoff( 1e9 );

			$this->assertSame( $expected, Distance::within( $u, $v, $dimension, 1e9, $cutoff ) );
			$this->assertSame( $expected, Distance::within( self::one_based( $u ), self::one_based( $v ), $dimension, 1e9, $cutoff, 1 ) );
			$this->assertSame( $expected, sqrt( Distance::squared( $u, $v, $dimension, INF ) ) );
		}
	}

	/**
	 * Membership equals `Index::distance() < threshold` for thresholds right around each distance,
	 * so the cutoff bound never drops a vector the full computation would keep.
	 *
	 * @dataProvider dimensions
	 * @param int $dimension
	 */
	public function test_membership_matches_strict_threshold( $dimension ) {
		$factors = [ 0.5, 1 - 1e-12, 1 - 2.3e-16, 1.0, 1 + 2.3e-16, 1 + 4.5e-16, 1 + 1e-12, 2.0 ];
		for ( $seed = 1; $seed <= 10; $seed++ ) {
			$u = Vectors::make( $seed, $dimension );
			$v = Vectors::make( $seed + 2000, $dimension );
			$d = Index::distance( $u, $v );
			foreach ( $factors as $factor ) {
				$threshold = $d * $factor;
				$expected  = $d < $threshold ? $d : null;
				$this->assertSame( $expected, Distance::within( $u, $v, $dimension, $threshold, Distance::cutoff( $threshold ) ), "factor $factor" );
			}
			// Exactly at the threshold is excluded.
			$this->assertNull( Distance::within( $u, $v, $dimension, $d, Distance::cutoff( $d ) ) );
		}
	}

	public function test_boundary_and_non_positive_thresholds() {
		$query  = array_fill( 0, 256, 0.0 );
		$vector = $query;
		$vector[0] = 0.5;

		$this->assertNull( Distance::within( $vector, $query, 256, 0.5, Distance::cutoff( 0.5 ) ), 'exactly at the threshold' );
		$this->assertNull( Distance::within( $vector, $query, 256, 0.4999999, Distance::cutoff( 0.4999999 ) ) );
		$this->assertSame( 0.5, Distance::within( $vector, $query, 256, 0.5000001, Distance::cutoff( 0.5000001 ) ) );

		foreach ( [ 0.0, -1.0 ] as $threshold ) {
			$this->assertSame( 0.0, Distance::cutoff( $threshold ) );
			$this->assertNull( Distance::within( $query, $query, 256, $threshold, Distance::cutoff( $threshold ) ), "threshold $threshold" );
		}

		// A tiny positive threshold still admits an identical vector.
		$this->assertSame( 0.0, Distance::within( $query, $query, 256, 1e-200, Distance::cutoff( 1e-200 ) ) );
	}

	public function test_stops_early_only_past_the_cutoff() {
		$query  = array_fill( 0, 512, 0.0 );
		$vector = array_fill( 0, 512, 0.01 );
		$vector[0] = 10.0;

		$cutoff  = Distance::cutoff( 0.5 );
		$partial = Distance::squared( $vector, $query, 512, $cutoff );
		$full    = Index::distance( $vector, $query ) ** 2;

		$this->assertGreaterThanOrEqual( $cutoff, $partial );
		$this->assertLessThan( $full, $partial, 'The loop did not stop after the first block.' );

		// A non-finite coordinate after the stop is never reached: callers must reject such
		// vectors themselves (SEARCH-005 scans the stored bytes first).
		$vector[511] = INF;
		$this->assertTrue( is_finite( Distance::squared( $vector, $query, 512, $cutoff ) ) );
		$this->assertNull( Distance::within( $vector, $query, 512, 0.5, $cutoff ) );

		// Reached non-finite sums never qualify.
		$near      = $query;
		$near[3]   = NAN;
		$this->assertNull( Distance::within( $near, $query, 512, 1e9, Distance::cutoff( 1e9 ) ) );
		$near[3]   = INF;
		$this->assertNull( Distance::within( $near, $query, 512, 1e9, Distance::cutoff( 1e9 ) ) );
	}

	/**
	 * @param  float[] $vector
	 * @return float[] The same values keyed 1 … D, as unpack() returns them.
	 */
	private static function one_based( array $vector ) {
		return array_combine( range( 1, count( $vector ) ), $vector );
	}

}
