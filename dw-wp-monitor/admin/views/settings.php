<?php
/**
 * DW WP Monitor Settings view.
 *
 * @var array $settings
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$next_uptime    = wp_next_scheduled( 'dw_wpm_cron_uptime' );
$next_sync      = wp_next_scheduled( 'dw_wpm_cron_sync' );
$next_pagespeed = wp_next_scheduled( 'dw_wpm_cron_pagespeed_weekly' );
$next_backup    = wp_next_scheduled( 'dw_wpm_cron_backups_weekly' );
$next_offsite   = wp_next_scheduled( 'dw_wpm_cron_offsite_schedule' );
?>
<div class="wrap dw-wpm-wrap">
	<h1><?php esc_html_e( 'DW WP Monitor Settings', 'dw-wp-monitor' ); ?></h1>
	<p class="dw-wpm-subtitle"><?php esc_html_e( 'Configure uptime pinging, telemetry sync intervals, weekly PageSpeed Insights API assessments, and email alerts.', 'dw-wp-monitor' ); ?></p>

	<div id="dw-wpm-toast-container" aria-live="polite"></div>

	<?php if ( isset( $_GET['updated'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
		<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Settings saved and cron schedules updated.', 'dw-wp-monitor' ); ?></p></div>
	<?php endif; ?>

	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="dw_wpm_save_settings" />
		<?php wp_nonce_field( 'dw_wpm_save_settings' ); ?>

		<!-- Uptime Monitoring -->
		<div class="dw-wpm-card">
			<h2><?php esc_html_e( 'Uptime Monitoring', 'dw-wp-monitor' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Enable Uptime Pings', 'dw-wp-monitor' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="uptime_enabled" value="1" <?php checked( ! empty( $settings['uptime_enabled'] ) ); ?> />
							<?php esc_html_e( 'Automatically ping all active sites on schedule', 'dw-wp-monitor' ); ?>
						</label>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="uptime_interval"><?php esc_html_e( 'Ping Interval', 'dw-wp-monitor' ); ?></label></th>
					<td>
						<select name="uptime_interval" id="uptime_interval">
							<?php foreach ( array( 1, 3, 5, 10, 15, 30 ) as $mins ) : ?>
								<option value="<?php echo (int) $mins; ?>" <?php selected( (int) $settings['uptime_interval'], $mins ); ?>>
									<?php echo esc_html( sprintf( _n( 'Every %d minute', 'Every %d minutes', $mins, 'dw-wp-monitor' ), $mins ) ); ?>
								</option>
							<?php endforeach; ?>
						</select>
						<?php if ( $next_uptime ) : ?>
							<p class="description"><?php echo esc_html( 'Next scheduled ping: ' . gmdate( 'Y-m-d H:i:s', $next_uptime ) . ' UTC' ); ?></p>
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="uptime_timeout"><?php esc_html_e( 'Request Timeout (seconds)', 'dw-wp-monitor' ); ?></label></th>
					<td><input type="number" id="uptime_timeout" name="uptime_timeout" min="5" max="45" value="<?php echo (int) $settings['uptime_timeout']; ?>" class="small-text" /></td>
				</tr>
				<tr>
					<th scope="row"><label for="uptime_retry_delay"><?php esc_html_e( 'Retry Delay on Failure (seconds)', 'dw-wp-monitor' ); ?></label></th>
					<td>
						<input type="number" id="uptime_retry_delay" name="uptime_retry_delay" min="0" max="30" value="<?php echo (int) $settings['uptime_retry_delay']; ?>" class="small-text" />
						<p class="description"><?php esc_html_e( 'Wait this many seconds and immediately re-ping before recording a failure (reduces false alarms).', 'dw-wp-monitor' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="uptime_fail_threshold"><?php esc_html_e( 'Consecutive Failures Before Alert', 'dw-wp-monitor' ); ?></label></th>
					<td>
						<input type="number" id="uptime_fail_threshold" name="uptime_fail_threshold" min="1" max="5" value="<?php echo (int) $settings['uptime_fail_threshold']; ?>" class="small-text" />
						<p class="description"><?php esc_html_e( 'Recommended: 2 consecutive failed intervals before marking DOWN and emailing.', 'dw-wp-monitor' ); ?></p>
					</td>
				</tr>
			</table>

			<div class="dw-cron-tip">
				<strong><?php esc_html_e( 'Tip for Reliable Sub-5-Minute Uptime Pings:', 'dw-wp-monitor' ); ?></strong>
				<?php esc_html_e( 'WordPress WP-Cron only fires when your site receives a visit. For guaranteed pinging every few minutes, add a real server cron job (via cPanel/hosting cron or an external cron service):', 'dw-wp-monitor' ); ?>
				<code>*/1 * * * * curl -s <?php echo esc_html( site_url( 'wp-cron.php?doing_wp_cron' ) ); ?> &gt; /dev/null 2&gt;&amp;1</code>
			</div>
		</div>

		<!-- Telemetry Sync -->
		<div class="dw-wpm-card">
			<h2><?php esc_html_e( 'WordPress Telemetry Sync', 'dw-wp-monitor' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="sync_interval"><?php esc_html_e( 'Automatic Sync Frequency', 'dw-wp-monitor' ); ?></label></th>
					<td>
						<select name="sync_interval" id="sync_interval">
							<option value="1" <?php selected( (int) $settings['sync_interval'], 1 ); ?>><?php esc_html_e( 'Every 1 hour', 'dw-wp-monitor' ); ?></option>
							<option value="6" <?php selected( (int) $settings['sync_interval'], 6 ); ?>><?php esc_html_e( 'Every 6 hours (Recommended)', 'dw-wp-monitor' ); ?></option>
							<option value="12" <?php selected( (int) $settings['sync_interval'], 12 ); ?>><?php esc_html_e( 'Every 12 hours', 'dw-wp-monitor' ); ?></option>
							<option value="24" <?php selected( (int) $settings['sync_interval'], 24 ); ?>><?php esc_html_e( 'Once daily', 'dw-wp-monitor' ); ?></option>
						</select>
						<?php if ( $next_sync ) : ?>
							<p class="description"><?php echo esc_html( 'Next scheduled sync: ' . gmdate( 'Y-m-d H:i:s', $next_sync ) . ' UTC' ); ?></p>
						<?php endif; ?>
					</td>
				</tr>
			</table>
		</div>

		<!-- PageSpeed Insights -->
		<div class="dw-wpm-card">
			<h2><?php esc_html_e( 'Weekly PageSpeed Insights Assessment', 'dw-wp-monitor' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Enable Weekly PageSpeed', 'dw-wp-monitor' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="pagespeed_enabled" value="1" <?php checked( ! empty( $settings['pagespeed_enabled'] ) ); ?> />
							<?php esc_html_e( 'Run a staggered weekly PageSpeed Insights scan across all active sites', 'dw-wp-monitor' ); ?>
						</label>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="pagespeed_api_key"><?php esc_html_e( 'Google PageSpeed API Key', 'dw-wp-monitor' ); ?></label></th>
					<td>
						<input type="password" id="pagespeed_api_key" name="pagespeed_api_key" value="<?php echo esc_attr( $settings['pagespeed_api_key'] ); ?>" class="regular-text code" autocomplete="off" />
						<p class="description"><?php esc_html_e( 'Strongly recommended to avoid anonymous quota errors. Create a free key in Google Cloud Console with the PageSpeed Insights API enabled.', 'dw-wp-monitor' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="pagespeed_strategy"><?php esc_html_e( 'Audit Strategy', 'dw-wp-monitor' ); ?></label></th>
					<td>
						<select name="pagespeed_strategy" id="pagespeed_strategy">
							<option value="mobile" <?php selected( $settings['pagespeed_strategy'], 'mobile' ); ?>><?php esc_html_e( 'Mobile Only (Default)', 'dw-wp-monitor' ); ?></option>
							<option value="both" <?php selected( $settings['pagespeed_strategy'], 'both' ); ?>><?php esc_html_e( 'Mobile + Desktop', 'dw-wp-monitor' ); ?></option>
							<option value="desktop" <?php selected( $settings['pagespeed_strategy'], 'desktop' ); ?>><?php esc_html_e( 'Desktop Only', 'dw-wp-monitor' ); ?></option>
						</select>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="pagespeed_day"><?php esc_html_e( 'Weekly Scan Day (04:00 UTC)', 'dw-wp-monitor' ); ?></label></th>
					<td>
						<select name="pagespeed_day" id="pagespeed_day">
							<?php foreach ( array( 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday' ) as $day ) : ?>
								<option value="<?php echo esc_attr( $day ); ?>" <?php selected( $settings['pagespeed_day'], $day ); ?>><?php echo esc_html( ucfirst( $day ) ); ?></option>
							<?php endforeach; ?>
						</select>
						<?php if ( $next_pagespeed ) : ?>
							<p class="description"><?php echo esc_html( 'Next weekly run: ' . gmdate( 'Y-m-d H:i:s', $next_pagespeed ) . ' UTC' ); ?></p>
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="pagespeed_drop_threshold"><?php esc_html_e( 'Significant Drop Threshold (points)', 'dw-wp-monitor' ); ?></label></th>
					<td>
						<input type="number" id="pagespeed_drop_threshold" name="pagespeed_drop_threshold" min="5" max="50" value="<?php echo (int) $settings['pagespeed_drop_threshold']; ?>" class="small-text" />
						<p class="description"><?php esc_html_e( 'Flag and notify if performance score drops by this many points or more compared to the previous scan.', 'dw-wp-monitor' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="pagespeed_min_score"><?php esc_html_e( 'Minimum Performance Floor', 'dw-wp-monitor' ); ?></label></th>
					<td>
						<input type="number" id="pagespeed_min_score" name="pagespeed_min_score" min="10" max="95" value="<?php echo (int) $settings['pagespeed_min_score']; ?>" class="small-text" />
						<p class="description"><?php esc_html_e( 'Flag and notify if performance score falls below this number.', 'dw-wp-monitor' ); ?></p>
					</td>
				</tr>
			</table>
		</div>

		<!-- Notifications -->
		<div class="dw-wpm-card">
			<h2><?php esc_html_e( 'Email Notifications & Alerts', 'dw-wp-monitor' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Enable Email Alerts', 'dw-wp-monitor' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="alerts_email_enabled" value="1" <?php checked( ! empty( $settings['alerts_email_enabled'] ) ); ?> />
							<?php esc_html_e( 'Send email notifications via wp_mail()', 'dw-wp-monitor' ); ?>
						</label>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="alerts_email_to"><?php esc_html_e( 'Recipient Email(s)', 'dw-wp-monitor' ); ?></label></th>
					<td>
						<input type="text" id="alerts_email_to" name="alerts_email_to" value="<?php echo esc_attr( $settings['alerts_email_to'] ); ?>" class="regular-text" />
						<button type="button" class="button button-secondary" id="dw-wpm-send-test-email" style="margin-left: 6px;"><?php esc_html_e( 'Send Test Email', 'dw-wp-monitor' ); ?></button>
						<p class="description"><?php esc_html_e( 'Separate multiple email addresses with commas. Save settings before testing a newly added address.', 'dw-wp-monitor' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Alert Triggers', 'dw-wp-monitor' ); ?></th>
					<td>
						<fieldset>
							<label style="display:block;margin-bottom:6px;">
								<input type="checkbox" name="alerts_on_downtime" value="1" <?php checked( ! empty( $settings['alerts_on_downtime'] ) ); ?> />
								<?php esc_html_e( 'Site goes DOWN', 'dw-wp-monitor' ); ?>
							</label>
							<label style="display:block;margin-bottom:6px;">
								<input type="checkbox" name="alerts_on_recovery" value="1" <?php checked( ! empty( $settings['alerts_on_recovery'] ) ); ?> />
								<?php esc_html_e( 'Site RECOVERS back online', 'dw-wp-monitor' ); ?>
							</label>
							<label style="display:block;margin-bottom:6px;">
								<input type="checkbox" name="alerts_on_pagespeed_drop" value="1" <?php checked( ! empty( $settings['alerts_on_pagespeed_drop'] ) ); ?> />
								<?php esc_html_e( 'PageSpeed score drops significantly or falls below floor', 'dw-wp-monitor' ); ?>
							</label>
							<label style="display:block;">
								<input type="checkbox" name="alerts_on_pagespeed_fail" value="1" <?php checked( ! empty( $settings['alerts_on_pagespeed_fail'] ) ); ?> />
								<?php esc_html_e( 'PageSpeed API scan fails', 'dw-wp-monitor' ); ?>
							</label>
						</fieldset>
					</td>
				</tr>
			</table>
		</div>

		<!-- Monthly Client Reports -->
		<div class="dw-wpm-card">
			<h2><?php esc_html_e( 'Monthly Client PDF Reports', 'dw-wp-monitor' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Enable Automatic Monthly Reports', 'dw-wp-monitor' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="reports_enabled" value="1" <?php checked( ! empty( $settings['reports_enabled'] ) ); ?> />
							<?php esc_html_e( 'Automatically email the 1-page branded PDF summary each month for sites with reporting enabled', 'dw-wp-monitor' ); ?>
						</label>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="reports_day_of_month"><?php esc_html_e( 'Send On Day of Month', 'dw-wp-monitor' ); ?></label></th>
					<td>
						<input type="number" id="reports_day_of_month" name="reports_day_of_month" min="1" max="28" value="<?php echo (int) $settings['reports_day_of_month']; ?>" class="small-text" />
						<p class="description"><?php esc_html_e( 'Day of the month (1–28) to email the previous month\'s care report (default: 1st of each month).', 'dw-wp-monitor' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'BCC Yourself', 'dw-wp-monitor' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="reports_bcc_admin" value="1" <?php checked( ! empty( $settings['reports_bcc_admin'] ) ); ?> />
							<?php esc_html_e( 'Send a BCC copy of every client report to your Recipient Email(s) above', 'dw-wp-monitor' ); ?>
						</label>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="reports_sender_name"><?php esc_html_e( 'Report Brand Name', 'dw-wp-monitor' ); ?></label></th>
					<td><input type="text" id="reports_sender_name" name="reports_sender_name" value="<?php echo esc_attr( $settings['reports_sender_name'] ); ?>" class="regular-text" /></td>
				</tr>
				<tr>
					<th scope="row"><label for="reports_sender_website"><?php esc_html_e( 'Report Brand Website', 'dw-wp-monitor' ); ?></label></th>
					<td><input type="text" id="reports_sender_website" name="reports_sender_website" value="<?php echo esc_attr( $settings['reports_sender_website'] ); ?>" class="regular-text" /></td>
				</tr>
				<tr>
					<th scope="row"><label for="reports_footer_note"><?php esc_html_e( 'PDF & Email Footer Note', 'dw-wp-monitor' ); ?></label></th>
					<td><input type="text" id="reports_footer_note" name="reports_footer_note" value="<?php echo esc_attr( $settings['reports_footer_note'] ); ?>" class="large-text" /></td>
				</tr>
			</table>
		</div>

		<!-- On-Server Backups -->
		<div class="dw-wpm-card">
			<h2><?php esc_html_e( 'On-Server Backups (Database + Themes + Config)', 'dw-wp-monitor' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Enable Weekly Backups', 'dw-wp-monitor' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="backups_enabled" value="1" <?php checked( ! empty( $settings['backups_enabled'] ) ); ?> />
							<?php esc_html_e( 'Run a staggered weekly on-server backup across all active sites (always skips wp-content/uploads)', 'dw-wp-monitor' ); ?>
						</label>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="backups_day"><?php esc_html_e( 'Weekly Backup Day (03:00 UTC)', 'dw-wp-monitor' ); ?></label></th>
					<td>
						<select name="backups_day" id="backups_day">
							<?php foreach ( array( 'sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday' ) as $day ) : ?>
								<option value="<?php echo esc_attr( $day ); ?>" <?php selected( $settings['backups_day'], $day ); ?>><?php echo esc_html( ucfirst( $day ) ); ?></option>
							<?php endforeach; ?>
						</select>
						<?php if ( $next_backup ) : ?>
							<p class="description"><?php echo esc_html( 'Next weekly backup: ' . gmdate( 'Y-m-d H:i:s', $next_backup ) . ' UTC' ); ?></p>
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Backup Before Update All', 'dw-wp-monitor' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="backups_before_update" value="1" <?php checked( ! empty( $settings['backups_before_update'] ) ); ?> />
							<?php esc_html_e( 'Automatically create a quick snapshot before running "Update All" on a site', 'dw-wp-monitor' ); ?>
						</label>
						<p class="description"><?php esc_html_e( 'If the pre-update snapshot fails, updates are halted automatically so you stay protected.', 'dw-wp-monitor' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Include Plugins Folder', 'dw-wp-monitor' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="backups_include_plugins" value="1" <?php checked( ! empty( $settings['backups_include_plugins'] ) ); ?> />
							<?php esc_html_e( 'Also include wp-content/plugins/ in backup zips (off by default for speed)', 'dw-wp-monitor' ); ?>
						</label>
						<p class="description"><?php esc_html_e( 'Leave unchecked for fast 2–8s snapshots of Database + Themes + wp-config.php/.htaccess. Enable if you want exact plugin files included too.', 'dw-wp-monitor' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="backups_retention_count"><?php esc_html_e( 'Snapshots to Keep Per Site', 'dw-wp-monitor' ); ?></label></th>
					<td>
						<input type="number" id="backups_retention_count" name="backups_retention_count" min="1" max="20" value="<?php echo (int) $settings['backups_retention_count']; ?>" class="small-text" />
						<p class="description"><?php esc_html_e( 'Older backup zips on each site are automatically deleted after a new snapshot completes.', 'dw-wp-monitor' ); ?></p>
					</td>
				</tr>
			</table>
		</div>

		<!-- Off-Site Full Backups (S3 / R2 / B2) -->
		<div class="dw-wpm-card">
			<h2><?php esc_html_e( 'Off-Site Full Backups & Disaster Recovery (Cloudflare R2 / Backblaze B2 / S3)', 'dw-wp-monitor' ); ?></h2>
			<p class="dw-muted" style="margin-top:-6px;margin-bottom:14px;">
				<?php esc_html_e( 'Pushes full chunked backups (Database, Config, Themes, Plugins, and Uploads) directly from each opted-in site to your S3-compatible bucket via 15-minute pre-signed URLs. Master keys never leave this Hub.', 'dw-wp-monitor' ); ?>
			</p>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Enable Scheduled Off-Site Backups', 'dw-wp-monitor' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="offsite_enabled" value="1" <?php checked( ! empty( $settings['offsite_enabled'] ) ); ?> />
							<?php esc_html_e( 'Automatically run full off-site backups on schedule for sites with Off-Site Backups enabled', 'dw-wp-monitor' ); ?>
						</label>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="offsite_provider"><?php esc_html_e( 'Storage Provider', 'dw-wp-monitor' ); ?></label></th>
					<td>
						<select name="offsite_provider" id="offsite_provider">
							<option value="r2" <?php selected( $settings['offsite_provider'], 'r2' ); ?>><?php esc_html_e( 'Cloudflare R2 (Recommended — 10 GB Free, $0 Egress)', 'dw-wp-monitor' ); ?></option>
							<option value="b2" <?php selected( $settings['offsite_provider'], 'b2' ); ?>><?php esc_html_e( 'Backblaze B2 (10 GB Free, $0.006/GB)', 'dw-wp-monitor' ); ?></option>
							<option value="s3" <?php selected( $settings['offsite_provider'], 's3' ); ?>><?php esc_html_e( 'Custom S3-Compatible', 'dw-wp-monitor' ); ?></option>
						</select>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="offsite_endpoint"><?php esc_html_e( 'S3 Endpoint URL', 'dw-wp-monitor' ); ?></label></th>
					<td>
						<input type="url" id="offsite_endpoint" name="offsite_endpoint" value="<?php echo esc_attr( $settings['offsite_endpoint'] ); ?>" class="regular-text code" placeholder="https://<account-id>.r2.cloudflarestorage.com" />
						<p class="description"><?php esc_html_e( 'Cloudflare R2: https://<account-id>.r2.cloudflarestorage.com · Backblaze B2: https://s3.us-west-004.backblazeb2.com', 'dw-wp-monitor' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="offsite_bucket"><?php esc_html_e( 'Bucket Name', 'dw-wp-monitor' ); ?></label></th>
					<td><input type="text" id="offsite_bucket" name="offsite_bucket" value="<?php echo esc_attr( $settings['offsite_bucket'] ); ?>" class="regular-text code" placeholder="dw-wp-backups" /></td>
				</tr>
				<tr>
					<th scope="row"><label for="offsite_region"><?php esc_html_e( 'Region', 'dw-wp-monitor' ); ?></label></th>
					<td>
						<input type="text" id="offsite_region" name="offsite_region" value="<?php echo esc_attr( $settings['offsite_region'] ); ?>" class="regular-text code" placeholder="auto" />
						<p class="description"><?php esc_html_e( 'Use "auto" for Cloudflare R2, or your B2/S3 region (e.g. us-west-004, us-east-1).', 'dw-wp-monitor' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="offsite_access_key"><?php esc_html_e( 'Access Key ID', 'dw-wp-monitor' ); ?></label></th>
					<td><input type="text" id="offsite_access_key" name="offsite_access_key" value="<?php echo esc_attr( $settings['offsite_access_key'] ); ?>" class="regular-text code" autocomplete="off" /></td>
				</tr>
				<tr>
					<th scope="row"><label for="offsite_secret_key"><?php esc_html_e( 'Secret Access Key', 'dw-wp-monitor' ); ?></label></th>
					<td>
						<input type="password" id="offsite_secret_key" name="offsite_secret_key" value="" class="regular-text code" autocomplete="new-password" placeholder="<?php echo ! empty( $settings['offsite_secret_key'] ) ? esc_attr__( 'Saved (leave blank to keep existing key)', 'dw-wp-monitor' ) : esc_attr__( 'Enter Secret Access Key', 'dw-wp-monitor' ); ?>" />
						<button type="button" class="button button-secondary" id="dw-wpm-test-s3" style="margin-left:6px;"><?php esc_html_e( 'Test Bucket Connection', 'dw-wp-monitor' ); ?></button>
						<p class="description"><?php esc_html_e( 'Encrypted at rest using AES-256-CBC. Save settings before clicking Test Bucket Connection.', 'dw-wp-monitor' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="offsite_frequency"><?php esc_html_e( 'Schedule & Day (02:00 UTC)', 'dw-wp-monitor' ); ?></label></th>
					<td>
						<select name="offsite_frequency" id="offsite_frequency">
							<option value="weekly" <?php selected( $settings['offsite_frequency'], 'weekly' ); ?>><?php esc_html_e( 'Weekly', 'dw-wp-monitor' ); ?></option>
							<option value="monthly" <?php selected( $settings['offsite_frequency'], 'monthly' ); ?>><?php esc_html_e( 'Monthly', 'dw-wp-monitor' ); ?></option>
						</select>
						<select name="offsite_day" id="offsite_day" style="margin-left:6px;">
							<?php foreach ( array( 'saturday', 'sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday' ) as $day ) : ?>
								<option value="<?php echo esc_attr( $day ); ?>" <?php selected( $settings['offsite_day'], $day ); ?>><?php echo esc_html( ucfirst( $day ) ); ?></option>
							<?php endforeach; ?>
						</select>
						<?php if ( $next_offsite ) : ?>
							<p class="description"><?php echo esc_html( 'Next scheduled off-site backup: ' . gmdate( 'Y-m-d H:i:s', $next_offsite ) . ' UTC' ); ?></p>
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="offsite_retention_count"><?php esc_html_e( 'Off-Site Snapshots to Keep Per Site', 'dw-wp-monitor' ); ?></label></th>
					<td>
						<input type="number" id="offsite_retention_count" name="offsite_retention_count" min="1" max="12" value="<?php echo (int) $settings['offsite_retention_count']; ?>" class="small-text" />
						<p class="description"><?php esc_html_e( 'Older snapshots and any incomplete/orphaned uploads older than 24 hours are automatically pruned from your bucket.', 'dw-wp-monitor' ); ?></p>
					</td>
				</tr>
			</table>
		</div>

		<!-- Data Retention -->
		<div class="dw-wpm-card">
			<h2><?php esc_html_e( 'Data Retention', 'dw-wp-monitor' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="log_retention_days"><?php esc_html_e( 'Keep Logs For (days)', 'dw-wp-monitor' ); ?></label></th>
					<td>
						<input type="number" id="log_retention_days" name="log_retention_days" min="7" max="365" value="<?php echo (int) $settings['log_retention_days']; ?>" class="small-text" />
						<p class="description"><?php esc_html_e( 'Older uptime, PageSpeed, and activity logs are pruned automatically once daily.', 'dw-wp-monitor' ); ?></p>
					</td>
				</tr>
			</table>
		</div>

		<?php submit_button( __( 'Save Settings', 'dw-wp-monitor' ) ); ?>
	</form>
</div>
