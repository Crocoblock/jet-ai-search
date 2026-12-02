<?php
namespace JET_AI_Search\Tests\Integration;

use JET_AI_Search\Tests\Failing_Wpdb;
use JET_AI_Search\Tests\MariaDB_Vector_Test_Case;
use JET_AI_Search\Tests\Test_DB;
use JET_AI_Search\Tests\Test_Env;
use JET_AI_Search\Tests\Vectors;
use JET_AI_Search\Vector_Index\Registry;

/**
 * STORE-004 probe, generation lifecycle, isolation from stock storage and migration.
 *
 * @group mariadb-vector
 */
class MariaDBVectorLifecycleTest extends MariaDB_Vector_Test_Case {

	/**
	 * Snapshot tables, index metadata and options using the fixture administrator.
	 *
	 * @param \wpdb $db Connection to the snapshot's test database.
	 * @return array Comparable snapshot.
	 */
	private function snapshot( \wpdb $db ) {
		$indexes = [];
		foreach ( Test_DB::tables( $db ) as $table ) {
			$indexes[ $table ] = $db->get_results( "SHOW INDEX FROM `$table`", ARRAY_A );
		}
		$wp_db = $GLOBALS['wpdb'];
		$options = $wp_db->get_results( "SELECT option_name, option_value, autoload FROM `{$wp_db->options}` ORDER BY option_name", ARRAY_A );
		return [ $indexes, $options ];
	}

	/** AC-02 and AC-03: prove minimal privileges suffice and each probe is read only. */
	public function test_ac02_ac03_probe_with_real_server_versions_and_grants() {
		$env = Test_Env::main();
		$user = 'jas_' . $this->prefix;
		$role = $user . 'role';
		$account = $this->db->prepare( '%s@%s', $user, '127.0.0.1' );
		$this->assertNotFalse( $this->db->query( "CREATE USER $account" ), $this->db->last_error );
		try {
			$this->assertNotFalse( $this->db->query( "CREATE ROLE `$role`" ), $this->db->last_error );
			$this->assertNotFalse( $this->db->query( "GRANT SELECT, INSERT, UPDATE, DELETE ON `{$env['name']}`.* TO $account" ), $this->db->last_error );
			$restricted = Test_DB::connect( $this->prefix, [ 'user' => $user ] + $env );
			$adapter = $this->adapter( $restricted );
			$before = $this->snapshot( $this->db );
			$result = $adapter->probe();
			$this->assertFalse( $result['supported'] );
			$this->assertStringContainsString( 'CREATE', $result['reason'] );
			self::assertSafeMessage( $result['reason'] );
			$this->assertSame( $before, $this->snapshot( $this->db ) );
			$restricted->close();

			$this->assertNotFalse( $this->db->query( "GRANT CREATE ON `{$env['name']}`.* TO `$role`" ), $this->db->last_error );
			$this->assertNotFalse( $this->db->query( "GRANT `$role` TO $account" ), $this->db->last_error );
			$this->assertNotFalse( $this->db->query( "SET DEFAULT ROLE `$role` FOR $account" ), $this->db->last_error );
			$capable = Test_DB::connect( $this->prefix, [ 'user' => $user ] + $env );
			$adapter = $this->adapter( $capable );
			$this->assertSame( [ 'supported' => true, 'reason' => '' ], $adapter->probe() );
			$this->assertSame( $before, $this->snapshot( $this->db ) );

			// Inline vector index creation and transactional operations need no extra privileges.
			$index = $this->make_live( $adapter );
			$this->assertTrue( $index->replace_post_fragments( 1, Vectors::set( 1, 'post', 2, 1 ) ) );
			$this->assertSame( [ 'post' => 1 ], $index->count_indexed_posts_by_type() );
			$this->assertTrue( $index->clear() );
			$capable->close();

			foreach ( [ 'MYSQL9' => [ 'MySQL', '11.8' ], 'MARIADB' => [ '10.11', '11.8' ] ] as $server => $needles ) {
				$host = Test_Env::probe_host( $server );
				$this->assertTrue( Test_DB::reachable( $host ), "Required disposable probe server $host not reachable." );
				$db = Test_DB::connect_server( $host );
				$before = $this->snapshot( $db );
				$result = $this->adapter( $db )->probe();
				$this->assertFalse( $result['supported'] );
				foreach ( $needles as $text ) {
					$this->assertStringContainsString( $text, $result['reason'] );
				}
				self::assertSafeMessage( $result['reason'] );
				$this->assertSame( $before, $this->snapshot( $db ) );
				$db->close();
			}
		} finally {
			$this->db->query( "DROP USER IF EXISTS $account" );
			$this->db->query( "DROP ROLE IF EXISTS `$role`" );
		}
	}

	/** AC-06, AC-24: verify an empty target and migration via the stock export contract. */
	public function test_ac06_ac24_prepare_and_copy_stock_batches() {
		$expected = [
			3 => Vectors::set( 3, 'post', 1, 3 ),
			5 => Vectors::set( 5, 'page', 3, 5 ),
			8 => Vectors::set( 8, 'post', 2, 8 ),
		];
		$stock = $this->stock( $expected );
		$source = $stock->read_post_batch( 0, 10 );
		$adapter = $this->adapter();
		$this->db->query( "SET SESSION mhnsw_default_distance = 'cosine'" );
		$target = $this->prepare( $adapter );
		$this->assertEuclideanTable( $this->generation_table( $target ) );
		$meta = $this->metadata()[ $target ];
		$this->assertSame( [ '1', 'text-embedding-3-small', '1536', 'staging' ], [ $meta['schema_version'], $meta['model'], $meta['dimension'], $meta['state'] ] );
		$staging = $adapter->get_target_index( $target );
		$this->assertSame( [], $staging->count_indexed_posts_by_type() );
		$this->assertSame( 'mysql_scan', ( new Registry() )->get_active_id() );
		$this->assertSame( $source, $stock->read_post_batch( 0, 10 ) );

		$cursor = 0;
		do {
			$batch = $stock->read_post_batch( $cursor, 2 );
			foreach ( $batch['posts'] as $post_id => $set ) {
				$this->assertTrue( $staging->replace_post_fragments( $post_id, $set ) );
			}
			$cursor = $batch['next_cursor'];
		} while ( ! $batch['done'] );
		$this->assertTrue( $adapter->activate_target( $target ) );
		$this->assertSame( 'mysql_scan', ( new Registry() )->get_active_id() );
		$index = $adapter->create_index();
		$this->assertSame( $stock->count_indexed_posts_by_type(), $index->count_indexed_posts_by_type() );
		$export = $index->read_post_batch( 0, 10 );
		$this->assertSame( array_keys( $expected ), array_keys( $export['posts'] ) );
		foreach ( $expected as $post_id => $set ) {
			$this->assertFragmentsEqual( $export['posts'][ $post_id ], $set, $post_id );
		}
	}

	/** @return array Fixture corruption and the diagnostic that must identify it. */
	public function damage_cases() {
		return [
			'missing metadata' => [ 'missing-meta', 'metadata' ],
			'provisioning' => [ 'provisioning', 'provisioning' ],
			'failed' => [ 'failed', 'failed' ],
			'schema' => [ 'schema', 'schema version' ],
			'model' => [ 'model', 'model' ],
			'dimension' => [ 'dimension', 'dimension' ],
			'missing table' => [ 'table', 'table' ],
			'missing vector index' => [ 'index', 'vector index' ],
			'cosine vector index' => [ 'cosine', 'vector index' ],
		];
	}

	/**
	 * Damage one fixture generation outside the plugin.
	 *
	 * @param int $target Fixture generation.
	 * @param string $damage Fault to introduce.
	 */
	private function damage( $target, $damage ) {
		$table = $this->generation_table( $target );
		$metadata = $this->prefix . 'jet_ai_mdb_vec_meta';
		$sql = [
			'missing-meta' => "DELETE FROM `$metadata` WHERE generation = $target",
			'provisioning' => "UPDATE `$metadata` SET state = 'provisioning' WHERE generation = $target",
			'failed' => "UPDATE `$metadata` SET state = 'failed' WHERE generation = $target",
			'schema' => "UPDATE `$metadata` SET schema_version = 2 WHERE generation = $target",
			'model' => "UPDATE `$metadata` SET model = 'another' WHERE generation = $target",
			'dimension' => "UPDATE `$metadata` SET dimension = 1024 WHERE generation = $target",
			'table' => "DROP TABLE `$table`",
		];
		if ( isset( $sql[ $damage ] ) ) {
			$this->assertNotFalse( $this->db->query( $sql[ $damage ] ), $this->db->last_error );
			return;
		}
		$ddl = $this->assertEuclideanTable( $table );
		$this->assertSame( 1, preg_match( '/VECTOR (?:KEY|INDEX) `([a-z0-9_]+)`/i', $ddl, $key ) );
		// MariaDB can rebuild but cannot add and remove a vector key in the same ALTER.
		$this->assertNotFalse( $this->db->query( "ALTER TABLE `$table` DROP INDEX `{$key[1]}`" ), $this->db->last_error );
		if ( 'cosine' === $damage ) {
			$this->assertNotFalse( $this->db->query( "ALTER TABLE `$table` ADD VECTOR INDEX (embedding) DISTANCE=COSINE" ), $this->db->last_error );
		}
	}

	/**
	 * AC-05, AC-07, AC-09, AC-22: unusable targets remain failed and unusable live storage reports errors.
	 *
	 * @dataProvider damage_cases
	 * @param string $damage Fault to introduce.
	 * @param string $reason Diagnostic content.
	 */
	public function test_ac05_ac07_ac09_unusable_generations( $damage, $reason ) {
		$adapter = $this->adapter();
		$live = $this->prepare( $adapter );
		$this->assertTrue( $adapter->activate_target( $live ) );
		$this->assertTrue( $adapter->create_index()->replace_post_fragments( 10, Vectors::set( 10, 'post', 2, 10 ) ) );
		$staging = $this->prepare( $adapter );
		$this->damage( $staging, $damage );
		$state = $this->metadata();
		$status = $adapter->get_target_status( $staging );
		$this->assertSame( 'failed', $status['status'] );
		$this->assertStringContainsStringIgnoringCase( $reason, $status['reason'] );
		self::assertSafeMessage( $status['reason'], [ 'jet_ai_mdb_vec_' ] );
		$this->assertSame( $status, $adapter->get_target_status( $staging ) );
		$activation = $adapter->activate_target( $staging );
		$this->assertWPError( $activation );
		self::assertSafeMessage( $activation->get_error_message(), [ 'jet_ai_mdb_vec_' ] );
		$this->assertSame( $state, $this->metadata() );

		if ( in_array( $damage, [ 'provisioning', 'failed' ], true ) ) {
			return;
		}
		$this->damage( $live, $damage );
		update_option( Registry::ACTIVE_OPTION, 'mariadb_vector' );
		$tables = Test_DB::tables( $this->db, $this->prefix );
		$probe = $adapter->probe();
		$this->assertFalse( $probe['supported'] );
		$this->assertStringContainsStringIgnoringCase( 'schema' === $damage || 'model' === $damage || 'dimension' === $damage ? 'metadata' : $reason, $probe['reason'] );
		self::assertSafeMessage( $probe['reason'], [ 'jet_ai_mdb_vec_' ] );
		$index = $adapter->create_index();
		$errors = [
			$index->count_indexed_posts_by_type(), $index->read_post_batch( 0, 10 ),
			$index->replace_post_fragments( 10, Vectors::set( 10, 'post', 1, 9 ) ),
			$index->delete_post( 10 ), $index->clear(), $index->search( Vectors::make( 1 ) ),
		];
		foreach ( $errors as $error ) {
			$this->assertWPError( $error );
			self::assertSafeMessage( $error->get_error_message(), [ 'jet_ai_mdb_vec_' ] );
		}
		$this->assertSame( $tables, Test_DB::tables( $this->db, $this->prefix ) );
	}

	/** AC-07 and AC-09: readiness checks the actual metric of a rebuilt vector index. */
	public function test_ac07_readiness_with_an_inherited_vector_index_metric() {
		$adapter = $this->adapter();
		$generation = $this->prepare( $adapter );
		$table = $this->generation_table( $generation );
		$this->damage( $generation, 'index' );
		foreach ( [ 'euclidean' => 'ready', 'cosine' => 'failed' ] as $metric => $status ) {
			$this->assertNotFalse( $this->db->query( $this->db->prepare( 'SET SESSION mhnsw_default_distance = %s', $metric ) ), $this->db->last_error );
			$this->assertNotFalse( $this->db->query( "ALTER TABLE `$table` ADD VECTOR INDEX embedding_vector (embedding)" ), $this->db->last_error );
			$this->assertSame( $status, $adapter->get_target_status( $generation )['status'] );
			if ( 'failed' === $status ) {
				$this->assertWPError( $adapter->activate_target( $generation ) );
			}
			$this->assertNotFalse( $this->db->query( "ALTER TABLE `$table` DROP INDEX embedding_vector" ), $this->db->last_error );
		}
	}

	/** @return array SQL fault schedules, expected persisted state and fragment table existence. */
	public function prepare_failures() {
		return [
			'metadata creation' => [ '/^CREATE TABLE.*_meta/i', '', null, false ],
			'metadata insert' => [ '/^INSERT INTO.*_meta/i', '', null, false ],
			'fragment creation' => [ '/^CREATE TABLE.*_g[0-9]+/i', '', 'failed', false ],
			'mark failure' => [ '/^CREATE TABLE.*_g[0-9]+/i', '/^UPDATE.*_meta.*failed/is', 'provisioning', false ],
			'index verification' => [ '/SHOW CREATE TABLE.*_g[0-9]+/i', '', 'failed', true ],
			'mark staging' => [ '/^UPDATE.*_meta.*staging/is', '', 'failed', true ],
		];
	}

	/**
	 * AC-08, AC-22: failed provisioning never changes the source and retries safely.
	 *
	 * @dataProvider prepare_failures
	 * @param string $pattern SQL to reject.
	 * @param string $second Optional second failure pattern.
	 * @param string|null $expected Expected persisted state, if reserved.
	 * @param bool $has_table Whether the already-created fragment table must remain.
	 */
	public function test_ac08_failed_prepare_and_retry( $pattern, $second, $expected, $has_table ) {
		$source = $this->stock( [ 10 => Vectors::set( 10, 'post', 2, 10 ) ] );
		$before = $source->read_post_batch( 0, 10 );
		$db = Test_DB::connect( $this->prefix, null, Failing_Wpdb::class );
		$adapter = $this->adapter( $db );
		$db->fail_on( $pattern );
		if ( $second ) {
			$db->also_fail_on( $second );
		}
		$error = $adapter->prepare_target();
		$generation = null === $expected ? null : 1;
		$this->assertDatabaseFailure( $error, $generation );
		$this->assertSame(
			$has_table ? [ $this->generation_table( 1 ) ] : [],
			Test_DB::tables( $this->db, $this->prefix . 'jet_ai_mdb_vec_g' )
		);
		if ( null === $generation ) {
			$this->assertSame( [], $this->metadata() );
		} else {
			$this->assertSame( $expected, $this->metadata()[1]['state'] );
			$this->assertSame( 'failed', $adapter->get_target_status( 1 )['status'] );
			$this->assertWPError( $adapter->activate_target( 1 ) );
		}
		$retry = $this->prepare( $adapter );
		$this->assertGreaterThan( $generation ?? 0, $retry );
		$this->assertSame( [], $adapter->get_target_index( $retry )->count_indexed_posts_by_type() );
		$this->assertSame( 'mysql_scan', ( new Registry() )->get_active_id() );
		$this->assertSame( $before, $source->read_post_batch( 0, 10 ) );
	}

	/** AC-07, AC-09, AC-23: a new prepare preserves existing generations and activates atomically. */
	public function test_ac07_ac09_ac23_preserve_and_promote_generations() {
		$db = Test_DB::connect( $this->prefix, null, Failing_Wpdb::class );
		$adapter = $this->adapter( $db );
		$first_index = $this->make_live( $adapter );
		$this->assertTrue( $first_index->replace_post_fragments( 10, Vectors::set( 10, 'post', 2, 1 ) ) );
		$old = $this->prepare( $adapter );
		$old_index = $adapter->get_target_index( $old );
		$this->assertTrue( $old_index->replace_post_fragments( 20, Vectors::set( 20, 'post', 2, 2 ) ) );
		$tables = [ $this->generation_table( 1 ), $this->generation_table( $old ) ];
		$ddls = array_map( [ $this, 'assertEuclideanTable' ], $tables );
		$rows = array_map( [ $this, 'raw_rows' ], $tables );
		$before = $this->metadata();

		// An unrecorded matching table must also reserve its generation number.
		$orphan = $this->generation_table( $old + 4 );
		$this->assertNotFalse( $this->db->query( "CREATE TABLE `$orphan` LIKE `{$tables[0]}`" ), $this->db->last_error );
		$target = $this->prepare( $adapter );
		$this->assertGreaterThan( $old + 4, $target );
		$this->assertSame( $before, array_intersect_key( $this->metadata(), $before ) );
		$this->assertSame( $ddls, array_map( [ $this, 'assertEuclideanTable' ], $tables ) );
		$this->assertSame( $rows, array_map( [ $this, 'raw_rows' ], $tables ) );
		$staging = $adapter->get_target_index( $target );
		$this->assertSame( [], $staging->count_indexed_posts_by_type() );
		$this->assertWPError( $adapter->activate_target( $old ) );
		$set = array_fill( 0, 1000, Vectors::fragment( 30, 'page', 30 ) );
		$this->assertTrue( $staging->replace_post_fragments( 30, $set ) );
		for ( $i = 0; $i < 2; ++$i ) {
			$this->assertSame( 'ready', $adapter->get_target_status( $target )['status'] );
		}

		$before = $this->metadata();
		$db->fail_on( '/^UPDATE.*_meta.*SET state.*live/is', 2 );
		$error = $adapter->activate_target( $target );
		$this->assertDatabaseFailure( $error, $target );
		$this->assertSame( $before, $this->metadata() );
		$this->assertTrue( $adapter->activate_target( $target ) );
		$this->assertSame( 'retired', $this->metadata()[1]['state'] );
		$this->assertSame( 'live', $this->metadata()[ $target ]['state'] );
		// Activating the same, already live latest target again succeeds without changes (API-002 resume).
		$after = $this->metadata();
		$this->assertTrue( $adapter->activate_target( $target ) );
		$this->assertSame( $after, $this->metadata() );
		$this->assertSame( $rows, array_map( [ $this, 'raw_rows' ], $tables ) );
		$index = $adapter->create_index();
		$this->assertSame( [ 'page' => 1 ], $index->count_indexed_posts_by_type() );
		$this->assertTrue( $index->replace_post_fragments( 10, Vectors::set( 10, 'post', 1, 99 ) ) );
		$this->assertSame( $rows, array_map( [ $this, 'raw_rows' ], $tables ) );
		$this->assertSame( 'mysql_scan', ( new Registry() )->get_active_id() );
	}
}
