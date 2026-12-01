<?php
namespace JET_AI_Search\Tests\Integration;

use JET_AI_Search\Tests\Sqlite_Fixture;
use JET_AI_Search\Tests\Sqlite_Process;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/includes/class-sqlite-fixture.php';
require_once dirname( __DIR__ ) . '/includes/class-sqlite-process.php';

/**
 * Exercise each storage scenario through a fresh disposable WordPress request.
 *
 * @group sqlite-buckets
 */
class SqliteBucketsTest extends TestCase {

	/** @return array Named cases with independent constant, option and filesystem state. */
	public static function scenarios(): array {
		$names = [
			'probe-private', 'probe-public', 'probe-undefined', 'probe-empty', 'probe-number', 'probe-relative',
			'probe-absent', 'probe-file', 'probe-no-write', 'probe-no-execute', 'probe-uploads-missing',
			'probe-folder-link', 'probe-folder-file', 'probe-uploads-no-write', 'probe-invalid-token',
			'canonical-wordpress', 'canonical-wordpress-child', 'canonical-content', 'canonical-uploads',
			'canonical-docroot', 'canonical-link-inside', 'canonical-link-outside', 'canonical-parent',
			'canonical-docroot-nested', 'canonical-equal',
			'open-basedir-outside', 'open-basedir-inside', 'open-basedir-unset',
			'lifecycle', 'protected', 'failure-boundary', 'activation', 'older-files',
			'protection-missing-htaccess', 'protection-missing-index', 'protection-unwritable',
			'protection-incompatible', 'protection-link', 'protection-staging',
			'operations', 'validation', 'rollback', 'export', 'isolation', 'binding', 'stock-copy',
			'wp-search', 'wp-transaction', 'race', 'locking', 'snapshot',
			'relocation-copy', 'relocation-alias', 'relocation-public',
		];
		foreach ( [ 'live', 'staging' ] as $state ) {
			foreach ( [
				'record', 'provisioning', 'failed', 'empty-location', 'other-generation', 'deleted', 'symlink',
				'unreadable', 'database', 'journal', 'table', 'index', 'schema-version', 'model',
				'dimension', 'projection', 'token', 'number', 'plane-count', 'plane-size',
			] as $damage ) {
				$names[] = 'damage-' . $state . '-' . $damage;
			}
		}
		foreach ( [ 'title', 'url', 'text', 'type', 'short-blob', 'nan' ] as $corruption ) {
			$names[] = 'corrupt-' . $corruption;
		}
		return array_combine( $names, array_map( static function ( $name ) { return [ $name ]; }, $names ) );
	}

	/**
	 * Run one isolated case and surface failures from the entry point under test.
	 *
	 * @param string $scenario Named fixture and assertions.
	 * @dataProvider scenarios
	 */
	public function test_storage_contract( string $scenario ): void {
		self::run_scenario( $scenario );
	}

	/** Run the scenario and tear down its isolated filesystem even on baseline failure. */
	protected static function run_scenario( string $scenario ): void {
		if ( function_exists( 'posix_geteuid' ) && 0 === posix_geteuid()
			&& preg_match( '/no-write|no-execute|unwritable|unreadable/', $scenario ) ) {
			self::markTestSkipped( 'Permission checks require a non-root process.' );
		}
		$root = Sqlite_Fixture::root();
		try {
			self::assertTrue( Sqlite_Process::finish( Sqlite_Process::start( [ $scenario, $root ] ) ) );
		} finally {
			Sqlite_Fixture::remove( $root );
		}
	}
}
