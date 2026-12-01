<?php
namespace JET_AI_Search\Tests\Integration;

use JET_AI_Search\Tests\MariaDB_Search_Wpdb;
use JET_AI_Search\Tests\MariaDB_Vector_Test_Case;
use JET_AI_Search\Tests\Search_Fixtures as F;
use JET_AI_Search\Tests\Test_DB;
use JET_AI_Search\Tests\Vectors;
use JET_AI_Search\Vector_Index\Registry;

/**
 * SEARCH-004 retrieval through the native vector index on disposable MariaDB 11.8.
 *
 * Fixtures are written through STORE-004's target lifecycle and replace_post_fragments().
 *
 * @group mariadb-vector
 */
class MariaDBVectorRetrievalTest extends MariaDB_Vector_Test_Case {

	/** Use a recording connection for every fixture site. */
	protected function set_up() {
		parent::set_up();
		$this->db = Test_DB::connect( $this->prefix, null, MariaDB_Search_Wpdb::class );
	}

	/**
	 * Write complete fragment sets grouped by post, in row order.
	 *
	 * @param \JET_AI_Search\Vector_Index\Index_Interface $index Destination strategy.
	 * @param array[] $rows Each row: post ID, post type and leading coordinates.
	 */
	private function seed( $index, array $rows ) {
		$posts = [];
		foreach ( $rows as [ $id, $type, $coordinates ] ) {
			$posts[ $id ][] = [
				'post_title' => "Post $id",
				'post_url'   => "https://example.org/?p=$id",
				'fragment'   => 'Fragment ' . count( $posts[ $id ] ?? [] ) . " of post $id",
				'source'     => $type,
				'embedding'  => F::vector( ...$coordinates ),
			];
		}
		foreach ( $posts as $id => $fragments ) {
			$this->assertTrue( $index->replace_post_fragments( $id, $fragments ) );
		}
	}

	/** @return array[] Shared fixture rows. */
	private static function shared() {
		return [
			[ 20, 'post', [ 0.375 ] ], [ 20, 'post', [ 0.125 ] ], [ 20, 'post', [ 0.1875 ] ],
			[ 10, 'post', [ 0, 0.125 ] ], [ 30, 'page', [ 0.25 ] ], [ 40, 'post', [ 0.5 ] ], [ 50, 'post', [ 0.75 ] ],
		];
	}

	/** @return array[] Crowded fixture rows. */
	private static function crowded() {
		$rows = [];
		for ( $k = 1; $k <= 40; $k++ ) {
			$rows[] = [ 10, 'post', [ $k / 1024 ] ];
		}
		return array_merge( $rows, [ [ 20, 'post', [ 0.25 ] ], [ 30, 'post', [ 0.3125 ] ], [ 40, 'post', [ 0.375 ] ] ] );
	}

	/**
	 * Live strategy holding the given rows.
	 *
	 * @param array[] $rows Fixture rows.
	 * @return \JET_AI_Search\Vector_Index\Index_Interface Live strategy, re-resolved after seeding.
	 */
	private function live( array $rows ) {
		$adapter = $this->adapter();
		$this->seed( $this->make_live( $adapter ), $rows );
		$this->db->retrievals = [];
		return $adapter->create_index();
	}

	/**
	 * Post IDs of a successful search.
	 *
	 * @param mixed $result Search result.
	 * @return int[] IDs in rank order.
	 */
	private function ids( $result ) {
		$this->assertNotWPError( $result );
		return array_column( $result, 'post_id' );
	}

	/** AC-01: retrieval statements use the generation's vector index. */
	public function test_ac01_native_indexed_retrieval() {
		$adapter = $this->adapter();
		$index = $this->make_live( $adapter );
		for ( $post = 1; $post <= 250; $post++ ) {
			$this->assertTrue( $index->replace_post_fragments( $post, Vectors::set( $post, 0 === $post % 3 ? 'page' : 'post', 4, $post * 4 ) ) );
		}
		$this->assertSame( '1000', (string) $this->db->get_var( 'SELECT COUNT(*) FROM `' . $this->generation_table( 1 ) . '`' ) );
		$this->db->retrievals = [];

		$hits = $adapter->create_index()->search( Vectors::make( 4 ), [ 'post_types' => [ 'page' ], 'threshold' => 1000.0, 'limit' => 10 ] );

		$this->assertCount( 10, $this->ids( $hits ) );
		$this->assertNotEmpty( $this->db->retrievals );
		foreach ( $this->db->retrievals as $retrieval ) {
			$sql = $retrieval['sql'];
			$this->assertMatchesRegularExpression( '/^\s*SELECT\s.*\bid\b.*\bsource\b.*\bpost_id\b.*VEC_DISTANCE_EUCLIDEAN\(embedding, VEC_FromText\(\'\[[^\']+\]\'\)\)/is', $sql );
			$this->assertSame( 1, preg_match( '/ORDER BY\s+VEC_DISTANCE_EUCLIDEAN\(embedding, VEC_FromText\(\'(\[[^\']+\])\'\)\)(\s+ASC)?\s+LIMIT\s+\d+\s*$/is', $sql, $vector ) );
			$decoded = json_decode( $vector[1], true );
			$this->assertCount( Vectors::D, $decoded );
			$this->assertSame( [], array_filter( $decoded, static function ( $value ) {
				return ! is_int( $value ) && ! is_float( $value );
			} ) );
			$plan = $this->db->get_row( 'EXPLAIN ' . $sql, ARRAY_A );
			$this->assertSame( '', $this->db->last_error );
			$this->assertSame( 'embedding_vector', $plan['key'] ?? null, 'EXPLAIN must report the vector index.' );
		}
	}

	/** AC-02: closest fragment per post, ordered by distance and post ID, limited to distinct posts. */
	public function test_ac02_ranked_distinct_hits() {
		$index = $this->live( self::shared() );
		$result = $index->search( F::vector(), [ 'threshold' => 0.5, 'limit' => 3 ] );
		$this->assertSame( F::hits( [ 10 => 0.125, 20 => 0.125, 30 => 0.25 ] ), $result );
		$this->assertSame( [ 10, 20 ], $this->ids( $index->search( F::vector(), [ 'threshold' => 0.5, 'limit' => 2 ] ) ) );
	}

	/** AC-03: post-type selectors and exact per-fragment type eligibility. */
	public function test_ac03_post_type_eligibility() {
		$index = $this->live( array_merge( self::shared(), [ [ 60, 'page', [ 0.125 ] ], [ 60, 'post', [ 0.25 ] ] ] ) );
		$search = function ( $types ) use ( $index ) {
			$options = [ 'threshold' => 0.5, 'limit' => 10 ];
			if ( null !== $types ) {
				$options['post_types'] = $types;
			}
			return $this->ids( $index->search( F::vector(), $options ) );
		};
		$this->assertSame( [ 10, 20, 60, 30 ], $search( null ) );
		$this->assertSame( [ 10, 20, 60, 30 ], $search( [] ) );
		$this->assertSame( [ 10, 20, 60, 30 ], $search( [ 'any' ] ) );
		$this->assertSame( [ 60, 30 ], $search( [ 'page' ] ) );
		$this->assertSame( [ 60, 30 ], $search( [ 'any', 'page' ] ) );
		$this->assertSame( [ 10, 20, 60, 30 ], $search( [ 'page', 'post' ] ) );
		$this->assertSame( F::hits( [ 10 => 0.125, 20 => 0.125, 60 => 0.25 ] ), $index->search( F::vector(), [ 'post_types' => [ 'post' ], 'threshold' => 0.5, 'limit' => 10 ] ) );
	}

	/** AC-03: the shared fixture alone gives the stated IDs for every selector. */
	public function test_ac03_shared_fixture_selectors() {
		$index = $this->live( self::shared() );
		foreach ( [ null, [], [ 'any' ], [ 'page', 'post' ] ] as $types ) {
			$options = [ 'threshold' => 0.5, 'limit' => 10 ] + ( null === $types ? [] : [ 'post_types' => $types ] );
			$this->assertSame( [ 10, 20, 30 ], $this->ids( $index->search( F::vector(), $options ) ) );
		}
		foreach ( [ [ 'page' ], [ 'any', 'page' ] ] as $types ) {
			$this->assertSame( [ 30 ], $this->ids( $index->search( F::vector(), [ 'post_types' => $types, 'threshold' => 0.5, 'limit' => 10 ] ) ) );
		}
	}

	/** AC-04: the threshold is a strict upper bound and nonpositive thresholds return nothing. */
	public function test_ac04_strict_cutoff() {
		$index = $this->live( [ [ 40, 'post', [ 0.5 ] ], [ 70, 'post', [ 0.25 ] ] ] );
		$query = F::vector( 0.25 );
		foreach ( [ 0, -1 ] as $threshold ) {
			$this->assertSame( [], $index->search( $query, [ 'threshold' => $threshold, 'limit' => 10 ] ) );
		}
		$this->assertTrue( $index->delete_post( 70 ) );
		$this->assertSame( [], $index->search( F::vector(), [ 'threshold' => 0.5, 'limit' => 10 ] ) );
		$this->assertSame( [], $index->search( F::vector(), [ 'threshold' => 0.4999999, 'limit' => 10 ] ) );
		$this->assertSame( F::hits( [ 40 => 0.5 ] ), $index->search( F::vector(), [ 'threshold' => 0.5000001, 'limit' => 10 ] ) );
	}

	/** AC-05: the query is rounded to float32 like the stored vectors. */
	public function test_ac05_query_precision() {
		$index = $this->live( [ [ 10, 'post', [ 1 ] ] ] );
		$this->assertSame( F::hits( [ 10 => 0.0 ] ), $index->search( F::vector( 1.00000001 ), [ 'threshold' => 0.000000005, 'limit' => 10 ] ) );
	}

	/** AC-06: a crowded first window is widened once. */
	public function test_ac06_crowded_first_window() {
		$index = $this->live( self::crowded() );
		$result = $index->search( F::vector(), [ 'threshold' => 0.5, 'limit' => 3 ] );
		$this->assertSame( F::hits( [ 10 => 0.0009765625, 20 => 0.25, 30 => 0.3125 ] ), $result );
		$this->assertSame( [ 32, 64 ], $this->db->limits() );
	}

	/** AC-07: a selective filter returns only the requested type, or nothing. */
	public function test_ac07_selective_filter() {
		$rows = [];
		for ( $k = 1; $k <= 40; $k++ ) {
			$rows[] = [ 100 + $k, 'post', [ $k / 1024 ] ];
		}
		$options = [ 'post_types' => [ 'page' ], 'threshold' => 0.5, 'limit' => 1 ];
		$index = $this->live( array_merge( $rows, [ [ 200, 'page', [ 0.25 ] ] ] ) );
		$this->assertSame( F::hits( [ 200 => 0.25 ] ), $index->search( F::vector(), $options ) );
		$this->assertTrue( $index->delete_post( 200 ) );
		$this->assertSame( [], $index->search( F::vector(), $options ) );
	}

	/** AC-09: omitted options use the settings defaults; limit 0 returns every qualifying post. */
	public function test_ac09_omitted_and_unlimited_options() {
		$index = $this->live( self::shared() );
		$this->assertSame( [ 10, 20, 30, 40 ], $this->ids( $index->search( F::vector(), [ 'limit' => 10 ] ) ) );
		$this->assertTrue( $index->clear() );
		$ids = range( 81, 91 );
		$rows = [];
		foreach ( $ids as $position => $id ) {
			$rows[] = [ $id, 'post', [ ( $position + 1 ) / 32 ] ];
		}
		$this->seed( $index, $rows );
		$this->assertSame( array_slice( $ids, 0, 10 ), $this->ids( $index->search( F::vector(), [ 'threshold' => 0.5 ] ) ) );
		$this->assertSame( $ids, $this->ids( $index->search( F::vector(), [ 'threshold' => 0.5, 'limit' => 0 ] ) ) );
	}

	/** AC-11: an empty generation and an unmatched type return an empty list, not an error. */
	public function test_ac11_empty_results() {
		$index = $this->live( [] );
		$this->assertSame( [], $index->search( F::vector(), [ 'threshold' => 0.5, 'limit' => 10 ] ) );
		$this->seed( $index, [ [ 10, 'post', [ 0.125 ] ] ] );
		$this->assertSame( [], $index->search( F::vector(), [ 'post_types' => [ 'page' ], 'threshold' => 0.5, 'limit' => 10 ] ) );
	}

	/**
	 * Damage applied to a populated live generation.
	 *
	 * @return array[] Named faults.
	 */
	public function unusable() {
		return [
			'missing metadata' => [ 'missing-meta' ],
			'schema version'   => [ 'schema' ],
			'model'            => [ 'model' ],
			'dimension'        => [ 'dimension' ],
			'missing table'    => [ 'table' ],
			'dropped vector index' => [ 'drop-index' ],
			'cosine vector index'  => [ 'cosine' ],
		];
	}

	/**
	 * AC-12, AC-13: an unusable live generation or a lost or mismatched vector index fails without DDL.
	 *
	 * @dataProvider unusable
	 * @param string $damage Fault to introduce.
	 */
	public function test_ac12_ac13_unusable_live_generation( $damage ) {
		$adapter = $this->adapter();
		$this->seed( $this->make_live( $adapter ), self::shared() );
		$table = $this->generation_table( 1 );
		$metadata = $this->prefix . 'jet_ai_mdb_vec_meta';
		$sql = [
			'missing-meta' => [ "DELETE FROM `$metadata` WHERE generation = 1" ],
			'schema'       => [ "UPDATE `$metadata` SET schema_version = 2 WHERE generation = 1" ],
			'model'        => [ "UPDATE `$metadata` SET model = 'another' WHERE generation = 1" ],
			'dimension'    => [ "UPDATE `$metadata` SET dimension = 1024 WHERE generation = 1" ],
			'table'        => [ "DROP TABLE `$table`" ],
			'drop-index'   => [ "ALTER TABLE `$table` DROP INDEX embedding_vector" ],
			'cosine'       => [ "ALTER TABLE `$table` DROP INDEX embedding_vector", "ALTER TABLE `$table` ADD VECTOR INDEX embedding_vector (embedding) DISTANCE=COSINE" ],
		];
		foreach ( $sql[ $damage ] as $statement ) {
			$this->assertNotFalse( $this->db->query( $statement ), $this->db->last_error );
		}
		update_option( Registry::ACTIVE_OPTION, 'mariadb_vector' );
		$tables = Test_DB::tables( $this->db, $this->prefix );
		$schema = array_map( function ( $name ) {
			return $this->db->get_row( "SHOW CREATE TABLE `$name`", ARRAY_N )[1];
		}, $tables );
		$this->db->retrievals = [];

		$error = $adapter->create_index()->search( F::vector(), [ 'threshold' => 0.5, 'limit' => 10 ] );

		$this->assertWPError( $error );
		$this->assertSame( 'mariadb_vector', $error->get_error_data()['backend'] );
		self::assertSafeMessage( $error->get_error_message(), [ 'jet_ai_mdb_vec_' ] );
		$this->assertSame( [], $this->db->retrievals, 'No answer through a full-table scan.' );
		$this->assertSame( $tables, Test_DB::tables( $this->db, $this->prefix ) );
		$this->assertSame( $schema, array_map( function ( $name ) {
			return $this->db->get_row( "SHOW CREATE TABLE `$name`", ARRAY_N )[1];
		}, $tables ) );
	}

	/**
	 * AC-14: a failed first or second round returns a safe error with diagnostics and no hits.
	 *
	 * @dataProvider failing_rounds
	 * @param int $round Failing retrieval statement.
	 */
	public function test_ac14_failed_retrieval_statement( $round ) {
		$index = $this->live( self::crowded() );
		$this->db->fail_on( '/^(?!\s*EXPLAIN\b).*\bVEC_DISTANCE_EUCLIDEAN\b.*\bLIMIT\s+\d+\s*$/is', $round );
		$error = $index->search( F::vector(), [ 'threshold' => 0.5, 'limit' => 3 ] );
		$this->assertDatabaseFailure( $error, 1 );
		self::assertSafeMessage( $error->get_error_message(), [ 'SELECT', 'VEC_', 'root', '[0' ] );
		$this->assertSame( array_slice( [ 32, 64 ], 0, $round ), $this->db->limits() );
		// The failed search released its snapshot, so the next one sees the generation normally.
		$this->assertSame( [ 10, 20, 30 ], $this->ids( $index->search( F::vector(), [ 'threshold' => 0.5, 'limit' => 3 ] ) ) );
	}

	/** @return array[] Failing round numbers. */
	public function failing_rounds() {
		return [ 'first' => [ 1 ], 'second' => [ 2 ] ];
	}

	/** AC-16: SQL punctuation in a stored and requested post type is plain data. */
	public function test_ac16_safe_sql_values() {
		$type = 'po\'st) OR (1=1';
		$index = $this->live( [ [ 61, 'post', [ 0.125 ] ], [ 62, $type, [ 0.125 ] ] ] );
		$this->assertSame( F::hits( [ 62 => 0.125 ] ), $index->search( F::vector(), [ 'post_types' => [ $type ], 'threshold' => 0.5, 'limit' => 10 ] ) );
	}

	/** AC-17: only the site's live generation answers its active strategy. */
	public function test_ac17_site_and_generation_isolation() {
		$adapter = $this->adapter();
		$this->seed( $this->make_live( $adapter ), [ [ 30, 'post', [ 0.125 ] ] ] );
		$next = $this->prepare( $adapter );
		$this->seed( $adapter->get_target_index( $next ), [ [ 10, 'post', [ 0.125 ] ] ] );
		$this->assertTrue( $adapter->activate_target( $next ) );
		$this->seed( $adapter->get_target_index( $this->prepare( $adapter ) ), [ [ 20, 'post', [ 0.125 ] ] ] );
		$this->assertSame( 'retired', $this->metadata()[1]['state'] );
		$other = $this->adapter( Test_DB::connect( $this->new_prefix() ) );
		$this->seed( $this->make_live( $other ), [ [ 40, 'post', [ 0.125 ] ] ] );

		$this->assertSame( [ 10 ], $this->ids( $adapter->create_index()->search( F::vector(), [ 'threshold' => 0.5, 'limit' => 10 ] ) ) );
	}

	/** AC-18: an explicitly obtained target strategy searches its own staging generation. */
	public function test_ac18_explicit_staging_strategy() {
		$adapter = $this->adapter();
		$this->seed( $this->make_live( $adapter ), [ [ 10, 'post', [ 0.125 ] ] ] );
		$target = $this->prepare( $adapter );
		$this->seed( $adapter->get_target_index( $target ), [ [ 20, 'post', [ 0.125 ] ] ] );
		$options = [ 'threshold' => 0.5, 'limit' => 10 ];
		$this->assertSame( [ 20 ], $this->ids( $adapter->get_target_index( $target )->search( F::vector(), $options ) ) );
		$this->assertSame( [ 10 ], $this->ids( $adapter->create_index()->search( F::vector(), $options ) ) );
	}

	/** AC-19: every round of one search reads the view of its first round. */
	public function test_ac19_consistent_read_across_rounds() {
		$index = $this->live( self::crowded() );
		$writer = $this->adapter( Test_DB::connect( $this->prefix ) )->create_index();
		$replaced = null;
		$this->db->after_first_round = function () use ( $writer, &$replaced ) {
			$replaced = $writer->replace_post_fragments( 20, [ [
				'post_title' => 'Post 20',
				'post_url'   => 'https://example.org/?p=20',
				'fragment'   => 'Replacement',
				'source'     => 'post',
				'embedding'  => F::vector( 0.4375 ),
			] ] );
		};
		$options = [ 'threshold' => 0.5, 'limit' => 3 ];

		$paused = $index->search( F::vector(), $options );

		$this->assertTrue( $replaced, 'The replacement committed on the second connection during the search.' );
		$this->assertSame( F::hits( [ 10 => 0.0009765625, 20 => 0.25, 30 => 0.3125 ] ), $paused );
		$this->assertSame( [ 32, 64 ], $this->db->limits() );
		$this->assertSame( F::hits( [ 10 => 0.0009765625, 30 => 0.3125, 40 => 0.375 ] ), $index->search( F::vector(), $options ) );
	}

	/**
	 * Review fix: search and export refuse to start a snapshot inside the caller's open transaction,
	 * because START TRANSACTION would commit it.
	 */
	public function test_open_caller_transaction_is_left_uncommitted() {
		$index = $this->live( self::shared() );
		$scratch = $this->prefix . 'scratch';
		$this->assertNotFalse( $this->db->query( "CREATE TABLE `$scratch` (id INT PRIMARY KEY) ENGINE=InnoDB" ), $this->db->last_error );
		$options = [ 'threshold' => 0.5, 'limit' => 3 ];

		$this->assertNotFalse( $this->db->query( 'START TRANSACTION' ) );
		$this->assertSame( 1, $this->db->query( "INSERT INTO `$scratch` VALUES (1)" ) );
		$search = $index->search( F::vector(), $options );
		$export = $index->read_post_batch( 0, 10 );
		$this->assertSame( '1', (string) $this->db->get_var( 'SELECT @@in_transaction' ), 'The caller transaction is still open.' );
		$this->assertNotFalse( $this->db->query( 'ROLLBACK' ) );

		$this->assertSame( '0', (string) $this->db->get_var( "SELECT COUNT(*) FROM `$scratch`" ), 'The caller can still roll back its write.' );
		foreach ( [ $search, $export ] as $error ) {
			$this->assertWPError( $error );
			$this->assertSame( 'mariadb_vector', $error->get_error_data()['backend'] );
			self::assertSafeMessage( $error->get_error_message(), [ 'jet_ai_mdb_vec_' ] );
		}
		$this->assertSame( [], $this->db->retrievals );
		$this->assertSame( [ 10, 20, 30 ], $this->ids( $index->search( F::vector(), $options ) ) );
	}

	/**
	 * Damage applied after the strategy was resolved.
	 *
	 * @return array[] Named faults.
	 */
	public function lost_after_resolution() {
		return [ 'dropped' => [ false ], 'cosine' => [ true ] ];
	}

	/**
	 * Review fix: an index lost or replaced between resolution and search fails instead of scanning.
	 *
	 * @dataProvider lost_after_resolution
	 * @param bool $cosine Whether to recreate the key with the cosine metric.
	 */
	public function test_vector_index_lost_after_resolution( $cosine ) {
		$index = $this->live( self::shared() );
		$table = $this->generation_table( 1 );
		$this->assertNotFalse( $this->db->query( "ALTER TABLE `$table` DROP INDEX embedding_vector" ), $this->db->last_error );
		if ( $cosine ) {
			$this->assertNotFalse( $this->db->query( "ALTER TABLE `$table` ADD VECTOR INDEX embedding_vector (embedding) DISTANCE=COSINE" ), $this->db->last_error );
		}
		$error = $index->search( F::vector(), [ 'threshold' => 0.5, 'limit' => 3 ] );
		$this->assertWPError( $error );
		$this->assertSame( 1, $error->get_error_data()['generation'] );
		self::assertSafeMessage( $error->get_error_message(), [ 'jet_ai_mdb_vec_' ] );
		$this->assertSame( [], $this->db->retrievals, 'No candidate statement runs without the key.' );
	}

	/**
	 * Review fix: a retrieval statement canceled by a `query` filter fails the search with no partial hits.
	 *
	 * @dataProvider failing_rounds
	 * @param int $round Canceled retrieval statement.
	 */
	public function test_canceled_retrieval_statement( $round ) {
		$index = $this->live( self::crowded() );
		$seen = 0;
		$cancel = static function ( $sql ) use ( &$seen, $round ) {
			if ( ! preg_match( '/^\s*EXPLAIN\b/i', $sql ) && preg_match( '/\bVEC_DISTANCE_EUCLIDEAN\b.*\bLIMIT\s+\d+\s*$/is', $sql ) && ++$seen === $round ) {
				return '';
			}
			return $sql;
		};
		add_filter( 'query', $cancel );
		try {
			$error = $index->search( F::vector(), [ 'threshold' => 0.5, 'limit' => 3 ] );
		} finally {
			remove_filter( 'query', $cancel );
		}
		$this->assertWPError( $error );
		$this->assertSame( 'mariadb_vector', $error->get_error_data()['backend'] );
		$this->assertSame( '0', (string) $this->db->get_var( 'SELECT @@in_transaction' ), 'The snapshot was released.' );
		$this->assertSame( [ 10, 20, 30 ], $this->ids( $index->search( F::vector(), [ 'threshold' => 0.5, 'limit' => 3 ] ) ) );
	}
}
