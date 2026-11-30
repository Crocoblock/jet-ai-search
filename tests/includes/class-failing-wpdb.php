<?php
namespace JET_AI_Search\Tests;

/**
 * Real wpdb connection that rejects selected queries once, for injected storage failures.
 */
class Failing_Wpdb extends \wpdb {

	/**
	 * @var array[] Pairs of SQL pattern and remaining matches before failure.
	 */
	private $failures = [];

	/**
	 * Fail the $nth query matching $pattern (1-based), once.
	 *
	 * @param string $pattern
	 * @param int    $nth
	 */
	public function fail_on( $pattern, $nth = 1 ) {
		$this->failures = [ [ $pattern, $nth ] ];
	}

	/**
	 * Also fail the specified statement once, retaining previously scheduled failures.
	 *
	 * @param string $pattern Regex matched against prepared SQL.
	 */
	public function also_fail_on( $pattern ) {
		$this->failures[] = [ $pattern, 1 ];
	}

	/**
	 * {@inheritdoc}
	 */
	public function query( $query ) {

		// Only the first scheduled failure that matches counts this statement.
		foreach ( $this->failures as $key => $failure ) {
			if ( ! preg_match( $failure[0], $query ) ) {
				continue;
			}
			if ( 0 === --$this->failures[ $key ][1] ) {
				unset( $this->failures[ $key ] );
				$this->flush();
				$this->last_query = $query;
				$this->last_error = 'Injected failure: server rejected the statement';
				return false;
			}
			break;
		}

		return parent::query( $query );

	}

}
