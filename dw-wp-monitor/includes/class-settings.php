<?php
/**
 * Settings management for DW WP Monitor.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DW_WPM_Settings {

	const OPTION_KEY = 'dw_wpm_settings';

	/**
	 * Return default plugin settings.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'uptime_enabled'            => true,
			'uptime_interval'           => 5, // minutes: 1, 3, 5, 10, 15, 30.
			'uptime_timeout'            => 15, // seconds.
			'uptime_retry_delay'        => 10, // seconds before immediate retry.
			'uptime_fail_threshold'     => 2, // consecutive failures before marking down & alerting.
			'sync_interval'             => 6, // hours: 1, 6, 12, 24.
			'pagespeed_enabled'         => true,
			'pagespeed_api_key'         => '',
			'pagespeed_strategy'        => 'mobile', // mobile, both, desktop.
			'pagespeed_drop_threshold'  => 15, // points drop from previous run.
			'pagespeed_min_score'       => 60, // floor score alert.
			'pagespeed_day'             => 'monday',
			'alerts_email_enabled'      => true,
			'alerts_email_to'           => get_option( 'admin_email', '' ),
			'alerts_on_downtime'        => true,
			'alerts_on_recovery'        => true,
			'alerts_on_pagespeed_drop'  => true,
			'alerts_on_pagespeed_fail'  => true,
			'log_retention_days'        => 60,
			'reports_enabled'           => true,
			'reports_day_of_month'      => 1,
			'reports_bcc_admin'         => true,
			'reports_sender_name'       => 'Dave Woodbridge',
			'reports_sender_website'    => 'davewoodbridge.com',
			'reports_footer_note'       => 'Questions about this report or upcoming site improvements? Simply reply to this email.',
			'backups_enabled'           => true,
			'backups_day'               => 'sunday',
			'backups_include_plugins'   => false,
			'backups_retention_count'   => 4,
			'backups_before_update'     => false,
			'offsite_enabled'           => false,
			'offsite_provider'          => 'r2',
			'offsite_endpoint'          => '',
			'offsite_bucket'            => '',
			'offsite_region'            => 'auto',
			'offsite_access_key'        => '',
			'offsite_secret_key'        => '',
			'offsite_frequency'         => 'weekly',
			'offsite_day'               => 'saturday',
			'offsite_retention_count'   => 2,
			'offsite_limit_gb'          => 10.0,
			'offsite_warn_gb'           => 8.0,
		);
	}

	/**
	 * Ensure default option exists on activation.
	 */
	public static function ensure_defaults() {
		if ( false === get_option( self::OPTION_KEY, false ) ) {
			update_option( self::OPTION_KEY, self::defaults(), false );
		}
	}

	/**
	 * Get all settings merged with defaults.
	 *
	 * @return array
	 */
	public static function get_all() {
		$saved = get_option( self::OPTION_KEY, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		return wp_parse_args( $saved, self::defaults() );
	}

	/**
	 * Get a single setting value.
	 *
	 * @param string $key     Setting key.
	 * @param mixed  $default Optional fallback.
	 * @return mixed
	 */
	public static function get( $key, $default = null ) {
		$all = self::get_all();
		if ( array_key_exists( $key, $all ) ) {
			return $all[ $key ];
		}
		return $default;
	}

	/**
	 * Sanitize and save settings.
	 *
	 * @param array $raw Raw POST data.
	 * @return array Sanitized settings.
	 */
	public static function save( $raw ) {
		$defaults = self::defaults();

		$allowed_uptime_intervals = array( 1, 3, 5, 10, 15, 30 );
		$uptime_interval          = isset( $raw['uptime_interval'] ) ? (int) $raw['uptime_interval'] : $defaults['uptime_interval'];
		if ( ! in_array( $uptime_interval, $allowed_uptime_intervals, true ) ) {
			$uptime_interval = 5;
		}

		$allowed_sync_intervals = array( 1, 6, 12, 24 );
		$sync_interval          = isset( $raw['sync_interval'] ) ? (int) $raw['sync_interval'] : $defaults['sync_interval'];
		if ( ! in_array( $sync_interval, $allowed_sync_intervals, true ) ) {
			$sync_interval = 6;
		}

		$allowed_strategies = array( 'mobile', 'both', 'desktop' );
		$strategy           = isset( $raw['pagespeed_strategy'] ) ? sanitize_key( $raw['pagespeed_strategy'] ) : 'mobile';
		if ( ! in_array( $strategy, $allowed_strategies, true ) ) {
			$strategy = 'mobile';
		}

		$allowed_days = array( 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday' );
		$ps_day       = isset( $raw['pagespeed_day'] ) ? sanitize_key( $raw['pagespeed_day'] ) : 'monday';
		if ( ! in_array( $ps_day, $allowed_days, true ) ) {
			$ps_day = 'monday';
		}

		$backup_day = isset( $raw['backups_day'] ) ? sanitize_key( $raw['backups_day'] ) : 'sunday';
		if ( ! in_array( $backup_day, $allowed_days, true ) ) {
			$backup_day = 'sunday';
		}

		$offsite_day = isset( $raw['offsite_day'] ) ? sanitize_key( $raw['offsite_day'] ) : 'saturday';
		if ( ! in_array( $offsite_day, $allowed_days, true ) ) {
			$offsite_day = 'saturday';
		}

		$offsite_provider = isset( $raw['offsite_provider'] ) ? sanitize_key( $raw['offsite_provider'] ) : 'r2';
		if ( ! in_array( $offsite_provider, array( 'r2', 'b2', 's3' ), true ) ) {
			$offsite_provider = 'r2';
		}

		$offsite_freq = isset( $raw['offsite_frequency'] ) ? sanitize_key( $raw['offsite_frequency'] ) : 'weekly';
		if ( ! in_array( $offsite_freq, array( 'weekly', 'monthly' ), true ) ) {
			$offsite_freq = 'weekly';
		}

		// Preserve existing encrypted S3 secret key if left blank on save.
		$existing_all   = self::get_all();
		$new_secret_raw = isset( $raw['offsite_secret_key'] ) ? trim( (string) $raw['offsite_secret_key'] ) : '';
		$offsite_secret = '' !== $new_secret_raw
			? DW_WPM_Crypto::encrypt( $new_secret_raw )
			: ( isset( $existing_all['offsite_secret_key'] ) ? (string) $existing_all['offsite_secret_key'] : '' );

		// Sanitize comma-separated email list.
		$emails_raw = isset( $raw['alerts_email_to'] ) ? (string) $raw['alerts_email_to'] : '';
		$emails     = array();
		foreach ( explode( ',', $emails_raw ) as $email ) {
			$clean = sanitize_email( trim( $email ) );
			if ( is_email( $clean ) ) {
				$emails[] = $clean;
			}
		}

		$clean = array(
			'uptime_enabled'            => ! empty( $raw['uptime_enabled'] ),
			'uptime_interval'           => $uptime_interval,
			'uptime_timeout'            => max( 5, min( 45, isset( $raw['uptime_timeout'] ) ? (int) $raw['uptime_timeout'] : 15 ) ),
			'uptime_retry_delay'        => max( 0, min( 30, isset( $raw['uptime_retry_delay'] ) ? (int) $raw['uptime_retry_delay'] : 10 ) ),
			'uptime_fail_threshold'     => max( 1, min( 5, isset( $raw['uptime_fail_threshold'] ) ? (int) $raw['uptime_fail_threshold'] : 2 ) ),
			'sync_interval'             => $sync_interval,
			'pagespeed_enabled'         => ! empty( $raw['pagespeed_enabled'] ),
			'pagespeed_api_key'         => isset( $raw['pagespeed_api_key'] ) ? sanitize_text_field( trim( $raw['pagespeed_api_key'] ) ) : '',
			'pagespeed_strategy'        => $strategy,
			'pagespeed_drop_threshold'  => max( 5, min( 50, isset( $raw['pagespeed_drop_threshold'] ) ? (int) $raw['pagespeed_drop_threshold'] : 15 ) ),
			'pagespeed_min_score'       => max( 10, min( 95, isset( $raw['pagespeed_min_score'] ) ? (int) $raw['pagespeed_min_score'] : 60 ) ),
			'pagespeed_day'             => $ps_day,
			'alerts_email_enabled'      => ! empty( $raw['alerts_email_enabled'] ),
			'alerts_email_to'           => implode( ', ', $emails ),
			'alerts_on_downtime'        => ! empty( $raw['alerts_on_downtime'] ),
			'alerts_on_recovery'        => ! empty( $raw['alerts_on_recovery'] ),
			'alerts_on_pagespeed_drop'  => ! empty( $raw['alerts_on_pagespeed_drop'] ),
			'alerts_on_pagespeed_fail'  => ! empty( $raw['alerts_on_pagespeed_fail'] ),
			'log_retention_days'        => max( 7, min( 365, isset( $raw['log_retention_days'] ) ? (int) $raw['log_retention_days'] : 60 ) ),
			'reports_enabled'           => ! empty( $raw['reports_enabled'] ),
			'reports_day_of_month'      => max( 1, min( 28, isset( $raw['reports_day_of_month'] ) ? (int) $raw['reports_day_of_month'] : 1 ) ),
			'reports_bcc_admin'         => ! empty( $raw['reports_bcc_admin'] ),
			'reports_sender_name'       => isset( $raw['reports_sender_name'] ) ? sanitize_text_field( $raw['reports_sender_name'] ) : $defaults['reports_sender_name'],
			'reports_sender_website'    => isset( $raw['reports_sender_website'] ) ? sanitize_text_field( $raw['reports_sender_website'] ) : $defaults['reports_sender_website'],
			'reports_footer_note'       => isset( $raw['reports_footer_note'] ) ? sanitize_text_field( $raw['reports_footer_note'] ) : $defaults['reports_footer_note'],
			'backups_enabled'           => ! empty( $raw['backups_enabled'] ),
			'backups_day'               => $backup_day,
			'backups_include_plugins'   => ! empty( $raw['backups_include_plugins'] ),
			'backups_retention_count'   => max( 1, min( 20, isset( $raw['backups_retention_count'] ) ? (int) $raw['backups_retention_count'] : 4 ) ),
			'backups_before_update'     => ! empty( $raw['backups_before_update'] ),
			'offsite_enabled'           => ! empty( $raw['offsite_enabled'] ),
			'offsite_provider'          => $offsite_provider,
			'offsite_endpoint'          => isset( $raw['offsite_endpoint'] ) ? esc_url_raw( trim( (string) $raw['offsite_endpoint'] ) ) : '',
			'offsite_bucket'            => isset( $raw['offsite_bucket'] ) ? sanitize_text_field( trim( (string) $raw['offsite_bucket'] ) ) : '',
			'offsite_region'            => isset( $raw['offsite_region'] ) ? sanitize_text_field( trim( (string) $raw['offsite_region'] ) ) : 'auto',
			'offsite_access_key'        => isset( $raw['offsite_access_key'] ) ? sanitize_text_field( trim( (string) $raw['offsite_access_key'] ) ) : '',
			'offsite_secret_key'        => $offsite_secret,
			'offsite_frequency'         => $offsite_freq,
			'offsite_day'               => $offsite_day,
			'offsite_retention_count'   => max( 1, min( 12, isset( $raw['offsite_retention_count'] ) ? (int) $raw['offsite_retention_count'] : 2 ) ),
			'offsite_limit_gb'          => max( 1.0, min( 10000.0, isset( $raw['offsite_limit_gb'] ) ? (float) $raw['offsite_limit_gb'] : 10.0 ) ),
			'offsite_warn_gb'           => max( 0.5, min( 10000.0, isset( $raw['offsite_warn_gb'] ) ? (float) $raw['offsite_warn_gb'] : 8.0 ) ),
		);

		update_option( self::OPTION_KEY, $clean, false );

		// Reschedule cron jobs to reflect updated intervals.
		DW_WPM_Cron::reschedule_all();

		return $clean;
	}
}
