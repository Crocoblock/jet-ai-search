<?php
namespace JET_AI_Search\Tests;

use PHPUnit\Framework\Assert;

/** Drive independent WordPress requests and synchronized SQLite workers. */
class Sqlite_Process {

	/** @return array Process and stdin, stdout and stderr handles. */
	public static function start( array $arguments ) {
		$command = array_merge( [ PHP_BINARY, dirname( __DIR__ ) . '/bin/sqlite-worker.php' ], $arguments );
		$process = proc_open(
			$command,
			[ [ 'pipe', 'r' ], [ 'pipe', 'w' ], [ 'pipe', 'w' ] ],
			$pipes,
			null,
			array_merge( getenv(), [ 'WP_TESTS_SKIP_INSTALL' => '1' ] )
		);
		Assert::assertIsResource( $process );
		return [ $process, $pipes ];
	}

	/** Wait until a worker has booted and reached its synchronization point. */
	public static function ready( array $worker ) {
		stream_set_timeout( $worker[1][1], 30 );
		Assert::assertSame( "READY\n", fgets( $worker[1][1] ) );
	}

	/** Release a synchronized worker without closing its control pipe. */
	public static function signal( array $worker ) {
		fwrite( $worker[1][0], "GO\n" );
		fflush( $worker[1][0] );
	}

	/** @return mixed Decode the result, retaining the worker's assertion text on failure. */
	public static function finish( array $worker ) {
		[ $process, $pipes ] = $worker;
		fclose( $pipes[0] );
		stream_set_timeout( $pipes[1], 90 );
		$out = stream_get_contents( $pipes[1] );
		if ( stream_get_meta_data( $pipes[1] )['timed_out'] ) {
			proc_terminate( $process );
		}
		$err = stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		$status = proc_close( $process );
		Assert::assertSame( 0, $status, trim( $out . "\n" . $err ) );
		Assert::assertMatchesRegularExpression( '/^RESULT:(.+)$/m', $out );
		preg_match( '/^RESULT:(.+)$/m', $out, $match );
		return json_decode( $match[1], true, 512, JSON_THROW_ON_ERROR );
	}
}
