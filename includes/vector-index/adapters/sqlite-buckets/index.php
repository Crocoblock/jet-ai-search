<?php
namespace JET_AI_Search\Vector_Index\Adapters\Sqlite_Buckets;

use JET_AI_Search\Vector_Index\Index_Interface;
use PDO;
use PDOException;

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Reads and writes one site's bound SQLite generation on its own PDO connection.
 */
class Index implements Index_Interface {

	/** @var PDO|null Generation connection, absent on a failed resolution. */
	private $db;

	/** @var float[][][] Validated persisted planes in set and index order. */
	private $planes;

	/** @var int|null Generation number when known. */
	private $number;

	/** @var string|null Validated site token, absent on a failed resolution. */
	private $token;

	/** @var \WP_Error|null Shared error for an unusable generation. */
	private $unusable;

	/** @var int|null Embedding dimension D of the bound generation, from its planes (API-002). */
	private $dimension;

	/**
	 * Bind the inspected connection and decoded planes, or an unusable-generation error.
	 *
	 * @param PDO|null       $db Generation connection, absent on failure.
	 * @param float[][][]    $planes Validated planes.
	 * @param int|null       $number Generation identifier.
	 * @param string|null    $token Validated site token, absent on failure.
	 * @param \WP_Error|null $unusable Error returned by every operation when binding fails.
	 */
	public function __construct( ?PDO $db, array $planes, $number, ?string $token, ?\WP_Error $unusable = null ) {
		$this->db = $db;
		$this->planes = $planes;
		$this->number = $number;
		$this->token = $token;
		$this->unusable = $unusable;
		$this->dimension = isset( $planes[0][0] ) ? count( $planes[0][0] ) : null;
	}

	/**
	 * {@inheritdoc}
	 *
	 * The bound generation's own D, which its validated metadata and planes agree on.
	 */
	public function get_dimension() {
		return $this->unusable ? $this->unusable : $this->dimension;
	}

	/**
	 * {@inheritdoc}
	 *
	 * Only complete generations are bound.
	 */
	public function is_complete() {
		return $this->unusable ? $this->unusable : true;
	}

	/**
	 * Replace a post's complete fragment and membership set in one write transaction.
	 *
	 * @param int   $post_id Positive post ID.
	 * @param array $fragments Complete set in ordinal order.
	 * @return true|\WP_Error Validation or storage failure leaves the old set intact.
	 */
	public function replace_post_fragments( $post_id, array $fragments ) {
		if ( $this->unusable ) {
			return $this->unusable;
		}
		if ( ! is_int( $post_id ) || $post_id < 1 ) {
			return $this->validation_error( 'post ID must be a positive integer' );
		}
		if ( [] === $fragments ) {
			return $this->delete_post( $post_id );
		}

		$prepared = [];
		foreach ( $fragments as $fragment ) {
			if ( ! is_array( $fragment ) || ! $this->valid_fields( $fragment ) ) {
				return $this->validation_error( 'invalid fragment metadata' );
			}
			$embedding = Planes::encode( $fragment['embedding'] ?? null, $this->dimension );
			if ( null === $embedding ) {
				return $this->validation_error( 'invalid embedding dimension, coordinate type or float32 range' );
			}
			$prepared[] = [
				$fragment['source'],
				$fragment['post_title'],
				$fragment['post_url'],
				$fragment['fragment'],
				$embedding,
				Planes::buckets( $this->planes, Planes::decode( $embedding, $this->dimension ) ),
			];
		}

		return $this->write( 'replace', function () use ( $post_id, $prepared ) {
			$this->remove_post( $post_id );
			$insert = $this->db->prepare( 'INSERT INTO fragments (post_id, ordinal, post_type, post_title, post_url, fragment, embedding) VALUES (?, ?, ?, ?, ?, ?, ?)' );
			$membership = $this->db->prepare( 'INSERT INTO memberships (plane_set, bucket_code, post_type, fragment_row_key) VALUES (?, ?, ?, ?)' );

			$insert->bindValue( 1, $post_id, PDO::PARAM_INT );
			foreach ( $prepared as $ordinal => [ $type, $title, $url, $text, $embedding, $codes ] ) {
				$insert->bindValue( 2, $ordinal, PDO::PARAM_INT );
				$insert->bindValue( 3, $type, PDO::PARAM_STR );
				$insert->bindValue( 4, $title, PDO::PARAM_STR );
				$insert->bindValue( 5, $url, PDO::PARAM_STR );
				$insert->bindValue( 6, $text, PDO::PARAM_STR );
				$insert->bindValue( 7, $embedding, PDO::PARAM_LOB );
				$insert->execute();

				$key = (int) $this->db->lastInsertId();
				$membership->bindValue( 3, $type, PDO::PARAM_STR );
				$membership->bindValue( 4, $key, PDO::PARAM_INT );
				foreach ( $codes as $set => $code ) {
					$membership->bindValue( 1, $set, PDO::PARAM_INT );
					$membership->bindValue( 2, $code, PDO::PARAM_INT );
					$membership->execute();
				}
			}
		} );
	}

	/**
	 * Remove one post and its memberships. A missing post is a successful no-op.
	 *
	 * @param int $post_id Positive post ID.
	 * @return true|\WP_Error Whether deletion succeeded.
	 */
	public function delete_post( $post_id ) {
		if ( $this->unusable ) {
			return $this->unusable;
		}
		if ( ! is_int( $post_id ) || $post_id < 1 ) {
			return $this->validation_error( 'post ID must be a positive integer' );
		}
		return $this->write( 'delete', function () use ( $post_id ) {
			$this->remove_post( $post_id );
		} );
	}

	/**
	 * Count distinct indexed posts for every stored post type.
	 *
	 * @return array|\WP_Error Post types mapped to counts, or an operational failure.
	 */
	public function count_indexed_posts_by_type() {
		if ( $this->unusable ) {
			return $this->unusable;
		}
		try {
			$rows = $this->db->query( 'SELECT post_type, COUNT(DISTINCT post_id) FROM fragments GROUP BY post_type' )->fetchAll( PDO::FETCH_NUM );
			$counts = [];
			foreach ( $rows as [ $type, $count ] ) {
				$counts[ $type ] = (int) $count;
			}
			return $counts;
		} catch ( PDOException $failure ) {
			return Database::error( 'count', __( 'Could not count SQLite indexed posts.', 'jet-ai-search' ), 'distinct post count failed', $this->number, $failure );
		}
	}

	/**
	 * Clear all indexed content atomically while preserving metadata, planes and schema.
	 *
	 * @return true|\WP_Error Whether the generation was cleared.
	 */
	public function clear() {
		if ( $this->unusable ) {
			return $this->unusable;
		}
		return $this->write( 'clear', function () {
			$this->db->exec( 'DELETE FROM memberships' );
			$this->db->exec( 'DELETE FROM fragments' );
		} );
	}

	/**
	 * Export complete post fragment sets in one bounded SQLite read snapshot.
	 *
	 * @param int $after_post_id Cursor, zero for the beginning.
	 * @param int $limit Maximum posts in the batch.
	 * @return array|\WP_Error Export page with cursor and completion flag, or an error without partial results.
	 */
	public function read_post_batch( $after_post_id, $limit ) {
		if ( $this->unusable ) {
			return $this->unusable;
		}
		$cursor = max( 0, (int) $after_post_id );
		$limit = (int) min( PHP_INT_MAX - 1, max( 1, absint( $limit ) ) );

		try {
			return Database::transaction( $this->db, false, function () use ( $cursor, $limit ) {
				$statement = $this->db->prepare( 'SELECT DISTINCT post_id FROM fragments WHERE post_id > ? ORDER BY post_id LIMIT ?' );
				$statement->bindValue( 1, $cursor, PDO::PARAM_INT );
				$statement->bindValue( 2, $limit + 1, PDO::PARAM_INT );
				$statement->execute();

				$ids = $statement->fetchAll( PDO::FETCH_COLUMN );
				if ( [] === $ids ) {
					return [ 'posts' => [], 'next_cursor' => $cursor, 'done' => true ];
				}
				$done = count( $ids ) <= $limit;
				$last = $ids[ $done ? count( $ids ) - 1 : $limit - 1 ];

				// The ID range holds exactly the selected posts in the same SQLite snapshot.
				$rows = $this->db->prepare( 'SELECT post_id, post_title, post_url, fragment, post_type AS source, embedding, typeof(embedding) AS embedding_type
					FROM fragments WHERE post_id > ? AND post_id <= ? ORDER BY post_id, ordinal' );
				$rows->bindValue( 1, $cursor, PDO::PARAM_INT );
				$rows->bindValue( 2, $last, PDO::PARAM_INT );
				$rows->execute();

				$posts = [];
				while ( $row = $rows->fetch( PDO::FETCH_ASSOC ) ) {
					$id = (int) $row['post_id'];
					$embedding = 'blob' === $row['embedding_type'] ? Planes::decode( $row['embedding'], $this->dimension ) : null;
					if ( null === $embedding || ! $this->valid_fields( $row ) ) {
						return Database::error( 'export', sprintf(
							/* translators: %d: post identifier. */
							__( 'Could not export indexed fragments for post %d.', 'jet-ai-search' ),
							$id
						), 'stored fragment has a missing field or an invalid vector', $this->number );
					}
					unset( $row['embedding_type'] );
					$row['post_id'] = $id;
					$row['embedding'] = $embedding;
					$posts[ $id ][] = $row;
				}
				return [ 'posts' => $posts, 'next_cursor' => (int) $last, 'done' => $done ];
			} );
		} catch ( PDOException $failure ) {
			return Database::error( 'export', __( 'Could not export SQLite indexed posts.', 'jet-ai-search' ), 'reading the export snapshot failed', $this->number, $failure );
		}
	}

	/**
	 * Return ranked semantic hits from this generation's read snapshot.
	 *
	 * @param array $embedding Query vector in coordinate order.
	 * @param array $options Post types, exclusive distance threshold and distinct post limit.
	 * @return array|\WP_Error Hits, or a diagnostic for invalid input or an unsuccessful read.
	 */
	public function search( array $embedding, array $options = [] ) {
		return $this->unusable ?? Search::run( $this->db, $this->token, $this->number, $embedding, $options, $this->dimension );
	}

	/**
	 * Validate the required metadata fields while preserving the original text bytes.
	 *
	 * @param array $fragment Caller-supplied or exported row.
	 * @return bool Whether the required fields are valid.
	 */
	private function valid_fields( array $fragment ) {
		return is_string( $fragment['source'] ?? null )
			&& 1 === preg_match( '/\A.{1,64}\z/us', $fragment['source'] )
			&& is_string( $fragment['post_title'] ?? null )
			&& is_string( $fragment['post_url'] ?? null )
			&& is_string( $fragment['fragment'] ?? null );
	}

	/**
	 * Delete a post in the caller's write transaction, cascading to its memberships.
	 *
	 * @param int $post_id Validated positive post ID.
	 * @throws PDOException If SQLite cannot delete the rows.
	 */
	private function remove_post( $post_id ) {
		$delete = $this->db->prepare( 'DELETE FROM fragments WHERE post_id = ?' );
		$delete->bindValue( 1, $post_id, PDO::PARAM_INT );
		$delete->execute();
	}

	/**
	 * Take the write lock, run one operation, and safely report a SQLite failure.
	 *
	 * @param string   $operation Failure code suffix.
	 * @param callable $work Operations on the current SQLite connection.
	 * @return true|\WP_Error Whether the transaction committed.
	 */
	private function write( $operation, callable $work ) {
		try {
			Database::transaction( $this->db, true, $work );
			return true;
		} catch ( PDOException $failure ) {
			return Database::error( $operation, '', 'SQLite write failed during ' . $operation, $this->number, $failure );
		}
	}

	/**
	 * Describe a validation error without sending the caller's fragment data to diagnostics.
	 *
	 * @param string $detail Invalid input category.
	 * @return \WP_Error Validation error.
	 */
	private function validation_error( $detail ) {
		return Database::error( 'validation', __( 'The indexed post or its fragments are invalid.', 'jet-ai-search' ), $detail, $this->number );
	}
}
