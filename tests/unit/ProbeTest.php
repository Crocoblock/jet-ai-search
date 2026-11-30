<?php
namespace JET_AI_Search\Tests\Unit;

use JET_AI_Search\Tests\Fake_Error;
use JET_AI_Search\Tests\Fake_Wpdb;
use JET_AI_Search\Tests\Mysql_Test_Case;
use JET_AI_Search\Vector_Index\Adapters\Mysql_Vector\Adapter;
use JET_AI_Search\Vector_Index\Registry;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Probe rows that need scripted server answers: AC-03 rows 3 to 6; AC-20 prefix; AC-21.
 */
class ProbeTest extends TestCase {

	protected function tear_down() {
		delete_option( Registry::ACTIVE_OPTION );
		parent::tear_down();
	}

	/**
	 * A capable MySQL 9.7 with full grants, no generation yet.
	 *
	 * @param  string $prefix
	 * @return Fake_Wpdb
	 */
	public static function capable( $prefix = 'wptests_' ) {
		$db = new Fake_Wpdb( $prefix );
		$db->on( '/.*/', [] )
			->on( '/VERSION\(\)/', [ [ 'v' => '9.7.4' ] ] )
			->on( '/VECTOR_DIM/', [ [ 'd' => '1536' ] ] )
			->on( '/SHOW GRANTS/', [ [ 'g' => "GRANT ALL PRIVILEGES ON *.* TO 'wp'@'%'" ] ] );
		return $db;
	}

	/**
	 * Assert unsupported with a safe reason containing every needle, and no writes.
	 *
	 * @param Fake_Wpdb $db
	 * @param string[]  $needles Case-insensitive.
	 */
	private function assertUnsupported( Fake_Wpdb $db, array $needles ) {

		$result = ( new Adapter( $db ) )->safe_probe();

		$this->assertFalse( $result['supported'] );
		foreach ( $needles as $needle ) {
			$this->assertStringContainsStringIgnoringCase( $needle, $result['reason'] );
		}
		Mysql_Test_Case::assertSafeMessage( $result['reason'], [ 'raw-server-error' ] );
		$this->assertSame( [], $db->queries_matching( '/^\s*(CREATE|ALTER|DROP|TRUNCATE|INSERT|UPDATE|DELETE|SET|COMPACT|BEGIN|START)\b/i' ), 'Probe must not write' );

	}

	public function test_capable_fake_is_supported() {
		$result = ( new Adapter( self::capable() ) )->safe_probe();
		$this->assertSame( [ 'supported' => true, 'reason' => '' ], $result );
	}

	public function test_row3_missing_vector_support() {
		$db = self::capable()->on( '/VECTOR_DIM/', new Fake_Error( 'raw-server-error: FUNCTION STRING_TO_VECTOR does not exist' ) );
		$this->assertUnsupported( $db, [ 'vector' ] );
	}

	public function test_row3_short_vectors_only() {
		$db = self::capable()->on( '/VECTOR_DIM/', [ [ 'd' => '0' ] ] );
		$this->assertUnsupported( $db, [ 'vector' ] );
	}

	public function test_row4_unreadable_grants() {
		$db = self::capable()->on( '/SHOW GRANTS/', new Fake_Error( 'raw-server-error: denied' ) );
		$this->assertUnsupported( $db, [ 'privileges could not be verified' ] );
	}

	public function test_row4_empty_grants() {
		$db = self::capable()->on( '/SHOW GRANTS/', [] );
		$this->assertUnsupported( $db, [ 'privileges could not be verified' ] );
	}

	public function test_row5_names_each_missing_privilege() {
		$db = self::capable()->on( '/SHOW GRANTS/', [
			[ 'g' => 'GRANT USAGE ON *.* TO `wp`@`%`' ],
			[ 'g' => 'GRANT SELECT, INSERT, DELETE ON `jet_ai_search_tests`.* TO `wp`@`%`' ],
		] );
		$this->assertUnsupported( $db, [ 'UPDATE', 'CREATE' ] );
	}

	public function test_row5_wildcard_database_grant_counts() {
		$db = self::capable()->on( '/SHOW GRANTS/', [
			[ 'g' => 'GRANT SELECT, INSERT, UPDATE, DELETE, CREATE ON `jet\\_ai\\_search\\_%`.* TO `wp`@`%`' ],
		] );
		$this->assertTrue( ( new Adapter( $db ) )->safe_probe()['supported'] );
	}

	public function test_row5_grants_on_another_database_do_not_count() {
		$db = self::capable()->on( '/SHOW GRANTS/', [
			[ 'g' => 'GRANT ALL PRIVILEGES ON `other_db`.* TO `wp`@`%`' ],
		] );
		$this->assertUnsupported( $db, [ 'SELECT', 'CREATE' ] );
	}

	public function test_row6_prefix_too_long() {
		// 49 + strlen( 'jet_ai_vec_g' ) + 10 reserved digits = 71 characters, over the 64 limit.
		$db = self::capable( str_repeat( 'p', 48 ) . '_' );
		$this->assertUnsupported( $db, [ 'prefix', 'too long' ] );
	}

	public function test_ac20_prefix_with_unsafe_characters_is_never_used_in_sql() {

		$prefix = 'wp-x`;_';
		$db     = self::capable( $prefix );

		$this->assertUnsupported( $db, [ 'prefix' ] );
		$this->assertSame( [], $db->queries_matching( '/' . preg_quote( 'wp-x', '/' ) . '/' ), 'No SQL may use the unsafe prefix' );

	}

	public function test_row7_checked_only_when_active() {

		// No metadata table at all: fine while mysql_scan is active (fresh site)...
		$db = self::capable();
		$this->assertTrue( ( new Adapter( $db ) )->safe_probe()['supported'] );

		// ...but reported when mysql_vector is active.
		update_option( Registry::ACTIVE_OPTION, 'mysql_vector' );
		$this->assertUnsupported( self::capable(), [ 'index' ] );

	}

}
