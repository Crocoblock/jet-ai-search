<?php
/**
 * Embedding function shared by the fake provider and API-002 fixtures.
 */

if ( function_exists( 'jet_ai_search_fake_vector' ) ) {
	return;
}

/**
 * Deterministic normalized bag-of-words vector.
 *
 * @param string $text
 * @param int    $length
 * @return float[]
 */
function jet_ai_search_fake_vector( $text, $length ) {
	$vector = array_fill( 0, $length, 0.0 );
	preg_match_all( '/[a-z0-9]+/', strtolower( strip_tags( $text ) ), $words );
	foreach ( $words[0] as $word ) {
		$vector[ crc32( $word ) % $length ] += 1.0;
	}
	$norm = sqrt( array_sum( array_map( static function ( $v ) { return $v * $v; }, $vector ) ) );
	if ( $norm > 0 ) {
		foreach ( $vector as $i => $v ) {
			$vector[ $i ] = $v / $norm;
		}
	} else {
		$vector[0] = 1.0;
	}
	return $vector;
}
