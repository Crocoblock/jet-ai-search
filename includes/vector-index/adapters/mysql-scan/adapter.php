<?php
namespace JET_AI_Search\Vector_Index\Adapters\Mysql_Scan;

use JET_AI_Search\Vector_Index\Adapter as Base_Adapter;
use JET_AI_Search\Vector_Index\Registry;
use JET_AI_Search\Vector_Index\Target_Lifecycle;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Stock MySQL with PHP scanning backend descriptor (STORE-002, SEARCH-002).
 *
 * The backend has a single table per site, so it can only be a switch target while another
 * backend is active. Its table is not in use then: preparing the target empties it and the
 * switching job copies the current index into it.
 */
class Adapter extends Base_Adapter implements Target_Lifecycle {

	/**
	 * Identifier of the only target this backend offers.
	 */
	const TARGET = 1;

	/**
	 * @var DB|null
	 */
	private $db = null;

	public function get_id() {
		return 'mysql_scan';
	}

	public function get_name() {
		return __( 'Stock MySQL', 'jet-ai-search' );
	}

	public function get_description() {
		return __( 'Stores embeddings as JSON in a WordPress database table and compares them in PHP. Works on any WordPress site; lookups get slower as the index grows.', 'jet-ai-search' );
	}

	public function get_setup_instructions() {
		return [
			__( 'No extra setup is needed. The index table is created in the WordPress database on the first indexing run.', 'jet-ai-search' ),
			__( 'The WordPress database user needs CREATE, SELECT, INSERT, DELETE and DROP privileges on the site tables.', 'jet-ai-search' ),
		];
	}

	/**
	 * @return DB
	 */
	public function db() {

		if ( null === $this->db ) {
			$this->db = new DB();
		}

		return $this->db;

	}

	/**
	 * Read-only connection, schema and privilege checks. Never creates or truncates the table.
	 *
	 * @return array
	 */
	public function probe() {

		$db   = $this->db();
		$wpdb = $db->wpdb();

		if ( method_exists( $wpdb, 'check_connection' ) && ! $wpdb->check_connection( false ) ) {
			return [
				'supported' => false,
				'reason'    => __( 'The WordPress database connection is not available.', 'jet-ai-search' ),
			];
		}

		if ( $db->is_table_exists( true ) ) {

			$table   = $db->table();
			$columns = $wpdb->get_col( "SHOW COLUMNS FROM `$table`" );

			if ( empty( $columns ) ) {
				return [
					'supported' => false,
					'reason'    => __( 'The index table exists but its columns could not be read. Check the database user privileges.', 'jet-ai-search' ),
				];
			}

			$missing = array_diff( $db->required_columns(), $columns );

			if ( ! empty( $missing ) ) {
				return [
					'supported' => false,
					'reason'    => sprintf(
						/* translators: %s: comma-separated column names */
						__( 'The index table has an incompatible schema. Missing columns: %s.', 'jet-ai-search' ),
						implode( ', ', $missing )
					),
				];
			}

			return [ 'supported' => true, 'reason' => '' ];

		}

		// Fresh site: the table is provisioned on the first write, so check that we could create it.
		if ( ! $this->can_create_tables() ) {
			return [
				'supported' => false,
				'reason'    => __( 'The database user is not allowed to create tables. Grant CREATE privileges or create the index table manually.', 'jet-ai-search' ),
			];
		}

		return [ 'supported' => true, 'reason' => '' ];

	}

	/**
	 * Best-effort grant check. If grants can't be read, assume the default WordPress setup.
	 *
	 * @return bool
	 */
	private function can_create_tables() {

		$wpdb   = $this->db()->wpdb();
		$grants = $wpdb->get_col( 'SHOW GRANTS FOR CURRENT_USER()' );

		if ( empty( $grants ) ) {
			return true;
		}

		foreach ( $grants as $grant ) {
			if ( preg_match( '/GRANT\s+(.*?)\s+ON\s/i', $grant, $matches ) ) {
				$privileges = strtoupper( $matches[1] );
				if ( false !== strpos( $privileges, 'ALL PRIVILEGES' ) || preg_match( '/(^|,\s*)CREATE(\s*,|$)/', $privileges ) ) {
					return true;
				}
			}
		}

		return false;

	}

	public function create_index() {
		return new Index( $this->db() );
	}

	/**
	 * Empty the site table for a switch back to mysql_scan. Refused while mysql_scan is active,
	 * because then the table is the source index.
	 *
	 * @return int|\WP_Error
	 */
	public function prepare_target() {

		$active = get_option( Registry::ACTIVE_OPTION, '' );
		$active = ( is_string( $active ) && '' !== $active ) ? $active : Registry::DEFAULT_ID;

		if ( $this->get_id() === $active ) {
			return $this->target_error( __( 'Stock MySQL is the active index and cannot be prepared as a new one.', 'jet-ai-search' ) );
		}

		if ( ! $this->db()->create_table() ) {
			return $this->target_error( __( 'Could not create the Stock MySQL index table.', 'jet-ai-search' ) );
		}

		$cleared = $this->create_index()->clear();

		if ( is_wp_error( $cleared ) ) {
			return $this->target_error( __( 'Could not empty the Stock MySQL index table.', 'jet-ai-search' ) );
		}

		return self::TARGET;

	}

	/**
	 * @param  int $target
	 * @return Index|\WP_Error
	 */
	public function get_target_index( $target ) {

		if ( self::TARGET !== (int) $target || ! $this->db()->is_table_exists( true ) ) {
			return $this->target_error( __( 'The Stock MySQL index table is missing.', 'jet-ai-search' ) );
		}

		return $this->create_index();

	}

	/**
	 * @param  int $target
	 * @return array
	 */
	public function get_target_status( $target ) {

		if ( self::TARGET !== (int) $target || ! $this->db()->is_table_exists( true ) ) {
			$reason = __( 'The Stock MySQL index table is missing.', 'jet-ai-search' );
			return [ 'status' => 'failed', 'reason' => $reason, 'error' => $this->target_error( $reason ) ];
		}

		return [ 'status' => 'ready', 'progress' => '', 'reason' => '' ];

	}

	/**
	 * The strategy always uses the site table, so a ready target needs no promotion.
	 *
	 * @param  int $target
	 * @return true|\WP_Error
	 */
	public function activate_target( $target ) {

		$status = $this->get_target_status( $target );

		return 'ready' === $status['status'] ? true : $status['error'];

	}

	/**
	 * @param  string $message Safe message.
	 * @return \WP_Error
	 */
	private function target_error( $message ) {
		return new \WP_Error( 'jet_ai_search_target_error', $message, [ 'backend' => 'mysql_scan' ] );
	}

}
