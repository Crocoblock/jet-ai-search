<?php
/**
 * Concurrency worker for ConcurrencyTest. Not a test; run by proc_open.
 *
 * Usage: race-worker.php <prefix> <mode> <post_id> <count> <seed> <start_at|barrier> [rounds] [backend]
 *   mode replace:   replace <post_id> with Vectors::set(count, seed) at <start_at>; prints true or the error.
 *   mode alternate: from <start_at>, replace <post_id> alternately with the AC-18 sets B and A for <rounds>.
 */

list( , $prefix, $mode, $post_id, $count, $seed, $start_at ) = $argv;
$rounds = isset( $argv[7] ) ? (int) $argv[7] : 1;

ob_start();
require dirname( __DIR__ ) . '/bootstrap.php';
ob_end_clean();

use JET_AI_Search\Tests\Test_DB;
use JET_AI_Search\Tests\Vectors;
use JET_AI_Search\Vector_Index\Registry;

$descriptor = ( new Registry() )->get( $argv[8] ?? 'mysql_vector' );
$index = ( new $descriptor( Test_DB::connect( $prefix ) ) )->create_index();

if ( 'barrier' === $start_at ) {
	echo "READY\n";
	fflush( STDOUT );
	fgets( STDIN );
} else {
	while ( microtime( true ) < (float) $start_at ) {
		usleep( 500 );
	}
}

if ( 'replace' === $mode ) {
	$result = $index->replace_post_fragments( (int) $post_id, Vectors::set( (int) $post_id, 'post', (int) $count, (int) $seed ) );
	echo 'RESULT:' . json_encode( is_wp_error( $result ) ? $result->get_error_message() . ' ' . json_encode( $result->get_error_data() ) : $result ) . "\n";
	exit;
}

$sets = [ Vectors::set( (int) $post_id, 'post', 2, 400 ), Vectors::set( (int) $post_id, 'post', 3, 300 ) ];
$done = 0;

for ( $i = 0; $i < $rounds; $i++ ) {
	if ( true === $index->replace_post_fragments( (int) $post_id, $sets[ $i % 2 ] ) ) {
		$done++;
	}
}

echo 'RESULT:' . json_encode( $done ) . "\n";
