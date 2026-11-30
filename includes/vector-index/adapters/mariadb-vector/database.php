<?php
namespace JET_AI_Search\Vector_Index\Adapters\Mariadb_Vector;

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Shared error and advisory-lock handling on the site's existing WordPress connection.
 */
class Database {

	/** @var \wpdb The WordPress database connection. */
	public $wpdb;

	/** @param \wpdb $wpdb Connection for the site and generations being operated on. */
	public function __construct( \wpdb $wpdb ) {
		$this->wpdb = $wpdb;
	}

	/**
	 * Keep wpdb from rendering raw server errors while the operation handles them.
	 *
	 * @param callable $operation Operation using this connection.
	 * @return mixed Operation result.
	 */
	public function quietly( callable $operation ) {
		$previous = $this->wpdb->suppress_errors( true );
		try {
			return $operation();
		} finally {
			$this->wpdb->suppress_errors( $previous );
		}
	}

	/**
	 * Serialize the given work on this database and release its lock on every exit.
	 *
	 * @param string $scope Trusted site or generation/post scope.
	 * @param string $code Operation-specific error class.
	 * @param string $message Safe message when the lock cannot be obtained.
	 * @param int|null $generation Generation, when known.
	 * @param callable $operation Work to run while the lock is held.
	 * @return mixed Operation result or a WP_Error.
	 */
	public function locked( $scope, $code, $message, $generation, callable $operation ) {
		$db = $this->wpdb;
		$lock = 'jas_mdb_' . substr( hash( 'sha256', $db->dbname . "\0" . $scope ), 0, 56 );
		if ( '1' !== (string) $db->get_var( $db->prepare( 'SELECT GET_LOCK(%s, %d)', $lock, 15 ) ) ) {
			return $this->failure( $code, $message, $generation );
		}
		try {
			return $operation();
		} finally {
			$db->query( $db->prepare( 'DO RELEASE_LOCK(%s)', $lock ) );
		}
	}

	/**
	 * Construct an error without disclosing database details in its message.
	 *
	 * @param string $code Operation-specific error class.
	 * @param string $message Localized message safe for display.
	 * @param int|null $generation Generation, when known.
	 * @param string|null $db_error Raw error from the failed statement, when available.
	 * @return \WP_Error Error with backend and optional private diagnostics.
	 */
	public static function error( $code, $message, $generation = null, $db_error = null ) {
		$data = [ 'backend' => 'mariadb_vector' ];
		if ( null !== $generation ) {
			$data['generation'] = $generation;
		}
		if ( null !== $db_error && '' !== $db_error ) {
			$data['db_error'] = $db_error;
		}
		return new \WP_Error( 'jet_ai_search_mariadb_' . $code, $message, $data );
	}

	/**
	 * Capture the current raw server error before rollback or another statement.
	 *
	 * @param string $code Operation-specific error class.
	 * @param string $message Localized message safe for display.
	 * @param int|null $generation Generation, when known.
	 * @return \WP_Error Safe error with private diagnostics.
	 */
	public function failure( $code, $message, $generation = null ) {
		return self::error( $code, $message, $generation, $this->wpdb->last_error );
	}
}
