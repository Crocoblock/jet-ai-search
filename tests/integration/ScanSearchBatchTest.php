<?php
namespace JET_AI_Search\Tests\Integration;

use JET_AI_Search\Tests\Mysql_Test_Case;
use JET_AI_Search\Tests\Test_DB;
use JET_AI_Search\Vector_Index\Adapters\Mysql_Scan\DB;
use JET_AI_Search\Vector_Index\Adapters\Mysql_Scan\Index;
use JET_AI_Search\Vector_Index\Vector_Codec;
use JET_AI_Search\Tests\Vectors;

/**
 * Counts the keyset pages mysql_scan search reads.
 */
class Scan_Page_Counting_Wpdb extends \wpdb {

	/** @var string[] Search page statements in order. */
	public $pages = [];

	/** @var callable|null Runs after the first 500-row page. */
	public $after_first_page;

	/**
	 * @param  string $query
	 * @return int|bool
	 */
	public function query( $query ) {
		$result = parent::query( $query );
		if ( 0 === strpos( ltrim( $query ), 'SELECT ID, post_id, embedding' ) ) {
			$this->pages[] = $query;
			if ( $this->after_first_page && str_contains( $query, 'WHERE ID > 0 ' ) && str_ends_with( $query, 'LIMIT ' . Index::SEARCH_BATCH ) ) {
				$callback = $this->after_first_page;
				$this->after_first_page = null;
				$callback();
			}
		}
		return $result;
	}

}

/**
 * SEARCH-002 keyset-paged scan: the same hits as the former single full read, across page
 * boundaries, with the post-type filter, deduplication, the strict threshold and the limit.
 */
class ScanSearchBatchTest extends Mysql_Test_Case {

	const D = 256;

	/** @var Index */
	private $index;

	/** @var float[] */
	private $query;

	protected function set_up() {
		parent::set_up();

		$this->db = Test_DB::connect( $this->prefix, null, Scan_Page_Counting_Wpdb::class );
		Test_DB::create_options_table( $this->db );
		$this->index = $this->scan_index( $this->db );
		$this->query = array_fill( 0, self::D, 0.0 );
		$this->seed();
	}

	private function scan_index( \wpdb $connection ) {
		$db = new class( $connection ) extends DB {
			/** @var \wpdb */
			private $connection;

			/** @param \wpdb $db */
			public function __construct( \wpdb $db ) {
				$this->connection = $db;
			}

			/** @return \wpdb */
			public function wpdb() {
				return $this->connection;
			}
		};

		return new Index( $db );
	}

	/**
	 * 1,201 fragments (two full pages and a partial page): post P has fragments at P and P + 600, so most
	 * posts are split across pages; some vectors repeat to create ties.
	 */
	private function seed() {
		// The first write creates the table and records D.
		$this->assertTrue( $this->index->replace_post_fragments( 1, [ $this->fragment( 1, 'post', $this->vector( 1 ) ) ] ) );

		$table  = $this->prefix . 'jet_ai_embeddings_index';
		$values = [];
		for ( $row = 2; $row <= 1201; $row++ ) {
			$post_id  = $row > 600 ? $row - 600 : $row;
			$type     = 0 === $post_id % 3 ? 'page' : 'post';
			$values[] = $this->db->prepare( '(%d, %s, %s, %s, %s, %s)', $post_id, $type, "Post $post_id", "https://example.org/?p=$post_id", "Fragment $row", pack( 'g*', ...$this->vector( $row ) ) );
			if ( 200 === count( $values ) || 1201 === $row ) {
				$this->assertNotFalse( $this->db->query( "INSERT INTO `$table` (post_id, source, post_title, post_url, fragment, embedding) VALUES " . implode( ', ', $values ) ) );
				$values = [];
			}
		}
		$this->assertSame( '1201', (string) $this->db->get_var( "SELECT COUNT(*) FROM `$table`" ) );
		$this->assertSame( '1201', (string) $this->db->get_var( "SELECT MAX(ID) FROM `$table`" ) );
	}

	/**
	 * Deterministic vector of row $row. Rows 700–709 copy rows 100–109 (the same posts) and rows
	 * 1150–1159 copy rows 120–129 (other posts, other pages); row 50 is exactly 0.5 from the zero query.
	 *
	 * @param  int $row
	 * @return float[]
	 */
	private function vector( $row ) {
		if ( $row >= 700 && $row < 710 ) {
			$row -= 600;
		} elseif ( $row >= 1150 && $row < 1160 ) {
			// Posts 550–559 tie with posts 120–129 on the first page.
			$row -= 1030;
		}
		$vector = $this->query;
		if ( 50 === $row ) {
			$vector[0] = 0.5;
			return $vector;
		}
		mt_srand( $row );
		$scale = 0.01 + ( $row % 17 ) * 0.0025;
		for ( $i = 0; $i < self::D; $i++ ) {
			$vector[ $i ] = ( mt_rand() / mt_getrandmax() * 2 - 1 ) * $scale;
		}
		mt_srand();
		return $vector;
	}

	/**
	 * @param  int     $post_id
	 * @param  string  $type
	 * @param  float[] $vector
	 * @return array
	 */
	private function fragment( $post_id, $type, array $vector ) {
		return [
			'post_id'    => $post_id,
			'post_title' => "Post $post_id",
			'post_url'   => "https://example.org/?p=$post_id",
			'fragment'   => "Fragment of $post_id",
			'source'     => $type,
			'embedding'  => $vector,
		];
	}

	/**
	 * The former algorithm: one read in row order, full distances, stable sort, first hit per post.
	 *
	 * @param  array $options
	 * @return array
	 */
	private function reference( array $options ) {
		$table = $this->prefix . 'jet_ai_embeddings_index';
		$rows  = $this->db->get_results( "SELECT ID, post_id, source, embedding FROM `$table` ORDER BY ID" );
		$matches = [];
		foreach ( $rows as $row ) {
			if ( ! empty( $options['post_types'] ) && ! in_array( $row->source, $options['post_types'], true ) ) {
				continue;
			}
			$distance = Index::distance( Vector_Codec::decode( $row->embedding, self::D ), $this->query );
			if ( $distance < $options['threshold'] ) {
				$matches[] = [ 'post_id' => (int) $row->post_id, 'distance' => $distance ];
			}
		}
		usort( $matches, function ( $a, $b ) {
			return $a['distance'] <=> $b['distance'];
		} );
		$hits = [];
		$seen = [];
		foreach ( $matches as $match ) {
			if ( isset( $seen[ $match['post_id'] ] ) ) {
				continue;
			}
			$seen[ $match['post_id'] ] = true;
			$hits[] = $match;
			if ( $options['limit'] && count( $hits ) >= $options['limit'] ) {
				break;
			}
		}
		return $hits;
	}

	/** @return array<string, array{0: array}> */
	public function option_cases() {
		return [
			'all types, limit 10'   => [ [ 'threshold' => 0.5, 'limit' => 10 ] ],
			'all types, unlimited'  => [ [ 'threshold' => 0.5, 'limit' => 0 ] ],
			'tight threshold'       => [ [ 'threshold' => 0.25, 'limit' => 0 ] ],
			'page filter'           => [ [ 'threshold' => 0.5, 'limit' => 0, 'post_types' => [ 'page' ] ] ],
			'post filter, limit 25' => [ [ 'threshold' => 0.5, 'limit' => 25, 'post_types' => [ 'post' ] ] ],
			'nothing qualifies'     => [ [ 'threshold' => 0.01, 'limit' => 10 ] ],
		];
	}

	/**
	 * @dataProvider option_cases
	 * @param array $options
	 */
	public function test_paged_scan_matches_full_scan( array $options ) {
		$expected = $this->reference( $options );
		if ( $options['threshold'] > 0.01 ) {
			$this->assertGreaterThan( 5, count( $expected ), 'The fixture yields too few hits to compare.' );
		} else {
			$this->assertSame( [], $expected );
		}
		$this->db->pages = [];

		$hits = $this->index->search( $this->query, $options );

		$this->assertSame( $expected, $hits );

		// Eligible rows: 1,201 in all, 400 pages and 801 posts. A large scan reads the first page
		// again after the lookahead, then continues after the last ID read.
		$eligible = empty( $options['post_types'] ) ? 1201 : ( 'page' === $options['post_types'][0] ? 400 : 801 );
		$paged = $eligible > Index::SEARCH_BATCH;
		$this->assertCount( $paged ? intdiv( $eligible, Index::SEARCH_BATCH ) + 2 : 1, $this->db->pages );
		$this->assertStringContainsString( 'ID > 0 ', $this->db->pages[0] );
		if ( $paged ) {
			$this->assertStringContainsString( 'ID > 0 ', $this->db->pages[1] );
		}
		foreach ( $this->db->pages as $i => $page ) {
			$this->assertStringEndsWith( 'ORDER BY ID ASC LIMIT ' . ( Index::SEARCH_BATCH + ( 0 === $i ? 1 : 0 ) ), $page );
			if ( ! empty( $options['post_types'] ) ) {
				$this->assertStringContainsString( "`source` IN ('" . $options['post_types'][0] . "')", $page );
			}
		}
		if ( 1201 === $eligible ) {
			$this->assertStringContainsString( 'ID > 1000 ', $this->db->pages[3] );
		}
	}

	public function test_paged_scan_uses_one_snapshot_during_a_replacement() {
		$options = [ 'threshold' => 0.01 ];
		$table   = $this->prefix . 'jet_ai_embeddings_index';
		$this->assertSame( 1, $this->db->update( $table, [ 'embedding' => pack( 'g*', ...$this->query ) ], [ 'ID' => 601 ] ) );
		$this->assertNotFalse( $this->db->query( 'SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED' ) );

		$writer_db = Test_DB::connect( $this->prefix );
		try {
			$writer = $this->scan_index( $writer_db );
			$vector = $this->query;
			$vector[0] = 0.005;
			$this->db->after_first_page = function () use ( $writer, $vector ) {
				$this->assertTrue( $writer->replace_post_fragments( 1, [ $this->fragment( 1, 'post', $vector ) ] ) );
			};

			$this->assertSame( [ [ 'post_id' => 1, 'distance' => 0.0 ] ], $this->index->search( $this->query, $options ) );
			$this->assertSame( [ [ 'post_id' => 1, 'distance' => Vectors::f32( 0.005 ) ] ], $this->index->search( $this->query, $options ) );
			$this->assertSame( 'READ-COMMITTED', $this->db->get_var( 'SELECT @@transaction_isolation' ) );
		} finally {
			$writer_db->close();
		}
	}

	public function test_large_scan_joins_the_caller_transaction() {
		$options = [ 'threshold' => 0.01 ];
		$table   = $this->prefix . 'jet_ai_embeddings_index';
		$vector  = pack( 'g*', ...$this->query );
		$this->assertNotFalse( $this->db->query( 'START TRANSACTION' ) );
		try {
			$this->assertSame( 1, $this->db->update( $table, [ 'embedding' => $vector ], [ 'ID' => 601 ] ) );
			$this->assertSame( [ [ 'post_id' => 1, 'distance' => 0.0 ] ], $this->index->search( $this->query, $options ) );
			$this->assertCount( 2, $this->db->pages );
			$this->assertStringEndsWith( 'ORDER BY ID ASC', $this->db->pages[1] );
			$this->assertSame( $vector, $this->db->get_var( "SELECT embedding FROM `$table` WHERE ID = 601" ) );
		} finally {
			$this->db->query( 'ROLLBACK' );
		}
		$this->assertSame( [], $this->index->search( $this->query, $options ) );
	}

	public function test_non_innodb_table_is_scanned_in_one_read() {
		$table = $this->prefix . 'jet_ai_embeddings_index';
		$this->assertNotFalse( $this->db->query( "ALTER TABLE `$table` ENGINE=MyISAM" ) );
		$options = [ 'threshold' => 0.5, 'limit' => 10 ];

		$this->assertSame( $this->reference( $options ), $this->index->search( $this->query, $options ) );
		$this->assertCount( 2, $this->db->pages );
		$this->assertStringEndsWith( 'ORDER BY ID ASC', $this->db->pages[1] );
	}

	public function test_dedupe_ties_and_boundary_across_pages() {
		$hits = $this->index->search( $this->query, [ 'threshold' => 0.5, 'limit' => 0 ] );

		$ids = array_column( $hits, 'post_id' );
		$this->assertSame( array_values( array_unique( $ids ) ), $ids, 'A post appears twice.' );
		foreach ( $hits as $i => $hit ) {
			$this->assertLessThan( 0.5, $hit['distance'] );
			if ( $i ) {
				$this->assertGreaterThanOrEqual( $hits[ $i - 1 ]['distance'], $hit['distance'] );
			}
		}

		// Row 50 lies exactly at 0.5: excluded, so post 50 ranks by its row 650 on another page.
		$far  = Index::distance( Vectors::f32_all( $this->vector( 650 ) ), $this->query );
		$this->assertLessThan( 0.5, $far );
		$this->assertContains( [ 'post_id' => 50, 'distance' => $far ], $hits );
		$this->assertNotContains( 0.5, array_column( $hits, 'distance' ) );

		// Just above 0.5, row 50 is post 50's best fragment.
		$at = $this->index->search( $this->query, [ 'threshold' => 0.5000001, 'limit' => 0 ] );
		$this->assertContains( [ 'post_id' => 50, 'distance' => min( 0.5, $far ) ], $at );

		// Rows 700–709 (posts 100–109) copy rows 100–109 (the same posts): each post once.
		$counts = array_count_values( array_column( $at, 'post_id' ) );
		$this->assertSame( [ 1 ], array_values( array_unique( $counts ) ) );

		// Equal distances keep row order: post 120 (row 120) before post 550 (row 1150).
		$ids = array_column( $at, 'post_id' );
		$this->assertSame( Index::distance( Vectors::f32_all( $this->vector( 120 ) ), $this->query ), Index::distance( Vectors::f32_all( $this->vector( 1150 ) ), $this->query ) );
		if ( in_array( 550, $ids, true ) ) {
			$this->assertLessThan( array_search( 550, $ids, true ), array_search( 120, $ids, true ) );
		}
	}

	public function test_page_reading_error_is_reported() {
		$this->db->suppress_errors( true );
		$this->db->query( 'DROP TABLE `' . $this->prefix . 'jet_ai_embeddings_index`' );
		$result = $this->index->search( $this->query, [ 'threshold' => 0.5, 'limit' => 10 ] );
		$this->assertWPError( $result );
		$this->assertSame( 'jet_ai_search_index_db_error', $result->get_error_code() );
	}

	public function test_length_mismatch_on_a_later_page_is_reported() {
		$table = $this->prefix . 'jet_ai_embeddings_index';
		$this->db->query( $this->db->prepare( "UPDATE `$table` SET embedding = %s WHERE ID = 1100", pack( 'g*', 0.1, 0.2 ) ) );
		$result = $this->index->search( $this->query, [ 'threshold' => 0.5, 'limit' => 10 ] );
		$this->assertWPError( $result );
		$this->assertSame( 'jet_ai_search_malformed_vector', $result->get_error_code() );
		$this->assertNotFalse( $this->db->query( 'SET TRANSACTION READ WRITE' ), 'The scan left a transaction open.' );
	}

}
