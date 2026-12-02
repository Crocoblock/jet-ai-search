<?php
namespace JET_AI_Search\Tests\Integration;

use JET_AI_Search\Open_AI;
use JET_AI_Search\Plugin;
use JET_AI_Search\Secret_Box;
use JET_AI_Search\Settings;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * API-001: the OpenAI API key is sealed in the settings option and only plaintext in memory.
 */
class ApiKeyEncryptionTest extends TestCase {

	const KEY = 'sk-test-0123456789abcdefghijklmnopqrstuvwxyz';

	/** @var array|false Original settings option. */
	private $saved_settings;

	/** @var array Original plugin services. */
	private $services;

	protected function set_up() {
		parent::set_up();
		$plugin               = Plugin::instance();
		$this->saved_settings = get_option( Settings::OPTION );
		$this->services       = [ $plugin->settings, $plugin->data ];
		$plugin->settings     = new Settings();
	}

	protected function tear_down() {
		$plugin = Plugin::instance();
		if ( false === $this->saved_settings ) {
			delete_option( Settings::OPTION );
		} else {
			update_option( Settings::OPTION, $this->saved_settings, false );
		}
		[ $plugin->settings, $plugin->data ] = $this->services;
		parent::tear_down();
	}

	/** @return string The api_key value as written to the database. */
	private function stored_key() {
		global $wpdb;
		$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", Settings::OPTION ) );
		$value = maybe_unserialize( $raw );
		return is_array( $value ) && isset( $value['api_key'] ) ? $value['api_key'] : null;
	}

	public function test_round_trip_seals_and_opens() {
		$sealed = Secret_Box::encrypt( self::KEY );
		$this->assertIsString( $sealed );
		$this->assertStringStartsWith( Secret_Box::PREFIX, $sealed );
		$this->assertStringNotContainsString( self::KEY, $sealed );
		$this->assertSame( self::KEY, Secret_Box::decrypt( $sealed ) );
		$this->assertNotSame( $sealed, Secret_Box::encrypt( self::KEY ), 'Each seal uses a fresh nonce.' );
	}

	public function test_empty_key_is_stored_empty() {
		$this->assertSame( '', Secret_Box::encrypt( '' ) );
		$this->assertSame( '', Secret_Box::decrypt( '' ) );
	}

	public function test_plaintext_tampered_and_malformed_values_open_to_empty() {
		$sealed = Secret_Box::encrypt( self::KEY );
		$raw    = base64_decode( substr( $sealed, strlen( Secret_Box::PREFIX ) ) );
		$raw[ strlen( $raw ) - 1 ] = chr( ord( $raw[ strlen( $raw ) - 1 ] ) ^ 1 );

		$this->assertSame( '', Secret_Box::decrypt( self::KEY ), 'Unsealed plaintext is not accepted.' );
		$this->assertSame( '', Secret_Box::decrypt( Secret_Box::PREFIX . base64_encode( $raw ) ) );
		$this->assertSame( '', Secret_Box::decrypt( Secret_Box::PREFIX . '%%%' ) );
		$this->assertSame( '', Secret_Box::decrypt( Secret_Box::PREFIX . base64_encode( 'short' ) ) );
		$this->assertSame( '', Secret_Box::decrypt( [ 'not', 'a', 'string' ] ) );
	}

	public function test_key_depends_on_nonce_salt() {
		$sealed = Secret_Box::encrypt( self::KEY );
		$salt   = static function ( $value, $scheme ) {
			return 'nonce' === $scheme ? 'a different nonce salt' : $value;
		};
		add_filter( 'salt', $salt, 10, 2 );
		try {
			$this->assertSame( '', Secret_Box::decrypt( $sealed ) );
		} finally {
			remove_filter( 'salt', $salt, 10 );
		}
		$this->assertSame( self::KEY, Secret_Box::decrypt( $sealed ) );
	}

	public function test_settings_save_writes_only_ciphertext() {
		$result = Plugin::instance()->settings->update_settings( [ 'api_key' => '  ' . self::KEY . "\n", 'mode' => 'all' ] );
		$this->assertTrue( $result );

		$stored = $this->stored_key();
		$this->assertStringStartsWith( Secret_Box::PREFIX, $stored );
		$this->assertStringNotContainsString( self::KEY, (string) get_option( Settings::OPTION )['api_key'] );

		// Same request and a fresh request both read the trimmed plaintext.
		$this->assertSame( self::KEY, Plugin::instance()->settings->get( 'api_key' ) );
		$fresh = new Settings();
		$this->assertSame( self::KEY, $fresh->get( 'api_key' ) );
		$this->assertSame( self::KEY, $fresh->get()['api_key'] );
	}

	public function test_saving_an_empty_key_clears_it() {
		Plugin::instance()->settings->update_settings( [ 'api_key' => self::KEY ] );
		Plugin::instance()->settings->update_settings( [ 'api_key' => '' ] );
		$this->assertSame( '', $this->stored_key() );
		$this->assertSame( '', ( new Settings() )->get( 'api_key' ) );
	}

	public function test_unsealed_stored_key_is_ignored() {
		update_option( Settings::OPTION, [ 'api_key' => self::KEY, 'mode' => 'all' ], false );
		$this->assertSame( '', ( new Settings() )->get( 'api_key' ) );
	}

	public function test_provider_requests_carry_the_decrypted_key() {
		Plugin::instance()->settings->update_settings( [ 'api_key' => self::KEY ] );
		Plugin::instance()->settings = new Settings();

		$open_ai = new Open_AI( Plugin::instance()->settings->get( 'api_key' ) );
		$method  = new \ReflectionMethod( $open_ai, 'prepare_body' );
		$method->setAccessible( true );

		$this->assertSame( 'Bearer ' . self::KEY, $method->invoke( $open_ai )['headers']['Authorization'] );
	}

}
