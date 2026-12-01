<?php
namespace JET_AI_Search\Tests\Integration;

use JET_AI_Search\Tests\Mysql_Test_Case;
use JET_AI_Search\Tests\Test_DB;
use JET_AI_Search\Tests\Vectors;
use JET_AI_Search\Vector_Index\Adapters\Mysql_Scan\DB;
use JET_AI_Search\Vector_Index\Adapters\Mysql_Scan\Index;

/**
 * STORE-002 "Caller's open transaction is never committed" for the default mysql_scan backend.
 *
 * START TRANSACTION implicitly commits an open transaction, so a replacement inside a caller's
 * transaction (a plugin saving a post, which triggers auto-fetch) would make the caller's
 * unrelated writes permanent and break its rollback.
 */
class ScanCallerTransactionTest extends Mysql_Test_Case {

	/** @var Index Stock strategy on this test's site. */
	private $index;

	/** @var array Set A held by post 10. */
	private $set_a;

	/** @var array Set X held by post 11. */
	private $set_x;

	/** @var string Caller's scratch table. */
	private $scratch;

	protected function set_up() {
		parent::set_up();

		$db = new class( $this->db ) extends DB {
			/** @var \wpdb Fixture connection. */
			private $connection;

			/** @param \wpdb $db Connection of this test's site. */
			public function __construct( \wpdb $db ) {
				$this->connection = $db;
			}

			/** @return \wpdb */
			public function wpdb() {
				return $this->connection;
			}
		};

		Test_DB::create_options_table( $this->db );
		$this->index = new Index( $db );
		$this->set_a = Vectors::set( 10, 'post', 3, 1 );
		$this->set_x = Vectors::set( 11, 'page', 2, 2 );
		$this->assertTrue( $this->index->replace_post_fragments( 10, $this->set_a ) );
		$this->assertTrue( $this->index->replace_post_fragments( 11, $this->set_x ) );

		// DDL commits implicitly, so the scratch table exists before the caller's transaction.
		$this->scratch = $this->prefix . 'jas_scratch';
		$this->assertNotFalse( $this->db->query( "CREATE TABLE `{$this->scratch}` (id INT PRIMARY KEY) ENGINE=InnoDB" ) );
	}

	/** Start the caller's transaction and write one unrelated row in it. */
	private function begin_caller_transaction() {
		$this->assertNotFalse( $this->db->query( 'START TRANSACTION' ) );
		$this->assertSame( 1, $this->db->query( "INSERT INTO `{$this->scratch}` (id) VALUES (1)" ) );
	}

	/** Roll the caller back and check that none of its work was committed. */
	private function assertCallerRolledBack() {
		$this->assertNotFalse( $this->db->query( 'ROLLBACK' ) );
		$this->assertSame( '0', (string) $this->db->get_var( "SELECT COUNT(*) FROM `{$this->scratch}`" ), 'The caller\'s write was committed.' );
	}

	/**
	 * Assert that post $post_id holds exactly $set. mysql_scan keeps full-precision JSON
	 * embeddings, so they compare exactly rather than as float32.
	 *
	 * @param int   $post_id
	 * @param array $set
	 */
	private function assertScanPostHolds( $post_id, array $set ) {
		$batch = $this->index->read_post_batch( $post_id - 1, 1 );
		$this->assertNotWPError( $batch );
		$this->assertArrayHasKey( $post_id, $batch['posts'], "Post $post_id missing from export" );
		$fragments = $batch['posts'][ $post_id ];
		$this->assertCount( count( $set ), $fragments, "Post $post_id fragment count" );
		foreach ( array_values( $set ) as $i => $expected ) {
			$this->assertSame( $expected['fragment'], $fragments[ $i ]['fragment'] );
			$this->assertSame( $expected['source'], $fragments[ $i ]['source'] );
			$this->assertSame( array_map( 'floatval', $expected['embedding'] ), $fragments[ $i ]['embedding'], "Post $post_id fragment $i embedding" );
		}
	}

	public function test_replacement_refuses_open_transaction() {
		$this->begin_caller_transaction();
		$result = $this->index->replace_post_fragments( 10, Vectors::set( 10, 'post', 2, 3 ) );
		$this->assertCallerRolledBack();

		$this->assertWPError( $result );
		self::assertSafeMessage( $result->get_error_message() );
		$this->assertSame( 'mysql_scan', $result->get_error_data()['backend'] ?? null );
		$this->assertScanPostHolds( 10, $this->set_a );
	}

	public function test_single_statement_operations_join_the_caller() {
		$this->begin_caller_transaction();
		$this->assertTrue( $this->index->replace_post_fragments( 10, [] ) );
		$this->assertTrue( $this->index->delete_post( 11 ) );
		$this->assertCallerRolledBack();

		$this->assertScanPostHolds( 10, $this->set_a );
		$this->assertScanPostHolds( 11, $this->set_x );
	}

	public function test_replacement_succeeds_without_a_transaction() {
		$set_b = Vectors::set( 10, 'post', 2, 3 );
		$this->assertTrue( $this->index->replace_post_fragments( 10, $set_b ) );
		$this->assertScanPostHolds( 10, $set_b );
	}
}
