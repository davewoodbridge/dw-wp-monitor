<?php
/**
 * HMAC-SHA256 authentication and IP allowlist verification for DW WP Monitor Agent.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DW_WPM_Agent_Auth {

	/**
	 * Maximum allowed clock skew in seconds.
	 */
	const TIMESTAMP_WINDOW = 300;

	/**
	 * Generate a 64-character hex secret key.
	 *
	 * @return string
	 */
	public static function generate_secret_key() {
		try {
			return bin2hex( random_bytes( 32 ) );
		} catch ( Exception $e ) {
			return wp_generate_password( 64, false, false );
		}
	}

	/**
	 * Authenticate an incoming REST API request from the DW WP Monitor hub.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return true|WP_Error
	 */
	public static function authenticate_request( WP_REST_Request $request ) {
		// Enforce HTTPS unless explicitly allowed for local development.
		if ( ! is_ssl() && ! ( defined( 'DW_WPM_ALLOW_INSECURE_LOCAL' ) && DW_WPM_ALLOW_INSECURE_LOCAL ) ) {
			return new WP_Error(
				'dw_wpm_https_required',
				__( 'HTTPS is required for DW WP Monitor Agent requests.', 'dw-wp-monitor-agent' ),
				array( 'status' => 403 )
			);
		}

		// Check optional IP allowlist.
		$allowed_ips_raw = trim( (string) get_option( 'dw_wpm_agent_allowed_ips', '' ) );
		if ( '' !== $allowed_ips_raw ) {
			$allowed_ips = array_filter( array_map( 'trim', preg_split( '/[\r\n,]+/', $allowed_ips_raw ) ) );
			$remote_ip   = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
			if ( ! empty( $allowed_ips ) && ! in_array( $remote_ip, $allowed_ips, true ) ) {
				return new WP_Error(
					'dw_wpm_ip_denied',
					__( 'Request IP address is not allowed.', 'dw-wp-monitor-agent' ),
					array( 'status' => 403 )
				);
			}
		}

		$secret = (string) get_option( 'dw_wpm_agent_secret_key', '' );
		if ( '' === $secret ) {
			return new WP_Error(
				'dw_wpm_not_configured',
				__( 'Agent secret key is not configured.', 'dw-wp-monitor-agent' ),
				array( 'status' => 500 )
			);
		}

		$timestamp = (string) $request->get_header( 'x-dw-wpm-timestamp' );
		$nonce     = (string) $request->get_header( 'x-dw-wpm-nonce' );
		$signature = (string) $request->get_header( 'x-dw-wpm-signature' );

		if ( '' === $timestamp || '' === $nonce || '' === $signature ) {
			return new WP_Error(
				'dw_wpm_missing_headers',
				__( 'Missing authentication headers.', 'dw-wp-monitor-agent' ),
				array( 'status' => 401 )
			);
		}

		if ( ! ctype_digit( $timestamp ) || abs( time() - (int) $timestamp ) > self::TIMESTAMP_WINDOW ) {
			return new WP_Error(
				'dw_wpm_timestamp_expired',
				__( 'Request timestamp is outside the allowed window.', 'dw-wp-monitor-agent' ),
				array( 'status' => 401 )
			);
		}

		// Prevent replay attacks within the timestamp window.
		$nonce_key = 'dw_wpm_nonce_' . md5( $nonce );
		if ( get_transient( $nonce_key ) ) {
			return new WP_Error(
				'dw_wpm_replay_detected',
				__( 'Request nonce has already been used.', 'dw-wp-monitor-agent' ),
				array( 'status' => 401 )
			);
		}

		$method   = strtoupper( $request->get_method() );
		$route    = $request->get_route();
		$raw_body = (string) $request->get_body();

		$payload  = $timestamp . "\n" . $nonce . "\n" . $method . "\n" . $route . "\n" . $raw_body;
		$expected = hash_hmac( 'sha256', $payload, $secret );

		if ( ! hash_equals( $expected, $signature ) ) {
			return new WP_Error(
				'dw_wpm_invalid_signature',
				__( 'Invalid request signature.', 'dw-wp-monitor-agent' ),
				array( 'status' => 401 )
			);
		}

		// Record nonce so it cannot be replayed.
		set_transient( $nonce_key, 1, self::TIMESTAMP_WINDOW + 60 );

		// Record last authenticated connection time and IP.
		update_option( 'dw_wpm_agent_last_connected', current_time( 'mysql', true ), false );
		if ( isset( $_SERVER['REMOTE_ADDR'] ) ) {
			update_option( 'dw_wpm_agent_last_ip', sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ), false );
		}

		return true;
	}
}
