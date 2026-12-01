<?php
/**
 * Reopen a standalone test generation or write to it from a second PHP process.
 */

require dirname( __DIR__ ) . '/sqlite-unit/bootstrap.php';

use JET_AI_Search\Tests\Sqlite_Search_Fixtures as F;

try {
	[ , $mode, $root ] = $argv;
	define( 'JET_AI_SEARCH_SQLITE_DIR', $root );
	$GLOBALS['sqlite_fixture_options'] = json_decode( trim( fgets( STDIN ) ), true, 512, JSON_THROW_ON_ERROR );
	$GLOBALS['sqlite_fixture_uploads'] = [ 'basedir' => __DIR__, 'baseurl' => 'https://example.test/uploads', 'error' => false ];
	$adapter = F::adapter();
	$index = $adapter->create_index();
	if ( 'reopen' === $mode ) {
		$result = [];
		$adapter->last->observe = static function () {};
		for ( $id = 1; $id <= 50; ++$id ) {
			$adapter->last->executed = [];
			$hits = $index->search( F::self_query( $id ), [ 'threshold' => 2 ** -20, 'limit' => 1 ] );
			if ( is_wp_error( $hits ) ) {
				throw new RuntimeException( $hits->get_error_message() );
			}
			$buckets = array_map( [ F::class, 'bucket' ], F::statements( $adapter->last->executed, 'memberships' ) );
			$result[] = [ $hits, array_slice( $buckets, 0, 4 ) ];
		}
	} else {
		echo "READY\n";
		fflush( STDOUT );
		if ( "GO\n" !== fgets( STDIN ) ) {
			throw new RuntimeException( 'The fixture did not signal the writer.' );
		}
		$start = hrtime( true );
		$ok = 'clear' === $mode ? $index->clear() : $index->replace_post_fragments( 30, [
			F::fragment( 30, 'page', F::radius( 0, 0.0, 0.4375 ) ),
		] );
		$result = [ true === $ok, ( hrtime( true ) - $start ) / 1e9 ];
	}
	echo 'RESULT:' . json_encode( $result, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION ) . "\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, $error . "\n" );
	exit( 1 );
}
