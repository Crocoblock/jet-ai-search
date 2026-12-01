<?php
/**
 * Load plugin classes with scripted WordPress services and no database server.
 */

require dirname( __DIR__, 2 ) . '/vendor/autoload.php';
require dirname( __DIR__ ) . '/includes/class-vectors.php';

define( 'WPINC', 'wp-includes' );
define( 'ABSPATH', __DIR__ . '/' );
define( 'WP_CONTENT_DIR', __DIR__ );
define( 'JET_AI_SEARCH_PATH', dirname( __DIR__, 2 ) . '/' );

require JET_AI_SEARCH_PATH . 'includes/autoloader.php';
JET_AI_Search\Autoloader::run();

/** WordPress error data used by the standalone adapter tests. */
class WP_Error {
	/** @var string Error code. */
	private $code;
	/** @var string Display message. */
	private $message;
	/** @var array Diagnostic data. */
	private $data;

	/** Store the operation error code, safe message and private diagnostic data. */
	public function __construct( $code, $message, $data = [] ) {
		$this->code = $code;
		$this->message = $message;
		$this->data = $data;
	}

	/** @return string Operation error code. */
	public function get_error_code() {
		return $this->code;
	}

	/** @return string Display message. */
	public function get_error_message() {
		return $this->message;
	}

	/** @return array Private diagnostic data. */
	public function get_error_data() {
		return $this->data;
	}
}

/** @return bool Whether the result is a WordPress error. */
function is_wp_error( $value ) {
	return $value instanceof WP_Error;
}

/** @return string The original fixture string. */
function __( $message, $domain = '' ) {
	return $message;
}

/** @return mixed Scripted option value or its supplied default. */
function get_option( $key, $default = false ) {
	// Suites written before API-002 run at D = 1536, as in tests/bootstrap.php.
	if ( 'jet-ai-search' === $key && ! array_key_exists( $key, $GLOBALS['sqlite_fixture_options'] ) ) {
		return [ 'embedding_dimension' => 1536 ];
	}
	return $GLOBALS['sqlite_fixture_options'][ $key ] ?? $default;
}

/** @return bool Whether a new option was added. */
function add_option( $key, $value, $deprecated = '', $autoload = null ) {
	if ( array_key_exists( $key, $GLOBALS['sqlite_fixture_options'] ) ) {
		return false;
	}
	return update_option( $key, $value, $autoload );
}

/** Save a scripted option unless the fixture rejects the requested change. */
function update_option( $key, $value, $autoload = null ) {
	$filter = $GLOBALS['sqlite_fixture_option_filter'] ?? null;
	if ( $filter && ! $filter( $key, $value ) ) {
		return false;
	}
	$GLOBALS['sqlite_fixture_options'][ $key ] = $value;
	return true;
}

/** @return array Scripted uploads location. */
function wp_upload_dir( $time = null, $create_dir = true ) {
	if ( $create_dir ) {
		throw new LogicException( 'The fixture only permits read-only uploads lookup.' );
	}
	return $GLOBALS['sqlite_fixture_uploads'];
}

/** @return bool Whether the supplied fixture path is absolute. */
function path_is_absolute( $path ) {
	return str_starts_with( $path, '/' );
}

/** @return string Normalized path for the standalone Unix fixture. */
function wp_normalize_path( $path ) {
	return str_replace( '\\', '/', $path );
}

/** @return mixed Parsed URL component. */
function wp_parse_url( $url, $component = -1 ) {
	return parse_url( $url, $component );
}

/** @return int Absolute integer value. */
function absint( $value ) {
	return abs( (int) $value );
}

/** @return int The standalone fixture's site ID. */
function get_current_blog_id() {
	return 1;
}

/** Grants the adapter's site record lock in the single-process fixture. */
$GLOBALS['wpdb'] = new class {
	/** @var string Options table that names the site's lock. */
	public $options = 'wp_options';

	/** @return string The query with its arguments for inspection. */
	public function prepare( $query, ...$args ) {
		return $query;
	}

	/** @return string GET_LOCK always succeeds without a second process. */
	public function get_var( $query ) {
		return '1';
	}

	/** @return int Affected rows. */
	public function query( $query ) {
		return 0;
	}
};

require dirname( __DIR__ ) . '/includes/class-sqlite-fixture.php';
require dirname( __DIR__ ) . '/includes/class-tracing-sqlite-pdo.php';
require dirname( __DIR__ ) . '/includes/class-sqlite-process.php';
require dirname( __DIR__ ) . '/includes/class-sqlite-search-fixtures.php';
