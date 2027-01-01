<?php
/**
 * Monthly Client Report data collection, PDF generation, and scheduled email delivery.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DW_WPM_Monthly_Report {

	/**
	 * Daily cron handler: send monthly reports within a tight 2-day window starting on
	 * the configured day of month (target_day through target_day + 1) for any active site
	 * with monthly reporting enabled that hasn't been sent this month and existed during
	 * the reporting period.
	 */
	public static function maybe_send_scheduled_reports() {
		if ( ! DW_WPM_Settings::get( 'reports_enabled', true ) ) {
			return;
		}

		$target_day  = max( 1, min( 28, (int) DW_WPM_Settings::get( 'reports_day_of_month', 1 ) ) );
		$current_day = (int) gmdate( 'j' );
		if ( $current_day < $target_day || $current_day > ( $target_day + 1 ) ) {
			return;
		}

		$current_ym = gmdate( 'Y-m' );
		$window     = self::get_period_window( 'last_month' );
		$period_end = strtotime( $window['end_utc'] . ' UTC' );
		$sites      = DW_WPM_DB::get_sites( true );

		foreach ( $sites as $site ) {
			if ( (int) $site->report_enabled !== 1 || empty( $site->report_emails ) ) {
				continue;
			}

			// Skip if already sent during the current calendar month.
			if ( ! empty( $site->report_last_sent_at ) && 0 === strpos( (string) $site->report_last_sent_at, $current_ym ) ) {
				continue;
			}

			// Skip if the site was added after the reporting period ended (prevents blank prior-month reports).
			if ( ! empty( $site->created_at ) ) {
				$created_ts = strtotime( $site->created_at . ' UTC' );
				if ( $created_ts && $period_end && $created_ts > $period_end ) {
					continue;
				}
			}

			self::send_report_for_site( $site, 'last_month' );
		}
	}

	/**
	 * Resolve start/end UTC timestamps and human label for a reporting period.
	 *
	 * @param string $period 'last_month' or 'current_month'.
	 * @return array
	 */
	public static function get_period_window( $period = 'last_month' ) {
		if ( 'current_month' === $period ) {
			$start_ts = strtotime( gmdate( 'Y-m-01 00:00:00' ) . ' UTC' );
			$end_ts   = time();
			$label    = gmdate( 'F Y', $start_ts ) . ' (MTD)';
			$slug     = gmdate( 'Y-m', $start_ts );
		} else {
			$first_this = strtotime( gmdate( 'Y-m-01 00:00:00' ) . ' UTC' );
			$start_ts   = strtotime( '-1 month', $first_this );
			$end_ts     = $first_this - 1;
			$label      = gmdate( 'F Y', $start_ts );
			$slug       = gmdate( 'Y-m', $start_ts );
		}

		return array(
			'start_utc' => gmdate( 'Y-m-d H:i:s', $start_ts ),
			'end_utc'   => gmdate( 'Y-m-d H:i:s', $end_ts ),
			'label'     => $label,
			'slug'      => $slug,
		);
	}

	/**
	 * Collect all structured data needed to render a site's 1-page monthly report.
	 *
	 * @param object $site   Site DB row.
	 * @param string $period 'last_month' or 'current_month'.
	 * @return array
	 */
	public static function collect_data( $site, $period = 'last_month' ) {
		$window    = self::get_period_window( $period );
		$uptime    = DW_WPM_DB::get_uptime_summary_range( $site->id, $window['start_utc'], $window['end_utc'] );
		$pagespeed = DW_WPM_DB::get_pagespeed_summary_range( $site->id, $window['start_utc'], $window['end_utc'] );
		$logs      = DW_WPM_DB::get_activity_logs_range( $site->id, $window['start_utc'], $window['end_utc'] );

		$plugin_updates  = 0;
		$theme_updates   = 0;
		$core_updates    = 0;
		$completed_items = array();
		$backups_by_id   = array();

		foreach ( $logs as $log ) {
			$date_short = gmdate( 'M j', strtotime( $log->created_at . ' UTC' ) );

			if ( 'core_updated' === $log->event_type ) {
				++$core_updates;
				$completed_items[] = array(
					'date'         => $date_short,
					'type'         => 'CORE',
					'summary'      => self::format_update_summary( $log->message ),
					'ok'           => ( 'info' === $log->severity ),
					'status_label' => ( 'info' === $log->severity ) ? 'Verified' : 'Check',
				);
			} elseif ( 'plugin_updated' === $log->event_type ) {
				++$plugin_updates;
				$completed_items[] = array(
					'date'         => $date_short,
					'type'         => 'PLUGIN',
					'summary'      => self::format_update_summary( $log->message ),
					'ok'           => ( 'info' === $log->severity ),
					'status_label' => ( 'info' === $log->severity ) ? 'Verified' : 'Check',
				);
			} elseif ( 'theme_updated' === $log->event_type ) {
				++$theme_updates;
				$completed_items[] = array(
					'date'         => $date_short,
					'type'         => 'THEME',
					'summary'      => self::format_update_summary( $log->message ),
					'ok'           => ( 'info' === $log->severity ),
					'status_label' => ( 'info' === $log->severity ) ? 'Verified' : 'Check',
				);
			} elseif ( 'site_recovered' === $log->event_type ) {
				$completed_items[] = array(
					'date'         => $date_short,
					'type'         => 'UPTIME',
					'summary'      => 'Downtime incident resolved & site verified online',
					'ok'           => true,
					'status_label' => 'Resolved',
				);
			} elseif ( 'offsite_backup_ok' === $log->event_type ) {
				// offsite_backup_ok is only logged after manifest.json is written & verified.
				$details = ! empty( $log->details ) ? json_decode( (string) $log->details, true ) : array();
				$snap_id = is_array( $details ) && ! empty( $details['snapshot_id'] ) ? (string) $details['snapshot_id'] : '';
				if ( '' === $snap_id && preg_match( '/\b([0-9]{4}-[0-9]{2}-[0-9]{2}-[0-9]{6})\b/', (string) $log->message, $m ) ) {
					$snap_id = $m[1];
				}
				if ( '' === $snap_id ) {
					$snap_id = gmdate( 'Y-m-d-His', strtotime( $log->created_at . ' UTC' ) );
				}

				$size_bytes = is_array( $details ) && isset( $details['total_size'] ) ? (int) $details['total_size'] : 0;
				$size_human = $size_bytes > 0 ? size_format( $size_bytes, 1 ) : '';
				if ( '' === $size_human && preg_match( '/\(([^,)]+?)(?:\s+across|\))/', (string) $log->message, $sm ) ) {
					$size_human = trim( $sm[1] );
				}

				$ts = strtotime( $log->created_at . ' UTC' );
				$backups_by_id[ $snap_id ] = array(
					'snapshot_id' => $snap_id,
					'timestamp'   => $ts,
					'date_time'   => gmdate( 'M j, Y H:i', $ts ) . ' UTC',
					'size_bytes'  => $size_bytes,
					'size_human'  => '' !== $size_human ? $size_human : 'Verified',
					'status'      => 'Verified',
				);
			}
		}

		// Also merge live verified S3/R2 snapshots (containing manifest.json) within the reporting window.
		$offsite_enabled = ! empty( $site->offsite_backup_enabled );
		if ( $offsite_enabled && class_exists( 'DW_WPM_S3_Client' ) && DW_WPM_S3_Client::is_configured() ) {
			$s3_snaps = DW_WPM_Offsite_Backup::list_snapshots( $site );
			if ( ! is_wp_error( $s3_snaps ) && is_array( $s3_snaps ) ) {
				$win_start = strtotime( $window['start_utc'] . ' UTC' );
				$win_end   = strtotime( $window['end_utc'] . ' UTC' );
				foreach ( $s3_snaps as $snap ) {
					$snap_ts = strtotime( $snap['created_at'] . ' UTC' );
					if ( $snap_ts < $win_start || $snap_ts > $win_end ) {
						continue;
					}
					$sid = (string) $snap['snapshot_id'];
					if ( ! isset( $backups_by_id[ $sid ] ) ) {
						$backups_by_id[ $sid ] = array(
							'snapshot_id' => $sid,
							'timestamp'   => $snap_ts,
							'date_time'   => gmdate( 'M j, Y H:i', $snap_ts ) . ' UTC',
							'size_bytes'  => (int) $snap['total_size'],
							'size_human'  => (string) $snap['size_human'],
							'status'      => 'Verified',
						);
					}
				}
			}
		}

		$backups = array_values( $backups_by_id );
		usort(
			$backups,
			static function ( $a, $b ) {
				return (int) $b['timestamp'] - (int) $a['timestamp'];
			}
		);

		$ssl_days         = null;
		$ssl_expiry_label = '';
		if ( ! empty( $site->ssl_expiry_at ) ) {
			$ssl_ts           = strtotime( $site->ssl_expiry_at . ' UTC' );
			$ssl_days         = (int) floor( ( $ssl_ts - time() ) / DAY_IN_SECONDS );
			$ssl_expiry_label = 'Exp. ' . gmdate( 'M j, Y', $ssl_ts );
		}

		return array(
			'site_id'             => (int) $site->id,
			'site_name'           => (string) $site->name,
			'site_url'            => (string) $site->url,
			'period_label'        => $window['label'],
			'period_slug'         => $window['slug'],
			'uptime'              => $uptime,
			'pagespeed'           => $pagespeed,
			'updates_summary'     => array(
				'total'   => $core_updates + $plugin_updates + $theme_updates,
				'core'    => $core_updates,
				'plugins' => $plugin_updates,
				'themes'  => $theme_updates,
			),
			'completed_items'     => $completed_items,
			'wp_version'          => (string) $site->wp_version,
			'wp_update_available' => (int) $site->wp_update_available === 1,
			'php_version'         => (string) $site->php_version,
			'active_theme'        => (string) $site->active_theme,
			'ssl_days'            => $ssl_days,
			'ssl_expiry_label'    => $ssl_expiry_label,
			'health_critical'     => (int) $site->health_critical,
			'monitor_uptime'          => ! isset( $site->monitor_uptime ) || (int) $site->monitor_uptime === 1,
			'monitor_sync'            => ! isset( $site->monitor_sync ) || (int) $site->monitor_sync === 1,
			'monitor_pagespeed'       => ! isset( $site->monitor_pagespeed ) || (int) $site->monitor_pagespeed === 1,
			'offsite_backups_enabled' => $offsite_enabled,
			'backup_count'            => count( $backups ),
			'backups'                 => $backups,
			'sender_name'             => (string) DW_WPM_Settings::get( 'reports_sender_name', 'Dave Woodbridge' ),
			'sender_website'      => (string) DW_WPM_Settings::get( 'reports_sender_website', 'davewoodbridge.com' ),
			'footer_note'         => (string) DW_WPM_Settings::get( 'reports_footer_note', 'Questions about this report? Reply directly to this email.' ),
		);
	}

	/**
	 * Clean up internal activity log message for a client-friendly PDF row.
	 *
	 * @param string $msg Raw log message.
	 * @return string
	 */
	private static function format_update_summary( $msg ) {
		// Strip trailing "Post-update HTTP: 200." technical suffix.
		$clean = preg_replace( '/\.\s*Post-update HTTP:\s*\d+\.?$/i', '', (string) $msg );
		// Clean plugin slug like "akismet/akismet.php" -> "akismet".
		$clean = preg_replace( '#Updated plugin ([^/\s]+)/[^\s]+#i', 'Updated plugin $1', $clean );
		return trim( $clean );
	}

	/**
	 * Generate PDF binary for a site.
	 *
	 * @param object $site   Site DB row.
	 * @param string $period 'last_month' or 'current_month'.
	 * @return array { binary, filename, report }
	 */
	public static function build_pdf( $site, $period = 'last_month' ) {
		$report   = self::collect_data( $site, $period );
		$binary   = DW_WPM_PDF_Report::render( $report );
		$slug     = sanitize_title( $site->name );
		$filename = sprintf( '%s-website-care-report-%s.pdf', $slug ? $slug : 'site-' . $site->id, $report['period_slug'] );

		return array(
			'binary'   => $binary,
			'filename' => $filename,
			'report'   => $report,
		);
	}

	/**
	 * Generate and email the monthly PDF report for a single site.
	 *
	 * @param object $site   Site DB row.
	 * @param string $period 'last_month' or 'current_month'.
	 * @return true|WP_Error
	 */
	public static function send_report_for_site( $site, $period = 'last_month' ) {
		$to = array_filter( array_map( 'trim', explode( ',', (string) $site->report_emails ) ) );
		if ( empty( $to ) ) {
			return new WP_Error( 'dw_wpm_no_recipients', __( 'No client report recipient email(s) configured for this site.', 'dw-wp-monitor' ) );
		}

		$built   = self::build_pdf( $site, $period );
		$report  = $built['report'];
		$uploads = wp_upload_dir();
		$dir     = trailingslashit( $uploads['basedir'] ) . 'dw-wpm-reports';

		if ( ! file_exists( $dir ) ) {
			wp_mkdir_p( $dir );
			@file_put_contents( $dir . '/index.php', "<?php // Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents,WordPress.PHP.NoSilencedErrors.Discouraged
			@file_put_contents( $dir . '/.htaccess', "Deny from all\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents,WordPress.PHP.NoSilencedErrors.Discouraged
		}

		$pdf_path = trailingslashit( $dir ) . $built['filename'];
		if ( false === file_put_contents( $pdf_path, $built['binary'] ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			return new WP_Error( 'dw_wpm_pdf_write_failed', __( 'Could not write temporary PDF file for attachment.', 'dw-wp-monitor' ) );
		}

		$headers = array( 'Content-Type: text/html; charset=UTF-8' );
		if ( DW_WPM_Settings::get( 'reports_bcc_admin', true ) ) {
			$admin_emails = array_filter( array_map( 'trim', explode( ',', (string) DW_WPM_Settings::get( 'alerts_email_to', get_option( 'admin_email' ) ) ) ) );
			foreach ( $admin_emails as $bcc ) {
				if ( is_email( $bcc ) && ! in_array( $bcc, $to, true ) ) {
					$headers[] = 'Bcc: ' . $bcc;
				}
			}
		}

		$subject = sprintf( '%s — Monthly Website Care Report (%s)', $site->name, $report['period_label'] );
		$body    = self::build_email_html( $report );

		$sent = wp_mail( $to, $subject, $body, $headers, array( $pdf_path ) );

		// Clean up temporary PDF after sending.
		if ( file_exists( $pdf_path ) ) {
			@unlink( $pdf_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink,WordPress.PHP.NoSilencedErrors.Discouraged
		}

		if ( ! $sent ) {
			DW_WPM_DB::log_activity( $site->id, 'monthly_report_error', 'error', 'Failed to email monthly report (' . $report['period_label'] . ').' );
			return new WP_Error( 'dw_wpm_mail_failed', __( 'wp_mail() failed to send the monthly report.', 'dw-wp-monitor' ) );
		}

		DW_WPM_DB::update_site_fields(
			$site->id,
			array( 'report_last_sent_at' => current_time( 'mysql', true ) )
		);
		DW_WPM_DB::log_activity(
			$site->id,
			'monthly_report_sent',
			'info',
			sprintf( 'Sent monthly PDF report (%s) to %s.', $report['period_label'], implode( ', ', $to ) )
		);

		return true;
	}

	/**
	 * Build a clean branded HTML email body matching davewoodbridge.com's palette.
	 *
	 * @param array $r Report data.
	 * @return string
	 */
	private static function build_email_html( $r ) {
		if ( empty( $r['monitor_uptime'] ) ) {
			$uptime_str = 'Not Tracked';
		} else {
			$uptime_str = null !== $r['uptime']['uptime_pct'] ? number_format( (float) $r['uptime']['uptime_pct'], 2 ) . '%' : 'Monitored';
		}

		$ps_m = isset( $r['pagespeed']['mobile'] ) ? $r['pagespeed']['mobile'] : null;
		if ( empty( $r['monitor_pagespeed'] ) ) {
			$perf_str = 'Not Tracked';
		} else {
			$perf_str = ( $ps_m && null !== $ps_m->performance_score ) ? ( (int) $ps_m->performance_score . '/100' ) : 'Tracked weekly';
		}

		$show_offsite = ! empty( $r['offsite_backups_enabled'] ) || ( ! empty( $r['backup_count'] ) && (int) $r['backup_count'] > 0 );
		$offsite_cell = '';
		if ( $show_offsite ) {
			$offsite_cell = sprintf(
				'<td style="padding:12px 14px;border-left:1px solid #E2E0D8;text-align:center;">
					<div style="font-size:11px;color:#4A524D;text-transform:uppercase;">Off-Site Backups</div>
					<div style="font-size:18px;font-weight:700;color:#2F4F3E;margin-top:2px;">%d</div>
				</td>',
				(int) $r['backup_count']
			);
		}

		return sprintf(
			'<div style="font-family:-apple-system,BlinkMacSystemFont,Segoe UI,Roboto,Helvetica Neue,Arial,sans-serif;background:#F8F7F4;padding:28px 16px;color:#1C1F1D;">
				<div style="max-width:580px;margin:0 auto;background:#FFFFFF;border:1px solid #E2E0D8;border-top:4px solid #2F4F3E;border-radius:8px;padding:28px;">
					<p style="margin:0 0 6px;font-size:12px;font-weight:700;letter-spacing:0.06em;text-transform:uppercase;color:#2F4F3E;">Monthly Website Care Report</p>
					<h1 style="margin:0 0 8px;font-size:20px;color:#1C1F1D;">%s &mdash; %s</h1>
					<p style="margin:0 0 20px;font-size:14px;line-height:1.6;color:#4A524D;">Attached is your 1-page PDF summary of uptime, performance, security, and completed updates for <strong>%s</strong> during <strong>%s</strong>.</p>
					<table style="width:100%%;border-collapse:collapse;margin-bottom:20px;background:#F8F7F4;border-radius:6px;">
						<tr>
							<td style="padding:12px 14px;border-right:1px solid #E2E0D8;text-align:center;">
								<div style="font-size:11px;color:#4A524D;text-transform:uppercase;">Uptime</div>
								<div style="font-size:18px;font-weight:700;color:#2F4F3E;margin-top:2px;">%s</div>
							</td>
							<td style="padding:12px 14px;border-right:1px solid #E2E0D8;text-align:center;">
								<div style="font-size:11px;color:#4A524D;text-transform:uppercase;">Updates Completed</div>
								<div style="font-size:18px;font-weight:700;color:#2F4F3E;margin-top:2px;">%d</div>
							</td>
							<td style="padding:12px 14px;text-align:center;">
								<div style="font-size:11px;color:#4A524D;text-transform:uppercase;">Mobile Speed</div>
								<div style="font-size:18px;font-weight:700;color:#2F4F3E;margin-top:2px;">%s</div>
							</td>
							%s
						</tr>
					</table>
					<p style="margin:0 0 18px;font-size:13px;line-height:1.6;color:#4A524D;">%s</p>
					<hr style="border:none;border-top:1px solid #E2E0D8;margin:18px 0;" />
					<p style="margin:0;font-size:12px;color:#4A524D;"><strong>%s</strong> &middot; %s</p>
				</div>
			</div>',
			esc_html( $r['site_name'] ),
			esc_html( $r['period_label'] ),
			esc_html( $r['site_name'] ),
			esc_html( $r['period_label'] ),
			esc_html( $uptime_str ),
			(int) $r['updates_summary']['total'],
			esc_html( $perf_str ),
			$offsite_cell,
			esc_html( $r['footer_note'] ),
			esc_html( $r['sender_name'] ),
			esc_html( $r['sender_website'] )
		);
	}
}
