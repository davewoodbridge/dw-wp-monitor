<?php
/**
 * Database schema and data access layer for DW WP Monitor.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DW_WPM_DB {

	/**
	 * Table name helper.
	 *
	 * @param string $name Short table name.
	 * @return string
	 */
	public static function table( $name ) {
		global $wpdb;
		return $wpdb->prefix . 'dw_wpm_' . $name;
	}

	/**
	 * Create/update custom tables and seed default site groups.
	 */
	public static function install() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset_collate = $wpdb->get_charset_collate();

		$groups_table    = self::table( 'groups' );
		$sites_table     = self::table( 'sites' );
		$uptime_table    = self::table( 'uptime_logs' );
		$pagespeed_table = self::table( 'pagespeed_logs' );
		$activity_table  = self::table( 'activity_logs' );

		$sql_groups = "CREATE TABLE {$groups_table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			name VARCHAR(100) NOT NULL,
			slug VARCHAR(100) NOT NULL,
			color VARCHAR(20) NOT NULL DEFAULT '#1d4ed8',
			sort_order INT NOT NULL DEFAULT 0,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			UNIQUE KEY slug (slug)
		) {$charset_collate};";

		$sql_sites = "CREATE TABLE {$sites_table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			group_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			name VARCHAR(190) NOT NULL,
			url VARCHAR(255) NOT NULL,
			api_key TEXT NOT NULL,
			notes TEXT NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'unknown',
			consecutive_failures INT NOT NULL DEFAULT 0,
			last_http_code INT NOT NULL DEFAULT 0,
			last_response_ms INT NOT NULL DEFAULT 0,
			last_ping_at DATETIME NULL,
			ssl_expiry_at DATETIME NULL,
			wp_version VARCHAR(30) NOT NULL DEFAULT '',
			wp_update_available TINYINT(1) NOT NULL DEFAULT 0,
			wp_latest_version VARCHAR(30) NOT NULL DEFAULT '',
			php_version VARCHAR(30) NOT NULL DEFAULT '',
			mysql_version VARCHAR(50) NOT NULL DEFAULT '',
			active_theme VARCHAR(150) NOT NULL DEFAULT '',
			theme_updates_count INT NOT NULL DEFAULT 0,
			plugin_updates_count INT NOT NULL DEFAULT 0,
			plugins_total INT NOT NULL DEFAULT 0,
			plugins_active INT NOT NULL DEFAULT 0,
			wp_debug TINYINT(1) NOT NULL DEFAULT 0,
			blog_public TINYINT(1) NOT NULL DEFAULT 1,
			health_critical INT NOT NULL DEFAULT 0,
			status_payload LONGTEXT NULL,
			last_sync_at DATETIME NULL,
			ps_mobile_score INT NULL,
			ps_mobile_prev_score INT NULL,
			ps_desktop_score INT NULL,
			ps_desktop_prev_score INT NULL,
			ps_last_run_at DATETIME NULL,
			ps_status VARCHAR(20) NOT NULL DEFAULT 'pending',
			ps_last_error TEXT NULL,
			ps_flagged TINYINT(1) NOT NULL DEFAULT 0,
			report_enabled TINYINT(1) NOT NULL DEFAULT 0,
			report_emails TEXT NULL,
			report_last_sent_at DATETIME NULL,
			last_backup_at DATETIME NULL,
			last_backup_size BIGINT UNSIGNED NOT NULL DEFAULT 0,
			offsite_backup_enabled TINYINT(1) NOT NULL DEFAULT 0,
			last_offsite_backup_at DATETIME NULL,
			last_offsite_backup_size BIGINT UNSIGNED NOT NULL DEFAULT 0,
			monitor_uptime TINYINT(1) NOT NULL DEFAULT 1,
			monitor_sync TINYINT(1) NOT NULL DEFAULT 1,
			monitor_pagespeed TINYINT(1) NOT NULL DEFAULT 1,
			is_active TINYINT(1) NOT NULL DEFAULT 1,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY group_id (group_id),
			KEY status (status),
			KEY is_active (is_active)
		) {$charset_collate};";

		$sql_uptime = "CREATE TABLE {$uptime_table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			site_id BIGINT UNSIGNED NOT NULL,
			status VARCHAR(20) NOT NULL,
			http_code INT NOT NULL DEFAULT 0,
			response_ms INT NOT NULL DEFAULT 0,
			error_message VARCHAR(255) NOT NULL DEFAULT '',
			checked_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY site_checked (site_id, checked_at)
		) {$charset_collate};";

		$sql_pagespeed = "CREATE TABLE {$pagespeed_table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			site_id BIGINT UNSIGNED NOT NULL,
			strategy VARCHAR(20) NOT NULL DEFAULT 'mobile',
			performance_score INT NULL,
			accessibility_score INT NULL,
			best_practices_score INT NULL,
			seo_score INT NULL,
			lcp_ms INT NULL,
			cls DECIMAL(6,3) NULL,
			tbt_ms INT NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'ok',
			error_message TEXT NULL,
			checked_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY site_strategy_checked (site_id, strategy, checked_at)
		) {$charset_collate};";

		$sql_activity = "CREATE TABLE {$activity_table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			site_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			event_type VARCHAR(50) NOT NULL,
			severity VARCHAR(20) NOT NULL DEFAULT 'info',
			message VARCHAR(255) NOT NULL,
			details TEXT NULL,
			created_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY site_created (site_id, created_at)
		) {$charset_collate};";

		$prev_db_ver = (string) get_option( 'dw_wpm_db_version', '' );

		dbDelta( $sql_groups );
		dbDelta( $sql_sites );
		dbDelta( $sql_uptime );
		dbDelta( $sql_pagespeed );
		dbDelta( $sql_activity );

		// Migrate previously paused sites (is_active = 0) so all three granular toggles start off.
		if ( '' !== $prev_db_ver && version_compare( $prev_db_ver, '1.3.0', '<' ) ) {
			$wpdb->query(
				"UPDATE {$sites_table} SET monitor_uptime = 0, monitor_sync = 0, monitor_pagespeed = 0 WHERE is_active = 0" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			);
		}

		update_option( 'dw_wpm_db_version', DW_WPM_DB_VERSION, false );

		// Seed default groups if empty: SOGC and Clients.
		$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$groups_table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( 0 === $count ) {
			self::create_group( 'SOGC', '#1d4ed8', 1 );
			self::create_group( 'Clients', '#0f766e', 2 );
		}
	}

	/**
	 * Groups CRUD.
	 */
	public static function get_groups() {
		global $wpdb;
		$table = self::table( 'groups' );
		return $wpdb->get_results( "SELECT * FROM {$table} ORDER BY sort_order ASC, name ASC" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	public static function get_group( $id ) {
		global $wpdb;
		$table = self::table( 'groups' );
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	public static function create_group( $name, $color = '#1d4ed8', $sort_order = 10 ) {
		global $wpdb;
		$table = self::table( 'groups' );
		$name  = sanitize_text_field( $name );
		$slug  = sanitize_title( $name );
		$color = sanitize_hex_color( $color ) ? sanitize_hex_color( $color ) : '#1d4ed8';

		if ( '' === $name || '' === $slug ) {
			return false;
		}

		// Ensure unique slug.
		$base_slug = $slug;
		$i         = 2;
		while ( $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE slug = %s", $slug ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$slug = $base_slug . '-' . $i;
			++$i;
		}

		$inserted = $wpdb->insert(
			$table,
			array(
				'name'       => $name,
				'slug'       => $slug,
				'color'      => $color,
				'sort_order' => (int) $sort_order,
				'created_at' => current_time( 'mysql', true ),
			),
			array( '%s', '%s', '%s', '%d', '%s' )
		);

		return $inserted ? (int) $wpdb->insert_id : false;
	}

	public static function update_group( $id, $name, $color ) {
		global $wpdb;
		$table = self::table( 'groups' );
		$color = sanitize_hex_color( $color ) ? sanitize_hex_color( $color ) : '#1d4ed8';

		return (bool) $wpdb->update(
			$table,
			array(
				'name'  => sanitize_text_field( $name ),
				'color' => $color,
			),
			array( 'id' => (int) $id ),
			array( '%s', '%s' ),
			array( '%d' )
		);
	}

	public static function delete_group( $id ) {
		global $wpdb;
		$id           = (int) $id;
		$groups_table = self::table( 'groups' );
		$sites_table  = self::table( 'sites' );

		// Reassign sites in this group to the first remaining group (or 0).
		$fallback_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$groups_table} WHERE id != %d ORDER BY sort_order ASC, id ASC LIMIT 1", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->update(
			$sites_table,
			array( 'group_id' => $fallback_id ),
			array( 'group_id' => $id ),
			array( '%d' ),
			array( '%d' )
		);

		return (bool) $wpdb->delete( $groups_table, array( 'id' => $id ), array( '%d' ) );
	}

	/**
	 * Sites CRUD.
	 */
	public static function get_sites( $only_active = false ) {
		global $wpdb;
		$sites_table  = self::table( 'sites' );
		$groups_table = self::table( 'groups' );
		$where        = $only_active ? 'WHERE s.is_active = 1' : '';

		return $wpdb->get_results(
			"SELECT s.*, g.name AS group_name, g.slug AS group_slug, g.color AS group_color, g.sort_order AS group_sort
			 FROM {$sites_table} s
			 LEFT JOIN {$groups_table} g ON s.group_id = g.id
			 {$where}
			 ORDER BY COALESCE(g.sort_order, 999) ASC, g.name ASC, s.name ASC" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
	}

	public static function get_site( $id ) {
		global $wpdb;
		$sites_table  = self::table( 'sites' );
		$groups_table = self::table( 'groups' );

		return $wpdb->get_row(
			$wpdb->prepare(
				"SELECT s.*, g.name AS group_name, g.slug AS group_slug, g.color AS group_color
				 FROM {$sites_table} s
				 LEFT JOIN {$groups_table} g ON s.group_id = g.id
				 WHERE s.id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				(int) $id
			)
		);
	}

	public static function save_site( $data, $site_id = 0 ) {
		global $wpdb;
		$table = self::table( 'sites' );

		$url = isset( $data['url'] ) ? esc_url_raw( trim( $data['url'] ) ) : '';
		$url = untrailingslashit( $url );

		// Sanitize comma-separated client report emails.
		$report_emails_clean = array();
		if ( ! empty( $data['report_emails'] ) ) {
			foreach ( explode( ',', (string) $data['report_emails'] ) as $em ) {
				$clean_em = sanitize_email( trim( $em ) );
				if ( is_email( $clean_em ) ) {
					$report_emails_clean[] = $clean_em;
				}
			}
		}

		$mon_uptime    = ! empty( $data['monitor_uptime'] ) ? 1 : 0;
		$mon_sync      = ! empty( $data['monitor_sync'] ) ? 1 : 0;
		$mon_pagespeed = ! empty( $data['monitor_pagespeed'] ) ? 1 : 0;
		$is_active     = ( $mon_uptime || $mon_sync || $mon_pagespeed ) ? 1 : 0;

		$fields = array(
			'group_id'          => isset( $data['group_id'] ) ? (int) $data['group_id'] : 0,
			'name'              => isset( $data['name'] ) ? sanitize_text_field( $data['name'] ) : '',
			'url'               => $url,
			'notes'             => isset( $data['notes'] ) ? sanitize_textarea_field( $data['notes'] ) : '',
			'report_enabled'         => ! empty( $data['report_enabled'] ) ? 1 : 0,
			'report_emails'          => implode( ', ', $report_emails_clean ),
			'offsite_backup_enabled' => ! empty( $data['offsite_backup_enabled'] ) ? 1 : 0,
			'monitor_uptime'         => $mon_uptime,
			'monitor_sync'      => $mon_sync,
			'monitor_pagespeed' => $mon_pagespeed,
			'is_active'         => $is_active,
			'updated_at'        => current_time( 'mysql', true ),
		);

		if ( ! empty( $data['api_key'] ) ) {
			$fields['api_key'] = DW_WPM_Crypto::encrypt( trim( (string) $data['api_key'] ) );
		}

		if ( $site_id > 0 ) {
			$wpdb->update( $table, $fields, array( 'id' => (int) $site_id ) );
			return (int) $site_id;
		}

		if ( ! isset( $fields['api_key'] ) ) {
			$fields['api_key'] = '';
		}
		$fields['created_at'] = current_time( 'mysql', true );
		$inserted             = $wpdb->insert( $table, $fields );
		return $inserted ? (int) $wpdb->insert_id : false;
	}

	public static function update_site_fields( $site_id, $fields ) {
		global $wpdb;
		$table                = self::table( 'sites' );
		$fields['updated_at'] = current_time( 'mysql', true );
		return (bool) $wpdb->update( $table, $fields, array( 'id' => (int) $site_id ) );
	}

	public static function delete_site( $site_id ) {
		global $wpdb;
		$site_id = (int) $site_id;

		$wpdb->delete( self::table( 'uptime_logs' ), array( 'site_id' => $site_id ), array( '%d' ) );
		$wpdb->delete( self::table( 'pagespeed_logs' ), array( 'site_id' => $site_id ), array( '%d' ) );
		$wpdb->delete( self::table( 'activity_logs' ), array( 'site_id' => $site_id ), array( '%d' ) );

		return (bool) $wpdb->delete( self::table( 'sites' ), array( 'id' => $site_id ), array( '%d' ) );
	}

	/**
	 * Logs helpers.
	 */
	public static function log_uptime( $site_id, $status, $http_code, $response_ms, $error_message = '' ) {
		global $wpdb;
		$wpdb->insert(
			self::table( 'uptime_logs' ),
			array(
				'site_id'       => (int) $site_id,
				'status'        => sanitize_key( $status ),
				'http_code'     => (int) $http_code,
				'response_ms'   => (int) $response_ms,
				'error_message' => substr( sanitize_text_field( $error_message ), 0, 255 ),
				'checked_at'    => current_time( 'mysql', true ),
			),
			array( '%d', '%s', '%d', '%d', '%s', '%s' )
		);
	}

	public static function get_uptime_logs( $site_id, $limit = 30 ) {
		global $wpdb;
		$table = self::table( 'uptime_logs' );
		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE site_id = %d ORDER BY checked_at DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				(int) $site_id,
				(int) $limit
			)
		);
	}

	/**
	 * Calculate uptime percentage over the past N days.
	 *
	 * @param int $site_id Site ID.
	 * @param int $days    Number of days.
	 * @return float|null
	 */
	public static function get_uptime_percentage( $site_id, $days = 7 ) {
		global $wpdb;
		$table = self::table( 'uptime_logs' );
		$since = gmdate( 'Y-m-d H:i:s', time() - ( (int) $days * DAY_IN_SECONDS ) );

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(*) AS total, SUM(CASE WHEN status = 'up' THEN 1 ELSE 0 END) AS up_count
				 FROM {$table}
				 WHERE site_id = %d AND checked_at >= %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				(int) $site_id,
				$since
			)
		);

		if ( ! $row || (int) $row->total === 0 ) {
			return null;
		}

		return round( ( (int) $row->up_count / (int) $row->total ) * 100, 2 );
	}

	public static function log_pagespeed( $data ) {
		global $wpdb;
		$wpdb->insert(
			self::table( 'pagespeed_logs' ),
			array(
				'site_id'              => (int) $data['site_id'],
				'strategy'             => sanitize_key( $data['strategy'] ),
				'performance_score'    => isset( $data['performance_score'] ) ? $data['performance_score'] : null,
				'accessibility_score'  => isset( $data['accessibility_score'] ) ? $data['accessibility_score'] : null,
				'best_practices_score' => isset( $data['best_practices_score'] ) ? $data['best_practices_score'] : null,
				'seo_score'            => isset( $data['seo_score'] ) ? $data['seo_score'] : null,
				'lcp_ms'               => isset( $data['lcp_ms'] ) ? $data['lcp_ms'] : null,
				'cls'                  => isset( $data['cls'] ) ? $data['cls'] : null,
				'tbt_ms'               => isset( $data['tbt_ms'] ) ? $data['tbt_ms'] : null,
				'status'               => sanitize_key( $data['status'] ),
				'error_message'        => isset( $data['error_message'] ) ? sanitize_text_field( $data['error_message'] ) : '',
				'checked_at'           => current_time( 'mysql', true ),
			)
		);
	}

	public static function get_pagespeed_logs( $site_id, $limit = 20 ) {
		global $wpdb;
		$table = self::table( 'pagespeed_logs' );
		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE site_id = %d ORDER BY checked_at DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				(int) $site_id,
				(int) $limit
			)
		);
	}

	/**
	 * Fetch the most recent successful PageSpeed log per site and strategy.
	 *
	 * @return array Map of [ site_id => [ 'mobile' => object, 'desktop' => object ] ].
	 */
	public static function get_latest_pagespeed_map() {
		global $wpdb;
		$table = self::table( 'pagespeed_logs' );

		$rows = $wpdb->get_results(
			"SELECT p.*
			 FROM {$table} p
			 INNER JOIN (
				SELECT site_id, strategy, MAX(id) AS max_id
				FROM {$table}
				WHERE status = 'ok'
				GROUP BY site_id, strategy
			 ) latest ON p.id = latest.max_id" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);

		$map = array();
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$map[ (int) $row->site_id ][ $row->strategy ] = $row;
			}
		}
		return $map;
	}

	public static function log_activity( $site_id, $event_type, $severity, $message, $details = '' ) {
		global $wpdb;
		$wpdb->insert(
			self::table( 'activity_logs' ),
			array(
				'site_id'    => (int) $site_id,
				'event_type' => sanitize_key( $event_type ),
				'severity'   => sanitize_key( $severity ),
				'message'    => substr( sanitize_text_field( $message ), 0, 255 ),
				'details'    => is_string( $details ) ? $details : wp_json_encode( $details ),
				'created_at' => current_time( 'mysql', true ),
			),
			array( '%d', '%s', '%s', '%s', '%s', '%s' )
		);
	}

	public static function get_activity_logs( $site_id = 0, $limit = 30 ) {
		global $wpdb;
		$table = self::table( 'activity_logs' );
		if ( $site_id > 0 ) {
			return $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM {$table} WHERE site_id = %d ORDER BY created_at DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					(int) $site_id,
					(int) $limit
				)
			);
		}
		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} ORDER BY created_at DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				(int) $limit
			)
		);
	}

	/**
	 * Prune old logs according to retention setting.
	 */
	public static function prune_logs() {
		global $wpdb;
		$days   = (int) DW_WPM_Settings::get( 'log_retention_days', 60 );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( $days * DAY_IN_SECONDS ) );

		$uptime_table   = self::table( 'uptime_logs' );
		$ps_table       = self::table( 'pagespeed_logs' );
		$activity_table = self::table( 'activity_logs' );

		$wpdb->query( $wpdb->prepare( "DELETE FROM {$uptime_table} WHERE checked_at < %s", $cutoff ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$ps_table} WHERE checked_at < %s", $cutoff ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$activity_table} WHERE created_at < %s", $cutoff ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Count active alerts (down sites + flagged PageSpeed sites).
	 *
	 * @return int
	 */
	public static function get_alert_count() {
		global $wpdb;
		$table = self::table( 'sites' );
		return (int) $wpdb->get_var(
			"SELECT COUNT(*) FROM {$table}
			 WHERE (monitor_uptime = 1 AND status = 'down')
			    OR (monitor_pagespeed = 1 AND ps_flagged = 1)" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
	}

	/**
	 * Uptime summary metrics for a site over a UTC date range.
	 *
	 * @param int    $site_id   Site ID.
	 * @param string $start_utc Start MySQL DATETIME (UTC).
	 * @param string $end_utc   End MySQL DATETIME (UTC).
	 * @return array
	 */
	public static function get_uptime_summary_range( $site_id, $start_utc, $end_utc ) {
		global $wpdb;
		$table = self::table( 'uptime_logs' );

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(*) AS total,
				        SUM(CASE WHEN status = 'up' THEN 1 ELSE 0 END) AS up_count,
				        SUM(CASE WHEN status = 'down' THEN 1 ELSE 0 END) AS down_count,
				        AVG(CASE WHEN status = 'up' AND response_ms > 0 THEN response_ms ELSE NULL END) AS avg_ms
				 FROM {$table}
				 WHERE site_id = %d AND checked_at >= %s AND checked_at <= %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				(int) $site_id,
				$start_utc,
				$end_utc
			)
		);

		$total = $row ? (int) $row->total : 0;
		$up    = $row ? (int) $row->up_count : 0;
		$down  = $row ? (int) $row->down_count : 0;
		$avg   = ( $row && null !== $row->avg_ms ) ? (int) round( (float) $row->avg_ms ) : 0;

		return array(
			'total'      => $total,
			'up_count'   => $up,
			'down_count' => $down,
			'uptime_pct' => $total > 0 ? round( ( $up / $total ) * 100, 2 ) : null,
			'avg_ms'     => $avg,
		);
	}

	/**
	 * Latest successful PageSpeed scan per strategy within a UTC date range (falls back to latest overall).
	 *
	 * @param int    $site_id   Site ID.
	 * @param string $start_utc Start MySQL DATETIME (UTC).
	 * @param string $end_utc   End MySQL DATETIME (UTC).
	 * @return array
	 */
	public static function get_pagespeed_summary_range( $site_id, $start_utc, $end_utc ) {
		global $wpdb;
		$table  = self::table( 'pagespeed_logs' );
		$result = array();

		foreach ( array( 'mobile', 'desktop' ) as $strategy ) {
			$row = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT * FROM {$table}
					 WHERE site_id = %d AND strategy = %s AND status = 'ok' AND checked_at >= %s AND checked_at <= %s
					 ORDER BY checked_at DESC LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					(int) $site_id,
					$strategy,
					$start_utc,
					$end_utc
				)
			);

			if ( ! $row ) {
				$row = $wpdb->get_row(
					$wpdb->prepare(
						"SELECT * FROM {$table}
						 WHERE site_id = %d AND strategy = %s AND status = 'ok'
						 ORDER BY checked_at DESC LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
						(int) $site_id,
						$strategy
					)
				);
			}

			if ( $row ) {
				$result[ $strategy ] = $row;
			}
		}

		return $result;
	}

	/**
	 * Fetch activity logs for a site within a UTC date range.
	 *
	 * @param int    $site_id   Site ID.
	 * @param string $start_utc Start MySQL DATETIME (UTC).
	 * @param string $end_utc   End MySQL DATETIME (UTC).
	 * @return array
	 */
	public static function get_activity_logs_range( $site_id, $start_utc, $end_utc ) {
		global $wpdb;
		$table = self::table( 'activity_logs' );

		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table}
				 WHERE site_id = %d AND created_at >= %s AND created_at <= %s
				 ORDER BY created_at DESC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				(int) $site_id,
				$start_utc,
				$end_utc
			)
		);
	}
}
