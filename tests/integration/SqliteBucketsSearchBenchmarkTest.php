<?php
namespace JET_AI_Search\Tests\Integration;

use JET_AI_Search\Tests\Sqlite_Fixture;
use JET_AI_Search\Tests\Sqlite_Process;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/includes/class-sqlite-fixture.php';
require_once dirname( __DIR__ ) . '/includes/class-sqlite-process.php';

/**
 * AC-26. Measure SQLite retrieval against the stock scan on disposable MySQL.
 *
 * @group slow
 * @group search-005
 */
class SqliteBucketsSearchBenchmarkTest extends TestCase {

	/** @return array Required benchmark sizes. */
	public static function sizes(): array {
		return [ '1k' => [ 1000 ], '10k' => [ 10000 ], '100k' => [ 100000 ] ];
	}

	/**
	 * Run the measurement in a disposable worker and emit every measured sample.
	 *
	 * @dataProvider sizes
	 * @param int $size Required fragment count.
	 */
	public function test_ac26_measure_recall_latency_and_memory( int $size ): void {
		if ( ! function_exists( 'memory_reset_peak_usage' ) ) {
			self::markTestSkipped( 'The retrieval memory benchmark requires PHP 8.2 or later.' );
		}
		$root = Sqlite_Fixture::root();
		try {
			$results = Sqlite_Process::finish( Sqlite_Process::start( [ 'search-benchmark', $root, $size ] ), 2400 );
			self::assertSame( [ 'unfiltered', 'filtered' ], array_keys( $results ) );
			foreach ( $results as $mode => $result ) {
				self::assertCount( 20, $result['samples'] );
				fwrite( STDERR, "\nSEARCH-005 AC-26 $size $mode " . json_encode( $result, JSON_THROW_ON_ERROR ) . "\n" );
			}
		} finally {
			Sqlite_Fixture::remove( $root );
		}
	}
}
