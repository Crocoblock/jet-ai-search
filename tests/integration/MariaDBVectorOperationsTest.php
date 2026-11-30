<?php
namespace JET_AI_Search\Tests\Integration;

use JET_AI_Search\Tests\MariaDB_Vector_Test_Case;
use JET_AI_Search\Tests\Search_Wpdb;
use JET_AI_Search\Tests\Test_DB;
use JET_AI_Search\Tests\Vectors;

/**
 * STORE-004 storage through a resolved strategy on disposable MariaDB.
 *
 * @group mariadb-vector
 */
class MariaDBVectorOperationsTest extends MariaDB_Vector_Test_Case {

	/** AC-10 and AC-14: replacement assigns new rows and deletion touches only one post. */
	public function test_ac10_ac14_replacement_and_deletion() {
		$index = $this->make_live();
		$table = $this->generation_table( 1 );
		$post_11 = Vectors::set( 11, 'page', 2, 11 );
		$this->assertTrue( $index->replace_post_fragments( 11, $post_11 ) );
		$previous = [];
		foreach ( [ 3, 2, 4 ] as $count ) {
			$set = Vectors::set( 10, 'post', $count, $count );
			$this->assertTrue( $index->replace_post_fragments( 10, $set ) );
			$this->assertPostHolds( $index, 10, $set );
			$rows = array_slice( $this->raw_rows( $table ), 0, $count );
			$this->assertSame( range( 0, $count - 1 ), array_map( 'intval', array_column( $rows, 'ordinal' ) ) );
			$ids = array_column( $rows, 'id' );
			$this->assertSame( [], array_values( array_intersect( $previous, $ids ) ) );
			$previous = $ids;
		}
		$this->assertTrue( $index->replace_post_fragments( 10, [] ) );
		$this->assertSame( [ 11 ], array_keys( $index->read_post_batch( 0, 5 )['posts'] ) );
		$this->assertPostHolds( $index, 11, $post_11 );
		$this->assertTrue( $index->delete_post( 10 ) );
		$this->assertTrue( $index->delete_post( 10 ) );
		$this->assertPostHolds( $index, 11, $post_11 );
	}

	/** AC-12, AC-13, AC-22: preflight invalid input and roll back partial storage failures. */
	public function test_ac12_ac13_validate_or_rollback() {
		$db = Test_DB::connect( $this->prefix, null, Search_Wpdb::class );
		$index = $this->make_live( $this->adapter( $db ) );
		$set = Vectors::set( 10, 'post', 3, 10 );
		$this->assertTrue( $index->replace_post_fragments( 10, $set ) );
		$this->assertTrue( $index->replace_post_fragments( 11, Vectors::set( 11, 'page', 2, 11 ) ) );
		$before = $this->raw_rows( $this->generation_table( 1 ) );
		$fragment = Vectors::fragment( 10, 'post', 100 );
		$bad = [];
		foreach ( [ NAN, INF, -INF, 1e39, 'bad', '0.1' ] as $value ) {
			$bad[] = array_replace( $fragment, [ 'embedding' => array_replace( $fragment['embedding'], [ $value ] ) ] );
		}
		$bad[] = array_replace( $fragment, [ 'embedding' => array_slice( $fragment['embedding'], 1 ) ] );
		$bad[] = array_replace( $fragment, [ 'embedding' => array_merge( $fragment['embedding'], [ 0 ] ) ] );
		$bad[] = array_diff_key( $fragment, [ 'embedding' => true ] );
		$bad[] = array_replace( $fragment, [ 'source' => '' ] );
		$bad[] = array_replace( $fragment, [ 'source' => str_repeat( 'x', 65 ) ] );
		$db->statements = [];
		foreach ( $bad as $input ) {
			$error = $index->replace_post_fragments( 10, [ $fragment, $input ] );
			$this->assertWPError( $error );
			self::assertSafeMessage( $error->get_error_message() );
		}
		foreach ( [ 0, -10, 10.5, '10x' ] as $id ) {
			$this->assertWPError( $index->replace_post_fragments( $id, [ $fragment ] ) );
		}
		$this->assertSame( [], $db->statements );
		$this->assertSame( $before, $this->raw_rows( $this->generation_table( 1 ) ) );

		$db->fail_on( '/\bINSERT INTO.*_g1\b/is', 2 );
		$this->assertDatabaseFailure( $index->replace_post_fragments( 10, Vectors::set( 10, 'post', 3, 20 ) ), 1 );
		$this->assertSame( $before, $this->raw_rows( $this->generation_table( 1 ) ) );
		$oversized_norm = array_replace( $fragment, [ 'embedding' => array_replace( $fragment['embedding'], [ 1e20 ] ) ] );
		$this->assertDatabaseFailure( $index->replace_post_fragments( 10, [ $fragment, $oversized_norm ] ), 1 );
		$this->assertSame( $before, $this->raw_rows( $this->generation_table( 1 ) ) );
	}

	/** AC-15, AC-16: distinct counts, clear with the index intact, and query errors. */
	public function test_ac15_ac16_counts_and_clear() {
		$db = Test_DB::connect( $this->prefix, null, Search_Wpdb::class );
		$adapter = $this->adapter( $db );
		$index = $this->make_live( $adapter );
		$this->assertSame( [], $index->count_indexed_posts_by_type() );
		foreach ( [ 10 => [ 'post', 3 ], 11 => [ 'post', 1 ], 12 => [ 'page', 2 ] ] as $post_id => list( $type, $count ) ) {
			$this->assertTrue( $index->replace_post_fragments( $post_id, Vectors::set( $post_id, $type, $count, $post_id ) ) );
		}
		$this->assertEquals( [ 'post' => 2, 'page' => 1 ], $index->count_indexed_posts_by_type() );
		$db->fail_on( '/SELECT.*COUNT\(DISTINCT/is' );
		$this->assertDatabaseFailure( $index->count_indexed_posts_by_type(), 1 );
		$db->fail_on( '/^DELETE.*LIMIT/is' );
		$this->assertDatabaseFailure( $index->clear(), 1 );
		$this->assertTrue( $index->clear() );
		$this->assertSame( [], $index->count_indexed_posts_by_type() );
		$this->assertEuclideanTable( $this->generation_table( 1 ) );
		$this->assertSame( 'ready', $adapter->get_target_status( 1 )['status'] );
		$set = Vectors::set( 10, 'post', 2, 5 );
		$this->assertTrue( $index->replace_post_fragments( 10, $set ) );
		$this->assertPostHolds( $index, 10, $set );
	}

	/** AC-17, AC-21: export all pages with exact float32 coordinates and untouched metadata. */
	public function test_ac17_ac21_export_pages_and_original_bytes() {
		$index = $this->make_live();
		$this->assertSame( [ 'posts' => [], 'next_cursor' => 0, 'done' => true ], $index->read_post_batch( 0, 2 ) );
		$special = "quote'\"\\;--\0 Eșantion ♫";
		$contents = [];
		foreach ( [ 3 => 2, 5 => 1, 8 => 3, 13 => 2, 21 => 1 ] as $post_id => $count ) {
			$set = Vectors::set( $post_id, 'post', $count, $post_id );
			$set[0]['embedding'] = array_replace( $set[0]['embedding'], [ 0.1, 1 / 3, 1.0000001 ] );
			$set[0]['post_title'] = $special;
			$set[0]['post_url'] .= $special;
			$set[0]['fragment'] .= $special;
			$contents[ $post_id ] = $set;
			$this->assertTrue( $index->replace_post_fragments( $post_id, $set ) );
		}
		foreach ( [ 0 => [ [ 3, 5 ], 5, false ], 5 => [ [ 8, 13 ], 13, false ], 13 => [ [ 21 ], 21, true ], 21 => [ [], 21, true ] ] as $cursor => list( $ids, $next, $done ) ) {
			$batch = $index->read_post_batch( $cursor, 2 );
			$this->assertNotWPError( $batch );
			$this->assertSame( $ids, array_keys( $batch['posts'] ) );
			$this->assertSame( $next, $batch['next_cursor'] );
			$this->assertSame( $done, $batch['done'] );
			foreach ( $ids as $id ) {
				$this->assertFragmentsEqual( $batch['posts'][ $id ], $contents[ $id ], $id );
			}
		}
	}

	/** AC-18: corrupt rows fail the entire export and identify the affected post. */
	public function test_ac18_corrupt_rows_fail_the_batch() {
		$db = Test_DB::connect( $this->prefix, null, MariaDB_Vector_Corrupt_Wpdb::class );
		$index = $this->make_live( $this->adapter( $db ) );
		$this->assertTrue( $index->replace_post_fragments( 3, Vectors::set( 3, 'post', 2, 3 ) ) );
		$set = Vectors::set( 8, 'page', 2, 8 );
		$table = $this->generation_table( 1 );
		foreach ( [ 'post_title', 'fragment', 'source' ] as $column ) {
			$this->assertTrue( $index->replace_post_fragments( 8, $set ) );
			$this->assertSame( 1, $this->db->query( "UPDATE `$table` SET `$column` = NULL WHERE post_id = 8 AND ordinal = 1" ), $this->db->last_error );
			$error = $index->read_post_batch( 0, 2 );
			$this->assertWPError( $error );
			$this->assertStringContainsString( '8', $error->get_error_message() );
		}

		$this->assertTrue( $index->replace_post_fragments( 8, $set ) );
		foreach ( [ bin2hex( pack( 'g', 0.5 ) ), bin2hex( pack( 'g', NAN ) ) . str_repeat( '0', ( Vectors::D - 1 ) * 8 ) ] as $corrupt ) {
			$db->corrupt_embedding = $corrupt;
			$error = $index->read_post_batch( 0, 2 );
			$this->assertWPError( $error );
			$this->assertStringContainsString( '8', $error->get_error_message() );
		}
	}

	/** AC-20: identical post IDs in separate sites and generations remain isolated. */
	public function test_ac20_isolate_sites_and_generations() {
		$adapter = $this->adapter();
		$a = $this->make_live( $adapter );
		$staging = $adapter->get_target_index( $this->prepare( $adapter ) );
		$b = $this->make_live( $this->adapter( Test_DB::connect( $this->new_prefix() ) ) );
		$a_set = Vectors::set( 10, 'post', 1, 1 );
		$staging_set = Vectors::set( 10, 'page', 2, 2 );
		$b_set = Vectors::set( 10, 'page', 3, 3 );
		$this->assertTrue( $a->replace_post_fragments( 10, $a_set ) );
		$this->assertTrue( $staging->replace_post_fragments( 10, $staging_set ) );
		$this->assertTrue( $b->replace_post_fragments( 10, $b_set ) );
		$this->assertTrue( $a->replace_post_fragments( 10, $a_set ) );
		$this->assertSame( [ 'post' => 1 ], $a->count_indexed_posts_by_type() );
		$this->assertPostHolds( $a, 10, $a_set );
		$this->assertTrue( $a->delete_post( 10 ) );
		$this->assertSame( [], $a->read_post_batch( 0, 10 )['posts'] );
		$this->assertTrue( $a->replace_post_fragments( 10, $a_set ) );
		$this->assertTrue( $a->clear() );
		$this->assertPostHolds( $staging, 10, $staging_set );
		$this->assertPostHolds( $b, 10, $b_set );
	}
}

/** Substitute bytes only on export, since MariaDB rejects malformed native vectors. */
class MariaDB_Vector_Corrupt_Wpdb extends Search_Wpdb {

	/** @var string|null Hex of the bytes to inject into one returned row. */
	public $corrupt_embedding;

	/**
	 * Replace the returned vector of one test fragment after SQL has executed.
	 *
	 * @param string $query Prepared SQL.
	 * @return int|bool Original statement result.
	 */
	public function query( $query ) {
		$result = parent::query( $query );
		if ( $this->corrupt_embedding && preg_match( '/^SELECT.*HEX\(.*embedding/is', $query ) ) {
			foreach ( $this->last_result as $row ) {
				if ( 8 === (int) $row->post_id && 1 === (int) $row->ordinal ) {
					$row->embedding = $this->corrupt_embedding;
				}
			}
		}
		return $result;
	}
}
