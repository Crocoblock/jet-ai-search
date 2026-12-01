<?php
namespace JET_AI_Search\Tests\Integration;

use JET_AI_Search\Tests\Mysql_Test_Case;
use JET_AI_Search\Tests\Search_Fixtures as F;
use JET_AI_Search\Tests\Search_Wpdb;
use JET_AI_Search\Tests\Test_DB;
use JET_AI_Search\Tests\Vectors;
use JET_AI_Search\Vector_Index\Adapters\Mysql_Scan;
use JET_AI_Search\Vector_Index\Adapters\Mysql_Vector\Adapter;
use JET_AI_Search\Vector_Index\Registry;

/**
 * Retrieval acceptance fixtures on disposable, generation-scoped MySQL connections.
 */
class NativeVectorRetrievalTest extends Mysql_Test_Case {

	/** @var Search_Wpdb Search connection with retrieval observation. */
	protected $db;

	/** @var int Live generation number. */
	private $live;

	/** Provision a native fixture on a fresh prefix. */
	protected function set_up() {
		parent::set_up();
		$this->db = Test_DB::connect( $this->prefix, null, Search_Wpdb::class );
	}

	/**
	 * Run the same fixtures through both ranking paths.
	 *
	 * @return array Named capability states.
	 */
	public function paths() {
		return [ 'PHP' => [ false ], 'SQL' => [ true ] ];
	}

	/**
	 * Prepare one live generation, seed rows and resolve anew with the chosen capability.
	 *
	 * @param array[] $rows Eligible and ineligible test fragments.
	 * @param bool $native Whether to use native ranking.
	 * @param float[]|null $query Query vector for scoring or null for zero.
	 * @return \JET_AI_Search\Vector_Index\Index_Interface Resolved live strategy.
	 */
	private function fixture( array $rows, $native, $query = null ) {
		$index = $this->make_live();
		$this->assertTrue( F::seed( $index, $rows ) );
		$this->live = (int) array_key_last( $this->metadata() );
		update_option( Registry::ACTIVE_OPTION, 'mysql_vector' );
		F::select_path( $this->db, $native, $rows, $query ?? F::vector() );
		$strategy = F::registry( $this->db )->resolve();
		$this->db->pages = [];
		$this->db->statements = [];
		return $strategy;
	}

	/**
	 * AC-01, AC-03, AC-04 and AC-19: exact typed hits, eligibility, limits and default threshold.
	 *
	 * @dataProvider paths
	 * @param bool $native Whether to use SQL ranking.
	 */
	public function test_shared_ranking_and_filters( $native ) {
		$index = $this->fixture( F::ranking(), $native );
		$all = F::hits( [ 10 => 0.125, 20 => 0.125, 30 => 0.25 ] );
		$page = F::hits( [ 30 => 0.25 ] );
		$this->assertSame( $page, $index->search( F::vector(), [ 'post_types' => [ 'page' ], 'threshold' => 0.5, 'limit' => 2 ] ) );
		if ( $native ) {
			$this->assertCount( 1, preg_grep( '/DISTANCE\(/', $this->db->statements ) );
			$this->assertSame( [], $this->db->pages );
		}

		$this->assertSame( $all, $index->search( F::vector(), [ 'threshold' => 0.5, 'limit' => 3 ] ) );
		$this->assertSame( array_slice( $all, 0, 2 ), $index->search( F::vector(), [ 'threshold' => 0.5, 'limit' => 2 ] ) );
		foreach ( [ [], 'any', [ 'page', 'post' ] ] as $types ) {
			$this->assertSame( $all, $index->search( F::vector(), [ 'post_types' => $types, 'threshold' => 0.5 ] ) );
		}
		$this->assertSame( $page, $index->search( F::vector(), [ 'post_types' => [ 'any', 'page' ], 'threshold' => 0.5 ] ) );
		$this->assertSame( array_merge( $all, F::hits( [ 40 => 0.5 ] ) ), $index->search( F::vector(), [ 'limit' => 10 ] ) );
	}

	/**
	 * AC-05 and AC-06: the cutoff is strict, and query rounding precedes scoring.
	 *
	 * @dataProvider paths
	 * @param bool $native Whether to use SQL ranking.
	 */
	public function test_strict_threshold_and_float32_query( $native ) {
		$rows = [ [ 40, 0, 'post', [ 0.5 ] ] ];
		$index = $this->fixture( $rows, $native );
		foreach ( [ 0.5, 0.4999999 ] as $threshold ) {
			$this->assertSame( [], $index->search( F::vector(), [ 'threshold' => $threshold ] ) );
		}
		$this->assertSame( F::hits( [ 40 => 0.5 ] ), $index->search( F::vector(), [ 'threshold' => 0.5000001 ] ) );

		$query = F::vector( 1.00000001 );
		$rows = [ [ 40, 0, 'post', [ 1 ] ] ];
		$this->assertTrue( F::seed( $index, $rows ) );
		F::select_path( $this->db, $native, $rows, $query );
		$this->assertSame( F::hits( [ 40 => 0 ] ), $index->search( $query, [ 'threshold' => 0.000000005 ] ) );
		$this->assertSame( [], $index->search( $query, [ 'threshold' => 0 ] ) );
	}

	/**
	 * AC-04, AC-08 and AC-15: eligible rows alone contribute, and source values remain literal data.
	 *
	 * @dataProvider paths
	 * @param bool $native Whether to use SQL ranking.
	 */
	public function test_eligibility_precedes_scoring_and_empty_results_preserve_capability( $native ) {
		$type = "odd' () = %";
		$rows = [
			[ 10, 0, $type, [ 0.25 ] ],
			[ 10, 1, 'post', [ 0.125 ] ],
			[ 20, 0, 'post', [ 0.375 ] ],
		];
		$index = $this->fixture( [], $native );
		$saved = get_option( Adapter::CAPABILITIES_OPTION );
		$this->assertSame( [], $index->search( F::vector() ) );
		$this->assertTrue( F::seed( $index, $rows ) );
		F::select_path( $this->db, $native, $rows, F::vector() );
		$this->assertSame( [], $index->search( F::vector(), [ 'post_types' => [ 'page' ] ] ) );
		$this->assertSame( F::hits( [ 10 => 0.25 ] ), $index->search( F::vector(), [ 'post_types' => [ $type ] ] ) );
		$this->assertSame( $saved, get_option( Adapter::CAPABILITIES_OPTION ) );
	}

	/**
	 * AC-19: omitting the limit returns only the first ten of eleven hits.
	 *
	 * @dataProvider paths
	 * @param bool $native Whether to use SQL ranking.
	 */
	public function test_omitted_limit( $native ) {
		$ids = range( 10, 20 );
		$index = $this->fixture( F::ordered( $ids ), $native );
		$hits = $index->search( F::vector(), [ 'threshold' => 0.5 ] );
		$this->assertNotWPError( $hits );
		$this->assertSame( array_slice( $ids, 0, 10 ), array_column( $hits, 'post_id' ) );
	}

	/**
	 * AC-12: a stored short vector fails if eligible, even beside a qualifying fragment.
	 *
	 * @dataProvider paths
	 * @param bool $native Whether to use SQL ranking.
	 */
	public function test_short_native_vector_fails_only_when_eligible( $native ) {
		$index = $this->fixture( [ [ 10, 0, 'post', [ 0.125 ] ] ], $native );
		$table = $this->generation_table( $this->live );
		$this->assertSame( 1, $this->db->query( $this->db->prepare(
			"INSERT INTO `$table` (post_id, ordinal, source, embedding) VALUES (%d, %d, %s, STRING_TO_VECTOR(%s))",
			10, 1, 'page', '[0.25]'
		) ) );
		$this->assertWPError( $index->search( F::vector() ) );
		$this->assertSame( F::hits( [ 10 => 0.125 ] ), $index->search( F::vector(), [ 'post_types' => [ 'post' ] ] ) );
	}

	/**
	 * AC-09, AC-13 and AC-22: page across one post, then reject a failed second read without partial hits.
	 */
	public function test_bounded_pages_and_second_page_failure() {
		$rows = $this->page_boundary();
		$index = $this->fixture( $rows, false );
		$saved = get_option( Adapter::CAPABILITIES_OPTION );
		$this->assertSame( F::hits( [ 10 => 0.125, 20 => 0.25 ] ), $index->search( F::vector(), [ 'threshold' => 0.5, 'limit' => 2 ] ) );
		$this->assertSame( [ 500, 2 ], array_map( 'count', $this->db->pages ) );
		$this->assertSame( array_map( static function ( $row ) { return array_slice( $row, 0, 2 ); }, $rows ), array_merge( ...$this->db->pages ) );

		$this->db->pages = [];
		$this->db->fail_on( '/^\s*SELECT.*HEX\(embedding\)/is', 2 );
		$result = $index->search( F::vector(), [ 'threshold' => 0.5, 'limit' => 2 ] );
		$this->assertSame( [ 500, 0 ], array_map( 'count', $this->db->pages ) );
		$this->assertStorageError( $result );
		$this->assertSame( $this->live, $result->get_error_data()['generation'] );
		$this->assertSame( 'Injected failure: server rejected the statement', $result->get_error_data()['db_error'] );
		$this->assertSame( $saved, get_option( Adapter::CAPABILITIES_OPTION ) );
	}

	/**
	 * AC-14: a real connection's rejected ranking statement is ranked in PHP and turns native ranking off.
	 */
	public function test_rejected_ranking_statement_falls_back_to_php() {
		$index = $this->fixture( [ [ 10, 0, 'post', [ 0.125 ] ] ], true );
		$this->db->native_scores = null;
		$this->db->fail_on( '/DISTANCE\(/' );
		$result = $index->search( F::vector() );
		$this->assertCount( 1, preg_grep( '/DISTANCE\(/', $this->db->statements ) );
		$this->assertSame( [ [ [ 10, 0 ] ] ], $this->db->pages );
		$this->assertSame( F::hits( [ 10 => 0.125 ] ), $result );
		$saved = get_option( Adapter::CAPABILITIES_OPTION );
		$this->assertFalse( $saved['distance'] );
		$this->assertTrue( $saved['ranking_failed'] );
	}

	/**
	 * AC-27: a concurrent replacement or clear becomes visible to the next search only.
	 */
	public function test_paged_search_uses_one_snapshot() {
		$rows = $this->page_boundary();
		$reader = $this->fixture( $rows, false );
		$this->assertNotFalse( $this->db->query( 'SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED' ) );
		$writer_db = Test_DB::connect( $this->prefix );
		$writer = $this->adapter( $writer_db )->create_index();
		$options = [ 'threshold' => 0.5, 'limit' => 2 ];
		$expected = F::hits( [ 10 => 0.125, 20 => 0.25 ] );
		$this->db->after_first_page = function () use ( $writer ) {
			$this->assertTrue( F::seed( $writer, [ [ 10, 0, 'post', [ 0.375 ] ] ] ) );
		};
		$this->assertSame( $expected, $reader->search( F::vector(), $options ) );
		$this->assertSame( F::hits( [ 20 => 0.25, 10 => 0.375 ] ), $reader->search( F::vector(), $options ) );

		$this->assertTrue( F::seed( $writer, $rows ) );
		$this->db->after_first_page = function () use ( $writer ) {
			$this->assertTrue( $writer->clear() );
		};
		$this->assertSame( $expected, $reader->search( F::vector(), $options ) );
		$this->assertSame( [], $reader->search( F::vector(), $options ) );
		$this->assertSame( 'READ-COMMITTED', $this->db->get_var( 'SELECT @@transaction_isolation' ) );
		$writer_db->close();
	}

	/**
	 * AC-10 and AC-25: only the bound live or explicit staging generation contributes hits.
	 *
	 * @dataProvider paths
	 * @param bool $native Whether to use SQL ranking for live retrieval.
	 */
	public function test_site_and_generation_isolation( $native ) {
		$old = $this->make_live();
		$this->assertTrue( F::seed( $old, [ [ 30, 0, 'post', [ 0.125 ] ] ] ) );
		$rows = [ [ 10, 0, 'post', [ 0.25 ] ] ];
		$this->fixture( $rows, $native );

		$adapter = $this->adapter();
		$target = $adapter->get_target_index( $adapter->prepare_target() );
		$this->assertTrue( F::seed( $target, [ [ 20, 0, 'post', [ 0.125 ] ] ] ) );
		$site_b = Test_DB::connect( $this->new_prefix() );
		$this->assertTrue( F::seed( $this->make_live( $this->adapter( $site_b ) ), [ [ 40, 0, 'post', [ 0.125 ] ] ] ) );

		F::select_path( $this->db, $native, $rows, F::vector() );
		$this->assertSame( F::hits( [ 10 => 0.25 ] ), F::registry( $this->db )->resolve()->search( F::vector() ) );
		$this->assertSame( F::hits( [ 20 => 0.125 ] ), $target->search( F::vector() ) );
		$site_b->close();
	}

	/**
	 * AC-06 and AC-20: copied stock vectors are searchable in place at float32 precision.
	 *
	 * @dataProvider paths
	 * @param bool $native Whether to use SQL ranking.
	 */
	public function test_compatible_existing_and_copied_rows( $native ) {
		$original = [ [ 10, 0, 'post', [ 0.125 ] ] ];
		$index = $this->fixture( $original, $native );
		$scan_db = new class( $this->db ) extends Mysql_Scan\DB {
			/** @var \wpdb Disposable prefixed stock connection. */
			private $connection;
			/**
			 * Bind stock scan to this test's prefix.
			 *
			 * @param \wpdb $connection Test connection.
			 */
			public function __construct( \wpdb $connection ) {
				$this->connection = $connection;
			}
			/** @return \wpdb Disposable connection. */
			public function wpdb() {
				return $this->connection;
			}
		};
		Test_DB::create_options_table( $this->db );
		$source = new Mysql_Scan\Index( $scan_db );
		$copy = [ [ 20, 0, 'post', [ 0.25000001 ] ] ];
		$this->assertTrue( F::seed( $source, $copy ) );
		$export = $source->read_post_batch( 0, 10 );
		$this->assertNotWPError( $export );
		foreach ( $export['posts'] as $post_id => $fragments ) {
			$this->assertTrue( $index->replace_post_fragments( $post_id, $fragments ) );
		}
		$this->assertTrue( F::seed( $source, [ $original[0], [ 20, 0, 'post', [ Vectors::f32( 0.25000001 ) ] ] ] ) );

		$table = $this->generation_table( $this->live );
		$before = $this->raw_rows( $table );
		F::select_path( $this->db, $native, array_merge( $original, $copy ), F::vector() );
		$options = [ 'threshold' => 0.5, 'limit' => 2 ];
		$expected = F::hits( [ 10 => 0.125, 20 => 0.25 ] );
		$this->assertSame( $expected, $source->search( F::vector(), $options ) );
		$this->assertSame( $expected, $index->search( F::vector(), $options ) );
		$this->assertSame( $before, $this->raw_rows( $table ) );
	}

	/**
	 * AC-28: strict cutoff, membership and order remain exact with colliding native scores.
	 *
	 * @dataProvider paths
	 * @param bool $native Whether to use SQL ranking.
	 */
	public function test_rounding_boundary_membership_and_order( $native ) {
		$query = F::vector();
		$rows = [ [ 10, 0, 'post', [ 0.5, 0 ] ], [ 20, 0, 'post', [ 0.4999999701976776, 0.00015 ] ] ];
		$index = $this->fixture( $rows, $native, $query );
		if ( $native && '1' === getenv( 'JET_AI_SEARCH_TEST_NATIVE_DISTANCE' ) ) {
			$table = $this->generation_table( $this->live );
			$scores = $this->db->get_results( $this->db->prepare(
				"SELECT post_id, DISTANCE(embedding, STRING_TO_VECTOR(%s), 'EUCLIDEAN') AS distance
				 FROM `$table` ORDER BY post_id",
				wp_json_encode( $query )
			), ARRAY_A );
			fwrite( STDERR, "\nAC-28 native scores: " . wp_json_encode( $scores ) . "\n" );
		}
		$variants = [ false ];
		if ( $native ) {
			$variants[] = true;
		}
		foreach ( $variants as $force_collision ) {
			F::select_path( $this->db, $native, $rows, $query, $force_collision );
			foreach ( [ [ 0.5, 2, [ 20 ] ], [ 0.51, 2, [ 20, 10 ] ], [ 0.51, 1, [ 20 ] ] ] as [ $threshold, $limit, $ids ] ) {
				$hits = $index->search( $query, [ 'threshold' => $threshold, 'limit' => $limit ] );
				$this->assertNotWPError( $hits );
				$this->assertSame( $ids, array_column( $hits, 'post_id' ) );
				foreach ( $hits as $hit ) {
					$coordinates = 10 === $hit['post_id'] ? $rows[0][3] : $rows[1][3];
					$reference = F::distance( $coordinates, $query );
					$this->assertEqualsWithDelta( $reference, $hit['distance'], max( 2 ** -149, $reference * 2 ** -23 ) );
				}
			}
		}
	}

	/** Dense scores with well-separated reference distances can be certified by SQL directly. */
	public function test_dense_sql_verification_returns_only_ranked_hits() {
		$query = array_fill( 0, Vectors::D, 0.0078125 );
		$rows = [
			[ 10, 0, 'post', array_fill( 0, Vectors::D, 0.00390625 ) ],
			[ 20, 0, 'post', array_fill( 0, Vectors::D, 0.005859375 ) ],
			[ 30, 0, 'post', array_fill( 0, Vectors::D, 0.03125 ) ],
		];
		$index = $this->fixture( $rows, true, $query );
		$hits = $index->search( $query, [ 'threshold' => 0.5, 'limit' => 1 ] );
		$this->assertNotWPError( $hits );
		$this->assertSame( [ 20 ], array_column( $hits, 'post_id' ) );
		$reference = F::distance( $rows[1][3], $query );
		$this->assertEqualsWithDelta( $reference, $hits[0]['distance'], $reference * 2 ** -23 );
		$this->assertCount( 1, preg_grep( '/DISTANCE\(/', $this->db->statements ) );
		$this->assertSame( [], $this->db->pages );
	}

	/**
	 * Fixture with one post split across the 500-row page boundary.
	 *
	 * @return array[] Ordered fragments.
	 */
	private function page_boundary() {
		$rows = [];
		for ( $ordinal = 0; $ordinal <= 500; $ordinal++ ) {
			$rows[] = [ 10, $ordinal, 'post', [ 500 === $ordinal ? 0.125 : 0.375 ] ];
		}
		$rows[] = [ 20, 0, 'post', [ 0.25 ] ];
		return $rows;
	}

}
