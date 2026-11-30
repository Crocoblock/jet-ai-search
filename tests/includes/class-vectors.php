<?php
namespace JET_AI_Search\Tests;

/**
 * Deterministic vectors and fragment sets for the acceptance fixtures.
 */
class Vectors {

	const D = 1536;

	/**
	 * Pseudo-random vector in [-1, 1] with full double precision.
	 *
	 * @param  int $seed
	 * @param  int $d
	 * @return float[]
	 */
	public static function make( $seed, $d = self::D ) {
		mt_srand( $seed );
		$vector = [];
		for ( $i = 0; $i < $d; $i++ ) {
			$vector[] = ( mt_rand() / mt_getrandmax() ) * 2 - 1 + ( mt_rand() / mt_getrandmax() ) * 1e-9;
		}
		mt_srand();
		return $vector;
	}

	/**
	 * Single-precision rounding of a value ("float32 equal" in the spec).
	 *
	 * @param  float $value
	 * @return float
	 */
	public static function f32( $value ) {
		return unpack( 'g', pack( 'g', $value ) )[1];
	}

	/**
	 * @param  float[] $vector
	 * @return float[]
	 */
	public static function f32_all( array $vector ) {
		return array_map( [ __CLASS__, 'f32' ], $vector );
	}

	/**
	 * One fragment as Data::write_embeddings() passes it.
	 *
	 * @param  int    $post_id
	 * @param  string $type
	 * @param  int    $seed
	 * @param  array  $override
	 * @return array
	 */
	public static function fragment( $post_id, $type, $seed, array $override = [] ) {
		return array_merge( [
			'post_id'    => $post_id,
			'post_title' => "Post $post_id",
			'post_url'   => "https://example.org/?p=$post_id",
			'fragment'   => "Fragment text $seed of post $post_id",
			'source'     => $type,
			'embedding'  => self::make( $seed ),
		], $override );
	}

	/**
	 * A set of $count fragments with seeds $seed, $seed + 1, ...
	 *
	 * @param  int    $post_id
	 * @param  string $type
	 * @param  int    $count
	 * @param  int    $seed
	 * @return array
	 */
	public static function set( $post_id, $type, $count, $seed ) {
		$set = [];
		for ( $i = 0; $i < $count; $i++ ) {
			$set[] = self::fragment( $post_id, $type, $seed + $i );
		}
		return $set;
	}

}
