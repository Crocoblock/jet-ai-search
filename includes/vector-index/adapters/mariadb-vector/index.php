<?php
namespace JET_AI_Search\Vector_Index\Adapters\Mariadb_Vector;

use JET_AI_Search\Data;
use JET_AI_Search\Settings;
use JET_AI_Search\Vector_Index\Index_Interface;

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Storage strategy for one MariaDB generation, with atomic replacements, snapshot export and
 * approximate nearest-neighbor search through the generation's Euclidean vector index.
 */
class Index implements Index_Interface {

	private const FLOAT32_MAX = 3.4028234663852886e38;
	private const CLEAR_BATCH = 1000;

	/** Smallest candidate window of a search round, in fragment rows before type filtering. */
	private const FIRST_WINDOW = 32;

	/** Largest candidate window. A search stops after its round at this size. */
	private const MAX_WINDOW = 4096;

	/** @var Database The site's current connection. */
	private $database;

	/** @var string|null Validated table name, or null for an unavailable generation. */
	private $table;

	/** @var int|null Bound generation number. */
	private $generation;

	/** @var \WP_Error|null Resolution error returned by every operation on unusable storage. */
	private $unavailable;

	/** @var int Embedding dimension D of the bound generation (API-002). */
	private $dimension;

	/**
	 * Bind a trusted table or a resolution error. This never provisions storage.
	 *
	 * @param Database $database Site database.
	 * @param string|null $table Trusted generation identifier.
	 * @param int|null $generation Bound generation, when known.
	 * @param \WP_Error|null $unavailable Failure for an unusable generation.
	 * @param int|null $dimension The generation's recorded dimension. Null keeps the setting, for callers
	 *                            that bind a table without its metadata.
	 */
	public function __construct( Database $database, $table, $generation, ?\WP_Error $unavailable = null, $dimension = null ) {
		$this->database = $database;
		$this->table = $table;
		$this->generation = $generation;
		$this->unavailable = $unavailable;
		$this->dimension = null === $dimension ? Data::get_embedding_dimension() : (int) $dimension;
	}

	/**
	 * {@inheritdoc}
	 *
	 * The bound generation's own dimension.
	 */
	public function get_dimension() {
		return $this->unavailable ? $this->unavailable : $this->dimension;
	}

	/**
	 * {@inheritdoc}
	 *
	 * Only complete generations are bound, so a usable strategy is always complete.
	 */
	public function is_complete() {
		return $this->unavailable ? $this->unavailable : true;
	}

	/**
	 * {@inheritdoc}
	 *
	 * Validate before locking or writing. The previous set remains on any storage error.
	 */
	public function replace_post_fragments( $post_id, array $fragments ) {
		if ( $this->unavailable ) {
			return $this->unavailable;
		}

		if ( ! is_int( $post_id ) || $post_id <= 0 ) {
			return Database::error( 'invalid_post', __( 'The post ID must be a positive integer.', 'jet-ai-search' ), $this->generation );
		}

		if ( ! $fragments ) {
			return $this->delete_post( $post_id );
		}

		$rows = $this->validate( $fragments );
		if ( is_wp_error( $rows ) ) {
			return $rows;
		}
		return $this->with_post_lock( $post_id, function () use ( $post_id, $rows ) {
			return $this->write( $post_id, $rows );
		} );
	}

	/**
	 * Serialize writes to one post even when it has no existing rows to lock.
	 *
	 * @param int $post_id Validated post ID.
	 * @param callable $operation Work to run while the lock is held.
	 * @return true|\WP_Error Write result or a lock error.
	 */
	private function with_post_lock( $post_id, callable $operation ) {
		return $this->database->quietly( function () use ( $post_id, $operation ) {
			return $this->database->locked(
				$this->table . ':' . $post_id,
				'post_lock',
				__( 'Could not lock the post for a MariaDB vector index update.', 'jet-ai-search' ),
				$this->generation,
				$operation
			);
		} );
	}

	/**
	 * Delete and insert the complete replacement while holding the post lock.
	 *
	 * @param int $post_id Validated post ID.
	 * @param array[] $rows Validated rows with JSON vectors, in ordinal order.
	 * @return true|\WP_Error Commit result. Any failure rolls back the replacement.
	 */
	private function write( $post_id, array $rows ) {
		$db = $this->database->wpdb;
		$refused = $this->database->refuse_open_transaction(
			'replace',
			__( 'Could not start writing the MariaDB vector index.', 'jet-ai-search' ),
			__( 'The MariaDB vector index cannot be changed while another database transaction is open on this connection.', 'jet-ai-search' ),
			$this->generation
		);
		if ( $refused ) {
			return $refused;
		}
		if ( false === $db->query( 'START TRANSACTION' ) ) {
			return $this->database->failure( 'replace', __( 'Could not start writing the MariaDB vector index.', 'jet-ai-search' ), $this->generation );
		}
		if ( ! $this->delete_rows( $post_id ) ) {
			return $this->rollback( 'replace', __( 'Could not remove the previous MariaDB vector fragments.', 'jet-ai-search' ) );
		}

		foreach ( $rows as $ordinal => $row ) {
			// The connection may use a permissive SQL mode. Treat conversion and truncation as errors.
			$inserted = $db->query( $db->prepare(
				"SET STATEMENT sql_mode = 'STRICT_ALL_TABLES' FOR INSERT INTO `{$this->table}`
					(post_id, ordinal, source, post_title, post_url, fragment, embedding)
					VALUES (%d, %d, %s, %s, %s, %s, VEC_FromText(%s))",
				$post_id, $ordinal, $row['source'], $row['post_title'], $row['post_url'], $row['fragment'], $row['embedding']
			) );
			if ( false === $inserted ) {
				return $this->rollback( 'replace', __( 'Could not store a MariaDB vector fragment.', 'jet-ai-search' ) );
			}
		}

		if ( false === $db->query( 'COMMIT' ) ) {
			return $this->rollback( 'replace', __( 'Could not save the MariaDB vector fragments.', 'jet-ai-search' ) );
		}
		return true;
	}

	/**
	 * Validate all fragment fields and encode finite embeddings without issuing SQL.
	 *
	 * @param array $fragments Submitted fragments.
	 * @return array[]|\WP_Error Snapshot of the validated rows, or the first validation failure.
	 */
	private function validate( array $fragments ) {
		$rows = [];
		foreach ( $fragments as $fragment ) {
			if ( ! is_array( $fragment ) || ! isset( $fragment['source'] ) || ! is_string( $fragment['source'] )
				|| ! preg_match( '/\A.{1,64}\z/us', $fragment['source'] ) ) {
				return Database::error( 'invalid_fragment', __( 'Every fragment needs a post type of 1 to 64 characters.', 'jet-ai-search' ), $this->generation );
			}
			foreach ( [ 'post_title', 'post_url', 'fragment' ] as $field ) {
				if ( ! isset( $fragment[ $field ] ) || ! is_string( $fragment[ $field ] ) ) {
					return Database::error( 'invalid_fragment', __( 'Every fragment needs a title, URL and text.', 'jet-ai-search' ), $this->generation );
				}
			}

			$embedding = $fragment['embedding'] ?? null;
			if ( ! is_array( $embedding ) || $this->dimension !== count( $embedding ) ) {
				return Database::error( 'invalid_embedding', sprintf(
					/* translators: %d: embedding dimension */
					__( 'Every embedding must have exactly %d coordinates.', 'jet-ai-search' ),
					$this->dimension
				), $this->generation );
			}

			$fragment['embedding'] = $this->encode( $embedding );
			if ( null === $fragment['embedding'] ) {
				return Database::error( 'invalid_embedding', __( 'Every embedding coordinate must be a finite number in the single-precision range.', 'jet-ai-search' ), $this->generation );
			}
			$rows[] = $fragment;
		}
		return $rows;
	}

	/**
	 * Round coordinates to float32 and encode them as the JSON array text VEC_FromText() reads.
	 *
	 * @param array $embedding Coordinates to store or search with.
	 * @return string|null JSON array text, or null for a wrong dimension or a coordinate that is not
	 *                     an integer or float, is not finite or is outside the float32 range.
	 */
	private function encode( array $embedding ) {
		if ( $this->dimension !== count( $embedding ) ) {
			return null;
		}
		$decimal = localeconv()['decimal_point'];
		$coordinates = [];
		foreach ( $embedding as $value ) {
			if ( ( ! is_int( $value ) && ! is_float( $value ) ) || ! is_finite( $value ) || abs( $value ) > self::FLOAT32_MAX ) {
				return null;
			}

			// Nine significant digits preserve a rounded float32 regardless of PHP's JSON precision setting.
			$coordinate = sprintf( '%.9g', unpack( 'g', pack( 'g', $value ) )[1] );
			$coordinates[] = '.' === $decimal ? $coordinate : str_replace( $decimal, '.', $coordinate );
		}
		return '[' . implode( ',', $coordinates ) . ']';
	}

	/**
	 * {@inheritdoc}
	 *
	 * Deletions and replacements for the same post share an advisory lock.
	 */
	public function delete_post( $post_id ) {
		if ( $this->unavailable ) {
			return $this->unavailable;
		}
		if ( ! is_int( $post_id ) || $post_id <= 0 ) {
			return Database::error( 'invalid_post', __( 'The post ID must be a positive integer.', 'jet-ai-search' ), $this->generation );
		}

		return $this->with_post_lock( $post_id, function () use ( $post_id ) {
			return $this->delete_rows( $post_id )
				? true
				: $this->database->failure( 'delete', __( 'Could not remove the post from the MariaDB vector index.', 'jet-ai-search' ), $this->generation );
		} );
	}

	/**
	 * Delete a single post while the caller holds its lock.
	 *
	 * @param int $post_id Validated post ID.
	 * @return bool False only when SQL failed.
	 */
	private function delete_rows( $post_id ) {
		$db = $this->database->wpdb;
		return false !== $db->query( $db->prepare( "DELETE FROM `{$this->table}` WHERE post_id = %d", $post_id ) );
	}

	/** {@inheritdoc} */
	public function count_indexed_posts_by_type() {
		if ( $this->unavailable ) {
			return $this->unavailable;
		}

		return $this->database->quietly( function () {
			$db = $this->database->wpdb;
			$rows = $db->get_results(
				"SELECT BINARY source AS source, COUNT(DISTINCT post_id) AS total FROM `{$this->table}` GROUP BY BINARY source",
				ARRAY_A
			);
			if ( '' !== $db->last_error ) {
				return $this->database->failure( 'count', __( 'Could not count posts in the MariaDB vector index.', 'jet-ai-search' ), $this->generation );
			}

			$counts = [];
			foreach ( $rows as $row ) {
				$counts[ $row['source'] ] = (int) $row['total'];
			}
			return $counts;
		} );
	}

	/**
	 * {@inheritdoc}
	 *
	 * Bounded deletions keep the native table and its vector index in place.
	 */
	public function clear() {
		if ( $this->unavailable ) {
			return $this->unavailable;
		}

		return $this->database->quietly( function () {
			$db = $this->database->wpdb;
			$sql = $db->prepare( "DELETE FROM `{$this->table}` ORDER BY id LIMIT %d", self::CLEAR_BATCH );
			do {
				$deleted = $db->query( $sql );
				if ( false === $deleted ) {
					return $this->database->failure( 'clear', __( 'Could not clear the MariaDB vector index.', 'jet-ai-search' ), $this->generation );
				}
			} while ( self::CLEAR_BATCH === $deleted );
			return true;
		} );
	}

	/** {@inheritdoc} */
	public function read_post_batch( $after_post_id, $limit ) {
		if ( $this->unavailable ) {
			return $this->unavailable;
		}
		$cursor = max( 0, (int) $after_post_id );
		$limit = min( PHP_INT_MAX - 1, max( 1, (int) $limit ) );
		return $this->database->quietly( function () use ( $cursor, $limit ) {
			return $this->export_snapshot( $cursor, $limit );
		} );
	}

	/**
	 * Select IDs and complete fragment sets in a single read-only transaction.
	 *
	 * @param int $cursor Last exported post ID.
	 * @param int $limit Maximum posts to return.
	 * @return array|\WP_Error Shared batch format, or an error with no partial posts.
	 */
	private function export_snapshot( $cursor, $limit ) {
		$db = $this->database->wpdb;
		$error_message = __( 'Could not read the MariaDB vector index.', 'jet-ai-search' );
		$snapshot = $this->begin_snapshot( 'export', $error_message );
		if ( is_wp_error( $snapshot ) ) {
			return $snapshot;
		}

		$ids = $db->get_col( $db->prepare(
			"SELECT DISTINCT post_id FROM `{$this->table}` WHERE post_id > %d ORDER BY post_id ASC LIMIT %d",
			$cursor, $limit + 1
		) );
		if ( '' !== $db->last_error ) {
			return $this->rollback( 'export', $error_message );
		}

		$done = count( $ids ) <= $limit;
		$ids = array_map( 'intval', array_slice( $ids, 0, $limit ) );
		$rows = [];
		if ( $ids ) {
			$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
			$rows = $db->get_results( $db->prepare(
				"SELECT post_id, ordinal, source, post_title, post_url, fragment, HEX(CAST(embedding AS BINARY)) AS embedding
				FROM `{$this->table}` WHERE post_id IN ($placeholders) ORDER BY post_id ASC, ordinal ASC",
				$ids
			), ARRAY_A );
			if ( '' !== $db->last_error ) {
				return $this->rollback( 'export', $error_message );
			}
		}
		if ( false === $db->query( 'COMMIT' ) ) {
			return $this->rollback( 'export', $error_message );
		}

		$posts = [];
		foreach ( $rows as $row ) {
			$post_id = (int) $row['post_id'];
			$embedding = $this->decode( $row['embedding'] );
			if ( null === $embedding || ! isset( $row['source'], $row['post_title'], $row['post_url'], $row['fragment'] ) ) {
				return Database::error( 'corrupt', sprintf(
					/* translators: %d: post ID */
					__( 'The MariaDB vector index contains corrupt fragments for post %d.', 'jet-ai-search' ),
					$post_id
				), $this->generation );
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

		return [ 'posts' => $posts, 'next_cursor' => $ids ? end( $ids ) : $cursor, 'done' => $done ];
	}

	/**
	 * Start a read-only transaction with a consistent snapshot at REPEATABLE READ.
	 *
	 * A site may default to READ COMMITTED, so the level is overridden for this transaction only.
	 * START TRANSACTION implicitly commits an open transaction, so a connection on which the caller
	 * left one open is refused instead, and the caller's work stays uncommitted.
	 *
	 * @param string $code Operation error class.
	 * @param string $message Safe display message.
	 * @return mixed|\WP_Error The connection handle that owns the snapshot, or the failure. No
	 *                         transaction of ours remains open on failure.
	 */
	private function begin_snapshot( $code, $message ) {
		$db = $this->database->wpdb;
		$state = $this->fetch( 'SELECT @@SESSION.transaction_isolation AS level, @@in_transaction AS active' );
		$session_level = $state[0]->level ?? null;
		if ( ! is_string( $session_level ) ) {
			return $this->database->failure( $code, $message, $this->generation );
		}
		if ( '0' !== (string) ( $state[0]->active ?? '' ) ) {
			return Database::error( $code, __( 'The MariaDB vector index cannot be read while another database transaction is open on this connection.', 'jet-ai-search' ), $this->generation );
		}
		$override = 'REPEATABLE-READ' !== $session_level;
		if ( $override && false === $db->query( 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ' ) ) {
			return $this->database->failure( $code, $message, $this->generation );
		}
		$connection = $db->dbh;
		if ( false === $db->query( 'START TRANSACTION READ ONLY, WITH CONSISTENT SNAPSHOT' ) ) {
			$error = $this->database->failure( $code, $message, $this->generation );
			if ( $override ) {
				$this->reset_next_isolation( $session_level );
			}
			return $error;
		}
		return $connection;
	}

	/**
	 * Run a statement and return its rows only when this statement actually ran without error.
	 *
	 * A `query` filter can cancel a statement. wpdb then returns false without clearing the previous
	 * statement's result or error, so reading the result afterwards would return stale rows.
	 *
	 * @param string $sql Prepared SQL.
	 * @return object[]|null Result rows, or null when the statement failed or was canceled.
	 */
	private function fetch( $sql ) {
		$db = $this->database->wpdb;
		if ( false === $db->query( $sql ) || '' !== $db->last_error ) {
			return null;
		}
		return (array) $db->last_result;
	}

	/**
	 * Decode the exact bytes stored by MariaDB without losing float32 precision.
	 *
	 * @param string|null $hex Hex-encoded little-endian vector value.
	 * @return float[]|null Decoded vector, or null for corrupt storage.
	 */
	private function decode( $hex ) {
		if ( ! is_string( $hex ) || strlen( $hex ) !== $this->dimension * 8 || ! ctype_xdigit( $hex ) ) {
			return null;
		}
		$vector = array_values( unpack( 'g*', hex2bin( $hex ) ) );
		foreach ( $vector as $coordinate ) {
			if ( ! is_finite( $coordinate ) ) {
				return null;
			}
		}
		return $vector;
	}

	/**
	 * Restore the session's isolation level for the next transaction after an unused override.
	 *
	 * @param string $level Session level as reported by transaction_isolation.
	 */
	private function reset_next_isolation( $level ) {
		$levels = [
			'READ-UNCOMMITTED' => 'READ UNCOMMITTED',
			'READ-COMMITTED'   => 'READ COMMITTED',
			'REPEATABLE-READ'  => 'REPEATABLE READ',
			'SERIALIZABLE'     => 'SERIALIZABLE',
		];
		if ( isset( $levels[ $level ] ) ) {
			$this->database->wpdb->query( 'SET TRANSACTION ISOLATION LEVEL ' . $levels[ $level ] );
		}
	}

	/**
	 * Roll back the transaction after capturing the failing statement's diagnostic.
	 *
	 * @param string $code Operation error class.
	 * @param string $message Safe display message.
	 * @return \WP_Error Original failure with private database diagnostics.
	 */
	private function rollback( $code, $message ) {
		$error = $this->database->failure( $code, $message, $this->generation );
		$this->database->wpdb->query( 'ROLLBACK' );
		return $error;
	}

	/**
	 * {@inheritdoc}
	 *
	 * Candidates come from the bound generation's Euclidean vector index, so membership is
	 * approximate. Every returned post still matches the type filter and is strictly within the
	 * threshold. Search writes nothing and never returns partial hits.
	 *
	 * @param array $embedding Query embedding of D integer or float coordinates.
	 * @param array $options post_types (strings or 'any'), threshold (default 0.7) and limit
	 *                       (nonnegative, 0 for unlimited, default 10).
	 * @return array[]|\WP_Error Hits with integer post_id and float distance, or an error for unusable
	 *                           storage, an invalid embedding, a failed statement or an invalid row.
	 */
	public function search( array $embedding, array $options = [] ) {
		if ( $this->unavailable ) {
			return $this->unavailable;
		}

		// Validate before any statement so invalid input never reaches the database.
		$vector = $this->encode( $embedding );
		if ( null === $vector ) {
			return Database::error( 'invalid_embedding', sprintf(
				/* translators: %d: embedding dimension */
				__( 'The search embedding must have exactly %d finite single-precision coordinates.', 'jet-ai-search' ),
				$this->dimension
			), $this->generation );
		}

		// Named types filter results. A standalone 'any' or no list applies no filter.
		$types = array_values( array_diff( array_filter( (array) ( $options['post_types'] ?? [] ), 'is_string' ), [ 'any' ] ) );
		$threshold = (float) ( $options['threshold'] ?? Settings::DEFAULT_STRICTNESS );
		$limit = max( 0, (int) ( $options['limit'] ?? Settings::DEFAULT_LIMIT ) );

		return $this->database->quietly( function () use ( $vector, $types, $threshold, $limit ) {
			return $this->retrieve( $vector, $types, $threshold, $limit );
		} );
	}

	/**
	 * Run candidate rounds in one snapshot, then rank each post by its closest qualifying fragment.
	 *
	 * Each round asks the vector index for the nearest K rows, with no type predicate so MariaDB
	 * can use the index. K starts at max(32, 4 x limit) and doubles up to 4096. A fragment returned
	 * again by a later round has the same distance, so keeping the minimum per post merges rounds
	 * by fragment identity.
	 *
	 * @param string $vector Validated query as JSON array text.
	 * @param string[] $types Eligible post types, or empty for all.
	 * @param float $threshold Exclusive distance cutoff.
	 * @param int $limit Maximum distinct posts, or 0 for every qualifying post found.
	 * @return array[]|\WP_Error Ranked hits, or an error after rolling back the snapshot: an open
	 *                           caller transaction, a missing or non-Euclidean vector key, a failed or
	 *                           canceled statement, or an invalid row.
	 */
	private function retrieve( $vector, array $types, $threshold, $limit ) {
		$db = $this->database->wpdb;
		$message = __( 'Could not search the MariaDB vector index.', 'jet-ai-search' );
		$connection = $this->begin_snapshot( 'search', $message );
		if ( is_wp_error( $connection ) ) {
			return $connection;
		}

		// The optimizer uses a vector key for this ordering only when the key is on `embedding` with the
		// Euclidean metric, so a plan without a key means the index was dropped or replaced after the
		// strategy was resolved. LIMIT 1 keeps the check independent of the round's window, because a
		// wide window on a small table can make a full scan the cheaper plan. Run inside the snapshot,
		// the check holds the table's metadata lock, so the key cannot change before COMMIT.
		$plan = $this->fetch( $db->prepare(
			"EXPLAIN SELECT id FROM `{$this->table}` ORDER BY VEC_DISTANCE_EUCLIDEAN(embedding, VEC_FromText(%s)) LIMIT 1",
			$vector
		) );
		if ( null === $plan || $connection !== $db->dbh ) {
			return $this->rollback( 'search', $message );
		}
		if ( empty( $plan[0]->key ) ) {
			return $this->rollback( 'unusable', __( 'The generation vector index is missing or is incompatible with Euclidean embeddings.', 'jet-ai-search' ) );
		}

		$best = [];
		$window = min( self::MAX_WINDOW, max( self::FIRST_WINDOW, 4 * $limit ) );
		while ( true ) {
			$rows = $this->fetch( $db->prepare(
				"SELECT id, source, post_id, VEC_DISTANCE_EUCLIDEAN(embedding, VEC_FromText(%s)) AS distance
				FROM `{$this->table}`
				ORDER BY VEC_DISTANCE_EUCLIDEAN(embedding, VEC_FromText(%s)) LIMIT %d",
				$vector, $vector, $window
			) );
			// A silent reconnect would lose the snapshot, so later rounds could read another view.
			if ( null === $rows || $connection !== $db->dbh ) {
				return $this->rollback( 'search', $message );
			}

			$farthest = -INF;
			foreach ( $rows as $row ) {
				$post_id = filter_var( $row->post_id ?? null, FILTER_VALIDATE_INT, [ 'options' => [ 'min_range' => 1 ] ] );
				$distance = $row->distance ?? null;
				if ( false === $post_id || ! is_numeric( $distance ) || ! is_finite( (float) $distance ) ) {
					return $this->rollback( 'corrupt', __( 'The MariaDB vector index returned an invalid search candidate.', 'jet-ai-search' ) );
				}
				$distance = (float) $distance;
				$farthest = max( $farthest, $distance );
				if ( $distance < $threshold && ( ! $types || in_array( $row->source ?? null, $types, true ) )
					&& ( ! isset( $best[ $post_id ] ) || $distance < $best[ $post_id ] ) ) {
					$best[ $post_id ] = $distance;
				}
			}

			// Stop on enough posts, an exhausted generation, a full window reaching the threshold, or the cap.
			if ( ( $limit > 0 && count( $best ) >= $limit ) || count( $rows ) < $window
				|| $farthest >= $threshold || self::MAX_WINDOW === $window ) {
				break;
			}
			$window = min( self::MAX_WINDOW, 2 * $window );
		}

		if ( false === $db->query( 'COMMIT' ) || $connection !== $db->dbh ) {
			return $this->rollback( 'search', $message );
		}

		$ids = array_keys( $best );
		usort( $ids, static function ( $a, $b ) use ( $best ) {
			return [ $best[ $a ], $a ] <=> [ $best[ $b ], $b ];
		} );
		if ( $limit > 0 ) {
			$ids = array_slice( $ids, 0, $limit );
		}
		return array_map( static function ( $id ) use ( $best ) {
			return [ 'post_id' => $id, 'distance' => $best[ $id ] ];
		}, $ids );
	}
}
