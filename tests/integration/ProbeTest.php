<?php
namespace JET_AI_Search\Tests\Integration;

use JET_AI_Search\Tests\Test_DB;
use JET_AI_Search\Tests\Test_Env;
use JET_AI_Search\Tests\Tidb_Test_Case;

/**
 * AC-02 Read-only probe of a capable fresh server; AC-03 rows 1, 2, 4 and 6 on real servers.
 */
class ProbeTest extends Tidb_Test_Case {

	/**
	 * Server state the probe must not change: tables, TiFlash replicas, latest DDL job.
	 *
	 * @param  \wpdb $db
	 * @return array
	 */
	private function server_state( \wpdb $db ) {
		$job = $db->get_row( 'ADMIN SHOW DDL JOBS 1', ARRAY_A );
		return [
			'tables'   => Test_DB::tables( $db ),
			'replicas' => $db->get_results( 'SELECT TABLE_SCHEMA, TABLE_NAME, REPLICA_COUNT FROM INFORMATION_SCHEMA.TIFLASH_REPLICA ORDER BY TABLE_SCHEMA, TABLE_NAME', ARRAY_A ),
			'ddl_job'  => $job ? $job['JOB_ID'] : null,
		];
	}

	public function test_ac02_capable_fresh_server_is_supported_without_changes() {

		$before = $this->server_state( $this->db );
		$result = $this->adapter()->safe_probe();
		$after  = $this->server_state( $this->db );

		$this->assertSame( [ 'supported' => true, 'reason' => '' ], $result );
		$this->assertSame( $before, $after );

	}

	/**
	 * @return array
	 */
	public function other_servers() {
		return [
			'row 1: stock MySQL 8'    => [ 'MYSQL8', [ 'TiDB', 'MySQL 8.0' ] ],
			'row 2: TiDB v8.3'        => [ 'TIDB83', [ '8.3.0', '8.4.0' ] ],
			'row 4: TiDB w/o TiFlash' => [ 'TIDB_NO_TIFLASH', [ 'TiFlash' ] ],
		];
	}

	/**
	 * @dataProvider other_servers
	 *
	 * @param string   $server
	 * @param string[] $needles
	 */
	public function test_ac03_unsupported_server_gives_reason( $server, array $needles ) {

		$host = Test_Env::probe_host( $server );

		if ( ! Test_DB::reachable( $host ) ) {
			$this->markTestSkipped( "Probe target $server is not running at $host (tests/bin/test-servers.sh start)." );
		}

		$db     = Test_DB::connect_server( $host );
		$before = Test_DB::tables( $db );
		$result = $this->adapter( $db )->safe_probe();

		$this->assertFalse( $result['supported'] );
		foreach ( $needles as $needle ) {
			$this->assertStringContainsString( $needle, $result['reason'] );
		}
		self::assertSafeMessage( $result['reason'] );
		$this->assertSame( $before, Test_DB::tables( $db ) );

	}

	public function test_ac03_row6_missing_privilege_is_named() {

		$env  = Test_Env::main();
		$user = 'jas_noidx';

		$this->db->query( "DROP USER IF EXISTS '$user'@'%'" );
		$this->db->query( "CREATE USER '$user'@'%' IDENTIFIED BY 'jas_pw'" );
		$this->db->query( "GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER ON `{$env['name']}`.* TO '$user'@'%'" );

		try {
			$db     = Test_DB::connect( $this->prefix, array_merge( $env, [ 'user' => $user, 'password' => 'jas_pw' ] ) );
			$before = $this->server_state( $this->db );
			$result = $this->adapter( $db )->safe_probe();

			$this->assertFalse( $result['supported'] );
			$this->assertStringContainsString( 'INDEX', $result['reason'] );
			self::assertSafeMessage( $result['reason'] );
			$this->assertSame( $before, $this->server_state( $this->db ) );
		} finally {
			$this->db->query( "DROP USER IF EXISTS '$user'@'%'" );
		}

	}

}
