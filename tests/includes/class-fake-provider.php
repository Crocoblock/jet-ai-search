<?php
namespace JET_AI_Search\Tests;

use PHPUnit\Framework\Assert as A;

/**
 * Loopback fake of the OpenAI embeddings endpoint for API-002.
 *
 * Starts `php -S` with tests/bin/fake-embeddings.php and redirects every WP_Http_Curl request
 * for api.openai.com to it through the `http_api_curl` action, so the plugin's real transport,
 * request body and response handling run without leaving the machine.
 */
class Fake_Provider {

	/** @var string Directory holding requests.jsonl and provider.json. */
	private $dir;

	/** @var resource|null Server process. */
	private $process;

	/** @var int Loopback port. */
	private $port;

	/**
	 * Start the server and hook the redirect.
	 *
	 * @param string $dir Fixture directory owned by the scenario.
	 */
	public function __construct( $dir ) {
		$this->dir = $dir;
		if ( ! is_dir( $dir ) ) {
			mkdir( $dir, 0700, true );
		}
		touch( $dir . '/requests.jsonl' );

		$socket = stream_socket_server( 'tcp://127.0.0.1:0' );
		$this->port = (int) substr( strrchr( stream_socket_get_name( $socket, false ), ':' ), 1 );
		fclose( $socket );

		$this->process = proc_open(
			[ PHP_BINARY, '-S', '127.0.0.1:' . $this->port, dirname( __DIR__ ) . '/bin/fake-embeddings.php' ],
			[ [ 'pipe', 'r' ], [ 'file', $dir . '/server.log', 'a' ], [ 'file', $dir . '/server.log', 'a' ] ],
			$pipes,
			$dir,
			array_merge( getenv(), [ 'JET_AI_SEARCH_FAKE_DIR' => $dir ] )
		);
		A::assertIsResource( $this->process );

		for ( $i = 0; $i < 100; $i++ ) {
			$probe = @fsockopen( '127.0.0.1', $this->port, $errno, $errstr, 0.1 );
			if ( $probe ) {
				fclose( $probe );
				break;
			}
			usleep( 50000 );
		}

		$port = $this->port;
		add_action( 'http_api_curl', static function ( $handle, $args, $url ) use ( $port ) {
			if ( false !== strpos( (string) $url, 'api.openai.com' ) ) {
				curl_setopt( $handle, CURLOPT_URL, 'http://127.0.0.1:' . $port . '/' );
			}
		}, 10, 3 );
	}

	/** Stop the server. */
	public function stop() {
		if ( $this->process ) {
			proc_terminate( $this->process );
			proc_close( $this->process );
			$this->process = null;
		}
	}

	/**
	 * Script the next answers.
	 *
	 * @param array $script { length?: int, fail_on?: int } See fake-embeddings.php.
	 */
	public function script( array $script ) {
		if ( empty( $script ) ) {
			@unlink( $this->dir . '/provider.json' );
			return;
		}
		file_put_contents( $this->dir . '/provider.json', json_encode( $script ) );
	}

	/**
	 * Decoded request bodies in arrival order.
	 *
	 * @return array[]
	 */
	public function requests() {
		clearstatcache();
		$lines = file( $this->dir . '/requests.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );
		return array_map( static function ( $line ) {
			return json_decode( $line, true );
		}, $lines ? $lines : [] );
	}

	/** @return int Number of requests received so far. */
	public function count() {
		return count( $this->requests() );
	}

	/** @return array|null The latest request body. */
	public function last() {
		$requests = $this->requests();
		return $requests ? end( $requests ) : null;
	}

	/**
	 * The vector the fake returns for a text, for fixtures written without a request.
	 *
	 * @param string $text
	 * @param int    $length
	 * @return float[]
	 */
	public static function vector( $text, $length ) {
		require_once __DIR__ . '/fake-vector.php';
		return jet_ai_search_fake_vector( $text, $length );
	}

}
