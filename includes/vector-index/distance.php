<?php
namespace JET_AI_Search\Vector_Index;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Exact Euclidean distance with an early cutoff, shared by the PHP-ranking backends
 * (SEARCH-002, SEARCH-005).
 *
 * The squared sum is accumulated in coordinate order exactly as a full computation would, and the
 * loop stops at a block boundary once the partial sum alone proves the vector cannot qualify. A
 * qualifying vector is always summed completely, so its distance is bit-for-bit the full result.
 */
class Distance {

	/**
	 * Coordinates summed between two cutoff checks.
	 */
	const BLOCK = 64;

	/**
	 * Squared-sum bound for an exclusive distance threshold.
	 *
	 * Slightly above threshold², so that a partial sum at or above it guarantees
	 * sqrt( full sum ) >= threshold despite rounding: the cutoff never drops a vector that the full
	 * computation would keep. A threshold of zero or less matches nothing, so its bound is zero.
	 *
	 * @param  float $threshold Exclusive distance threshold.
	 * @return float
	 */
	public static function cutoff( $threshold ) {

		$threshold = (float) $threshold;

		if ( ! ( $threshold > 0.0 ) ) {
			return 0.0;
		}

		// threshold² would lose precision or underflow: no early stop, within() still decides exactly.
		if ( $threshold < 1e-100 ) {
			return INF;
		}

		return $threshold * $threshold * ( 1.0 + 8.0 * PHP_FLOAT_EPSILON );

	}

	/**
	 * Squared Euclidean distance over D coordinates, stopping early at the cutoff.
	 *
	 * Both arrays use the same keys `$base` … `$base + D - 1` (0 for a list, 1 for unpack()).
	 * Differences are taken as `$u[i] - $v[i]` and summed in order, matching the full loop.
	 *
	 * @param  array $u         Stored vector.
	 * @param  array $v         Query vector.
	 * @param  int   $dimension D.
	 * @param  float $cutoff    Bound from cutoff(); the loop stops once the partial sum reaches it.
	 * @param  int   $base      First key of both arrays.
	 * @return float The full squared sum, or a partial sum >= $cutoff when it stopped early. A
	 *               non-finite coordinate yields INF or NAN when it is reached.
	 */
	public static function squared( array $u, array $v, $dimension, $cutoff, $base = 0 ) {

		$sum = 0.0;
		$end = $base + $dimension;

		for ( $i = $base; $i < $end; ) {

			$stop = min( $i + self::BLOCK, $end );

			for ( ; $i < $stop; $i++ ) {
				$diff = $u[ $i ] - $v[ $i ];
				$sum += $diff * $diff;
			}

			if ( $sum >= $cutoff ) {
				return $sum;
			}

		}

		return $sum;

	}

	/**
	 * Distance of a vector when it is strictly below the threshold.
	 *
	 * @param  array $u         Stored vector.
	 * @param  array $v         Query vector, same keys as $u.
	 * @param  int   $dimension D.
	 * @param  float $threshold Exclusive distance threshold.
	 * @param  float $cutoff    cutoff( $threshold ), computed once per search.
	 * @param  int   $base      First key of both arrays.
	 * @return float|null The exact distance (as sqrt of the full squared sum), or null when it does
	 *                    not qualify, including a NAN sum.
	 */
	public static function within( array $u, array $v, $dimension, $threshold, $cutoff, $base = 0 ) {

		$sum = self::squared( $u, $v, $dimension, $cutoff, $base );

		if ( ! ( $sum < $cutoff ) ) {
			return null;
		}

		$distance = sqrt( $sum );

		return $distance < $threshold ? $distance : null;

	}

}
