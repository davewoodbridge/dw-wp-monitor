<?php
/**
 * Plugin Name: DW WP Monitor
 * Plugin URI:  https://github.com/davewoodbridge/dw-wp-monitor
 * Update URI:  https://github.com/davewoodbridge/dw-wp-monitor
 * Description: Centralized WordPress management, uptime monitoring, PageSpeed Insights tracking, and remote plugin updates for SOGC and client sites.
 * Version:     1.5.0
 * Author:      Dave Woodbridge
 * Author URI:  https://davewoodbridge.com
 * License:     GPL-2.0-or-later
 * Text Domain: dw-wp-monitor
 * Requires at least: 6.0
 * Requires PHP: 7.4
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'DW_WPM_VERSION', '1.5.0' );
define( 'DW_WPM_DB_VERSION', '1.5.0' );
define( 'DW_WPM_DIR', plugin_dir_path( __FILE__ ) );
define( 'DW_WPM_URL', plugin_dir_url( __FILE__ ) );

require_once DW_WPM_DIR . 'includes/class-crypto.php';
require_once DW_WPM_DIR . 'includes/class-settings.php';
require_once DW_WPM_DIR . 'includes/class-db.php';
require_once DW_WPM_DIR . 'includes/class-agent-client.php';
require_once DW_WPM_DIR . 'includes/class-notifier.php';
require_once DW_WPM_DIR . 'includes/class-uptime-monitor.php';
require_once DW_WPM_DIR . 'includes/class-pagespeed.php';
require_once DW_WPM_DIR . 'includes/class-pdf-report.php';
require_once DW_WPM_DIR . 'includes/class-monthly-report.php';
require_once DW_WPM_DIR . 'includes/class-backup-manager.php';
require_once DW_WPM_DIR . 'includes/class-s3-client.php';
require_once DW_WPM_DIR . 'includes/class-offsite-backup.php';
require_once DW_WPM_DIR . 'includes/class-restore-generator.php';
require_once DW_WPM_DIR . 'includes/class-cron.php';
require_once DW_WPM_DIR . 'includes/class-admin.php';
require_once DW_WPM_DIR . 'includes/class-github-updater.php';

/**
 * Plugin activation: install database tables, seed default groups/settings, schedule cron jobs.
 */
function dw_wpm_activate() {
	DW_WPM_DB::install();
	DW_WPM_Settings::ensure_defaults();
	DW_WPM_Cron::schedule_all();
}
register_activation_hook( __FILE__, 'dw_wpm_activate' );

/**
 * Plugin deactivation: unschedule cron jobs (keep data intact until uninstall).
 */
function dw_wpm_deactivate() {
	DW_WPM_Cron::clear_all();
}
register_deactivation_hook( __FILE__, 'dw_wpm_deactivate' );

/**
 * Initialize plugin hooks.
 */
function dw_wpm_init() {
	if ( get_option( 'dw_wpm_db_version' ) !== DW_WPM_DB_VERSION ) {
		DW_WPM_DB::install();
		DW_WPM_Cron::schedule_all();
	}

	DW_WPM_Cron::init();

	$updater = new DW_WPM_GitHub_Updater( __FILE__ );
	$updater->init();

	if ( is_admin() ) {
		$admin = new DW_WPM_Admin();
		$admin->init();
	}
}
add_action( 'plugins_loaded', 'dw_wpm_init' );
