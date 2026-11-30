<?php
namespace JET_AI_Search\Tests\Integration;

use JET_AI_Search\Tests\Mysql_Test_Case;
use JET_AI_Search\Tests\Vectors;

/**
 * Two connections at once: AC-10 concurrent replacement, AC-18 consistent export.
 *
 * Workers are separate PHP processes (tests/bin/race-worker.php) that boot WordPress
 * without reinstalling it and start their write at a shared wall-clock instant.
 */
class ConcurrencyTest extends Mysql_Test_Case {

	/**
	 * Start a worker process.
	 *
	 * @param  array $args
	 * @return array { process, pipes }
	 */
	private function spawn( array $args ) {

		$cmd = array_merge( [ PHP_BINARY, dirname( __DIR__ ) . '/bin/race-worker.php' ], array_map( 'strval', $args ) );
		$env = array_merge( getenv(), [ 'WP_TESTS_SKIP_INSTALL' => '1' ] );

		$process = proc_open( $cmd, [ 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes, null, $env );
		$this->assertIsResource( $process );

		return [ $process, $pipes ];

	}

	/**
	 * Wait for a worker and return its decoded RESULT line.
	 *
	 * @param  array $worker
	 * @return mixed
	 */
	private function finish( array $worker ) {

		list( $process, $pipes ) = $worker;
		$out = stream_get_contents( $pipes[1] );
		$err = stream_get_contents( $pipes[2] );
		proc_close( $process );

		$this->assertMatchesRegularExpression( '/^RESULT:(.*)$/m', $out, "Worker output:\n$out\n$err" );
		preg_match( '/^RESULT:(.*)$/m', $out, $m );

		return json_decode( $m[1], true );

	}

	/**
	 * Which of the candidate sets the post holds exactly, or null.
	 *
	 * @param  array $fragments
	 * @param  array $candidates name => set
	 * @return string|null
	 */
	private function which( array $fragments, array $candidates ) {
		foreach ( $candidates as $name => $set ) {
			if ( count( $set ) !== count( $fragments ) ) {
				continue;
			}
			$same = true;
			foreach ( array_values( $set ) as $i => $fragment ) {
				if ( $fragments[ $i ]['fragment'] !== $fragment['fragment'] || $fragments[ $i ]['embedding'] !== Vectors::f32_all( $fragment['embedding'] ) ) {
					$same = false;
					break;
				}
			}
			if ( $same ) {
				return $name;
			}
		}
		return null;
	}

	public function test_ac10_concurrent_replacement_yields_one_whole_set() {

		$index = $this->make_live();
		$table = $this->generation_table( array_keys( wp_list_filter( $this->metadata(), [ 'state' => 'live' ] ) )[0] );
		$sets  = [ 'B' => Vectors::set( 10, 'post', 2, 100 ), 'C' => Vectors::set( 10, 'post', 4, 200 ) ];
		$seen  = [];

		for ( $round = 1; $round <= 20; $round++ ) {

			$this->assertTrue( $index->delete_post( 10 ) );

			$start = microtime( true ) + 4;
			$b     = $this->spawn( [ $this->prefix, 'replace', 10, 2, 100, $start ] );
			$c     = $this->spawn( [ $this->prefix, 'replace', 10, 4, 200, $start ] );

			$this->assertSame( true, $this->finish( $b ), "Round $round worker B" );
			$this->assertSame( true, $this->finish( $c ), "Round $round worker C" );

			$batch = $index->read_post_batch( 9, 1 );
			$this->assertArrayHasKey( 10, $batch['posts'] );
			$winner = $this->which( $batch['posts'][10], $sets );
			$this->assertNotNull( $winner, "Round $round: post 10 holds a mixture" );

			$ordinals = wp_list_pluck( $this->raw_rows( $table ), 'ordinal' );
			$this->assertSame( array_map( 'strval', range( 0, count( $sets[ $winner ] ) - 1 ) ), $ordinals, "Round $round ordinals" );

			$seen[ $winner ] = true;

		}

		// Informational: both outcomes are valid; record which occurred.
		fwrite( STDERR, "\nAC-10 outcomes seen: " . implode( ', ', array_keys( $seen ) ) . "\n" );

	}

	public function test_ac18_export_sees_a_replacement_whole_or_not_at_all() {

		$index = $this->make_live();
		$sets  = [ 'A' => Vectors::set( 10, 'post', 3, 300 ), 'B' => Vectors::set( 10, 'post', 2, 400 ) ];
		$this->assertTrue( $index->replace_post_fragments( 10, $sets['A'] ) );

		$start  = microtime( true ) + 4;
		$writer = $this->spawn( [ $this->prefix, 'alternate', 10, 0, 0, $start, 20 ] );

		while ( microtime( true ) < $start - 0.2 ) {
			usleep( 20000 );
		}

		$reads  = 0;
		$counts = [ 'A' => 0, 'B' => 0 ];
		$status = proc_get_status( $writer[0] );

		while ( $status['running'] || 0 === $reads ) {
			$batch = $index->read_post_batch( 9, 1 );
			$this->assertNotWPError( $batch );
			$winner = $this->which( $batch['posts'][10] ?? [], $sets );
			$this->assertNotNull( $winner, 'Export saw a partial replacement' );
			$counts[ $winner ]++;
			$reads++;
			$status = proc_get_status( $writer[0] );
		}

		$this->assertSame( 20, $this->finish( $writer ) );
		fwrite( STDERR, "\nAC-18 reads: $reads (A {$counts['A']}, B {$counts['B']})\n" );

	}

}
