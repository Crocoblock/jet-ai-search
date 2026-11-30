<?php
namespace JET_AI_Search\Vector_Index\Adapters\Mysql_Vector;

use JET_AI_Search\Vector_Index\Index_Interface;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * TiDB native vector storage for one generation (STORE-003).
 *
 * Rows are keyed by (post_id, ordinal) and hold the embedding as VECTOR(D). Every value is
 * bound through wpdb::prepare(); the table name comes from Generations. Failures are returned
 * as WP_Error with a display-safe message; the raw server error goes in the error data.
 */
class Index implements Index_Interface {

	/**
	 * Largest finite single-precision magnitude.
	 */
	const FLOAT32_MAX = 3.4028234663852886e38;

	/**
	 * Rows removed per statement by clear(), to stay within TiDB transaction size limits.
	 */
	const CLEAR_BATCH = 1000;

	/**
	 * @var \wpdb
	 */
	private $wpdb;

	/**
	 * @var array|null Generation metadata (generation, dimension, table).
	 */
	private $generation;

	/**
	 * @var \WP_Error|null Why this strategy cannot be used, when it cannot.
	 */
	private $unavailable;

	/**
	 * @param \wpdb          $wpdb        Connection of the site.
	 * @param array|null     $generation  { generation, dimension, table? }. Null when there is no usable generation.
	 * @param \WP_Error|null $unavailable Error every operation returns when the generation is unusable.
	 */
	public function __construct( \wpdb $wpdb, $generation, $unavailable = null ) {

		$this->wpdb        = $wpdb;
		$this->generation  = $generation;
		$this->unavailable = $unavailable;

		if ( $generation && empty( $generation['table'] ) ) {
			$this->generation['table'] = ( new Generations( $wpdb ) )->table( $generation['generation'] );
		}

		if ( ! $generation && ! $unavailable ) {
			$this->unavailable = new \WP_Error(
				'jet_ai_search_vector_unavailable',
				__( 'The vector index is not available.', 'jet-ai-search' ),
				[ 'backend' => 'mysql_vector' ]
			);
		}

	}

	/**
	 * {@inheritdoc}
	 *
	 * Validates the whole set first, then deletes and inserts in one pessimistic transaction.
	 * A point lock on (post_id, 0) serializes writers of the same post; TiDB takes it even when
	 * the row does not exist, so no gap lock is needed.
	 */
	public function replace_post_fragments( $post_id, array $fragments ) {

		if ( $this->unavailable ) {
			return $this->unavailable;
		}

		$rows = $this->validate( $post_id, $fragments );

		if ( is_wp_error( $rows ) ) {
			return $rows;
		}

		if ( empty( $rows ) ) {
			return $this->delete_post( $post_id );
		}

		$wpdb    = $this->wpdb;
		$table   = $this->table();
		$post_id = (int) $post_id;

		if ( false === $wpdb->query( 'BEGIN PESSIMISTIC' ) ) {
			return $this->storage_error( __( 'Could not start writing to the vector index.', 'jet-ai-search' ) );
		}

		$wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM `$table` WHERE post_id = %d AND ordinal = 0 FOR UPDATE", $post_id ) );

		if ( '' !== $wpdb->last_error ) {
			return $this->rollback( __( 'Could not lock the post in the vector index.', 'jet-ai-search' ) );
		}

		if ( false === $wpdb->query( $wpdb->prepare( "DELETE FROM `$table` WHERE post_id = %d", $post_id ) ) ) {
			return $this->rollback( __( 'Could not remove the previous fragments from the vector index.', 'jet-ai-search' ) );
		}

		foreach ( $rows as $ordinal => $row ) {

			$inserted = $wpdb->query( $wpdb->prepare(
				"INSERT INTO `$table` (post_id, ordinal, source, post_title, post_url, fragment, embedding) VALUES (%d, %d, %s, %s, %s, %s, %s)",
				$post_id,
				$ordinal,
				$row['source'],
				$row['post_title'],
				$row['post_url'],
				$row['fragment'],
				$row['embedding']
			) );

			if ( false === $inserted ) {
				return $this->rollback( __( 'Could not store a fragment in the vector index.', 'jet-ai-search' ) );
			}

		}

		if ( false === $wpdb->query( 'COMMIT' ) ) {
			return $this->rollback( __( 'Could not save the fragments in the vector index.', 'jet-ai-search' ) );
		}

		return true;

	}

	/**
	 * {@inheritdoc}
	 *
	 * Both reads run in one snapshot, so a concurrent replacement is seen whole or not at all.
	 * Any NULL required field or undecodable embedding fails the whole batch.
	 */
	public function read_post_batch( $after_post_id, $limit ) {

		if ( $this->unavailable ) {
			return $this->unavailable;
		}

		$after_post_id = max( 0, (int) $after_post_id );
		$limit         = max( 1, (int) $limit );
		$wpdb          = $this->wpdb;
		$table         = $this->table();

		if ( false === $wpdb->query( 'START TRANSACTION WITH CONSISTENT SNAPSHOT' ) ) {
			return $this->storage_error( __( 'Could not read the vector index.', 'jet-ai-search' ) );
		}

		// One extra ID tells whether the end of the index is reached.
		$ids = $wpdb->get_col( $wpdb->prepare(
			"SELECT DISTINCT post_id FROM `$table` WHERE post_id > %d ORDER BY post_id ASC LIMIT %d",
			$after_post_id,
			$limit + 1
		) );

		if ( '' !== $wpdb->last_error ) {
			return $this->rollback( __( 'Could not read indexed posts from the vector index.', 'jet-ai-search' ) );
		}

		$ids  = array_map( 'intval', $ids );
		$done = count( $ids ) <= $limit;
		$ids  = array_slice( $ids, 0, $limit );

		if ( empty( $ids ) ) {
			$wpdb->query( 'COMMIT' );
			return [ 'posts' => [], 'next_cursor' => $after_post_id, 'done' => true ];
		}

		$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );

		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT post_id, ordinal, source, post_title, post_url, fragment, VEC_AS_TEXT(embedding) AS embedding FROM `$table` WHERE post_id IN ($placeholders) ORDER BY post_id ASC, ordinal ASC",
			$ids
		), ARRAY_A );

		if ( '' !== $wpdb->last_error ) {
			return $this->rollback( __( 'Could not read indexed fragments from the vector index.', 'jet-ai-search' ) );
		}

		$wpdb->query( 'COMMIT' );

		$posts = [];

		foreach ( (array) $rows as $row ) {

			$post_id   = (int) $row['post_id'];
			$embedding = $this->decode( $row['embedding'] );

			if ( null === $embedding || null === $row['source'] || null === $row['post_title'] || null === $row['post_url'] || null === $row['fragment'] ) {
				return new \WP_Error(
					'jet_ai_search_vector_corrupt',
					/* translators: %d: post ID */
					sprintf( __( 'The vector index holds corrupt data for post %d.', 'jet-ai-search' ), $post_id ),
					$this->error_data( [ 'post_id' => $post_id ] )
				);
			}

			$posts[ $post_id ][] = [
				'post_id'    => $post_id,
				'post_title' => $row['post_title'],
				'post_url'   => $row['post_url'],
				'fragment'   => $row['fragment'],
				'source'     => $row['source'],
				'embedding'  => $embedding,
			];

		}

		return [
			'posts'       => $posts,
			'next_cursor' => end( $ids ),
			'done'        => $done,
		];

	}

	/**
	 * {@inheritdoc}
	 */
	public function delete_post( $post_id ) {

		if ( $this->unavailable ) {
			return $this->unavailable;
		}

		$deleted = $this->wpdb->query( $this->wpdb->prepare( "DELETE FROM `{$this->table()}` WHERE post_id = %d", (int) $post_id ) );

		if ( false === $deleted ) {
			return $this->storage_error( __( 'Could not delete the post from the vector index.', 'jet-ai-search' ) );
		}

		return true;

	}

	/**
	 * {@inheritdoc}
	 */
	public function count_indexed_posts_by_type() {

		if ( $this->unavailable ) {
			return $this->unavailable;
		}

		$rows = $this->wpdb->get_results(
			"SELECT source, COUNT(DISTINCT post_id) AS total FROM `{$this->table()}` GROUP BY source",
			ARRAY_A
		);

		if ( '' !== $this->wpdb->last_error ) {
			return $this->storage_error( __( 'Could not count the posts in the vector index.', 'jet-ai-search' ) );
		}

		$result = [];

		foreach ( (array) $rows as $row ) {
			$result[ $row['source'] ] = (int) $row['total'];
		}

		return $result;

	}

	/**
	 * {@inheritdoc}
	 *
	 * Deletes in bounded batches instead of TRUNCATE: TRUNCATE needs the DROP privilege and
	 * recreates the table, which resets the TiFlash replica.
	 */
	public function clear() {

		if ( $this->unavailable ) {
			return $this->unavailable;
		}

		$sql = $this->wpdb->prepare( "DELETE FROM `{$this->table()}` LIMIT %d", self::CLEAR_BATCH );

		do {
			$deleted = $this->wpdb->query( $sql );
			if ( false === $deleted ) {
				return $this->storage_error( __( 'Could not clear the vector index.', 'jet-ai-search' ) );
			}
		} while ( $deleted >= self::CLEAR_BATCH );

		return true;

	}

	/**
	 * Candidate retrieval is specified in SEARCH-003 and not implemented yet. The error makes
	 * search fall back to keyword search (SEARCH-001).
	 *
	 * {@inheritdoc}
	 */
	public function search( array $embedding, array $options = [] ) {

		if ( $this->unavailable ) {
			return $this->unavailable;
		}

		return new \WP_Error(
			'jet_ai_search_vector_search_unavailable',
			__( 'Semantic search is not available for this vector index yet.', 'jet-ai-search' ),
			$this->error_data()
		);

	}

	/**
	 * Query shape SEARCH-003 uses, for readiness checks of the ANN index.
	 * The ordering expression must stay compatible with the HNSW index.
	 *
	 * @param  \wpdb  $wpdb
	 * @param  string $table
	 * @param  string $vector Vector text, bound as a value.
	 * @param  int    $limit
	 * @return string Prepared SQL.
	 */
	public static function search_sql( \wpdb $wpdb, $table, $vector, $limit ) {
		return $wpdb->prepare(
			"SELECT post_id, ordinal, source, VEC_L2_DISTANCE(embedding, %s) AS distance FROM `$table` ORDER BY VEC_L2_DISTANCE(embedding, %s) ASC LIMIT %d",
			$vector,
			$vector,
			$limit
		);
	}

	/**
	 * Validate a replacement and turn it into rows. Sends no SQL.
	 *
	 * @param  int   $post_id
	 * @param  array $fragments
	 * @return array|\WP_Error Rows keyed by ordinal, or an error naming the first problem.
	 */
	private function validate( $post_id, array $fragments ) {

		if ( ! is_numeric( $post_id ) || (int) $post_id <= 0 || (int) $post_id != $post_id ) { // phpcs:ignore Universal.Operators.StrictComparisons
			return $this->invalid( __( 'The post ID is not valid.', 'jet-ai-search' ) );
		}

		$dimension = (int) $this->generation['dimension'];
		$rows      = [];

		foreach ( array_values( $fragments ) as $ordinal => $fragment ) {

			$embedding = isset( $fragment['embedding'] ) ? $fragment['embedding'] : null;

			if ( ! is_array( $embedding ) || count( $embedding ) !== $dimension ) {
				/* translators: %d: embedding dimension */
				return $this->invalid( sprintf( __( 'Every fragment needs an embedding of exactly %d numbers.', 'jet-ai-search' ), $dimension ) );
			}

			$vector = [];

			foreach ( $embedding as $value ) {

				if ( ! is_int( $value ) && ! is_float( $value ) && ! ( is_string( $value ) && is_numeric( $value ) ) ) {
					return $this->invalid( __( 'An embedding contains a value that is not a number.', 'jet-ai-search' ) );
				}

				$value = (float) $value;

				if ( ! is_finite( $value ) || abs( $value ) > self::FLOAT32_MAX ) {
					return $this->invalid( __( 'An embedding contains a value outside the single-precision range.', 'jet-ai-search' ) );
				}

				// Round to float32 first, so the text below parses back to this exact value.
				$vector[] = unpack( 'g', pack( 'g', $value ) )[1];

			}

			$source = isset( $fragment['source'] ) ? (string) $fragment['source'] : '';

			if ( '' === $source || strlen( $source ) > 64 ) {
				return $this->invalid( __( 'Every fragment needs a post type of at most 64 characters.', 'jet-ai-search' ) );
			}

			$rows[ $ordinal ] = [
				'source'     => $source,
				'post_title' => isset( $fragment['post_title'] ) ? (string) $fragment['post_title'] : '',
				'post_url'   => isset( $fragment['post_url'] ) ? (string) $fragment['post_url'] : '',
				'fragment'   => isset( $fragment['fragment'] ) ? (string) $fragment['fragment'] : '',
				// json_encode() is locale-independent and writes the shortest exact form of each value.
				'embedding'  => wp_json_encode( $vector ),
			];

		}

		return $rows;

	}

	/**
	 * Decode stored vector text into D float32 values as PHP floats.
	 *
	 * @param  string|null $text
	 * @return float[]|null Null when NULL, malformed, of the wrong length or not finite.
	 */
	private function decode( $text ) {

		if ( ! is_string( $text ) ) {
			return null;
		}

		$values = json_decode( $text, true );

		if ( ! is_array( $values ) || count( $values ) !== (int) $this->generation['dimension'] ) {
			return null;
		}

		$vector = [];

		foreach ( $values as $value ) {
			if ( ( ! is_int( $value ) && ! is_float( $value ) ) || ! is_finite( (float) $value ) ) {
				return null;
			}
			// VEC_AS_TEXT prints the shortest float32 form; re-round so values equal the stored float32.
			$vector[] = unpack( 'g', pack( 'g', (float) $value ) )[1];
		}

		return $vector;

	}

	/**
	 * @return string
	 */
	private function table() {
		return $this->generation['table'];
	}

	/**
	 * Roll back the open transaction and return a storage error for the failed statement.
	 *
	 * @param  string $message
	 * @return \WP_Error
	 */
	private function rollback( $message ) {
		$error = $this->storage_error( $message );
		$this->wpdb->query( 'ROLLBACK' );
		return $error;
	}

	/**
	 * @param  string $message Display-safe message.
	 * @return \WP_Error
	 */
	private function storage_error( $message ) {
		return new \WP_Error( 'jet_ai_search_vector_storage', $message, $this->error_data( [ 'db_error' => $this->wpdb->last_error ] ) );
	}

	/**
	 * @param  string $message Display-safe message.
	 * @return \WP_Error
	 */
	private function invalid( $message ) {
		return new \WP_Error( 'jet_ai_search_vector_invalid_fragment', $message, $this->error_data() );
	}

	/**
	 * @param  array $extra
	 * @return array
	 */
	private function error_data( array $extra = [] ) {
		return array_merge( [
			'backend'    => 'mysql_vector',
			'generation' => $this->generation ? (int) $this->generation['generation'] : null,
		], $extra );
	}

}
