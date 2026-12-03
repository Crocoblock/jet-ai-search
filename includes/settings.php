<?php
namespace JET_AI_Search;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Loads and saves the site's core and registered extension settings.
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
	 * Return registered select fields with their saved choices or registered defaults.
	 *
	 * @return array Registered sections keyed by ID, each with a title and keyed fields.
	 */
	public function get_extension_sections() {
		/**
		 * Registers select fields for the AI Search settings form.
		 *
		 * @param array $sections Sections keyed by integration ID. Each section has a title and
		 *                        keyed fields with a label, default and a value-to-label choices map.
		 */
		$registered = apply_filters( 'jet-ai-search/settings-sections', [] );
		$stored     = get_option( self::OPTION, [] );
		$sections   = [];
		foreach ( (array) $registered as $section_id => $section ) {
			if ( ! is_string( $section_id ) || sanitize_key( $section_id ) !== $section_id || ! is_string( $section['title'] ?? null ) || ! is_array( $section['fields'] ?? null ) ) {
				continue;
			}
			$fields = [];
			foreach ( $section['fields'] as $field_id => $field ) {
				$default = $field['default'] ?? null;
				$choices = array_filter( (array) ( $field['choices'] ?? [] ), 'is_string' );
				if ( ! is_string( $field_id ) || sanitize_key( $field_id ) !== $field_id || ! is_string( $field['label'] ?? null ) || ! is_string( $default ) || ! isset( $choices[ $default ] ) ) {
					continue;
				}
				$value = $stored['extensions'][ $section_id ][ $field_id ] ?? null;
				$fields[ $field_id ] = [
					'label'   => $field['label'],
					'choices' => $choices,
					'default' => $default,
					'value'   => is_string( $value ) && isset( $choices[ $value ] ) ? $value : $default,
				];
			}
			if ( $fields ) {
				$sections[ $section_id ] = [ 'title' => $section['title'], 'fields' => $fields ];
			}
		}
		return $sections;
	}

	/**
	 * Read the resolved choice for a registered extension field.
	 *
	 * @param string $section Integration section ID.
	 * @param string $field Field ID within the section.
	 * @return string|false The saved choice or its default, or false for an unregistered field.
	 */
	public function get_extension_setting( $section, $field ) {
		return $this->get_extension_sections()[ $section ]['fields'][ $field ]['value'] ?? false;
	}

	/**
	 * Accept submitted choices only for registered fields.
	 *
	 * @param mixed $submitted Extension portion of the admin settings payload.
	 * @return array|\WP_Error Validated changes, or an error for an invalid submitted choice.
	 */
	private function prepare_extension_settings( $submitted ) {
		$changes = [];
		if ( empty( $submitted ) ) {
			return $changes;
		}
		$error = new \WP_Error( 'jet_ai_search_invalid_extension_setting', __( 'Choose a valid value for the extension settings.', 'jet-ai-search' ) );
		if ( ! is_array( $submitted ) ) {
			return $error;
		}
		foreach ( $this->get_extension_sections() as $section_id => $section ) {
			if ( ! array_key_exists( $section_id, $submitted ) ) {
				continue;
			}
			if ( ! is_array( $submitted[ $section_id ] ) ) {
				return $error;
			}
			foreach ( $section['fields'] as $field_id => $field ) {
				if ( ! array_key_exists( $field_id, $submitted[ $section_id ] ) ) {
					continue;
				}
				$value = $submitted[ $section_id ][ $field_id ];
				if ( ! is_string( $value ) || ! isset( $field['choices'][ $value ] ) ) {
					return $error;
				}
				$changes[ $section_id ][ $field_id ] = $value;
			}
		}
		return $changes;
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
	 * Validate and store the settings. Omitted extension fields keep their saved values. Omitted
	 * core keys take their defaults, with `embedding_dimension` retaining its currently resolved value.
	 *
	 * Saving a new dimension only stores it: stored vectors, tables and external services are untouched.
	 * The plaintext `api_key` is trimmed and sealed with Secret_Box before it is written.
	 *
	 * @param  array $settings Submitted settings.
	 * @return true|\WP_Error Error, with nothing saved, for an invalid dimension, a dimension change
	 *                        while a backend switch or re-index is pending, or an API key that cannot
	 *                        be encrypted, or an invalid registered extension choice.
	 */
	public function update_settings( $settings = [] ) {
		
		$prepared  = [];
		$submitted = array_key_exists( 'embedding_dimension', (array) $settings );
		$dimension = $submitted ? Data::parse_dimension( $settings['embedding_dimension'] ) : null;

		if ( $submitted && null === $dimension ) {
			return new \WP_Error( 'jet_ai_search_invalid_dimension', __( 'Choose an embedding dimension of 256, 512, 768, 1024 or 1536.', 'jet-ai-search' ) );
		}
		$extensions = $this->prepare_extension_settings( $settings['extensions'] ?? [] );
		if ( is_wp_error( $extensions ) ) {
			return $extensions;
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
		$saved = Vector_Index\Switch_Job::with_dimension_lock( function () use ( $prepared, $dimension, $extensions ) {

			$current = Data::get_embedding_dimension( true );

			if ( null !== $dimension && $dimension !== $current && null !== Plugin::instance()->vector_index->switch_job()->get_state() ) {
				return new \WP_Error( 'jet_ai_search_dimension_locked', __( 'Wait for the current index switch or re-index to finish before changing the embedding dimension.', 'jet-ai-search' ) );
			}

			$prepared['embedding_dimension'] = null === $dimension ? $current : $dimension;
			$stored = get_option( self::OPTION, [] );
			$stored_extensions = $stored['extensions'] ?? [];
			$merged_extensions = array_replace_recursive( is_array( $stored_extensions ) ? $stored_extensions : [], $extensions );
			if ( $merged_extensions ) {
				$prepared['extensions'] = $merged_extensions;
			}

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
