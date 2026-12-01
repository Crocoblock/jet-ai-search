<?php
/**
 * Run one API-002 scenario in a fresh request on the disposable WordPress test install.
 *
 * Usage: php tests/bin/api-002-worker.php <scenario> <backend> <fixture-root> [args...]
 */

ob_start();
require dirname( __DIR__ ) . '/bootstrap.php';
ob_end_clean();

require_once dirname( __DIR__ ) . '/includes/class-sqlite-fixture.php';
require_once dirname( __DIR__ ) . '/includes/class-sqlite-process.php';
require_once dirname( __DIR__ ) . '/includes/class-fake-provider.php';
require_once dirname( __DIR__ ) . '/includes/class-api-002-scenarios.php';

use JET_AI_Search\Tests\Api_002_Scenarios;

try {
	$scenario = new Api_002_Scenarios( $argv[1], $argv[2], $argv[3], array_slice( $argv, 4 ) );
	$result   = $scenario->run();
	echo 'RESULT:' . json_encode( $result, JSON_THROW_ON_ERROR ) . "\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, $error . "\n" );
	exit( 1 );
}
