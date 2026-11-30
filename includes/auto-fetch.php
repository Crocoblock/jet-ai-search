<?php
namespace JET_AI_Search;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Auto fetch manager
 */
class Auto_Fetch {

	private $post_types = [];

	public function __construct( array $post_types = [] ) {

		$this->post_types = $post_types;

		if ( empty( $this->post_types ) ) {
			return;
		}

		foreach ( $this->post_types as $post_type ) {
			add_action( 'save_post_' . $post_type, [ $this, 'fetch_post' ], 10, 2 );
		}

		add_action( 'delete_post', [ $this, 'clear_auto_fetched' ], 10, 2 );

	}

	public function fetch_post( $post_id, $post ) {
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
