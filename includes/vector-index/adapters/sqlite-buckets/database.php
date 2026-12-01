<?php
namespace JET_AI_Search\Vector_Index\Adapters\Sqlite_Buckets;

use JET_AI_Search\Data;
use PDO;
use PDOException;

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Owns the SQLite connection, schema and transaction and diagnostic conventions.
 */
class Database {

	private const SCHEMA_VERSION = 1;
	private const SQLITE_BUSY = 5;
	private const SQLITE_LOCKED = 6;
	private const SQLITE_FULL = 13;

	private const COLUMNS = [
		'metadata'    => [ 'id', 'schema_version', 'embedding_model', 'dimension', 'projection_version', 'plane_sets', 'planes_per_set', 'site_token', 'generation' ],
		'planes'      => [ 'plane_set', 'plane_index', 'coordinates' ],
		'fragments'   => [ 'row_key', 'post_id', 'ordinal', 'post_type', 'post_title', 'post_url', 'fragment', 'embedding' ],
		'memberships' => [ 'plane_set', 'bucket_code', 'post_type', 'fragment_row_key' ],
	];

	private const INDEXES = [
		'fragments'   => [
			'fragments_post_ordinal' => [ true, [ 'post_id', 'ordinal' ] ],
		],
		'memberships' => [
			'memberships_bucket_fragment'      => [ true, [ 'plane_set', 'bucket_code', 'fragment_row_key' ] ],
			'memberships_bucket_type_fragment' => [ false, [ 'plane_set', 'bucket_code', 'post_type', 'fragment_row_key' ] ],
			'memberships_fragment'             => [ false, [ 'fragment_row_key' ] ],
		],
	];

	/**
	 * Open an existing generation with no SQLite file-creation flag.
	 *
	 * @param string $path Validated filename.
	 * @param bool   $readonly Whether to open the main database read-only.
	 * @return PDO Configured independent connection.
	 * @throws PDOException If SQLite cannot open or configure the file.
	 */
	public static function connect( $path, $readonly ) {
		if ( class_exists( \Pdo\Sqlite::class ) ) {
			$attribute = \Pdo\Sqlite::ATTR_OPEN_FLAGS;
			$flags = $readonly ? \Pdo\Sqlite::OPEN_READONLY : \Pdo\Sqlite::OPEN_READWRITE;
		} else {
			$attribute = PDO::SQLITE_ATTR_OPEN_FLAGS;
			$flags = $readonly ? PDO::SQLITE_OPEN_READONLY : PDO::SQLITE_OPEN_READWRITE;
		}
		$db = new PDO( 'sqlite:' . $path, null, null, [
			$attribute                  => $flags,
			PDO::ATTR_ERRMODE           => PDO::ERRMODE_EXCEPTION,
			PDO::ATTR_STRINGIFY_FETCHES => false,
		] );
		$db->exec( 'PRAGMA foreign_keys = ON' );
		$db->exec( 'PRAGMA busy_timeout = 5000' );
		return $db;
	}

	/**
	 * Run one operation in an isolated transaction.
	 *
	 * @param PDO      $db Generation connection.
	 * @param bool     $write Take the SQLite write lock at the start.
	 * @param callable $operation Scoped read or write.
	 * @return mixed Operation result.
	 * @throws \Throwable The original failure after rollback.
	 */
	public static function transaction( PDO $db, $write, callable $operation ) {
		$db->exec( $write ? 'BEGIN IMMEDIATE' : 'BEGIN' );
		try {
			$result = $operation();
			$db->exec( 'COMMIT' );
			return $result;
		} catch ( \Throwable $failure ) {
			try {
				$db->exec( 'ROLLBACK' );
			} catch ( PDOException $already_rolled_back ) {
				// SQLite may roll back a transaction itself after SQLITE_FULL or an I/O failure.
			}
			throw $failure;
		}
	}

	/**
	 * Set WAL and provision an empty schema, versioned metadata and fresh random planes.
	 *
	 * @param PDO    $db Newly reserved and exclusively created generation.
	 * @param string $token Validated site identifier.
	 * @param int    $number Recorded generation number.
	 * @throws \Throwable If the file cannot be provisioned.
	 */
	public static function provision( PDO $db, $token, $number, $dimension ) {
		if ( 'wal' !== $db->query( 'PRAGMA journal_mode = WAL' )->fetchColumn() ) {
			throw new \RuntimeException( 'SQLite did not set WAL mode' );
		}
		self::transaction( $db, true, static function () use ( $db, $token, $number, $dimension ) {
			$db->exec( '
				CREATE TABLE metadata (
					id INTEGER PRIMARY KEY CHECK (id = 1),
					schema_version INTEGER NOT NULL,
					embedding_model TEXT NOT NULL,
					dimension INTEGER NOT NULL,
					projection_version INTEGER NOT NULL,
					plane_sets INTEGER NOT NULL,
					planes_per_set INTEGER NOT NULL,
					site_token TEXT NOT NULL,
					generation INTEGER NOT NULL
				);
				CREATE TABLE planes (
					plane_set INTEGER NOT NULL,
					plane_index INTEGER NOT NULL,
					coordinates BLOB NOT NULL,
					PRIMARY KEY (plane_set, plane_index)
				);
				CREATE TABLE fragments (
					row_key INTEGER PRIMARY KEY AUTOINCREMENT,
					post_id INTEGER NOT NULL CHECK (post_id > 0),
					ordinal INTEGER NOT NULL CHECK (ordinal >= 0),
					post_type TEXT NOT NULL,
					post_title TEXT NOT NULL,
					post_url TEXT NOT NULL,
					fragment TEXT NOT NULL,
					embedding BLOB NOT NULL
				);
				CREATE UNIQUE INDEX fragments_post_ordinal ON fragments (post_id, ordinal);
				CREATE TABLE memberships (
					plane_set INTEGER NOT NULL,
					bucket_code INTEGER NOT NULL,
					post_type TEXT NOT NULL,
					fragment_row_key INTEGER NOT NULL REFERENCES fragments (row_key) ON DELETE CASCADE
				);
				CREATE UNIQUE INDEX memberships_bucket_fragment ON memberships (plane_set, bucket_code, fragment_row_key);
				CREATE INDEX memberships_bucket_type_fragment ON memberships (plane_set, bucket_code, post_type, fragment_row_key);
				CREATE INDEX memberships_fragment ON memberships (fragment_row_key);
			' );

			$metadata = $db->prepare( 'INSERT INTO metadata (id, schema_version, embedding_model, dimension, projection_version, plane_sets, planes_per_set, site_token, generation)
				VALUES (1, ?, ?, ?, ?, ?, ?, ?, ?)' );
			foreach ( self::expected_metadata( $token, $number, $dimension ) as $index => $value ) {
				$metadata->bindValue( $index + 1, $value, is_int( $value ) ? PDO::PARAM_INT : PDO::PARAM_STR );
			}
			$metadata->execute();

			$insert = $db->prepare( 'INSERT INTO planes (plane_set, plane_index, coordinates) VALUES (?, ?, ?)' );
			for ( $set = 0; $set < Planes::SETS; ++$set ) {
				for ( $index = 0; $index < Planes::PER_SET; ++$index ) {
					$insert->bindValue( 1, $set, PDO::PARAM_INT );
					$insert->bindValue( 2, $index, PDO::PARAM_INT );
					$insert->bindValue( 3, Planes::generate( $dimension ), PDO::PARAM_LOB );
					$insert->execute();
				}
			}
		} );
	}

	/**
	 * Validate WAL, schema, metadata and planes in order, in a bounded snapshot.
	 *
	 * @param PDO    $db Generation connection.
	 * @param string $token Expected site identifier.
	 * @param int    $number Expected generation number.
	 * @return array|\WP_Error Decoded planes, or a diagnostic for the first unusable part.
	 */
	public static function inspect( PDO $db, $token, $number ) {
		try {
			return self::transaction( $db, false, static function () use ( $db, $token, $number ) {
				if ( 'wal' !== $db->query( 'PRAGMA journal_mode' )->fetchColumn() || ! self::has_schema( $db ) ) {
					return self::unusable( 'database', 'WAL mode or the required SQLite schema is missing', $number );
				}
				return self::read_projection( $db, $token, $number );
			} );
		} catch ( PDOException $failure ) {
			return self::unusable( 'database', 'SQLite could not inspect the database', $number, $failure );
		}
	}

	/**
	 * Read and validate the generation metadata and persisted projection in the caller's snapshot.
	 *
	 * @param PDO    $db Generation connection in a read transaction.
	 * @param string $token Expected site identifier.
	 * @param int    $number Expected generation number.
	 * @return array|\WP_Error Decoded planes or a diagnostic for invalid or unreadable data.
	 */
	public static function read_projection( PDO $db, $token, $number ) {
		$part = 'metadata';
		try {
			$rows = array_map( [ self::class, 'integers' ], $db->query( 'SELECT schema_version, embedding_model, dimension, projection_version, plane_sets, planes_per_set, site_token, generation FROM metadata LIMIT 2' )
				->fetchAll( PDO::FETCH_NUM ) );
			// The generation's own D (API-002): any allowed dimension, whatever the current setting is.
			$dimension = Data::parse_dimension( $rows[0][2] ?? null );
			if ( null === $dimension || [ self::expected_metadata( $token, $number, $dimension ) ] !== $rows ) {
				return self::unusable( $part, 'metadata does not match this schema, model, dimension, projection or generation', $number );
			}
			$part = 'planes';
			$rows = $db->query( 'SELECT plane_set, plane_index, coordinates, typeof(coordinates) FROM planes ORDER BY plane_set, plane_index LIMIT 49' )
				->fetchAll( PDO::FETCH_NUM );
			$planes = [];
			if ( Planes::SETS * Planes::PER_SET !== count( $rows ) ) {
				return self::unusable( $part, 'incorrect number of persisted planes', $number );
			}
			// Planes that all share one length other than 4 × D contradict the metadata, not each other.
			$lengths = array_unique( array_map( static function ( $row ) {
				return is_string( $row[2] ) ? strlen( $row[2] ) : -1;
			}, $rows ) );
			if ( 1 === count( $lengths ) && 4 * $dimension !== reset( $lengths ) ) {
				return self::unusable( 'metadata', 'metadata dimension does not match the persisted planes', $number );
			}
			foreach ( array_map( [ self::class, 'integers' ], $rows ) as $offset => [ $set, $index, $blob, $type ] ) {
				if ( intdiv( $offset, Planes::PER_SET ) !== $set || $offset % Planes::PER_SET !== $index || 'blob' !== $type ) {
					return self::unusable( $part, 'invalid persisted plane identity or storage type', $number );
				}
				$decoded = Planes::decode( $blob, $dimension );
				if ( null === $decoded ) {
					return self::unusable( $part, 'persisted plane has the wrong length or non-finite coordinates', $number );
				}
				$planes[ $set ][] = $decoded;
			}
			return $planes;
		} catch ( PDOException $failure ) {
			return self::unusable( $part, 'SQLite could not inspect the ' . $part, $number, $failure );
		}
	}

	/**
	 * Verify the columns, index keys and cascading foreign key required by all strategies.
	 *
	 * @param PDO $db Generation connection in an inspection transaction.
	 * @return bool Whether the generation contains the required schema.
	 * @throws PDOException If SQLite cannot read the schema.
	 */
	private static function has_schema( PDO $db ) {
		// PRAGMA table_info also describes views, which cannot replace the generation's tables.
		$count = $db->query( "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name IN ('metadata', 'planes', 'fragments', 'memberships')" )->fetchColumn();
		if ( count( self::COLUMNS ) !== (int) $count ) {
			return false;
		}
		foreach ( self::COLUMNS as $table => $required ) {
			$columns = $db->query( 'PRAGMA table_info(' . $table . ')' )->fetchAll( PDO::FETCH_ASSOC );
			if ( array_diff( $required, array_column( $columns, 'name' ) ) ) {
				return false;
			}
		}
		foreach ( self::INDEXES as $table => $expected ) {
			$indexes = $db->query( 'PRAGMA index_list(' . $table . ')' )->fetchAll( PDO::FETCH_ASSOC );
			$indexes = array_column( $indexes, null, 'name' );
			foreach ( $expected as $index => [ $unique, $columns ] ) {
				if ( ! isset( $indexes[ $index ] ) || $unique !== (bool) $indexes[ $index ]['unique'] || ! empty( $indexes[ $index ]['partial'] ) ) {
					return false;
				}
				$parts = $db->query( 'PRAGMA index_info(' . $index . ')' )->fetchAll( PDO::FETCH_ASSOC );
				if ( $columns !== array_column( $parts, 'name' ) ) {
					return false;
				}
			}
		}
		$keys = $db->query( 'PRAGMA foreign_key_list(memberships)' )->fetchAll( PDO::FETCH_ASSOC );
		foreach ( $keys as $key ) {
			if ( 'fragments' === $key['table'] && 'fragment_row_key' === $key['from'] && 'row_key' === $key['to'] && 'CASCADE' === $key['on_delete'] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Convert integer strings to int, since PDO SQLite before PHP 8.1 fetches INTEGER columns as strings.
	 *
	 * @param array $row Fetched row.
	 * @return array Row with canonical integer strings as int.
	 */
	private static function integers( array $row ) {
		foreach ( $row as $key => $value ) {
			if ( is_string( $value ) && preg_match( '/\A(?:0|-?[1-9][0-9]*)\z/', $value ) && (string) (int) $value === $value ) {
				$row[ $key ] = (int) $value;
			}
		}
		return $row;
	}

	/**
	 * Return metadata for the current schema and projection.
	 *
	 * @param string $token Expected site identifier.
	 * @param int    $number Recorded generation.
	 * @param int    $dimension The generation's D.
	 * @return array Values in metadata column order.
	 */
	private static function expected_metadata( $token, $number, $dimension ) {
		return [
			self::SCHEMA_VERSION,
			Data::EMBEDDING_MODEL,
			(int) $dimension,
			Planes::FORMAT,
			Planes::SETS,
			Planes::PER_SET,
			$token,
			$number,
		];
	}

	/**
	 * Build a safe usability diagnostic for the current inspection stage.
	 *
	 * @param string            $part One of the fixed usability parts.
	 * @param string            $detail Private detail for the failing check.
	 * @param int|null          $number Recorded generation if known.
	 * @param PDOException|null $exception SQLite failure if one occurred.
	 * @return \WP_Error Usability failure.
	 */
	public static function unusable( $part, $detail, $number = null, ?PDOException $exception = null ) {
		$messages = [
			'record'   => __( 'The SQLite index record is unusable.', 'jet-ai-search' ),
			'directory' => __( 'The SQLite index directory is unusable.', 'jet-ai-search' ),
			'file'     => __( 'The SQLite index file is unusable.', 'jet-ai-search' ),
			'database' => __( 'The SQLite index database is unusable.', 'jet-ai-search' ),
			'metadata' => __( 'The SQLite index metadata is unusable.', 'jet-ai-search' ),
			'planes'   => __( 'The SQLite index planes are unusable.', 'jet-ai-search' ),
		];
		return self::error( 'unusable', $messages[ $part ], $detail, $number, $exception );
	}

	/**
	 * Create a public-safe error with underlying diagnostic data.
	 *
	 * @param string            $operation Stable operation or failure class.
	 * @param string            $message Safe localized description.
	 * @param string            $detail Underlying failure detail.
	 * @param int|null          $number Recorded generation if known.
	 * @param PDOException|null $exception SQLite failure if one occurred.
	 * @return \WP_Error Backend-specific diagnostic.
	 */
	public static function error( $operation, $message, $detail, $number = null, ?PDOException $exception = null ) {
		$data = [ 'backend' => 'sqlite_buckets', 'detail' => $detail ];
		if ( null !== $number ) {
			$data['generation'] = $number;
		}
		if ( null !== $exception ) {
			$code = (int) ( $exception->errorInfo[1] ?? $exception->getCode() );
			$description = $exception->errorInfo[2] ?? $exception->getMessage();
			$data['detail'] .= ': ' . $description;
			$data['sqlite_error'] = [ 'code' => $code, 'message' => $description ];
			if ( self::is_lock_error( $exception ) ) {
				$operation = 'lock_timeout';
				if ( '' === $message ) {
					$message = __( 'The SQLite index could not obtain a lock in time.', 'jet-ai-search' );
				}
			} elseif ( self::SQLITE_FULL === ( $code & 255 ) ) {
				$operation = 'full';
				if ( '' === $message ) {
					$message = __( 'The SQLite index storage is full.', 'jet-ai-search' );
				}
			}
		}
		if ( '' === $message ) {
			$message = __( 'An SQLite index operation failed.', 'jet-ai-search' );
		}
		return new \WP_Error( 'jet_ai_search_sqlite_' . $operation, $message, $data );
	}

	/**
	 * Check for a SQLite lock error, including an extended result code.
	 *
	 * @param PDOException $exception SQLite statement failure.
	 * @return bool Whether SQLite reported BUSY or LOCKED.
	 */
	public static function is_lock_error( PDOException $exception ) {
		$code = (int) ( $exception->errorInfo[1] ?? $exception->getCode() ) & 255;
		return self::SQLITE_BUSY === $code || self::SQLITE_LOCKED === $code;
	}
}
