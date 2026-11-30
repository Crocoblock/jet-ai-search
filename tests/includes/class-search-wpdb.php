<?php
namespace JET_AI_Search\Tests;

/**
 * Real disposable connection with query observation and optional native-score substitution.
 */
class Search_Wpdb extends Failing_Wpdb {

	/**
	 * @var string[] Retrieval and transaction statements, in order.
	 */
	public $statements = [];

	/**
	 * @var array[] Composite keys returned by each fragment page.
	 */
	public $pages = [];

	/**
	 * @var callable|null One-shot observer invoked after the first fragment page is fetched.
	 */
	public $after_first_page;

	/**
	 * @var array|null Scores keyed by post ID and ordinal. Null executes the actual statement.
	 */
	public $native_scores;

	/**
	 * Observe ranking SQL and fragment pages. Replace only DISTANCE on Community.
	 *
	 * @param string $query Prepared SQL.
	 * @return int|bool Statement result.
	 */
	public function query( $query ) {
		$this->statements[] = $query;

		if ( null !== $this->native_scores && preg_match( '/FROM\s+`[^\x60]+jet_ai_vec_g\d+`/i', $query ) ) {
			$query = preg_replace_callback(
				"/DISTANCE\(\s*(\w+)\.embedding\s*,\s*STRING_TO_VECTOR\([^()]+\)\s*,\s*'EUCLIDEAN'\s*\)/i",
				function ( $matches ) {
					$alias = $matches[1];
					$cases = [];
					foreach ( $this->native_scores as $id => $ordinals ) {
						foreach ( $ordinals as $ordinal => $distance ) {
							$cases[] = $this->prepare( "WHEN $alias.post_id = %d AND $alias.ordinal = %d THEN CAST(%s AS DOUBLE)", $id, $ordinal, (string) $distance );
						}
					}
					return $cases ? '(CASE ' . implode( ' ', $cases ) . ' ELSE NULL END)' : 'NULL';
				},
				$query
			);
		}

		$result = parent::query( $query );
		if ( preg_match( '/^\s*SELECT\b.*\bHEX\(embedding\)/is', (string) $query ) ) {
			$this->pages[] = array_map( static function ( $row ) {
				return [ (int) $row->post_id, (int) $row->ordinal ];
			}, $result ? $this->last_result : [] );
			if ( $this->after_first_page ) {
				$observer = $this->after_first_page;
				$this->after_first_page = null;
				$observer();
			}
		}
		return $result;
	}

}
