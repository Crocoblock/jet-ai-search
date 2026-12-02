<?php
namespace JET_AI_Search;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Loads and saves the site's AI search settings and owns their defaults.
 *
 * `embedding_dimension` (API-002) has no static default: a site without saved settings resolves to
 * Data::DEFAULT_EMBEDDING_DIMENSION, a saved option without the key to the legacy 1536. It is always
 * read through Data::get_embedding_dimension().
 *
 * `api_key` is stored sealed with Secret_Box (API-001) and only ever held in plaintext in memory:
 * update_settings() encrypts it before writing, get() decrypts it after reading.
 */
class Settings {

	/**
	 * Option holding the settings; equal to Plugin::slug(). Readers that must not boot the plugin
	 * (Data::get_embedding_dimension()) use it directly.
	 */
	const OPTION = 'jet-ai-search';

	const DEFAULT_STRICTNESS = 0.7;
	const DEFAULT_LIMIT = 10;

	private $settings = [];

	/**
	 * Decrypted API key for the loaded settings; null until first read.
	 *
	 * @var string|null
	 */
	private $api_key = null;

	private $defaults = [
		'api_key'    => '',
		'mode'       => 'all',
		'strictness' => self::DEFAULT_STRICTNESS,
		'limit'      => self::DEFAULT_LIMIT,
		'auto_fetch' => [],
	];

	public function get( $setting = '' ) {

		if ( empty( $this->settings ) ) {
			$this->settings = get_option( Plugin::instance()->slug(), $this->defaults );
		}

		$all_settings = array_merge( $this->defaults, $this->settings );

		if ( null === $this->api_key ) {
			$api_key = Secret_Box::decrypt( $all_settings['api_key'] );

			// Before pluggable.php no key can be derived: answer '' without caching it.
			if ( ! function_exists( 'wp_salt' ) ) {
				$all_settings['api_key'] = $api_key;
			} else {
				$this->api_key = $api_key;
			}
		}

		if ( null !== $this->api_key ) {
			$all_settings['api_key'] = $this->api_key;
		}

		$all_settings['embedding_dimension'] = Data::get_embedding_dimension();

		if ( $setting ) {
			return isset( $all_settings[ $setting ] ) ? $all_settings[ $setting ] : false;
		} else {
			return $all_settings;
		}

	}

	/**
	 * Admin request: save the settings form. Answers with the refreshed embedding snapshot (API-002).
	 *
	 * @param array      $request    Request with `settings`.
	 * @param Dispatcher $dispatcher
	 */
	public function dispatch_update( $request, $dispatcher ) {
		
		if ( ! $dispatcher->verify_nonce( $request ) ) {
			wp_send_json_error( 'Link is expired. Reload page and try again' );
		}

		if ( ! current_user_can( 'manage_options' ) || empty( $request['settings'] ) || ! is_array( $request['settings'] ) ) {
			wp_send_json_error( 'Access denied' );
		}

		$saved = $this->update_settings( $request['settings'] );

		if ( is_wp_error( $saved ) ) {
			wp_send_json_error( $saved->get_error_message() );
		}

		wp_send_json_success( [ 'embedding' => Plugin::instance()->data->get_embedding_snapshot() ] );

	}

	/**
	 * Validate and store the settings. Omitted keys take their defaults, except `embedding_dimension`,
	 * which keeps the currently resolved value (so a legacy site's first save stores 1536).
	 *
	 * Saving a new dimension only stores it: stored vectors, tables and external services are untouched.
	 * The plaintext `api_key` is trimmed and sealed with Secret_Box before it is written.
	 *
	 * @param  array $settings Submitted settings.
	 * @return true|\WP_Error Error, with nothing saved, for an invalid dimension, a dimension change
	 *                        while a backend switch or re-index is pending, or an API key that cannot
	 *                        be encrypted.
	 */
	public function update_settings( $settings = [] ) {
		
		$prepared  = [];
		$submitted = array_key_exists( 'embedding_dimension', (array) $settings );
		$dimension = $submitted ? Data::parse_dimension( $settings['embedding_dimension'] ) : null;

		if ( $submitted && null === $dimension ) {
			return new \WP_Error( 'jet_ai_search_invalid_dimension', __( 'Choose an embedding dimension of 256, 512, 768, 1024 or 1536.', 'jet-ai-search' ) );
		}

		foreach ( $this->defaults as $key => $default ) {
			$prepared[ $key ] = isset( $settings[ $key ] ) ? $settings[ $key ] : $default;
		}

		$api_key             = is_scalar( $prepared['api_key'] ) ? trim( (string) $prepared['api_key'] ) : '';
		$prepared['api_key'] = Secret_Box::encrypt( $api_key );

		if ( is_wp_error( $prepared['api_key'] ) ) {
			return $prepared['api_key'];
		}

		// Checking for a pending job and saving share the lock that starting a job takes, so a job can
		// never record a dimension this save is about to replace.
		$saved = Vector_Index\Switch_Job::with_dimension_lock( function () use ( $prepared, $dimension ) {

			$current = Data::get_embedding_dimension( true );

			if ( null !== $dimension && $dimension !== $current && null !== Plugin::instance()->vector_index->switch_job()->get_state() ) {
				return new \WP_Error( 'jet_ai_search_dimension_locked', __( 'Wait for the current index switch or re-index to finish before changing the embedding dimension.', 'jet-ai-search' ) );
			}

			$prepared['embedding_dimension'] = null === $dimension ? $current : $dimension;

			update_option( Plugin::instance()->slug(), $prepared, false );

			return $prepared;

		} );

		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		$this->settings = $saved;
		$this->api_key  = $api_key;

		return true;

	}

}
