<?php
namespace JET_AI_Search\Vector_Index;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Shared vector index strategy contract (STORE-001).
 *
 * Operational failures are returned as \WP_Error. An empty result is a normal outcome.
 *
 * A fragment is an array with at least:
 * - post_id    (int)
 * - source     (string) post type
 * - embedding  (float[]) numeric embedding
 * plus parsed metadata (post_title, post_url, fragment) described in PARSE-001.
 */
interface Index_Interface {

	/**
	 * Replace one post's complete set of embedded fragments.
	 * An empty set removes that post's entries. On failure the previous entries are preserved.
	 *
	 * @param  int   $post_id
	 * @param  array $fragments
	 * @return true|\WP_Error
	 */
	public function replace_post_fragments( $post_id, array $fragments );

	/**
	 * Enumerate complete indexed fragment sets in ascending post ID order.
	 *
	 * @param  int $after_post_id Cursor, 0 to start from the beginning.
	 * @param  int $limit         Max number of posts in the batch.
	 * @return array|\WP_Error {
	 *     @type array $posts       post_id => fragments[] (with decoded embeddings).
	 *     @type int   $next_cursor Pass as $after_post_id for the next batch.
	 *     @type bool  $done        True when the end of the index is reached.
	 * }
	 */
	public function read_post_batch( $after_post_id, $limit );

	/**
	 * Remove the given post's fragments. Succeeds if the post is already absent.
	 *
	 * @param  int $post_id
	 * @return true|\WP_Error
	 */
	public function delete_post( $post_id );

	/**
	 * Count distinct indexed posts by post type.
	 *
	 * @return array|\WP_Error post_type => count
	 */
	public function count_indexed_posts_by_type();

	/**
	 * Clear the active site's index.
	 *
	 * @return true|\WP_Error
	 */
	public function clear();

	/**
	 * Return ranked hits according to SEARCH-001.
	 *
	 * @param  float[] $embedding Query embedding.
	 * @param  array   $options {
	 *     @type string[] $post_types Post type filter. Empty means no explicit filter.
	 *     @type float    $threshold  Max Euclidean distance (exclusive).
	 *     @type int      $limit      Max number of distinct posts.
	 * }
	 * @return array|\WP_Error List of [ 'post_id' => int, 'distance' => float ] in ascending distance order.
	 */
	public function search( array $embedding, array $options = [] );

	/**
	 * Embedding dimension D of the vectors the strategy is bound to (API-002).
	 *
	 * Read-only: never runs DDL and never writes options.
	 *
	 * @return int|null|\WP_Error Positive D; null when the index is unbound (it holds no vectors and
	 *                            was never built for a D); WP_Error when the dimension cannot be read.
	 */
	public function get_dimension();

	/**
	 * Whether the index is complete (API-002). Only the live table of an interrupted in-place
	 * rebuild (mysql_scan re-index) is incomplete.
	 *
	 * @return bool|\WP_Error
	 */
	public function is_complete();

}
