<?php
namespace JET_AI_Search\Tests;

use JET_AI_Search\Tests\Sqlite_Search_Fixtures as F;
use JET_AI_Search\Vector_Index\Adapters\Mysql_Scan\DB as Scan_DB;
use JET_AI_Search\Vector_Index\Registry;
use PHPUnit\Framework\Assert as A;

/** Measure SQLite retrieval on the same deterministic corpus as the stock exact scan. */
class Sqlite_Search_Benchmark {

	/**
	 * Run with a disposable stock index on a unique table prefix and remove it afterwards.
	 *
	 * @param callable $operation Receives the stock search strategy.
	 * @return mixed Operation result.
	 */
	public static function with_stock( callable $operation ) {
		global $wpdb;
		$original = $wpdb;
		$prefix = 'jt_sqlite_search_' . bin2hex( random_bytes( 4 ) ) . '_';
		$connection = Test_DB::connect( $prefix );
		// Stock MySQL keeps its dimension record in the site's options table (API-002).
		Test_DB::create_options_table( $connection );
		$wpdb = $connection;
		try {
			return $operation( ( new Registry() )->get( 'mysql_scan' )->create_index() );
		} finally {
			Test_DB::drop_prefix_tables( $wpdb, $prefix );
			$wpdb = $original;
		}
	}

	/**
	 * Prepare the same corpus for both backends and collect timings and retrieval statistics.
	 *
	 * @param string $directory Owned private index directory.
	 * @param int $size Number of fragments.
	 * @return array Results by filter mode, with every measured sample.
	 */
	public static function run( string $directory, int $size ): array {
		$stock_adapter = Sqlite_Fixture::adapter();
		F::generation( $stock_adapter, $directory, false );
		$sqlite = $stock_adapter->create_index();
		F::write( $sqlite, 1, 'post', F::vector() );
		self::hits( $sqlite->search( F::vector() ) );
		ini_set( 'memory_limit', '2048M' );

		$centers = [];
		for ( $i = 0; $i < 31; ++$i ) {
			$centers[] = array_map( static function ( $value ) { return $value < 0 ? -1 : 1; }, Vectors::make( 1000 + $i ) );
		}
		$queries = array_map( static function ( $cluster ) use ( $centers ) {
			return $centers[ $cluster ];
		}, [ 0, 7, 13, 20, 26 ] );

		return self::with_stock( static function ( $stock ) use ( $sqlite, $size, $centers, $queries ) {
			global $wpdb;
			self::seed( $sqlite, $stock, $centers, $size );
			$adapter = F::adapter();
			$index = $adapter->create_index();
			$connection = $adapter->last;
			$report = [];
			foreach ( [ 'unfiltered' => [], 'filtered' => [ 'page' ] ] as $mode => $types ) {
				$options = [ 'post_types' => $types, 'threshold' => 100.0, 'limit' => 10 ];
				$reference = [];
				foreach ( $queries as $query ) {
					$reference[] = array_column( self::hits( $stock->search( $query, $options ) ), 'post_id' );
					// Exclude the stock scan's retained result rows from SQLite's memory measurement.
					$wpdb->flush();
					self::hits( $index->search( $query, $options ) );
				}
				$samples = [];
				for ( $call = 0; $call < 20; ++$call ) {
					$q = $call % count( $queries );
					$samples[] = self::sample( $index, $connection, $queries[ $q ], $options, $reference[ $q ], $q );
				}
				$latencies = array_column( $samples, 'ms' );
				sort( $latencies, SORT_NUMERIC );
				$report[ $mode ] = [
					'recall_at_10' => array_sum( array_column( $samples, 'recall_at_10' ) ) / count( $samples ),
					'p50_ms' => $latencies[9], 'p95_ms' => $latencies[18],
					'peak_bytes' => max( array_column( $samples, 'peak_bytes' ) ),
					'samples' => $samples,
				];
			}
			return $report;
		} );
	}

	/**
	 * Seed both strategies with identical, compact single-precision clustered vectors.
	 *
	 * @param object $sqlite Bound live SQLite writer.
	 * @param object $stock Stock index on the benchmark prefix.
	 * @param array $centers Cluster directions.
	 * @param int $size Total fragment count, a multiple of four.
	 */
	private static function seed( $sqlite, $stock, array $centers, int $size ): void {
		global $wpdb;
		$schema = new Scan_DB();
		A::assertTrue( $schema->create_table() );
		$table = $schema->table();
		// Keep the scratch table's per-post replacements cheap as the corpus grows.
		A::assertNotFalse( $wpdb->query( "ALTER TABLE $table ADD INDEX fixture_post_id (post_id)" ) );
		for ( $post = 1; $post <= $size / 4; ++$post ) {
			$type = 0 === $post % 4 ? 'page' : 'post';
			$center = $centers[ ( $post - 1 ) % count( $centers ) ];
			$fragments = [];
			for ( $ordinal = 0; $ordinal < 4; ++$ordinal ) {
				$id = ( $post - 1 ) * 4 + $ordinal + 1;
				mt_srand( 500000 + $id );
				$vector = $center;
				for ( $coordinate = 0; $coordinate < Vectors::D - 1; ++$coordinate ) {
					$noise = mt_rand( 0, 99 );
					if ( $noise < 12 ) {
						$vector[ $coordinate ] = 0;
					} elseif ( $noise < 15 ) {
						$vector[ $coordinate ] *= -1;
					}
				}
				// A distinct dyadic last coordinate breaks stock-scan ties within a cluster.
				$vector[ Vectors::D - 1 ] += $id * 2 ** -17;
				$fragments[] = F::fragment( $post, $type, $vector );
			}
			A::assertTrue( $sqlite->replace_post_fragments( $post, $fragments ) );
			A::assertTrue( $stock->replace_post_fragments( $post, $fragments ) );
		}
		mt_srand();
	}

	/**
	 * Measure one retrieval and count work from the SQL it executed.
	 *
	 * @param object $index Live SQLite index.
	 * @param Tracing_Sqlite_Pdo $connection Strategy's traced connection.
	 * @param array $query Precomputed query.
	 * @param array $options Search options.
	 * @param int[] $reference Exact scan's ranked IDs.
	 * @param int $query_number Query's fixed index in the sample set.
	 * @return array Per-search observations.
	 */
	private static function sample( $index, $connection, array $query, array $options, array $reference, int $query_number ): array {
		$connection->executed = [];
		$connection->statements = [];
		$connection->observe = static function () {};
		memory_reset_peak_usage();
		$start = hrtime( true );
		try {
			$hits = $index->search( $query, $options );
			$elapsed = ( hrtime( true ) - $start ) / 1e6;
			$peak = memory_get_peak_usage();
		} finally {
			$connection->observe = null;
		}
		$ids = array_column( self::hits( $hits ), 'post_id' );
		$candidates = [];
		foreach ( F::statements( $connection->executed, 'fragments' ) as [ , $bindings ] ) {
			foreach ( $bindings as [ $key ] ) {
				$candidates[ $key ] = true;
			}
		}
		$lookups = F::statements( $connection->executed, 'memberships' );
		$query_codes = [];
		$radius = 0;
		foreach ( $lookups as $event ) {
			[ $set, $code ] = F::bucket( $event );
			$query_codes[ $set ] ??= $code;
			$radius = max( $radius, substr_count( decbin( $query_codes[ $set ] ^ $code ), '1' ) );
		}
		A::assertNotEmpty( $reference );
		A::assertNotEmpty( $lookups );
		A::assertLessThanOrEqual( 10, count( $ids ) );
		A::assertLessThanOrEqual( 4096, count( $candidates ) );
		return [
			'query' => $query_number, 'ms' => $elapsed, 'peak_bytes' => $peak,
			'candidates' => count( $candidates ), 'lookups' => count( $lookups ),
			'radius' => $radius, 'budget_reached' => 4096 === count( $candidates ),
			'recall_at_10' => count( array_intersect( $ids, $reference ) ) / count( $reference ),
		];
	}

	/**
	 * Assert a strategy completed retrieval without an operational error.
	 *
	 * @param array|\WP_Error $result Search result to verify.
	 * @return array Ranked hits.
	 */
	private static function hits( $result ): array {
		A::assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		return $result;
	}
}
