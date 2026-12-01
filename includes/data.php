<?php
namespace JET_AI_Search;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Data manager
 */
class Data {

	/**
	 * Embedding model used for indexed fragments and search queries.
	 * Stored vectors are only comparable with query vectors from the same model.
	 */
	const EMBEDDING_MODEL = 'text-embedding-3-small';

	/**
	 * Number of dimensions EMBEDDING_MODEL returns.
	 */
	const EMBEDDING_DIMENSION = 1536;

	private $totals = [];
	private $stats_error = null;
	
	public function get_stats() {

		$result = [];

		foreach ( $this->get_fetchable_post_types() as $post_type ) {

			$counts = $this->count_posts( $post_type['value'] );

			$result[] = [
				'slug'    => $post_type['value'],
				'label'   => $post_type['label'],
				'total'   => $counts->publish,
				'fetched' => $this->count_fetched_posts( $post_type['value'] ),
			];
		}

		if ( $this->stats_error ) {
			// Unavailable counts are null; zero means a successful count (ADMIN-001).
			foreach ( $result as $i => $row ) {
				$result[ $i ]['fetched'] = null;
			}
		}

		return $result;

	}

	public function count_fetched_posts( $post_type ) {

		if ( empty( $this->totals ) ) {

			$index  = Plugin::instance()->vector_index->resolve();
			$totals = is_wp_error( $index ) ? $index : $index->count_indexed_posts_by_type();

			if ( is_wp_error( $totals ) ) {
				// Keep the stats page usable; the error is kept for diagnostics.
				$this->stats_error = $totals;
				$totals = [];
			}

			$this->totals = $totals;
		}

		return isset( $this->totals[ $post_type ] ) ? $this->totals[ $post_type ] : 0;

	}

	/**
	 * Error raised while counting indexed posts, if any.
	 *
	 * @return \WP_Error|null
	 */
	public function get_stats_error() {
		return $this->stats_error;
	}

	/**
	 * Safe, user-facing reason for unavailable fetched counts, or an empty string.
	 * Raw database errors stay out of the admin payload.
	 *
	 * @return string
	 */
	public function get_stats_error_message() {
		return $this->stats_error
			? __( 'The active vector index could not report fetched counts.', 'jet-ai-search' )
			: '';
	}

	public function dispatch_clear( $request, $dispatcher ) {

		if ( ! $dispatcher->verify_nonce( $request ) ) {
			wp_send_json_error( 'Link is expired. Reload page and try again' );
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( 'Access denied' );
		}

		$index  = Plugin::instance()->vector_index->resolve();
		$result = is_wp_error( $index ) ? $index : $index->clear();

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( $result->get_error_message() );
		}

		wp_send_json_success();

	}

	public function fetch_post( $post ) {

		$post_parser = new Post_Parser();

		$GLOBALS['post'] = $post;
		setup_postdata( $post );
		$post_content = apply_filters( 'the_content', $post->post_content );

		$all_fragmets = array_merge( $post_parser->get_post_fragments( 
			$post->ID, 
			$post->post_title, 
			$post->guid,
			$post_content,
			$post->post_type,
		), $post_parser->get_post_fragments( 
			$post->ID, 
			$post->post_title, 
			$post->guid,
			$post->post_excerpt,
			$post->post_type,
		) );

		// Last attempt to get something
		if ( empty( $all_fragmets ) ) {
			
			$post_parser->set_stack_defaults( [
				'post_id'    => $post->ID,
				'post_url'   => $post->guid,
				'post_title' => $post->post_title,
				'source'     => $post->post_type,
			] );
			
			$title    = $post_parser->prepare_heading( $post->post_title );
			$fragment = $post_parser->prepare_fragment( $post_content );

			$post_parser->stack_result( [
				'fragment' => $title . $fragment
			], true );

			$all_fragmets = $post_parser->get_result();
		}

		/**
		 * Filter 'jet-ai-search/post-fragments' allows to add custom fragments related to the given post.
		 */
		$all_fragmets = apply_filters( 'jet-ai-search/post-fragments', $all_fragmets, $post, $post_parser );

		wp_reset_postdata();

		return $all_fragmets;

	}

	/**
	 * Get embeddings for the given texts from the embedding provider.
	 *
	 * @param  string[] $inputs
	 * @return array|\WP_Error List of numeric embeddings in input order.
	 */
	public function get_embeddings( array $inputs ) {

		$inputs = array_values( $inputs );

		if ( empty( $inputs ) ) {
			return [];
		}

		$open_ai = new Open_AI( Plugin::instance()->settings->get( 'api_key' ) );

		$result = $open_ai->request( 'embeddings', json_encode( [
			'model' => self::EMBEDDING_MODEL,
			'input' => 1 === count( $inputs ) ? $inputs[0] : $inputs,
		] ) );

		$error = $open_ai->get_error();

		if ( $error ) {
			return new \WP_Error( 'jet_ai_search_embedding_error', 'Open AI API Error: ' . $error );
		}

		if ( empty( $result['data'] ) || count( $result['data'] ) !== count( $inputs ) ) {
			return new \WP_Error( 'jet_ai_search_embedding_error', 'Open AI API Error: unexpected embeddings response.' );
		}

		$embeddings = [];

		foreach ( $result['data'] as $position => $item ) {
			$index = isset( $item['index'] ) ? absint( $item['index'] ) : $position;
			$embeddings[ $index ] = $item['embedding'];
		}

		ksort( $embeddings );

		return array_values( $embeddings );

	}

	/**
	 * Embed fragments and replace the stored fragments of every post they belong to.
	 *
	 * @param  array $fragments Parsed fragments (see Post_Parser).
	 * @param  int[] $post_ids  Posts whose index entries must be replaced, even with an empty set.
	 * @param  Vector_Index\Index_Interface|null $index Index to write to. Defaults to the active index;
	 *                                                  the switching job passes a target index.
	 * @throws \Exception On embedding or index failure.
	 */
	public function write_embeddings( $fragments = [], $post_ids = [], $index = null ) {

		$fragments = array_values( $fragments );
		$index     = $index ? $index : Plugin::instance()->vector_index->resolve();

		if ( is_wp_error( $index ) ) {
			throw new \Exception( $index->get_error_message() );
		}

		$embeddings = $this->get_embeddings( array_map( function( $item ) {
			return $item['fragment'];
		}, $fragments ) );

		if ( is_wp_error( $embeddings ) ) {
			throw new \Exception( $embeddings->get_error_message() );
		}

		$by_post = array_fill_keys( array_map( 'absint', $post_ids ), [] );

		foreach ( $fragments as $position => $fragment ) {
			$fragment['embedding'] = $embeddings[ $position ];
			$by_post[ absint( $fragment['post_id'] ) ][] = $fragment;
		}

		$errors = [];

		foreach ( $by_post as $post_id => $post_fragments ) {

			$result = $index->replace_post_fragments( $post_id, $post_fragments );

			if ( is_wp_error( $result ) ) {
				$errors[] = sprintf( 'Post #%d: %s', $post_id, $result->get_error_message() );
			}

		}

		if ( ! empty( $errors ) ) {
			throw new \Exception( implode( '; ', $errors ) );
		}

	}

	/**
	 * Parse, embed and store the given posts.
	 *
	 * @param  \WP_Post[] $posts
	 * @param  Vector_Index\Index_Interface|null $index Index to write to. Defaults to the active index.
	 * @throws \Exception On embedding or index failure.
	 */
	public function index_posts( $posts = [], $index = null ) {

		$fragments = [];
		$post_ids  = [];

		foreach ( $posts as $post ) {
			$post_ids[] = $post->ID;
			$fragments  = array_merge( $fragments, $this->fetch_post( $post ) );
		}

		$this->write_embeddings( $fragments, $post_ids, $index );

	}

	public function dispatch_fetch( $request, $dispatcher ) {

		if ( ! $dispatcher->verify_nonce( $request ) ) {
			wp_send_json_error( 'Link is expired. Reload page and try again' );
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( 'Access denied' );
		}

		try {
			$chunk = $request['chunk'];
			$per_chunk = 10;
			$counts = $this->count_posts( $request['post_type'] );

			if ( ! $counts->publish ) {
				wp_send_json_success( [
					'done' => 0,
					'total' => 0,
					'has_next' => false,
				] );
			}

			$chunks = ceil( $counts->publish / $per_chunk );
			$posts  = get_posts( [
				'post_type'      => $request['post_type'],
				'post_status'    => 'publish',
				'has_password'   => false,
				'offset'         => $per_chunk * ( $chunk - 1 ),
				'posts_per_page' => $per_chunk,
			] );

			$done = $per_chunk * ( $chunk - 1 ) + count( $posts );

			$this->index_posts( $posts );

			wp_send_json_success( [
				'done'     => $done,
				'total'    => $counts->publish,
				'has_next' => ( $chunk < $chunks ? true : false ),
			] );
		} catch ( \Exception $e ) {
			wp_send_json_error( $e->getMessage() );
		}

	}

	/**
	 * Get post type count
	 * 
	 * @param  string $type [description]
	 * @return [type]       [description]
	 */
	public function count_posts( $type = 'post' ) {
		
		global $wpdb;

		if ( ! post_type_exists( $type ) ) {
			return new \stdClass();
		}

		$cache_key = 'jet_ai_search_posts_count_' . $type;

		$counts = wp_cache_get( $cache_key, 'counts' );

		if ( false !== $counts ) {
			return $counts;
		}

		$query = "SELECT post_status, COUNT( * ) AS num_posts FROM {$wpdb->posts} WHERE post_type = %s AND post_password = '' GROUP BY post_status";

		$results = (array) $wpdb->get_results( $wpdb->prepare( $query, $type ), ARRAY_A );
		$counts  = array_fill_keys( get_post_stati(), 0 );

		foreach ( $results as $row ) {
			$counts[ $row['post_status'] ] = $row['num_posts'];
		}

		$counts = (object) $counts;
		wp_cache_set( $cache_key, $counts, 'counts' );

		return $counts;

	}

	public function get_fetchable_post_types() {
		
		$post_types = get_post_types( [ 'publicly_queryable' => true ], 'objects' );
		$result = [];

		$exclude = [
			'attachment',
			'revision',
			'nav_menu_item',
			'elementor_library',
			'jet-engine',
			'jet-theme-core',
		];

		foreach ( $post_types as $slug => $cpt ) {
			if ( ! in_array( $slug, $exclude ) ) {
				$result[] = [
					'value' => $slug,
					'label' => $cpt->label
				];
			}
		}

		return $result;

	}

}