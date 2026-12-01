<?php
/**
 * Execute one STORE-005 fixture against the repository's disposable WordPress checkout.
 * Companion workers use the same site options and SQLite file without reinstalling WordPress.
 */

ob_start();
require dirname( __DIR__ ) . '/bootstrap.php';
ob_end_clean();

require_once dirname( __DIR__ ) . '/includes/class-sqlite-fixture.php';
require_once dirname( __DIR__ ) . '/includes/class-sqlite-process.php';
require_once dirname( __DIR__ ) . '/includes/class-sqlite-scenarios.php';
require_once dirname( __DIR__ ) . '/includes/class-sqlite-operations-scenarios.php';

use JET_AI_Search\Tests\Sqlite_Operations_Scenarios;

try {
	$operation = new Sqlite_Operations_Scenarios( $argv[1], $argv[2], array_slice( $argv, 3 ) );
	$result = $operation->run();
	echo 'RESULT:' . json_encode( $result, JSON_THROW_ON_ERROR ) . "\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, $error . "\n" );
	exit( 1 );
}
