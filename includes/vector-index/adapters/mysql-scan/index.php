<?php
namespace JET_AI_Search\Vector_Index\Adapters\Mysql_Scan;

use JET_AI_Search\Data;
use JET_AI_Search\Vector_Index\Distance;
use JET_AI_Search\Vector_Index\Index_Interface;
use JET_AI_Search\Vector_Index\Transaction;
use JET_AI_Search\Vector_Index\Vector_Codec;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Stock MySQL storage with exact PHP scan retrieval (STORE-002, SEARCH-002).
 *
 * This is the original plugin implementation moved behind the shared contract.
 *
 * Embeddings are little-endian float32 BLOBs of 4 × D bytes (Vector_Codec, STORE-002).
 *
 * The embedding dimension D of the table is kept in the autoloaded site option RECORD_OPTION,
 * `{ dimension: int, complete: bool }` (API-002). Without a record, an empty or missing table is
 * unbound and a table with rows has the D of its stored byte length.
 */
class Index implements Index_Interface {

	/**
	 * Site option recording the table's dimension and whether its last rebuild finished.
	 * Always read and written through the index's own connection, so it belongs to the same site
	 * as the fragment table.
	 */
	const RECORD_OPTION = 'jet_ai_search_mysql_scan_dimension';

	/**
	 * Seconds to wait for the site's index lock (see with_lock()).
	 */
	const LOCK_TIMEOUT = 10;

	/**
	 * Fragment rows read per keyset page during search (SEARCH-002).
	 */
	const SEARCH_BATCH = 500;

	/**
	 * @var DB
	 */
	private $db;

	public function __construct( DB $db ) {
		$this->db = $db;
	}

	/**
	 * @return \wpdb
	 */
	private function wpdb() {
		return $this->db->wpdb();
	}

	/**
	 * Build a WP_Error from the latest database error.
	 *
	 * @param  string $message
	 * @return \WP_Error
	 */
	private function db_error( $message ) {
		return new \WP_Error( 'jet_ai_search_index_db_error', $message, [
			'backend'  => 'mysql_scan',
			'db_error' => $this->wpdb()->last_error,
		] );
	}

	/**
	 * {@inheritdoc}
	 */
	public function replace_post_fragments( $post_id, array $fragments ) {

		$post_id = absint( $post_id );

		if ( ! $post_id ) {
			return new \WP_Error( 'jet_ai_search_invalid_post', 'Invalid post ID.' );
		}

		if ( empty( $fragments ) ) {
			return $this->delete_post( $post_id );
		}

		// Clear may not run between validating against the record and committing the rows, or rows
		// could outlive their record (API-002).
		return $this->with_lock( function () use ( $post_id, $fragments ) {
			return $this->write_post( $post_id, $fragments );
		} );

	}

	/**
	 * Validate and store one post's fragments. Runs under with_lock().
	 *
	 * @param  int   $post_id
	 * @param  array $fragments Non-empty set.
	 * @return true|\WP_Error
	 */
	private function write_post( $post_id, array $fragments ) {

		// Encode every vector before any statement: D finite numbers within the float32 range.
		$encoded = [];

		foreach ( $fragments as $fragment ) {

			if ( empty( $fragment['embedding'] ) || ! is_array( $fragment['embedding'] ) ) {
				return new \WP_Error( 'jet_ai_search_invalid_fragment', 'Fragment has no embedding.' );
			}

			$bytes = Vector_Codec::encode( $fragment['embedding'], count( $fragment['embedding'] ) );

			if ( null === $bytes ) {
				return new \WP_Error( 'jet_ai_search_invalid_fragment', 'Embeddings must contain only finite numbers within the single-precision range.' );
			}

			$encoded[] = $bytes;

		}

		// Validate every vector against the recorded D before any statement (API-002). The first
		// non-empty write records D; it runs before SET TRANSACTION so it cannot consume it.
		$valid = $this->validate_dimension( $fragments );

		if ( is_wp_error( $valid ) ) {
			return $valid;
		}

		// START TRANSACTION and the table's DDL would commit a transaction the caller left open
		// (STORE-002 Caller transactions). On a refusal no transaction statement may follow.
		$refusal = Transaction::prepare( $this->wpdb(), Transaction::READ_WRITE );

		if ( Transaction::OPEN === $refusal ) {
			return $this->db_error( 'The search index cannot be changed while another database transaction is open on this connection.' );
		}

		if ( null !== $refusal ) {
			return $this->db_error( 'Could not start writing to the search index.' );
		}

		if ( ! $this->db->create_table() ) {
			return $this->db_error( 'Could not create the embeddings index table.' );
		}

		$rows = [];

		foreach ( array_values( $fragments ) as $position => $fragment ) {

			$rows[] = [
				'post_id'    => $post_id,
				'post_title' => isset( $fragment['post_title'] ) ? (string) $fragment['post_title'] : '',
				'post_url'   => isset( $fragment['post_url'] ) ? (string) $fragment['post_url'] : '',
				'fragment'   => isset( $fragment['fragment'] ) ? (string) $fragment['fragment'] : '',
				// Bound as %s: mysqli escaping keeps every byte of the BLOB (STORE-002).
				'embedding'  => $encoded[ $position ],
				'source'     => isset( $fragment['source'] ) ? (string) $fragment['source'] : '',
			];

		}

		$wpdb  = $this->wpdb();
		$table = $this->db->table();

		// Delete + insert in one transaction so a failed write keeps the previous rows (InnoDB).
		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			return $this->db_error( 'Could not start writing to the search index.' );
		}

		if ( false === $wpdb->delete( $table, [ 'post_id' => $post_id ], [ '%d' ] ) ) {
			$error = $this->db_error( 'Could not remove previous fragments.' );
			$wpdb->query( 'ROLLBACK' );
			return $error;
		}

		foreach ( $rows as $row ) {
			if ( ! $wpdb->insert( $table, $row, [ '%d', '%s', '%s', '%s', '%s', '%s' ] ) ) {
				$error = $this->db_error( 'Could not store a fragment.' );
				$wpdb->query( 'ROLLBACK' );
				return $error;
			}
		}

		if ( false === $wpdb->query( 'COMMIT' ) ) {
			$error = $this->db_error( 'Could not commit fragments.' );
			$wpdb->query( 'ROLLBACK' );
			return $error;
		}

		return true;

	}

	/**
	 * {@inheritdoc}
	 */
	public function read_post_batch( $after_post_id, $limit ) {

		$after_post_id = absint( $after_post_id );
		$limit         = max( 1, absint( $limit ) );

		if ( ! $this->db->is_table_exists() ) {
			return [ 'posts' => [], 'next_cursor' => $after_post_id, 'done' => true ];
		}

		$schema = $this->db->check_embedding_column();

		if ( is_wp_error( $schema ) ) {
			return $schema;
		}

		$wpdb  = $this->wpdb();
		$table = $this->db->table();

		// Fetch one extra ID to know whether the end of the index is reached.
		$ids = $wpdb->get_col( $wpdb->prepare(
			"SELECT DISTINCT post_id FROM `$table` WHERE post_id > %d ORDER BY post_id ASC LIMIT %d",
			$after_post_id,
			$limit + 1
		) );

		if ( $wpdb->last_error ) {
			return $this->db_error( 'Could not read indexed posts.' );
		}

		$ids  = array_map( 'absint', $ids );
		$done = count( $ids ) <= $limit;
		$ids  = array_slice( $ids, 0, $limit );

		if ( empty( $ids ) ) {
			return [ 'posts' => [], 'next_cursor' => $after_post_id, 'done' => true ];
		}

		$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );

		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT ID, post_id, post_title, post_url, fragment, embedding, source FROM `$table` WHERE post_id IN ($placeholders) ORDER BY post_id ASC, ID ASC",
			$ids
		), ARRAY_A );

		if ( $wpdb->last_error ) {
			return $this->db_error( 'Could not read indexed fragments.' );
		}

		$posts     = [];
		$dimension = null;

		foreach ( (array) $rows as $row ) {

			$post_id = absint( $row['post_id'] );

			if ( null === $dimension ) {
				$dimension = $this->get_dimension();
				if ( is_wp_error( $dimension ) ) {
					return $dimension;
				}
			}

			// Finite float32 values, as stored (STORE-002 export).
			$embedding = Vector_Codec::decode( $row['embedding'], (int) $dimension );

			if ( null === $embedding ) {
				return $this->corrupt_error( $post_id, $row['embedding'], $dimension );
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

		if ( ! $this->db->is_table_exists() ) {
			return true;
		}

		if ( false === $this->wpdb()->delete( $this->db->table(), [ 'post_id' => absint( $post_id ) ], [ '%d' ] ) ) {
			return $this->db_error( 'Could not delete post fragments.' );
		}

		return true;

	}

	/**
	 * {@inheritdoc}
	 */
	public function count_indexed_posts_by_type() {

		if ( ! $this->db->is_table_exists() ) {
			return [];
		}

		$wpdb  = $this->wpdb();
		$table = $this->db->table();
		$rows  = $wpdb->get_results(
			"SELECT `source`, COUNT( DISTINCT `post_id` ) AS total FROM `$table` GROUP BY `source`",
			ARRAY_A
		);

		if ( $wpdb->last_error ) {
			return $this->db_error( 'Could not count indexed posts.' );
		}

		$result = [];

		foreach ( (array) $rows as $row ) {
			$result[ $row['source'] ] = absint( $row['total'] );
		}

		return $result;

	}

	/**
	 * {@inheritdoc}
	 */
	public function clear() {

		return $this->with_lock( function () {

			if ( $this->db->is_table_exists() ) {

				$table = $this->db->table();

				if ( false === $this->wpdb()->query( "TRUNCATE TABLE `$table`" ) ) {
					return $this->db_error( 'Could not clear the index.' );
				}

			}

			// An empty table is unbound: the next write records its own D (API-002).
			if ( ! $this->write_record( null ) ) {
				return $this->db_error( 'Could not clear the embedding dimension of the search index.' );
			}

			return true;

		} );

	}

	/**
	 * Exact PHP scan over all eligible fragments (SEARCH-002).
	 *
	 * {@inheritdoc}
	 */
	public function search( array $embedding, array $options = [] ) {

		$post_types = ! empty( $options['post_types'] ) ? array_values( array_filter( (array) $options['post_types'], 'is_string' ) ) : [];
		$post_types = array_values( array_diff( $post_types, [ 'any' ] ) );
		$threshold  = isset( $options['threshold'] ) ? floatval( $options['threshold'] ) : 0.7;
		$limit      = isset( $options['limit'] ) ? absint( $options['limit'] ) : 10;

		if ( empty( $embedding ) || ! $this->db->is_table_exists() ) {
			return [];
		}

		$dimension = $this->get_dimension();

		if ( is_wp_error( $dimension ) ) {
			return $dimension;
		}

		if ( null === $dimension ) {
			return [];
		}

		if ( count( $embedding ) !== $dimension ) {
			return new \WP_Error( 'jet_ai_search_invalid_query', sprintf( 'The query embedding has %1$d numbers, but the index uses %2$d.', count( $embedding ), $dimension ) );
		}

		// Decoded rows are keyed 1 … D (Vector_Codec::decode_unchecked()); key the query the same way.
		$embedding = array_combine( range( 1, $dimension ), array_map( 'floatval', array_values( $embedding ) ) );
		$best      = $this->scan_best_fragments( $embedding, $post_types, $dimension, $threshold );

		if ( is_wp_error( $best ) ) {
			return $best;
		}

		// Ascending distance; equal distances keep row order, so results match the full-scan sort.
		uasort( $best, function ( $a, $b ) {
			return $a[1] <=> $b[1] ?: $a[0] <=> $b[0];
		} );

		$hits = [];

		foreach ( $best as $post_id => $match ) {

			$hits[] = [
				'post_id'  => $post_id,
				'distance' => $match[1],
			];

			if ( $limit && count( $hits ) >= $limit ) {
				break;
			}

		}

		return $hits;

	}

	/**
	 * Score eligible fragments from one snapshot.
	 *
	 * @param  float[]  $embedding Query vector.
	 * @param  string[] $post_types Optional source filter.
	 * @param  int      $dimension Index dimension.
	 * @param  float    $threshold Exclusive cutoff.
	 * @return array|\WP_Error Best qualifying fragment per post: post_id => [ row ID, distance ].
	 */
	private function scan_best_fragments( array $embedding, array $post_types, $dimension, $threshold ) {

		$wpdb       = $this->wpdb();
		$table      = $this->db->table();
		$filter     = '';
		$read_error = 'Could not read embeddings for search.';

		if ( ! empty( $post_types ) ) {
			$filter = ' AND `source` IN (' . implode( ', ', array_fill( 0, count( $post_types ), '%s' ) ) . ')';
		}

		$type_sql      = $this->db->embedding_type_sql();
		$sql           = "SELECT ID, post_id, embedding, ($type_sql) AS embedding_type FROM `$table` WHERE ID > %d$filter ORDER BY ID ASC";
		$page_sql      = $sql . ' LIMIT %d';
		$first_args    = array_merge( [ 0 ], $post_types );
		$connection    = $wpdb->dbh;
		$owns_snapshot = false;

		// Small indexes need one statement. The extra row tells us when we must restart the scan
		// in a transaction so that every ranked row comes from the same snapshot.
		if ( false === $wpdb->query( $wpdb->prepare( $page_sql, array_merge( $first_args, [ self::SEARCH_BATCH + 1 ] ) ) ) || $connection !== $wpdb->dbh ) {
			return $this->db_error( $read_error );
		}

		if ( count( $wpdb->last_result ) > self::SEARCH_BATCH ) {
			$engine = $wpdb->get_var( $wpdb->prepare(
				'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
				$table
			) );

			if ( $connection !== $wpdb->dbh ) {
				return $this->db_error( $read_error );
			}

			$can_page = 'InnoDB' === $engine;
			$refusal  = $can_page ? Transaction::prepare( $wpdb, Transaction::SNAPSHOT ) : null;

			if ( $connection !== $wpdb->dbh ) {
				return $this->db_error( $read_error );
			}

			if ( ! $can_page || Transaction::OPEN === $refusal ) {
				// Use one SELECT for legacy table engines or when the caller owns the transaction.
				if ( false === $wpdb->query( $wpdb->prepare( $sql, $first_args ) ) || $connection !== $wpdb->dbh ) {
					return $this->db_error( $read_error );
				}
			} elseif ( null !== $refusal || false === $wpdb->query( 'START TRANSACTION READ ONLY, WITH CONSISTENT SNAPSHOT' ) ) {
				return $this->db_error( 'Could not start reading the search index.' );
			} else {
				$owns_snapshot = true;
			}
		}

		try {
			if ( $connection !== $wpdb->dbh ) {
				return $this->db_error( $read_error );
			}

			$best    = [];
			$last_id = 0;
			$cutoff  = Distance::cutoff( $threshold );

			do {
				$page_after = $last_id;

				if ( $owns_snapshot && (
					false === $wpdb->query( $wpdb->prepare( $page_sql, array_merge( [ $last_id ], $post_types, [ self::SEARCH_BATCH ] ) ) ) ||
					$connection !== $wpdb->dbh
				) ) {
					return $this->db_error( $read_error );
				}

				if ( ! empty( $wpdb->last_result ) ) {
					$schema = $this->db->check_embedding_type( $wpdb->last_result[0]->embedding_type );

					if ( is_wp_error( $schema ) ) {
						return $schema;
					}
				}

				foreach ( $wpdb->last_result as $row ) {
					$last_id = (int) $row->ID;
					$vector  = Vector_Codec::decode_unchecked( $row->embedding, $dimension );

					// Wrong length, or a NaN or infinity anywhere in the BLOB.
					if ( null === $vector ) {
						return $this->corrupt_error( absint( $row->post_id ), $row->embedding, $dimension );
					}

					$distance = Distance::within( $vector, $embedding, $dimension, $threshold, $cutoff, 1 );

					if ( null === $distance ) {
						continue;
					}

					$post_id = absint( $row->post_id );

					// The earliest row wins a tie, as in the former stable sort over the whole scan.
					if ( ! isset( $best[ $post_id ] ) || $distance < $best[ $post_id ][1] ) {
						$best[ $post_id ] = [ $last_id, $distance ];
					}
				}
			} while ( $owns_snapshot && count( $wpdb->last_result ) === self::SEARCH_BATCH && $last_id > $page_after );

			if ( $owns_snapshot && ( false === $wpdb->query( 'COMMIT' ) || $connection !== $wpdb->dbh ) ) {
				return $this->db_error( 'Could not finish reading the search index.' );
			}
			$owns_snapshot = false;

			return $best;
		} finally {
			if ( $owns_snapshot ) {
				$wpdb->query( 'ROLLBACK' );
			}
		}

	}

	/**
	 * {@inheritdoc}
	 *
	 * The recorded D; without a record, null for a missing or empty table and the stored D of a table
	 * with rows. Writes nothing.
	 */
	public function get_dimension() {

		$record = $this->get_record();

		if ( is_wp_error( $record ) ) {
			return $record;
		}

		if ( null !== $record ) {
			return $record['dimension'];
		}

		return $this->stored_dimension();

	}

	/**
	 * {@inheritdoc}
	 *
	 * False only while the record marks an in-place rebuild that has not finished.
	 */
	public function is_complete() {

		$record = $this->get_record();

		if ( is_wp_error( $record ) ) {
			return $record;
		}

		return null === $record ? true : $record['complete'];

	}

	/**
	 * Record the table's dimension for a target rebuild (Target_Lifecycle prepare and activate).
	 *
	 * @param  int  $dimension
	 * @param  bool $complete
	 * @return bool
	 */
	public function set_record( $dimension, $complete ) {
		return $this->write_record( [ 'dimension' => (int) $dimension, 'complete' => (bool) $complete ] );
	}

	/**
	 * The validated dimension record.
	 *
	 * @return array|null|\WP_Error { dimension: int, complete: bool }, null when absent.
	 */
	private function get_record() {

		$record = $this->read_record_value( false );

		return is_wp_error( $record ) ? $record : $this->parse_record( $record );

	}

	/**
	 * Validate a stored record value.
	 *
	 * @param  mixed $record
	 * @return array|null|\WP_Error
	 */
	private function parse_record( $record ) {

		if ( null === $record || false === $record ) {
			return null;
		}

		if ( ! is_array( $record ) || ! isset( $record['dimension'] ) || null === Data::parse_dimension( $record['dimension'] ) ) {
			return new \WP_Error( 'jet_ai_search_dimension_record', __( 'The Stock MySQL index has an unreadable embedding dimension record.', 'jet-ai-search' ), [ 'backend' => 'mysql_scan' ] );
		}

		return [ 'dimension' => (int) $record['dimension'], 'complete' => ! empty( $record['complete'] ) ];

	}

	/**
	 * Whether the index uses WordPress's own connection, whose option cache it can share.
	 *
	 * @return bool
	 */
	private function is_wordpress_connection() {
		return isset( $GLOBALS['wpdb'] ) && $this->wpdb() === $GLOBALS['wpdb'];
	}

	/**
	 * Read the stored record value from this index's site.
	 *
	 * On WordPress's own connection the autoloaded option comes from the option cache, so a search
	 * pays no query for it (API-002 performance). Another connection, or $fresh, reads the row.
	 *
	 * @param  bool $fresh Bypass the option cache.
	 * @return mixed|\WP_Error Unserialized value, null when absent.
	 */
	private function read_record_value( $fresh ) {

		if ( ! $fresh && $this->is_wordpress_connection() ) {
			return get_option( self::RECORD_OPTION, null );
		}

		$wpdb = $this->wpdb();
		$raw  = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::RECORD_OPTION ) );

		if ( $wpdb->last_error ) {
			return $this->db_error( 'Could not read the embedding dimension of the search index.' );
		}

		return null === $raw ? null : maybe_unserialize( $raw );

	}

	/**
	 * Store or delete the record in this index's site options table.
	 *
	 * @param  array|null $record Null deletes it.
	 * @return bool
	 */
	private function write_record( $record ) {

		$wpdb = $this->wpdb();

		if ( null === $record ) {
			$result = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", self::RECORD_OPTION ) );
		} else {
			$result = $wpdb->query( $wpdb->prepare(
				"INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'yes') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value), autoload = 'yes'",
				self::RECORD_OPTION,
				maybe_serialize( $record )
			) );
		}

		$this->forget_cached_record();

		return false !== $result;

	}

	/**
	 * Drop WordPress's cached copy after a direct write on its own connection.
	 */
	private function forget_cached_record() {
		if ( $this->is_wordpress_connection() ) {
			wp_cache_delete( self::RECORD_OPTION, 'options' );
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( 'notoptions', 'options' );
		}
	}

	/**
	 * Run $work while holding the site's index lock.
	 *
	 * Replacements and Clear take it, so a Clear cannot fall between validating a replacement against
	 * the dimension record and committing its rows. The lock is a MySQL named lock: it is not
	 * transactional and never commits a caller's transaction.
	 *
	 * @param  callable $work Returns true or a WP_Error.
	 * @return true|\WP_Error
	 */
	private function with_lock( callable $work ) {

		$wpdb = $this->wpdb();
		$lock = 'jet_ai_scan_' . md5( $wpdb->dbname . '.' . $this->db->table() );

		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock, self::LOCK_TIMEOUT ) ) ) {
			return $this->db_error( 'Another change to the search index is in progress. Try again shortly.' );
		}

		try {
			return $work();
		} finally {
			$wpdb->query( $wpdb->prepare( 'DO RELEASE_LOCK(%s)', $lock ) );
		}

	}

	/**
	 * D of a stored row, for a table without a record: its byte length / 4. Read-only.
	 *
	 * @return int|null|\WP_Error Null for a missing or empty table.
	 */
	private function stored_dimension() {

		if ( ! $this->db->is_table_exists() ) {
			return null;
		}

		$wpdb     = $this->wpdb();
		$table    = $this->db->table();
		$type_sql = $this->db->embedding_type_sql();
		$row      = $wpdb->get_row( "SELECT post_id, LENGTH(embedding) AS byte_length, ($type_sql) AS embedding_type FROM `$table` ORDER BY ID ASC LIMIT 1" );

		if ( $wpdb->last_error ) {
			return $this->db_error( 'Could not read the search index.' );
		}

		if ( null === $row ) {
			return null;
		}

		$schema = $this->db->check_embedding_type( $row->embedding_type );

		if ( is_wp_error( $schema ) ) {
			return $schema;
		}

		$length    = (int) $row->byte_length;
		$dimension = 0 === $length % 4 ? Data::parse_dimension( intdiv( $length, 4 ) ) : null;

		if ( null === $dimension ) {
			return new \WP_Error(
				'jet_ai_search_malformed_vector',
				sprintf( 'The search index holds an embedding of %d bytes, which is not a supported dimension.', $length ),
				[ 'backend' => 'mysql_scan', 'post_id' => absint( $row->post_id ) ]
			);
		}

		return $dimension;

	}

	/**
	 * Check that every fragment has the table's D, recording D on the first non-empty write.
	 *
	 * Without a record, a table with rows is recorded at its stored D and an empty one at the
	 * fragments' D. The record is inserted only if absent, in one statement, then read back from the
	 * database: of two concurrent first writers with different lengths, one fails here without writing.
	 *
	 * @param  array $fragments
	 * @return true|\WP_Error
	 */
	private function validate_dimension( array $fragments ) {

		$length = null;

		foreach ( $fragments as $fragment ) {

			if ( empty( $fragment['embedding'] ) || ! is_array( $fragment['embedding'] ) ) {
				return new \WP_Error( 'jet_ai_search_invalid_fragment', 'Fragment has no embedding.' );
			}

			$count = count( $fragment['embedding'] );

			if ( null !== $length && $count !== $length ) {
				return new \WP_Error( 'jet_ai_search_invalid_fragment', 'Fragments of one post must have embeddings of the same length.' );
			}

			$length = $count;

		}

		$record = $this->get_record();

		if ( is_wp_error( $record ) ) {
			return $record;
		}

		if ( null === $record ) {

			$stored = $this->stored_dimension();

			if ( is_wp_error( $stored ) ) {
				return $stored;
			}

			$dimension = null === $stored ? $length : $stored;

			if ( null === Data::parse_dimension( $dimension ) ) {
				return $this->invalid_length( $length );
			}

			$record = $this->insert_record( $dimension );

			if ( is_wp_error( $record ) ) {
				return $record;
			}

		}

		return $length === $record['dimension'] ? true : $this->invalid_length( $length, $record['dimension'] );

	}

	/**
	 * Insert the record unless one exists, then return the record actually stored.
	 *
	 * @param  int $dimension
	 * @return array|\WP_Error
	 */
	private function insert_record( $dimension ) {

		$wpdb  = $this->wpdb();
		$value = maybe_serialize( [ 'dimension' => (int) $dimension, 'complete' => true ] );

		$wpdb->query( $wpdb->prepare(
			"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'yes')",
			self::RECORD_OPTION,
			$value
		) );

		$this->forget_cached_record();

		// Read back from the same site's table, past any cache: another writer may have won.
		$stored = $this->read_record_value( true );

		if ( is_wp_error( $stored ) ) {
			return $stored;
		}

		$record = $this->parse_record( $stored );

		return null === $record ? $this->db_error( 'Could not record the embedding dimension of the search index.' ) : $record;

	}

	/**
	 * @param  int      $length
	 * @param  int|null $dimension
	 * @return \WP_Error
	 */
	private function invalid_length( $length, $dimension = null ) {
		return new \WP_Error( 'jet_ai_search_invalid_fragment', null === $dimension
			? sprintf( 'Embeddings of %d numbers are not supported.', $length )
			: sprintf( 'The embeddings have %1$d numbers, but the index uses %2$d.', $length, $dimension ) );
	}

	/**
	 * A stored row whose vector length differs from the recorded D.
	 *
	 * @param  int $post_id
	 * @param  int $length
	 * @param  int $dimension
	 * @return \WP_Error
	 */
	private function length_error( $post_id, $length, $dimension ) {
		return new \WP_Error(
			'jet_ai_search_malformed_vector',
			sprintf( 'post %1$d has a stored embedding of %2$d numbers instead of %3$d', $post_id, $length, $dimension ),
			[ 'backend' => 'mysql_scan', 'post_id' => $post_id ]
		);
	}

	/**
	 * A stored BLOB that is not D finite float32 values.
	 *
	 * @param  int   $post_id
	 * @param  mixed $bytes
	 * @param  int   $dimension
	 * @return \WP_Error
	 */
	private function corrupt_error( $post_id, $bytes, $dimension ) {

		$length = is_string( $bytes ) ? strlen( $bytes ) : 0;

		if ( 0 === $length % 4 && $length !== $dimension * 4 ) {
			return $this->length_error( $post_id, intdiv( $length, 4 ), $dimension );
		}

		return new \WP_Error(
			'jet_ai_search_malformed_vector',
			sprintf( 'post %1$d has a stored embedding that is not %2$d finite single-precision numbers', $post_id, $dimension ),
			[ 'backend' => 'mysql_scan', 'post_id' => $post_id ]
		);

	}

	/**
	 * Exact Euclidean distance. Search uses Vector_Index\Distance, which returns the same value for
	 * qualifying vectors; this full computation is kept for other callers.
	 *
	 * @param  float[] $u
	 * @param  float[] $v
	 * @return float
	 */
	public static function distance( array $u, array $v ) {

		$sum = 0.0;
		$len = min( count( $u ), count( $v ) );

		for ( $i = 0; $i < $len; $i++ ) {
			$diff = $u[ $i ] - $v[ $i ];
			$sum += $diff * $diff;
		}

		return sqrt( $sum );

	}

}
