<?php
namespace JET_AI_Search;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Authenticated encryption for secrets kept in the database, such as the OpenAI API key (API-001).
 *
 * Values are sealed with XSalsa20-Poly1305 (`sodium_crypto_secretbox`, provided by PHP or by the
 * sodium_compat polyfill bundled with WordPress) under a key derived with HKDF-SHA256 from the site's
 * nonce salt. The input keying material is `wp_salt( 'nonce' )`, which is NONCE_KEY . NONCE_SALT from
 * wp-config.php, or WordPress's generated fallback when those constants are missing or placeholders.
 * The secret never leaves the server in this form, and the database alone is not enough to read it.
 *
 * Stored format: PREFIX . base64( 24-byte random nonce . ciphertext with its 16-byte tag ).
 * Changing NONCE_KEY or NONCE_SALT makes stored values unreadable; they decrypt to '' and must be
 * saved again.
 */
class Secret_Box {

	/** Marks a value sealed by this class; the number is the format version. */
	const PREFIX = 'jais1:';

	/** HKDF info: binds the derived key to this plugin, this purpose and this format version. */
	const CONTEXT = 'jet-ai-search|secret-box|v1';

	/**
	 * Seal a secret for storage. An empty string is stored as-is: there is nothing to protect.
	 *
	 * @param  string $plaintext
	 * @return string|\WP_Error Sealed value, or an error when no key can be derived.
	 */
	public static function encrypt( $plaintext ) {

		$plaintext = (string) $plaintext;

		if ( '' === $plaintext ) {
			return '';
		}

		$key = self::key();

		if ( null === $key ) {
			return new \WP_Error( 'jet_ai_search_secret_unavailable', __( 'The API key cannot be encrypted on this site. Check that the WordPress salts are available.', 'jet-ai-search' ) );
		}

		$nonce  = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$sealed = sodium_crypto_secretbox( $plaintext, $nonce, $key );

		self::wipe( $key );

		return self::PREFIX . base64_encode( $nonce . $sealed );

	}

	/**
	 * Open a value sealed by encrypt().
	 *
	 * @param  mixed $stored
	 * @return string The secret, or '' for an empty, malformed, unsealed or tampered value, or when
	 *                the key cannot be derived (for example after the salts changed).
	 */
	public static function decrypt( $stored ) {

		if ( ! is_string( $stored ) || 0 !== strpos( $stored, self::PREFIX ) ) {
			return '';
		}

		$raw = base64_decode( substr( $stored, strlen( self::PREFIX ) ), true );

		if ( false === $raw || strlen( $raw ) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES ) {
			return '';
		}

		$key = self::key();

		if ( null === $key ) {
			return '';
		}

		try {
			$plaintext = sodium_crypto_secretbox_open(
				substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
				substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
				$key
			);
		} catch ( \Throwable $e ) {
			$plaintext = false;
		}

		self::wipe( $key );

		return false === $plaintext ? '' : $plaintext;

	}

	/**
	 * Derive the secretbox key from the nonce salt.
	 *
	 * @return string|null Binary key, or null when the salt is not available yet (before pluggable.php)
	 *                     or empty.
	 */
	private static function key() {

		if ( ! function_exists( 'wp_salt' ) || ! function_exists( 'sodium_crypto_secretbox' ) ) {
			return null;
		}

		$material = (string) wp_salt( 'nonce' );

		if ( '' === $material ) {
			return null;
		}

		return hash_hkdf( 'sha256', $material, SODIUM_CRYPTO_SECRETBOX_KEYBYTES, self::CONTEXT );

	}

	/**
	 * Best-effort removal of key material from memory.
	 *
	 * @param string $value
	 */
	private static function wipe( &$value ) {
		if ( function_exists( 'sodium_memzero' ) ) {
			try {
				sodium_memzero( $value );
			} catch ( \Throwable $e ) {
				$value = null;
			}
		} else {
			$value = null;
		}
	}

}
