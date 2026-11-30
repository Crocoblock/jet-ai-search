<?php
namespace JET_AI_Search\Tests;

/**
 * Real wpdb connection that rejects one chosen query, for injected storage failures.
 */
class Failing_Wpdb extends \wpdb {

	/**
	 * @var array|null { pattern, remaining_matches_before_failure }
	 */
	private $failure = null;

	/**
	 * Fail the $nth query matching $pattern (1-based), once.
	 *
	 * @param string $pattern
	 * @param int    $nth
	 */
	public function fail_on( $pattern, $nth = 1 ) {
		$this->failure = [ $pattern, $nth ];
	}

	/**
	 * {@inheritdoc}
	 */
	public function query( $query ) {

		if ( $this->failure && preg_match( $this->failure[0], $query ) ) {
			$this->failure[1]--;
			if ( 0 === $this->failure[1] ) {
				$this->failure    = null;
				$this->flush();
				$this->last_query = $query;
				$this->last_error = 'Injected failure: server rejected the statement';
				return false;
			}
		}

		return parent::query( $query );

	}

}
