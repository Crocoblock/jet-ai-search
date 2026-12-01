<?php
namespace JET_AI_Search\Vector_Index;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Ordered journal of index changes made while a backend switch is pending (STORE-001, "Switching adapters").
 *
 * Every replacement, deletion and clear on the active index, and every post change during a
 * recovery rebuild, appends one row tagged with the switch token. The auto-increment ID gives
 * a total order across concurrent requests, so the job can replay changes in commit order.
 * Rows only name the post and the operation: the job re-reads the current state when it replays.
 */
class Switch_Log {

	const OP_REPLACE = 'replace';
	const OP_DELETE  = 'delete';
	const OP_CLEAR   = 'clear';
	const OP_POST    = 'post';

	/**
	 * @return \wpdb
	 */
	private function wpdb() {
		global $wpdb;
		return $wpdb;
	}

	/**
	 * Site-prefixed journal table.
	 *
	 * @return string
	 */
	public function table() {
		return $this->wpdb()->prefix . 'jet_ai_search_switch_log';
	}

	/**
	 * Whether the journal table exists. Read-only.
	 *
	 * @return bool
	 */
	public function exists() {
		$wpdb  = $this->wpdb();
		$table = $this->table();
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}

	/**
	 * Create the journal table when a switch starts.
	 *
	 * @return bool Whether the table exists afterwards.
	 */
	public function install() {

		if ( $this->exists() ) {
			return true;
		}

		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}

		$table   = $this->table();
		$charset = $this->wpdb()->get_charset_collate();

		dbDelta( "CREATE TABLE $table (
			ID BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			token VARCHAR(64) NOT NULL,
			op VARCHAR(16) NOT NULL,
			post_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY  (ID),
			KEY token_id (token, ID)
		) $charset;" );

		return $this->exists();

	}

	/**
	 * Append one change. A single INSERT, so it joins a caller's open transaction like the index write did.
	 *
	 * @param  string $token
	 * @param  string $op
	 * @param  int    $post_id
	 * @return bool
	 */
	public function append( $token, $op, $post_id = 0 ) {
		return (bool) $this->wpdb()->insert(
			$this->table(),
			[
				'token'   => (string) $token,
				'op'      => (string) $op,
				'post_id' => absint( $post_id ),
			],
			[ '%s', '%s', '%d' ]
		);
	}

	/**
	 * Changes recorded for a switch after the given journal ID, oldest first.
	 *
	 * @param  string $token
	 * @param  int    $after_id
	 * @param  int    $limit
	 * @return array|\WP_Error List of [ 'id' => int, 'op' => string, 'post_id' => int ].
	 */
	public function read( $token, $after_id, $limit ) {

		$wpdb  = $this->wpdb();
		$table = $this->table();

		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT ID, op, post_id FROM `$table` WHERE token = %s AND ID > %d ORDER BY ID ASC LIMIT %d",
			(string) $token,
			absint( $after_id ),
			max( 1, absint( $limit ) )
		), ARRAY_A );

		if ( $wpdb->last_error ) {
			return new \WP_Error( 'jet_ai_search_switch_log', __( 'Could not read the changes made during the switch.', 'jet-ai-search' ) );
		}

		return array_map( function ( $row ) {
			return [
				'id'      => absint( $row['ID'] ),
				'op'      => (string) $row['op'],
				'post_id' => absint( $row['post_id'] ),
			];
		}, (array) $rows );

	}

	/**
	 * Drop every row of a finished or failed switch.
	 *
	 * @param string $token
	 */
	public function purge( $token ) {
		if ( $this->exists() ) {
			$this->wpdb()->delete( $this->table(), [ 'token' => (string) $token ], [ '%s' ] );
		}
	}

}
