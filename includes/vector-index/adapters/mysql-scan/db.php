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
	 * Cached table existence flag.
	 *
	 * @var bool|null
	 */
	private $table_exists = null;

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
	 * Columns schema. Unchanged so existing rows stay readable.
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
			'embedding'  => 'LONGTEXT',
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

		if ( null !== $this->table_exists && ! $force ) {
			return $this->table_exists;
		}

		$wpdb  = $this->wpdb();
		$table = $this->table();

		$this->table_exists = ( $table === $wpdb->get_var(
			$wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) )
		) );

		return $this->table_exists;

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
