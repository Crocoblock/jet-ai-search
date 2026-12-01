<?php
namespace JET_AI_Search\Tests;

/**
 * Real disposable connection that records MariaDB retrieval rounds and can pause after the first.
 */
class MariaDB_Search_Wpdb extends Failing_Wpdb {

	/**
	 * @var array[] One entry per retrieval statement: SQL, LIMIT and returned row count (false on failure).
	 */
	public $retrievals = [];

	/**
	 * @var callable|null One-shot callback run after the first retrieval statement returns.
	 */
	public $after_first_round;

	/**
	 * Run the statement and record it when it is a nearest-neighbor retrieval (never an EXPLAIN).
	 *
	 * @param string $query Prepared SQL.
	 * @return int|bool Statement result.
	 */
	public function query( $query ) {
		$result = parent::query( $query );
		if ( ! preg_match( '/^\s*EXPLAIN\b/i', $query )
			&& preg_match( '/\bVEC_DISTANCE_EUCLIDEAN\b.*\bLIMIT\s+(\d+)\s*$/is', $query, $limit ) ) {
			$this->retrievals[] = [
				'sql'   => $query,
				'limit' => (int) $limit[1],
				'rows'  => false === $result ? false : count( (array) $this->last_result ),
			];
			if ( $this->after_first_round ) {
				$callback = $this->after_first_round;
				$this->after_first_round = null;
				$callback();
			}
		}
		return $result;
	}

	/** @return int[] LIMIT of each recorded retrieval statement, in order. */
	public function limits() {
		return array_column( $this->retrievals, 'limit' );
	}
}
