<?php
namespace JET_AI_Search\Vector_Index\Adapters\Mariadb_Vector;

use JET_AI_Search\Data;

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Metadata, trusted identifiers and native vector index definitions for one site.
 *
 * Only provisioning creates tables. Retired, failed and abandoned tables stay in place.
 */
class Generations {

	const PROVISIONING = 'provisioning';
	const STAGING = 'staging';
	const LIVE = 'live';
	const RETIRED = 'retired';
	const FAILED = 'failed';

	private const SCHEMA_VERSION = 1;
	private const MAX_NUMBER = 4294967295;
	private const BASE = 'jet_ai_mdb_vec_';

	/** @var \wpdb Site connection. */
	private $wpdb;

	/** @var string Prefix captured when binding to this site. */
	private $prefix;

	/** @param \wpdb $wpdb Connection whose current prefix identifies the site. */
	public function __construct( \wpdb $wpdb ) {
		$this->wpdb = $wpdb;
		$this->prefix = $wpdb->prefix;
	}

	/**
	 * Validate identifiers before using the prefix in SQL.
	 *
	 * @return string Empty for a usable prefix, otherwise a safe diagnostic.
	 */
	public function prefix_problem() {
		if ( ! is_string( $this->prefix ) || ! preg_match( '/\A[A-Za-z0-9_]+\z/', $this->prefix ) ) {
			return __( 'The table prefix cannot be used for the MariaDB vector index.', 'jet-ai-search' );
		}
		if ( strlen( $this->table( self::MAX_NUMBER ) ) > 64 ) {
			return __( 'The table prefix is too long for the MariaDB vector index.', 'jet-ai-search' );
		}
		return '';
	}

	/** @return string Trusted metadata table name after validating the prefix. */
	public function metadata_table() {
		return $this->prefix . self::BASE . 'meta';
	}

	/**
	 * Derive a table name after validating the prefix and generation number.
	 *
	 * @param int $generation Reserved positive generation number.
	 * @return string Trusted table name.
	 */
	public function table( $generation ) {
		return $this->prefix . self::BASE . 'g' . $generation;
	}

	/**
	 * Read one record from the site's metadata table.
	 *
	 * @param int|null $generation Explicit target, or null to find the live generation.
	 * @return array|null Metadata row, or null when missing or unreadable.
	 */
	public function get( $generation = null ) {
		$db = $this->wpdb;
		$table = $this->metadata_table();
		// A missing metadata table fails the statement, which callers run with errors suppressed.
		if ( null === $generation ) {
			$sql = $db->prepare( "SELECT * FROM `$table` WHERE state = %s ORDER BY generation DESC LIMIT 1", self::LIVE );
		} else {
			$sql = $db->prepare( "SELECT * FROM `$table` WHERE generation = %d", $generation );
		}
		$record = $db->get_row( $sql, ARRAY_A );
		return '' === $db->last_error ? $record : null;
	}

	/**
	 * Verify metadata and, if compatible, the fragment table and its vector key.
	 *
	 * @param array|null $record Generation metadata from the database.
	 * @param string[] $states Acceptable states, in the caller's lifecycle context.
	 * @return string Empty when usable, otherwise the first safe diagnostic.
	 */
	public function problem( $record, array $states, $dimension = null ) {
		if ( ! $record ) {
			return __( 'The generation metadata is missing or unavailable.', 'jet-ai-search' );
		}
		if ( ! in_array( $record['state'] ?? '', $states, true ) ) {
			switch ( $record['state'] ?? '' ) {
				case self::PROVISIONING:
					return __( 'The generation metadata is still in the provisioning state.', 'jet-ai-search' );
				case self::FAILED:
					return __( 'The generation metadata is in the failed state.', 'jet-ai-search' );
				default:
					return __( 'The generation metadata state is incompatible.', 'jet-ai-search' );
			}
		}
		if ( self::SCHEMA_VERSION !== (int) ( $record['schema_version'] ?? 0 ) ) {
			return __( 'The generation metadata has an incompatible schema version.', 'jet-ai-search' );
		}
		if ( Data::EMBEDDING_MODEL !== ( $record['model'] ?? '' ) ) {
			return __( 'The generation metadata has an incompatible embedding model.', 'jet-ai-search' );
		}
		// A dimension that differs from the setting is reported through the embedding status (API-002).
		// Only an unsupported D, or one other than the job's, makes the generation unusable.
		$recorded = Data::parse_dimension( (int) ( $record['dimension'] ?? 0 ) );
		if ( null === $recorded || ( null !== $dimension && (int) $dimension !== $recorded ) ) {
			return __( 'The generation metadata has an incompatible embedding dimension.', 'jet-ai-search' );
		}
		$generation = (int) ( $record['generation'] ?? 0 );
		if ( $generation < 1 || $generation > self::MAX_NUMBER ) {
			return __( 'The generation metadata has an invalid generation number.', 'jet-ai-search' );
		}
		// Check the physical index first. Only a failed check needs a lookup to tell a missing table apart.
		if ( ! $this->has_vector_index( $generation, $recorded ) ) {
			if ( ! $this->exists( $this->table( $generation ) ) ) {
				return __( 'The generation table is missing or unavailable.', 'jet-ai-search' );
			}
			// Metadata that names another D than the table's column is a dimension problem.
			$column = $this->column_dimension( $generation );
			if ( null !== $column && $column !== $recorded ) {
				return __( 'The generation metadata has an incompatible embedding dimension.', 'jet-ai-search' );
			}
			return __( 'The generation vector index is missing or is incompatible with Euclidean embeddings.', 'jet-ai-search' );
		}
		return '';
	}

	/**
	 * Check the physical index and dimension without scanning any fragment rows.
	 *
	 * @param int $generation Reserved generation number.
	 * @param int $dimension  The generation's own D, from Data::EMBEDDING_DIMENSIONS.
	 * @return bool Whether the column and its Euclidean vector key are usable.
	 */
	public function has_vector_index( $generation, $dimension ) {
		$db = $this->wpdb;
		$table = $this->table( $generation );
		// Compatibility SQL modes can hide index options in SHOW CREATE TABLE.
		$ddl = $db->get_var( "SET STATEMENT sql_mode = '', sql_quote_show_create = 1 FOR SHOW CREATE TABLE `$table`", 1 );
		$dimension = (int) $dimension;
		if ( ! is_string( $ddl )
			|| ! preg_match( "/^[ \t]+`embedding` vector\\($dimension\\) NOT NULL\\b/im", $ddl )
			|| ! preg_match( '/^[ \t]+VECTOR (?:KEY|INDEX) `((?:[^`\r\n]|``)+)`\s*\(`embedding`\)([^\r\n]*)/im', $ddl, $key ) ) {
			return false;
		}
		if ( preg_match( '/\s`?DISTANCE`?\s*=\s*([\x27\x22]?)(EUCLIDEAN|COSINE)\1(?=[\s,]|\z)/i', $key[2], $metric ) ) {
			return 'EUCLIDEAN' === strtoupper( $metric[2] );
		}

		// SHOW CREATE omits inherited metrics. The optimizer uses the vector key only for its actual metric.
		$vector = '[1' . str_repeat( ',0', $dimension - 1 ) . ']';
		$plan = $db->get_row( $db->prepare(
			"EXPLAIN SELECT id FROM `$table` ORDER BY VEC_DISTANCE_EUCLIDEAN(embedding, VEC_FromText(%s)) LIMIT %d",
			$vector,
			1
		), ARRAY_A );
		return str_replace( '``', '`', $key[1] ) === ( $plan['key'] ?? null );
	}

	/**
	 * D declared by the generation table's embedding column. Read only on a failed index check.
	 *
	 * @param int $generation Reserved generation number.
	 * @return int|null Column dimension, or null when it cannot be read.
	 */
	private function column_dimension( $generation ) {
		$table = $this->table( $generation );
		$ddl = $this->wpdb->get_var( "SET STATEMENT sql_mode = '', sql_quote_show_create = 1 FOR SHOW CREATE TABLE `$table`", 1 );
		return is_string( $ddl ) && preg_match( '/^[ \t]+`embedding` vector\((\d+)\)/im', $ddl, $match ) ? (int) $match[1] : null;
	}

	/**
	 * Find the highest recorded number, optionally including site-owned table names.
	 *
	 * @param bool $include_tables Whether to reserve names without metadata during allocation.
	 * @return int|null Maximum used number, zero when empty, null on database error.
	 */
	public function latest( $include_tables = false ) {
		$db = $this->wpdb;
		$metadata = $this->metadata_table();
		$number = (int) $db->get_var( "SELECT MAX(generation) FROM `$metadata`" );
		if ( '' !== $db->last_error ) {
			return null;
		}
		if ( ! $include_tables ) {
			return $number;
		}
		$base = $this->prefix . self::BASE . 'g';
		$tables = $db->get_col( $db->prepare( 'SHOW TABLES LIKE %s', $db->esc_like( $base ) . '%' ) );
		if ( '' !== $db->last_error ) {
			return null;
		}
		// Servers with lower_case_table_names report lower-cased names for a mixed-case prefix.
		$pattern = '/\A' . preg_quote( $base, '/' ) . '([1-9][0-9]*)\z/i';
		foreach ( $tables as $table ) {
			if ( preg_match( $pattern, $table, $matches ) ) {
				$number = max( $number, (int) $matches[1] );
			}
		}
		return $number;
	}

	/**
	 * Create metadata storage if necessary. Called only after acquiring the provisioning lock.
	 *
	 * @return bool False if DDL failed.
	 */
	public function ensure_metadata() {
		$table = $this->metadata_table();
		$charset = $this->wpdb->get_charset_collate();
		return false !== $this->wpdb->query( "CREATE TABLE IF NOT EXISTS `$table` (
			generation INT UNSIGNED NOT NULL,
			schema_version SMALLINT UNSIGNED NOT NULL,
			model VARCHAR(100) NOT NULL,
			dimension INT UNSIGNED NOT NULL,
			state VARCHAR(20) NOT NULL,
			PRIMARY KEY (generation),
			KEY live_generation (state, generation)
		) ENGINE=InnoDB $charset" );
	}

	/**
	 * Persist a fresh provisioning record before creating its fragment table.
	 *
	 * @param int $generation Next available number.
	 * @param int $dimension  D the generation is built for.
	 * @return bool False if the record was not inserted.
	 */
	public function reserve( $generation, $dimension ) {
		$db = $this->wpdb;
		$table = $this->metadata_table();
		return 1 === $db->query( $db->prepare(
			"INSERT INTO `$table` (generation, schema_version, model, dimension, state) VALUES (%d, %d, %s, %d, %s)",
			$generation, self::SCHEMA_VERSION, Data::EMBEDDING_MODEL, (int) $dimension, self::PROVISIONING
		) );
	}

	/**
	 * Create the empty generation from its reserved number.
	 *
	 * @param int $generation Reserved number.
	 * @param int $dimension  D from Data::EMBEDDING_DIMENSIONS; only this integer reaches the DDL.
	 * @return bool False if table or inline index creation failed.
	 */
	public function create_table( $generation, $dimension ) {
		$table = $this->table( $generation );
		$dimension = (int) $dimension;
		$charset = $this->wpdb->get_charset_collate();
		return false !== $this->wpdb->query( "CREATE TABLE `$table` (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			post_id BIGINT UNSIGNED NOT NULL,
			ordinal INT UNSIGNED NOT NULL,
			source VARCHAR(64) NULL,
			post_title LONGTEXT NULL,
			post_url LONGTEXT NULL,
			fragment LONGTEXT NULL,
			embedding VECTOR($dimension) NOT NULL,
			PRIMARY KEY (id),
			UNIQUE KEY post_fragment (post_id, ordinal),
			VECTOR INDEX embedding_vector (embedding) DISTANCE=EUCLIDEAN
		) ENGINE=InnoDB $charset" );
	}

	/**
	 * Set the state of a provisioning record. A failed transition leaves the row unusable.
	 *
	 * @param int $generation Reserved number.
	 * @param string $state Staging or failed.
	 * @return bool Whether one record transitioned.
	 */
	public function finish_provisioning( $generation, $state ) {
		$db = $this->wpdb;
		$table = $this->metadata_table();
		return 1 === $db->query( $db->prepare(
			"UPDATE `$table` SET state = %s WHERE generation = %d AND state = %s",
			$state, $generation, self::PROVISIONING
		) );
	}

	/**
	 * Atomically swap live metadata while the caller holds the lifecycle lock.
	 *
	 * @param int $generation Latest ready staging generation.
	 * @param Database $database Site connection and error handling.
	 * @return true|\WP_Error On database failure, or when the caller has a transaction open on
	 *                        this connection, the previous live record remains live.
	 */
	public function promote( $generation, Database $database ) {
		$db = $this->wpdb;
		$table = $this->metadata_table();
		$message = __( 'Could not activate the MariaDB vector generation.', 'jet-ai-search' );
		$refused = $database->refuse_open_transaction(
			'activate',
			$message,
			__( 'The MariaDB vector generation cannot be activated while another database transaction is open on this connection.', 'jet-ai-search' ),
			$generation
		);
		if ( $refused ) {
			return $refused;
		}
		if ( false === $db->query( 'START TRANSACTION' ) ) {
			return $database->failure( 'activate', $message, $generation );
		}
		if ( false === $db->query( $db->prepare( "UPDATE `$table` SET state = %s WHERE state = %s", self::RETIRED, self::LIVE ) )
			|| 1 !== $db->query( $db->prepare( "UPDATE `$table` SET state = %s WHERE generation = %d AND state = %s", self::LIVE, $generation, self::STAGING ) )
			|| false === $db->query( 'COMMIT' ) ) {
			$error = $database->failure( 'activate', $message, $generation );
			$db->query( 'ROLLBACK' );
			return $error;
		}
		return true;
	}

	/**
	 * Check for a trusted table without trying to create or scan it.
	 *
	 * @param string $table Validated site table name.
	 * @return bool Whether the exact table exists.
	 */
	private function exists( $table ) {
		$db = $this->wpdb;
		$found = $db->get_var( $db->prepare( 'SHOW TABLES LIKE %s', $db->esc_like( $table ) ) );
		// Servers with lower_case_table_names report lower-cased names for a mixed-case prefix.
		return is_string( $found ) && 0 === strcasecmp( $table, $found );
	}

	/**
	 * Validate a lifecycle handle before using it in an identifier.
	 *
	 * @param mixed $generation Handle supplied by the switching job.
	 * @return bool Whether it is a supported positive generation number.
	 */
	public static function valid_number( $generation ) {
		return is_int( $generation ) && $generation > 0 && $generation <= self::MAX_NUMBER;
	}

	/**
	 * Accept a handle that was persisted and read back as a decimal string.
	 *
	 * @param mixed $generation Handle supplied by the switching job.
	 * @return mixed The integer for a canonical positive decimal string, otherwise the value unchanged.
	 */
	public static function normalize( $generation ) {
		if ( is_string( $generation ) && preg_match( '/\A[1-9][0-9]{0,9}\z/', $generation ) ) {
			return (int) $generation;
		}
		return $generation;
	}
}
