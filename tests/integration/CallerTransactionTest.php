<?php
namespace JET_AI_Search\Tests\Integration;

use JET_AI_Search\Tests\Mysql_Test_Case;
use JET_AI_Search\Tests\Vectors;

/**
 * STORE-003 AC-25: an operation never commits a transaction its caller left open.
 *
 * START TRANSACTION implicitly commits an open transaction, so a write inside a caller's
 * transaction would make the caller's unrelated writes permanent and break its rollback.
 */
class CallerTransactionTest extends Mysql_Test_Case {

	/** @var \JET_AI_Search\Vector_Index\Index_Interface Live strategy. */
	private $index;

	/** @var array Set A held by post 10. */
	private $set_a;

	/** @var array Set held by post 11. */
	private $set_x;

	/** @var string Caller's scratch table. */
	private $scratch;

	protected function set_up() {
		parent::set_up();
		$this->index = $this->make_live();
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

	/** @param mixed $result Operation result that must be a safe refusal. */
	private function assertRefused( $result ) {
		$this->assertWPError( $result );
		self::assertSafeMessage( $result->get_error_message() );
		$this->assertSame( 'mysql_vector', $result->get_error_data()['backend'] ?? null );
	}

	public function test_ac25_replacement_refuses_open_transaction() {
		$this->begin_caller_transaction();
		$result = $this->index->replace_post_fragments( 10, Vectors::set( 10, 'post', 2, 3 ) );
		$this->assertCallerRolledBack();
		$this->assertRefused( $result );
		$this->assertPostHolds( $this->index, 10, $this->set_a );
	}

	public function test_ac25_export_refuses_open_transaction() {
		$this->begin_caller_transaction();
		$result = $this->index->read_post_batch( 0, 10 );
		$this->assertCallerRolledBack();
		$this->assertRefused( $result );
	}

	public function test_ac25_activation_refuses_open_transaction() {
		$adapter = $this->adapter();
		$staging = $adapter->prepare_target();
		$this->assertIsInt( $staging );
		$this->wait_ready( $adapter, $staging );
		$live = array_keys( wp_list_filter( $this->metadata(), [ 'state' => 'live' ] ) );

		$this->begin_caller_transaction();
		$result = $adapter->activate_target( $staging );
		$this->assertCallerRolledBack();

		$this->assertWPError( $result );
		self::assertSafeMessage( $result->get_error_message() );
		$this->assertSame( $live, array_keys( wp_list_filter( $this->metadata(), [ 'state' => 'live' ] ) ) );
		$this->assertSame( 'staging', $this->metadata()[ $staging ]['state'] );
		$this->assertPostHolds( $adapter->create_index(), 10, $this->set_a );
	}

	public function test_ac25_single_statement_operations_join_the_caller() {
		$this->begin_caller_transaction();
		$this->assertTrue( $this->index->replace_post_fragments( 10, [] ) );
		$this->assertTrue( $this->index->delete_post( 11 ) );
		$this->assertCallerRolledBack();
		$this->assertPostHolds( $this->index, 10, $this->set_a );
		$this->assertPostHolds( $this->index, 11, $this->set_x );
	}

	public function test_ac25_operations_succeed_without_a_transaction() {
		$set_b = Vectors::set( 10, 'post', 2, 3 );
		$this->assertTrue( $this->index->replace_post_fragments( 10, $set_b ) );
		$this->assertPostHolds( $this->index, 10, $set_b );
		$this->assertNotWPError( $this->index->read_post_batch( 0, 10 ) );

		$adapter = $this->adapter();
		$staging = $adapter->prepare_target();
		$this->wait_ready( $adapter, $staging );
		$this->assertTrue( $adapter->activate_target( $staging ) );
		$this->assertSame( 'live', $this->metadata()[ $staging ]['state'] );
	}
}
