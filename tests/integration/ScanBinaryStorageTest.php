<?php
namespace JET_AI_Search\Tests\Integration;

use JET_AI_Search\Tests\Mysql_Test_Case;
use JET_AI_Search\Tests\Test_DB;
use JET_AI_Search\Tests\Vectors;
use JET_AI_Search\Vector_Index\Adapters\Mysql_Scan\Adapter;
use JET_AI_Search\Vector_Index\Adapters\Mysql_Scan\DB;
use JET_AI_Search\Vector_Index\Adapters\Mysql_Scan\Index;
use JET_AI_Search\Vector_Index\Switch_Job;
use JET_AI_Search\Vector_Index\Vector_Codec;

/**
 * STORE-002 float32 BLOB storage for mysql_scan: round trip, binary safety, validation, corrupt
 * rows, the stored dimension without a record, and rejection of pre-release text tables.
 */
class ScanBinaryStorageTest extends Mysql_Test_Case {

	const D = 256;

	/** @var DB */
	private $scan_db;

	/** @var Index */
	private $index;

	/** @var string */
	private $table;

	protected function set_up() {
		parent::set_up();
		$this->scan_db = new class( $this->db ) extends DB {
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
		Test_DB::create_options_table( $this->db );
		$this->index = new Index( $this->scan_db );
		$this->table = $this->prefix . 'jet_ai_embeddings_index';
	}

	/**
	 * @param  int     $post_id
	 * @param  float[] $vector
	 * @param  string  $type
	 * @return array
	 */
	private function fragment( $post_id, array $vector, $type = 'post' ) {
		return Vectors::fragment( $post_id, $type, $post_id, [ 'embedding' => $vector ] );
	}

	/**
	 * A vector whose packed bytes contain NUL, quote, backslash, percent and invalid UTF-8.
	 *
	 * @return float[]
	 */
	private function awkward_vector() {
		$words  = [ "\x00\x27\x5C\x3F", "\x5C\x00\x27\xBF", "\x25\x25\x00\x3E", "\x27\x27\x27\x3E", "\xC3\x28\x00\x3F", "\x00\x00\x00\x00", "\x5C\x5C\x80\x3F" ];
		$vector = [];
		for ( $i = 0; $i < self::D; $i++ ) {
			$vector[] = unpack( 'g', $words[ $i % count( $words ) ] )[1];
		}
		return $vector;
	}

	public function test_round_trip_is_binary_safe() {
		$vector = $this->awkward_vector();
		$this->assertTrue( $this->index->replace_post_fragments( 7, [ $this->fragment( 7, $vector ) ] ) );

		$stored = $this->db->get_var( "SELECT embedding FROM `{$this->table}` WHERE post_id = 7" );
		$this->assertSame( pack( 'g*', ...$vector ), $stored, 'The stored BLOB differs from the encoded bytes.' );
		$this->assertSame( 4 * self::D, strlen( $stored ) );

		$batch = $this->index->read_post_batch( 0, 10 );
		$this->assertSame( $vector, $batch['posts'][7][0]['embedding'] );
		$this->assertSame( self::D, $this->index->get_dimension() );

		$hits = $this->index->search( $vector, [ 'threshold' => 1e-9, 'limit' => 1 ] );
		$this->assertSame( [ [ 'post_id' => 7, 'distance' => 0.0 ] ], $hits );
	}

	public function test_values_are_float32_rounded() {
		$vector = Vectors::make( 3, self::D );
		$this->assertTrue( $this->index->replace_post_fragments( 3, [ $this->fragment( 3, $vector ) ] ) );

		$batch = $this->index->read_post_batch( 0, 10 );
		$this->assertSame( Vectors::f32_all( $vector ), $batch['posts'][3][0]['embedding'] );
		$this->assertNotSame( $vector, $batch['posts'][3][0]['embedding'] );

		// Search ranks the stored float32 values against the query as given.
		$query = Vectors::make( 4, self::D );
		$hits  = $this->index->search( $query, [ 'threshold' => 100, 'limit' => 1 ] );
		$this->assertSame( Index::distance( Vectors::f32_all( $vector ), $query ), $hits[0]['distance'] );
		$this->assertEqualsWithDelta( Index::distance( $vector, $query ), $hits[0]['distance'], 1e-6 );
	}

	/** @return array<string, array{0: callable}> */
	public function invalid_vectors() {
		return [
			'NaN'         => [ function ( &$v ) { $v[10] = NAN; } ],
			'INF'         => [ function ( &$v ) { $v[10] = INF; } ],
			'1e39'        => [ function ( &$v ) { $v[10] = 1e39; } ],
			'string'      => [ function ( &$v ) { $v[10] = '0.5'; } ],
			'null'        => [ function ( &$v ) { $v[10] = null; } ],
		];
	}

	/**
	 * @dataProvider invalid_vectors
	 * @param callable $change
	 */
	public function test_invalid_vector_is_rejected_before_any_sql( $change ) {
		$this->assertTrue( $this->index->replace_post_fragments( 1, [ $this->fragment( 1, Vectors::make( 1, self::D ) ) ] ) );
		$before = $this->db->get_results( "SELECT * FROM `{$this->table}` ORDER BY ID", ARRAY_A );

		$vector = Vectors::make( 2, self::D );
		$change( $vector );
		$queries = $this->db->num_queries;
		$result  = $this->index->replace_post_fragments( 1, [ $this->fragment( 1, $vector ) ] );

		$this->assertWPError( $result );
		$this->assertSame( 'jet_ai_search_invalid_fragment', $result->get_error_code() );
		// Only the replacement lock's GET_LOCK and RELEASE_LOCK ran: no read, record or row write.
		$this->assertSame( $queries + 2, $this->db->num_queries, 'Validation ran SQL beyond the lock.' );
		$this->assertSame( $before, $this->db->get_results( "SELECT * FROM `{$this->table}` ORDER BY ID", ARRAY_A ) );
	}

	/** @return array<string, array{0: string, 1: string}> */
	public function corrupt_blobs() {
		$nan_late = str_repeat( pack( 'g', 10.0 ), self::D - 1 ) . pack( 'g', NAN );
		$inf_late = str_repeat( pack( 'g', 10.0 ), self::D - 1 ) . pack( 'g', INF );
		return [
			'short'           => [ pack( 'g*', ...array_fill( 0, self::D - 1, 0.1 ) ), 'instead of 256' ],
			'long'            => [ pack( 'g*', ...array_fill( 0, self::D + 1, 0.1 ) ), 'instead of 256' ],
			'odd byte length' => [ str_repeat( "\x01", 4 * self::D - 2 ), 'not 256 finite' ],
			'NaN late'        => [ $nan_late, 'not 256 finite' ],
			'infinity late'   => [ $inf_late, 'not 256 finite' ],
			'JSON text'       => [ wp_json_encode( array_fill( 0, self::D, 0.1 ) ), '' ],
		];
	}

	/**
	 * @dataProvider corrupt_blobs
	 * @param string $blob
	 * @param string $message Expected message fragment.
	 */
	public function test_corrupt_blob_fails_export_and_search( $blob, $message ) {
		$this->assertTrue( $this->index->replace_post_fragments( 1, [ $this->fragment( 1, array_fill( 0, self::D, 0.0 ) ) ] ) );
		$this->assertTrue( $this->index->replace_post_fragments( 2, [ $this->fragment( 2, array_fill( 0, self::D, 0.0 ) ) ] ) );
		$this->db->query( $this->db->prepare( "UPDATE `{$this->table}` SET embedding = %s WHERE post_id = 2", $blob ) );

		foreach ( [
			'export' => $this->index->read_post_batch( 0, 10 ),
			'search' => $this->index->search( array_fill( 0, self::D, 0.0 ), [ 'threshold' => 0.5, 'limit' => 10 ] ),
		] as $path => $result ) {
			$this->assertWPError( $result, $path );
			$this->assertSame( 'jet_ai_search_malformed_vector', $result->get_error_code(), $path );
			$this->assertStringContainsString( 'post 2 ', $result->get_error_message(), $path );
			$this->assertStringContainsString( $message, $result->get_error_message(), $path );
		}
	}

	public function test_dimension_without_record_comes_from_rows() {
		$this->assertNull( $this->index->get_dimension(), 'A missing table is unbound.' );
		$this->assertTrue( $this->index->replace_post_fragments( 1, [ $this->fragment( 1, Vectors::make( 1, 768 ) ) ] ) );
		$this->assertTrue( $this->index->clear() );
		$this->assertNull( $this->index->get_dimension(), 'An empty table is unbound.' );

		$this->assertTrue( $this->index->replace_post_fragments( 1, [ $this->fragment( 1, Vectors::make( 1, 768 ) ) ] ) );
		$this->db->query( $this->db->prepare( "DELETE FROM {$this->db->options} WHERE option_name = %s", Index::RECORD_OPTION ) );
		$options = $this->db->get_var( "SELECT COUNT(*) FROM {$this->db->options}" );

		$this->assertSame( 768, $this->index->get_dimension() );
		$this->assertSame( $options, $this->db->get_var( "SELECT COUNT(*) FROM {$this->db->options}" ), 'Reading wrote the record.' );

		// The next replacement records the stored D and rejects another length.
		$this->assertWPError( $this->index->replace_post_fragments( 2, [ $this->fragment( 2, Vectors::make( 2, 512 ) ) ] ) );
		$this->assertTrue( $this->index->replace_post_fragments( 2, [ $this->fragment( 2, Vectors::make( 2, 768 ) ) ] ) );
		$this->assertSame( 768, $this->index->get_dimension() );
	}

	public function test_dimension_inference_error_identifies_the_corrupt_post() {
		$this->assertTrue( $this->index->replace_post_fragments( 42, [ $this->fragment( 42, Vectors::make( 1, self::D ) ) ] ) );
		$this->db->query( $this->db->prepare( "DELETE FROM {$this->db->options} WHERE option_name = %s", Index::RECORD_OPTION ) );
		$this->assertSame( 1, $this->db->update( $this->table, [ 'embedding' => pack( 'g*', 0.1, 0.2, 0.3 ) ], [ 'post_id' => 42 ] ) );

		$this->assertWPError( $this->index->get_dimension() );
		$error = $this->index->read_post_batch( 0, 1 );
		$this->assertWPError( $error );
		$this->assertSame( 'jet_ai_search_malformed_vector', $error->get_error_code() );
		$this->assertSame( 42, $error->get_error_data()['post_id'] );
		$this->assertStringStartsWith( 'Post #42 could not be copied:', Switch_Job::copy_failure_message( $error ) );
	}

	public function test_schema_and_probe() {
		$this->assertTrue( $this->index->replace_post_fragments( 1, [ $this->fragment( 1, array_fill( 0, self::D, 0.0 ) ) ] ) );
		$column = $this->db->get_row( "SHOW COLUMNS FROM `{$this->table}` LIKE 'embedding'", ARRAY_A );
		$this->assertSame( 'mediumblob', strtolower( $column['Type'] ) );
		$this->assertSame( 'NO', $column['Null'] );

		$adapter = new class( $this->scan_db ) extends Adapter {
			/** @var DB */
			private $fixture;

			/** @param DB $db */
			public function __construct( DB $db ) {
				$this->fixture = $db;
			}

			/** @return DB */
			public function db() {
				return $this->fixture;
			}
		};
		$this->assertTrue( $adapter->probe()['supported'] );

		// These legacy JSON bytes would decode as a finite float32 vector of the recorded dimension.
		$values    = array_fill( 0, self::D, 0.1 );
		$values[0] = -1;
		$json      = wp_json_encode( $values );
		$this->assertSame( 4 * self::D, strlen( $json ) );
		$decoded = Vector_Codec::decode( $json, self::D );
		$this->assertNotNull( $decoded );

		$this->assertNotFalse( $this->db->query( "ALTER TABLE `{$this->table}` MODIFY embedding LONGTEXT" ) );
		$this->assertSame( 1, $this->db->update( $this->table, [ 'embedding' => $json ], [ 'post_id' => 1 ] ) );

		foreach ( [ $this->index->search( $decoded ), $this->index->read_post_batch( 0, 10 ) ] as $result ) {
			$this->assertWPError( $result );
			$this->assertStringContainsString( 'Drop the table', $result->get_error_message() );
		}

		$probe = $adapter->probe();
		$this->assertFalse( $probe['supported'] );
		$this->assertStringContainsString( 'Drop the table', $probe['reason'] );
	}

	public function test_codec_matches_planes_encoding() {
		$vector = Vectors::make( 9, self::D );
		$bytes  = Vector_Codec::encode( $vector, self::D );
		$this->assertSame( \JET_AI_Search\Vector_Index\Adapters\Sqlite_Buckets\Planes::encode( $vector, self::D ), $bytes );
		$this->assertSame( Vectors::f32_all( $vector ), Vector_Codec::decode( $bytes, self::D ) );
		$this->assertSame( Vectors::f32_all( $vector ), array_values( Vector_Codec::decode_unchecked( $bytes, self::D ) ) );
		$this->assertSame( 1, array_key_first( Vector_Codec::decode_unchecked( $bytes, self::D ) ) );
		$this->assertNull( Vector_Codec::encode( $vector, self::D + 1 ) );
		$this->assertNull( Vector_Codec::decode( $bytes . 'x', self::D ) );
	}

}
