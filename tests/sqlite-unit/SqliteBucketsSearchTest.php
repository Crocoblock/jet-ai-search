<?php
namespace JET_AI_Search\Tests;

use JET_AI_Search\Tests\Sqlite_Search_Fixtures as F;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

/**
 * Exercise SQLite retrieval on private generations with scripted WordPress options.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class SqliteBucketsSearchTest extends TestCase {

	/** @var string Owned private directory. */
	private $root;
	/** @var string Bound generation file. */
	private $file;
	/** @var int Bound generation number. */
	private $generation;
	/** @var Tracing_Sqlite_Pdo Bound connection. */
	private $pdo;
	/** @var object Resolved live index. */
	private $index;

	/** Configure independent options and storage before any adapter call. */
	protected function setUp(): void {
		$this->root = Sqlite_Fixture::root();
		define( 'JET_AI_SEARCH_SQLITE_DIR', $this->root );
		$GLOBALS['sqlite_fixture_options'] = [];
		$GLOBALS['sqlite_fixture_uploads'] = [ 'basedir' => __DIR__, 'baseurl' => 'https://example.test/uploads', 'error' => false ];
	}

	/** Release the fixture connection and remove its temporary files. */
	protected function tearDown(): void {
		unset( $this->index, $this->pdo );
		Sqlite_Fixture::remove( $this->root );
	}

	/**
	 * Bind and seed a private live generation through STORE-005.
	 *
	 * @param string|null $fixture Optional fixture writer name.
	 * @param bool $axis Install known planes when true.
	 */
	private function live( ?string $fixture = null, bool $axis = true ): void {
		$adapter = F::adapter();
		[ $this->generation, $this->file ] = F::generation( $adapter, $this->root, $axis );
		$this->index = $adapter->create_index();
		$this->pdo = $adapter->last;
		if ( null !== $fixture ) {
			F::$fixture( $this->index );
		}
	}

	/**
	 * Execute a call with a fresh statement log.
	 *
	 * @param array $options Search options.
	 * @param array|null $query Query vector, zero by default.
	 * @param callable|null $observe Callback before each SQLite execution.
	 * @return array|\WP_Error Search result.
	 */
	private function search( array $options = [], ?array $query = null, ?callable $observe = null ) {
		$this->pdo->executed = [];
		$this->pdo->statements = [];
		$this->pdo->observe = $observe ?? static function () {};
		try {
			return $this->index->search( $query ?? F::vector(), $options );
		} finally {
			$this->pdo->observe = null;
		}
	}

	/** @return array Logged membership statements for the last call. */
	private function lookups(): array {
		return F::statements( $this->pdo->executed, 'memberships' );
	}

	/**
	 * Assert the projection of each primary-key read and gather its requested keys.
	 *
	 * @return int[] Requested fragment keys, in their logged order.
	 */
	private function fragment_keys(): array {
		$keys = [];
		foreach ( F::statements( $this->pdo->executed, 'fragments' ) as [ $sql, $bindings ] ) {
			self::assertDoesNotMatchRegularExpression( '/\b(?:post_title|post_url|fragment)\b|\*/i', $sql );
			self::assertLessThanOrEqual( 500, count( $bindings ) );
			self::assertNotEmpty( $bindings );
			foreach ( $bindings as [ $key, $type ] ) {
				self::assertSame( PDO::PARAM_INT, $type );
				self::assertIsInt( $key );
				$keys[] = $key;
			}
		}
		self::assertSame( $keys, array_values( array_unique( $keys ) ) );
		return $keys;
	}

	/**
	 * Compare typed ordered search hits and show operational errors on failure.
	 *
	 * @param array $expected Ordered post ID and distance pairs.
	 * @param array|\WP_Error $actual Search result.
	 */
	private function hits( array $expected, $actual ): void {
		self::assertSame( F::hits( $expected ), $actual, is_wp_error( $actual ) ? $actual->get_error_message() : '' );
	}

	/**
	 * Start a worker with the same scripted site options and existing generation.
	 *
	 * @param string $mode Reopen, replace, or clear operation.
	 * @return array Child process and its pipes.
	 */
	private function worker( $mode ): array {
		$worker = Sqlite_Process::start( [ $mode, $this->root ], 'sqlite-search-unit-worker.php' );
		fwrite( $worker[1][0], json_encode( $GLOBALS['sqlite_fixture_options'], JSON_THROW_ON_ERROR ) . "\n" );
		fflush( $worker[1][0] );
		return $worker;
	}

	/**
	 * Assert the search is read-only and has ended its transaction.
	 *
	 * @param array $options WordPress options captured before the search.
	 */
	private function released( array $options ): void {
		self::assertFalse( $this->pdo->inTransaction() );
		self::assertSame( $options, $GLOBALS['sqlite_fixture_options'] );
		foreach ( $this->pdo->executed as [ $sql ] ) {
			self::assertMatchesRegularExpression( '/^\s*(SELECT\b|BEGIN\s*$|COMMIT\s*$|ROLLBACK\s*$)/i', $sql );
		}
		$writer = $this->worker( 'replace' );
		Sqlite_Process::ready( $writer );
		Sqlite_Process::signal( $writer );
		[ $success, $seconds ] = Sqlite_Process::finish( $writer );
		self::assertTrue( $success );
		self::assertLessThan( 1.0, $seconds, 'The second process must write promptly after the search.' );
	}

	/** AC-01. Query every persisted random-plane signature in a fresh PHP process. */
	public function test_ac01_reopen(): void {
		$this->live( null, false );
		for ( $id = 1; $id <= 50; ++$id ) {
			F::write( $this->index, $id, 'post', F::self_query( $id ) );
		}
		$db = Sqlite_Fixture::db( $this->file );
		$rows = $db->query( 'SELECT f.post_id, m.plane_set, m.bucket_code FROM fragments f JOIN memberships m ON f.row_key = m.fragment_row_key ORDER BY f.post_id, m.plane_set' );
		$expected = [];
		foreach ( $rows->fetchAll( PDO::FETCH_NUM ) as [ $id, $set, $code ] ) {
			$expected[ $id ] ??= [ F::hits( [ [ $id, 0.0 ] ] ), [] ];
			$expected[ $id ][1][] = [ $set, $code ];
		}
		self::assertCount( 50, $expected );
		self::assertSame( array_values( $expected ), Sqlite_Process::finish( $this->worker( 'reopen' ) ) );
	}

	/** AC-02 and AC-03. Probe exactly the prescribed buckets before applying the post limit. */
	public function test_ac02_ac03_probe_order_and_stop(): void {
		$this->live( 'probe' );
		$order = [];
		for ( $radius = 0; $radius <= 2; ++$radius ) {
			for ( $set = 0; $set < 4; ++$set ) {
				for ( $code = 0; $code <= 4095; ++$code ) {
					if ( $radius === substr_count( decbin( 4095 ^ $code ), '1' ) ) {
						$order[] = [ $set, $code ];
					}
				}
			}
		}
		$all = [ [ 30, 0.125 ], [ 20, 0.1875 ], [ 40, 0.375 ] ];
		$cases = [
			0 => [ 316, $all ],
			1 => [ 4, [ [ 40, 0.375 ] ] ],
			2 => [ 52, [ [ 30, 0.125 ], [ 40, 0.375 ] ] ],
			3 => [ 316, $all ],
		];
		$actual = [];
		foreach ( $cases as $limit => [ $count, $expected ] ) {
			$hits = $this->search( [ 'threshold' => 0.5, 'limit' => $limit ] );
			$actual[ $limit ] = [ $hits, array_map( [ F::class, 'bucket' ], $this->lookups() ) ];
		}
		foreach ( $cases as $limit => [ $count, $expected ] ) {
			$this->hits( $expected, $actual[ $limit ][0] );
			self::assertSame( array_slice( $order, 0, $count ), $actual[ $limit ][1] );
		}
	}

	/** AC-04, AC-11 and AC-19. Rank one hit per post and release the read transaction. */
	public function test_ac04_ac11_ac19_ranked_distinct_hits(): void {
		$this->live( 'shared' );
		$options = $GLOBALS['sqlite_fixture_options'];
		$expected = [ [ 10, 0.125 ], [ 20, 0.125 ], [ 30, 0.25 ] ];
		$db = Sqlite_Fixture::db( $this->file );
		$post_keys = $db->query( 'SELECT row_key FROM fragments WHERE post_id = 20 ORDER BY row_key' )->fetchAll( PDO::FETCH_COLUMN );
		foreach ( [ 3, 2 ] as $limit ) {
			$this->hits( array_slice( $expected, 0, $limit ), $this->search( [ 'threshold' => 0.5, 'limit' => $limit ] ) );
			self::assertCount( 4, $this->lookups() );
			self::assertSame( $post_keys, array_values( array_intersect( $this->fragment_keys(), $post_keys ) ) );
			$this->released( $options );
			// The release worker replaces post 30. Restore the shared fixture for the next call.
			F::shared( $this->index, [ 30 ] );
		}
	}

	/** AC-05. Type selection happens in each lookup and before choosing a post's closest hit. */
	public function test_ac05_post_types(): void {
		$this->live( 'shared' );
		$options = [ 'threshold' => 0.5, 'limit' => 10 ];
		foreach ( [ null, [], 'any', [ 'any' ], [ 'page' ], [ 'any', 'page' ], [ 'page', 'post' ] ] as $types ) {
			$filtered = [ 'page' ] === $types || [ 'any', 'page' ] === $types;
			$result = $this->search( null === $types ? $options : $options + [ 'post_types' => $types ] );
			$this->hits( $filtered ? [ [ 30, 0.25 ] ] : [ [ 10, 0.125 ], [ 20, 0.125 ], [ 30, 0.25 ] ], $result );
			if ( $filtered ) {
				foreach ( $this->lookups() as [ , $bindings ] ) {
					self::assertSame( [ 'page' ], array_column( array_filter( $bindings, static function ( $binding ) {
						return PDO::PARAM_STR === $binding[1];
					} ), 0 ) );
				}
			}
		}
		self::assertTrue( $this->index->clear() );
		self::assertTrue( $this->index->replace_post_fragments( 10, [
			F::fragment( 10, 'page', F::vector( 0.125 ) ),
			F::fragment( 10, 'post', F::vector( 0.25 ) ),
		] ) );
		$this->hits( [ [ 10, 0.25 ] ], $this->search( $options + [ 'post_types' => [ 'post' ] ] ) );
	}

	/** AC-06. Enforce the exclusive threshold, including an exact hit at threshold zero. */
	public function test_ac06_cutoff(): void {
		$this->live();
		F::shared( $this->index, [ 40 ] );
		foreach ( [ 0.5, 0.4999999, 0.5000001 ] as $threshold ) {
			$this->hits( $threshold > 0.5 ? [ [ 40, 0.5 ] ] : [], $this->search( [ 'threshold' => $threshold ] ) );
		}
		F::write( $this->index, 10, 'post', F::vector() );
		foreach ( [ 0, -1 ] as $threshold ) {
			$this->hits( [], $this->search( [ 'threshold' => $threshold ] ) );
		}
	}

	/** AC-07. Search hashes and scores the float32-rounded query, including underflow. */
	public function test_ac07_query_precision(): void {
		$this->live();
		F::write( $this->index, 10, 'post', F::vector( 1.0 ) );
		$this->hits( [ [ 10, 0.0 ] ], $this->search( [ 'threshold' => 0.000000005 ], F::vector( 1.00000001 ) ) );
		self::assertTrue( $this->index->clear() );
		F::write( $this->index, 10, 'post', F::radius( 0, 0.0, 0.25 ) );
		$query = F::vector();
		foreach ( [ 0, 12, 24, 36 ] as $coordinate ) {
			$query[ $coordinate ] = -1e-50;
		}
		$this->hits( [ [ 10, 0.25 ] ], $this->search( [ 'threshold' => 0.5, 'limit' => 1 ], $query ) );
		self::assertSame( [ [ 0, 4095 ], [ 1, 4095 ], [ 2, 4095 ], [ 3, 4095 ] ], array_map( [ F::class, 'bucket' ], $this->lookups() ) );
	}

	/** AC-08. Omitted options use settings defaults and an explicit zero limit is unlimited. */
	public function test_ac08_defaults_and_unlimited(): void {
		$this->live( 'shared' );
		$this->hits( [ [ 10, 0.125 ], [ 20, 0.125 ], [ 30, 0.25 ], [ 40, 0.5 ] ], $this->search( [ 'limit' => 10 ] ) );
		self::assertTrue( $this->index->clear() );
		$expected = [];
		for ( $id = 1; $id <= 11; ++$id ) {
			F::write( $this->index, $id, 'post', F::vector( $id / 32 ) );
			$expected[] = [ $id, $id / 32 ];
		}
		$this->hits( array_slice( $expected, 0, 10 ), $this->search( [ 'threshold' => 0.5 ] ) );
		$this->hits( $expected, $this->search( [ 'threshold' => 0.5, 'limit' => 0 ] ) );
	}

	/** Seed the oversized fixture in row-key order. */
	private function oversized(): void {
		for ( $k = 1; $k <= 5000; ++$k ) {
			F::write( $this->index, 1000 + $k, 'post', F::radius( 0, 0.0, ( 5001 - $k ) * 2 ** -14 ) );
		}
	}

	/** AC-09 and AC-11. Reach the budget in one bucket and rank only the selected prefix. */
	public function test_ac09_ac11_oversized_bucket(): void {
		$this->live();
		$this->oversized();
		$keys = Sqlite_Fixture::db( $this->file )->query( 'SELECT row_key FROM fragments WHERE post_id <= 5096 ORDER BY row_key' )->fetchAll( PDO::FETCH_COLUMN );
		$expected = array_map( static function ( $id ) { return [ $id, ( 6001 - $id ) * 2 ** -14 ]; }, range( 5096, 1001 ) );
		foreach ( [ 0, 10 ] as $limit ) {
			$this->hits( $limit ? array_slice( $expected, 0, $limit ) : $expected, $this->search( [ 'threshold' => 0.5, 'limit' => $limit ] ) );
			$lookups = $this->lookups();
			self::assertCount( 1, $lookups );
			self::assertSame( [ 0, 4095 ], F::bucket( $lookups[0] ) );
			self::assertSame( [ 4096, PDO::PARAM_INT ], end( $lookups[0][1] ) );
			$fetched = $this->fragment_keys();
			sort( $fetched, SORT_NUMERIC );
			self::assertSame( $keys, $fetched );
		}
	}

	/** AC-10 and AC-11. Keep paging a bucket after full pages of duplicate memberships. */
	public function test_ac10_ac11_duplicate_pages(): void {
		$this->live();
		for ( $j = 1; $j <= 3000; ++$j ) {
			F::write( $this->index, 2000 + $j, 'post', F::radius( 0, 0.0, 0.25 + $j * 2 ** -14 ) );
		}
		for ( $k = 1; $k <= 2000; ++$k ) {
			F::write( $this->index, 6000 + $k, 'post', F::vector( -$k * 2 ** -14 ) );
		}
		$expected = array_map( static function ( $id ) { return [ $id, ( $id - 6000 ) * 2 ** -14 ]; }, range( 6001, 7096 ) );
		foreach ( range( 2001, 5000 ) as $id ) {
			$expected[] = [ $id, 0.25 + ( $id - 2000 ) * 2 ** -14 ];
		}
		$this->hits( $expected, $this->search( [ 'threshold' => 0.5, 'limit' => 0 ] ) );
		$db = Sqlite_Fixture::db( $this->file );
		$seen = [];
		foreach ( $this->lookups() as $event ) {
			[ $sql, $bindings ] = $event;
			self::assertLessThanOrEqual( 1, F::bucket( $event )[0] );
			self::assertLessThanOrEqual( 4096 - count( $seen ), end( $bindings )[0] );
			$statement = $db->prepare( $sql );
			foreach ( $bindings as $position => [ $value, $type ] ) {
				$statement->bindValue( $position + 1, $value, $type );
			}
			$statement->execute();
			foreach ( $statement->fetchAll( PDO::FETCH_COLUMN ) as $key ) {
				$seen[ $key ] = true;
			}
		}
		$fetched = $this->fragment_keys();
		sort( $fetched, SORT_NUMERIC );
		self::assertCount( 4096, $seen );
		self::assertSame( range( 1, 4096 ), $fetched );
	}

	/** AC-12. Verify the plans of actual executed SQL on the seeded generation. */
	public function test_ac12_explained_query_plans(): void {
		$this->live();
		for ( $id = 1; $id <= 1000; ++$id ) {
			F::write( $this->index, $id, $id % 2 ? 'post' : 'page', F::radius( $id % 3, 0.0625, $id * 2 ** -14 ) );
		}
		$db = Sqlite_Fixture::db( $this->file );
		foreach ( [ [], [ 'post' ], [ 'post', 'page' ] ] as $types ) {
			$result = $this->search( [ 'threshold' => 0.5, 'limit' => 0, 'post_types' => $types ] );
			self::assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
			self::assertNotEmpty( $this->lookups() );
			self::assertNotEmpty( $this->fragment_keys() );
			$explained = [];
			foreach ( $this->pdo->executed as [ $sql, $bindings ] ) {
				if ( isset( $explained[ $sql ] ) || ! preg_match( '/^\s*SELECT\b/i', $sql ) ) {
					continue;
				}
				$explained[ $sql ] = true;
				$statement = $db->prepare( 'EXPLAIN QUERY PLAN ' . $sql );
				foreach ( $bindings as $position => [ $value, $type ] ) {
					$statement->bindValue( $position + 1, $value, $type );
				}
				$statement->execute();
				$plan = implode( ' | ', $statement->fetchAll( PDO::FETCH_COLUMN, 3 ) );
				self::assertDoesNotMatchRegularExpression( '/\bSCAN\s+(?:fragments|memberships)\b/i', $plan );
				if ( preg_match( '/\bFROM\s+memberships\b/i', $sql ) ) {
					self::assertMatchesRegularExpression( '/SEARCH memberships USING .*INDEX.*plane_set=\?.*bucket_code=\?/i', $plan );
					if ( $types ) {
						self::assertStringContainsString( 'post_type=?', $plan );
					}
				} elseif ( preg_match( '/\bFROM\s+fragments\b/i', $sql ) ) {
					self::assertMatchesRegularExpression( '/SEARCH fragments USING INTEGER PRIMARY KEY/i', $plan );
				}
			}
		}
	}

	/** AC-13 and AC-14. Excluded posts and radius-three rows never reach fragment reads. */
	public function test_ac13_ac14_selective_and_empty(): void {
		$this->live();
		$this->hits( [], $this->search() );
		self::assertSame( [], $this->fragment_keys() );
		for ( $k = 1; $k <= 40; ++$k ) {
			F::write( $this->index, 100 + $k, 'post', F::vector( $k / 1024 ) );
		}
		$options = [ 'post_types' => [ 'page' ], 'threshold' => 0.5, 'limit' => 1 ];
		$this->hits( [], $this->search( $options ) );
		self::assertSame( [], $this->fragment_keys() );
		F::write( $this->index, 200, 'page', F::radius( 1, 0.0625, 0.0 ) );
		$this->hits( [ [ 200, 0.125 ] ], $this->search( $options ) );
		self::assertSame( [ 41 ], $this->fragment_keys() );
		self::assertTrue( $this->index->clear() );
		F::probe( $this->index, [ 10 ] );
		$this->hits( [], $this->search() );
		self::assertSame( [], $this->fragment_keys() );
	}

	/** AC-15. Every invalid query returns an error before any SQLite statement. */
	public function test_ac15_invalid_embeddings(): void {
		$this->live();
		$queries = [ array_slice( F::vector(), 1 ), array_merge( F::vector(), [ 0.0 ] ) ];
		foreach ( [ NAN, INF, -INF, 1e39, '0.1', false, null, [] ] as $invalid ) {
			$query = F::vector();
			$query[0] = $invalid;
			$queries[] = $query;
		}
		foreach ( $queries as $query ) {
			Sqlite_Fixture::error( $this->search( [], $query ), $this->generation );
			self::assertSame( [], $this->pdo->statements );
		}
	}

	/** @return array Named SQLite mutations made after resolving the strategy. */
	public static function damage_cases(): array {
		return [
			'missing plane' => [ 'DELETE FROM planes WHERE plane_index = 0 AND plane_set = 0', 'planes' ],
			'short plane' => [ 'UPDATE planes SET coordinates = zeroblob(100) WHERE plane_index = 0 AND plane_set = 0', 'planes' ],
			'NaN plane' => [ "UPDATE planes SET coordinates = X'0000c07f' || zeroblob(6140) WHERE plane_index = 0 AND plane_set = 0", 'planes' ],
			'dimension' => [ 'UPDATE metadata SET dimension = 1024', 'metadata' ],
			'projection version' => [ 'UPDATE metadata SET projection_version = 2', 'metadata' ],
			'missing memberships' => [ 'DROP TABLE memberships', 'memberships' ],
			'missing empty fragment table' => [ 'DROP TABLE fragments', 'fragments' ],
		];
	}

	/**
	 * AC-16. Damage after resolution must be detected by the search itself.
	 *
	 * @dataProvider damage_cases
	 * @param string $sql Fixture corruption command.
	 * @param string $part Damaged generation part.
	 */
	public function test_ac16_post_resolution_damage( $sql, $part ): void {
		$this->live( 'fragments' === $part ? null : 'shared' );
		$db = Sqlite_Fixture::db( $this->file );
		$db->exec( $sql );
		if ( str_contains( $sql, '0000c07f' ) ) {
			$db->exec( 'UPDATE planes SET coordinates = CAST(coordinates AS BLOB) WHERE plane_index = 0 AND plane_set = 0' );
		}
		$tables = "SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name";
		$before = $db->query( $tables )->fetchAll( PDO::FETCH_COLUMN );
		$error = $this->search();
		Sqlite_Fixture::error( $error, $this->generation, isset( $error->get_error_data()['sqlite_error'] ), [ $this->file ] );
		self::assertNotEmpty( $this->pdo->executed, 'The bound generation was never revalidated.' );
		self::assertSame( $before, $db->query( $tables )->fetchAll( PDO::FETCH_COLUMN ) );
		self::assertFalse( $this->pdo->inTransaction() );
	}

	/** @return array Named candidate corruptions allowed by the fixture schema. */
	public static function candidate_cases(): array {
		return [
			'short' => [ 'short' ], 'NaN' => [ 'nan' ], 'infinity' => [ 'infinity' ],
			'NULL embedding' => [ 'null' ], 'zero post ID' => [ 'zero' ], 'numeric BLOB post ID' => [ 'blob-id' ],
			'orphan' => [ 'orphan' ], 'type mismatch' => [ 'type' ],
			'BLOB post type' => [ 'blob-type' ], 'text embedding' => [ 'text-vector' ], 'unprobed' => [ 'unprobed' ],
			// Far from the query in the first block, so an early distance cutoff would never reach the last coordinate.
			'NaN after cutoff' => [ 'late-nan' ], 'infinity after cutoff' => [ 'late-infinity' ],
		];
	}

	/**
	 * AC-17 and AC-19. Detect corrupt candidates, leave unprobed rows alone, and release the read.
	 *
	 * @dataProvider candidate_cases
	 * @param string $kind Corruption to seed.
	 */
	public function test_ac17_ac19_candidate_damage( $kind ): void {
		$this->live( 'shared' );
		$db = Sqlite_Fixture::db( $this->file );
		$where = 'post_id = 20 AND ordinal = 1';
		$options = [ 'threshold' => 0.5, 'limit' => 10 ];
		if ( 'blob-id' === $kind ) {
			$db->exec( 'UPDATE fragments SET post_id = CAST(20 AS BLOB) WHERE ' . $where );
		} elseif ( 'blob-type' === $kind ) {
			$db->exec( 'UPDATE fragments SET post_type = CAST(post_type AS BLOB) WHERE ' . $where );
			$options['post_types'] = [ 'post' ];
		} elseif ( 'text-vector' === $kind ) {
			$db->exec( 'UPDATE fragments SET embedding = CAST(embedding AS TEXT) WHERE ' . $where );
		} elseif ( in_array( $kind, [ 'null', 'zero' ], true ) ) {
			$change = 'null' === $kind ? 'embedding = NULL' : 'post_id = 0';
			try {
				$db->exec( 'UPDATE fragments SET ' . $change . ' WHERE ' . $where );
			} catch ( PDOException $failure ) {
				self::assertSame( 19, $failure->errorInfo[1] & 255 );
				self::markTestSkipped( 'The SQLite schema prevents this corrupt candidate.' );
			}
		} elseif ( 'orphan' === $kind ) {
			$db->exec( 'PRAGMA foreign_keys = OFF' );
			$db->exec( 'DELETE FROM fragments WHERE ' . $where );
		} elseif ( 'type' === $kind ) {
			$db->exec( "UPDATE memberships SET post_type = 'page' WHERE fragment_row_key = (SELECT row_key FROM fragments WHERE $where)" );
			$options['post_types'] = [ 'page' ];
		} else {
			if ( 'unprobed' === $kind ) {
				F::write( $this->index, 60, 'post', F::radius( 3, 0.0625, 0.125 ) );
				$where = 'post_id = 60';
			}
			$blob = str_repeat( "\0", 6140 );
			if ( in_array( $kind, [ 'nan', 'infinity' ], true ) ) {
				$blob = pack( 'g', 'nan' === $kind ? NAN : INF ) . $blob;
			} elseif ( in_array( $kind, [ 'late-nan', 'late-infinity' ], true ) ) {
				$blob = pack( 'g', 10.0 ) . str_repeat( "\0", 6136 ) . pack( 'g', 'late-nan' === $kind ? NAN : INF );
			}
			$statement = $db->prepare( 'UPDATE fragments SET embedding = ? WHERE ' . $where );
			$statement->bindValue( 1, $blob, PDO::PARAM_LOB );
			$statement->execute();
		}
		$before = $GLOBALS['sqlite_fixture_options'];
		$result = $this->search( $options );
		if ( 'unprobed' === $kind ) {
			$this->hits( [ [ 10, 0.125 ], [ 20, 0.125 ], [ 30, 0.25 ] ], $result );
			self::assertNotContains( 8, $this->fragment_keys() );
		} else {
			Sqlite_Fixture::error( $result, $this->generation );
			self::assertNotEmpty( $this->fragment_keys(), 'Search did not read the corrupt candidate.' );
			$this->released( $before );
		}
	}

	/** @return array Read-phase failure cases and expected SQLite result codes. */
	public static function fault_cases(): array {
		return [
			'begin' => [ 'begin', 1 ], 'planes' => [ 'planes', 1 ], 'first bucket' => [ 'bucket', 1 ],
			'first next-radius bucket' => [ 'radius 1', 1 ], 'first fragment read' => [ 'fragment 1', 1 ],
			'second fragment read' => [ 'fragment 2', 1 ], 'busy timeout' => [ 'begin', 5 ],
		];
	}

	/**
	 * AC-18 and AC-19. A failure at any phase returns one safe error and releases the read.
	 *
	 * @dataProvider fault_cases
	 * @param string $phase Statement to fail.
	 * @param int $sqlite_code SQLite result code to report.
	 */
	public function test_ac18_ac19_failed_statements( $phase, $sqlite_code ): void {
		$this->live( 'fragment 2' === $phase ? null : 'probe' );
		if ( 'fragment 2' === $phase ) {
			$this->oversized();
		}
		self::assertSame( 5000, (int) $this->pdo->query( 'PRAGMA busy_timeout' )->fetchColumn() );
		$before = $GLOBALS['sqlite_fixture_options'];
		$read_count = 0;
		$injected = false;
		$private_message = "fixture failure on SELECT at {$this->file}";
		$error = $this->search( [ 'threshold' => 0.5, 'limit' => 0 ], null, static function ( $sql, $bindings ) use ( $phase, $sqlite_code, &$read_count, &$injected, $private_message ) {
			$membership = preg_match( '/\bFROM\s+memberships\b/i', $sql );
			$matches = 'begin' === $phase && 'BEGIN' === $sql
				|| 'planes' === $phase && preg_match( '/\bFROM\s+planes\b/i', $sql )
				|| 'bucket' === $phase && $membership
				|| 'radius 1' === $phase && $membership && [ 0, 2047 ] === F::bucket( [ $sql, $bindings ] )
				|| str_starts_with( $phase, 'fragment ' ) && preg_match( '/\bFROM\s+fragments\b/i', $sql ) && $phase === 'fragment ' . ++$read_count;
			if ( $matches ) {
				$injected = true;
				$failure = new PDOException( $private_message );
				$failure->errorInfo = [ 'HY000', $sqlite_code, $private_message ];
				throw $failure;
			}
		} );
		self::assertTrue( $injected, 'Search did not reach the injected statement.' );
		Sqlite_Fixture::error( $error, $this->generation, true, [ $private_message, dirname( $this->file ), basename( $this->file ), json_encode( F::vector() ) ] );
		self::assertSame( [ 'code' => $sqlite_code, 'message' => $private_message ], $error->get_error_data()['sqlite_error'] );
		if ( 5 === $sqlite_code ) {
			self::assertSame( 'jet_ai_search_sqlite_lock_timeout', $error->get_error_code() );
		}
		$this->released( $before );
	}

	/** @return array Replacement and clear scenarios for the snapshot test. */
	public static function snapshot_cases(): array {
		return [ 'replace' => [ 'replace' ], 'clear' => [ 'clear' ] ];
	}

	/**
	 * AC-20. A writer commits after radius zero and the reader retains its original snapshot.
	 *
	 * @dataProvider snapshot_cases
	 * @param string $mode Operation performed by the concurrent writer.
	 */
	public function test_ac20_snapshot( $mode ): void {
		$this->live( 'probe' );
		$ran_writer = false;
		$options = [ 'threshold' => 0.5, 'limit' => 3 ];
		$result = $this->search( $options, null, function ( $sql, $bindings ) use ( $mode, &$ran_writer ) {
			if ( preg_match( '/\bFROM\s+memberships\b/i', $sql ) && [ 0, 2047 ] === F::bucket( [ $sql, $bindings ] ) ) {
				$writer = $this->worker( $mode );
				Sqlite_Process::ready( $writer );
				Sqlite_Process::signal( $writer );
				sleep( 1 );
				[ $ran_writer ] = Sqlite_Process::finish( $writer );
			}
		} );
		$this->hits( [ [ 30, 0.125 ], [ 20, 0.1875 ], [ 40, 0.375 ] ], $result );
		self::assertTrue( $ran_writer );
		$after = 'replace' === $mode ? [ [ 20, 0.1875 ], [ 40, 0.375 ], [ 30, 0.4375 ] ] : [];
		$this->hits( $after, $this->search( $options ) );
	}

	/** AC-21. A literal punctuated type, code, row key, cursor and limit are bound as data. */
	public function test_ac21_safe_bindings(): void {
		$this->live();
		$type = "po'st) OR (1=1";
		F::write( $this->index, 10, 'post', F::vector( 0.125 ) );
		F::write( $this->index, 20, $type, F::vector( 0.125 ) );
		$this->hits( [ [ 20, 0.125 ] ], $this->search( [ 'post_types' => [ $type ], 'limit' => 1 ] ) );
		foreach ( $this->lookups() as $position => [ $sql, $bindings ] ) {
			self::assertStringNotContainsString( $type, $sql );
			self::assertDoesNotMatchRegularExpression( '/\b(?:4095|4096)\b/', $sql );
			self::assertContains( [ $type, PDO::PARAM_STR ], $bindings );
			self::assertContains( [ 4095, PDO::PARAM_INT ], $bindings );
			self::assertSame( [ 0 === $position ? 4096 : 4095, PDO::PARAM_INT ], end( $bindings ) );
			self::assertSame( substr_count( $sql, '?' ), count( $bindings ) );
		}
		self::assertSame( [ 2 ], $this->fragment_keys() );
		foreach ( F::statements( $this->pdo->executed, 'fragments' ) as [ $sql ] ) {
			self::assertMatchesRegularExpression( '/\brow_key\s+IN\s*\(\s*\?\s*\)/i', $sql );
		}
	}
}
