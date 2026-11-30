<?php
namespace JET_AI_Search\Tests\Integration;

use JET_AI_Search\Tests\Test_DB;
use JET_AI_Search\Tests\Test_Env;
use JET_AI_Search\Tests\Mysql_Test_Case;
use JET_AI_Search\Vector_Index\Adapters\Mysql_Vector\Adapter;

/**
 * AC-02 Read-only probe of a capable fresh server; AC-03 rows 1, 2 and 5 on real servers.
 */
class ProbeTest extends Mysql_Test_Case {

	/**
	 * State the probe must not change: tables and the saved capability option.
	 *
	 * @param  \wpdb $db
	 * @return array
	 */
	private function server_state( \wpdb $db ) {
		return [
			'tables'       => Test_DB::tables( $db ),
			'capabilities' => get_option( Adapter::CAPABILITIES_OPTION, 'absent' ),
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
			'row 1: MariaDB'   => [ 'MARIADB', [ 'MySQL 9.0', 'MariaDB' ] ],
			'row 2: MySQL 8.0' => [ 'MYSQL8', [ '8.0.', '9.0' ] ],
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

	public function test_ac03_row5_missing_privilege_is_named() {

		$env  = Test_Env::main();
		$user = 'jas_nocreate';

		$this->db->query( "DROP USER IF EXISTS '$user'@'%'" );
		$this->db->query( "CREATE USER '$user'@'%' IDENTIFIED BY 'jas_pw'" );
		$this->db->query( "GRANT SELECT, INSERT, UPDATE, DELETE ON `{$env['name']}`.* TO '$user'@'%'" );

		try {
			$db     = Test_DB::connect( $this->prefix, array_merge( $env, [ 'user' => $user, 'password' => 'jas_pw' ] ) );
			$before = $this->server_state( $this->db );
			$result = $this->adapter( $db )->safe_probe();

			$this->assertFalse( $result['supported'] );
			$this->assertStringContainsString( 'CREATE', $result['reason'] );
			self::assertSafeMessage( $result['reason'] );
			$this->assertSame( $before, $this->server_state( $this->db ) );
		} finally {
			$this->db->query( "DROP USER IF EXISTS '$user'@'%'" );
		}

	}

}
