<?php
namespace JET_AI_Search;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Registers indexing and cleanup hooks for the configured WordPress post types.
 */
class Auto_Fetch {

	private $post_types = [];

	/**
	 * Register the save callback for each enabled type and the shared delete callback.
	 *
	 * @param string[] $post_types Types configured for auto-fetch.
	 */
	public function __construct( array $post_types = [] ) {

		$this->post_types = $post_types;

		if ( empty( $this->post_types ) ) {
			return;
		}

		foreach ( $this->post_types as $post_type ) {
			/**
			 * Wraps an enabled type's auto-fetch callback when its data is saved after the post hook.
			 *
			 * @param callable $callback Accepts the post ID and WP_Post to index.
			 * @param string   $post_type Enabled type whose WordPress hook receives the callback.
			 */
			$callback = apply_filters( 'jet-ai-search/auto-fetch-save-callback', [ $this, 'fetch_post' ], $post_type );
			add_action( 'save_post_' . $post_type, $callback, 10, 2 );
		}

		add_action( 'delete_post', [ $this, 'clear_auto_fetched' ], 10, 2 );

	}

	/**
	 * Index a saved post of an enabled type. Does nothing unless the embedding status is ready
	 * (API-002): a running re-index reconciles skipped saves through its own post hooks.
	 *
	 * @param int      $post_id
	 * @param \WP_Post $post
	 */
	public function fetch_post( $post_id, $post ) {

		$status = Plugin::instance()->data->get_embedding_status();

		if ( Data::STATUS_READY !== $status['status'] ) {
			return;
		}

		try {
			Plugin::instance()->data->index_posts( [ $post ] );
		} catch ( \Exception $e ) {
			// Keep saving the post; the previous index entries are preserved.
			do_action( 'jet-ai-search/index-failed', $e->getMessage(), $post_id );
		}
	}

	public function clear_auto_fetched( $post_id, $post ) {
		if ( in_array( $post->post_type, $this->post_types ) ) {
			$index = Plugin::instance()->vector_index->resolve();

			if ( ! is_wp_error( $index ) ) {
				$index->delete_post( $post_id );
			}
		}
	}

}
