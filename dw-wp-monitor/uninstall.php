<?php
/**
 * Uninstall cleanup for DW WP Monitor.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

$tables = array(
	$wpdb->prefix . 'dw_wpm_groups',
	$wpdb->prefix . 'dw_wpm_sites',
	$wpdb->prefix . 'dw_wpm_uptime_logs',
	$wpdb->prefix . 'dw_wpm_pagespeed_logs',
	$wpdb->prefix . 'dw_wpm_activity_logs',
);

foreach ( $tables as $table ) {
	$wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
}

delete_option( 'dw_wpm_settings' );
delete_option( 'dw_wpm_db_version' );
delete_option( 'dw_wpm_pagespeed_queue' );
delete_option( 'dw_wpm_backup_queue' );
delete_option( 'dw_wpm_offsite_cron_state' );
delete_option( 'dw_wpm_s3_quota_warning' );

$hooks = array(
	'dw_wpm_cron_uptime',
	'dw_wpm_cron_sync',
	'dw_wpm_cron_pagespeed_weekly',
	'dw_wpm_cron_pagespeed_worker',
	'dw_wpm_cron_prune',
	'dw_wpm_cron_monthly_reports',
	'dw_wpm_cron_backups_weekly',
	'dw_wpm_cron_backups_worker',
	'dw_wpm_cron_offsite_schedule',
	'dw_wpm_cron_offsite_worker',
);
foreach ( $hooks as $hook ) {
	wp_clear_scheduled_hook( $hook );
}
