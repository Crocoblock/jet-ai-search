<?php
/**
 * AC-32 and AC-34. Serve a populated public-mode WordPress fixture on loopback.
 *
 * Requires an installed disposable WordPress test database and a test checkout.
 * Run with "apache" or "nginx" and the respective test binary configured.
 */

require dirname( __DIR__, 2 ) . '/vendor/autoload.php';
require dirname( __DIR__ ) . '/includes/class-test-env.php';
require dirname( __DIR__ ) . '/includes/class-sqlite-fixture.php';
require dirname( __DIR__ ) . '/includes/class-sqlite-process.php';

use JET_AI_Search\Tests\Sqlite_Fixture;
use JET_AI_Search\Tests\Sqlite_Process;
use JET_AI_Search\Tests\Test_Env;
use PHPUnit\Framework\Assert as A;

/** @return int Reserve an available test port on loopback and return its number. */
function sqlite_http_port() {
	$socket = stream_socket_server( 'tcp://127.0.0.1:0' );
	A::assertIsResource( $socket );
	$address = stream_socket_get_name( $socket, false );
	fclose( $socket );
	return (int) substr( strrchr( $address, ':' ), 1 );
}

/** @return array HTTP status and body from a fresh anonymous client. */
function sqlite_http_get( string $url ) {
	$request = curl_init( $url );
	curl_setopt_array( $request, [ CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 1, CURLOPT_TIMEOUT => 5 ] );
	$body = curl_exec( $request );
	return [ curl_getinfo( $request, CURLINFO_HTTP_CODE ), $body ];
}

/** Run the fixture server in the foreground, execute checks, and terminate it. */
function sqlite_http_serve( array $command, string $log, int $port, callable $checks ) {
	$server = proc_open( $command, [ [ 'file', '/dev/null', 'r' ], [ 'file', $log, 'a' ], [ 'file', $log, 'a' ] ], $pipes );
	A::assertIsResource( $server );
	$url = 'http://127.0.0.1:' . $port;
	try {
		$status = 0;
		for ( $i = 0; $i < 40 && proc_get_status( $server )['running']; ++$i ) {
			[ $status ] = sqlite_http_get( $url . '/readme.html' );
			if ( 200 === $status ) {
				break;
			}
			usleep( 50000 );
		}
		A::assertSame( 200, $status, 'WordPress checkout did not respond: ' . file_get_contents( $log ) );
		$checks( $url );
	} finally {
		proc_terminate( $server );
		proc_close( $server );
	}
}

/** Require an access-denied response with neither SQLite nor protected fixture bytes. */
function sqlite_http_denied( string $url ) {
	[ $status, $body ] = sqlite_http_get( $url );
	A::assertSame( 403, $status, $url );
	A::assertIsString( $body );
	foreach ( [ 'SQLite format 3', 'Require all denied', 'Silence is golden.' ] as $text ) {
		A::assertStringNotContainsString( $text, $body );
	}
}

$mode = $argv[1] ?? '';
if ( ! in_array( $mode, [ 'apache', 'nginx' ], true ) ) {
	fwrite( STDERR, "Usage: php tests/bin/sqlite-http.php apache|nginx\n" );
	exit( 2 );
}

$root = Sqlite_Fixture::root();
$status = 0;
try {
	$fixture = Sqlite_Process::finish( Sqlite_Process::start( [ 'http', $root ] ) );
	$port = sqlite_http_port();
	$path = '/media/' . $fixture['folder'];
	$file = $path . '/' . $fixture['file'];
	$core = Test_Env::core_dir();
	$config = $root . '/server.conf';
	$log = $root . '/server.log';
	if ( 'apache' === $mode ) {
		$binary = getenv( 'JET_AI_SEARCH_TEST_APACHE_BIN' ) ?: '/usr/sbin/httpd';
		$modules = getenv( 'JET_AI_SEARCH_TEST_APACHE_MODULES' ) ?: '/usr/libexec/apache2';
		file_put_contents( $config, <<<CONFIG
ServerRoot "$root"
ServerName 127.0.0.1
Listen 127.0.0.1:$port
PidFile "$root/apache.pid"
ErrorLog "$log"
LoadModule mpm_event_module "$modules/mod_mpm_event.so"
LoadModule unixd_module "$modules/mod_unixd.so"
LoadModule authz_core_module "$modules/mod_authz_core.so"
LoadModule alias_module "$modules/mod_alias.so"
DocumentRoot "$core"
<Directory "$core">
  Require all granted
</Directory>
Alias /media/ "$root/uploads/"
<Directory "$root/uploads">
  AllowOverride All
  Require all granted
</Directory>
CONFIG
		);
		sqlite_http_serve( [ $binary, '-f', $config, '-DFOREGROUND' ], $log, $port, static function ( $url ) use ( $path, $file ) {
			sqlite_http_denied( $url . $file );
			sqlite_http_denied( $url . $path . '/' );
		} );
	} else {
		$binary = getenv( 'JET_AI_SEARCH_TEST_NGINX_BIN' ) ?: 'nginx';
		symlink( $root . '/uploads', $root . '/media' );
		$template = <<<CONFIG
daemon off;
master_process off;
pid "$root/nginx.pid";
error_log stderr;
events {}
http {
  access_log off;
  server {
    listen 127.0.0.1:$port;
    root "$core";
    location /media/ { root "$root"; }
    location ~* \.(sqlite|css|js)$ { root "$root"; }
    %s
  }
}
CONFIG;
		$command = [ $binary, '-p', $root . '/', '-c', $config ];
		file_put_contents( $config, sprintf( $template, '' ) );
		sqlite_http_serve( $command, $log, $port, static function ( $url ) use ( $file ) {
			[ $status, $body ] = sqlite_http_get( $url . $file );
			A::assertSame( 200, $status );
			A::assertStringStartsWith( 'SQLite format 3', $body );
		} );
		file_put_contents( $config, sprintf( $template, $fixture['rule'] ) );
		sqlite_http_serve( $command, $log, $port, static function ( $url ) use ( $path, $file ) {
			foreach ( [ $file, $path . '/', $path . '/.htaccess', $path . '/index.php' ] as $request ) {
				sqlite_http_denied( $url . $request );
			}
		} );
	}
	echo ucfirst( $mode ) . " public storage HTTP checks passed.\n";
} catch ( Throwable $failure ) {
	fwrite( STDERR, $failure . "\n" );
	$status = 1;
} finally {
	Sqlite_Fixture::remove( $root );
}
exit( $status );
