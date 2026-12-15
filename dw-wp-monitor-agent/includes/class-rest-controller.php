<?php
/**
 * REST API endpoints for DW WP Monitor Agent.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DW_WPM_Agent_REST_Controller {

	const REST_NAMESPACE = 'dw-wpm-agent/v1';

	/**
	 * Register REST routes.
	 */
	public function register_routes() {
		register_rest_route(
			self::REST_NAMESPACE,
			'/ping',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'handle_ping' ),
				'permission_callback' => array( 'DW_WPM_Agent_Auth', 'authenticate_request' ),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/status',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'handle_status' ),
				'permission_callback' => array( 'DW_WPM_Agent_Auth', 'authenticate_request' ),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/update-plugin',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'handle_update_plugin' ),
				'permission_callback' => array( 'DW_WPM_Agent_Auth', 'authenticate_request' ),
				'args'                => array(
					'plugin' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/update-theme',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'handle_update_theme' ),
				'permission_callback' => array( 'DW_WPM_Agent_Auth', 'authenticate_request' ),
				'args'                => array(
					'stylesheet' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/update-core',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'handle_update_core' ),
				'permission_callback' => array( 'DW_WPM_Agent_Auth', 'authenticate_request' ),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/backup',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'handle_create_backup' ),
				'permission_callback' => array( 'DW_WPM_Agent_Auth', 'authenticate_request' ),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/backups',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'handle_list_backups' ),
				'permission_callback' => array( 'DW_WPM_Agent_Auth', 'authenticate_request' ),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/backup-delete',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'handle_delete_backup' ),
				'permission_callback' => array( 'DW_WPM_Agent_Auth', 'authenticate_request' ),
				'args'                => array(
					'filename' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_file_name',
					),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/backup-download',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'handle_download_backup' ),
				'permission_callback' => array( 'DW_WPM_Agent_Auth', 'authenticate_request' ),
				'args'                => array(
					'filename' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_file_name',
					),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/full-backup/init',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'handle_full_backup_init' ),
				'permission_callback' => array( 'DW_WPM_Agent_Auth', 'authenticate_request' ),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/full-backup/part',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'handle_full_backup_part' ),
				'permission_callback' => array( 'DW_WPM_Agent_Auth', 'authenticate_request' ),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/full-backup/cleanup',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'handle_full_backup_cleanup' ),
				'permission_callback' => array( 'DW_WPM_Agent_Auth', 'authenticate_request' ),
			)
		);
	}

	/**
	 * Handle /ping connection check.
	 *
	 * @return WP_REST_Response
	 */
	public function handle_ping() {
		return new WP_REST_Response(
			array(
				'ok'            => true,
				'site_name'     => get_bloginfo( 'name' ),
				'site_url'      => home_url( '/' ),
				'wp_version'    => get_bloginfo( 'version' ),
				'agent_version' => DW_WPM_AGENT_VERSION,
				'timestamp'     => gmdate( 'c' ),
			),
			200
		);
	}

	/**
	 * Handle /status full WordPress telemetry request.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public function handle_status( WP_REST_Request $request ) {
		global $wpdb;

		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		if ( ! function_exists( 'get_core_updates' ) ) {
			require_once ABSPATH . 'wp-admin/includes/update.php';
		}
		if ( ! function_exists( 'wp_get_themes' ) ) {
			require_once ABSPATH . 'wp-includes/theme.php';
		}

		// Force refresh of update transients when requested (default true on sync).
		// Delete transients first so WordPress's 60-second throttle does not skip the check.
		$force_refresh = ( '0' !== (string) $request->get_param( 'refresh' ) );
		if ( $force_refresh ) {
			wp_clean_plugins_cache( true );
			wp_clean_themes_cache( true );
			delete_site_transient( 'dw_wpm_github_release_agent' );
			delete_site_transient( 'update_core' );
			delete_site_transient( 'update_plugins' );
			delete_site_transient( 'update_themes' );
			wp_version_check( array(), true );
			wp_update_plugins();
			wp_update_themes();
		}

		// Core version & update check.
		$wp_version          = get_bloginfo( 'version' );
		$wp_update_available = false;
		$wp_latest_version   = $wp_version;
		$core_updates        = get_core_updates();
		if ( ! empty( $core_updates ) && is_array( $core_updates ) ) {
			foreach ( $core_updates as $update ) {
				if ( isset( $update->response ) && 'upgrade' === $update->response ) {
					$wp_update_available = true;
					$wp_latest_version   = isset( $update->current ) ? (string) $update->current : $wp_version;
					break;
				}
			}
		}

		// Plugins list & updates.
		$all_plugins      = get_plugins();
		$active_plugins   = (array) get_option( 'active_plugins', array() );
		$auto_updates     = (array) get_site_option( 'auto_update_plugins', array() );
		$plugin_updates   = get_site_transient( 'update_plugins' );
		$plugins_response = array();
		$plugin_upd_count = 0;

		foreach ( $all_plugins as $plugin_file => $plugin_data ) {
			$installed_ver = isset( $plugin_data['Version'] ) ? (string) $plugin_data['Version'] : '';
			$raw_update    = isset( $plugin_updates->response[ $plugin_file ] );
			$new_version   = $raw_update && isset( $plugin_updates->response[ $plugin_file ]->new_version )
				? (string) $plugin_updates->response[ $plugin_file ]->new_version
				: '';
			$has_update    = $raw_update && ( '' === $new_version || '' === $installed_ver || version_compare( $new_version, $installed_ver, '>' ) );

			if ( $has_update ) {
				++$plugin_upd_count;
			}

			$plugins_response[] = array(
				'file'             => $plugin_file,
				'name'             => isset( $plugin_data['Name'] ) ? wp_strip_all_tags( $plugin_data['Name'] ) : $plugin_file,
				'version'          => $installed_ver,
				'active'           => in_array( $plugin_file, $active_plugins, true ) || ( is_multisite() && is_plugin_active_for_network( $plugin_file ) ),
				'update_available' => $has_update,
				'new_version'      => $has_update ? $new_version : '',
				'auto_update'      => in_array( $plugin_file, $auto_updates, true ),
			);
		}

		// Themes & theme updates.
		$all_themes        = wp_get_themes();
		$current_theme     = wp_get_theme();
		$active_stylesheet = $current_theme->get_stylesheet();
		$parent_stylesheet = $current_theme->parent() ? $current_theme->parent()->get_stylesheet() : '';
		$theme_updates     = get_site_transient( 'update_themes' );
		$themes_response   = array();
		$themes_updates    = array();
		$theme_upd_count   = 0;

		foreach ( $all_themes as $stylesheet => $theme_obj ) {
			$has_update  = isset( $theme_updates->response[ $stylesheet ] );
			$new_version = $has_update && isset( $theme_updates->response[ $stylesheet ]['new_version'] )
				? (string) $theme_updates->response[ $stylesheet ]['new_version']
				: '';

			if ( $has_update ) {
				++$theme_upd_count;
				$themes_updates[] = array(
					'stylesheet'  => $stylesheet,
					'name'        => $theme_obj->get( 'Name' ),
					'version'     => $theme_obj->get( 'Version' ),
					'new_version' => $new_version,
				);
			}

			$themes_response[] = array(
				'stylesheet'       => $stylesheet,
				'name'             => $theme_obj->get( 'Name' ),
				'version'          => $theme_obj->get( 'Version' ),
				'active'           => ( $stylesheet === $active_stylesheet ),
				'is_parent'        => ( '' !== $parent_stylesheet && $stylesheet === $parent_stylesheet ),
				'update_available' => $has_update,
				'new_version'      => $new_version,
			);
		}

		$active_theme_info = array(
			'name'             => $current_theme->get( 'Name' ),
			'version'          => $current_theme->get( 'Version' ),
			'stylesheet'       => $active_stylesheet,
			'parent'           => $current_theme->parent() ? $current_theme->parent()->get( 'Name' ) : '',
			'update_available' => isset( $theme_updates->response[ $active_stylesheet ] ),
			'new_version'      => isset( $theme_updates->response[ $active_stylesheet ]['new_version'] )
				? (string) $theme_updates->response[ $active_stylesheet ]['new_version']
				: '',
		);

		// Site Health cached counts + details for critical issues.
		$health_raw  = get_transient( 'health-check-site-status-result' );
		$site_health = array(
			'good'            => 0,
			'recommended'     => 0,
			'critical'        => 0,
			'critical_issues' => array(),
		);
		if ( is_string( $health_raw ) ) {
			$decoded = json_decode( $health_raw, true );
			if ( is_array( $decoded ) ) {
				$site_health['good']        = isset( $decoded['good'] ) ? (int) $decoded['good'] : 0;
				$site_health['recommended'] = isset( $decoded['recommended'] ) ? (int) $decoded['recommended'] : 0;
				$site_health['critical']    = isset( $decoded['critical'] ) ? (int) $decoded['critical'] : 0;
			}
		}

		// Collect actual critical Site Health test labels/descriptions when criticals exist.
		if ( $site_health['critical'] > 0 ) {
			$site_health['critical_issues'] = $this->collect_critical_site_health_issues();
		}

		// Admin user count.
		$user_counts      = count_users();
		$admin_user_count = isset( $user_counts['avail_roles']['administrator'] ) ? (int) $user_counts['avail_roles']['administrator'] : 0;

		$payload = array(
			'site_name'            => get_bloginfo( 'name' ),
			'site_url'             => site_url( '/' ),
			'home_url'             => home_url( '/' ),
			'admin_email'          => get_option( 'admin_email' ),
			'wp_version'           => $wp_version,
			'wp_update_available'  => $wp_update_available,
			'wp_latest_version'    => $wp_latest_version,
			'php_version'          => PHP_VERSION,
			'mysql_version'        => method_exists( $wpdb, 'db_version' ) ? (string) $wpdb->db_version() : '',
			'server_software'      => isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : '',
			'memory_limit'         => defined( 'WP_MEMORY_LIMIT' ) ? WP_MEMORY_LIMIT : ini_get( 'memory_limit' ),
			'max_execution_time'   => (int) ini_get( 'max_execution_time' ),
			'is_ssl'               => is_ssl(),
			'wp_debug'             => defined( 'WP_DEBUG' ) && WP_DEBUG,
			'blog_public'          => (bool) get_option( 'blog_public', 1 ),
			'multisite'            => is_multisite(),
			'timezone'             => wp_timezone_string(),
			'admin_user_count'     => $admin_user_count,
			'active_theme'         => $active_theme_info,
			'themes'               => $themes_response,
			'themes_total'         => count( $themes_response ),
			'themes_update_count'  => $theme_upd_count,
			'themes_updates'       => $themes_updates,
			'plugins'              => $plugins_response,
			'plugins_total'        => count( $plugins_response ),
			'plugins_active'       => count( $active_plugins ),
			'plugins_update_count' => $plugin_upd_count,
			'site_health'          => $site_health,
			'agent_version'        => DW_WPM_AGENT_VERSION,
			'timestamp'            => gmdate( 'c' ),
		);

		$response = new WP_REST_Response( $payload, 200 );
		$response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0' );
		$response->header( 'Pragma', 'no-cache' );
		return $response;
	}

	/**
	 * Run WordPress core's direct Site Health checks to identify critical issues.
	 *
	 * @return array List of critical issues with test, label, badge, and description.
	 */
	private function collect_critical_site_health_issues() {
		$issues = array();

		if ( ! class_exists( 'WP_Site_Health' ) ) {
			$health_file = ABSPATH . 'wp-admin/includes/class-wp-site-health.php';
			if ( ! file_exists( $health_file ) ) {
				return $issues;
			}
			require_once $health_file;
		}

		if ( ! class_exists( 'WP_Site_Health' ) ) {
			return $issues;
		}

		try {
			$health = WP_Site_Health::get_instance();
			$tests  = WP_Site_Health::get_tests();
			$direct = isset( $tests['direct'] ) && is_array( $tests['direct'] ) ? $tests['direct'] : array();

			foreach ( $direct as $test_key => $test ) {
				if ( empty( $test['test'] ) ) {
					continue;
				}

				$result = null;
				if ( is_string( $test['test'] ) ) {
					$method = 'get_test_' . $test['test'];
					if ( method_exists( $health, $method ) && is_callable( array( $health, $method ) ) ) {
						$result = $health->$method();
					} elseif ( is_callable( $test['test'] ) ) {
						$result = call_user_func( $test['test'] );
					}
				} elseif ( is_callable( $test['test'] ) ) {
					$result = call_user_func( $test['test'] );
				}

				if ( is_array( $result ) && isset( $result['status'] ) && 'critical' === $result['status'] ) {
					$issues[] = array(
						'test'        => sanitize_key( (string) $test_key ),
						'label'       => isset( $result['label'] ) ? wp_strip_all_tags( (string) $result['label'] ) : (string) $test_key,
						'badge'       => isset( $result['badge']['label'] ) ? wp_strip_all_tags( (string) $result['badge']['label'] ) : '',
						'description' => isset( $result['description'] ) ? trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( (string) $result['description'] ) ) ) : '',
					);
				}
			}
		} catch ( Throwable $e ) {
			return $issues;
		}

		return $issues;
	}

	/**
	 * Handle /update-plugin remote plugin update request.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_update_plugin( WP_REST_Request $request ) {
		$plugin_file = (string) $request->get_param( 'plugin' );

		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		if ( ! function_exists( 'request_filesystem_credentials' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( ! class_exists( 'Plugin_Upgrader' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		}
		if ( ! function_exists( 'wp_update_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/update.php';
		}

		$all_plugins = get_plugins();
		if ( ! isset( $all_plugins[ $plugin_file ] ) ) {
			return new WP_Error(
				'dw_wpm_plugin_not_found',
				__( 'The specified plugin is not installed on this site.', 'dw-wp-monitor-agent' ),
				array( 'status' => 404 )
			);
		}

		$old_version = isset( $all_plugins[ $plugin_file ]['Version'] ) ? (string) $all_plugins[ $plugin_file ]['Version'] : '';
		$was_active  = is_plugin_active( $plugin_file );

		// Refresh update transient so the upgrader has fresh download package URLs.
		delete_site_transient( 'dw_wpm_github_release_agent' );
		delete_site_transient( 'update_plugins' );
		wp_update_plugins();

		$skin     = new DW_WPM_Agent_Upgrader_Skin();
		$upgrader = new Plugin_Upgrader( $skin );

		// Allow extra time for downloads/extractions.
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 180 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		$result = $upgrader->upgrade( $plugin_file );

		// Clear plugin cache and re-read installed version.
		wp_clean_plugins_cache( true );
		$updated_plugins = get_plugins();
		$new_version     = isset( $updated_plugins[ $plugin_file ]['Version'] )
			? (string) $updated_plugins[ $plugin_file ]['Version']
			: $old_version;

		// Ensure plugin remains active if it was active before the update.
		if ( $was_active && ! is_plugin_active( $plugin_file ) && ! is_wp_error( $result ) && false !== $result ) {
			activate_plugin( $plugin_file, '', false, true );
		}

		if ( is_wp_error( $result ) ) {
			return new WP_REST_Response(
				array(
					'success'     => false,
					'plugin'      => $plugin_file,
					'old_version' => $old_version,
					'new_version' => $new_version,
					'error'       => $result->get_error_message(),
					'messages'    => $skin->messages,
				),
				200
			);
		}

		if ( false === $result || ! empty( $skin->errors ) ) {
			$is_up_to_date = ( ! empty( $skin->errors ) && count( $skin->errors ) === 1 && 'up_to_date' === $skin->errors[0] );
			if ( $is_up_to_date ) {
				delete_site_transient( 'dw_wpm_github_release_agent' );
				delete_site_transient( 'update_plugins' );
				wp_update_plugins();

				return new WP_REST_Response(
					array(
						'success'     => true,
						'plugin'      => $plugin_file,
						'old_version' => $old_version,
						'new_version' => $new_version,
						'messages'    => array( __( 'Plugin is already at the latest version.', 'dw-wp-monitor-agent' ) ),
						'error'       => '',
					),
					200
				);
			}

			$err = ! empty( $skin->errors )
				? implode( '; ', $skin->errors )
				: __( 'Plugin update failed (filesystem permissions or package unavailable).', 'dw-wp-monitor-agent' );

			return new WP_REST_Response(
				array(
					'success'     => false,
					'plugin'      => $plugin_file,
					'old_version' => $old_version,
					'new_version' => $new_version,
					'error'       => $err,
					'messages'    => $skin->messages,
				),
				200
			);
		}

		// Force-refresh update transient after successful update (bypassing WP's 60s throttle).
		delete_site_transient( 'dw_wpm_github_release_agent' );
		delete_site_transient( 'update_plugins' );
		wp_update_plugins();

		return new WP_REST_Response(
			array(
				'success'     => true,
				'plugin'      => $plugin_file,
				'old_version' => $old_version,
				'new_version' => $new_version,
				'messages'    => $skin->messages,
				'error'       => '',
			),
			200
		);
	}

	/**
	 * Handle /update-theme remote theme update request.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_update_theme( WP_REST_Request $request ) {
		$stylesheet = (string) $request->get_param( 'stylesheet' );

		if ( ! function_exists( 'request_filesystem_credentials' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( ! class_exists( 'Theme_Upgrader' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		}
		if ( ! function_exists( 'wp_update_themes' ) ) {
			require_once ABSPATH . 'wp-admin/includes/update.php';
		}

		$theme = wp_get_theme( $stylesheet );
		if ( ! $theme->exists() ) {
			return new WP_Error(
				'dw_wpm_theme_not_found',
				__( 'The specified theme is not installed on this site.', 'dw-wp-monitor-agent' ),
				array( 'status' => 404 )
			);
		}

		$old_version = (string) $theme->get( 'Version' );

		// Refresh update transient so the upgrader has fresh download package URLs.
		delete_site_transient( 'update_themes' );
		wp_update_themes();

		$skin     = new DW_WPM_Agent_Upgrader_Skin();
		$upgrader = new Theme_Upgrader( $skin );

		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 180 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		$result = $upgrader->upgrade( $stylesheet );

		wp_clean_themes_cache( true );
		$updated_theme = wp_get_theme( $stylesheet );
		$new_version   = $updated_theme->exists() ? (string) $updated_theme->get( 'Version' ) : $old_version;

		if ( is_wp_error( $result ) ) {
			return new WP_REST_Response(
				array(
					'success'     => false,
					'stylesheet'  => $stylesheet,
					'old_version' => $old_version,
					'new_version' => $new_version,
					'error'       => $result->get_error_message(),
					'messages'    => $skin->messages,
				),
				200
			);
		}

		if ( false === $result || ! empty( $skin->errors ) ) {
			$is_up_to_date = ( ! empty( $skin->errors ) && count( $skin->errors ) === 1 && 'up_to_date' === $skin->errors[0] );
			if ( $is_up_to_date ) {
				delete_site_transient( 'update_themes' );
				wp_update_themes();

				return new WP_REST_Response(
					array(
						'success'     => true,
						'stylesheet'  => $stylesheet,
						'old_version' => $old_version,
						'new_version' => $new_version,
						'messages'    => array( __( 'Theme is already at the latest version.', 'dw-wp-monitor-agent' ) ),
						'error'       => '',
					),
					200
				);
			}

			$err = ! empty( $skin->errors )
				? implode( '; ', $skin->errors )
				: __( 'Theme update failed (filesystem permissions or package unavailable).', 'dw-wp-monitor-agent' );

			return new WP_REST_Response(
				array(
					'success'     => false,
					'stylesheet'  => $stylesheet,
					'old_version' => $old_version,
					'new_version' => $new_version,
					'error'       => $err,
					'messages'    => $skin->messages,
				),
				200
			);
		}

		delete_site_transient( 'update_themes' );
		wp_update_themes();

		return new WP_REST_Response(
			array(
				'success'     => true,
				'stylesheet'  => $stylesheet,
				'old_version' => $old_version,
				'new_version' => $new_version,
				'messages'    => $skin->messages,
				'error'       => '',
			),
			200
		);
	}

	/**
	 * Handle POST /update-core — remotely upgrade WordPress core.
	 *
	 * @return WP_REST_Response
	 */
	public function handle_update_core() {
		if ( ! function_exists( 'request_filesystem_credentials' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( ! function_exists( 'get_core_updates' ) ) {
			require_once ABSPATH . 'wp-admin/includes/update.php';
		}
		if ( ! function_exists( 'got_mod_rewrite' ) ) {
			require_once ABSPATH . 'wp-admin/includes/misc.php';
		}
		if ( ! class_exists( 'Core_Upgrader' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		}

		$old_version = (string) get_bloginfo( 'version' );

		// Refresh core update transient so we have the latest offer.
		delete_site_transient( 'update_core' );
		wp_version_check( array(), true );

		$updates = get_core_updates();
		$offer   = null;
		if ( is_array( $updates ) ) {
			foreach ( $updates as $item ) {
				if ( isset( $item->response ) && 'upgrade' === $item->response ) {
					$offer = $item;
					break;
				}
			}
		}

		if ( ! $offer ) {
			return new WP_REST_Response(
				array(
					'success'            => true,
					'already_up_to_date' => true,
					'old_version'        => $old_version,
					'new_version'        => $old_version,
					'messages'           => array( __( 'WordPress is already at the latest version.', 'dw-wp-monitor-agent' ) ),
					'error'              => '',
				),
				200
			);
		}

		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		$skin     = new DW_WPM_Agent_Upgrader_Skin();
		$upgrader = new Core_Upgrader( $skin );
		$result   = $upgrader->upgrade( $offer );

		// Read the actual on-disk WordPress version after upgrade.
		$new_version  = $old_version;
		$version_file = ABSPATH . WPINC . '/version.php';
		if ( file_exists( $version_file ) ) {
			$wp_version = '';
			include $version_file; // phpcs:ignore WordPressVIPMinimum.Files.IncludingFile.UsingVariable
			if ( '' !== $wp_version ) {
				$new_version = (string) $wp_version;
			}
		}

		if ( is_wp_error( $result ) ) {
			return new WP_REST_Response(
				array(
					'success'     => false,
					'old_version' => $old_version,
					'new_version' => $new_version,
					'error'       => $result->get_error_message(),
					'messages'    => $skin->messages,
				),
				200
			);
		}

		if ( false === $result || ! empty( $skin->errors ) ) {
			$err = ! empty( $skin->errors )
				? implode( '; ', $skin->errors )
				: __( 'WordPress core update failed (filesystem permissions or package unavailable).', 'dw-wp-monitor-agent' );

			return new WP_REST_Response(
				array(
					'success'     => false,
					'old_version' => $old_version,
					'new_version' => $new_version,
					'error'       => $err,
					'messages'    => $skin->messages,
				),
				200
			);
		}

		// Force-refresh core update transient.
		delete_site_transient( 'update_core' );
		wp_version_check( array(), true );

		return new WP_REST_Response(
			array(
				'success'     => true,
				'old_version' => $old_version,
				'new_version' => $new_version,
				'messages'    => $skin->messages,
				'error'       => '',
			),
			200
		);
	}

	/**
	 * Handle POST /backup — create a lightweight on-server snapshot.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_create_backup( WP_REST_Request $request ) {
		$include_plugins = (bool) $request->get_param( 'include_plugins' );
		$max_keep        = $request->get_param( 'max_keep' ) ? (int) $request->get_param( 'max_keep' ) : 4;

		$result = DW_WPM_Agent_Backup::create_backup( $include_plugins, $max_keep );
		if ( is_wp_error( $result ) ) {
			return new WP_REST_Response(
				array(
					'success' => false,
					'error'   => $result->get_error_message(),
				),
				200
			);
		}

		return new WP_REST_Response(
			array(
				'success' => true,
				'backup'  => $result,
			),
			200
		);
	}

	/**
	 * Handle GET /backups — list existing snapshots on this site.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_list_backups() {
		$list = DW_WPM_Agent_Backup::list_backups();
		if ( is_wp_error( $list ) ) {
			return $list;
		}
		return new WP_REST_Response( $list, 200 );
	}

	/**
	 * Handle POST /backup-delete — remove a snapshot.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_delete_backup( WP_REST_Request $request ) {
		$filename = (string) $request->get_param( 'filename' );
		$res      = DW_WPM_Agent_Backup::delete_backup( $filename );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		return new WP_REST_Response( array( 'success' => true ), 200 );
	}

	/**
	 * Handle GET /backup-download — stream a backup zip over the authenticated REST connection.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_Error|void
	 */
	public function handle_download_backup( WP_REST_Request $request ) {
		$filename = (string) $request->get_param( 'filename' );
		$path     = DW_WPM_Agent_Backup::resolve_backup_file( $filename );
		if ( is_wp_error( $path ) ) {
			return $path;
		}

		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}

		nocache_headers();
		header( 'Content-Type: application/zip' );
		header( 'Content-Disposition: attachment; filename="' . basename( $path ) . '"' );
		header( 'Content-Length: ' . filesize( $path ) );
		readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
		exit;
	}

	/**
	 * Handle POST /full-backup/init — scan uploads into chunks and return run plan.
	 *
	 * @return WP_REST_Response
	 */
	public function handle_full_backup_init() {
		$res = DW_WPM_Agent_Full_Backup::init_run();
		if ( is_wp_error( $res ) ) {
			return new WP_REST_Response(
				array(
					'success' => false,
					'error'   => $res->get_error_message(),
				),
				200
			);
		}
		return new WP_REST_Response( array_merge( array( 'success' => true ), $res ), 200 );
	}

	/**
	 * Handle POST /full-backup/part — build one part and stream it to pre-signed PUT URL.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public function handle_full_backup_part( WP_REST_Request $request ) {
		$run_id      = sanitize_text_field( (string) $request->get_param( 'run_id' ) );
		$part_type   = sanitize_key( (string) $request->get_param( 'part_type' ) );
		$batch_index = (int) $request->get_param( 'batch_index' );
		$put_url     = (string) $request->get_param( 'put_url' );

		$res = DW_WPM_Agent_Full_Backup::build_and_upload_part( $run_id, $part_type, $batch_index, $put_url );
		if ( is_wp_error( $res ) ) {
			return new WP_REST_Response(
				array(
					'success' => false,
					'error'   => $res->get_error_message(),
				),
				200
			);
		}
		return new WP_REST_Response( array_merge( array( 'success' => true ), $res ), 200 );
	}

	/**
	 * Handle POST /full-backup/cleanup — remove temporary staging plan file.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public function handle_full_backup_cleanup( WP_REST_Request $request ) {
		$run_id = sanitize_text_field( (string) $request->get_param( 'run_id' ) );
		DW_WPM_Agent_Full_Backup::cleanup_run( $run_id );
		return new WP_REST_Response( array( 'success' => true ), 200 );
	}
}
