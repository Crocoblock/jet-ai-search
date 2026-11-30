<?php
namespace JET_AI_Search\Tests;

/**
 * wpdb double for PHP unit tests: scripted server answers, no real queries.
 *
 * Responses are matched by regular expression in insertion order, last added first.
 * A response is a list of rows (assoc arrays), an int (affected rows for writes),
 * or a Fake_Error. Every query is recorded in $log.
 */
class Fake_Wpdb extends \wpdb {

	/**
	 * @var string[]
	 */
	public $log = [];

	/**
	 * @var array[] [ pattern, response ]
	 */
	private $responses = [];

	/**
	 * Skip the parent constructor (no connection); reuse the real handle only for escaping.
	 *
	 * @param string $prefix
	 * @param string $dbname
	 */
	public function __construct( $prefix = 'wptests_', $dbname = 'jet_ai_search_tests' ) {
		$this->dbh    = $GLOBALS['wpdb']->dbh;
		$this->ready  = true;
		$this->dbname = $dbname;
		$this->prefix = $prefix;
		$this->base_prefix = $prefix;
		$this->charset = 'utf8mb4';
		$this->collate = 'utf8mb4_bin';
		$this->show_errors( false );
	}

	/**
	 * Register an answer. Later registrations win over earlier ones.
	 *
	 * @param  string $pattern  Regex matched against the SQL.
	 * @param  mixed  $response
	 * @return $this
	 */
	public function on( $pattern, $response ) {
		array_unshift( $this->responses, [ $pattern, $response ] );
		return $this;
	}

	/**
	 * Queries matching a pattern.
	 *
	 * @param  string $pattern
	 * @return string[]
	 */
	public function queries_matching( $pattern ) {
		return array_values( preg_grep( $pattern, $this->log ) );
	}

	/**
	 * {@inheritdoc}
	 */
	public function query( $query ) {

		$this->flush();
		$this->log[]      = $query;
		$this->last_query = $query;

		$response = [];

		foreach ( $this->responses as $entry ) {
			if ( preg_match( $entry[0], $query ) ) {
				$response = is_callable( $entry[1] ) ? call_user_func( $entry[1], $query ) : $entry[1];
				break;
			}
		}

		if ( $response instanceof Fake_Error ) {
			$this->last_error = $response->message;
			return false;
		}

		if ( is_int( $response ) ) {
			$this->rows_affected = $response;
			return $response;
		}

		$this->last_result = array_map( function ( $row ) {
			return (object) $row;
		}, $response );
		$this->num_rows = count( $this->last_result );

		return $this->num_rows;

	}

	/**
	 * Nothing to close: the handle belongs to the global connection.
	 */
	public function close() {
		return true;
	}

}

/**
 * A scripted server error.
 */
class Fake_Error {

	/**
	 * @var string
	 */
	public $message;

	/**
	 * @param string $message Raw server error text.
	 */
	public function __construct( $message ) {
		$this->message = $message;
	}

}
