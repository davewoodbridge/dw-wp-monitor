<?php
/**
 * Site Detail & Remote Plugin Update view.
 *
 * @var object     $site
 * @var array      $payload
 * @var array      $uptime_logs
 * @var array      $pagespeed_logs
 * @var array      $activity_logs
 * @var float|null $uptime_7d
 * @var float|null $uptime_30d
 * @var array      $settings
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$plugins        = isset( $payload['plugins'] ) && is_array( $payload['plugins'] ) ? $payload['plugins'] : array();
$themes         = isset( $payload['themes'] ) && is_array( $payload['themes'] ) ? $payload['themes'] : array();
$themes_updates = isset( $payload['themes_updates'] ) && is_array( $payload['themes_updates'] ) ? $payload['themes_updates'] : array();
$crit_issues    = isset( $payload['site_health']['critical_issues'] ) && is_array( $payload['site_health']['critical_issues'] ) ? $payload['site_health']['critical_issues'] : array();
$agent_version  = isset( $payload['agent_version'] ) ? (string) $payload['agent_version'] : '';
$outdated_count = 0;
foreach ( $plugins as $p ) {
	if ( ! empty( $p['update_available'] ) ) {
		++$outdated_count;
	}
}

// Backward compatibility: if child site hasn't synced full themes list yet, build rows from themes_updates.
if ( empty( $themes ) && ! empty( $themes_updates ) ) {
	foreach ( $themes_updates as $tu ) {
		$themes[] = array(
			'stylesheet'       => isset( $tu['stylesheet'] ) ? $tu['stylesheet'] : '',
			'name'             => isset( $tu['name'] ) ? $tu['name'] : '',
			'version'          => isset( $tu['version'] ) ? $tu['version'] : '',
			'active'           => false,
			'is_parent'        => false,
			'update_available' => true,
			'new_version'      => isset( $tu['new_version'] ) ? $tu['new_version'] : '',
		);
	}
}

$outdated_themes_count = 0;
foreach ( $themes as $t ) {
	if ( ! empty( $t['update_available'] ) ) {
		++$outdated_themes_count;
	}
}
?>
<div class="wrap dw-wpm-wrap">
	<div class="dw-wpm-header">
		<div>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=dw-wpm-dashboard' ) ); ?>" class="dw-back-link">&larr; <?php esc_html_e( 'Back to Dashboard', 'dw-wp-monitor' ); ?></a>
			<h1>
				<?php echo esc_html( $site->name ); ?>
				<?php if ( ! empty( $site->group_name ) ) : ?>
					<span class="dw-group-pill" style="background: <?php echo esc_attr( $site->group_color ? $site->group_color : '#1d4ed8' ); ?>; vertical-align: middle; margin-left: 8px;">
						<?php echo esc_html( $site->group_name ); ?>
					</span>
				<?php endif; ?>
			</h1>
			<p class="dw-wpm-subtitle">
				<a href="<?php echo esc_url( $site->url ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $site->url ); ?> &#8599;</a>
				&middot;
				<a href="<?php echo esc_url( untrailingslashit( $site->url ) . '/wp-admin/' ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'WP Admin', 'dw-wp-monitor' ); ?> &#8599;</a>
				&middot;
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=dw-wpm-sites&edit_site=' . (int) $site->id ) ); ?>"><?php esc_html_e( 'Edit Site', 'dw-wp-monitor' ); ?></a>
			</p>
		</div>
		<div class="dw-wpm-header-actions">
			<?php
			$pdf_last_url = wp_nonce_url(
				admin_url( 'admin-post.php?action=dw_wpm_download_report&site_id=' . (int) $site->id . '&period=last_month' ),
				'dw_wpm_download_report_' . (int) $site->id
			);
			$pdf_mtd_url  = wp_nonce_url(
				admin_url( 'admin-post.php?action=dw_wpm_download_report&site_id=' . (int) $site->id . '&period=current_month' ),
				'dw_wpm_download_report_' . (int) $site->id
			);
			?>
			<a href="<?php echo esc_url( $pdf_mtd_url ); ?>" target="_blank" rel="noopener noreferrer" class="button button-secondary"><?php esc_html_e( 'Preview PDF Report', 'dw-wp-monitor' ); ?></a>
			<button type="button" class="button button-secondary dw-action-run-backup" data-site-id="<?php echo (int) $site->id; ?>" data-site-name="<?php echo esc_attr( $site->name ); ?>"><?php esc_html_e( 'Backup Now', 'dw-wp-monitor' ); ?></button>
			<button type="button" class="button button-secondary dw-action-ping" data-site-id="<?php echo (int) $site->id; ?>" data-reload="1"><?php esc_html_e( 'Ping Now', 'dw-wp-monitor' ); ?></button>
			<button type="button" class="button button-secondary dw-action-sync" data-site-id="<?php echo (int) $site->id; ?>" data-reload="1"><?php esc_html_e( 'Sync Telemetry', 'dw-wp-monitor' ); ?></button>
			<button type="button" class="button button-primary dw-action-pagespeed" data-site-id="<?php echo (int) $site->id; ?>" data-reload="1"><?php esc_html_e( 'Run PageSpeed Now', 'dw-wp-monitor' ); ?></button>
		</div>
	</div>

	<div id="dw-wpm-toast-container" aria-live="polite"></div>

	<?php if ( (int) $site->ps_flagged === 1 ) : ?>
		<div class="dw-wpm-alert-banner">
			<div>
				<strong><?php esc_html_e( 'PageSpeed Alert Flagged:', 'dw-wp-monitor' ); ?></strong>
				<?php
				if ( 'error' === $site->ps_status ) {
					echo esc_html( 'Last scan failed — ' . $site->ps_last_error );
				} else {
					echo esc_html(
						sprintf(
							'Mobile score is %s (previous: %s).',
							null !== $site->ps_mobile_score ? $site->ps_mobile_score : 'N/A',
							null !== $site->ps_mobile_prev_score ? $site->ps_mobile_prev_score : 'N/A'
						)
					);
				}
				?>
			</div>
			<button type="button" class="button dw-action-dismiss-ps" data-site-id="<?php echo (int) $site->id; ?>"><?php esc_html_e( 'Dismiss Flag', 'dw-wp-monitor' ); ?></button>
		</div>
	<?php endif; ?>

	<!-- Overview Grid -->
	<div class="dw-wpm-kpi-grid">
		<div class="dw-wpm-kpi-card <?php echo 'down' === $site->status ? 'dw-kpi-alert' : ''; ?>">
			<span class="dw-kpi-label"><?php esc_html_e( 'Uptime Status', 'dw-wp-monitor' ); ?></span>
			<strong class="dw-kpi-value"><?php echo esc_html( strtoupper( $site->status ) ); ?></strong>
			<span class="dw-kpi-meta">
				<?php echo (int) $site->last_response_ms; ?> ms
				<?php if ( null !== $uptime_7d ) : ?>
					· 7d: <?php echo esc_html( $uptime_7d ); ?>%
				<?php endif; ?>
				<?php if ( null !== $uptime_30d ) : ?>
					· 30d: <?php echo esc_html( $uptime_30d ); ?>%
				<?php endif; ?>
			</span>
		</div>
		<div class="dw-wpm-kpi-card">
			<span class="dw-kpi-label"><?php esc_html_e( 'WordPress / PHP', 'dw-wp-monitor' ); ?></span>
			<strong class="dw-kpi-value">WP <?php echo esc_html( $site->wp_version ? $site->wp_version : '—' ); ?></strong>
			<span class="dw-kpi-meta">
				PHP <?php echo esc_html( $site->php_version ? $site->php_version : '—' ); ?>
				<?php if ( ! empty( $site->mysql_version ) ) : ?>
					· DB <?php echo esc_html( $site->mysql_version ); ?>
				<?php endif; ?>
			</span>
		</div>
		<div class="dw-wpm-kpi-card <?php echo $outdated_count > 0 ? 'dw-kpi-warn' : ''; ?>">
			<span class="dw-kpi-label"><?php esc_html_e( 'Plugins', 'dw-wp-monitor' ); ?></span>
			<strong class="dw-kpi-value"><?php echo (int) $outdated_count; ?> <?php esc_html_e( 'Updates', 'dw-wp-monitor' ); ?></strong>
			<span class="dw-kpi-meta"><?php echo esc_html( sprintf( '%d active / %d total', (int) $site->plugins_active, (int) $site->plugins_total ) ); ?></span>
		</div>
		<div class="dw-wpm-kpi-card <?php echo (int) $site->ps_flagged === 1 ? 'dw-kpi-alert' : ''; ?>">
			<span class="dw-kpi-label"><?php esc_html_e( 'PageSpeed Score', 'dw-wp-monitor' ); ?></span>
			<strong class="dw-kpi-value">
				M: <?php echo null !== $site->ps_mobile_score && '' !== $site->ps_mobile_score ? (int) $site->ps_mobile_score : '—'; ?>
				<?php if ( null !== $site->ps_desktop_score && '' !== $site->ps_desktop_score ) : ?>
					/ D: <?php echo (int) $site->ps_desktop_score; ?>
				<?php endif; ?>
			</strong>
			<span class="dw-kpi-meta">
				<?php echo $site->ps_last_run_at ? esc_html( 'Last run: ' . $site->ps_last_run_at . ' UTC' ) : esc_html__( 'Never run', 'dw-wp-monitor' ); ?>
			</span>
		</div>
	</div>

	<!-- On-Server Backups Card -->
	<div class="dw-wpm-card" id="backups" data-backups-site-id="<?php echo (int) $site->id; ?>">
		<div class="dw-card-header">
			<h2><?php esc_html_e( 'On-Server Backups (Database + Themes + Config)', 'dw-wp-monitor' ); ?></h2>
			<div style="display:flex;gap:8px;flex-wrap:wrap;">
				<button type="button" class="button button-secondary dw-action-refresh-backups" data-site-id="<?php echo (int) $site->id; ?>"><?php esc_html_e( 'Refresh List', 'dw-wp-monitor' ); ?></button>
				<button type="button" class="button button-primary dw-action-run-backup" data-site-id="<?php echo (int) $site->id; ?>" data-site-name="<?php echo esc_attr( $site->name ); ?>"><?php esc_html_e( 'Create Backup Now', 'dw-wp-monitor' ); ?></button>
			</div>
		</div>
		<div class="dw-env-grid" style="margin-bottom: 12px;">
			<div><strong><?php esc_html_e( 'Last Backup:', 'dw-wp-monitor' ); ?></strong>
				<?php
				if ( ! empty( $site->last_backup_at ) ) {
					echo esc_html( $site->last_backup_at . ' UTC (' . size_format( (int) $site->last_backup_size, 1 ) . ')' );
				} else {
					echo '<span class="dw-muted">' . esc_html__( 'None recorded yet', 'dw-wp-monitor' ) . '</span>';
				}
				?>
			</div>
			<div><strong><?php esc_html_e( 'Includes:', 'dw-wp-monitor' ); ?></strong>
				<?php echo ! empty( $settings['backups_include_plugins'] ) ? esc_html__( 'Database, Themes, Config, Plugins (no uploads)', 'dw-wp-monitor' ) : esc_html__( 'Database, Themes, Config (no uploads/plugins)', 'dw-wp-monitor' ); ?>
			</div>
			<div><strong><?php esc_html_e( 'Storage:', 'dw-wp-monitor' ); ?></strong> <span id="dw-wpm-backup-storage" class="dw-muted"><?php esc_html_e( 'Loading...', 'dw-wp-monitor' ); ?></span></div>
		</div>
		<div id="dw-wpm-backups-list">
			<?php if ( '' === $agent_version || version_compare( $agent_version, '1.2.0', '<' ) ) : ?>
				<p class="dw-muted" style="margin:0;"><?php esc_html_e( 'Update DW WP Monitor Agent on this site to v1.2.0+ to enable on-server backups.', 'dw-wp-monitor' ); ?></p>
			<?php else : ?>
				<p class="dw-muted" style="margin:0;"><?php esc_html_e( 'Loading on-server backups...', 'dw-wp-monitor' ); ?></p>
			<?php endif; ?>
		</div>
	</div>

	<!-- Off-Site Full Backups & Disaster Recovery Card -->
	<div class="dw-wpm-card" id="offsite-backups" data-offsite-site-id="<?php echo (int) $site->id; ?>" data-s3-ready="<?php echo DW_WPM_S3_Client::is_configured() ? '1' : '0'; ?>">
		<div class="dw-card-header">
			<h2><?php esc_html_e( 'Off-Site Full Backups & Disaster Recovery (R2 / B2 / S3)', 'dw-wp-monitor' ); ?></h2>
			<div style="display:flex;gap:8px;flex-wrap:wrap;">
				<?php if ( DW_WPM_S3_Client::is_configured() ) : ?>
					<button type="button" class="button button-secondary dw-action-refresh-offsite" data-site-id="<?php echo (int) $site->id; ?>"><?php esc_html_e( 'Refresh Snapshots', 'dw-wp-monitor' ); ?></button>
					<button type="button" class="button button-primary dw-action-run-offsite" data-site-id="<?php echo (int) $site->id; ?>" data-site-name="<?php echo esc_attr( $site->name ); ?>"><?php esc_html_e( 'Run Full Backup Now', 'dw-wp-monitor' ); ?></button>
				<?php else : ?>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=dw-wpm-settings' ) ); ?>" class="button button-secondary"><?php esc_html_e( 'Configure R2 / B2 in Settings', 'dw-wp-monitor' ); ?></a>
				<?php endif; ?>
			</div>
		</div>
		<div class="dw-env-grid" style="margin-bottom: 12px;">
			<div><strong><?php esc_html_e( 'Scheduled Off-Site:', 'dw-wp-monitor' ); ?></strong>
				<?php echo ! empty( $site->offsite_backup_enabled ) ? '<span class="dw-badge dw-badge-green">Enabled</span>' : '<span class="dw-badge dw-badge-muted">Optional (Off)</span>'; ?>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=dw-wpm-sites&edit_site=' . (int) $site->id ) ); ?>" style="margin-left:6px;"><?php esc_html_e( 'Edit', 'dw-wp-monitor' ); ?></a>
			</div>
			<div><strong><?php esc_html_e( 'Last Off-Site Backup:', 'dw-wp-monitor' ); ?></strong>
				<?php
				if ( ! empty( $site->last_offsite_backup_at ) ) {
					echo esc_html( $site->last_offsite_backup_at . ' UTC (' . size_format( (int) $site->last_offsite_backup_size, 1 ) . ')' );
				} else {
					echo '<span class="dw-muted">' . esc_html__( 'None yet', 'dw-wp-monitor' ) . '</span>';
				}
				?>
			</div>
			<div><strong><?php esc_html_e( 'Includes:', 'dw-wp-monitor' ); ?></strong> <?php esc_html_e( 'Full DB + Config + Themes + Plugins + Chunked Uploads', 'dw-wp-monitor' ); ?></div>
		</div>

		<div id="dw-wpm-offsite-log" class="dw-update-log" style="display:none;"></div>
		<div id="dw-wpm-restore-pin-box" class="dw-wpm-alert-banner" style="display:none;background:#EBF4EE;border-color:#C7DFCF;border-left-color:#2F4F3E;color:#1D452D;"></div>

		<div id="dw-wpm-offsite-list">
			<?php if ( ! DW_WPM_S3_Client::is_configured() ) : ?>
				<p class="dw-muted" style="margin:0;"><?php esc_html_e( 'Configure your Cloudflare R2 or Backblaze B2 credentials under Settings to store off-site full backups and generate one-file dw-restore.php recovery scripts.', 'dw-wp-monitor' ); ?></p>
			<?php elseif ( '' === $agent_version || version_compare( $agent_version, '1.5.0', '<' ) ) : ?>
				<p class="dw-muted" style="margin:0;"><?php esc_html_e( 'Update DW WP Monitor Agent on this site to v1.5.0+ to run chunked off-site full backups.', 'dw-wp-monitor' ); ?></p>
			<?php else : ?>
				<p class="dw-muted" style="margin:0;"><?php esc_html_e( 'Loading off-site snapshots...', 'dw-wp-monitor' ); ?></p>
			<?php endif; ?>
		</div>
	</div>

	<!-- Environment & Health Indicators -->
	<div class="dw-wpm-card">
		<div class="dw-card-header">
			<h2><?php esc_html_e( 'Monthly Client Report (1-Page PDF)', 'dw-wp-monitor' ); ?></h2>
			<div style="display:flex;gap:8px;flex-wrap:wrap;">
				<a href="<?php echo esc_url( $pdf_last_url ); ?>" target="_blank" rel="noopener noreferrer" class="button button-secondary"><?php esc_html_e( 'Preview Last Month PDF', 'dw-wp-monitor' ); ?></a>
				<a href="<?php echo esc_url( $pdf_mtd_url ); ?>" target="_blank" rel="noopener noreferrer" class="button button-secondary"><?php esc_html_e( 'Preview This Month (MTD)', 'dw-wp-monitor' ); ?></a>
				<?php if ( ! empty( $site->report_emails ) ) : ?>
					<button type="button" class="button button-primary dw-action-send-report" data-site-id="<?php echo (int) $site->id; ?>" data-period="current_month"><?php esc_html_e( 'Email MTD Report Now', 'dw-wp-monitor' ); ?></button>
					<button type="button" class="button button-secondary dw-action-send-report" data-site-id="<?php echo (int) $site->id; ?>" data-period="last_month"><?php esc_html_e( 'Email Last Month Now', 'dw-wp-monitor' ); ?></button>
				<?php endif; ?>
			</div>
		</div>
		<div class="dw-env-grid">
			<div><strong><?php esc_html_e( 'Monthly Schedule:', 'dw-wp-monitor' ); ?></strong>
				<?php echo ! empty( $site->report_enabled ) ? '<span class="dw-badge dw-badge-green">Enabled</span>' : '<span class="dw-badge dw-badge-muted">Disabled</span>'; ?>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=dw-wpm-sites&edit_site=' . (int) $site->id ) ); ?>" style="margin-left:6px;"><?php esc_html_e( 'Configure', 'dw-wp-monitor' ); ?></a>
			</div>
			<div><strong><?php esc_html_e( 'Recipients:', 'dw-wp-monitor' ); ?></strong> <?php echo ! empty( $site->report_emails ) ? esc_html( $site->report_emails ) : '<span class="dw-muted">Not set</span>'; ?></div>
			<div><strong><?php esc_html_e( 'Last Sent:', 'dw-wp-monitor' ); ?></strong> <?php echo ! empty( $site->report_last_sent_at ) ? esc_html( $site->report_last_sent_at . ' UTC' ) : '<span class="dw-muted">Never</span>'; ?></div>
		</div>
	</div>

	<?php if ( (int) $site->health_critical > 0 ) : ?>
		<div class="dw-wpm-card dw-health-card" id="site-health">
			<div class="dw-card-header">
				<h2>
					<span class="dw-badge dw-badge-red" style="margin-right:6px;"><?php echo (int) $site->health_critical; ?> Critical</span>
					<?php esc_html_e( 'WordPress Site Health Issues', 'dw-wp-monitor' ); ?>
				</h2>
				<a href="<?php echo esc_url( untrailingslashit( $site->url ) . '/wp-admin/site-health.php' ); ?>" target="_blank" rel="noopener noreferrer" class="button button-secondary">
					<?php esc_html_e( 'Open Site Health in WP Admin', 'dw-wp-monitor' ); ?> &#8599;
				</a>
			</div>
			<?php if ( ! empty( $crit_issues ) ) : ?>
				<div class="dw-health-list">
					<?php foreach ( $crit_issues as $issue ) : ?>
						<div class="dw-health-issue">
							<div class="dw-health-issue-title">
								<strong><?php echo esc_html( isset( $issue['label'] ) ? $issue['label'] : '' ); ?></strong>
								<?php if ( ! empty( $issue['badge'] ) ) : ?>
									<span class="dw-badge dw-badge-muted"><?php echo esc_html( $issue['badge'] ); ?></span>
								<?php endif; ?>
							</div>
							<?php if ( ! empty( $issue['description'] ) ) : ?>
								<p class="dw-health-issue-desc"><?php echo esc_html( $issue['description'] ); ?></p>
							<?php endif; ?>
						</div>
					<?php endforeach; ?>
				</div>
			<?php elseif ( '' === $agent_version || version_compare( $agent_version, '1.0.1', '<' ) ) : ?>
				<p class="dw-muted" style="margin:0;">
					<?php esc_html_e( 'Update DW WP Monitor Agent on this site to v1.0.1+ and click "Sync Telemetry" to display critical Site Health details here, or open Site Health in WP Admin directly.', 'dw-wp-monitor' ); ?>
				</p>
			<?php else : ?>
				<p class="dw-muted" style="margin:0;">
					<?php esc_html_e( 'WordPress Site Health reported a critical async check (such as Background Updates, REST API, Loopback, or Page Cache). Open Site Health in WP Admin to view the full diagnostic.', 'dw-wp-monitor' ); ?>
				</p>
			<?php endif; ?>
		</div>
	<?php endif; ?>

	<div class="dw-wpm-card" id="wp-core">
		<div class="dw-card-header">
			<h2><?php esc_html_e( 'Environment & WordPress Core', 'dw-wp-monitor' ); ?></h2>
			<?php if ( (int) $site->wp_update_available === 1 ) : ?>
				<button type="button"
					class="button button-primary dw-action-update-core"
					data-site-id="<?php echo (int) $site->id; ?>"
					data-site-name="<?php echo esc_attr( $site->name ); ?>"
					data-current-ver="<?php echo esc_attr( $site->wp_version ); ?>"
					data-target-ver="<?php echo esc_attr( $site->wp_latest_version ); ?>">
					<?php echo esc_html( sprintf( 'Update WordPress Core (%s → %s)', $site->wp_version, $site->wp_latest_version ) ); ?>
				</button>
			<?php endif; ?>
		</div>
		<?php if ( (int) $site->wp_update_available === 1 && ( '' === $agent_version || version_compare( $agent_version, '1.4.0', '<' ) ) ) : ?>
			<p class="dw-muted" style="margin-top:0;">
				<?php esc_html_e( 'Note: Remote WordPress core updates require DW WP Monitor Agent v1.4.0+ on this site.', 'dw-wp-monitor' ); ?>
			</p>
		<?php endif; ?>
		<div class="dw-env-grid">
			<div><strong><?php esc_html_e( 'WordPress Core:', 'dw-wp-monitor' ); ?></strong>
				<?php echo esc_html( $site->wp_version ? $site->wp_version : '—' ); ?>
				<?php if ( (int) $site->wp_update_available === 1 ) : ?>
					<span class="dw-badge dw-badge-amber"><?php echo esc_html( 'Update available: ' . $site->wp_latest_version ); ?></span>
				<?php else : ?>
					<span class="dw-badge dw-badge-green"><?php esc_html_e( 'Current', 'dw-wp-monitor' ); ?></span>
				<?php endif; ?>
			</div>
			<div><strong><?php esc_html_e( 'Active Theme:', 'dw-wp-monitor' ); ?></strong>
				<?php echo esc_html( $site->active_theme ? $site->active_theme : '—' ); ?>
				<?php if ( (int) $site->theme_updates_count > 0 ) : ?>
					<span class="dw-badge dw-badge-amber"><?php echo (int) $site->theme_updates_count; ?> <?php esc_html_e( 'theme update(s)', 'dw-wp-monitor' ); ?></span>
				<?php endif; ?>
			</div>
			<div><strong><?php esc_html_e( 'SSL Expiry:', 'dw-wp-monitor' ); ?></strong> <?php echo esc_html( $site->ssl_expiry_at ? $site->ssl_expiry_at . ' UTC' : '—' ); ?></div>
			<div><strong><?php esc_html_e( 'WP_DEBUG:', 'dw-wp-monitor' ); ?></strong>
				<?php echo (int) $site->wp_debug === 1 ? '<span class="dw-badge dw-badge-amber">Enabled</span>' : '<span class="dw-badge dw-badge-green">Off</span>'; ?>
			</div>
			<div><strong><?php esc_html_e( 'Search Engine Visibility:', 'dw-wp-monitor' ); ?></strong>
				<?php echo (int) $site->blog_public === 0 ? '<span class="dw-badge dw-badge-red">Discouraged</span>' : '<span class="dw-badge dw-badge-green">Public</span>'; ?>
			</div>
			<div><strong><?php esc_html_e( 'Site Health Criticals:', 'dw-wp-monitor' ); ?></strong> <?php echo (int) $site->health_critical; ?></div>
			<div><strong><?php esc_html_e( 'Memory Limit:', 'dw-wp-monitor' ); ?></strong> <?php echo esc_html( isset( $payload['memory_limit'] ) ? $payload['memory_limit'] : '—' ); ?></div>
			<div><strong><?php esc_html_e( 'Admin Users:', 'dw-wp-monitor' ); ?></strong> <?php echo esc_html( isset( $payload['admin_user_count'] ) ? (string) $payload['admin_user_count'] : '—' ); ?></div>
			<div><strong><?php esc_html_e( 'Last Sync:', 'dw-wp-monitor' ); ?></strong> <?php echo esc_html( $site->last_sync_at ? $site->last_sync_at . ' UTC' : 'Never' ); ?></div>
		</div>

		<?php if ( ! empty( $themes_updates ) ) : ?>
			<div style="margin-top: 14px;">
				<strong><?php esc_html_e( 'Pending Theme Updates:', 'dw-wp-monitor' ); ?></strong>
				<a href="#themes" style="margin-left: 6px;"><?php echo esc_html( sprintf( 'Jump to %d theme update(s) &darr;', count( $themes_updates ) ) ); ?></a>
			</div>
		<?php endif; ?>
	</div>

	<!-- Themes Manager -->
	<div class="dw-wpm-card" id="themes">
		<div class="dw-card-header">
			<h2><?php esc_html_e( 'Themes & Remote Updates', 'dw-wp-monitor' ); ?></h2>
			<?php if ( $outdated_themes_count > 0 ) : ?>
				<button type="button" class="button button-primary" id="dw-wpm-update-all-themes" data-site-id="<?php echo (int) $site->id; ?>">
					<?php echo esc_html( sprintf( 'Update All %d Outdated Theme(s)', $outdated_themes_count ) ); ?>
				</button>
			<?php endif; ?>
		</div>

		<?php if ( $outdated_themes_count > 0 && ( '' === $agent_version || version_compare( $agent_version, '1.0.2', '<' ) ) ) : ?>
			<p class="dw-muted" style="margin-top:0;">
				<?php esc_html_e( 'Note: Remote theme updates require DW WP Monitor Agent v1.0.2+ on this site.', 'dw-wp-monitor' ); ?>
			</p>
		<?php endif; ?>

		<div id="dw-wpm-theme-update-log" class="dw-update-log" style="display:none;"></div>

		<?php if ( empty( $themes ) ) : ?>
			<p class="dw-muted"><?php esc_html_e( 'No theme data synced yet. Click "Sync Telemetry" above.', 'dw-wp-monitor' ); ?></p>
		<?php else : ?>
			<?php
			usort(
				$themes,
				static function ( $a, $b ) {
					$ua = ! empty( $a['update_available'] ) ? 1 : 0;
					$ub = ! empty( $b['update_available'] ) ? 1 : 0;
					if ( $ua !== $ub ) {
						return $ub - $ua;
					}
					return strcasecmp( $a['name'], $b['name'] );
				}
			);
			?>
			<table class="dw-wpm-table">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Theme', 'dw-wp-monitor' ); ?></th>
						<th><?php esc_html_e( 'Status', 'dw-wp-monitor' ); ?></th>
						<th><?php esc_html_e( 'Installed', 'dw-wp-monitor' ); ?></th>
						<th><?php esc_html_e( 'Available', 'dw-wp-monitor' ); ?></th>
						<th class="dw-col-actions"><?php esc_html_e( 'Action', 'dw-wp-monitor' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $themes as $theme ) : ?>
						<?php $has_update = ! empty( $theme['update_available'] ); ?>
						<tr class="<?php echo $has_update ? 'is-flagged' : ''; ?>" data-theme-row="<?php echo esc_attr( $theme['stylesheet'] ); ?>">
							<td>
								<strong><?php echo esc_html( $theme['name'] ); ?></strong>
								<div class="dw-cell-sub"><code><?php echo esc_html( $theme['stylesheet'] ); ?></code></div>
							</td>
							<td>
								<?php if ( ! empty( $theme['active'] ) ) : ?>
									<span class="dw-badge dw-badge-green"><?php esc_html_e( 'Active', 'dw-wp-monitor' ); ?></span>
								<?php elseif ( ! empty( $theme['is_parent'] ) ) : ?>
									<span class="dw-badge dw-badge-green"><?php esc_html_e( 'Parent Theme', 'dw-wp-monitor' ); ?></span>
								<?php else : ?>
									<span class="dw-badge dw-badge-muted"><?php esc_html_e( 'Inactive', 'dw-wp-monitor' ); ?></span>
								<?php endif; ?>
							</td>
							<td><?php echo esc_html( $theme['version'] ); ?></td>
							<td>
								<?php if ( $has_update ) : ?>
									<span class="dw-badge dw-badge-amber"><?php echo esc_html( $theme['new_version'] ); ?></span>
								<?php else : ?>
									<span class="dw-muted"><?php esc_html_e( 'Up to date', 'dw-wp-monitor' ); ?></span>
								<?php endif; ?>
							</td>
							<td class="dw-col-actions">
								<?php if ( $has_update ) : ?>
									<button type="button"
										class="button button-small button-primary dw-action-update-theme"
										data-site-id="<?php echo (int) $site->id; ?>"
										data-stylesheet="<?php echo esc_attr( $theme['stylesheet'] ); ?>"
										data-theme-name="<?php echo esc_attr( $theme['name'] ); ?>">
										<?php esc_html_e( 'Update Now', 'dw-wp-monitor' ); ?>
									</button>
								<?php else : ?>
									<span class="dw-muted">&mdash;</span>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
	</div>

	<!-- Plugins Manager -->
	<div class="dw-wpm-card" id="plugins">
		<div class="dw-card-header">
			<h2><?php esc_html_e( 'Plugins & Remote Updates', 'dw-wp-monitor' ); ?></h2>
			<?php if ( $outdated_count > 0 ) : ?>
				<button type="button" class="button button-primary" id="dw-wpm-update-all-plugins" data-site-id="<?php echo (int) $site->id; ?>">
					<?php echo esc_html( sprintf( 'Update All %d Outdated Plugin(s)', $outdated_count ) ); ?>
				</button>
			<?php endif; ?>
		</div>

		<div id="dw-wpm-update-log" class="dw-update-log" style="display:none;"></div>

		<?php if ( empty( $plugins ) ) : ?>
			<p class="dw-muted"><?php esc_html_e( 'No plugin data synced yet. Click "Sync Telemetry" above.', 'dw-wp-monitor' ); ?></p>
		<?php else : ?>
			<?php
			// Sort outdated plugins to the top.
			usort(
				$plugins,
				static function ( $a, $b ) {
					$ua = ! empty( $a['update_available'] ) ? 1 : 0;
					$ub = ! empty( $b['update_available'] ) ? 1 : 0;
					if ( $ua !== $ub ) {
						return $ub - $ua;
					}
					return strcasecmp( $a['name'], $b['name'] );
				}
			);
			?>
			<table class="dw-wpm-table">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Plugin', 'dw-wp-monitor' ); ?></th>
						<th><?php esc_html_e( 'Status', 'dw-wp-monitor' ); ?></th>
						<th><?php esc_html_e( 'Installed', 'dw-wp-monitor' ); ?></th>
						<th><?php esc_html_e( 'Available', 'dw-wp-monitor' ); ?></th>
						<th class="dw-col-actions"><?php esc_html_e( 'Action', 'dw-wp-monitor' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $plugins as $plugin ) : ?>
						<?php $has_update = ! empty( $plugin['update_available'] ); ?>
						<tr class="<?php echo $has_update ? 'is-flagged' : ''; ?>" data-plugin-row="<?php echo esc_attr( $plugin['file'] ); ?>">
							<td>
								<strong><?php echo esc_html( $plugin['name'] ); ?></strong>
								<div class="dw-cell-sub"><code><?php echo esc_html( $plugin['file'] ); ?></code></div>
							</td>
							<td>
								<?php echo ! empty( $plugin['active'] ) ? '<span class="dw-badge dw-badge-green">Active</span>' : '<span class="dw-badge dw-badge-muted">Inactive</span>'; ?>
							</td>
							<td class="dw-plugin-ver"><?php echo esc_html( $plugin['version'] ); ?></td>
							<td>
								<?php if ( $has_update ) : ?>
									<span class="dw-badge dw-badge-amber"><?php echo esc_html( $plugin['new_version'] ); ?></span>
								<?php else : ?>
									<span class="dw-muted"><?php esc_html_e( 'Up to date', 'dw-wp-monitor' ); ?></span>
								<?php endif; ?>
							</td>
							<td class="dw-col-actions">
								<?php if ( $has_update ) : ?>
									<button type="button"
										class="button button-small button-primary dw-action-update-plugin"
										data-site-id="<?php echo (int) $site->id; ?>"
										data-plugin="<?php echo esc_attr( $plugin['file'] ); ?>"
										data-plugin-name="<?php echo esc_attr( $plugin['name'] ); ?>">
										<?php esc_html_e( 'Update Now', 'dw-wp-monitor' ); ?>
									</button>
								<?php else : ?>
									<span class="dw-muted">&mdash;</span>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
	</div>

	<!-- PageSpeed History -->
	<div class="dw-wpm-card">
		<h2><?php esc_html_e( 'PageSpeed Insights History', 'dw-wp-monitor' ); ?></h2>
		<?php if ( empty( $pagespeed_logs ) ) : ?>
			<p class="dw-muted"><?php esc_html_e( 'No PageSpeed assessments recorded yet.', 'dw-wp-monitor' ); ?></p>
		<?php else : ?>
			<table class="dw-wpm-table">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Date (UTC)', 'dw-wp-monitor' ); ?></th>
						<th><?php esc_html_e( 'Strategy', 'dw-wp-monitor' ); ?></th>
						<th><?php esc_html_e( 'Performance', 'dw-wp-monitor' ); ?></th>
						<th><?php esc_html_e( 'Accessibility', 'dw-wp-monitor' ); ?></th>
						<th><?php esc_html_e( 'Best Practices', 'dw-wp-monitor' ); ?></th>
						<th><?php esc_html_e( 'SEO', 'dw-wp-monitor' ); ?></th>
						<th><?php esc_html_e( 'LCP / CLS / TBT', 'dw-wp-monitor' ); ?></th>
						<th><?php esc_html_e( 'Status', 'dw-wp-monitor' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $pagespeed_logs as $log ) : ?>
						<tr>
							<td><?php echo esc_html( $log->checked_at ); ?></td>
							<td><?php echo esc_html( ucfirst( $log->strategy ) ); ?></td>
							<td><strong><?php echo null !== $log->performance_score ? (int) $log->performance_score : '—'; ?></strong></td>
							<td><?php echo null !== $log->accessibility_score ? (int) $log->accessibility_score : '—'; ?></td>
							<td><?php echo null !== $log->best_practices_score ? (int) $log->best_practices_score : '—'; ?></td>
							<td><?php echo null !== $log->seo_score ? (int) $log->seo_score : '—'; ?></td>
							<td>
								<?php
								if ( 'ok' === $log->status ) {
									echo esc_html(
										sprintf(
											'%s s / %s / %s ms',
											null !== $log->lcp_ms ? round( $log->lcp_ms / 1000, 2 ) : '—',
											null !== $log->cls ? $log->cls : '—',
											null !== $log->tbt_ms ? $log->tbt_ms : '—'
										)
									);
								} else {
									echo '<span class="dw-muted">—</span>';
								}
								?>
							</td>
							<td>
								<?php if ( 'ok' === $log->status ) : ?>
									<span class="dw-badge dw-badge-green">OK</span>
								<?php else : ?>
									<span class="dw-badge dw-badge-red" title="<?php echo esc_attr( $log->error_message ); ?>">Error</span>
									<div class="dw-cell-sub"><?php echo esc_html( $log->error_message ); ?></div>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
	</div>

	<!-- Two-column Logs: Uptime & Activity -->
	<div class="dw-two-col">
		<div class="dw-wpm-card">
			<h2><?php esc_html_e( 'Recent Uptime Checks', 'dw-wp-monitor' ); ?></h2>
			<?php if ( empty( $uptime_logs ) ) : ?>
				<p class="dw-muted"><?php esc_html_e( 'No uptime pings recorded yet.', 'dw-wp-monitor' ); ?></p>
			<?php else : ?>
				<table class="dw-wpm-table">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Time (UTC)', 'dw-wp-monitor' ); ?></th>
							<th><?php esc_html_e( 'Status', 'dw-wp-monitor' ); ?></th>
							<th><?php esc_html_e( 'HTTP', 'dw-wp-monitor' ); ?></th>
							<th><?php esc_html_e( 'Latency', 'dw-wp-monitor' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $uptime_logs as $u ) : ?>
							<tr>
								<td><?php echo esc_html( $u->checked_at ); ?></td>
								<td>
									<span class="dw-badge <?php echo 'up' === $u->status ? 'dw-badge-green' : 'dw-badge-red'; ?>">
										<?php echo esc_html( strtoupper( $u->status ) ); ?>
									</span>
								</td>
								<td><?php echo (int) $u->http_code; ?></td>
								<td><?php echo (int) $u->response_ms; ?> ms</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>

		<div class="dw-wpm-card">
			<h2><?php esc_html_e( 'Activity Log', 'dw-wp-monitor' ); ?></h2>
			<?php if ( empty( $activity_logs ) ) : ?>
				<p class="dw-muted"><?php esc_html_e( 'No activity logged yet.', 'dw-wp-monitor' ); ?></p>
			<?php else : ?>
				<table class="dw-wpm-table">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Time (UTC)', 'dw-wp-monitor' ); ?></th>
							<th><?php esc_html_e( 'Event', 'dw-wp-monitor' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $activity_logs as $a ) : ?>
							<tr>
								<td style="white-space:nowrap;"><?php echo esc_html( $a->created_at ); ?></td>
								<td>
									<span class="dw-badge <?php echo 'error' === $a->severity ? 'dw-badge-red' : ( 'warning' === $a->severity ? 'dw-badge-amber' : 'dw-badge-muted' ); ?>">
										<?php echo esc_html( $a->severity ); ?>
									</span>
									<?php echo esc_html( $a->message ); ?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
	</div>
</div>
