<?php
namespace JET_AI_Search\Vector_Index\Adapters\Sqlite_Buckets;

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
	 * @param int $dimension Coordinates per plane: the generation's D (API-002).
	 * @return string Encoded plane of 4 × D bytes.
	 * @throws \Exception If the system random source fails.
	 */
	public static function generate( $dimension ) {
		$dimension = (int) $dimension;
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
	 * @param int   $dimension The generation's D.
	 * @return string|null Encoded embedding, or null for invalid dimensions or values.
	 */
	public static function encode( $vector, $dimension ) {
		if ( ! is_array( $vector ) || (int) $dimension !== count( $vector ) ) {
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
	 * @param int   $dimension The generation's D; the BLOB must be 4 × D bytes.
	 * @return float[]|null Ordered finite coordinates or null for an invalid BLOB.
	 */
	public static function decode( $bytes, $dimension ) {
		if ( ! is_string( $bytes ) || (int) $dimension * 4 !== strlen( $bytes ) ) {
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
	 * Search-path decode of a little-endian float32 BLOB (SEARCH-005, "Scoring and ranking").
	 *
	 * Unlike decode(), returns unpack()'s 1-based array and runs no per-coordinate PHP loop. Non-finite
	 * coordinates are still rejected, by a byte-level scan for an all-ones float32 exponent.
	 *
	 * @param mixed $bytes Stored SQLite value.
	 * @param int   $dimension The generation's D; the BLOB must be 4 × D bytes.
	 * @return float[]|null Finite coordinates keyed 1 … D, or null for an invalid BLOB.
	 */
	public static function decode_unchecked( $bytes, $dimension ) {
		if ( ! is_string( $bytes ) || (int) $dimension * 4 !== strlen( $bytes ) || self::has_non_finite( $bytes ) ) {
			return null;
		}
		return unpack( 'g*', $bytes );
	}

	/**
	 * Whether a little-endian float32 byte string holds an infinity or NaN.
	 *
	 * A float32 is non-finite exactly when its eight exponent bits are all set: the high bit of its
	 * third byte and the low seven bits of its fourth byte.
	 *
	 * @param string $bytes Whole float32 values, 4 bytes each.
	 * @return bool
	 */
	public static function has_non_finite( $bytes ) {
		return 0 !== preg_match( '/\A(?:.{4})*?..[\x80-\xFF][\x7F\xFF]/s', $bytes );
	}

	/**
	 * Compute the bucket codes for a float32-decoded vector.
	 *
	 * @param float[][][] $sets Validated float32-decoded planes in set and index order.
	 * @param float[]     $vector Float32-decoded embedding in coordinate order, of the planes' D.
	 * @return int[] Bucket code per plane set.
	 */
	public static function buckets( array $sets, array $vector ) {
		$codes = [];
		$dimension = count( $vector );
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
