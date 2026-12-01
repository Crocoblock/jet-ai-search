<?php
namespace JET_AI_Search\Vector_Index\Adapters\Mysql_Vector;

use JET_AI_Search\Settings;
use JET_AI_Search\Vector_Index\Adapters\Mysql_Scan\Index as Scan_Index;
use JET_AI_Search\Vector_Index\Index_Interface;
use JET_AI_Search\Vector_Index\Transaction;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * MySQL 9 native vector storage and exact retrieval for one generation.
 *
 * Rows are keyed by (post_id, ordinal) and hold the embedding as VECTOR(D), written and read
 * as hexadecimal little-endian float32 bytes (exact, ASCII-only SQL). Every value is bound
 * through wpdb::prepare(); the table name comes from Generations. Failures are returned as
 * WP_Error with a display-safe message; the raw server error goes in the error data.
 */
class Index implements Index_Interface {

	/**
	 * Largest finite single-precision magnitude.
	 */
	const FLOAT32_MAX = 3.4028234663852886e38;

	/**
	 * Rows removed per statement by clear(), to keep each statement small.
	 */
	const CLEAR_BATCH = 1000;

	/**
	 * Maximum number of fragment rows fetched by one search read.
	 */
	const SEARCH_BATCH = 500;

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
	 * @var array Saved distance capability (STORE-003), used by search ranking.
	 */
	private $capabilities;

	/**
	 * Seconds to wait for another writer of the same post.
	 */
	const LOCK_TIMEOUT = 10;

	/**
	 * @param \wpdb          $wpdb        Connection of the site.
	 * @param array|null     $generation  { generation, dimension, table? }. Null when there is no usable generation.
	 * @param \WP_Error|null $unavailable  Error every operation returns when the generation is unusable.
	 * @param array          $capabilities Saved distance capability.
	 */
	public function __construct( \wpdb $wpdb, $generation, $unavailable = null, array $capabilities = [] ) {

		$this->wpdb         = $wpdb;
		$this->generation   = $generation;
		$this->unavailable  = $unavailable;
		$this->capabilities = $capabilities;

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
	 * Validates the whole set first, then deletes and inserts in one transaction. A named lock
	 * per site, generation and post serializes writers of the same post; InnoDB gap locks
	 * would deadlock two first inserts of an absent post instead.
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
		$lock    = 'jas_vec_' . md5( $table . ':' . $post_id );

		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock, self::LOCK_TIMEOUT ) ) ) {
			return $this->storage_error( __( 'Another update of this post is still running in the vector index.', 'jet-ai-search' ) );
		}

		$result = $this->write_rows( $post_id, $rows );

		$wpdb->query( $wpdb->prepare( 'DO RELEASE_LOCK(%s)', $lock ) );

		return $result;

	}

	/**
	 * Delete and insert one post's rows in a transaction. The caller holds the post's lock.
	 *
	 * @param  int   $post_id
	 * @param  array $rows Validated rows keyed by ordinal.
	 * @return true|\WP_Error
	 */
	private function write_rows( $post_id, array $rows ) {

		$wpdb  = $this->wpdb;
		$table = $this->table();

		$refused = $this->prepare_transaction(
			Transaction::READ_WRITE,
			__( 'Could not start writing to the vector index.', 'jet-ai-search' ),
			__( 'The vector index cannot be changed while another database transaction is open on this connection.', 'jet-ai-search' )
		);
		if ( $refused ) {
			return $refused;
		}

		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			return $this->storage_error( __( 'Could not start writing to the vector index.', 'jet-ai-search' ) );
		}

		if ( false === $wpdb->query( $wpdb->prepare( "DELETE FROM `$table` WHERE post_id = %d", $post_id ) ) ) {
			return $this->rollback( __( 'Could not remove the previous fragments from the vector index.', 'jet-ai-search' ) );
		}

		foreach ( $rows as $ordinal => $row ) {

			$inserted = $wpdb->query( $wpdb->prepare(
				"INSERT INTO `$table` (post_id, ordinal, source, post_title, post_url, fragment, embedding) VALUES (%d, %d, %s, %s, %s, %s, UNHEX(%s))",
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

		$refused = $this->prepare_transaction(
			Transaction::SNAPSHOT,
			__( 'Could not read the vector index.', 'jet-ai-search' ),
			__( 'The vector index cannot be read while another database transaction is open on this connection.', 'jet-ai-search' )
		);
		if ( $refused ) {
			return $refused;
		}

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
			"SELECT post_id, ordinal, source, post_title, post_url, fragment, HEX(embedding) AS embedding FROM `$table` WHERE post_id IN ($placeholders) ORDER BY post_id ASC, ordinal ASC",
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
	 * Deletes in bounded batches instead of TRUNCATE, which needs the DROP privilege.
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
	 * {@inheritdoc}
	 *
	 * Searches the bound live or staging generation in one read-only snapshot.
	 * If the native ranking statement fails, the search is ranked in PHP in a new snapshot
	 * and native ranking is turned off for this server version.
	 */
	public function search( array $embedding, array $options = [] ) {

		if ( $this->unavailable ) {
			return $this->unavailable;
		}

		if ( count( $embedding ) !== (int) $this->generation['dimension'] ) {
			return $this->invalid_query();
		}
		foreach ( $embedding as $value ) {
			if ( ( ! is_int( $value ) && ! is_float( $value ) ) || ! is_finite( $value ) || abs( $value ) > self::FLOAT32_MAX ) {
				return $this->invalid_query();
			}
		}

		$query_bytes = pack( 'g*', ...array_values( $embedding ) );
		$embedding   = array_values( unpack( 'g*', $query_bytes ) );
		$types       = array_values( array_diff( array_filter( (array) ( $options['post_types'] ?? [] ), 'is_string' ), [ 'any' ] ) );
		$threshold   = (float) ( $options['threshold'] ?? Settings::DEFAULT_STRICTNESS );
		$limit       = (int) ( $options['limit'] ?? Settings::DEFAULT_LIMIT );
		$filter      = $types ? ' AND source IN (' . implode( ', ', array_fill( 0, count( $types ), '%s' ) ) . ')' : '';
		$wpdb        = $this->wpdb;
		$suppressed  = $wpdb->suppress_errors( true );
		$message     = __( 'Could not search the vector index.', 'jet-ai-search' );
		$open        = false;
		$disable     = false;

		try {
			$connection = $this->begin_snapshot( $message );
			if ( is_wp_error( $connection ) ) {
				return $connection;
			}
			$open = true;

			$hits = null;
			if ( true === ( $this->capabilities['distance'] ?? false ) ) {
				$sql = Sql_Search::prepare( $wpdb, $this->table(), $filter, $types, $embedding, $query_bytes, $threshold, $limit );
				if ( false === $wpdb->query( $sql ) ) {
					// Rank this search in PHP instead. The failed statement may have ended the
					// transaction or the connection, so the PHP scan gets a snapshot of its own.
					$disable = true;
					$open    = false;
					$wpdb->query( 'ROLLBACK' );
					$connection = $this->begin_snapshot( $message );
					if ( is_wp_error( $connection ) ) {
						return $connection;
					}
					$open = true;
				} elseif ( $connection !== $wpdb->dbh ) {
					return $this->storage_error( $message );
				} else {
					$ranked = $wpdb->last_result;
					$status = $ranked[0]->status ?? null;
					if ( 'corrupt' === $status ) {
						return $this->corrupt_search_data();
					}
					if ( 'verify' !== $status ) {
						$hits = array_map( static function ( $row ) {
							return [ 'post_id' => (int) $row->post_id, 'distance' => (float) $row->distance ];
						}, $ranked );
					}
					unset( $ranked );
				}
			}

			if ( null === $hits ) {
				$hits = $this->search_fragments( $embedding, $filter, $types, $threshold, $limit, $connection );
				if ( is_wp_error( $hits ) ) {
					return $hits;
				}
			}
			if ( false === $wpdb->query( 'COMMIT' ) || $connection !== $wpdb->dbh ) {
				return $this->storage_error( $message );
			}
			$open = false;
			return $hits;
		} finally {
			if ( $open ) {
				$wpdb->query( 'ROLLBACK' );
			}
			if ( $disable ) {
				( new Adapter( $wpdb ) )->disable_native_ranking();
			}
			$wpdb->suppress_errors( $suppressed );
		}

	}

	/**
	 * Start the read-only snapshot that every read of one search uses.
	 *
	 * @param string $message Display-safe failure message.
	 * @return mixed|\WP_Error The wpdb handle that owns the snapshot, or the failure.
	 */
	private function begin_snapshot( $message ) {

		$wpdb = $this->wpdb;

		$refused = $this->prepare_transaction(
			Transaction::SNAPSHOT,
			$message,
			__( 'The vector index cannot be searched while another database transaction is open on this connection.', 'jet-ai-search' )
		);
		if ( $refused ) {
			return $refused;
		}
		$connection = $wpdb->dbh;
		if ( false === $wpdb->query( 'START TRANSACTION READ ONLY, WITH CONSISTENT SNAPSHOT' ) ) {
			return $this->storage_error( $message );
		}
		if ( $connection !== $wpdb->dbh ) {
			$error = $this->storage_error( $message );
			$wpdb->query( 'ROLLBACK' );
			return $error;
		}

		return $connection;
	}

	/**
	 * Score eligible fragments in the caller's snapshot, retaining a single page.
	 *
	 * @param float[] $query Rounded query coordinates.
	 * @param string $filter Optional source predicate containing placeholders.
	 * @param string[] $types Values for the source predicate.
	 * @param float $threshold Exclusive cutoff.
	 * @param int $limit Distinct-post result cap, or zero for unlimited.
	 * @param mixed $connection The wpdb handle that owns the read snapshot.
	 * @return array|\WP_Error Ranked hits or the first read or decoding failure.
	 */
	private function search_fragments( array $query, $filter, array $types, $threshold, $limit, $connection ) {

		$wpdb = $this->wpdb;
		$table = $this->table();
		$post_id = 0;
		$ordinal = -1;
		$best = [];

		do {
			$sql = $wpdb->prepare(
				"SELECT post_id, ordinal, HEX(embedding) AS embedding FROM `$table`
				WHERE (post_id > %d OR (post_id = %d AND ordinal > %d))$filter
				ORDER BY post_id, ordinal LIMIT %d",
				array_merge( [ $post_id, $post_id, $ordinal ], $types, [ self::SEARCH_BATCH ] )
			);
			if ( false === $wpdb->query( $sql ) || $connection !== $wpdb->dbh ) {
				return $this->storage_error( __( 'Could not read fragments for vector search.', 'jet-ai-search' ) );
			}
			$rows = $wpdb->last_result;

			foreach ( $rows as $row ) {
				$post_id = (int) $row->post_id;
				$ordinal = (int) $row->ordinal;
				$vector = $this->decode( $row->embedding );
				if ( null === $vector ) {
					return $this->corrupt_search_data();
				}
				$distance = Scan_Index::distance( $vector, $query );
				if ( $distance < $threshold && ( ! isset( $best[ $post_id ] ) || $distance < $best[ $post_id ] ) ) {
					$best[ $post_id ] = $distance;
				}
			}

			$count = count( $rows );
			unset( $rows, $row, $vector );
		} while ( self::SEARCH_BATCH === $count );

		$ids = array_keys( $best );
		usort( $ids, static function ( $a, $b ) use ( $best ) {
			return ( $best[ $a ] <=> $best[ $b ] ) ?: ( $a <=> $b );
		} );
		$hits = [];
		foreach ( $ids as $id ) {
			$hits[] = [ 'post_id' => $id, 'distance' => $best[ $id ] ];
			if ( $limit === count( $hits ) ) {
				break;
			}
		}
		return $hits;
	}

	/**
	 * @return \WP_Error Display-safe error for an invalid query vector.
	 */
	private function invalid_query() {
		return new \WP_Error(
			'jet_ai_search_vector_invalid_query',
			__( 'The query embedding is not valid for this vector index.', 'jet-ai-search' ),
			$this->error_data()
		);
	}

	/**
	 * @return \WP_Error Display-safe error for an invalid eligible fragment.
	 */
	private function corrupt_search_data() {
		return new \WP_Error(
			'jet_ai_search_vector_corrupt',
			__( 'The vector index contains an invalid embedding.', 'jet-ai-search' ),
			$this->error_data()
		);
	}

	/**
	 * Saved distance capability this strategy was built with (SEARCH-003 picks its ranking path from it).
	 *
	 * @return array { @type string $server_version, @type bool $distance, @type int $checked_at }
	 */
	public function get_capabilities() {
		return $this->capabilities;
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

				$vector[] = $value;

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
				// Little-endian float32 bytes as hex: exact, and keeps the SQL text ASCII.
				'embedding'  => bin2hex( pack( 'g*', ...$vector ) ),
			];

		}

		return $rows;

	}

	/**
	 * Decode HEX(embedding) into D float32 values as PHP floats.
	 *
	 * @param  string|null $hex
	 * @return float[]|null Null when NULL, malformed, of the wrong length or not finite.
	 */
	private function decode( $hex ) {

		$dimension = (int) $this->generation['dimension'];

		if ( ! is_string( $hex ) || strlen( $hex ) !== 8 * $dimension || ! ctype_xdigit( $hex ) ) {
			return null;
		}

		$vector = array_values( unpack( 'g*', hex2bin( $hex ) ) );

		foreach ( $vector as $value ) {
			if ( ! is_finite( $value ) ) {
				return null;
			}
		}

		return $vector;

	}

	/**
	 * {@inheritdoc}
	 *
	 * The bound generation's own dimension, from the metadata the strategy was built with.
	 */
	public function get_dimension() {
		return $this->unavailable ? $this->unavailable : (int) $this->generation['dimension'];
	}

	/**
	 * {@inheritdoc}
	 *
	 * A generation is only bound once it is complete, so a usable strategy is always complete.
	 */
	public function is_complete() {
		return $this->unavailable ? $this->unavailable : true;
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
	 * Set up the next transaction, or refuse when the caller left one open on this connection.
	 *
	 * @param  string $characteristic Transaction::READ_WRITE or Transaction::SNAPSHOT.
	 * @param  string $message        Display-safe message for any other failure.
	 * @param  string $open_message   Display-safe message for an open caller transaction.
	 * @return \WP_Error|null Null when the transaction may start. On an error no transaction
	 *                        statement may follow, so the caller's work stays uncommitted.
	 */
	private function prepare_transaction( $characteristic, $message, $open_message ) {
		$refusal = Transaction::prepare( $this->wpdb, $characteristic );
		if ( null === $refusal ) {
			return null;
		}
		return $this->storage_error( Transaction::OPEN === $refusal ? $open_message : $message );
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
