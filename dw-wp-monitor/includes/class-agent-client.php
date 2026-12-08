<?php
/**
 * Signed REST API client for communicating with DW WP Monitor Agent on child sites.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DW_WPM_Agent_Client {

	const AGENT_NAMESPACE = '/dw-wpm-agent/v1';

	/**
	 * Send a signed request to a child site's agent endpoint.
	 *
	 * @param object $site     Site DB row.
	 * @param string $method   HTTP method (GET or POST).
	 * @param string $endpoint Endpoint path relative to namespace (e.g. '/status').
	 * @param array  $body     Optional body array for POST.
	 * @param int    $timeout  Timeout in seconds.
	 * @return array|WP_Error Decoded JSON response array or WP_Error.
	 */
	public static function request( $site, $method, $endpoint, $body = array(), $timeout = 30 ) {
		$secret = DW_WPM_Crypto::decrypt( $site->api_key );
		if ( '' === $secret ) {
			return new WP_Error( 'dw_wpm_no_key', __( 'No API secret key configured for this site.', 'dw-wp-monitor' ) );
		}

		$route    = self::AGENT_NAMESPACE . $endpoint;
		$url      = untrailingslashit( $site->url ) . '/wp-json' . $route;
		$method   = strtoupper( $method );
		$raw_body = ( 'POST' === $method ) ? wp_json_encode( $body ) : '';

		$timestamp = (string) time();
		try {
			$nonce = bin2hex( random_bytes( 16 ) );
		} catch ( Exception $e ) {
			$nonce = wp_generate_password( 32, false, false );
		}

		// Append cache-busting query params on GET requests so Varnish/Nginx/Cloudflare never serve stale /status JSON.
		if ( 'GET' === $method ) {
			$sep  = ( false !== strpos( $url, '?' ) ) ? '&' : '?';
			$url .= $sep . '_dw_cb=' . rawurlencode( $timestamp . '-' . substr( $nonce, 0, 8 ) );
		}

		$payload   = $timestamp . "\n" . $nonce . "\n" . $method . "\n" . $route . "\n" . $raw_body;
		$signature = hash_hmac( 'sha256', $payload, $secret );

		$args = array(
			'method'      => $method,
			'timeout'     => $timeout,
			'redirection' => 3,
			'headers'     => array(
				'Content-Type'       => 'application/json',
				'Accept'             => 'application/json',
				'Cache-Control'      => 'no-cache, no-store, must-revalidate',
				'Pragma'             => 'no-cache',
				'X-DW-WPM-Timestamp' => $timestamp,
				'X-DW-WPM-Nonce'     => $nonce,
				'X-DW-WPM-Signature' => $signature,
			),
		);

		if ( 'POST' === $method ) {
			$args['body'] = $raw_body;
		}

		$response = wp_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$text = wp_remote_retrieve_body( $response );
		$data = json_decode( $text, true );

		if ( $code < 200 || $code >= 300 ) {
			$msg = ( is_array( $data ) && ! empty( $data['message'] ) )
				? $data['message']
				: sprintf( 'HTTP %d returned from agent endpoint.', $code );
			return new WP_Error( 'dw_wpm_agent_http_' . $code, $msg );
		}

		if ( ! is_array( $data ) ) {
			return new WP_Error( 'dw_wpm_invalid_json', __( 'Agent returned an invalid JSON response.', 'dw-wp-monitor' ) );
		}

		return $data;
	}

	/**
	 * Test connectivity and HMAC auth to a child site.
	 *
	 * @param object $site Site row.
	 * @return array|WP_Error
	 */
	public static function test_connection( $site ) {
		return self::request( $site, 'GET', '/ping', array(), 15 );
	}

	/**
	 * Fetch full telemetry from a child site and persist it in the DB.
	 *
	 * @param object $site Site row.
	 * @return array|WP_Error
	 */
	public static function sync_site( $site ) {
		$data = self::request( $site, 'GET', '/status', array(), 35 );
		if ( is_wp_error( $data ) ) {
			DW_WPM_DB::log_activity( $site->id, 'sync_failed', 'error', 'Sync failed: ' . $data->get_error_message() );
			return $data;
		}

		$active_theme_name = '';
		if ( isset( $data['active_theme']['name'] ) ) {
			$active_theme_name = (string) $data['active_theme']['name'];
			if ( ! empty( $data['active_theme']['version'] ) ) {
				$active_theme_name .= ' ' . $data['active_theme']['version'];
			}
		}

		$health_critical = isset( $data['site_health']['critical'] ) ? (int) $data['site_health']['critical'] : 0;

		// Guard against stale transients reporting an update where new_version <= installed version.
		if ( ! empty( $data['plugins'] ) && is_array( $data['plugins'] ) ) {
			$recalc_plugin_updates = 0;
			foreach ( $data['plugins'] as $idx => $pl ) {
				if ( ! empty( $pl['update_available'] ) ) {
					$cur_v = isset( $pl['version'] ) ? (string) $pl['version'] : '';
					$new_v = isset( $pl['new_version'] ) ? (string) $pl['new_version'] : '';
					if ( '' !== $cur_v && '' !== $new_v && version_compare( $new_v, $cur_v, '<=' ) ) {
						$data['plugins'][ $idx ]['update_available'] = false;
						$data['plugins'][ $idx ]['new_version']      = '';
					} else {
						++$recalc_plugin_updates;
					}
				}
			}
			$data['plugins_update_count'] = $recalc_plugin_updates;
		}

		DW_WPM_DB::update_site_fields(
			$site->id,
			array(
				'wp_version'           => isset( $data['wp_version'] ) ? sanitize_text_field( $data['wp_version'] ) : '',
				'wp_update_available'  => ! empty( $data['wp_update_available'] ) ? 1 : 0,
				'wp_latest_version'    => isset( $data['wp_latest_version'] ) ? sanitize_text_field( $data['wp_latest_version'] ) : '',
				'php_version'          => isset( $data['php_version'] ) ? sanitize_text_field( $data['php_version'] ) : '',
				'mysql_version'        => isset( $data['mysql_version'] ) ? sanitize_text_field( $data['mysql_version'] ) : '',
				'active_theme'         => sanitize_text_field( $active_theme_name ),
				'theme_updates_count'  => isset( $data['themes_update_count'] ) ? (int) $data['themes_update_count'] : 0,
				'plugin_updates_count' => isset( $data['plugins_update_count'] ) ? (int) $data['plugins_update_count'] : 0,
				'plugins_total'        => isset( $data['plugins_total'] ) ? (int) $data['plugins_total'] : 0,
				'plugins_active'       => isset( $data['plugins_active'] ) ? (int) $data['plugins_active'] : 0,
				'wp_debug'             => ! empty( $data['wp_debug'] ) ? 1 : 0,
				'blog_public'          => isset( $data['blog_public'] ) ? ( $data['blog_public'] ? 1 : 0 ) : 1,
				'health_critical'      => $health_critical,
				'status_payload'       => wp_json_encode( $data ),
				'last_sync_at'         => current_time( 'mysql', true ),
			)
		);

		DW_WPM_DB::log_activity(
			$site->id,
			'sync_ok',
			'info',
			sprintf(
				'Synced telemetry (WP %s, PHP %s, %d plugin updates).',
				isset( $data['wp_version'] ) ? $data['wp_version'] : '?',
				isset( $data['php_version'] ) ? $data['php_version'] : '?',
				isset( $data['plugins_update_count'] ) ? (int) $data['plugins_update_count'] : 0
			)
		);

		return $data;
	}

	/**
	 * Send a remote plugin update command, then run a post-update health check and re-sync.
	 *
	 * @param object $site        Site row.
	 * @param string $plugin_file Plugin basename (e.g. akismet/akismet.php).
	 * @return array|WP_Error
	 */
	public static function update_plugin( $site, $plugin_file ) {
		$result = self::request(
			$site,
			'POST',
			'/update-plugin',
			array( 'plugin' => $plugin_file ),
			120
		);

		if ( is_wp_error( $result ) ) {
			DW_WPM_DB::log_activity( $site->id, 'plugin_update_error', 'error', 'Update failed for ' . $plugin_file . ': ' . $result->get_error_message() );
			return $result;
		}

		// Post-update homepage sanity check to verify no HTTP 500 / fatal error occurred.
		$sanity_response = wp_remote_get(
			$site->url,
			array(
				'timeout'     => 15,
				'redirection' => 3,
				'user-agent'  => 'DW-WP-Monitor/' . DW_WPM_VERSION,
			)
		);

		$sanity_ok   = false;
		$sanity_code = 0;
		if ( ! is_wp_error( $sanity_response ) ) {
			$sanity_code = (int) wp_remote_retrieve_response_code( $sanity_response );
			$sanity_ok   = ( $sanity_code >= 200 && $sanity_code < 400 );
		}

		// Fallback to authenticated Agent /ping if homepage WAF returns 403/406.
		if ( ! $sanity_ok && in_array( $sanity_code, array( 401, 403, 406, 429 ), true ) ) {
			$agent_ping = self::test_connection( $site );
			if ( ! is_wp_error( $agent_ping ) && ! empty( $agent_ping['ok'] ) ) {
				$sanity_ok   = true;
				$sanity_code = 200;
			}
		}

		$result['post_update_http_code'] = $sanity_code;
		$result['post_update_healthy']   = $sanity_ok;

		if ( ! empty( $result['success'] ) ) {
			$msg = sprintf(
				'Updated plugin %s (%s -> %s). Post-update HTTP: %d.',
				$plugin_file,
				isset( $result['old_version'] ) ? $result['old_version'] : '?',
				isset( $result['new_version'] ) ? $result['new_version'] : '?',
				$sanity_code
			);
			DW_WPM_DB::log_activity( $site->id, 'plugin_updated', $sanity_ok ? 'info' : 'warning', $msg );

			// Refresh stored site telemetry so update counts reflect the new state.
			self::sync_site( $site );
		} else {
			$err = isset( $result['error'] ) ? $result['error'] : 'Unknown error';
			if ( 'up_to_date' === trim( (string) $err ) ) {
				$result['success'] = true;
				DW_WPM_DB::log_activity( $site->id, 'plugin_updated', 'info', 'Plugin ' . $plugin_file . ' was already up to date; refreshed telemetry.' );
				self::sync_site( $site );
			} else {
				DW_WPM_DB::log_activity( $site->id, 'plugin_update_error', 'error', 'Update failed for ' . $plugin_file . ': ' . $err );
			}
		}

		return $result;
	}

	/**
	 * Send a remote theme update command, then run a post-update health check and re-sync.
	 *
	 * @param object $site       Site row.
	 * @param string $stylesheet Theme stylesheet slug.
	 * @return array|WP_Error
	 */
	public static function update_theme( $site, $stylesheet ) {
		$result = self::request(
			$site,
			'POST',
			'/update-theme',
			array( 'stylesheet' => $stylesheet ),
			120
		);

		if ( is_wp_error( $result ) ) {
			DW_WPM_DB::log_activity( $site->id, 'theme_update_error', 'error', 'Update failed for theme ' . $stylesheet . ': ' . $result->get_error_message() );
			return $result;
		}

		// Post-update homepage sanity check (with Agent /ping fallback for WAF 403/406).
		$sanity_response = wp_remote_get(
			$site->url,
			array(
				'timeout'     => 15,
				'redirection' => 3,
				'user-agent'  => 'Mozilla/5.0 (compatible; DW-WP-Monitor/' . DW_WPM_VERSION . '; +https://davewoodbridge.com)',
				'headers'     => array(
					'Accept'          => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
					'Accept-Language' => 'en-US,en;q=0.9',
				),
			)
		);

		$sanity_ok   = false;
		$sanity_code = 0;
		if ( ! is_wp_error( $sanity_response ) ) {
			$sanity_code = (int) wp_remote_retrieve_response_code( $sanity_response );
			$sanity_ok   = ( $sanity_code >= 200 && $sanity_code < 400 );
		}

		if ( ! $sanity_ok && in_array( $sanity_code, array( 401, 403, 406, 429 ), true ) ) {
			$agent_ping = self::test_connection( $site );
			if ( ! is_wp_error( $agent_ping ) && ! empty( $agent_ping['ok'] ) ) {
				$sanity_ok   = true;
				$sanity_code = 200;
			}
		}

		$result['post_update_http_code'] = $sanity_code;
		$result['post_update_healthy']   = $sanity_ok;

		if ( ! empty( $result['success'] ) ) {
			$msg = sprintf(
				'Updated theme %s (%s -> %s). Post-update HTTP: %d.',
				$stylesheet,
				isset( $result['old_version'] ) ? $result['old_version'] : '?',
				isset( $result['new_version'] ) ? $result['new_version'] : '?',
				$sanity_code
			);
			DW_WPM_DB::log_activity( $site->id, 'theme_updated', $sanity_ok ? 'info' : 'warning', $msg );

			// Refresh stored site telemetry so theme update counts reflect the new state.
			self::sync_site( $site );
		} else {
			$err = isset( $result['error'] ) ? $result['error'] : 'Unknown error';
			if ( 'up_to_date' === trim( (string) $err ) ) {
				$result['success'] = true;
				DW_WPM_DB::log_activity( $site->id, 'theme_updated', 'info', 'Theme ' . $stylesheet . ' was already up to date; refreshed telemetry.' );
				self::sync_site( $site );
			} else {
				DW_WPM_DB::log_activity( $site->id, 'theme_update_error', 'error', 'Update failed for theme ' . $stylesheet . ': ' . $err );
			}
		}

		return $result;
	}

	/**
	 * Send a remote WordPress core update command, then run a post-update health check and re-sync.
	 *
	 * @param object $site Site row.
	 * @return array|WP_Error
	 */
	public static function update_core( $site ) {
		$result = self::request(
			$site,
			'POST',
			'/update-core',
			array(),
			180
		);

		if ( is_wp_error( $result ) ) {
			DW_WPM_DB::log_activity( $site->id, 'core_update_error', 'error', 'WordPress core update failed: ' . $result->get_error_message() );
			return $result;
		}

		// Post-update homepage sanity check (with Agent /ping fallback for WAF 403/406).
		$sanity_response = wp_remote_get(
			$site->url,
			array(
				'timeout'     => 15,
				'redirection' => 3,
				'user-agent'  => 'Mozilla/5.0 (compatible; DW-WP-Monitor/' . DW_WPM_VERSION . '; +https://davewoodbridge.com)',
				'headers'     => array(
					'Accept'          => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
					'Accept-Language' => 'en-US,en;q=0.9',
				),
			)
		);

		$sanity_ok   = false;
		$sanity_code = 0;
		if ( ! is_wp_error( $sanity_response ) ) {
			$sanity_code = (int) wp_remote_retrieve_response_code( $sanity_response );
			$sanity_ok   = ( $sanity_code >= 200 && $sanity_code < 400 );
		}

		if ( ! $sanity_ok && in_array( $sanity_code, array( 401, 403, 406, 429 ), true ) ) {
			$agent_ping = self::test_connection( $site );
			if ( ! is_wp_error( $agent_ping ) && ! empty( $agent_ping['ok'] ) ) {
				$sanity_ok   = true;
				$sanity_code = 200;
			}
		}

		$result['post_update_http_code'] = $sanity_code;
		$result['post_update_healthy']   = $sanity_ok;

		if ( ! empty( $result['success'] ) ) {
			$old_v = isset( $result['old_version'] ) ? (string) $result['old_version'] : '?';
			$new_v = isset( $result['new_version'] ) ? (string) $result['new_version'] : '?';
			$msg   = ! empty( $result['already_up_to_date'] )
				? sprintf( 'WordPress core (%s) was already up to date.', $new_v )
				: sprintf( 'Updated WordPress core (%s -> %s). Post-update HTTP: %d.', $old_v, $new_v, $sanity_code );
			DW_WPM_DB::log_activity( $site->id, 'core_updated', $sanity_ok ? 'info' : 'warning', $msg );

			// Refresh stored telemetry so core version & update flag clear immediately.
			self::sync_site( $site );
		} else {
			$err = isset( $result['error'] ) ? $result['error'] : 'Unknown error';
			DW_WPM_DB::log_activity( $site->id, 'core_update_error', 'error', 'WordPress core update failed: ' . $err );
		}

		return $result;
	}
}
