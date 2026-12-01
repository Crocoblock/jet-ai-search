<?php
namespace JET_AI_Search\Tests\Unit;

use JET_AI_Search\Tests\Fake_Error;
use JET_AI_Search\Tests\Fake_Wpdb;
use JET_AI_Search\Tests\Mysql_Test_Case;
use JET_AI_Search\Tests\Search_Fixtures as F;
use JET_AI_Search\Tests\Vectors;
use JET_AI_Search\Vector_Index\Adapters\Mariadb_Vector\Database;
use JET_AI_Search\Vector_Index\Adapters\Mariadb_Vector\Index;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * SEARCH-004 candidate rounds, input validation and failures at the wpdb boundary, with scripted rows.
 */
class MariaDBVectorSearchTest extends TestCase {

	private const TABLE = 'wptests_jet_ai_mdb_vec_g3';
	private const RETRIEVAL = '/^(?!\s*EXPLAIN\b).*\bVEC_DISTANCE_EUCLIDEAN\b.*\bLIMIT\s+\d+\s*$/is';
	private const KEY_CHECK = '/^\s*EXPLAIN\b.*\bVEC_DISTANCE_EUCLIDEAN\b/is';

	/** @var int[] LIMIT of each scripted retrieval statement, in order. */
	private $limits = [];

	/**
	 * Scripted server whose retrieval statements return the first K of the given nearest-first rows.
	 *
	 * The connection reports no open transaction and the vector key check finds `embedding_vector`.
	 *
	 * @param callable|array $rows Rows for every round, or a callback receiving K and the round number.
	 * @param Fake_Wpdb|null $db Optional double, for example one that captures prepare() arguments.
	 * @return Fake_Wpdb Scripted double.
	 */
	private function fake( $rows, $db = null ) {
		$db = $db ?: new Fake_Wpdb();
		$this->limits = [];
		$db->on( '/transaction_isolation/i', [ [ 'level' => 'REPEATABLE-READ', 'active' => '0' ] ] );
		$db->on( self::KEY_CHECK, [ [ 'id' => '1', 'table' => self::TABLE, 'type' => 'index', 'key' => 'embedding_vector' ] ] );
		$db->on( self::RETRIEVAL, function ( $sql ) use ( $rows ) {
			preg_match( '/\bLIMIT\s+(\d+)\s*$/i', $sql, $limit );
			$this->limits[] = (int) $limit[1];
			$round = is_callable( $rows ) ? $rows( (int) $limit[1], count( $this->limits ) ) : $rows;
			return $round instanceof Fake_Error ? $round : array_slice( $round, 0, (int) $limit[1] );
		} );
		return $db;
	}

	/**
	 * Live strategy bound to generation 3 on the scripted server.
	 *
	 * @param Fake_Wpdb $db Scripted double.
	 * @return Index Usable strategy.
	 */
	private function index( Fake_Wpdb $db ) {
		return new Index( new Database( $db ), self::TABLE, 3 );
	}

	/**
	 * One scripted retrieval row.
	 *
	 * @param int $id Fragment identity.
	 * @param int|string $post_id Post ID as the server would return it.
	 * @param mixed $distance Distance as the server would return it.
	 * @param string $source Stored post type.
	 * @return array Row.
	 */
	private static function row( $id, $post_id, $distance, $source = 'post' ) {
		return [ 'id' => (string) $id, 'source' => $source, 'post_id' => (string) $post_id, 'distance' => null === $distance ? null : (string) $distance ];
	}

	/**
	 * Crowded fixture rows in nearest-first order: post 10 has 40 fragments ahead of posts 20, 30 and 40.
	 *
	 * @return array[] Rows.
	 */
	private static function crowded() {
		$rows = [];
		for ( $k = 1; $k <= 40; $k++ ) {
			$rows[] = self::row( $k, 10, $k / 1024 );
		}
		$rows[] = self::row( 41, 20, 0.25 );
		$rows[] = self::row( 42, 30, 0.3125 );
		$rows[] = self::row( 43, 40, 0.375 );
		return $rows;
	}

	/** AC-01: the statement selects identity, type, post and distance, ordered by the bound distance with an integer LIMIT. */
	public function test_ac01_statement_shape_and_bound_values() {
		$db = new class extends Fake_Wpdb {
			/** @var array[] Templates and arguments passed to prepare(). */
			public $prepared = [];

			/**
			 * Capture preparation inputs before wpdb escapes them.
			 *
			 * @param string $query SQL template.
			 * @param mixed ...$args Bound values.
			 * @return string|void Prepared SQL.
			 */
			public function prepare( $query, ...$args ) {
				$this->prepared[] = [ $query, isset( $args[0] ) && is_array( $args[0] ) ? $args[0] : $args ];
				return parent::prepare( $query, ...$args );
			}
		};
		$this->fake( [ self::row( 1, 30, 0.25, 'page' ) ], $db );

		$result = $this->index( $db )->search( F::vector( 0.5 ), [ 'post_types' => [ 'page' ], 'threshold' => 0.5, 'limit' => 2 ] );

		$this->assertSame( F::hits( [ 30 => 0.25 ] ), $result );
		$this->assertSame( [ 32 ], $this->limits );
		$templates = array_values( array_filter( $db->prepared, static function ( $entry ) {
			return false !== stripos( $entry[0], 'VEC_DISTANCE_EUCLIDEAN' ) && false === stripos( $entry[0], 'EXPLAIN' );
		} ) );
		$this->assertCount( 1, $templates );
		[ $template, $args ] = $templates[0];
		$this->assertMatchesRegularExpression( '/^\s*SELECT\s.*\bid\b.*\bsource\b.*\bpost_id\b.*VEC_DISTANCE_EUCLIDEAN\(\s*embedding\s*,\s*VEC_FromText\(\s*%s\s*\)\s*\)/is', $template );
		$this->assertMatchesRegularExpression( '/ORDER BY\s+VEC_DISTANCE_EUCLIDEAN\(\s*embedding\s*,\s*VEC_FromText\(\s*%s\s*\)\s*\)(\s+ASC)?\s+LIMIT\s+%d\s*$/is', $template );
		$this->assertStringContainsString( '`' . self::TABLE . '`', $template );
		$this->assertDoesNotMatchRegularExpression( '/\bWHERE\b|\bsource\s*(=|IN\b)/i', $template, 'No post-type predicate.' );
		$this->assertSame( 32, end( $args ) );
		$vectors = array_values( array_filter( $args, 'is_string' ) );
		$this->assertNotEmpty( $vectors );
		foreach ( $vectors as $text ) {
			$decoded = json_decode( $text, true );
			$this->assertCount( Vectors::D, $decoded );
			foreach ( $decoded as $coordinate ) {
				$this->assertTrue( is_int( $coordinate ) || is_float( $coordinate ) );
			}
			$this->assertEquals( 0.5, $decoded[0] );
		}
	}

	/** AC-06: the crowded window needs a second round, and post 10 is returned once. */
	public function test_ac06_crowded_first_window() {
		$db = $this->fake( self::crowded() );
		$result = $this->index( $db )->search( F::vector(), [ 'threshold' => 0.5, 'limit' => 3 ] );
		$this->assertSame( [ 32, 64 ], $this->limits );
		$this->assertSame( F::hits( [ 10 => 0.0009765625, 20 => 0.25, 30 => 0.3125 ] ), $result );
	}

	/** AC-07: a selective type filter widens the window and never fills the limit with other types. */
	public function test_ac07_selective_filter() {
		$rows = [];
		for ( $k = 1; $k <= 40; $k++ ) {
			$rows[] = self::row( $k, 100 + $k, $k / 1024 );
		}
		$options = [ 'post_types' => [ 'page' ], 'threshold' => 0.5, 'limit' => 1 ];

		$db = $this->fake( array_merge( $rows, [ self::row( 41, 200, 0.25, 'page' ) ] ) );
		$this->assertSame( F::hits( [ 200 => 0.25 ] ), $this->index( $db )->search( F::vector(), $options ) );
		$this->assertSame( [ 32, 64 ], $this->limits );

		$db = $this->fake( $rows );
		$this->assertSame( [], $this->index( $db )->search( F::vector(), $options ) );
		$this->assertSame( [ 32, 64 ], $this->limits );
	}

	/**
	 * AC-08 scenarios: options, scripted rows by K, expected LIMITs and the expected result check.
	 *
	 * @return array[] Named cases.
	 */
	public function rounds() {
		$distinct = static function ( $count, $distance ) {
			$rows = [];
			for ( $i = 1; $i <= $count; $i++ ) {
				$rows[] = self::row( $i, $i, is_callable( $distance ) ? $distance( $i ) : $distance, 0 === $i % 2 ? 'page' : 'post' );
			}
			return $rows;
		};
		$one_post = static function ( $k ) {
			$rows = [];
			for ( $i = 1; $i <= $k; $i++ ) {
				$rows[] = self::row( $i, 7, $i / 100000 );
			}
			return $rows;
		};
		return [
			'limit reached in round one' => [
				[ 'threshold' => 0.5, 'limit' => 3 ],
				$distinct( 32, static function ( $i ) { return $i / 100; } ),
				[ 32 ],
				[ 1, 2, 3 ],
			],
			'generation exhausted' => [
				[ 'threshold' => 0.5, 'limit' => 8 ],
				$distinct( 5, 0.125 ),
				[ 32 ],
				[ 1, 2, 3, 4, 5 ],
			],
			'farthest candidate at the threshold' => [
				[ 'threshold' => 0.5, 'limit' => 8 ],
				$distinct( 32, 0.5 ),
				[ 32 ],
				[],
			],
			'capped after the first window of a large limit' => [
				[ 'threshold' => 0.5, 'limit' => 600 ],
				$one_post,
				[ 2400, 4096 ],
				[ 7 ],
			],
			'first window at the cap' => [
				[ 'threshold' => 0.5, 'limit' => 2000 ],
				$one_post,
				[ 4096 ],
				[ 7 ],
			],
			'unlimited, every round full and below the threshold' => [
				[ 'post_types' => [ 'post' ], 'threshold' => 0.5, 'limit' => 0 ],
				static function ( $k ) use ( $distinct ) {
					return $distinct( $k, static function ( $i ) { return $i / 10000; } );
				},
				[ 32, 64, 128, 256, 512, 1024, 2048, 4096 ],
				range( 1, 4095, 2 ),
			],
		];
	}

	/**
	 * AC-08: candidate windows grow by doubling, stop on the first satisfied rule and never exceed 4096.
	 *
	 * @dataProvider rounds
	 * @param array $options Search options.
	 * @param callable|array $rows Scripted nearest-first rows.
	 * @param int[] $limits Expected LIMIT sequence.
	 * @param int[] $ids Expected distinct post IDs in rank order.
	 */
	public function test_ac08_candidate_rounds( array $options, $rows, array $limits, array $ids ) {
		$db = $this->fake( $rows );
		$result = $this->index( $db )->search( F::vector(), $options );
		$this->assertSame( $limits, $this->limits );
		$this->assertIsArray( $result );
		$this->assertSame( $ids, array_column( $result, 'post_id' ) );
		foreach ( $result as $hit ) {
			$this->assertIsInt( $hit['post_id'] );
			$this->assertIsFloat( $hit['distance'] );
			$this->assertLessThan( $options['threshold'], $hit['distance'] );
		}
	}

	/**
	 * Invalid query embeddings.
	 *
	 * @return array[] Named cases.
	 */
	public function invalid_embeddings() {
		$with = static function ( $value ) {
			$vector = F::vector();
			$vector[5] = $value;
			return [ $vector ];
		};
		return [
			'D-1'       => [ array_fill( 0, Vectors::D - 1, 0.0 ) ],
			'D+1'       => [ array_fill( 0, Vectors::D + 1, 0.0 ) ],
			'NaN'       => $with( NAN ),
			'+INF'      => $with( INF ),
			'-INF'      => $with( -INF ),
			'1e39'      => $with( 1e39 ),
			'numeric string' => $with( '0.5' ),
			'null'      => $with( null ),
			'boolean'   => $with( true ),
			'array'     => $with( [ 0.5 ] ),
		];
	}

	/**
	 * AC-10: invalid embeddings fail before any statement is issued from search().
	 *
	 * @dataProvider invalid_embeddings
	 * @param array $embedding Invalid query embedding.
	 */
	public function test_ac10_invalid_embedding( array $embedding ) {
		$db = $this->fake( [ self::row( 1, 10, 0.125 ) ] );
		$index = $this->index( $db );
		$db->log = [];
		$error = $index->search( $embedding, [ 'threshold' => 0.5, 'limit' => 10 ] );
		$this->assertInstanceOf( \WP_Error::class, $error );
		$this->assertSame( 'mariadb_vector', $error->get_error_data()['backend'] );
		$this->assertSame( [], $db->log );
		// Control: a valid embedding on the same strategy reaches the scripted retrieval.
		$this->assertSame( F::hits( [ 10 => 0.125 ] ), $index->search( F::vector(), [ 'threshold' => 0.5, 'limit' => 8 ] ) );
		$this->assertSame( [ 32 ], $this->limits );
	}

	/**
	 * Failing round of the crowded fixture.
	 *
	 * @return array[] Named cases.
	 */
	public function failing_rounds() {
		return [ 'first round' => [ 1 ], 'second round' => [ 2 ] ];
	}

	/**
	 * AC-14: a failed retrieval statement in any round returns a safe error with private diagnostics.
	 *
	 * @dataProvider failing_rounds
	 * @param int $failing Round whose statement fails.
	 */
	public function test_ac14_failed_retrieval_statement( $failing ) {
		$raw = "Got error 'mhnsw' from storage engine in " . self::TABLE;
		$crowded = self::crowded();
		$db = $this->fake( static function ( $k, $round ) use ( $failing, $raw, $crowded ) {
			return $round === $failing ? new Fake_Error( $raw ) : $crowded;
		} );
		$error = $this->index( $db )->search( F::vector(), [ 'threshold' => 0.5, 'limit' => 3 ] );

		$this->assertInstanceOf( \WP_Error::class, $error );
		$this->assertSame( array_slice( [ 32, 64 ], 0, $failing ), $this->limits );
		$data = $error->get_error_data();
		$this->assertSame( 'mariadb_vector', $data['backend'] );
		$this->assertSame( 3, $data['generation'] );
		$this->assertSame( $raw, $data['db_error'] );
		Mysql_Test_Case::assertSafeMessage( $error->get_error_message(), [ $raw, self::TABLE, 'jet_ai_mdb_vec_', 'VEC_', 'SELECT', '[0' ] );
		$this->assertNotEmpty( $db->queries_matching( '/^\s*ROLLBACK\b/i' ), 'The snapshot is released.' );
	}

	/**
	 * Invalid retrieved rows.
	 *
	 * @return array[] Named cases.
	 */
	public function invalid_rows() {
		return [
			'NULL distance'       => [ self::row( 9, 90, null ) ],
			'nonnumeric distance' => [ self::row( 9, 90, 'close' ) ],
			'NaN distance'        => [ self::row( 9, 90, 'NaN' ) ],
			'infinite distance'   => [ self::row( 9, 90, 'inf' ) ],
			'overflowing distance' => [ self::row( 9, 90, '1e999' ) ],
			'zero post ID'        => [ self::row( 9, 0, 0.25 ) ],
			'nonnumeric post ID'  => [ self::row( 9, 'abc', 0.25 ) ],
		];
	}

	/**
	 * AC-15: one invalid row fails the whole search even when other rows qualify.
	 *
	 * @dataProvider invalid_rows
	 * @param array $bad Invalid row.
	 */
	public function test_ac15_invalid_retrieved_row( array $bad ) {
		$valid = [ self::row( 1, 10, 0.125 ), self::row( 2, 20, 0.25 ) ];
		// Control: the same rows without the invalid one are a successful search.
		$db = $this->fake( $valid );
		$this->assertSame( F::hits( [ 10 => 0.125, 20 => 0.25 ] ), $this->index( $db )->search( F::vector(), [ 'threshold' => 0.5, 'limit' => 8 ] ) );

		$db = $this->fake( array_merge( $valid, [ $bad ] ) );
		$error = $this->index( $db )->search( F::vector(), [ 'threshold' => 0.5, 'limit' => 8 ] );
		$this->assertSame( [ 32 ], $this->limits );
		$this->assertInstanceOf( \WP_Error::class, $error );
		$this->assertSame( 'mariadb_vector', $error->get_error_data()['backend'] );
		$this->assertSame( 3, $error->get_error_data()['generation'] );
		Mysql_Test_Case::assertSafeMessage( $error->get_error_message(), [ self::TABLE ] );
	}

	/** AC-16: post-type values never reach SQL and the query vector is only a bound value. */
	public function test_ac16_post_types_stay_out_of_sql() {
		$type = 'po\'st) OR (1=1';
		$db = $this->fake( [ self::row( 1, 61, 0.125 ), self::row( 2, 62, 0.125, $type ) ] );
		$result = $this->index( $db )->search( F::vector( 0.25 ), [ 'post_types' => [ $type ], 'threshold' => 0.5, 'limit' => 10 ] );
		$this->assertSame( F::hits( [ 62 => 0.125 ] ), $result );
		foreach ( $db->log as $sql ) {
			$this->assertStringNotContainsString( 'OR (1=1', $sql );
			$this->assertStringNotContainsString( 'po\\\'st', $sql );
		}
		$retrievals = $db->queries_matching( self::RETRIEVAL );
		$this->assertCount( 1, $retrievals );
		// The vector arrives as a quoted literal produced by wpdb::prepare() from a %s placeholder.
		$this->assertMatchesRegularExpression( "/VEC_FromText\\('\\[0\\.25(,0){1535}\\]'\\)/", $retrievals[0] );
	}

	/** Review fix: a search on a connection with an open transaction fails before it can commit that transaction. */
	public function test_open_caller_transaction_is_not_committed() {
		$db = $this->fake( [ self::row( 1, 10, 0.125 ) ] );
		$db->on( '/transaction_isolation/i', [ [ 'level' => 'REPEATABLE-READ', 'active' => '1' ] ] );
		$error = $this->index( $db )->search( F::vector(), [ 'threshold' => 0.5, 'limit' => 8 ] );
		$this->assertInstanceOf( \WP_Error::class, $error );
		$this->assertSame( 'mariadb_vector', $error->get_error_data()['backend'] );
		$this->assertSame( [], $db->queries_matching( '/^\s*(START|COMMIT|ROLLBACK|SET\s+TRANSACTION)\b/i' ) );
		$this->assertSame( [], $this->limits );
	}

	/** Review fix: the Euclidean vector key is checked inside the snapshot before the first round. */
	public function test_missing_vector_key_in_snapshot() {
		$db = $this->fake( [ self::row( 1, 10, 0.125 ) ] );
		$db->on( self::KEY_CHECK, [ [ 'id' => '1', 'table' => self::TABLE, 'type' => 'ALL', 'key' => null ] ] );
		$error = $this->index( $db )->search( F::vector(), [ 'threshold' => 0.5, 'limit' => 8 ] );
		$this->assertInstanceOf( \WP_Error::class, $error );
		$this->assertSame( 3, $error->get_error_data()['generation'] );
		Mysql_Test_Case::assertSafeMessage( $error->get_error_message(), [ self::TABLE, 'EXPLAIN' ] );
		$this->assertSame( [], $this->limits );
		$log = implode( "\n", $db->log );
		$this->assertLessThan( strpos( $log, 'EXPLAIN' ), strpos( $log, 'START TRANSACTION' ), 'The key is checked inside the snapshot.' );
		$this->assertNotEmpty( $db->queries_matching( '/^\s*ROLLBACK\b/i' ) );
	}
}
