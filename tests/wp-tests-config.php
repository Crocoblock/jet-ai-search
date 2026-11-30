<?php
/**
 * WordPress test library configuration for the Jet AI Search suite.
 *
 * Every value comes from JET_AI_SEARCH_TEST_* environment variables (see tests/README.md).
 * The defaults point at the disposable TiDB playground, never at a real site.
 */

require_once __DIR__ . '/includes/class-test-env.php';

$jet_ai_search_env = \JET_AI_Search\Tests\Test_Env::main();

define( 'ABSPATH', \JET_AI_Search\Tests\Test_Env::core_dir() );
define( 'DB_NAME', $jet_ai_search_env['name'] );
define( 'DB_USER', $jet_ai_search_env['user'] );
define( 'DB_PASSWORD', $jet_ai_search_env['password'] );
define( 'DB_HOST', $jet_ai_search_env['host'] );
define( 'DB_CHARSET', 'utf8mb4' );
// TiDB does not support WordPress's default utf8mb4_unicode_520_ci (wpdb upgrades unicode_ci to it).
define( 'DB_COLLATE', 'utf8mb4_general_ci' );

$table_prefix = 'wptests_';

define( 'WP_TESTS_DOMAIN', 'example.org' );
define( 'WP_TESTS_EMAIL', 'admin@example.org' );
define( 'WP_TESTS_TITLE', 'Jet AI Search Tests' );
define( 'WP_PHP_BINARY', PHP_BINARY );
define( 'WPLANG', '' );
define( 'WP_DEBUG', true );
