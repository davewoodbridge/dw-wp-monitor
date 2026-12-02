<?php
/**
 * Uninstall cleanup for DW WP Monitor Agent.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'dw_wpm_agent_secret_key' );
delete_option( 'dw_wpm_agent_allowed_ips' );
delete_option( 'dw_wpm_agent_last_connected' );
delete_option( 'dw_wpm_agent_last_ip' );
