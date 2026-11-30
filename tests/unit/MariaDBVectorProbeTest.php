<?php
namespace JET_AI_Search\Tests\Unit;

use JET_AI_Search\Tests\Fake_Error;
use JET_AI_Search\Tests\Fake_Wpdb;
use JET_AI_Search\Tests\Mysql_Test_Case;
use JET_AI_Search\Tests\Vectors;
use JET_AI_Search\Vector_Index\Registry;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * STORE-004 registration, ordered capability checks, safe identifiers and diagnostics.
 *
 * @group mariadb-vector
 */
class MariaDBVectorProbeTest extends TestCase {

	/** AC-01: the plugin's default registry supplies all four ordered setup steps. */
	public function test_ac01_registered_descriptor() {
		$rows = array_values( array_filter( ( new Registry() )->get_admin_snapshot()['adapters'], static function ( $row ) {
			return 'mariadb_vector' === $row['id'];
		} ) );
		$this->assertCount( 1, $rows );
		$this->assertTrue( $rows[0]['implemented'], 'The MariaDB descriptor must be registered.' );
		$this->assertSame( 'MariaDB vector index', $rows[0]['name'] );
		$this->assertNotEmpty( $rows[0]['description'] );
		$steps = $rows[0]['setup'];
		$this->assertCount( 4, $steps );
		foreach ( [ 'MariaDB 11.8', 'InnoDB', 'MySQL' ] as $text ) {
			$this->assertStringContainsString( $text, $steps[0] );
		}
		foreach ( [ 'SELECT', 'INSERT', 'UPDATE', 'DELETE', 'CREATE' ] as $privilege ) {
			$this->assertStringContainsString( $privilege, $steps[1] );
		}
		$this->assertStringContainsString( 'Enable', $steps[2] );
		$this->assertStringContainsStringIgnoringCase( 'approximate', $steps[3] );
		$this->assertWPErrorForDuplicate();
	}

	/** The built-in registration cannot be replaced through the registry. */
	private function assertWPErrorForDuplicate() {
		$registry = new Registry();
		$this->assertInstanceOf( \WP_Error::class, $registry->register( $registry->get( 'mariadb_vector' ) ) );
	}

	/**
	 * Supply a fake connection for each capability response.
	 *
	 * @param string $version Server identity returned by wpdb.
	 * @param string $prefix Site prefix under test.
	 * @return Fake_Wpdb Scripted connection and statement log.
	 */
	private function capable( $version, $prefix ) {
		$db = new class( $version, $prefix ) extends Fake_Wpdb {
			/** @var string Reported server identity. */
			private $version;

			/**
			 * @param string $version Server identity.
			 * @param string $prefix Site prefix.
			 */
			public function __construct( $version, $prefix ) {
				parent::__construct( $prefix );
				$this->version = $version;
			}

			/** @return string Scripted server identity. */
			public function db_server_info() {
				return $this->version;
			}
		};
		return $db
			->on( '/VEC_DISTANCE_EUCLIDEAN/i', [ [ 'distance' => '5' ] ] )
			->on( '/mhnsw/i', [ [ 'Variable_name' => 'mhnsw_default_distance', 'Value' => 'euclidean' ] ] )
			->on( '/SHOW ENGINES|INFORMATION_SCHEMA\.ENGINES/i', [ [ 'Engine' => 'InnoDB', 'Support' => 'DEFAULT' ] ] )
			->on( '/SHOW GRANTS/i', [ [ 'grant' => "GRANT ALL PRIVILEGES ON *.* TO 'wp'@'localhost'" ] ] );
	}

	/**
	 * @return array Probe cases, reason fragments and queries forbidden after the failure.
	 */
	public function probe_cases() {
		return [
			'row 1 MySQL' => [ '9.7.4', 'wptests_', '', null, [ '11.8', 'MySQL' ], '/.*/' ],
			'row 1 TiDB' => [ '5.7.25-TiDB-v8.5.0', 'wptests_', '', null, [ '11.8', 'TiDB' ], '/.*/' ],
			'row 2 and 5 fail' => [ '5.5.5-10.11.9-MariaDB', 'wptests_', '/ENGINES/i', [], [ '10.11.9', '11.8' ], '/.*/' ],
			'row 2 rolling release' => [ '11.7.2-MariaDB', 'wptests_', '', null, [ '11.7.2', '11.8' ], '/.*/' ],
			'row 3 SQL error' => [ '11.8.0-MariaDB', 'wptests_', '/VEC_DISTANCE_EUCLIDEAN/i', new Fake_Error( 'raw-server-error' ), [ 'vector support' ], '/mhnsw|ENGINES|GRANTS/i' ],
			'row 3 wrong distance' => [ '11.8.0-MariaDB', 'wptests_', '/VEC_DISTANCE_EUCLIDEAN/i', [ [ 'distance' => '0' ] ], [ 'vector support' ], '/mhnsw|ENGINES|GRANTS/i' ],
			'row 4 no variables' => [ '11.8.0-MariaDB', 'wptests_', '/mhnsw/i', [], [ 'vector indexes' ], '/ENGINES|GRANTS/i' ],
			'row 4 unreadable' => [ '11.8.0-MariaDB', 'wptests_', '/mhnsw/i', new Fake_Error( 'raw-server-error' ), [ 'vector indexes' ], '/ENGINES|GRANTS/i' ],
			'row 5 InnoDB disabled' => [ '11.8.0-MariaDB', 'wptests_', '/ENGINES/i', [ [ 'Engine' => 'InnoDB', 'Support' => 'NO' ] ], [ 'InnoDB' ], '/GRANTS/i' ],
			'row 6 unreadable grants' => [ '11.8.0-MariaDB', 'wptests_', '/SHOW GRANTS/i', new Fake_Error( 'raw-server-error' ), [ 'privileges could not be verified' ], '/SHOW (?:CREATE )?TABLE/i' ],
			'row 7 missing privileges' => [ '11.8.0-MariaDB', 'wptests_', '/SHOW GRANTS/i', [ [ 'grant' => "GRANT SELECT, INSERT, DELETE ON `jet_ai_search_tests`.* TO 'wp'@'localhost'" ] ], [ 'UPDATE', 'CREATE' ], '/SHOW (?:CREATE )?TABLE/i' ],
			'row 8 unsafe prefix' => [ '11.8.0-MariaDB', 'wp-x`_', '', null, [ 'prefix' ], '/wp-x|SHOW (?:CREATE )?TABLE/i' ],
			'row 8 oversized prefix' => [ '11.8.0-MariaDB', str_repeat( 'p', 60 ), '', null, [ 'prefix', 'too long' ], '/SHOW (?:CREATE )?TABLE/i' ],
			'11.8.0' => [ '11.8.0-MariaDB', 'wptests_', '', null, [], '/SHOW (?:CREATE )?TABLE/i' ],
			'11.8.3 compatibility prefix' => [ '5.5.5-11.8.3-MariaDB-log', 'wptests_', '', null, [], '/SHOW (?:CREATE )?TABLE/i' ],
			'12.1.2' => [ '12.1.2-MariaDB', 'wptests_', '', null, [], '/SHOW (?:CREATE )?TABLE/i' ],
		];
	}

	/**
	 * AC-03, AC-04, AC-21, AC-22: inspect the reason and SQL log for each environment.
	 *
	 * @dataProvider probe_cases
	 * @param string $version Server identity.
	 * @param string $prefix Database table prefix.
	 * @param string $pattern Query to override, if any.
	 * @param mixed $answer Scripted response to the override.
	 * @param string[] $reason Expected reason fragments, empty when capable.
	 * @param string $forbidden SQL for checks after the first failure.
	 */
	public function test_ac03_ac04_probe_order_and_identity( $version, $prefix, $pattern, $answer, array $reason, $forbidden ) {
		$db = $this->capable( $version, $prefix );
		if ( $pattern ) {
			$db->on( $pattern, $answer );
		}
		$descriptor = ( new Registry() )->get( 'mariadb_vector' );
		$this->assertNotNull( $descriptor, 'The MariaDB probe is missing from the registry.' );
		$adapter = new $descriptor( $db );
		$result = $adapter->probe();
		$this->assertSame( ! $reason, $result['supported'], $result['reason'] );
		if ( $reason ) {
			foreach ( $reason as $text ) {
				$this->assertStringContainsStringIgnoringCase( $text, $result['reason'] );
			}
			Mysql_Test_Case::assertSafeMessage( $result['reason'], [ 'raw-server-error' ] );
		} else {
			$this->assertSame( '', $result['reason'] );
		}
		$this->assertSame( [], $db->queries_matching( $forbidden ) );
		$this->assertSame( [], $db->queries_matching( '/^\s*(CREATE|ALTER|DROP|TRUNCATE|INSERT|UPDATE|DELETE|START)\b/i' ) );
	}

	/** AC-12 and AC-25: validate before writes and return a query-free search error. */
	public function test_ac12_validation_and_ac25_search_do_not_issue_sql() {
		$db = $this->capable( '11.8.0-MariaDB', 'wptests_' );
		$db->on( '/SELECT .*state.*live/i', [ [
			'generation' => '1', 'schema_version' => '1', 'model' => 'text-embedding-3-small',
			'dimension' => '1536', 'state' => 'live',
		] ] )->on( '/SHOW CREATE TABLE/i', [ [ 'Table' => 'wptests_jet_ai_mdb_vec_g1', 'Create Table' => "CREATE TABLE `wptests_jet_ai_mdb_vec_g1` (\n  `embedding` vector(1536) NOT NULL,\n  VECTOR KEY `embedding_vector` (`embedding`) DISTANCE=euclidean\n) ENGINE=InnoDB" ] ] )
			->on( '/SHOW TABLES LIKE .*meta/i', [ [ 'table' => 'wptests_jet_ai_mdb_vec_meta' ] ] )
			->on( '/SHOW TABLES LIKE .*g1/i', [ [ 'table' => 'wptests_jet_ai_mdb_vec_g1' ] ] );
		$descriptor = ( new Registry() )->get( 'mariadb_vector' );
		$this->assertNotNull( $descriptor, 'The MariaDB strategy is missing from the registry.' );
		$index = ( new $descriptor( $db ) )->create_index();
		$db->log = [];
		$search = $index->search( Vectors::make( 1 ) );
		$this->assertInstanceOf( \WP_Error::class, $search );
		$this->assertStringContainsStringIgnoringCase( 'semantic search is not yet available', $search->get_error_message() );
		$this->assertSame( 'mariadb_vector', $search->get_error_data()['backend'] );
		$this->assertSame( 1, $search->get_error_data()['generation'] );
		$invalid = Vectors::fragment( 10, 'post', 2 );
		$invalid['embedding'][0] = '0.12';
		$this->assertInstanceOf( \WP_Error::class, $index->replace_post_fragments( 10, [ Vectors::fragment( 10, 'post', 1 ), $invalid ] ) );
		$this->assertSame( [], $db->log );
	}
}
