<?php
/**
 * Uptime monitoring and SSL certificate expiry inspection.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DW_WPM_Uptime_Monitor {

	/**
	 * Ping all active sites.
	 */
	public static function check_all() {
		if ( ! DW_WPM_Settings::get( 'uptime_enabled', true ) ) {
			return;
		}

		$sites = DW_WPM_DB::get_sites( true );
		foreach ( $sites as $site ) {
			if ( isset( $site->monitor_uptime ) && (int) $site->monitor_uptime !== 1 ) {
				continue;
			}
			self::check_site( $site );
		}
	}

	/**
	 * Ping a single site, update status, log result, and alert on state transitions.
	 *
	 * @param object $site Site row.
	 * @return array Check result.
	 */
	public static function check_site( $site ) {
		$timeout        = (int) DW_WPM_Settings::get( 'uptime_timeout', 15 );
		$retry_delay    = (int) DW_WPM_Settings::get( 'uptime_retry_delay', 10 );
		$fail_threshold = (int) DW_WPM_Settings::get( 'uptime_fail_threshold', 2 );

		$probe = self::probe_url( $site->url, $timeout );

		// If the homepage returns a WAF/content-negotiation block (e.g. 403/406) but the site
		// has an Agent key configured, verify liveness via the authenticated Agent /ping endpoint.
		if ( ! $probe['up'] && in_array( (int) $probe['http_code'], array( 401, 403, 406, 429 ), true ) && ! empty( $site->api_key ) ) {
			$agent_probe = self::probe_via_agent( $site, $timeout );
			if ( $agent_probe['up'] ) {
				$probe = $agent_probe;
			}
		}

		// Immediate single retry on transient failure if configured.
		if ( ! $probe['up'] && $retry_delay > 0 ) {
			sleep( min( 15, $retry_delay ) );
			$probe = self::probe_url( $site->url, $timeout );
			if ( ! $probe['up'] && in_array( (int) $probe['http_code'], array( 401, 403, 406, 429 ), true ) && ! empty( $site->api_key ) ) {
				$agent_probe = self::probe_via_agent( $site, $timeout );
				if ( $agent_probe['up'] ) {
					$probe = $agent_probe;
				}
			}
		}

		$prev_status   = (string) $site->status;
		$prev_failures = (int) $site->consecutive_failures;
		$new_failures  = $probe['up'] ? 0 : ( $prev_failures + 1 );

		$new_status = $probe['up'] ? 'up' : ( $new_failures >= $fail_threshold ? 'down' : $prev_status );
		if ( '' === $new_status || 'unknown' === $new_status ) {
			$new_status = $probe['up'] ? 'up' : ( $new_failures >= $fail_threshold ? 'down' : 'unknown' );
		}

		// Inspect SSL expiry if HTTPS and not checked recently (or missing).
		$ssl_expiry = $site->ssl_expiry_at;
		if ( 0 === strpos( strtolower( $site->url ), 'https://' ) ) {
			$should_check_ssl = empty( $ssl_expiry ) || empty( $site->last_ping_at ) || ( time() - strtotime( $site->last_ping_at . ' UTC' ) > 6 * HOUR_IN_SECONDS );
			if ( $should_check_ssl ) {
				$detected_ssl = self::get_ssl_expiry( $site->url );
				if ( $detected_ssl ) {
					$ssl_expiry = $detected_ssl;
				}
			}
		}

		DW_WPM_DB::update_site_fields(
			$site->id,
			array(
				'status'               => $new_status,
				'consecutive_failures' => $new_failures,
				'last_http_code'       => (int) $probe['http_code'],
				'last_response_ms'     => (int) $probe['response_ms'],
				'last_ping_at'         => current_time( 'mysql', true ),
				'ssl_expiry_at'        => $ssl_expiry,
			)
		);

		DW_WPM_DB::log_uptime(
			$site->id,
			$probe['up'] ? 'up' : 'down',
			$probe['http_code'],
			$probe['response_ms'],
			$probe['error']
		);

		// State transition notifications.
		if ( 'down' === $new_status && 'down' !== $prev_status ) {
			DW_WPM_DB::log_activity(
				$site->id,
				'site_down',
				'error',
				sprintf( 'Site marked DOWN (HTTP %d: %s).', $probe['http_code'], $probe['error'] )
			);
			DW_WPM_Notifier::notify_downtime( $site, $probe['http_code'], $probe['error'] );
		} elseif ( 'up' === $new_status && 'down' === $prev_status ) {
			DW_WPM_DB::log_activity(
				$site->id,
				'site_recovered',
				'info',
				sprintf( 'Site RECOVERED (%d ms).', $probe['response_ms'] )
			);
			DW_WPM_Notifier::notify_recovery( $site, $probe['response_ms'] );
		}

		return array(
			'up'          => $probe['up'],
			'status'      => $new_status,
			'http_code'   => $probe['http_code'],
			'response_ms' => $probe['response_ms'],
			'error'       => $probe['error'],
		);
	}

	/**
	 * Perform a single HTTP GET probe against a URL.
	 *
	 * @param string $url     Target URL.
	 * @param int    $timeout Timeout seconds.
	 * @return array
	 */
	private static function probe_url( $url, $timeout ) {
		$start    = microtime( true );
		$response = wp_remote_get(
			$url,
			array(
				'timeout'     => $timeout,
				'redirection' => 5,
				'user-agent'  => 'Mozilla/5.0 (compatible; DW-WP-Monitor/' . DW_WPM_VERSION . '; +https://davewoodbridge.com)',
				'headers'     => array(
					'Accept'          => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
					'Accept-Language' => 'en-US,en;q=0.9',
				),
			)
		);
		$elapsed_ms = (int) round( ( microtime( true ) - $start ) * 1000 );

		if ( is_wp_error( $response ) ) {
			return array(
				'up'          => false,
				'http_code'   => 0,
				'response_ms' => $elapsed_ms,
				'error'       => $response->get_error_message(),
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$is_up = ( $code >= 200 && $code < 400 );

		return array(
			'up'          => $is_up,
			'http_code'   => $code,
			'response_ms' => $elapsed_ms,
			'error'       => $is_up ? '' : sprintf( 'Unexpected HTTP %d response.', $code ),
		);
	}

	/**
	 * Fallback uptime probe using the authenticated Agent /ping endpoint when
	 * a host WAF/ModSecurity returns 403/406 on automated homepage requests.
	 *
	 * @param object $site    Site row.
	 * @param int    $timeout Timeout seconds.
	 * @return array
	 */
	private static function probe_via_agent( $site, $timeout ) {
		$start = microtime( true );
		$res   = DW_WPM_Agent_Client::request( $site, 'GET', '/ping', array(), $timeout );
		$ms    = (int) round( ( microtime( true ) - $start ) * 1000 );

		if ( ! is_wp_error( $res ) && ! empty( $res['ok'] ) ) {
			return array(
				'up'          => true,
				'http_code'   => 200,
				'response_ms' => $ms,
				'error'       => '',
			);
		}

		return array(
			'up'          => false,
			'http_code'   => 0,
			'response_ms' => $ms,
			'error'       => is_wp_error( $res ) ? $res->get_error_message() : 'Agent ping failed.',
		);
	}

	/**
	 * Inspect a site's SSL certificate expiration date (UTC MySQL DATETIME).
	 *
	 * @param string $url Site URL.
	 * @return string|null
	 */
	public static function get_ssl_expiry( $url ) {
		if ( ! function_exists( 'stream_socket_client' ) || ! function_exists( 'openssl_x509_parse' ) ) {
			return null;
		}

		$parsed = wp_parse_url( $url );
		if ( empty( $parsed['host'] ) ) {
			return null;
		}

		$host = $parsed['host'];
		$port = ! empty( $parsed['port'] ) ? (int) $parsed['port'] : 443;

		$context = stream_context_create(
			array(
				'ssl' => array(
					'capture_peer_cert' => true,
					'verify_peer'       => false,
					'verify_peer_name'  => false,
				),
			)
		);

		$errno  = 0;
		$errstr = '';
		$client = @stream_socket_client( // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			'ssl://' . $host . ':' . $port,
			$errno,
			$errstr,
			8,
			STREAM_CLIENT_CONNECT,
			$context
		);

		if ( ! $client ) {
			return null;
		}

		$params = stream_context_get_params( $client );
		fclose( $client ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		if ( empty( $params['options']['ssl']['peer_certificate'] ) ) {
			return null;
		}

		$cert = openssl_x509_parse( $params['options']['ssl']['peer_certificate'] );
		if ( empty( $cert['validTo_time_t'] ) ) {
			return null;
		}

		return gmdate( 'Y-m-d H:i:s', (int) $cert['validTo_time_t'] );
	}
}
