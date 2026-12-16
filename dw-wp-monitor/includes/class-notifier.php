<?php
/**
 * Email and dashboard alert notifications for DW WP Monitor.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DW_WPM_Notifier {

	/**
	 * Send an email alert if email notifications are enabled.
	 *
	 * @param string $subject Email subject.
	 * @param string $body    HTML email body.
	 * @return bool
	 */
	public static function send_email( $subject, $body ) {
		if ( ! DW_WPM_Settings::get( 'alerts_email_enabled', true ) ) {
			return false;
		}

		$to_raw = (string) DW_WPM_Settings::get( 'alerts_email_to', get_option( 'admin_email' ) );
		$to     = array_filter( array_map( 'trim', explode( ',', $to_raw ) ) );
		if ( empty( $to ) ) {
			return false;
		}

		$headers = array( 'Content-Type: text/html; charset=UTF-8' );
		$wrapped = self::wrap_html_template( $subject, $body );

		return (bool) wp_mail( $to, '[DW WP Monitor] ' . $subject, $wrapped, $headers );
	}

	/**
	 * Send downtime alert.
	 *
	 * @param object $site  Site row.
	 * @param int    $code  HTTP status code.
	 * @param string $error Error details.
	 */
	public static function notify_downtime( $site, $code, $error ) {
		if ( ! DW_WPM_Settings::get( 'alerts_on_downtime', true ) ) {
			return;
		}

		$detail_url = admin_url( 'admin.php?page=dw-wpm-site&site_id=' . (int) $site->id );
		$subject    = sprintf( 'SITE DOWN: %s', $site->name );
		$body       = sprintf(
			'<p><strong style="color:#b91c1c;">%s</strong> appears to be unreachable.</p>
			<ul>
				<li><strong>URL:</strong> <a href="%s">%s</a></li>
				<li><strong>Group:</strong> %s</li>
				<li><strong>HTTP Code:</strong> %s</li>
				<li><strong>Details:</strong> %s</li>
				<li><strong>Checked At:</strong> %s UTC</li>
			</ul>
			<p><a href="%s">Open in DW WP Monitor</a></p>',
			esc_html( $site->name ),
			esc_url( $site->url ),
			esc_html( $site->url ),
			esc_html( $site->group_name ? $site->group_name : 'Unassigned' ),
			esc_html( $code ? (string) $code : 'No response' ),
			esc_html( $error ? $error : 'Connection failed' ),
			esc_html( current_time( 'mysql', true ) ),
			esc_url( $detail_url )
		);

		self::send_email( $subject, $body );
	}

	/**
	 * Send recovery alert when a down site comes back up.
	 *
	 * @param object $site        Site row.
	 * @param int    $response_ms Response time in ms.
	 */
	public static function notify_recovery( $site, $response_ms ) {
		if ( ! DW_WPM_Settings::get( 'alerts_on_recovery', true ) ) {
			return;
		}

		$detail_url = admin_url( 'admin.php?page=dw-wpm-site&site_id=' . (int) $site->id );
		$subject    = sprintf( 'RECOVERED: %s is back online', $site->name );
		$body       = sprintf(
			'<p><strong style="color:#15803d;">%s</strong> is back online and responding normally.</p>
			<ul>
				<li><strong>URL:</strong> <a href="%s">%s</a></li>
				<li><strong>Response Time:</strong> %d ms</li>
				<li><strong>Recovered At:</strong> %s UTC</li>
			</ul>
			<p><a href="%s">Open in DW WP Monitor</a></p>',
			esc_html( $site->name ),
			esc_url( $site->url ),
			esc_html( $site->url ),
			(int) $response_ms,
			esc_html( current_time( 'mysql', true ) ),
			esc_url( $detail_url )
		);

		self::send_email( $subject, $body );
	}

	/**
	 * Send PageSpeed drop alert.
	 *
	 * @param object   $site       Site row.
	 * @param string   $strategy   mobile|desktop.
	 * @param int      $new_score  Current performance score.
	 * @param int|null $prev_score Previous performance score.
	 * @param string   $reason     Explanation of drop/floor trigger.
	 */
	public static function notify_pagespeed_drop( $site, $strategy, $new_score, $prev_score, $reason ) {
		if ( ! DW_WPM_Settings::get( 'alerts_on_pagespeed_drop', true ) ) {
			return;
		}

		$detail_url = admin_url( 'admin.php?page=dw-wpm-site&site_id=' . (int) $site->id );
		$subject    = sprintf( 'PageSpeed Alert (%s): %s scored %d', ucfirst( $strategy ), $site->name, (int) $new_score );
		$prev_text  = null !== $prev_score ? (string) $prev_score : 'N/A';

		$body = sprintf(
			'<p><strong>%s</strong> triggered a PageSpeed alert during its %s assessment.</p>
			<ul>
				<li><strong>URL:</strong> <a href="%s">%s</a></li>
				<li><strong>Strategy:</strong> %s</li>
				<li><strong>New Performance Score:</strong> <strong style="color:#b91c1c;">%d / 100</strong></li>
				<li><strong>Previous Score:</strong> %s</li>
				<li><strong>Reason:</strong> %s</li>
			</ul>
			<p><a href="%s">Inspect PageSpeed History</a></p>',
			esc_html( $site->name ),
			esc_html( ucfirst( $strategy ) ),
			esc_url( $site->url ),
			esc_html( $site->url ),
			esc_html( ucfirst( $strategy ) ),
			(int) $new_score,
			esc_html( $prev_text ),
			esc_html( $reason ),
			esc_url( $detail_url )
		);

		self::send_email( $subject, $body );
	}

	/**
	 * Send PageSpeed API failure alert.
	 *
	 * @param object $site     Site row.
	 * @param string $strategy mobile|desktop.
	 * @param string $error    Error message.
	 */
	public static function notify_pagespeed_fail( $site, $strategy, $error ) {
		if ( ! DW_WPM_Settings::get( 'alerts_on_pagespeed_fail', true ) ) {
			return;
		}

		$detail_url = admin_url( 'admin.php?page=dw-wpm-site&site_id=' . (int) $site->id );
		$subject    = sprintf( 'PageSpeed Scan Failed: %s (%s)', $site->name, ucfirst( $strategy ) );
		$body       = sprintf(
			'<p>The weekly PageSpeed Insights scan failed for <strong>%s</strong>.</p>
			<ul>
				<li><strong>URL:</strong> <a href="%s">%s</a></li>
				<li><strong>Strategy:</strong> %s</li>
				<li><strong>Error:</strong> %s</li>
				<li><strong>Time:</strong> %s UTC</li>
			</ul>
			<p><a href="%s">Inspect in DW WP Monitor</a></p>',
			esc_html( $site->name ),
			esc_url( $site->url ),
			esc_html( $site->url ),
			esc_html( ucfirst( $strategy ) ),
			esc_html( $error ),
			esc_html( current_time( 'mysql', true ) ),
			esc_url( $detail_url )
		);

		self::send_email( $subject, $body );
	}

	/**
	 * Send an off-site S3/R2 storage quota warning email.
	 *
	 * @param array $usage Bucket usage summary from DW_WPM_S3_Client::get_bucket_usage().
	 * @param float $warn_gb Warning threshold in GB.
	 */
	public static function notify_storage_warning( $usage, $warn_gb ) {
		$settings_url = admin_url( 'admin.php?page=dw-wpm-settings' );
		$subject      = sprintf(
			'Off-Site Storage Alert: %.2f GB / %.0f GB used (%.1f%%)',
			(float) $usage['total_gb'],
			(float) $usage['limit_gb'],
			(float) $usage['percent_used']
		);

		$rows = '';
		if ( ! empty( $usage['by_site'] ) && is_array( $usage['by_site'] ) ) {
			foreach ( array_slice( $usage['by_site'], 0, 10 ) as $s ) {
				$rows .= sprintf(
					'<li><code>%s</code>: <strong>%s</strong> (%d files)</li>',
					esc_html( $s['prefix'] ),
					esc_html( $s['size_human'] ),
					(int) $s['objects']
				);
			}
		}

		$body = sprintf(
			'<p>Your off-site backup bucket is approaching its <strong>%.1f GB</strong> limit (warning threshold: %.1f GB).</p>
			<ul>
				<li><strong>Current Usage:</strong> <strong style="color:#b91c1c;">%s (%.2f GB / %.1f GB &mdash; %.1f%%)</strong></li>
				<li><strong>Total Objects:</strong> %d</li>
				<li><strong>Checked At:</strong> %s UTC</li>
			</ul>
			%s
			<p>You can reduce retention count or delete older snapshots in <a href="%s">DW WP Monitor Settings</a>.</p>',
			(float) $usage['limit_gb'],
			(float) $warn_gb,
			esc_html( $usage['total_human'] ),
			(float) $usage['total_gb'],
			(float) $usage['limit_gb'],
			(float) $usage['percent_used'],
			(int) $usage['object_count'],
			esc_html( $usage['checked_at'] ),
			$rows ? '<p><strong>Largest Sites in Bucket:</strong></p><ul>' . $rows . '</ul>' : '',
			esc_url( $settings_url )
		);

		self::send_email( $subject, $body );
	}

	/**
	 * Send a test email from the Settings page.
	 *
	 * @return bool
	 */
	public static function send_test_email() {
		$to_raw = (string) DW_WPM_Settings::get( 'alerts_email_to', get_option( 'admin_email' ) );
		$to     = array_filter( array_map( 'trim', explode( ',', $to_raw ) ) );
		if ( empty( $to ) ) {
			return false;
		}

		$subject = 'Test Notification';
		$body    = '<p>This is a test notification from <strong>DW WP Monitor</strong> on ' . esc_html( home_url() ) . '.</p><p>Your email alerts are configured and working.</p>';
		$headers = array( 'Content-Type: text/html; charset=UTF-8' );

		return (bool) wp_mail( $to, '[DW WP Monitor] ' . $subject, self::wrap_html_template( $subject, $body ), $headers );
	}

	/**
	 * Wrap HTML content in a clean email container.
	 *
	 * @param string $title Heading.
	 * @param string $body  Inner HTML.
	 * @return string
	 */
	private static function wrap_html_template( $title, $body ) {
		return sprintf(
			'<div style="font-family:-apple-system,BlinkMacSystemFont,Segoe UI,Roboto,sans-serif;max-width:600px;margin:0 auto;padding:24px;background:#f8fafc;color:#0f172a;">
				<div style="background:#ffffff;border:1px solid #e2e8f0;border-radius:8px;padding:24px;">
					<h2 style="margin-top:0;font-size:18px;color:#0f172a;">%s</h2>
					%s
					<hr style="border:none;border-top:1px solid #e2e8f0;margin:20px 0;" />
					<p style="font-size:12px;color:#64748b;margin:0;">Sent by DW WP Monitor (%s)</p>
				</div>
			</div>',
			esc_html( $title ),
			$body,
			esc_html( home_url() )
		);
	}
}
