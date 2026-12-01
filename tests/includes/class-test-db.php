<?php
namespace JET_AI_Search\Tests;

/**
 * Database connections for tests. Each connection is a separate wpdb with its own prefix,
 * which stands in for a separate site and lets two connections race each other.
 */
class Test_DB {

	/**
	 * Whether a MySQL-protocol server answers at host:port.
	 *
	 * @param  string $host
	 * @param  string $user
	 * @param  string $password
	 * @return bool
	 */
	public static function reachable( $host, $user = 'root', $password = '' ) {
		mysqli_report( MYSQLI_REPORT_OFF );
		list( $h, $p ) = array_pad( explode( ':', $host ), 2, 3306 );
		$link = @mysqli_connect( $h, $user, $password, '', (int) $p );
		if ( ! $link ) {
			return false;
		}
		mysqli_close( $link );
		return true;
	}

	/**
	 * Open a new wpdb connection.
	 *
	 * @param  string      $prefix   Table prefix (the "site").
	 * @param  array|null  $server   { host, user, password, name }; defaults to the main test cluster.
	 * @param  string      $class    wpdb class to instantiate (for failure injection).
	 * @return \wpdb
	 */
	public static function connect( $prefix = 'wptests_', $server = null, $class = \wpdb::class ) {

		$server = $server ? $server : Test_Env::main();
		$db     = new $class( $server['user'], $server['password'], $server['name'], $server['host'] );

		$db->show_errors( false );
		$db->suppress_errors( true );
		// set_prefix() rejects characters outside [A-Za-z0-9_], so AC-20 assigns odd prefixes directly.
		if ( is_wp_error( $db->set_prefix( $prefix ) ) ) {
			$db->prefix = $prefix;
		}

		return $db;

	}

	/**
	 * Connect to an auxiliary server that has no WordPress install (probe targets).
	 *
	 * @param  string $host
	 * @param  string $user
	 * @param  string $password
	 * @return \wpdb
	 */
	public static function connect_server( $host, $user = 'root', $password = '' ) {

		mysqli_report( MYSQLI_REPORT_OFF );
		list( $h, $p ) = array_pad( explode( ':', $host ), 2, 3306 );
		$link = mysqli_connect( $h, $user, $password, '', (int) $p );
		mysqli_query( $link, 'CREATE DATABASE IF NOT EXISTS `jet_ai_search_probe_tests`' );
		mysqli_close( $link );

		return self::connect( 'wptests_', [
			'host'     => $host,
			'user'     => $user,
			'password' => $password,
			'name'     => 'jet_ai_search_probe_tests',
		] );

	}

	/**
	 * Give a test site its own empty options table, as every WordPress site has. Stock MySQL keeps
	 * its dimension record there (API-002). Dropped with the prefix's other tables.
	 *
	 * @param \wpdb $db Connection whose prefix names the site.
	 */
	public static function create_options_table( \wpdb $db ) {
		global $wpdb;
		$db->query( "CREATE TABLE IF NOT EXISTS `{$db->options}` LIKE `{$wpdb->options}`" );
	}

	/**
	 * Drop every table of a test prefix. Test fixtures only.
	 *
	 * @param \wpdb  $db
	 * @param string $prefix
	 */
	public static function drop_prefix_tables( \wpdb $db, $prefix ) {
		$tables = $db->get_col( $db->prepare( 'SHOW TABLES LIKE %s', $db->esc_like( $prefix ) . '%' ) );
		foreach ( (array) $tables as $table ) {
			$db->query( "DROP TABLE IF EXISTS `$table`" );
		}
	}

	/**
	 * Table names of a prefix, sorted.
	 *
	 * @param  \wpdb  $db
	 * @param  string $prefix
	 * @return string[]
	 */
	public static function tables( \wpdb $db, $prefix = '' ) {
		$tables = $db->get_col( $db->prepare( 'SHOW TABLES LIKE %s', $db->esc_like( $prefix ) . '%' ) );
		sort( $tables );
		return $tables;
	}

}
