<?php
namespace JET_AI_Search\Tests\Integration;

use JET_AI_Search\Plugin;
use JET_AI_Search\Tests\Failing_Wpdb;
use JET_AI_Search\Tests\Test_DB;
use JET_AI_Search\Tests\Mysql_Test_Case;
use JET_AI_Search\Tests\Vectors;
use JET_AI_Search\Vector_Index\Adapters\Mysql_Scan;

/**
 * AC-05 prepare, AC-06 readiness, AC-07 failed provisioning, AC-08 activation, AC-22 old generations.
 */
class LifecycleTest extends Mysql_Test_Case {

	/**
	 * @var Mysql_Scan\Index Source backend on the WordPress test site.
	 */
	private $scan;

	protected function set_up() {
		parent::set_up();
		$this->scan = ( new Mysql_Scan\Adapter() )->create_index();
		$this->scan->clear();
		$this->assertTrue( $this->scan->replace_post_fragments( 5, Vectors::set( 5, 'post', 2, 50 ) ) );
		$this->assertTrue( $this->scan->replace_post_fragments( 6, Vectors::set( 6, 'page', 1, 60 ) ) );
	}

	protected function tear_down() {
		$this->scan->clear();
		parent::tear_down();
	}

	/**
	 * Active backend ID and every mysql_scan row, for "unchanged" checks.
	 *
	 * @return array
	 */
	private function source_state() {
		return [
			'active' => Plugin::instance()->vector_index->get_active_id(),
			'scan'   => $this->scan->read_post_batch( 0, 100 ),
		];
	}

	public function test_ac05_prepare_creates_an_empty_staging_generation() {

		$source = $this->source_state();
		$target = $this->adapter()->prepare_target();

		$this->assertIsInt( $target );
		$table  = $this->generation_table( $target );
		$create = $this->db->get_row( "SHOW CREATE TABLE `$table`", ARRAY_N )[1];

		$this->assertMatchesRegularExpression( '/`embedding` vector\(1536\) NOT NULL/i', $create );

		$meta = $this->metadata()[ $target ];
		$this->assertSame( [ '1', 'text-embedding-3-small', '1536', 'staging' ], [ $meta['schema_version'], $meta['model'], $meta['dimension'], $meta['state'] ] );
		$this->assertSame( '0', $this->db->get_var( "SELECT COUNT(*) FROM `$table`" ) );
		$this->assertSame( $source, $this->source_state() );

	}

	public function test_ac06_readiness_ready_empty_and_with_rows_then_failed_when_dropped() {

		$adapter = $this->adapter();
		$target  = $adapter->prepare_target();

		$this->assertSame( 'ready', $adapter->get_target_status( $target )['status'] );

		$index = $adapter->get_target_index( $target );
		for ( $post = 1; $post <= 250; $post++ ) {
			$this->assertTrue( $index->replace_post_fragments( $post, Vectors::set( $post, 'post', 4, $post * 10 ) ) );
		}
		$this->assertSame( 'ready', $adapter->get_target_status( $target )['status'] );

		// Dropped table: failed, with a safe reason.
		$this->db->query( 'DROP TABLE `' . $this->generation_table( $target ) . '`' );
		for ( $i = 0; $i < 3; $i++ ) {
			$status = $adapter->get_target_status( $target );
			$this->assertSame( 'failed', $status['status'] );
			self::assertSafeMessage( $status['reason'] );
		}

	}

	public function test_ac07_failed_provisioning_keeps_the_current_selection() {

		$source  = $this->source_state();
		$db      = Test_DB::connect( $this->prefix, null, Failing_Wpdb::class );
		$adapter = $this->adapter( $db );

		$db->fail_on( '/^\s*CREATE TABLE `\w+jet_ai_vec_g\d+`/' );
		$failed = $adapter->prepare_target();

		$this->assertWPError( $failed );
		self::assertSafeMessage( $failed->get_error_message() );
		$this->assertNotEmpty( $failed->get_error_data()['db_error'] ?? '' );
		$this->assertSame( $source, $this->source_state() );

		$generation = (int) $failed->get_error_data()['generation'];
		$this->assertGreaterThan( 0, $generation );
		$this->assertSame( 'failed', $this->metadata()[ $generation ]['state'] );
		$this->assertWPError( $adapter->activate_target( $generation ), 'A failed generation can never be activated' );

		$target = $adapter->prepare_target();
		$this->assertIsInt( $target );
		$this->assertNotSame( $generation, $target );
		$this->assertSame( 'staging', $this->metadata()[ $target ]['state'] );
		$this->assertSame( '0', $this->db->get_var( 'SELECT COUNT(*) FROM `' . $this->generation_table( $target ) . '`' ) );
		$this->assertWPError( $adapter->activate_target( $generation ) );
		$this->assertSame( $source, $this->source_state() );

	}

	public function test_ac08_activation_requires_the_latest_ready_target_and_retires_the_previous_live() {

		$adapter  = $this->adapter();
		$old_live = $this->make_live( $adapter );
		$this->assertTrue( $old_live->replace_post_fragments( 10, Vectors::set( 10, 'post', 2, 100 ) ) );
		$old_gen  = array_keys( wp_list_filter( $this->metadata(), [ 'state' => 'live' ] ) )[0];
		$old_rows = $this->raw_rows( $this->generation_table( $old_gen ) );

		// Not the most recent target.
		$older = $adapter->prepare_target();
		$newer = $adapter->prepare_target();
		$this->assertWPError( $adapter->activate_target( $older ) );
		$this->assertSame( 'live', $this->metadata()[ $old_gen ]['state'] );

		// Most recent, but not ready (its table is gone).
		$this->db->query( 'DROP TABLE `' . $this->generation_table( $newer ) . '`' );
		$this->assertWPError( $adapter->activate_target( $newer ) );
		$this->assertSame( 'live', $this->metadata()[ $old_gen ]['state'] );

		$target = $adapter->prepare_target();
		$this->assertSame( 'ready', $adapter->get_target_status( $target )['status'] );
		$this->assertTrue( $adapter->activate_target( $target ) );

		$meta = $this->metadata();
		$this->assertSame( 'live', $meta[ $target ]['state'] );
		$this->assertSame( 'retired', $meta[ $old_gen ]['state'] );
		$this->assertSame( $old_rows, $this->raw_rows( $this->generation_table( $old_gen ) ) );

		$new_live = $this->adapter()->create_index();
		$this->assertTrue( $new_live->replace_post_fragments( 20, Vectors::set( 20, 'page', 1, 200 ) ) );
		$this->assertSame( [ 'page' => 1 ], $new_live->count_indexed_posts_by_type() );
		$this->assertSame( [ 20 ], array_keys( $new_live->read_post_batch( 0, 10 )['posts'] ) );
		$this->assertSame( $old_rows, $this->raw_rows( $this->generation_table( $old_gen ) ) );

	}

	public function test_ac22_old_generations_are_kept() {

		$adapter = $this->adapter();

		// A live generation from an earlier period with mysql_vector active.
		$old_live = $this->make_live( $adapter );
		$this->assertTrue( $old_live->replace_post_fragments( 10, Vectors::set( 10, 'post', 2, 100 ) ) );

		// A staging generation left by a failed switch, with rows.
		$staging = $adapter->prepare_target();
		$this->assertTrue( $adapter->get_target_index( $staging )->replace_post_fragments( 11, Vectors::set( 11, 'post', 3, 110 ) ) );

		// mysql_scan is active again (no saved option).
		$meta_before = $this->metadata();
		$rows_before = [];
		foreach ( array_keys( $meta_before ) as $generation ) {
			$rows_before[ $generation ] = $this->raw_rows( $this->generation_table( $generation ) );
		}

		$new = $adapter->prepare_target();

		$this->assertIsInt( $new );
		$this->assertArrayNotHasKey( $new, $meta_before );
		$meta_after = $this->metadata();
		unset( $meta_after[ $new ] );
		$this->assertSame( $meta_before, $meta_after );
		foreach ( $rows_before as $generation => $rows ) {
			$this->assertSame( $rows, $this->raw_rows( $this->generation_table( $generation ) ) );
		}
		$this->assertSame( [], $this->raw_rows( $this->generation_table( $new ) ) );

	}

}
