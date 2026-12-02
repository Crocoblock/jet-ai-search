<?php
namespace JET_AI_Search\Vector_Index;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Little-endian float32 vector encoding shared by `mysql_scan` (STORE-002) and `sqlite_buckets`
 * (STORE-005): D coordinates as exactly 4 × D bytes, `pack( 'g*' )`.
 */
class Vector_Codec {

	/**
	 * Largest finite float32 magnitude.
	 */
	const FLOAT32_MAX = 3.4028234663852886e38;

	/**
	 * Validate and encode a vector at its original magnitude.
	 *
	 * @param mixed $vector    Candidate embedding.
	 * @param int   $dimension Expected D.
	 * @return string|null 4 × D bytes, or null unless the vector is exactly D finite integers or
	 *                     floats within the float32 range.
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
	 * Decode a BLOB to an ordered list of finite floats, validating every coordinate.
	 *
	 * @param mixed $bytes     Stored value.
	 * @param int   $dimension Expected D; the value must be 4 × D bytes.
	 * @return float[]|null List keyed 0 … D − 1, or null for an invalid value.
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
	 * Search-path decode: unpack()'s 1-based array with no per-coordinate PHP loop. Non-finite
	 * coordinates are still rejected, by has_non_finite().
	 *
	 * @param mixed $bytes     Stored value.
	 * @param int   $dimension Expected D; the value must be 4 × D bytes.
	 * @return float[]|null Finite coordinates keyed 1 … D, or null for an invalid value.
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

}
