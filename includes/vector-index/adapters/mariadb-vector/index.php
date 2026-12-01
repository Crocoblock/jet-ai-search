<?php
namespace JET_AI_Search\Vector_Index\Adapters\Mariadb_Vector;

use JET_AI_Search\Data;
use JET_AI_Search\Vector_Index\Index_Interface;

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Storage strategy for one MariaDB generation, with atomic replacements and snapshot export.
 */
class Index implements Index_Interface {

	private const FLOAT32_MAX = 3.4028234663852886e38;
	private const CLEAR_BATCH = 1000;

	/** @var Database The site's current connection. */
	private $database;

	/** @var string|null Validated table name, or null for an unavailable generation. */
	private $table;

	/** @var int|null Bound generation number. */
	private $generation;

	/** @var \WP_Error|null Resolution error returned by every operation on unusable storage. */
	private $unavailable;

	/**
	 * Bind a trusted table or a resolution error. This never provisions storage.
	 *
	 * @param Database $database Site database.
	 * @param string|null $table Trusted generation identifier.
	 * @param int|null $generation Bound generation, when known.
	 * @param \WP_Error|null $unavailable Failure for an unusable generation.
	 */
	public function __construct( Database $database, $table, $generation, ?\WP_Error $unavailable = null ) {
		$this->database = $database;
		$this->table = $table;
		$this->generation = $generation;
		$this->unavailable = $unavailable;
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
		$decimal = localeconv()['decimal_point'];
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
			if ( ! is_array( $embedding ) || Data::EMBEDDING_DIMENSION !== count( $embedding ) ) {
				return Database::error( 'invalid_embedding', sprintf(
					/* translators: %d: embedding dimension */
					__( 'Every embedding must have exactly %d coordinates.', 'jet-ai-search' ),
					Data::EMBEDDING_DIMENSION
				), $this->generation );
			}

			$coordinates = [];
			foreach ( $embedding as $value ) {
				if ( ( ! is_int( $value ) && ! is_float( $value ) ) || ! is_finite( $value ) || abs( $value ) > self::FLOAT32_MAX ) {
					return Database::error( 'invalid_embedding', __( 'Every embedding coordinate must be a finite number in the single-precision range.', 'jet-ai-search' ), $this->generation );
				}

				// Nine significant digits preserve a rounded float32 regardless of PHP's JSON precision setting.
				$coordinate = sprintf( '%.9g', unpack( 'g', pack( 'g', $value ) )[1] );
				$coordinates[] = '.' === $decimal ? $coordinate : str_replace( $decimal, '.', $coordinate );
			}

			$fragment['embedding'] = '[' . implode( ',', $coordinates ) . ']';
			$rows[] = $fragment;
		}
		return $rows;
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
		// A site may default to READ COMMITTED. Only this transaction needs repeatable reads.
		$session_level = $db->get_var( 'SELECT @@SESSION.transaction_isolation' );
		if ( '' !== $db->last_error || ! is_string( $session_level ) ) {
			return $this->database->failure( 'export', $error_message, $this->generation );
		}
		$override = 'REPEATABLE-READ' !== $session_level;
		if ( $override && false === $db->query( 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ' ) ) {
			return $this->database->failure( 'export', $error_message, $this->generation );
		}
		if ( false === $db->query( 'START TRANSACTION READ ONLY, WITH CONSISTENT SNAPSHOT' ) ) {
			$error = $this->database->failure( 'export', $error_message, $this->generation );
			if ( $override ) {
				$this->reset_next_isolation( $session_level );
			}
			return $error;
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
	 * Decode the exact bytes stored by MariaDB without losing float32 precision.
	 *
	 * @param string|null $hex Hex-encoded little-endian vector value.
	 * @return float[]|null Decoded vector, or null for corrupt storage.
	 */
	private function decode( $hex ) {
		if ( ! is_string( $hex ) || strlen( $hex ) !== Data::EMBEDDING_DIMENSION * 8 || ! ctype_xdigit( $hex ) ) {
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
	 * Until native retrieval is implemented, return an operational error without issuing SQL.
	 */
	public function search( array $embedding, array $options = [] ) {
		return $this->unavailable ?: Database::error(
			'search_unavailable',
			__( 'Semantic search is not yet available for this backend.', 'jet-ai-search' ),
			$this->generation
		);
	}
}
