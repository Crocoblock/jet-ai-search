<?php
namespace JET_AI_Search\Tests\Integration;

require_once __DIR__ . '/SqliteBucketsTest.php';

/**
 * WordPress retrieval and fallback coverage using disposable site data.
 *
 * @group search-005
 */
class SqliteBucketsSearchWordPressTest extends SqliteBucketsTest {

	/** @return array Named SEARCH-005 WordPress scenarios. */
	public static function scenarios(): array {
		return [
			'AC-02 stock control' => [ 'search-exact-control' ],
			'AC-22 site isolation' => [ 'search-isolation' ],
			'AC-23 staging' => [ 'search-staging' ],
			'AC-24 caller transaction' => [ 'search-transaction' ],
			'AC-25 WordPress search' => [ 'search-wordpress' ],
		];
	}

	/**
	 * Run the acceptance scenario in an isolated WordPress request.
	 *
	 * @dataProvider scenarios
	 * @param string $scenario Worker scenario name.
	 */
	public function test_storage_contract( string $scenario ): void {
		if ( 'search-isolation' === $scenario && ! is_multisite() ) {
			self::markTestSkipped( 'Run SEARCH-005 with WP_MULTISITE=1 to check two actual sites.' );
		}
		self::run_scenario( $scenario );
	}
}
