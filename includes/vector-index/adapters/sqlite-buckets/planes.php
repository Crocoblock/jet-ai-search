<?php
namespace JET_AI_Search\Vector_Index\Adapters\Sqlite_Buckets;

use JET_AI_Search\Data;

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Generates and encodes persisted hyperplanes, and applies them to float32 embeddings.
 */
class Planes {

	const FORMAT = 1;
	const SETS = 4;
	const PER_SET = 12;

	private const FLOAT32_MAX = 3.4028234663852886e38;

	/**
	 * Draw a uniformly distributed unit direction and encode it as little-endian float32.
	 *
	 * @return string Encoded plane.
	 * @throws \Exception If the system random source fails.
	 */
	public static function generate() {
		$dimension = Data::EMBEDDING_DIMENSION;
		do {
			$uniform = array_values( unpack( 'n*', random_bytes( intdiv( $dimension + 1, 2 ) * 12 ) ) );
			$plane = [];
			$squared_length = 0.0;
			for ( $i = 0, $offset = 0; $i < $dimension; $i += 2, $offset += 6 ) {
				// Box–Muller converts two independent open-interval uniforms to a pair of normals.
				$radius = sqrt( -2.0 * log( self::uniform( $uniform, $offset ) ) );
				$angle = 2.0 * M_PI * self::uniform( $uniform, $offset + 3 );
				$first = $radius * cos( $angle );
				$plane[] = $first;
				$squared_length += $first * $first;
				if ( $i + 1 < $dimension ) {
					$second = $radius * sin( $angle );
					$plane[] = $second;
					$squared_length += $second * $second;
				}
			}
		} while ( 0.0 === $squared_length );

		$length = sqrt( $squared_length );
		foreach ( $plane as &$coordinate ) {
			$coordinate /= $length;
		}
		unset( $coordinate );
		return pack( 'g*', ...$plane );
	}

	/**
	 * Convert three independent 16-bit words to a uniform strictly between zero and one.
	 *
	 * @param int[] $words Random unsigned words.
	 * @param int   $offset First word for this sample.
	 * @return float Uniform sample, including on runtimes with 32-bit integers.
	 */
	private static function uniform( array $words, $offset ) {
		$integer = $words[ $offset ] * 4294967296.0 + $words[ $offset + 1 ] * 65536.0 + $words[ $offset + 2 ];
		return ( $integer + 0.5 ) / 281474976710656.0;
	}

	/**
	 * Validate and encode a caller's embedding at its original magnitude.
	 *
	 * @param mixed $vector Candidate embedding.
	 * @return string|null Encoded embedding, or null for invalid dimensions or values.
	 */
	public static function encode( $vector ) {
		if ( ! is_array( $vector ) || Data::EMBEDDING_DIMENSION !== count( $vector ) ) {
			return null;
		}
		foreach ( $vector as $coordinate ) {
			if ( ( ! is_int( $coordinate ) && ! is_float( $coordinate ) ) || ! is_finite( $coordinate ) || abs( $coordinate ) > self::FLOAT32_MAX ) {
				return null;
			}
		}
		return pack( 'g*', ...array_values( $vector ) );
	}

	/**
	 * Decode a little-endian float32 BLOB without changing its magnitude.
	 *
	 * @param mixed $bytes Stored SQLite value.
	 * @return float[]|null Ordered finite coordinates or null for an invalid BLOB.
	 */
	public static function decode( $bytes ) {
		if ( ! is_string( $bytes ) || Data::EMBEDDING_DIMENSION * 4 !== strlen( $bytes ) ) {
			return null;
		}
		$coordinates = array_values( unpack( 'g*', $bytes ) );
		foreach ( $coordinates as $coordinate ) {
			if ( ! is_finite( $coordinate ) ) {
				return null;
			}
		}
		return $coordinates;
	}

	/**
	 * Compute the bucket codes for a float32-decoded vector.
	 *
	 * @param float[][][] $sets Validated float32-decoded planes in set and index order.
	 * @param float[]     $vector Float32-decoded embedding in coordinate order.
	 * @return int[] Bucket code per plane set.
	 */
	public static function buckets( array $sets, array $vector ) {
		$codes = [];
		$dimension = Data::EMBEDDING_DIMENSION;
		foreach ( $sets as $planes ) {
			$code = 0;
			foreach ( $planes as $index => $plane ) {
				$dot = 0.0;
				for ( $i = 0; $i < $dimension; ++$i ) {
					$dot += $vector[ $i ] * $plane[ $i ];
				}
				if ( $dot >= 0.0 ) {
					$code |= 1 << $index;
				}
			}
			$codes[] = $code;
		}
		return $codes;
	}
}
