<?php
namespace JET_AI_Search\Vector_Index\Adapters\Mysql_Scan;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Table helper for the mysql_scan backend (STORE-002).
 *
 * Moved from includes/db.php. Only the schema and provisioning parts are kept;
 * row operations live in Index with prepared SQL.
 */
class DB {

	/**
	 * Cached table existence by site-prefixed table name.
	 *
	 * @var array<string, bool>
	 */
	private $table_exists = [];

	/**
	 * Returns WPDB instance
	 *
	 * @return \wpdb
	 */
	public function wpdb() {
		global $wpdb;
		return $wpdb;
	}

	/**
	 * Site-prefixed table name.
	 *
	 * @return string
	 */
	public function table() {
		return $this->wpdb()->prefix . 'jet_ai_embeddings_index';
	}

	/**
	 * Column definitions for a new index table.
	 *
	 * @return array
	 */
	public function schema() {
		return [
			'ID'         => 'BIGINT(20) NOT NULL AUTO_INCREMENT',
			'post_id'    => 'BIGINT(20)',
			'post_title' => 'TEXT',
			'post_url'   => 'TEXT',
			'fragment'   => 'LONGTEXT',
			'embedding'  => 'MEDIUMBLOB NOT NULL',
			'source'     => 'TEXT',
		];
	}

	/**
	 * Column names the backend needs to operate.
	 *
	 * @return string[]
	 */
	public function required_columns() {
		return array_keys( $this->schema() );
	}

	/**
	 * Query the embedding column type, also usable in the search query to avoid a round trip.
	 *
	 * @return string
	 */
	public function embedding_type_sql() {
		return $this->wpdb()->prepare(
			"SELECT DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = 'embedding'",
			$this->table()
		);
	}

	/**
	 * Verify that the existing table stores binary embeddings before reading vectors.
	 *
	 * @return true|\WP_Error
	 */
	public function check_embedding_column() {
		return $this->check_embedding_type( $this->wpdb()->get_var( $this->embedding_type_sql() ) );
	}

	/**
	 * @param  string|null $type Database column type, or null when unreadable.
	 * @return true|\WP_Error
	 */
	public function check_embedding_type( $type ) {

		$data = [ 'backend' => 'mysql_scan' ];

		if ( null === $type ) {
			return new \WP_Error( 'jet_ai_search_index_schema', __( 'The embedding column could not be read. Check the index table and the database user privileges.', 'jet-ai-search' ), $data );
		}

		// Pre-release text columns held JSON, which can have the same byte length as a float32 BLOB.
		if ( ! in_array( strtolower( $type ), [ 'tinyblob', 'blob', 'mediumblob', 'longblob' ], true ) ) {
			return new \WP_Error( 'jet_ai_search_index_schema', __( 'The index table was created by an earlier development version that stored embeddings as text. Drop the table, delete the jet_ai_search_mysql_scan_dimension option, and fetch your content again.', 'jet-ai-search' ), $data );
		}

		return true;

	}

	/**
	 * CREATE TABLE statement for dbDelta.
	 *
	 * @return string
	 */
	public function get_table_schema() {

		$charset_collate = $this->wpdb()->get_charset_collate();
		$table           = $this->table();
		$columns_schema  = '';

		foreach ( $this->schema() as $col => $sql ) {
			$columns_schema .= $col . ' ' . $sql . ",\n";
		}

		return "CREATE TABLE $table (
			$columns_schema
			PRIMARY KEY  (ID)
		) $charset_collate;";

	}

	/**
	 * Check if the table exists. Read-only.
	 *
	 * @param  bool $force Skip the cached value.
	 * @return bool
	 */
	public function is_table_exists( $force = false ) {

		$wpdb  = $this->wpdb();
		$table = $this->table();

		if ( isset( $this->table_exists[ $table ] ) && ! $force ) {
			return $this->table_exists[ $table ];
		}

		$this->table_exists[ $table ] = ( $table === $wpdb->get_var(
			$wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) )
		) );

		return $this->table_exists[ $table ];

	}

	/**
	 * Create the table if it is missing. Called on the first write.
	 *
	 * @return bool Whether the table exists afterwards.
	 */
	public function create_table() {

		if ( $this->is_table_exists() ) {
			return true;
		}

		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}

		dbDelta( $this->get_table_schema() );

		return $this->is_table_exists( true );

	}

}
