<?php
namespace JET_AI_Search\Tests;

/**
 * Reads the test environment and refuses targets that do not look disposable.
 *
 * All servers are configured through environment variables so the suite never
 * falls back to the site the plugin is installed in.
 */
class Test_Env {

	/** @return bool Whether WordPress is using the dedicated MariaDB acceptance database. */
	public static function is_mariadb_vector_run() {
		return '1' === getenv( 'JET_AI_SEARCH_TEST_MARIADB_VECTOR' );
	}

	/**
	 * Disposable database that hosts the WordPress test install. Defaults to MySQL 9.
	 *
	 * @return array { host, user, password, name }
	 */
	public static function main() {

		$env = [
			'host'     => self::get( 'JET_AI_SEARCH_TEST_DB_HOST', '127.0.0.1:13309' ),
			'user'     => self::get( 'JET_AI_SEARCH_TEST_DB_USER', 'root' ),
			'password' => self::get( 'JET_AI_SEARCH_TEST_DB_PASSWORD', '' ),
			'name'     => self::get( 'JET_AI_SEARCH_TEST_DB_NAME', 'jet_ai_search_tests' ),
		];

		// Isolation guard: the suite creates and drops tables, so only accept a dedicated test database.
		if ( ! preg_match( '/_tests$/', $env['name'] ) ) {
			fwrite( STDERR, "Refusing to run: JET_AI_SEARCH_TEST_DB_NAME must end with _tests.\n" );
			exit( 1 );
		}

		return $env;

	}

	/**
	 * Host of an auxiliary probe target, or null when it is not configured.
	 *
	 * @param  string $name MYSQL9, MYSQL8 or MARIADB.
	 * @return string host:port
	 */
	public static function probe_host( $name ) {

		$defaults = [
			'MYSQL9'  => '127.0.0.1:13309',
			'MYSQL8'  => '127.0.0.1:13307',
			'MARIADB' => '127.0.0.1:13308',
		];

		return self::get( 'JET_AI_SEARCH_TEST_' . $name . '_HOST', $defaults[ $name ] );

	}

	/**
	 * WordPress core checkout used only by the tests.
	 *
	 * @return string Path with a trailing slash.
	 */
	public static function core_dir() {
		return rtrim( self::get( 'WP_CORE_DIR', getenv( 'HOME' ) . '/wp-tests-jet-ai-search/wordpress' ), '/' ) . '/';
	}

	/**
	 * WordPress core PHPUnit library (wordpress-develop tests/phpunit).
	 *
	 * @return string
	 */
	public static function tests_dir() {
		return rtrim( self::get( 'WP_TESTS_DIR', getenv( 'HOME' ) . '/wp-tests-jet-ai-search/develop/tests/phpunit' ), '/' );
	}

	/**
	 * @param  string $key
	 * @param  string $default
	 * @return string
	 */
	private static function get( $key, $default ) {
		$value = getenv( $key );
		return ( false === $value || '' === $value ) ? $default : $value;
	}

}
