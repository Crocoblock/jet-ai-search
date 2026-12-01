<?php
namespace JET_AI_Search\Vector_Index;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Active strategy as handed out by Registry::resolve(), coordinated with a pending switch (STORE-001).
 *
 * Reads go straight to the backend. After each write attempt, the switching job records the change
 * if a switch is pending and re-applies the write if another backend was published as active while
 * this request was running, so no write lands solely in the old index across activation.
 */
class Coordinated_Index implements Index_Interface {

	/**
	 * @var Index_Interface
	 */
	private $inner;

	/**
	 * @var string Backend ID the inner strategy belongs to.
	 */
	private $adapter_id;

	/**
	 * @var Switch_Job
	 */
	private $job;

	public function __construct( Index_Interface $inner, $adapter_id, Switch_Job $job ) {
		$this->inner      = $inner;
		$this->adapter_id = (string) $adapter_id;
		$this->job        = $job;
	}

	/**
	 * Backend strategy without coordination.
	 *
	 * @return Index_Interface
	 */
	public function get_inner() {
		return $this->inner;
	}

	/**
	 * Backend ID of the wrapped strategy.
	 *
	 * @return string
	 */
	public function get_adapter_id() {
		return $this->adapter_id;
	}

	public function replace_post_fragments( $post_id, array $fragments ) {
		$result = $this->inner->replace_post_fragments( $post_id, $fragments );
		$this->job->after_write( $this->adapter_id, Switch_Log::OP_REPLACE, $post_id, $fragments, $result );
		return $result;
	}

	public function delete_post( $post_id ) {
		$result = $this->inner->delete_post( $post_id );
		$this->job->after_write( $this->adapter_id, Switch_Log::OP_DELETE, $post_id, [], $result );
		return $result;
	}

	public function clear() {
		$result = $this->inner->clear();
		$this->job->after_write( $this->adapter_id, Switch_Log::OP_CLEAR, 0, [], $result );
		return $result;
	}

	public function read_post_batch( $after_post_id, $limit ) {
		return $this->inner->read_post_batch( $after_post_id, $limit );
	}

	public function count_indexed_posts_by_type() {
		return $this->inner->count_indexed_posts_by_type();
	}

	public function search( array $embedding, array $options = [] ) {
		return $this->inner->search( $embedding, $options );
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_dimension() {
		return $this->inner->get_dimension();
	}

	/**
	 * {@inheritdoc}
	 */
	public function is_complete() {
		return $this->inner->is_complete();
	}

	/**
	 * Forward backend-specific helpers (for example Index::get_capabilities()).
	 *
	 * @param  string $name
	 * @param  array  $arguments
	 * @return mixed
	 */
	public function __call( $name, $arguments ) {
		return call_user_func_array( [ $this->inner, $name ], $arguments );
	}

}
