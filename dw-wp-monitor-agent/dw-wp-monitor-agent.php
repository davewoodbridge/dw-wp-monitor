<?php
/**
 * Plugin Name: DW WP Monitor Agent
 * Plugin URI:  https://github.com/davewoodbridge/dw-wp-monitor
 * Update URI:  https://github.com/davewoodbridge/dw-wp-monitor
 * Description: Lightweight companion agent for DW WP Monitor. Exposes authenticated REST endpoints for site health telemetry and remote plugin updates.
 * Version:     1.5.2
 * Author:      Dave Woodbridge
 * Author URI:  https://davewoodbridge.com
 * License:     GPL-2.0-or-later
 * Text Domain: dw-wp-monitor-agent
 * Requires at least: 6.0
 * Requires PHP: 7.4
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'DW_WPM_AGENT_VERSION', '1.5.2' );
define( 'DW_WPM_AGENT_DIR', plugin_dir_path( __FILE__ ) );
define( 'DW_WPM_AGENT_URL', plugin_dir_url( __FILE__ ) );

require_once DW_WPM_AGENT_DIR . 'includes/class-auth.php';
require_once DW_WPM_AGENT_DIR . 'includes/class-upgrader-skin.php';
require_once DW_WPM_AGENT_DIR . 'includes/class-backup.php';
require_once DW_WPM_AGENT_DIR . 'includes/class-full-backup.php';
require_once DW_WPM_AGENT_DIR . 'includes/class-rest-controller.php';
require_once DW_WPM_AGENT_DIR . 'includes/class-admin.php';
require_once DW_WPM_AGENT_DIR . 'includes/class-github-updater.php';

/**
 * Plugin activation: ensure a cryptographically random secret key exists.
 */
function dw_wpm_agent_activate() {
	if ( ! get_option( 'dw_wpm_agent_secret_key' ) ) {
		update_option( 'dw_wpm_agent_secret_key', DW_WPM_Agent_Auth::generate_secret_key(), false );
	}
}
register_activation_hook( __FILE__, 'dw_wpm_agent_activate' );

/**
 * Bootstrap plugin components.
 */
function dw_wpm_agent_init() {
	$rest_controller = new DW_WPM_Agent_REST_Controller();
	add_action( 'rest_api_init', array( $rest_controller, 'register_routes' ) );

	$updater = new DW_WPM_Agent_GitHub_Updater( __FILE__ );
	$updater->init();

	if ( is_admin() ) {
		$admin = new DW_WPM_Agent_Admin();
		$admin->init();
	}
}
add_action( 'plugins_loaded', 'dw_wpm_agent_init' );
