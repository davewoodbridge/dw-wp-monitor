<?php
/**
 * Encryption helper for storing child site API keys at rest.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DW_WPM_Crypto {

	const CIPHER = 'aes-256-cbc';
	const PREFIX = 'enc:v1:';

	/**
	 * Derive a 32-byte encryption key from WordPress auth salt.
	 *
	 * @return string
	 */
	private static function get_key() {
		$salt = function_exists( 'wp_salt' ) ? wp_salt( 'auth' ) : ( defined( 'AUTH_KEY' ) ? AUTH_KEY : 'dw-wpm-fallback-key' );
		return hash( 'sha256', 'dw_wpm_enc_' . $salt, true );
	}

	/**
	 * Derive a 32-byte HMAC key.
	 *
	 * @return string
	 */
	private static function get_mac_key() {
		$salt = function_exists( 'wp_salt' ) ? wp_salt( 'secure_auth' ) : ( defined( 'SECURE_AUTH_KEY' ) ? SECURE_AUTH_KEY : 'dw-wpm-fallback-mac' );
		return hash( 'sha256', 'dw_wpm_mac_' . $salt, true );
	}

	/**
	 * Encrypt a plaintext secret.
	 *
	 * @param string $plaintext Secret to encrypt.
	 * @return string
	 */
	public static function encrypt( $plaintext ) {
		$plaintext = (string) $plaintext;
		if ( '' === $plaintext ) {
			return '';
		}

		if ( ! function_exists( 'openssl_encrypt' ) ) {
			return $plaintext;
		}

		$iv_len = openssl_cipher_iv_length( self::CIPHER );
		try {
			$iv = random_bytes( $iv_len );
		} catch ( Exception $e ) {
			$iv = openssl_random_pseudo_bytes( $iv_len );
		}

		$ciphertext = openssl_encrypt( $plaintext, self::CIPHER, self::get_key(), OPENSSL_RAW_DATA, $iv );
		if ( false === $ciphertext ) {
			return $plaintext;
		}

		$mac = hash_hmac( 'sha256', $iv . $ciphertext, self::get_mac_key(), true );
		return self::PREFIX . base64_encode( $iv . $mac . $ciphertext ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * Decrypt a stored secret.
	 *
	 * @param string $stored Stored string.
	 * @return string
	 */
	public static function decrypt( $stored ) {
		$stored = (string) $stored;
		if ( '' === $stored ) {
			return '';
		}

		if ( 0 !== strpos( $stored, self::PREFIX ) ) {
			return $stored;
		}

		if ( ! function_exists( 'openssl_decrypt' ) ) {
			return '';
		}

		$raw = base64_decode( substr( $stored, strlen( self::PREFIX ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( false === $raw ) {
			return '';
		}

		$iv_len = openssl_cipher_iv_length( self::CIPHER );
		if ( strlen( $raw ) <= $iv_len + 32 ) {
			return '';
		}

		$iv         = substr( $raw, 0, $iv_len );
		$mac        = substr( $raw, $iv_len, 32 );
		$ciphertext = substr( $raw, $iv_len + 32 );

		$calc_mac = hash_hmac( 'sha256', $iv . $ciphertext, self::get_mac_key(), true );
		if ( ! hash_equals( $mac, $calc_mac ) ) {
			return '';
		}

		$plaintext = openssl_decrypt( $ciphertext, self::CIPHER, self::get_key(), OPENSSL_RAW_DATA, $iv );
		return false === $plaintext ? '' : $plaintext;
	}
}
