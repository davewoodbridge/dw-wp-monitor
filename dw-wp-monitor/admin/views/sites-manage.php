<?php
/**
 * Sites & Groups Management view.
 *
 * @var array       $groups
 * @var array       $sites
 * @var object|null $edit_site
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$notice = isset( $_GET['notice'] ) ? sanitize_key( $_GET['notice'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
?>
<div class="wrap dw-wpm-wrap">
	<h1><?php esc_html_e( 'Sites & Groups', 'dw-wp-monitor' ); ?></h1>
	<p class="dw-wpm-subtitle"><?php esc_html_e( 'Manage monitored SOGC and client WordPress sites, and organize them into color-coded visual groups.', 'dw-wp-monitor' ); ?></p>

	<div id="dw-wpm-toast-container" aria-live="polite"></div>

	<?php if ( 'site_saved' === $notice ) : ?>
		<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Site saved successfully.', 'dw-wp-monitor' ); ?></p></div>
	<?php elseif ( 'site_deleted' === $notice ) : ?>
		<div class="notice notice-warning is-dismissible"><p><?php esc_html_e( 'Site deleted.', 'dw-wp-monitor' ); ?></p></div>
	<?php elseif ( 'group_saved' === $notice ) : ?>
		<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Group saved.', 'dw-wp-monitor' ); ?></p></div>
	<?php elseif ( 'group_deleted' === $notice ) : ?>
		<div class="notice notice-warning is-dismissible"><p><?php esc_html_e( 'Group deleted.', 'dw-wp-monitor' ); ?></p></div>
	<?php endif; ?>

	<div class="dw-two-col">
		<!-- Add / Edit Site Form -->
		<div class="dw-wpm-card">
			<h2><?php echo $edit_site ? esc_html__( 'Edit Site', 'dw-wp-monitor' ) : esc_html__( 'Add New Site', 'dw-wp-monitor' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="dw_wpm_save_site" />
				<input type="hidden" name="site_id" value="<?php echo $edit_site ? (int) $edit_site->id : 0; ?>" />
				<?php wp_nonce_field( 'dw_wpm_save_site' ); ?>

				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="dw-site-name"><?php esc_html_e( 'Site Name', 'dw-wp-monitor' ); ?></label></th>
						<td><input type="text" id="dw-site-name" name="name" class="regular-text" required value="<?php echo $edit_site ? esc_attr( $edit_site->name ) : ''; ?>" placeholder="e.g. SOGC Main Site" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="dw-site-url"><?php esc_html_e( 'Site URL', 'dw-wp-monitor' ); ?></label></th>
						<td><input type="url" id="dw-site-url" name="url" class="regular-text" required value="<?php echo $edit_site ? esc_attr( $edit_site->url ) : ''; ?>" placeholder="https://example.com" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="dw-site-group"><?php esc_html_e( 'Group', 'dw-wp-monitor' ); ?></label></th>
						<td>
							<select id="dw-site-group" name="group_id">
								<?php foreach ( $groups as $g ) : ?>
									<option value="<?php echo (int) $g->id; ?>" <?php selected( $edit_site ? (int) $edit_site->group_id : 0, (int) $g->id ); ?>>
										<?php echo esc_html( $g->name ); ?>
									</option>
								<?php endforeach; ?>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="dw-site-key"><?php esc_html_e( 'Agent Secret Key', 'dw-wp-monitor' ); ?></label></th>
						<td>
							<input type="password" id="dw-site-key" name="api_key" class="regular-text code" autocomplete="off" <?php echo $edit_site ? '' : 'required'; ?> placeholder="<?php echo $edit_site ? esc_attr__( 'Leave blank to keep existing key', 'dw-wp-monitor' ) : esc_attr__( 'Paste key from Settings → DW Monitor Agent', 'dw-wp-monitor' ); ?>" />
							<p class="description"><?php esc_html_e( 'Copied from the DW WP Monitor Agent settings page on the target site. Encrypted at rest.', 'dw-wp-monitor' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="dw-site-notes"><?php esc_html_e( 'Notes', 'dw-wp-monitor' ); ?></label></th>
						<td><textarea id="dw-site-notes" name="notes" rows="2" class="regular-text"><?php echo $edit_site ? esc_textarea( $edit_site->notes ) : ''; ?></textarea></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Monthly Client Report', 'dw-wp-monitor' ); ?></th>
						<td>
							<label style="display:block;margin-bottom:6px;">
								<input type="checkbox" name="report_enabled" value="1" <?php checked( $edit_site && ! empty( $edit_site->report_enabled ) ? 1 : 0, 1 ); ?> />
								<?php esc_html_e( 'Email a branded 1-page PDF summary report monthly', 'dw-wp-monitor' ); ?>
							</label>
							<input type="text" id="dw-site-report-emails" name="report_emails" class="regular-text" value="<?php echo $edit_site && ! empty( $edit_site->report_emails ) ? esc_attr( $edit_site->report_emails ) : ''; ?>" placeholder="client@example.com, team@example.com" />
							<p class="description"><?php esc_html_e( 'Recipient email(s) for the monthly PDF care report (comma-separated).', 'dw-wp-monitor' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Scheduled Monitoring', 'dw-wp-monitor' ); ?></th>
						<td>
							<?php
							$mon_uptime    = $edit_site ? ( isset( $edit_site->monitor_uptime ) ? (int) $edit_site->monitor_uptime : (int) $edit_site->is_active ) : 1;
							$mon_sync      = $edit_site ? ( isset( $edit_site->monitor_sync ) ? (int) $edit_site->monitor_sync : (int) $edit_site->is_active ) : 1;
							$mon_pagespeed = $edit_site ? ( isset( $edit_site->monitor_pagespeed ) ? (int) $edit_site->monitor_pagespeed : (int) $edit_site->is_active ) : 1;
							?>
							<fieldset>
								<label style="display:block;margin-bottom:6px;">
									<input type="checkbox" name="monitor_uptime" value="1" <?php checked( $mon_uptime, 1 ); ?> />
									<strong><?php esc_html_e( 'Uptime Pings', 'dw-wp-monitor' ); ?></strong> &mdash; <?php esc_html_e( 'Include in scheduled uptime checks & downtime alerts', 'dw-wp-monitor' ); ?>
								</label>
								<label style="display:block;margin-bottom:6px;">
									<input type="checkbox" name="monitor_sync" value="1" <?php checked( $mon_sync, 1 ); ?> />
									<strong><?php esc_html_e( 'Telemetry Sync', 'dw-wp-monitor' ); ?></strong> &mdash; <?php esc_html_e( 'Include in scheduled WordPress/plugin/theme syncs & weekly backups', 'dw-wp-monitor' ); ?>
								</label>
								<label style="display:block;margin-bottom:6px;">
									<input type="checkbox" name="monitor_pagespeed" value="1" <?php checked( $mon_pagespeed, 1 ); ?> />
									<strong><?php esc_html_e( 'PageSpeed Scans', 'dw-wp-monitor' ); ?></strong> &mdash; <?php esc_html_e( 'Include in weekly Google PageSpeed Insights assessments', 'dw-wp-monitor' ); ?>
								</label>
								<label style="display:block;">
									<input type="checkbox" name="offsite_backup_enabled" value="1" <?php checked( $edit_site && ! empty( $edit_site->offsite_backup_enabled ) ? 1 : 0, 1 ); ?> />
									<strong><?php esc_html_e( 'Off-Site Full Backups (R2 / B2 / S3)', 'dw-wp-monitor' ); ?></strong> &mdash; <?php esc_html_e( 'Push full disaster-recovery backups (incl. uploads & plugins) to off-site cloud storage', 'dw-wp-monitor' ); ?>
								</label>
							</fieldset>
						</td>
					</tr>
				</table>

				<p class="submit">
					<button type="submit" class="button button-primary"><?php echo $edit_site ? esc_html__( 'Update Site', 'dw-wp-monitor' ) : esc_html__( 'Add Site', 'dw-wp-monitor' ); ?></button>
					<?php if ( $edit_site ) : ?>
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=dw-wpm-sites' ) ); ?>" class="button"><?php esc_html_e( 'Cancel', 'dw-wp-monitor' ); ?></a>
					<?php endif; ?>
				</p>
			</form>
		</div>

		<!-- Visual Groups Manager -->
		<div class="dw-wpm-card">
			<h2><?php esc_html_e( 'Site Groups', 'dw-wp-monitor' ); ?></h2>
			<p class="dw-muted"><?php esc_html_e( 'Groups visually separate your sites on the dashboard (e.g. SOGC vs. Clients).', 'dw-wp-monitor' ); ?></p>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="dw-inline-form">
				<input type="hidden" name="action" value="dw_wpm_save_group" />
				<input type="hidden" name="group_id" value="0" />
				<?php wp_nonce_field( 'dw_wpm_save_group' ); ?>
				<input type="text" name="group_name" required placeholder="<?php esc_attr_e( 'New group name...', 'dw-wp-monitor' ); ?>" />
				<input type="color" name="group_color" value="#7c3aed" title="<?php esc_attr_e( 'Group badge color', 'dw-wp-monitor' ); ?>" />
				<button type="submit" class="button button-secondary"><?php esc_html_e( 'Add Group', 'dw-wp-monitor' ); ?></button>
			</form>

			<table class="dw-wpm-table" style="margin-top: 16px;">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Group', 'dw-wp-monitor' ); ?></th>
						<th><?php esc_html_e( 'Color', 'dw-wp-monitor' ); ?></th>
						<th class="dw-col-actions"><?php esc_html_e( 'Actions', 'dw-wp-monitor' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $groups as $g ) : ?>
						<tr>
							<td>
								<span class="dw-group-pill" style="background: <?php echo esc_attr( $g->color ); ?>;"><?php echo esc_html( $g->name ); ?></span>
							</td>
							<td><code><?php echo esc_html( $g->color ); ?></code></td>
							<td class="dw-col-actions">
								<?php if ( count( $groups ) > 1 ) : ?>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;" onsubmit="return confirm('Delete this group? Sites in it will be moved to another group.');">
										<input type="hidden" name="action" value="dw_wpm_delete_group" />
										<input type="hidden" name="group_id" value="<?php echo (int) $g->id; ?>" />
										<?php wp_nonce_field( 'dw_wpm_delete_group_' . (int) $g->id ); ?>
										<button type="submit" class="button button-small button-link-delete"><?php esc_html_e( 'Delete', 'dw-wp-monitor' ); ?></button>
									</form>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
	</div>

	<!-- Existing Sites Table -->
	<div class="dw-wpm-card" style="margin-top: 20px;">
		<h2><?php esc_html_e( 'All Configured Sites', 'dw-wp-monitor' ); ?></h2>
		<?php if ( empty( $sites ) ) : ?>
			<p class="dw-muted"><?php esc_html_e( 'No sites configured yet.', 'dw-wp-monitor' ); ?></p>
		<?php else : ?>
			<table class="dw-wpm-table">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Name', 'dw-wp-monitor' ); ?></th>
						<th><?php esc_html_e( 'Group', 'dw-wp-monitor' ); ?></th>
						<th><?php esc_html_e( 'URL', 'dw-wp-monitor' ); ?></th>
						<th><?php esc_html_e( 'Monthly Report', 'dw-wp-monitor' ); ?></th>
						<th><?php esc_html_e( 'Monitoring', 'dw-wp-monitor' ); ?></th>
						<th class="dw-col-actions"><?php esc_html_e( 'Actions', 'dw-wp-monitor' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $sites as $s ) : ?>
						<tr>
							<td><strong><?php echo esc_html( $s->name ); ?></strong></td>
							<td>
								<?php if ( ! empty( $s->group_name ) ) : ?>
									<span class="dw-group-pill" style="background: <?php echo esc_attr( $s->group_color ? $s->group_color : '#1d4ed8' ); ?>;">
										<?php echo esc_html( $s->group_name ); ?>
									</span>
								<?php else : ?>
									<span class="dw-muted"><?php esc_html_e( 'Unassigned', 'dw-wp-monitor' ); ?></span>
								<?php endif; ?>
							</td>
							<td><code><?php echo esc_html( $s->url ); ?></code></td>
							<td>
								<?php if ( ! empty( $s->report_enabled ) ) : ?>
									<span class="dw-badge dw-badge-green" title="<?php echo esc_attr( $s->report_emails ); ?>"><?php esc_html_e( 'PDF Enabled', 'dw-wp-monitor' ); ?></span>
								<?php else : ?>
									<span class="dw-muted"><?php esc_html_e( 'Off', 'dw-wp-monitor' ); ?></span>
								<?php endif; ?>
							</td>
							<td>
								<?php
								$s_up = isset( $s->monitor_uptime ) ? (int) $s->monitor_uptime : (int) $s->is_active;
								$s_sy = isset( $s->monitor_sync ) ? (int) $s->monitor_sync : (int) $s->is_active;
								$s_ps = isset( $s->monitor_pagespeed ) ? (int) $s->monitor_pagespeed : (int) $s->is_active;
								if ( ! $s_up && ! $s_sy && ! $s_ps ) {
									echo '<span class="dw-badge dw-badge-muted">' . esc_html__( 'Paused', 'dw-wp-monitor' ) . '</span>';
								} else {
									echo '<div class="dw-indicators">';
									if ( $s_up ) {
										echo '<span class="dw-badge dw-badge-green">Ping</span>';
									}
									if ( $s_sy ) {
										echo '<span class="dw-badge dw-badge-green">Sync</span>';
									}
									if ( $s_ps ) {
										echo '<span class="dw-badge dw-badge-green">PSI</span>';
									}
									if ( ! empty( $s->offsite_backup_enabled ) ) {
										echo '<span class="dw-badge dw-badge-green">Off-Site</span>';
									}
									echo '</div>';
								}
								?>
							</td>
							<td class="dw-col-actions">
								<button type="button" class="button button-small dw-action-test" data-site-id="<?php echo (int) $s->id; ?>"><?php esc_html_e( 'Test Connection', 'dw-wp-monitor' ); ?></button>
								<a href="<?php echo esc_url( admin_url( 'admin.php?page=dw-wpm-sites&edit_site=' . (int) $s->id ) ); ?>" class="button button-small"><?php esc_html_e( 'Edit', 'dw-wp-monitor' ); ?></a>
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;" onsubmit="return confirm('Delete this site and all of its monitoring logs?');">
									<input type="hidden" name="action" value="dw_wpm_delete_site" />
									<input type="hidden" name="site_id" value="<?php echo (int) $s->id; ?>" />
									<?php wp_nonce_field( 'dw_wpm_delete_site_' . (int) $s->id ); ?>
									<button type="submit" class="button button-small button-link-delete"><?php esc_html_e( 'Delete', 'dw-wp-monitor' ); ?></button>
								</form>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
	</div>
</div>
