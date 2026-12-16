<?php
/**
 * Admin menus, page renderers, form handlers, and AJAX endpoints for DW WP Monitor.
 * All pages and endpoints strictly require the Administrator 'manage_options' capability.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DW_WPM_Admin {

	/**
	 * Register all WP Admin hooks.
	 */
	public function init() {
		add_action( 'admin_menu', array( $this, 'register_menus' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_notices', array( $this, 'render_global_alert_notice' ) );

		// Form POST handlers.
		add_action( 'admin_post_dw_wpm_save_site', array( $this, 'handle_save_site' ) );
		add_action( 'admin_post_dw_wpm_delete_site', array( $this, 'handle_delete_site' ) );
		add_action( 'admin_post_dw_wpm_save_group', array( $this, 'handle_save_group' ) );
		add_action( 'admin_post_dw_wpm_delete_group', array( $this, 'handle_delete_group' ) );
		add_action( 'admin_post_dw_wpm_save_settings', array( $this, 'handle_save_settings' ) );
		add_action( 'admin_post_dw_wpm_download_report', array( $this, 'handle_download_report' ) );
		add_action( 'admin_post_dw_wpm_download_backup', array( $this, 'handle_download_backup' ) );
		add_action( 'admin_post_dw_wpm_download_restore', array( $this, 'handle_download_restore' ) );

		// AJAX handlers.
		add_action( 'wp_ajax_dw_wpm_test_connection', array( $this, 'ajax_test_connection' ) );
		add_action( 'wp_ajax_dw_wpm_sync_site', array( $this, 'ajax_sync_site' ) );
		add_action( 'wp_ajax_dw_wpm_ping_site', array( $this, 'ajax_ping_site' ) );
		add_action( 'wp_ajax_dw_wpm_run_pagespeed', array( $this, 'ajax_run_pagespeed' ) );
		add_action( 'wp_ajax_dw_wpm_update_plugin', array( $this, 'ajax_update_plugin' ) );
		add_action( 'wp_ajax_dw_wpm_update_theme', array( $this, 'ajax_update_theme' ) );
		add_action( 'wp_ajax_dw_wpm_update_core', array( $this, 'ajax_update_core' ) );
		add_action( 'wp_ajax_dw_wpm_dismiss_ps_flag', array( $this, 'ajax_dismiss_ps_flag' ) );
		add_action( 'wp_ajax_dw_wpm_send_test_email', array( $this, 'ajax_send_test_email' ) );
		add_action( 'wp_ajax_dw_wpm_send_report', array( $this, 'ajax_send_report' ) );
		add_action( 'wp_ajax_dw_wpm_run_backup', array( $this, 'ajax_run_backup' ) );
		add_action( 'wp_ajax_dw_wpm_list_backups', array( $this, 'ajax_list_backups' ) );
		add_action( 'wp_ajax_dw_wpm_delete_backup', array( $this, 'ajax_delete_backup' ) );
		add_action( 'wp_ajax_dw_wpm_test_s3', array( $this, 'ajax_test_s3' ) );
		add_action( 'wp_ajax_dw_wpm_s3_usage', array( $this, 'ajax_s3_usage' ) );
		add_action( 'wp_ajax_dw_wpm_offsite_start', array( $this, 'ajax_offsite_start' ) );
		add_action( 'wp_ajax_dw_wpm_offsite_step', array( $this, 'ajax_offsite_step' ) );
		add_action( 'wp_ajax_dw_wpm_offsite_list', array( $this, 'ajax_offsite_list' ) );
		add_action( 'wp_ajax_dw_wpm_offsite_delete', array( $this, 'ajax_offsite_delete' ) );
		add_action( 'wp_ajax_dw_wpm_generate_restore', array( $this, 'ajax_generate_restore' ) );
	}

	/**
	 * Register top-level DW WP Monitor menu and submenus (administrators only).
	 */
	public function register_menus() {
		$alert_count = DW_WPM_DB::get_alert_count();
		$menu_title  = __( 'DW WP Monitor', 'dw-wp-monitor' );
		if ( $alert_count > 0 ) {
			$menu_title .= sprintf(
				' <span class="update-plugins count-%1$d"><span class="plugin-count">%1$d</span></span>',
				$alert_count
			);
		}

		add_menu_page(
			__( 'DW WP Monitor', 'dw-wp-monitor' ),
			$menu_title,
			'manage_options',
			'dw-wpm-dashboard',
			array( $this, 'render_dashboard' ),
			'dashicons-visibility',
			58
		);

		add_submenu_page(
			'dw-wpm-dashboard',
			__( 'Dashboard', 'dw-wp-monitor' ),
			__( 'Dashboard', 'dw-wp-monitor' ),
			'manage_options',
			'dw-wpm-dashboard',
			array( $this, 'render_dashboard' )
		);

		add_submenu_page(
			'dw-wpm-dashboard',
			__( 'Sites & Groups', 'dw-wp-monitor' ),
			__( 'Sites & Groups', 'dw-wp-monitor' ),
			'manage_options',
			'dw-wpm-sites',
			array( $this, 'render_sites_manage' )
		);

		add_submenu_page(
			'dw-wpm-dashboard',
			__( 'DW WP Monitor Settings', 'dw-wp-monitor' ),
			__( 'Settings', 'dw-wp-monitor' ),
			'manage_options',
			'dw-wpm-settings',
			array( $this, 'render_settings' )
		);

		// Hidden detail page for individual site inspection & plugin updates.
		add_submenu_page(
			null,
			__( 'Site Details', 'dw-wp-monitor' ),
			__( 'Site Details', 'dw-wp-monitor' ),
			'manage_options',
			'dw-wpm-site',
			array( $this, 'render_site_detail' )
		);
	}

	/**
	 * Enqueue admin CSS and JS on DW WP Monitor pages only.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public function enqueue_assets( $hook ) {
		if ( false === strpos( (string) $hook, 'dw-wpm-' ) ) {
			return;
		}

		wp_enqueue_style(
			'dw-wpm-admin',
			DW_WPM_URL . 'assets/css/admin.css',
			array(),
			DW_WPM_VERSION
		);

		wp_enqueue_script(
			'dw-wpm-admin',
			DW_WPM_URL . 'assets/js/admin.js',
			array(),
			DW_WPM_VERSION,
			true
		);

		wp_localize_script(
			'dw-wpm-admin',
			'dwWpm',
			array(
				'ajaxUrl'             => admin_url( 'admin-ajax.php' ),
				'nonce'               => wp_create_nonce( 'dw_wpm_ajax' ),
				'backupBeforeUpdate'  => (bool) DW_WPM_Settings::get( 'backups_before_update', false ),
				'adminPostUrl'        => admin_url( 'admin-post.php' ),
			)
		);
	}

	/**
	 * Show a prominent admin notice on the WP Dashboard & DW WP Monitor pages if any site is down or PageSpeed flagged.
	 */
	public function render_global_alert_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$screen = get_current_screen();
		if ( ! $screen || ( 'dashboard' !== $screen->id && false === strpos( $screen->id, 'dw-wpm-' ) ) ) {
			return;
		}

		$alert_count = DW_WPM_DB::get_alert_count();
		if ( $alert_count > 0 ) {
			printf(
				'<div class="notice notice-error"><p><strong>%s:</strong> %s <a href="%s">%s</a></p></div>',
				esc_html__( 'DW WP Monitor Alert', 'dw-wp-monitor' ),
				esc_html(
					sprintf(
						/* translators: %d: number of flagged sites */
						_n( '%d monitored site currently has an active downtime or PageSpeed alert.', '%d monitored sites currently have active downtime or PageSpeed alerts.', $alert_count, 'dw-wp-monitor' ),
						$alert_count
					)
				),
				esc_url( admin_url( 'admin.php?page=dw-wpm-dashboard' ) ),
				esc_html__( 'View Monitor Dashboard &rarr;', 'dw-wp-monitor' )
			);
		}

		$s3_warn = get_option( 'dw_wpm_s3_quota_warning', false );
		if ( is_array( $s3_warn ) && ! empty( $s3_warn['total_human'] ) ) {
			printf(
				'<div class="notice notice-warning"><p><strong>%s:</strong> %s <a href="%s">%s</a></p></div>',
				esc_html__( 'DW WP Monitor Storage Alert', 'dw-wp-monitor' ),
				esc_html(
					sprintf(
						'Your off-site S3/R2 backup bucket is at %s (%.1f%% of your %.1f GB limit).',
						$s3_warn['total_human'],
						(float) $s3_warn['percent_used'],
						(float) $s3_warn['limit_gb']
					)
				),
				esc_url( admin_url( 'admin.php?page=dw-wpm-settings#dw-wpm-s3-storage' ) ),
				esc_html__( 'Inspect Storage Usage &rarr;', 'dw-wp-monitor' )
			);
		}
	}

	/**
	 * Page renderers.
	 */
	public function render_dashboard() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access DW WP Monitor.', 'dw-wp-monitor' ) );
		}

		$groups    = DW_WPM_DB::get_groups();
		$sites     = DW_WPM_DB::get_sites( false );
		$settings  = DW_WPM_Settings::get_all();
		$latest_ps = DW_WPM_DB::get_latest_pagespeed_map();

		include DW_WPM_DIR . 'admin/views/dashboard.php';
	}

	public function render_site_detail() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access DW WP Monitor.', 'dw-wp-monitor' ) );
		}

		$site_id = isset( $_GET['site_id'] ) ? (int) $_GET['site_id'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$site    = DW_WPM_DB::get_site( $site_id );
		if ( ! $site ) {
			wp_die( esc_html__( 'Site not found.', 'dw-wp-monitor' ) );
		}

		$payload        = ! empty( $site->status_payload ) ? json_decode( $site->status_payload, true ) : array();
		$uptime_logs    = DW_WPM_DB::get_uptime_logs( $site->id, 25 );
		$pagespeed_logs = DW_WPM_DB::get_pagespeed_logs( $site->id, 20 );
		$activity_logs  = DW_WPM_DB::get_activity_logs( $site->id, 25 );
		$uptime_7d      = DW_WPM_DB::get_uptime_percentage( $site->id, 7 );
		$uptime_30d     = DW_WPM_DB::get_uptime_percentage( $site->id, 30 );
		$settings       = DW_WPM_Settings::get_all();

		include DW_WPM_DIR . 'admin/views/site-detail.php';
	}

	public function render_sites_manage() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access DW WP Monitor.', 'dw-wp-monitor' ) );
		}

		$groups    = DW_WPM_DB::get_groups();
		$sites     = DW_WPM_DB::get_sites( false );
		$edit_id   = isset( $_GET['edit_site'] ) ? (int) $_GET['edit_site'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$edit_site = $edit_id ? DW_WPM_DB::get_site( $edit_id ) : null;

		include DW_WPM_DIR . 'admin/views/sites-manage.php';
	}

	public function render_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access DW WP Monitor.', 'dw-wp-monitor' ) );
		}

		$settings = DW_WPM_Settings::get_all();
		include DW_WPM_DIR . 'admin/views/settings.php';
	}

	/**
	 * POST Form Handlers.
	 */
	public function handle_save_site() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'dw-wp-monitor' ) );
		}
		check_admin_referer( 'dw_wpm_save_site' );

		$site_id = isset( $_POST['site_id'] ) ? (int) $_POST['site_id'] : 0;
		$data    = array(
			'name'              => isset( $_POST['name'] ) ? wp_unslash( $_POST['name'] ) : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			'url'               => isset( $_POST['url'] ) ? wp_unslash( $_POST['url'] ) : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			'group_id'          => isset( $_POST['group_id'] ) ? (int) $_POST['group_id'] : 0,
			'api_key'           => isset( $_POST['api_key'] ) ? wp_unslash( $_POST['api_key'] ) : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			'notes'             => isset( $_POST['notes'] ) ? wp_unslash( $_POST['notes'] ) : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			'report_enabled'         => ! empty( $_POST['report_enabled'] ),
			'report_emails'          => isset( $_POST['report_emails'] ) ? wp_unslash( $_POST['report_emails'] ) : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			'offsite_backup_enabled' => ! empty( $_POST['offsite_backup_enabled'] ),
			'monitor_uptime'         => ! empty( $_POST['monitor_uptime'] ),
			'monitor_sync'      => ! empty( $_POST['monitor_sync'] ),
			'monitor_pagespeed' => ! empty( $_POST['monitor_pagespeed'] ),
		);

		$saved_id = DW_WPM_DB::save_site( $data, $site_id );
		if ( $saved_id && 0 === $site_id ) {
			DW_WPM_DB::log_activity( $saved_id, 'site_added', 'info', 'Site added to DW WP Monitor.' );
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'   => 'dw-wpm-sites',
					'notice' => $saved_id ? 'site_saved' : 'error',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	public function handle_delete_site() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'dw-wp-monitor' ) );
		}
		$site_id = isset( $_POST['site_id'] ) ? (int) $_POST['site_id'] : 0;
		check_admin_referer( 'dw_wpm_delete_site_' . $site_id );

		if ( $site_id > 0 ) {
			DW_WPM_DB::delete_site( $site_id );
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'   => 'dw-wpm-sites',
					'notice' => 'site_deleted',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	public function handle_save_group() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'dw-wp-monitor' ) );
		}
		check_admin_referer( 'dw_wpm_save_group' );

		$group_id = isset( $_POST['group_id'] ) ? (int) $_POST['group_id'] : 0;
		$name     = isset( $_POST['group_name'] ) ? sanitize_text_field( wp_unslash( $_POST['group_name'] ) ) : '';
		$color    = isset( $_POST['group_color'] ) ? sanitize_hex_color( wp_unslash( $_POST['group_color'] ) ) : '#1d4ed8';

		if ( '' !== $name ) {
			if ( $group_id > 0 ) {
				DW_WPM_DB::update_group( $group_id, $name, $color ? $color : '#1d4ed8' );
			} else {
				DW_WPM_DB::create_group( $name, $color ? $color : '#1d4ed8', 10 );
			}
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'   => 'dw-wpm-sites',
					'notice' => 'group_saved',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	public function handle_delete_group() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'dw-wp-monitor' ) );
		}
		$group_id = isset( $_POST['group_id'] ) ? (int) $_POST['group_id'] : 0;
		check_admin_referer( 'dw_wpm_delete_group_' . $group_id );

		if ( $group_id > 0 ) {
			DW_WPM_DB::delete_group( $group_id );
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'   => 'dw-wpm-sites',
					'notice' => 'group_deleted',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	public function handle_save_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'dw-wp-monitor' ) );
		}
		check_admin_referer( 'dw_wpm_save_settings' );

		DW_WPM_Settings::save( wp_unslash( $_POST ) );

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'    => 'dw-wpm-settings',
					'updated' => '1',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Stream a site's 1-page monthly PDF report directly to the admin's browser.
	 */
	public function handle_download_report() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'dw-wp-monitor' ) );
		}

		$site_id = isset( $_GET['site_id'] ) ? (int) $_GET['site_id'] : 0;
		check_admin_referer( 'dw_wpm_download_report_' . $site_id );

		$site = DW_WPM_DB::get_site( $site_id );
		if ( ! $site ) {
			wp_die( esc_html__( 'Site not found.', 'dw-wp-monitor' ) );
		}

		$period = ( isset( $_GET['period'] ) && 'current_month' === $_GET['period'] ) ? 'current_month' : 'last_month';
		$built  = DW_WPM_Monthly_Report::build_pdf( $site, $period );

		nocache_headers();
		header( 'Content-Type: application/pdf' );
		header( 'Content-Disposition: inline; filename="' . $built['filename'] . '"' );
		header( 'Content-Length: ' . strlen( $built['binary'] ) );
		echo $built['binary']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}

	/**
	 * Proxy-download a backup zip stored on a managed child site.
	 */
	public function handle_download_backup() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'dw-wp-monitor' ) );
		}

		$site_id  = isset( $_GET['site_id'] ) ? (int) $_GET['site_id'] : 0;
		$filename = isset( $_GET['filename'] ) ? sanitize_file_name( wp_unslash( $_GET['filename'] ) ) : '';
		check_admin_referer( 'dw_wpm_download_backup_' . $site_id );

		$site = DW_WPM_DB::get_site( $site_id );
		if ( ! $site || '' === $filename ) {
			wp_die( esc_html__( 'Invalid site or backup filename.', 'dw-wp-monitor' ) );
		}

		$res = DW_WPM_Backup_Manager::fetch_backup_binary( $site, $filename );
		if ( is_wp_error( $res ) ) {
			wp_die( esc_html( $res->get_error_message() ) );
		}

		nocache_headers();
		header( 'Content-Type: application/zip' );
		header( 'Content-Disposition: attachment; filename="' . $res['filename'] . '"' );
		header( 'Content-Length: ' . strlen( $res['binary'] ) );
		echo $res['binary']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}

	/**
	 * Download a previously generated one-time dw-restore.php recovery script.
	 */
	public function handle_download_restore() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'dw-wp-monitor' ) );
		}

		$token = isset( $_GET['token'] ) ? sanitize_key( wp_unslash( $_GET['token'] ) ) : '';
		check_admin_referer( 'dw_wpm_dl_restore_' . $token );

		$bundle = get_transient( 'dw_wpm_restore_dl_' . $token );
		delete_transient( 'dw_wpm_restore_dl_' . $token );

		if ( ! is_array( $bundle ) || empty( $bundle['code'] ) || empty( $bundle['filename'] ) ) {
			wp_die( esc_html__( 'Restore script download expired. Please generate a new one from the Site Detail page.', 'dw-wp-monitor' ) );
		}

		nocache_headers();
		header( 'Content-Type: application/octet-stream' );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( $bundle['filename'] ) . '"' );
		header( 'Content-Length: ' . strlen( $bundle['code'] ) );
		echo $bundle['code']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}

	/**
	 * Verify AJAX capability and nonce.
	 */
	private function verify_ajax() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Unauthorized.', 'dw-wp-monitor' ) ), 403 );
		}
		check_ajax_referer( 'dw_wpm_ajax', 'nonce' );
	}

	/**
	 * AJAX: Test agent connection.
	 */
	public function ajax_test_connection() {
		$this->verify_ajax();
		$site_id = isset( $_POST['site_id'] ) ? (int) $_POST['site_id'] : 0;
		$site    = DW_WPM_DB::get_site( $site_id );
		if ( ! $site ) {
			wp_send_json_error( array( 'message' => __( 'Site not found.', 'dw-wp-monitor' ) ) );
		}

		$res = DW_WPM_Agent_Client::test_connection( $site );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}

		wp_send_json_success(
			array(
				'message' => sprintf(
					'Connected to %s (WP %s, Agent v%s).',
					isset( $res['site_name'] ) ? $res['site_name'] : $site->name,
					isset( $res['wp_version'] ) ? $res['wp_version'] : '?',
					isset( $res['agent_version'] ) ? $res['agent_version'] : '?'
				),
			)
		);
	}

	/**
	 * AJAX: Sync site telemetry.
	 */
	public function ajax_sync_site() {
		$this->verify_ajax();
		$site_id = isset( $_POST['site_id'] ) ? (int) $_POST['site_id'] : 0;
		$site    = DW_WPM_DB::get_site( $site_id );
		if ( ! $site ) {
			wp_send_json_error( array( 'message' => __( 'Site not found.', 'dw-wp-monitor' ) ) );
		}

		$res = DW_WPM_Agent_Client::sync_site( $site );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}

		wp_send_json_success(
			array(
				'message'        => sprintf( 'Synced %s (%d plugin updates).', $site->name, isset( $res['plugins_update_count'] ) ? (int) $res['plugins_update_count'] : 0 ),
				'plugin_updates' => isset( $res['plugins_update_count'] ) ? (int) $res['plugins_update_count'] : 0,
				'wp_version'     => isset( $res['wp_version'] ) ? $res['wp_version'] : '',
			)
		);
	}

	/**
	 * AJAX: Ping site for uptime now.
	 */
	public function ajax_ping_site() {
		$this->verify_ajax();
		$site_id = isset( $_POST['site_id'] ) ? (int) $_POST['site_id'] : 0;
		$site    = DW_WPM_DB::get_site( $site_id );
		if ( ! $site ) {
			wp_send_json_error( array( 'message' => __( 'Site not found.', 'dw-wp-monitor' ) ) );
		}

		$res = DW_WPM_Uptime_Monitor::check_site( $site );
		wp_send_json_success(
			array(
				'message' => $res['up']
					? sprintf( '%s is UP (HTTP %d, %d ms).', $site->name, $res['http_code'], $res['response_ms'] )
					: sprintf( '%s FAILED (HTTP %d: %s).', $site->name, $res['http_code'], $res['error'] ),
				'result'  => $res,
			)
		);
	}

	/**
	 * AJAX: Run PageSpeed Insights now.
	 */
	public function ajax_run_pagespeed() {
		$this->verify_ajax();
		$site_id = isset( $_POST['site_id'] ) ? (int) $_POST['site_id'] : 0;
		$site    = DW_WPM_DB::get_site( $site_id );
		if ( ! $site ) {
			wp_send_json_error( array( 'message' => __( 'Site not found.', 'dw-wp-monitor' ) ) );
		}

		$results = DW_WPM_PageSpeed::run_for_site( $site );
		$parts   = array();
		foreach ( $results as $strategy => $res ) {
			if ( is_wp_error( $res ) ) {
				$parts[] = ucfirst( $strategy ) . ': Error (' . $res->get_error_message() . ')';
			} else {
				$parts[] = ucfirst( $strategy ) . ': ' . $res['performance'] . '/100';
			}
		}

		wp_send_json_success(
			array(
				'message' => sprintf( 'PageSpeed complete for %s — %s', $site->name, implode( ', ', $parts ) ),
			)
		);
	}

	/**
	 * AJAX: Remotely update a single plugin on a child site.
	 */
	public function ajax_update_plugin() {
		$this->verify_ajax();
		$site_id     = isset( $_POST['site_id'] ) ? (int) $_POST['site_id'] : 0;
		$plugin_file = isset( $_POST['plugin'] ) ? sanitize_text_field( wp_unslash( $_POST['plugin'] ) ) : '';

		$site = DW_WPM_DB::get_site( $site_id );
		if ( ! $site || '' === $plugin_file ) {
			wp_send_json_error( array( 'message' => __( 'Invalid site or plugin.', 'dw-wp-monitor' ) ) );
		}

		$res = DW_WPM_Agent_Client::update_plugin( $site, $plugin_file );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}

		if ( empty( $res['success'] ) ) {
			wp_send_json_error(
				array(
					'message' => ! empty( $res['error'] ) ? $res['error'] : __( 'Plugin update failed.', 'dw-wp-monitor' ),
				)
			);
		}

		$health_note = ! empty( $res['post_update_healthy'] )
			? sprintf( 'Site healthy (HTTP %d).', (int) $res['post_update_http_code'] )
			: sprintf( 'WARNING: Site returned HTTP %d after update!', (int) $res['post_update_http_code'] );

		wp_send_json_success(
			array(
				'message'     => sprintf(
					'Updated %s (%s -> %s). %s',
					$plugin_file,
					isset( $res['old_version'] ) ? $res['old_version'] : '?',
					isset( $res['new_version'] ) ? $res['new_version'] : '?',
					$health_note
				),
				'new_version' => isset( $res['new_version'] ) ? $res['new_version'] : '',
				'healthy'     => ! empty( $res['post_update_healthy'] ),
			)
		);
	}

	/**
	 * AJAX: Remotely update a single theme on a child site.
	 */
	public function ajax_update_theme() {
		$this->verify_ajax();
		$site_id    = isset( $_POST['site_id'] ) ? (int) $_POST['site_id'] : 0;
		$stylesheet = isset( $_POST['stylesheet'] ) ? sanitize_text_field( wp_unslash( $_POST['stylesheet'] ) ) : '';

		$site = DW_WPM_DB::get_site( $site_id );
		if ( ! $site || '' === $stylesheet ) {
			wp_send_json_error( array( 'message' => __( 'Invalid site or theme.', 'dw-wp-monitor' ) ) );
		}

		$res = DW_WPM_Agent_Client::update_theme( $site, $stylesheet );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}

		if ( empty( $res['success'] ) ) {
			wp_send_json_error(
				array(
					'message' => ! empty( $res['error'] ) ? $res['error'] : __( 'Theme update failed.', 'dw-wp-monitor' ),
				)
			);
		}

		$health_note = ! empty( $res['post_update_healthy'] )
			? sprintf( 'Site healthy (HTTP %d).', (int) $res['post_update_http_code'] )
			: sprintf( 'WARNING: Site returned HTTP %d after update!', (int) $res['post_update_http_code'] );

		wp_send_json_success(
			array(
				'message'     => sprintf(
					'Updated theme %s (%s -> %s). %s',
					$stylesheet,
					isset( $res['old_version'] ) ? $res['old_version'] : '?',
					isset( $res['new_version'] ) ? $res['new_version'] : '?',
					$health_note
				),
				'new_version' => isset( $res['new_version'] ) ? $res['new_version'] : '',
				'healthy'     => ! empty( $res['post_update_healthy'] ),
			)
		);
	}

	/**
	 * AJAX: Remotely update WordPress core on a child site.
	 */
	public function ajax_update_core() {
		$this->verify_ajax();
		$site_id = isset( $_POST['site_id'] ) ? (int) $_POST['site_id'] : 0;
		$site    = DW_WPM_DB::get_site( $site_id );
		if ( ! $site ) {
			wp_send_json_error( array( 'message' => __( 'Site not found.', 'dw-wp-monitor' ) ) );
		}

		$res = DW_WPM_Agent_Client::update_core( $site );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}

		if ( empty( $res['success'] ) ) {
			wp_send_json_error(
				array(
					'message' => ! empty( $res['error'] ) ? $res['error'] : __( 'WordPress core update failed.', 'dw-wp-monitor' ),
				)
			);
		}

		$health_note = ! empty( $res['post_update_healthy'] )
			? sprintf( 'Site healthy (HTTP %d).', (int) $res['post_update_http_code'] )
			: sprintf( 'WARNING: Site returned HTTP %d after core update!', (int) $res['post_update_http_code'] );

		wp_send_json_success(
			array(
				'message'     => sprintf(
					'Updated WordPress core on %s (%s -> %s). %s',
					$site->name,
					isset( $res['old_version'] ) ? $res['old_version'] : '?',
					isset( $res['new_version'] ) ? $res['new_version'] : '?',
					$health_note
				),
				'new_version' => isset( $res['new_version'] ) ? $res['new_version'] : '',
				'healthy'     => ! empty( $res['post_update_healthy'] ),
			)
		);
	}

	/**
	 * AJAX: Dismiss PageSpeed alert flag for a site.
	 */
	public function ajax_dismiss_ps_flag() {
		$this->verify_ajax();
		$site_id = isset( $_POST['site_id'] ) ? (int) $_POST['site_id'] : 0;
		if ( $site_id <= 0 ) {
			wp_send_json_error( array( 'message' => __( 'Invalid site.', 'dw-wp-monitor' ) ) );
		}

		DW_WPM_DB::update_site_fields( $site_id, array( 'ps_flagged' => 0 ) );
		wp_send_json_success( array( 'message' => __( 'PageSpeed flag dismissed.', 'dw-wp-monitor' ) ) );
	}

	/**
	 * AJAX: Send a test alert email.
	 */
	public function ajax_send_test_email() {
		$this->verify_ajax();
		$sent = DW_WPM_Notifier::send_test_email();
		if ( $sent ) {
			wp_send_json_success( array( 'message' => __( 'Test email sent! Check your inbox.', 'dw-wp-monitor' ) ) );
		}
		wp_send_json_error( array( 'message' => __( 'Failed to send test email. Check your recipient address and WordPress SMTP configuration.', 'dw-wp-monitor' ) ) );
	}

	/**
	 * AJAX: Send a site's monthly PDF report immediately.
	 */
	public function ajax_send_report() {
		$this->verify_ajax();
		$site_id = isset( $_POST['site_id'] ) ? (int) $_POST['site_id'] : 0;
		$period  = ( isset( $_POST['period'] ) && 'current_month' === $_POST['period'] ) ? 'current_month' : 'last_month';

		$site = DW_WPM_DB::get_site( $site_id );
		if ( ! $site ) {
			wp_send_json_error( array( 'message' => __( 'Site not found.', 'dw-wp-monitor' ) ) );
		}

		$res = DW_WPM_Monthly_Report::send_report_for_site( $site, $period );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}

		wp_send_json_success(
			array(
				'message' => sprintf( 'Monthly PDF report emailed to %s.', $site->report_emails ),
			)
		);
	}

	/**
	 * AJAX: Trigger an on-server backup on a child site.
	 */
	public function ajax_run_backup() {
		$this->verify_ajax();
		$site_id = isset( $_POST['site_id'] ) ? (int) $_POST['site_id'] : 0;
		$site    = DW_WPM_DB::get_site( $site_id );
		if ( ! $site ) {
			wp_send_json_error( array( 'message' => __( 'Site not found.', 'dw-wp-monitor' ) ) );
		}

		$backup = DW_WPM_Backup_Manager::run_for_site( $site );
		if ( is_wp_error( $backup ) ) {
			wp_send_json_error( array( 'message' => $backup->get_error_message() ) );
		}

		wp_send_json_success(
			array(
				'message' => sprintf(
					'Backup created on %s (%s, %s).',
					$site->name,
					size_format( isset( $backup['size'] ) ? (int) $backup['size'] : 0, 1 ),
					! empty( $backup['above_webroot'] ) ? 'above webroot' : 'protected folder'
				),
				'backup'  => $backup,
			)
		);
	}

	/**
	 * AJAX: Fetch list of on-server backups for a child site.
	 */
	public function ajax_list_backups() {
		$this->verify_ajax();
		$site_id = isset( $_POST['site_id'] ) ? (int) $_POST['site_id'] : 0;
		$site    = DW_WPM_DB::get_site( $site_id );
		if ( ! $site ) {
			wp_send_json_error( array( 'message' => __( 'Site not found.', 'dw-wp-monitor' ) ) );
		}

		$res = DW_WPM_Backup_Manager::list_for_site( $site );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}

		$dl_nonce = wp_create_nonce( 'dw_wpm_download_backup_' . (int) $site->id );
		$backups  = isset( $res['backups'] ) && is_array( $res['backups'] ) ? $res['backups'] : array();
		foreach ( $backups as &$b ) {
			$b['size_human']   = size_format( isset( $b['size'] ) ? (int) $b['size'] : 0, 1 );
			$b['download_url'] = add_query_arg(
				array(
					'action'   => 'dw_wpm_download_backup',
					'site_id'  => (int) $site->id,
					'filename' => $b['filename'],
					'_wpnonce' => $dl_nonce,
				),
				admin_url( 'admin-post.php' )
			);
		}

		wp_send_json_success(
			array(
				'above_webroot' => ! empty( $res['above_webroot'] ),
				'backups'       => $backups,
			)
		);
	}

	/**
	 * AJAX: Delete a backup snapshot on a child site.
	 */
	public function ajax_delete_backup() {
		$this->verify_ajax();
		$site_id  = isset( $_POST['site_id'] ) ? (int) $_POST['site_id'] : 0;
		$filename = isset( $_POST['filename'] ) ? sanitize_file_name( wp_unslash( $_POST['filename'] ) ) : '';
		$site     = DW_WPM_DB::get_site( $site_id );
		if ( ! $site || '' === $filename ) {
			wp_send_json_error( array( 'message' => __( 'Invalid site or filename.', 'dw-wp-monitor' ) ) );
		}

		$res = DW_WPM_Backup_Manager::delete_for_site( $site, $filename );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}

		wp_send_json_success( array( 'message' => sprintf( 'Deleted backup %s.', $filename ) ) );
	}

	/**
	 * AJAX: Test off-site S3/R2/B2 bucket connection from Settings.
	 */
	public function ajax_test_s3() {
		$this->verify_ajax();
		$res = DW_WPM_S3_Client::test_connection();
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}
		wp_send_json_success( array( 'message' => __( 'Bucket connection verified! Ready for off-site full backups.', 'dw-wp-monitor' ) ) );
	}

	/**
	 * AJAX: Fetch live S3/R2 bucket storage usage and evaluate quota warning.
	 */
	public function ajax_s3_usage() {
		$this->verify_ajax();
		$force = ! empty( $_POST['force'] );
		$usage = DW_WPM_Offsite_Backup::check_storage_quota( $force );
		if ( is_wp_error( $usage ) ) {
			wp_send_json_error( array( 'message' => $usage->get_error_message() ) );
		}
		if ( empty( $usage ) ) {
			wp_send_json_error( array( 'message' => __( 'Off-site S3/R2 storage is not configured.', 'dw-wp-monitor' ) ) );
		}
		wp_send_json_success(
			array(
				'usage'   => $usage,
				'warn_gb' => (float) DW_WPM_Settings::get( 'offsite_warn_gb', 8.0 ),
			)
		);
	}

	/**
	 * AJAX: Initialize an off-site full backup run for a site.
	 */
	public function ajax_offsite_start() {
		$this->verify_ajax();
		$site_id = isset( $_POST['site_id'] ) ? (int) $_POST['site_id'] : 0;
		$site    = DW_WPM_DB::get_site( $site_id );
		if ( ! $site ) {
			wp_send_json_error( array( 'message' => __( 'Site not found.', 'dw-wp-monitor' ) ) );
		}

		$res = DW_WPM_Offsite_Backup::start_run( $site );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}
		wp_send_json_success( $res );
	}

	/**
	 * AJAX: Execute the next step of an in-flight off-site full backup run.
	 */
	public function ajax_offsite_step() {
		$this->verify_ajax();
		$site_id = isset( $_POST['site_id'] ) ? (int) $_POST['site_id'] : 0;
		$site    = DW_WPM_DB::get_site( $site_id );
		if ( ! $site ) {
			wp_send_json_error( array( 'message' => __( 'Site not found.', 'dw-wp-monitor' ) ) );
		}

		$res = DW_WPM_Offsite_Backup::run_next_step( $site );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}
		wp_send_json_success( $res );
	}

	/**
	 * AJAX: List off-site snapshots for a site from R2/B2/S3.
	 */
	public function ajax_offsite_list() {
		$this->verify_ajax();
		$site_id = isset( $_POST['site_id'] ) ? (int) $_POST['site_id'] : 0;
		$site    = DW_WPM_DB::get_site( $site_id );
		if ( ! $site ) {
			wp_send_json_error( array( 'message' => __( 'Site not found.', 'dw-wp-monitor' ) ) );
		}

		$list = DW_WPM_Offsite_Backup::list_snapshots( $site );
		if ( is_wp_error( $list ) ) {
			wp_send_json_error( array( 'message' => $list->get_error_message() ) );
		}
		wp_send_json_success( array( 'snapshots' => $list ) );
	}

	/**
	 * AJAX: Delete an off-site snapshot from R2/B2/S3.
	 */
	public function ajax_offsite_delete() {
		$this->verify_ajax();
		$site_id     = isset( $_POST['site_id'] ) ? (int) $_POST['site_id'] : 0;
		$snapshot_id = isset( $_POST['snapshot_id'] ) ? sanitize_text_field( wp_unslash( $_POST['snapshot_id'] ) ) : '';
		$site        = DW_WPM_DB::get_site( $site_id );
		if ( ! $site || '' === $snapshot_id ) {
			wp_send_json_error( array( 'message' => __( 'Invalid site or snapshot.', 'dw-wp-monitor' ) ) );
		}

		$res = DW_WPM_Offsite_Backup::delete_snapshot( $site, $snapshot_id );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}
		wp_send_json_success( array( 'message' => sprintf( 'Deleted off-site snapshot %s.', $snapshot_id ) ) );
	}

	/**
	 * AJAX: Generate a one-time dw-restore.php disaster recovery script and return PIN + download URL.
	 */
	public function ajax_generate_restore() {
		$this->verify_ajax();
		$site_id     = isset( $_POST['site_id'] ) ? (int) $_POST['site_id'] : 0;
		$snapshot_id = isset( $_POST['snapshot_id'] ) ? sanitize_text_field( wp_unslash( $_POST['snapshot_id'] ) ) : '';
		$site        = DW_WPM_DB::get_site( $site_id );
		if ( ! $site || '' === $snapshot_id ) {
			wp_send_json_error( array( 'message' => __( 'Invalid site or snapshot.', 'dw-wp-monitor' ) ) );
		}

		$res = DW_WPM_Restore_Generator::generate( $site, $snapshot_id );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}

		try {
			$token = bin2hex( random_bytes( 12 ) );
		} catch ( Exception $e ) {
			$token = strtolower( wp_generate_password( 24, false, false ) );
		}

		set_transient(
			'dw_wpm_restore_dl_' . $token,
			array(
				'code'     => $res['code'],
				'filename' => $res['filename'],
			),
			5 * MINUTE_IN_SECONDS
		);

		$dl_url = add_query_arg(
			array(
				'action'   => 'dw_wpm_download_restore',
				'token'    => $token,
				'_wpnonce' => wp_create_nonce( 'dw_wpm_dl_restore_' . $token ),
			),
			admin_url( 'admin-post.php' )
		);

		wp_send_json_success(
			array(
				'pin'          => $res['pin'],
				'filename'     => $res['filename'],
				'expires_utc'  => gmdate( 'Y-m-d H:i', $res['expires_at'] ) . ' UTC',
				'download_url' => $dl_url,
			)
		);
	}
}
