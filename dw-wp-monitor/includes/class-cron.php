<?php
/**
 * WP-Cron scheduling for uptime checks, telemetry sync, weekly PageSpeed, and log pruning.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DW_WPM_Cron {

	/**
	 * Register cron intervals and event callbacks.
	 */
	public static function init() {
		add_filter( 'cron_schedules', array( __CLASS__, 'register_schedules' ) );

		add_action( 'dw_wpm_cron_uptime', array( 'DW_WPM_Uptime_Monitor', 'check_all' ) );
		add_action( 'dw_wpm_cron_sync', array( __CLASS__, 'run_sync_all' ) );
		add_action( 'dw_wpm_cron_pagespeed_weekly', array( 'DW_WPM_PageSpeed', 'start_weekly_queue' ) );
		add_action( 'dw_wpm_cron_pagespeed_worker', array( 'DW_WPM_PageSpeed', 'process_next_in_queue' ) );
		add_action( 'dw_wpm_cron_prune', array( 'DW_WPM_DB', 'prune_logs' ) );
		add_action( 'dw_wpm_cron_prune', array( 'DW_WPM_Offsite_Backup', 'prune_all_orphans' ) );
		add_action( 'dw_wpm_cron_monthly_reports', array( 'DW_WPM_Monthly_Report', 'maybe_send_scheduled_reports' ) );
		add_action( 'dw_wpm_cron_backups_weekly', array( 'DW_WPM_Backup_Manager', 'start_weekly_queue' ) );
		add_action( 'dw_wpm_cron_backups_worker', array( 'DW_WPM_Backup_Manager', 'process_next_in_queue' ) );
		add_action( 'dw_wpm_cron_offsite_schedule', array( 'DW_WPM_Offsite_Backup', 'start_scheduled_queue' ) );
		add_action( 'dw_wpm_cron_offsite_worker', array( 'DW_WPM_Offsite_Backup', 'process_cron_tick' ) );
	}

	/**
	 * Register custom WP-Cron schedules.
	 *
	 * @param array $schedules Existing schedules.
	 * @return array
	 */
	public static function register_schedules( $schedules ) {
		$schedules['dw_wpm_1min'] = array(
			'interval' => 60,
			'display'  => __( 'Every 1 Minute (DW WP Monitor)', 'dw-wp-monitor' ),
		);
		$schedules['dw_wpm_3min'] = array(
			'interval' => 180,
			'display'  => __( 'Every 3 Minutes (DW WP Monitor)', 'dw-wp-monitor' ),
		);
		$schedules['dw_wpm_5min'] = array(
			'interval' => 300,
			'display'  => __( 'Every 5 Minutes (DW WP Monitor)', 'dw-wp-monitor' ),
		);
		$schedules['dw_wpm_10min'] = array(
			'interval' => 600,
			'display'  => __( 'Every 10 Minutes (DW WP Monitor)', 'dw-wp-monitor' ),
		);
		$schedules['dw_wpm_15min'] = array(
			'interval' => 900,
			'display'  => __( 'Every 15 Minutes (DW WP Monitor)', 'dw-wp-monitor' ),
		);
		$schedules['dw_wpm_30min'] = array(
			'interval' => 1800,
			'display'  => __( 'Every 30 Minutes (DW WP Monitor)', 'dw-wp-monitor' ),
		);
		$schedules['dw_wpm_6hours'] = array(
			'interval' => 6 * HOUR_IN_SECONDS,
			'display'  => __( 'Every 6 Hours (DW WP Monitor)', 'dw-wp-monitor' ),
		);
		$schedules['dw_wpm_12hours'] = array(
			'interval' => 12 * HOUR_IN_SECONDS,
			'display'  => __( 'Every 12 Hours (DW WP Monitor)', 'dw-wp-monitor' ),
		);
		$schedules['dw_wpm_monthly'] = array(
			'interval' => 30 * DAY_IN_SECONDS,
			'display'  => __( 'Monthly (DW WP Monitor)', 'dw-wp-monitor' ),
		);
		return $schedules;
	}

	/**
	 * Schedule all recurring cron jobs based on current settings.
	 */
	public static function schedule_all() {
		// Ensure custom schedules are registered before scheduling.
		add_filter( 'cron_schedules', array( __CLASS__, 'register_schedules' ) );

		// 1. Uptime monitor.
		if ( DW_WPM_Settings::get( 'uptime_enabled', true ) ) {
			$mins     = (int) DW_WPM_Settings::get( 'uptime_interval', 5 );
			$schedule = 'dw_wpm_' . $mins . 'min';
			if ( ! wp_next_scheduled( 'dw_wpm_cron_uptime' ) ) {
				wp_schedule_event( time() + 60, $schedule, 'dw_wpm_cron_uptime' );
			}
		}

		// 2. Telemetry sync.
		$sync_hours    = (int) DW_WPM_Settings::get( 'sync_interval', 6 );
		$sync_schedule = 'dw_wpm_6hours';
		if ( 1 === $sync_hours ) {
			$sync_schedule = 'hourly';
		} elseif ( 12 === $sync_hours ) {
			$sync_schedule = 'dw_wpm_12hours';
		} elseif ( 24 === $sync_hours ) {
			$sync_schedule = 'daily';
		}
		if ( ! wp_next_scheduled( 'dw_wpm_cron_sync' ) ) {
			wp_schedule_event( time() + 120, $sync_schedule, 'dw_wpm_cron_sync' );
		}

		// 3. Weekly PageSpeed Insights scan.
		if ( DW_WPM_Settings::get( 'pagespeed_enabled', true ) ) {
			if ( ! wp_next_scheduled( 'dw_wpm_cron_pagespeed_weekly' ) ) {
				$day       = (string) DW_WPM_Settings::get( 'pagespeed_day', 'monday' );
				$next_ts   = strtotime( 'next ' . $day . ' 04:00:00 UTC' );
				if ( ! $next_ts ) {
					$next_ts = time() + WEEK_IN_SECONDS;
				}
				wp_schedule_event( $next_ts, 'weekly', 'dw_wpm_cron_pagespeed_weekly' );
			}
		}

		// 4. Daily log pruning.
		if ( ! wp_next_scheduled( 'dw_wpm_cron_prune' ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', 'dw_wpm_cron_prune' );
		}

		// 5. Daily check for scheduled monthly client PDF reports.
		if ( DW_WPM_Settings::get( 'reports_enabled', true ) ) {
			if ( ! wp_next_scheduled( 'dw_wpm_cron_monthly_reports' ) ) {
				$next_morning = strtotime( 'tomorrow 12:00:00 UTC' );
				wp_schedule_event( $next_morning ? $next_morning : ( time() + HOUR_IN_SECONDS ), 'daily', 'dw_wpm_cron_monthly_reports' );
			}
		}

		// 6. Weekly staggered on-server backups.
		if ( DW_WPM_Settings::get( 'backups_enabled', true ) ) {
			if ( ! wp_next_scheduled( 'dw_wpm_cron_backups_weekly' ) ) {
				$b_day   = (string) DW_WPM_Settings::get( 'backups_day', 'sunday' );
				$next_ts = strtotime( 'next ' . $b_day . ' 03:00:00 UTC' );
				if ( ! $next_ts ) {
					$next_ts = time() + WEEK_IN_SECONDS;
				}
				wp_schedule_event( $next_ts, 'weekly', 'dw_wpm_cron_backups_weekly' );
			}
		}

		// 7. Scheduled off-site full backups (R2 / B2 / S3).
		if ( DW_WPM_Settings::get( 'offsite_enabled', false ) && DW_WPM_S3_Client::is_configured() ) {
			if ( ! wp_next_scheduled( 'dw_wpm_cron_offsite_schedule' ) ) {
				$o_day  = (string) DW_WPM_Settings::get( 'offsite_day', 'saturday' );
				$o_freq = ( 'monthly' === DW_WPM_Settings::get( 'offsite_frequency', 'weekly' ) ) ? 'dw_wpm_monthly' : 'weekly';
				$next_o = strtotime( 'next ' . $o_day . ' 02:00:00 UTC' );
				if ( ! $next_o ) {
					$next_o = time() + WEEK_IN_SECONDS;
				}
				wp_schedule_event( $next_o, $o_freq, 'dw_wpm_cron_offsite_schedule' );
			}
		}
	}

	/**
	 * Clear all plugin cron events.
	 */
	public static function clear_all() {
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
	}

	/**
	 * Clear and re-schedule cron events when settings change.
	 */
	public static function reschedule_all() {
		self::clear_all();
		self::schedule_all();
	}

	/**
	 * Sync telemetry for all active sites.
	 */
	public static function run_sync_all() {
		$sites = DW_WPM_DB::get_sites( true );
		foreach ( $sites as $site ) {
			if ( isset( $site->monitor_sync ) && (int) $site->monitor_sync !== 1 ) {
				continue;
			}
			DW_WPM_Agent_Client::sync_site( $site );
		}
	}
}
