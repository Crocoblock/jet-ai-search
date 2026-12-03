<?php
/**
 * Load the WordPress test library and plugin against the selected disposable database.
 */

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/includes/class-test-env.php';

use JET_AI_Search\Tests\Test_Env;

$jet_ai_search_db = Test_Env::main();

// Create the dedicated test database before the WordPress installer connects to it.
mysqli_report( MYSQLI_REPORT_OFF );
list( $jet_ai_search_host, $jet_ai_search_port ) = array_pad( explode( ':', $jet_ai_search_db['host'] ), 2, 3306 );
$jet_ai_search_link = @mysqli_connect( $jet_ai_search_host, $jet_ai_search_db['user'], $jet_ai_search_db['password'], '', (int) $jet_ai_search_port );

if ( ! $jet_ai_search_link ) {
	fwrite( STDERR, "Cannot reach the disposable test database at {$jet_ai_search_db['host']}. Start the corresponding server with tests/bin/test-servers.sh.\n" );
	exit( 1 );
}

mysqli_query( $jet_ai_search_link, 'CREATE DATABASE IF NOT EXISTS `' . $jet_ai_search_db['name'] . '`' );
mysqli_close( $jet_ai_search_link );

define( 'WP_TESTS_CONFIG_FILE_PATH', __DIR__ . '/wp-tests-config.php' );
define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', dirname( __DIR__ ) . '/vendor/yoast/phpunit-polyfills' );

require Test_Env::tests_dir() . '/includes/functions.php';

$jet_ai_search_wc_plugin = getenv( 'JET_AI_SEARCH_TEST_WC_PLUGIN' );
if ( $jet_ai_search_wc_plugin ) {
	define( 'WP_HTTP_BLOCK_EXTERNAL', true );
	tests_add_filter( 'muplugins_loaded', static function () use ( $jet_ai_search_wc_plugin ) {
		require $jet_ai_search_wc_plugin;
	}, 5 );
	tests_add_filter( 'plugins_loaded', static function () {
		WC_Install::create_tables();
	}, 20 );
}

tests_add_filter( 'muplugins_loaded', function () {
	require dirname( __DIR__ ) . '/jet-ai-search.php';
} );

// Suites written before API-002 run at D = 1536 ("Changes to existing specs"): a site without saved
// settings resolves to 1536 here instead of the 512 default. API-002 scenarios remove this filter.
tests_add_filter( 'default_option_jet-ai-search', function () {
	return [ 'embedding_dimension' => 1536 ];
} );

// Search scenarios count embedding requests per query and some run in fresh worker requests against
// the same database, so cached query embeddings (SEARCH-001) would leak between them. Only the
// cache's own tests (QueryEmbeddingCacheTest) turn the persistent layer back on.
tests_add_filter( 'jet-ai-search/query-embedding-cache-ttl', '__return_zero' );

require Test_Env::tests_dir() . '/includes/bootstrap.php';

require __DIR__ . '/includes/class-test-db.php';
require __DIR__ . '/includes/class-vectors.php';
require __DIR__ . '/includes/class-fake-wpdb.php';
require __DIR__ . '/includes/class-failing-wpdb.php';
require __DIR__ . '/includes/class-search-wpdb.php';
require __DIR__ . '/includes/class-mariadb-search-wpdb.php';
require __DIR__ . '/includes/class-search-fixtures.php';
require __DIR__ . '/includes/class-mysql-test-case.php';
require __DIR__ . '/includes/class-mariadb-vector-test-case.php';
