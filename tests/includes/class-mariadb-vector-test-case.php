<?php
namespace JET_AI_Search\Tests;

use JET_AI_Search\Vector_Index\Registry;
use JET_AI_Search\Vector_Index\Target_Lifecycle;

/**
 * STORE-004 fixtures on the disposable vector-capable MariaDB WordPress database.
 */
abstract class MariaDB_Vector_Test_Case extends Mysql_Test_Case {

	/** Connect with its own prefix when the suite targets the dedicated vector server. */
	protected function set_up() {
		if ( ! Test_Env::is_mariadb_vector_run() ) {
			$this->markTestSkipped( 'Select the disposable MariaDB 11.8 WordPress database for STORE-004.' );
		}
		parent::set_up();
		$this->assertStringContainsString( 'MariaDB', $this->db->db_server_info() );
		$this->assertSame( '0', (string) $this->db->get_var( "SELECT VEC_DISTANCE_EUCLIDEAN(VEC_FromText('[1]'), VEC_FromText('[1]'))" ), $this->db->last_error );
	}

	/** Restore options and drop only the generated prefixes when setup opened a connection. */
	protected function tear_down() {
		if ( $this->db ) {
			parent::tear_down();
		}
	}

	/**
	 * Resolve the real default descriptor and bind it to this fixture's connection.
	 *
	 * @param \wpdb|null $db Optional fixture connection.
	 * @return \JET_AI_Search\Vector_Index\Adapter The registered lifecycle adapter.
	 */
	protected function adapter( $db = null ) {
		$descriptor = ( new Registry() )->get( 'mariadb_vector' );
		$this->assertInstanceOf( Target_Lifecycle::class, $descriptor, 'The MariaDB adapter and target lifecycle must be registered.' );
		return new $descriptor( $db ?: $this->db );
	}

	/**
	 * Prepare a target and assert immediate readiness.
	 *
	 * @param Target_Lifecycle|null $adapter Optional backend bound to a particular fixture.
	 * @return int Ready staging generation number.
	 */
	protected function prepare( $adapter = null ) {
		$adapter = $adapter ?: $this->adapter();
		$target = $adapter->prepare_target();
		$this->assertNotWPError( $target );
		$this->assertIsInt( $target );
		$this->assertSame( 'ready', $adapter->get_target_status( $target )['status'] );
		return $target;
	}

	/**
	 * Prepare and activate through the adapter before resolving a live strategy.
	 *
	 * @param Target_Lifecycle|null $adapter Optional fixture adapter.
	 * @return \JET_AI_Search\Vector_Index\Index_Interface Live strategy.
	 */
	protected function make_live( $adapter = null ) {
		$adapter = $adapter ?: $this->adapter();
		$target = $this->prepare( $adapter );
		$result = $adapter->activate_target( $target );
		$this->assertNotWPError( $result );
		$this->assertTrue( $result );
		return $adapter->create_index();
	}

	/**
	 * Name of the specified fixture generation table.
	 *
	 * @param int $generation Highest or explicit generation number.
	 * @param \wpdb|null $db Unused connection from the base test signature.
	 * @param string|null $prefix Alternate fixture prefix.
	 * @return string Trusted fixture table name.
	 */
	protected function generation_table( $generation, $db = null, $prefix = null ) {
		return ( $prefix ?: $this->prefix ) . 'jet_ai_mdb_vec_g' . $generation;
	}

	/**
	 * Read metadata rows keyed by generation.
	 *
	 * @param \wpdb|null $db Optional connection.
	 * @param string|null $prefix Optional prefix.
	 * @return array<string,array> Fixture rows in generation order.
	 */
	protected function metadata( $db = null, $prefix = null ) {
		$db = $db ?: $this->db;
		$table = ( $prefix ?: $this->prefix ) . 'jet_ai_mdb_vec_meta';
		if ( ! in_array( $table, Test_DB::tables( $db, $table ), true ) ) {
			return [];
		}
		return array_column( $db->get_results( "SELECT * FROM `$table` ORDER BY generation", ARRAY_A ), null, 'generation' );
	}

	/**
	 * Resolve and seed the stock index for the same prefix as the MariaDB fixture.
	 *
	 * @param array[] $posts Posts keyed by ID with fragment sets.
	 * @return \JET_AI_Search\Vector_Index\Index_Interface Seeded stock strategy.
	 */
	protected function stock( array $posts ) {
		$db = new class( $this->db ) extends \JET_AI_Search\Vector_Index\Adapters\Mysql_Scan\DB {
			/** @var \wpdb Fixture connection. */
			private $connection;

			/** @param \wpdb $db Connection for stock source storage. */
			public function __construct( \wpdb $db ) {
				$this->connection = $db;
			}

			/** @return \wpdb Connection bound to this test prefix. */
			public function wpdb() {
				return $this->connection;
			}
		};
		Test_DB::create_options_table( $this->db );
		$index = new \JET_AI_Search\Vector_Index\Adapters\Mysql_Scan\Index( $db );
		$this->assertSame( 'mysql_scan', ( new Registry() )->get( 'mysql_scan' )->get_id() );
		foreach ( $posts as $post_id => $set ) {
			$this->assertTrue( $index->replace_post_fragments( $post_id, $set ) );
		}
		return $index;
	}

	/**
	 * Check the relevant index definition in actual MariaDB DDL.
	 *
	 * @param string $table Fixture table.
	 * @return string Canonical server-generated DDL for comparisons.
	 */
	protected function assertEuclideanTable( $table ) {
		$ddl = $this->db->get_row( "SHOW CREATE TABLE `$table`", ARRAY_N )[1];
		$this->assertMatchesRegularExpression( '/`embedding` vector\(1536\) NOT NULL/i', $ddl );
		$this->assertSame( 1, preg_match_all( '/\bVECTOR (?:KEY|INDEX)\b/i', $ddl ) );
		$this->assertMatchesRegularExpression( '/VECTOR (?:KEY|INDEX) [^(]+\s*\(`embedding`\).*`?DISTANCE`?\s*=\s*[\x27\x22]?euclidean/i', $ddl );
		$this->assertStringContainsString( 'ENGINE=InnoDB', $ddl );
		return $ddl;
	}

	/**
	 * Read fragments including the server-assigned row ID and raw vector bytes.
	 *
	 * @param string $table Fixture table.
	 * @param \wpdb|null $db Optional connection.
	 * @return array Persisted fragment rows in replacement order.
	 */
	protected function raw_rows( $table, $db = null ) {
		$db = $db ?: $this->db;
		return $db->get_results( "SELECT id, post_id, ordinal, source, post_title, post_url, fragment, HEX(CAST(embedding AS BINARY)) AS embedding FROM `$table` ORDER BY post_id, ordinal", ARRAY_A );
	}

	/**
	 * Assert a private database diagnostic and a safe public error.
	 *
	 * @param mixed $error Operation result.
	 * @param int|null $number Expected generation, absent before reservation.
	 */
	protected function assertDatabaseFailure( $error, $number ) {
		$this->assertWPError( $error );
		$data = $error->get_error_data();
		$this->assertSame( 'mariadb_vector', $data['backend'] );
		$this->assertNotEmpty( $data['db_error'] ?? '' );
		if ( null === $number ) {
			$this->assertArrayNotHasKey( 'generation', $data );
		} else {
			$this->assertSame( $number, $data['generation'] );
		}
		self::assertSafeMessage( $error->get_error_message(), [ 'jet_ai_mdb_vec_', $data['db_error'] ] );
	}
}
