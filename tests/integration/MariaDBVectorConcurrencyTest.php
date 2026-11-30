<?php
namespace JET_AI_Search\Tests\Integration;

use JET_AI_Search\Tests\MariaDB_Vector_Test_Case;
use JET_AI_Search\Tests\Search_Wpdb;
use JET_AI_Search\Tests\Test_DB;
use JET_AI_Search\Tests\Vectors;

/**
 * STORE-004 consistency across two independent WordPress database connections.
 *
 * @group mariadb-vector
 */
class MariaDBVectorConcurrencyTest extends MariaDB_Vector_Test_Case {

	/**
	 * Start a second-process writer and wait until its connection reaches the barrier.
	 *
	 * @param string $mode Replace once or alternate between sets.
	 * @param int $count Number of fragments to replace once.
	 * @param int $seed Deterministic seed for the replacement.
	 * @param int $rounds Number of commits when alternating.
	 * @return array Process and its standard input, output and error pipes.
	 */
	private function worker( $mode, $count, $seed, $rounds = 1 ) {
		$args = [ PHP_BINARY, dirname( __DIR__ ) . '/bin/race-worker.php', $this->prefix, $mode, '10', (string) $count, (string) $seed, 'barrier', (string) $rounds, 'mariadb_vector' ];
		$process = proc_open( $args, [ [ 'pipe', 'r' ], [ 'pipe', 'w' ], [ 'pipe', 'w' ] ], $pipes, null, [ 'WP_TESTS_SKIP_INSTALL' => '1' ] + getenv() );
		$this->assertIsResource( $process );
		stream_set_timeout( $pipes[1], 10 );
		$this->assertSame( "READY\n", fgets( $pipes[1] ) );
		return [ $process, $pipes ];
	}

	/**
	 * Release one worker's barrier.
	 *
	 * @param array $worker Process and pipes.
	 */
	private function release( array $worker ) {
		fwrite( $worker[1][0], "go\n" );
		fclose( $worker[1][0] );
	}

	/**
	 * Read and validate the writer's result and release its process resources.
	 *
	 * @param array $worker Started worker.
	 * @return mixed Decoded worker result.
	 */
	private function finish( array $worker ) {
		list( $process, $pipes ) = $worker;
		$out = stream_get_contents( $pipes[1] );
		$err = stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		proc_close( $process );
		$this->assertSame( 1, preg_match( '/^RESULT:(.*)$/m', $out, $matched ), "Worker: $out\n$err" );
		return json_decode( $matched[1], true );
	}

	/** AC-11: two first inserts both succeed, with one whole winning set in each of 20 races. */
	public function test_ac11_concurrent_replacement() {
		$index = $this->make_live();
		$sets = [ 2 => Vectors::set( 10, 'post', 2, 100 ), 4 => Vectors::set( 10, 'post', 4, 200 ) ];
		for ( $i = 0; $i < 20; ++$i ) {
			$this->assertTrue( $index->delete_post( 10 ) );
			$b = $this->worker( 'replace', 2, 100 );
			$c = $this->worker( 'replace', 4, 200 );
			$this->release( $b );
			$this->release( $c );
			$b_result = $this->finish( $b );
			$c_result = $this->finish( $c );
			$this->assertTrue( $b_result, wp_json_encode( $b_result ) );
			$this->assertTrue( $c_result, wp_json_encode( $c_result ) );
			$batch = $index->read_post_batch( 9, 1 );
			$this->assertNotWPError( $batch );
			$count = count( $batch['posts'][10] );
			$this->assertArrayHasKey( $count, $sets );
			$this->assertFragmentsEqual( $batch['posts'][10], $sets[ $count ], 10 );
			$this->assertSame( range( 0, $count - 1 ), array_map( 'intval', array_column( $this->raw_rows( $this->generation_table( 1 ) ), 'ordinal' ) ) );
		}
	}

	/** AC-19: the exporter sees one consistent post across a forced and repeated writer commit. */
	public function test_ac19_consistent_export_across_connections() {
		$reader = Test_DB::connect( $this->prefix, null, MariaDB_Vector_Interleaving_Wpdb::class );
		$index = $this->make_live( $this->adapter( $reader ) );
		$writer = $this->adapter()->create_index();
		$a = Vectors::set( 10, 'post', 3, 300 );
		$b = Vectors::set( 10, 'post', 2, 400 );
		$this->assertTrue( $writer->replace_post_fragments( 10, $a ) );
		$this->assertNotFalse( $reader->query( 'SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED' ) );
		$reader->after_post_ids = function () use ( $writer, $b ) {
			$this->assertTrue( $writer->replace_post_fragments( 10, $b ) );
		};
		$this->assertPostHolds( $index, 10, $a );
		$this->assertNull( $reader->after_post_ids );
		$this->assertPostHolds( $index, 10, $b );

		$worker = $this->worker( 'alternate', 0, 0, 20 );
		$this->release( $worker );
		do {
			$batch = $index->read_post_batch( 9, 1 );
			$this->assertNotWPError( $batch );
			$fragments = $batch['posts'][10];
			$this->assertContains( count( $fragments ), [ 2, 3 ] );
			$this->assertFragmentsEqual( $fragments, 2 === count( $fragments ) ? $b : $a, 10 );
			$status = proc_get_status( $worker[0] );
		} while ( $status['running'] );
		$this->assertSame( 20, $this->finish( $worker ) );
	}
}

/** Schedule a one-shot callback after export selects post IDs. */
class MariaDB_Vector_Interleaving_Wpdb extends Search_Wpdb {

	/** @var callable|null Writer to commit between export statements. */
	public $after_post_ids;

	/**
	 * Run real SQL and commit the pending writer after the ID query.
	 *
	 * @param string $query Prepared SQL.
	 * @return int|bool SQL result.
	 */
	public function query( $query ) {
		$result = parent::query( $query );
		if ( $this->after_post_ids && preg_match( '/^SELECT DISTINCT post_id.*_g[0-9]+/is', $query ) ) {
			$write = $this->after_post_ids;
			$this->after_post_ids = null;
			$write();
		}
		return $result;
	}
}
