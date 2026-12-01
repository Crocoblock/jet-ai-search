<?php
namespace JET_AI_Search\Vector_Index\Adapters\Mysql_Vector;

use JET_AI_Search\Vector_Index\Transaction;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Generation tables and metadata of the mysql_vector backend for one site (STORE-003).
 *
 * A generation is one fragment table `{prefix}jet_ai_vec_g{N}` plus a row in the site's
 * metadata table `{prefix}jet_ai_vec_meta` (schema version, model, dimension, state).
 * Identifiers are built only from the site prefix, the fixed base name and an integer, and
 * only after is_prefix_usable() accepted the prefix. Nothing here drops or truncates a table.
 */
class Generations {

	/**
	 * Fixed base name shared by all tables of this backend.
	 */
	const BASE = 'jet_ai_vec_';

	/**
	 * Metadata schema version written by this code.
	 */
	const SCHEMA_VERSION = 1;

	/**
	 * MySQL identifier length limit.
	 */
	const MAX_IDENTIFIER = 64;

	/**
	 * Digits reserved for the generation number when checking the identifier length.
	 */
	const RESERVED_DIGITS = 10;

	/**
	 * Generation states.
	 */
	const PROVISIONING = 'provisioning';
	const STAGING      = 'staging';
	const LIVE         = 'live';
	const RETIRED      = 'retired';
	const FAILED       = 'failed';

	/**
	 * @var \wpdb
	 */
	private $wpdb;

	/**
	 * @param \wpdb $wpdb Connection of the site the generations belong to.
	 */
	public function __construct( \wpdb $wpdb ) {
		$this->wpdb = $wpdb;
	}

	/**
	 * Whether the prefix only holds [A-Za-z0-9_]. An unsafe prefix is never interpolated.
	 *
	 * @return bool
	 */
	public function is_prefix_safe() {
		return is_string( $this->wpdb->prefix ) && 1 === preg_match( '/^[A-Za-z0-9_]+$/', $this->wpdb->prefix );
	}

	/**
	 * Whether every table name of this backend fits the identifier limit.
	 *
	 * @return bool
	 */
	public function fits_identifier_limit() {
		return strlen( $this->wpdb->prefix . self::BASE . 'g' . str_repeat( '9', self::RESERVED_DIGITS ) ) <= self::MAX_IDENTIFIER;
	}

	/**
	 * @return string
	 */
	public function meta_table() {
		return $this->wpdb->prefix . self::BASE . 'meta';
	}

	/**
	 * @param  int $generation
	 * @return string
	 */
	public function table( $generation ) {
		return $this->wpdb->prefix . self::BASE . 'g' . absint( $generation );
	}

	/**
	 * Read-only existence check.
	 *
	 * @param  string $table
	 * @return bool
	 */
	public function table_exists( $table ) {
		$found = $this->wpdb->get_var(
			$this->wpdb->prepare( 'SHOW TABLES LIKE %s', $this->wpdb->esc_like( $table ) )
		);

		// Servers with lower_case_table_names report lower-cased names for a mixed-case prefix.
		return is_string( $found ) && 0 === strcasecmp( $table, $found );
	}

	/**
	 * Metadata of one generation.
	 *
	 * @param  int $generation
	 * @return array|null Normalized record, or null when absent (or the metadata table is missing).
	 */
	public function get( $generation ) {

		if ( ! $this->table_exists( $this->meta_table() ) ) {
			return null;
		}

		$row = $this->wpdb->get_row( $this->wpdb->prepare(
			"SELECT * FROM `{$this->meta_table()}` WHERE generation = %d",
			absint( $generation )
		), ARRAY_A );

		return $row ? $this->normalize( $row ) : null;

	}

	/**
	 * Metadata of the site's live generation, read with a single query.
	 * A missing metadata table fails the query and also yields null.
	 *
	 * @return array|null
	 */
	public function get_live() {

		$row = $this->wpdb->get_row( $this->wpdb->prepare(
			"SELECT * FROM `{$this->meta_table()}` WHERE state = %s ORDER BY generation DESC LIMIT 1",
			self::LIVE
		), ARRAY_A );

		return $row ? $this->normalize( $row ) : null;

	}

	/**
	 * Highest generation number used by this site, in metadata or as a table name.
	 * Tables are included so a number is never reused, even after a partial failure.
	 *
	 * @return int
	 */
	public function latest_number() {

		$numbers = [ 0 ];

		if ( $this->table_exists( $this->meta_table() ) ) {
			$numbers[] = (int) $this->wpdb->get_var( "SELECT MAX(generation) FROM `{$this->meta_table()}`" );
		}

		$prefix = $this->wpdb->prefix . self::BASE . 'g';
		$tables = $this->wpdb->get_col( $this->wpdb->prepare( 'SHOW TABLES LIKE %s', $this->wpdb->esc_like( $prefix ) . '%' ) );

		foreach ( (array) $tables as $table ) {
			if ( preg_match( '/^' . preg_quote( $prefix, '/' ) . '(\d+)$/i', $table, $matches ) ) {
				$numbers[] = (int) $matches[1];
			}
		}

		return max( $numbers );

	}

	/**
	 * Create the metadata table if needed. Called only while preparing a target.
	 *
	 * @return bool
	 */
	public function ensure_meta_table() {

		$charset_collate = $this->wpdb->get_charset_collate();

		return false !== $this->wpdb->query(
			"CREATE TABLE IF NOT EXISTS `{$this->meta_table()}` (
				generation INT UNSIGNED NOT NULL,
				schema_version SMALLINT UNSIGNED NOT NULL,
				model VARCHAR(100) NOT NULL,
				dimension INT UNSIGNED NOT NULL,
				state VARCHAR(20) NOT NULL,
				created_at DATETIME NOT NULL,
				PRIMARY KEY (generation)
			) $charset_collate"
		);

	}

	/**
	 * Record a new generation. Fails if the number is taken.
	 *
	 * @param  int    $generation
	 * @param  string $model
	 * @param  int    $dimension
	 * @return bool
	 */
	public function insert( $generation, $model, $dimension ) {
		return false !== $this->wpdb->query( $this->wpdb->prepare(
			"INSERT INTO `{$this->meta_table()}` (generation, schema_version, model, dimension, state, created_at) VALUES (%d, %d, %s, %d, %s, %s)",
			$generation,
			self::SCHEMA_VERSION,
			$model,
			$dimension,
			self::PROVISIONING,
			gmdate( 'Y-m-d H:i:s' )
		) );
	}

	/**
	 * @param  int    $generation
	 * @param  string $state
	 * @return bool
	 */
	public function set_state( $generation, $state ) {
		return false !== $this->wpdb->query( $this->wpdb->prepare(
			"UPDATE `{$this->meta_table()}` SET state = %s WHERE generation = %d",
			$state,
			$generation
		) );
	}

	/**
	 * Atomically make a staging generation live and retire the previous live one.
	 *
	 * @param  int $generation
	 * @return true|string True on success, Transaction::OPEN when the caller has a transaction
	 *                     open on this connection (nothing is changed or committed), or
	 *                     Transaction::FAILED when a statement fails (the live record stays live).
	 */
	public function promote( $generation ) {

		$wpdb = $this->wpdb;
		$meta = $this->meta_table();

		$refusal = Transaction::prepare( $wpdb, Transaction::READ_WRITE );
		if ( null !== $refusal ) {
			return $refusal;
		}

		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			return Transaction::FAILED;
		}

		$ok = false !== $wpdb->query( $wpdb->prepare( "UPDATE `$meta` SET state = %s WHERE state = %s", self::RETIRED, self::LIVE ) )
			&& 1 === $wpdb->query( $wpdb->prepare( "UPDATE `$meta` SET state = %s WHERE generation = %d AND state = %s", self::LIVE, $generation, self::STAGING ) )
			&& false !== $wpdb->query( 'COMMIT' );

		if ( ! $ok ) {
			$error = $wpdb->last_error;
			$wpdb->query( 'ROLLBACK' );
			$wpdb->last_error = $error;
		}

		return $ok ? true : Transaction::FAILED;

	}

	/**
	 * @param  array $row
	 * @return array
	 */
	private function normalize( array $row ) {
		return [
			'generation'     => (int) $row['generation'],
			'schema_version' => (int) $row['schema_version'],
			'model'          => (string) $row['model'],
			'dimension'      => (int) $row['dimension'],
			'state'          => (string) $row['state'],
			'table'          => $this->table( $row['generation'] ),
		];
	}

}
