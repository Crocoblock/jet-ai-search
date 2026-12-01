<?php
namespace JET_AI_Search\Tests\Integration;

use JET_AI_Search\Tests\Sqlite_Fixture;
use JET_AI_Search\Tests\Sqlite_Process;
use JET_AI_Search\Tests\Test_Env;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/includes/class-sqlite-fixture.php';
require_once dirname( __DIR__ ) . '/includes/class-sqlite-process.php';

/**
 * API-002 acceptance scenarios. Each case runs in its own WordPress request on the disposable
 * test install with a loopback fake embeddings provider (tests/bin/api-002-worker.php).
 *
 * The MySQL 9 run covers mysql_scan, mysql_vector and sqlite_buckets. With
 * JET_AI_SEARCH_TEST_MARIADB_VECTOR=1 the same per-backend cases run on mariadb_vector.
 *
 * @group api-002
 */
class EmbeddingDimensionTest extends TestCase {

	/** Scenarios that do not depend on the backend (run on mysql_scan, or the named backend). */
	const GENERAL = [
		'AC-02 fresh site'            => [ 'settings-fresh', 'mysql_scan' ],
		'AC-03 legacy setting'        => [ 'settings-legacy', 'mysql_scan' ],
		'AC-04 validation'            => [ 'settings-validation', 'mysql_scan' ],
		'AC-05 pending job'           => [ 'settings-pending', 'mysql_scan' ],
		'AC-06 unauthorized'          => [ 'settings-unauthorized', 'mysql_scan' ],
		'AC-01 AC-31 snapshot'        => [ 'snapshot', 'mysql_vector' ],
		'AC-17 unreadable dimension'  => [ 'unreadable', 'mysql_vector' ],
		'AC-10 request dimensions'    => [ 'transport-dimensions', 'mysql_scan' ],
		'AC-11 wrong-length response' => [ 'transport-wrong-length', 'mysql_scan' ],
		'AC-18 re-index start'        => [ 'reindex-start', 'mysql_scan' ],
		'AC-24 enable mismatch'       => [ 'enable-mismatch', 'mysql_scan' ],
		'AC-26 scan record'           => [ 'scan-record', 'mysql_scan' ],
		'AC-27 mysql_vector D'        => [ 'native-dimensions', 'mysql_vector' ],
		'AC-29 sqlite_buckets D'      => [ 'sqlite-dimensions', 'sqlite_buckets' ],
		'AC-30 ranking mysql_scan'    => [ 'ranking', 'mysql_scan' ],
		'AC-30 ranking mysql_vector'  => [ 'ranking', 'mysql_vector' ],
		'AC-32 search cost'           => [ 'cost', 'mysql_scan' ],
		'Review: fetch unavailable'   => [ 'fetch-unavailable', 'mysql_scan' ],
		'Review: boundary fixes'      => [ 'review-fixes', 'mysql_scan' ],
	];

	/** Scenarios that run once per backend. */
	const PER_BACKEND = [
		'AC-03 legacy index'   => 'legacy',
		'AC-12 768 round trip' => 'roundtrip-768',
		'AC-13 search'         => 'mismatch-search',
		'AC-14 fetch'          => 'mismatch-fetch',
		'AC-15 auto-fetch'     => 'mismatch-autofetch',
		'AC-16 administration' => 'mismatch-admin',
		'AC-08 AC-09 restore'  => 'mismatch-restore',
		'AC-19 to AC-21'       => 'reindex',
		'AC-22 failure'        => 'reindex-failure',
	];

	/** @return array Named [ scenario, backend ] cases for the configured server. */
	public static function scenarios(): array {
		if ( Test_Env::is_mariadb_vector_run() ) {
			$cases = [
				'AC-28 mariadb_vector D' => [ 'native-dimensions', 'mariadb_vector' ],
				'AC-25 copy mariadb_vector' => [ 'enable-copy', 'mariadb_vector' ],
			];
			$backends = [ 'mariadb_vector' ];
		} else {
			$cases = self::GENERAL + [
				'AC-25 copy mysql_vector'   => [ 'enable-copy', 'mysql_vector' ],
				'AC-25 copy sqlite_buckets' => [ 'enable-copy', 'sqlite_buckets' ],
			];
			$backends = [ 'mysql_scan', 'mysql_vector', 'sqlite_buckets' ];
		}
		foreach ( self::PER_BACKEND as $label => $scenario ) {
			foreach ( $backends as $backend ) {
				$cases[ "$label $backend" ] = [ $scenario, $backend ];
			}
		}
		return $cases;
	}

	/**
	 * @dataProvider scenarios
	 * @param string $scenario
	 * @param string $backend
	 */
	public function test_scenario( string $scenario, string $backend ): void {
		$root = Sqlite_Fixture::root();
		try {
			$result = Sqlite_Process::finish( Sqlite_Process::start( [ $scenario, $backend, $root ], 'api-002-worker.php' ), 300 );
			$this->assertNotFalse( $result );
		} finally {
			Sqlite_Fixture::remove( $root );
		}
	}

}
