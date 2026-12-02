<?php
namespace JET_AI_Search;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Handle search (SEARCH-001).
 *
 * Decides when semantic search applies, embeds the query and asks the active
 * vector index strategy for ranked posts. WordPress loads and renders them.
 */
class Handle_Search {

	/**
	 * Query the semantic ranking is applied to.
	 *
	 * @var \WP_Query|null
	 */
	private $ranked_query = null;

	/**
	 * Latest operational error, for operators.
	 *
	 * @var \WP_Error|null
	 */
	private $last_error = null;

	public function __construct() {
		add_filter( 'jet-search/ajax-search/query-args', [ $this, 'add_ai_trigger' ] );
		add_action( 'pre_get_posts', [ $this, 'handle_search' ] );
	}

	public function add_ai_trigger( $args ) {
		$args['is_ai'] = true;
		return $args;
	}

	public function handle_search( $query ) {

		if ( ! $query->is_search() ) {
			return;
		}

		// Allowed only for JetSearch and is not JetSearch
		if ( 'none' === Plugin::instance()->settings->get( 'mode' ) && ! $query->get( 'is_ai' ) ) {
			return;
		}

		// Allowed only by request and there is no `is_ai` paramter in the request
		if ( 'by_request' === Plugin::instance()->settings->get( 'mode' ) && ! isset( $_REQUEST['is_ai'] ) ) {
			return;
		}

		$search            = $query->get( 's' );
		$post_type         = false;
		$queried_post_type = $query->get( 'post_type' );

		if ( ! empty( $queried_post_type ) && 'any' !== $queried_post_type ) {
			$post_type = is_array( $queried_post_type ) ? $queried_post_type : [ $queried_post_type ];
		}

		$result_ids = $this->get_results( $search, $post_type );

		if ( empty( $result_ids ) ) {
			return;
		}

		// Preserve an existing inclusion restriction on the original query.
		$existing_in = array_filter( array_map( 'absint', (array) $query->get( 'post__in' ) ) );

		if ( ! empty( $existing_in ) ) {
			$result_ids = array_values( array_intersect( $result_ids, $existing_in ) );
		}

		if ( empty( $result_ids ) ) {
			return;
		}

		$query->set( 'post__in', $result_ids );
		$query->set( 'orderby', 'post__in' );

		$this->ranked_query = $query;
		add_filter( 'posts_search', [ $this, 'replace_search_sql' ], 10, 2 );

	}

	/**
	 * Get ranked post IDs for the search string.
	 *
	 * @param  string         $search
	 * @param  string[]|false $sources Post types filter.
	 * @return int[]|false False when semantic search can't be used, so keyword search stays in effect.
	 */
	public function get_results( $search = '', $sources = false ) {

		$this->last_error = null;

		if ( ! Plugin::instance()->settings->get( 'api_key' ) ) {
			return false;
		}

		if ( ! $search ) {
			return false;
		}

		// API-002: stored vectors of another dimension cannot answer; keep keyword search without
		// embedding the query. `unavailable` follows the existing failure handling below.
		$status = Plugin::instance()->data->get_embedding_status();

		if ( in_array( $status['status'], [ Data::STATUS_REINDEX_REQUIRED, Data::STATUS_REINDEXING ], true ) ) {
			return $this->fail( new \WP_Error(
				'jet_ai_search_reindex_required',
				__( 'AI search is paused until all content is re-indexed at the current embedding dimension.', 'jet-ai-search' )
			) );
		}

		$index = Plugin::instance()->vector_index->resolve();

		if ( is_wp_error( $index ) ) {
			return $this->fail( $index );
		}

		// When search runs, the index D equals the setting (or the index is unbound and matches nothing).
		// Cached per request and in a transient (SEARCH-001, "Query embedding cache").
		$embedding = Plugin::instance()->data->get_query_embedding( $search, $status['dimension'] );

		if ( is_wp_error( $embedding ) ) {
			return $this->fail( $embedding );
		}

		$hits = $index->search( $embedding, [
			'post_types' => ! empty( $sources ) ? (array) $sources : [],
			'threshold'  => floatval( Plugin::instance()->settings->get( 'strictness' ) ),
			'limit'      => absint( Plugin::instance()->settings->get( 'limit' ) ),
		] );

		if ( is_wp_error( $hits ) ) {
			return $this->fail( $hits );
		}

		if ( empty( $hits ) ) {
			return false;
		}

		return array_map( function( $hit ) {
			return $hit['post_id'];
		}, $hits );

	}

	/**
	 * Latest search error, if any.
	 *
	 * @return \WP_Error|null
	 */
	public function get_last_error() {
		return $this->last_error;
	}

	/**
	 * Store diagnostics and fall back to keyword search.
	 *
	 * @param  \WP_Error $error
	 * @return false
	 */
	private function fail( $error ) {

		$this->last_error = $error;

		/**
		 * Fires when semantic search fails and the original keyword search stays in effect.
		 */
		do_action( 'jet-ai-search/search-failed', $error );

		return false;

	}

	/**
	 * Drop the keyword search clause for the ranked query only, keeping the
	 * password restriction WordPress adds for anonymous users.
	 *
	 * @param  string    $sql
	 * @param  \WP_Query $query
	 * @return string
	 */
	public function replace_search_sql( $sql, $query ) {

		if ( $query !== $this->ranked_query ) {
			return $sql;
		}

		remove_filter( 'posts_search', [ $this, 'replace_search_sql' ], 10 );
		$this->ranked_query = null;

		if ( ! is_user_logged_in() ) {
			global $wpdb;
			return " AND ({$wpdb->posts}.post_password = '') ";
		}

		return '';

	}

}
