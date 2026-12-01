<?php
namespace JET_AI_Search\Tests\Integration;

use JET_AI_Search\Tests\Sqlite_Fixture;
use JET_AI_Search\Tests\Sqlite_Process;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/includes/class-sqlite-fixture.php';
require_once dirname( __DIR__ ) . '/includes/class-sqlite-process.php';

/**
 * AC-21. Clear 100,000 fragments and their memberships from a live generation.
 *
 * @group slow
 * @group sqlite-buckets
 */
class SqliteBucketsClearVolumeTest extends TestCase {

	/** Run the large clear on a temporary SQLite file in a disposable WordPress request. */
	public function test_clear_volume(): void {
		$root = Sqlite_Fixture::root();
		try {
			self::assertTrue( Sqlite_Process::finish( Sqlite_Process::start( [ 'volume', $root ] ) ) );
		} finally {
			Sqlite_Fixture::remove( $root );
		}
	}
}
