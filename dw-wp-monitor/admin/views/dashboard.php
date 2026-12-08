<?php
/**
 * Main Dashboard view for DW WP Monitor.
 *
 * @var array $groups
 * @var array $sites
 * @var array $settings
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Group sites by group_id.
$grouped_sites = array();
$unassigned    = array();

$total_sites     = count( $sites );
$sites_up        = 0;
$sites_down      = 0;
$total_p_updates = 0;
$ps_flagged      = 0;

foreach ( $sites as $site ) {
	$s_mon_up = ! isset( $site->monitor_uptime ) || (int) $site->monitor_uptime === 1;
	$s_mon_ps = ! isset( $site->monitor_pagespeed ) || (int) $site->monitor_pagespeed === 1;
	if ( $s_mon_up && 'up' === $site->status ) {
		++$sites_up;
	} elseif ( $s_mon_up && 'down' === $site->status ) {
		++$sites_down;
	}
	$total_p_updates += (int) $site->plugin_updates_count;
	if ( $s_mon_ps && (int) $site->ps_flagged === 1 ) {
		++$ps_flagged;
	}

	if ( ! empty( $site->group_id ) ) {
		$grouped_sites[ (int) $site->group_id ][] = $site;
	} else {
		$unassigned[] = $site;
	}
}

/**
 * Helper to pick a CSS class for a PageSpeed score.
 *
 * @param int|null $score Score 0-100.
 * @return string
 */
$ps_badge_class = static function ( $score ) {
	if ( null === $score || '' === $score ) {
		return 'dw-badge-muted';
	}
	$s = (int) $score;
	if ( $s >= 90 ) {
		return 'dw-badge-green';
	}
	if ( $s >= 50 ) {
		return 'dw-badge-amber';
	}
	return 'dw-badge-red';
};
?>
<div class="wrap dw-wpm-wrap">
	<div class="dw-wpm-header">
		<div>
			<h1><?php esc_html_e( 'DW WP Monitor', 'dw-wp-monitor' ); ?></h1>
			<p class="dw-wpm-subtitle"><?php esc_html_e( 'Centralized WordPress health, uptime, PageSpeed, and plugin update management.', 'dw-wp-monitor' ); ?></p>
		</div>
		<div class="dw-wpm-header-actions">
			<button type="button" class="button button-secondary" id="dw-wpm-ping-all">
				<span class="dashicons dashicons-heart"></span> <?php esc_html_e( 'Ping All Now', 'dw-wp-monitor' ); ?>
			</button>
			<button type="button" class="button button-secondary" id="dw-wpm-sync-all">
				<span class="dashicons dashicons-update"></span> <?php esc_html_e( 'Sync All Sites', 'dw-wp-monitor' ); ?>
			</button>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=dw-wpm-sites' ) ); ?>" class="button button-primary">
				<span class="dashicons dashicons-plus-alt2"></span> <?php esc_html_e( 'Add Site / Group', 'dw-wp-monitor' ); ?>
			</a>
		</div>
	</div>

	<div id="dw-wpm-toast-container" aria-live="polite"></div>

	<!-- KPI Summary Cards -->
	<div class="dw-wpm-kpi-grid">
		<div class="dw-wpm-kpi-card">
			<span class="dw-kpi-label"><?php esc_html_e( 'Monitored Sites', 'dw-wp-monitor' ); ?></span>
			<strong class="dw-kpi-value"><?php echo (int) $total_sites; ?></strong>
			<span class="dw-kpi-meta"><?php echo esc_html( sprintf( '%d up · %d down', $sites_up, $sites_down ) ); ?></span>
		</div>
		<div class="dw-wpm-kpi-card <?php echo $sites_down > 0 ? 'dw-kpi-alert' : ''; ?>">
			<span class="dw-kpi-label"><?php esc_html_e( 'Downtime Alerts', 'dw-wp-monitor' ); ?></span>
			<strong class="dw-kpi-value"><?php echo (int) $sites_down; ?></strong>
			<span class="dw-kpi-meta">
				<?php
				echo $settings['uptime_enabled']
					? esc_html( sprintf( 'Pinging every %d min', (int) $settings['uptime_interval'] ) )
					: esc_html__( 'Uptime checks paused', 'dw-wp-monitor' );
				?>
			</span>
		</div>
		<div class="dw-wpm-kpi-card <?php echo $total_p_updates > 0 ? 'dw-kpi-warn' : ''; ?>">
			<span class="dw-kpi-label"><?php esc_html_e( 'Plugin Updates Pending', 'dw-wp-monitor' ); ?></span>
			<strong class="dw-kpi-value"><?php echo (int) $total_p_updates; ?></strong>
			<span class="dw-kpi-meta"><?php esc_html_e( 'Across all monitored sites', 'dw-wp-monitor' ); ?></span>
		</div>
		<div class="dw-wpm-kpi-card <?php echo $ps_flagged > 0 ? 'dw-kpi-alert' : ''; ?>">
			<span class="dw-kpi-label"><?php esc_html_e( 'PageSpeed Flags', 'dw-wp-monitor' ); ?></span>
			<strong class="dw-kpi-value"><?php echo (int) $ps_flagged; ?></strong>
			<span class="dw-kpi-meta">
				<?php
				echo $settings['pagespeed_enabled']
					? esc_html( sprintf( 'Weekly (%s · %s)', ucfirst( $settings['pagespeed_day'] ), ucfirst( $settings['pagespeed_strategy'] ) ) )
					: esc_html__( 'Weekly scan paused', 'dw-wp-monitor' );
				?>
			</span>
		</div>
	</div>

	<?php if ( empty( $sites ) ) : ?>
		<div class="dw-wpm-empty">
			<h2><?php esc_html_e( 'No sites added yet', 'dw-wp-monitor' ); ?></h2>
			<p><?php esc_html_e( 'Install the DW WP Monitor Agent companion plugin on your SOGC and client WordPress sites, then add them under Sites & Groups.', 'dw-wp-monitor' ); ?></p>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=dw-wpm-sites' ) ); ?>" class="button button-primary button-hero">
				<?php esc_html_e( 'Add Your First Site', 'dw-wp-monitor' ); ?>
			</a>
		</div>
	<?php else : ?>
		<!-- Group Filter Bar -->
		<div class="dw-wpm-filter-bar" role="tablist">
			<button type="button" class="dw-filter-tab is-active" data-group="all">
				<?php esc_html_e( 'All Groups', 'dw-wp-monitor' ); ?> <span class="dw-tab-count"><?php echo (int) $total_sites; ?></span>
			</button>
			<?php foreach ( $groups as $group ) : ?>
				<?php $g_count = isset( $grouped_sites[ (int) $group->id ] ) ? count( $grouped_sites[ (int) $group->id ] ) : 0; ?>
				<button type="button" class="dw-filter-tab" data-group="group-<?php echo (int) $group->id; ?>">
					<span class="dw-color-dot" style="background: <?php echo esc_attr( $group->color ); ?>;"></span>
					<?php echo esc_html( $group->name ); ?>
					<span class="dw-tab-count"><?php echo (int) $g_count; ?></span>
				</button>
			<?php endforeach; ?>
			<?php if ( ! empty( $unassigned ) ) : ?>
				<button type="button" class="dw-filter-tab" data-group="group-0">
					<?php esc_html_e( 'Unassigned', 'dw-wp-monitor' ); ?>
					<span class="dw-tab-count"><?php echo count( $unassigned ); ?></span>
				</button>
			<?php endif; ?>
		</div>

		<?php
		// Render each visually separated group section.
		$render_sections = array();
		foreach ( $groups as $group ) {
			$g_sites = isset( $grouped_sites[ (int) $group->id ] ) ? $grouped_sites[ (int) $group->id ] : array();
			if ( ! empty( $g_sites ) ) {
				$render_sections[] = array(
					'key'   => 'group-' . (int) $group->id,
					'name'  => $group->name,
					'color' => $group->color,
					'sites' => $g_sites,
				);
			}
		}
		if ( ! empty( $unassigned ) ) {
			$render_sections[] = array(
				'key'   => 'group-0',
				'name'  => __( 'Unassigned Sites', 'dw-wp-monitor' ),
				'color' => '#64748b',
				'sites' => $unassigned,
			);
		}
		?>

		<?php foreach ( $render_sections as $section ) : ?>
			<section class="dw-wpm-group-section" data-group-section="<?php echo esc_attr( $section['key'] ); ?>" style="--dw-group-color: <?php echo esc_attr( $section['color'] ); ?>;">
				<header class="dw-wpm-group-header">
					<div class="dw-group-title-wrap">
						<span class="dw-group-pill" style="background: <?php echo esc_attr( $section['color'] ); ?>;">
							<?php echo esc_html( $section['name'] ); ?>
						</span>
						<span class="dw-group-meta">
							<?php
							echo esc_html(
								sprintf(
									_n( '%d site', '%d sites', count( $section['sites'] ), 'dw-wp-monitor' ),
									count( $section['sites'] )
								)
							);
							?>
						</span>
					</div>
				</header>

				<div class="dw-wpm-table-wrap">
					<table class="dw-wpm-table">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Site', 'dw-wp-monitor' ); ?></th>
								<th><?php esc_html_e( 'Uptime', 'dw-wp-monitor' ); ?></th>
								<th><?php esc_html_e( 'WordPress & Env', 'dw-wp-monitor' ); ?></th>
								<th><?php esc_html_e( 'Updates', 'dw-wp-monitor' ); ?></th>
								<th title="<?php esc_attr_e( 'Performance / Accessibility / SEO', 'dw-wp-monitor' ); ?>"><?php esc_html_e( 'PageSpeed (P/A/S)', 'dw-wp-monitor' ); ?></th>
								<th><?php esc_html_e( 'Indicators', 'dw-wp-monitor' ); ?></th>
								<th class="dw-col-actions"><?php esc_html_e( 'Actions', 'dw-wp-monitor' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $section['sites'] as $site ) : ?>
								<?php
								$detail_url   = admin_url( 'admin.php?page=dw-wpm-site&site_id=' . (int) $site->id );
								$uptime_7d    = DW_WPM_DB::get_uptime_percentage( $site->id, 7 );
								$php_eol      = ! empty( $site->php_version ) && version_compare( $site->php_version, '8.1', '<' );
								$ssl_days     = null;
								if ( ! empty( $site->ssl_expiry_at ) ) {
									$ssl_days = (int) floor( ( strtotime( $site->ssl_expiry_at . ' UTC' ) - time() ) / DAY_IN_SECONDS );
								}
								$mon_uptime    = ! isset( $site->monitor_uptime ) || (int) $site->monitor_uptime === 1;
								$mon_sync      = ! isset( $site->monitor_sync ) || (int) $site->monitor_sync === 1;
								$mon_pagespeed = ! isset( $site->monitor_pagespeed ) || (int) $site->monitor_pagespeed === 1;

								$row_classes = array( 'dw-site-row' );
								if ( $mon_uptime && 'down' === $site->status ) {
									$row_classes[] = 'is-down';
								} elseif ( $mon_pagespeed && (int) $site->ps_flagged === 1 ) {
									$row_classes[] = 'is-flagged';
								}
								if ( (int) $site->is_active === 0 ) {
									$row_classes[] = 'is-paused';
								}

								$site_payload    = ! empty( $site->status_payload ) ? json_decode( $site->status_payload, true ) : array();
								$pending_plugins = array();
								$pending_themes  = array();
								if ( is_array( $site_payload ) ) {
									if ( ! empty( $site_payload['plugins'] ) && is_array( $site_payload['plugins'] ) ) {
										foreach ( $site_payload['plugins'] as $pl ) {
											if ( ! empty( $pl['update_available'] ) && ! empty( $pl['file'] ) ) {
												$pending_plugins[] = array(
													'file' => (string) $pl['file'],
													'name' => ! empty( $pl['name'] ) ? (string) $pl['name'] : (string) $pl['file'],
												);
											}
										}
									}
									if ( ! empty( $site_payload['themes'] ) && is_array( $site_payload['themes'] ) ) {
										foreach ( $site_payload['themes'] as $th ) {
											if ( ! empty( $th['update_available'] ) && ! empty( $th['stylesheet'] ) ) {
												$pending_themes[] = array(
													'stylesheet' => (string) $th['stylesheet'],
													'name'       => ! empty( $th['name'] ) ? (string) $th['name'] : (string) $th['stylesheet'],
												);
											}
										}
									} elseif ( ! empty( $site_payload['themes_updates'] ) && is_array( $site_payload['themes_updates'] ) ) {
										foreach ( $site_payload['themes_updates'] as $tu ) {
											if ( ! empty( $tu['stylesheet'] ) ) {
												$pending_themes[] = array(
													'stylesheet' => (string) $tu['stylesheet'],
													'name'       => ! empty( $tu['name'] ) ? (string) $tu['name'] : (string) $tu['stylesheet'],
												);
											}
										}
									}
								}
								$pending_total = count( $pending_plugins ) + count( $pending_themes );
								?>
								<tr class="<?php echo esc_attr( implode( ' ', $row_classes ) ); ?>"
									data-site-id="<?php echo (int) $site->id; ?>"
									data-monitor-uptime="<?php echo $mon_uptime ? '1' : '0'; ?>"
									data-monitor-sync="<?php echo $mon_sync ? '1' : '0'; ?>"
									data-monitor-pagespeed="<?php echo $mon_pagespeed ? '1' : '0'; ?>">
									<td>
										<div class="dw-site-name">
											<a href="<?php echo esc_url( $detail_url ); ?>"><strong><?php echo esc_html( $site->name ); ?></strong></a>
											<?php if ( (int) $site->is_active === 0 ) : ?>
												<span class="dw-badge dw-badge-muted"><?php esc_html_e( 'Paused', 'dw-wp-monitor' ); ?></span>
											<?php endif; ?>
										</div>
										<a href="<?php echo esc_url( $site->url ); ?>" target="_blank" rel="noopener noreferrer" class="dw-site-url">
											<?php echo esc_html( preg_replace( '#^https?://#', '', $site->url ) ); ?> &#8599;
										</a>
									</td>

									<td>
										<?php if ( ! $mon_uptime ) : ?>
											<span class="dw-badge dw-badge-muted"><?php esc_html_e( 'Off', 'dw-wp-monitor' ); ?></span>
										<?php elseif ( 'up' === $site->status ) : ?>
											<span class="dw-badge dw-badge-green">● <?php esc_html_e( 'UP', 'dw-wp-monitor' ); ?></span>
										<?php elseif ( 'down' === $site->status ) : ?>
											<span class="dw-badge dw-badge-red">● <?php esc_html_e( 'DOWN', 'dw-wp-monitor' ); ?></span>
										<?php else : ?>
											<span class="dw-badge dw-badge-muted">● <?php esc_html_e( 'Unknown', 'dw-wp-monitor' ); ?></span>
										<?php endif; ?>
										<?php if ( $mon_uptime ) : ?>
											<div class="dw-cell-sub">
												<?php if ( (int) $site->last_response_ms > 0 ) : ?>
													<?php echo (int) $site->last_response_ms; ?> ms
												<?php endif; ?>
												<?php if ( null !== $uptime_7d ) : ?>
													· <?php echo esc_html( $uptime_7d ); ?>% (7d)
												<?php endif; ?>
											</div>
										<?php endif; ?>
									</td>

									<td>
										<div class="dw-cell-main">
											<?php if ( ! empty( $site->wp_version ) ) : ?>
												<span>WP <?php echo esc_html( $site->wp_version ); ?></span>
												<?php if ( (int) $site->wp_update_available === 1 ) : ?>
													<a href="<?php echo esc_url( $detail_url . '#wp-core' ); ?>" class="dw-badge dw-badge-amber dw-badge-link" title="<?php echo esc_attr( 'Update WordPress to ' . $site->wp_latest_version ); ?>">
														&rarr; <?php echo esc_html( $site->wp_latest_version ); ?>
													</a>
												<?php endif; ?>
											<?php else : ?>
												<span class="dw-muted"><?php esc_html_e( 'Not synced', 'dw-wp-monitor' ); ?></span>
											<?php endif; ?>
										</div>
										<?php if ( ! empty( $site->php_version ) ) : ?>
											<div class="dw-cell-sub">
												PHP <?php echo esc_html( $site->php_version ); ?>
												<?php if ( $php_eol ) : ?>
													<span class="dw-badge dw-badge-red"><?php esc_html_e( 'EOL', 'dw-wp-monitor' ); ?></span>
												<?php endif; ?>
											</div>
										<?php endif; ?>
									</td>

									<td>
										<a href="<?php echo esc_url( $detail_url . '#plugins' ); ?>" class="dw-updates-link">
											<?php if ( (int) $site->plugin_updates_count > 0 ) : ?>
												<span class="dw-badge dw-badge-amber">
													<?php echo (int) $site->plugin_updates_count; ?> <?php esc_html_e( 'Plugin(s)', 'dw-wp-monitor' ); ?>
												</span>
											<?php elseif ( ! empty( $site->last_sync_at ) ) : ?>
												<span class="dw-badge dw-badge-green"><?php esc_html_e( 'Up to date', 'dw-wp-monitor' ); ?></span>
											<?php else : ?>
												<span class="dw-muted">&mdash;</span>
											<?php endif; ?>
										</a>
										<?php if ( (int) $site->theme_updates_count > 0 ) : ?>
											<div class="dw-cell-sub">
												<a href="<?php echo esc_url( $detail_url . '#themes' ); ?>" class="dw-updates-link">
													<?php echo esc_html( sprintf( '%d theme update(s)', (int) $site->theme_updates_count ) ); ?>
												</a>
											</div>
										<?php endif; ?>
									</td>

									<td>
										<?php if ( ! $mon_pagespeed ) : ?>
											<span class="dw-badge dw-badge-muted"><?php esc_html_e( 'Off', 'dw-wp-monitor' ); ?></span>
										<?php else : ?>
											<?php
											$site_ps_mobile  = isset( $latest_ps[ (int) $site->id ]['mobile'] ) ? $latest_ps[ (int) $site->id ]['mobile'] : null;
											$site_ps_desktop = isset( $latest_ps[ (int) $site->id ]['desktop'] ) ? $latest_ps[ (int) $site->id ]['desktop'] : null;
											$show_desktop    = ( 'mobile' !== $settings['pagespeed_strategy'] || null !== $site_ps_desktop || ( null !== $site->ps_desktop_score && '' !== $site->ps_desktop_score ) );

											$render_ps_row = static function ( $label, $perf, $a11y, $seo ) use ( $ps_badge_class ) {
												$full = ( 'M' === $label ) ? 'Mobile' : 'Desktop';
												echo '<div class="dw-ps-row">';
												echo '<span class="dw-ps-strat" title="' . esc_attr( $full ) . '">' . esc_html( $label ) . '</span>';
												echo '<span class="dw-ps-pill ' . esc_attr( $ps_badge_class( $perf ) ) . '" title="' . esc_attr( $full . ' Performance' ) . '">P ' . ( null !== $perf && '' !== $perf ? (int) $perf : '&mdash;' ) . '</span>';
												echo '<span class="dw-ps-pill ' . esc_attr( $ps_badge_class( $a11y ) ) . '" title="' . esc_attr( $full . ' Accessibility' ) . '">A ' . ( null !== $a11y && '' !== $a11y ? (int) $a11y : '&mdash;' ) . '</span>';
												echo '<span class="dw-ps-pill ' . esc_attr( $ps_badge_class( $seo ) ) . '" title="' . esc_attr( $full . ' SEO' ) . '">S ' . ( null !== $seo && '' !== $seo ? (int) $seo : '&mdash;' ) . '</span>';
												echo '</div>';
											};
											?>
											<div class="dw-ps-stack">
												<?php
												if ( 'desktop' !== $settings['pagespeed_strategy'] || null !== $site_ps_mobile || ( null !== $site->ps_mobile_score && '' !== $site->ps_mobile_score ) ) {
													$render_ps_row(
														'M',
														$site_ps_mobile ? $site_ps_mobile->performance_score : $site->ps_mobile_score,
														$site_ps_mobile ? $site_ps_mobile->accessibility_score : null,
														$site_ps_mobile ? $site_ps_mobile->seo_score : null
													);
												}
												if ( $show_desktop ) {
													$render_ps_row(
														'D',
														$site_ps_desktop ? $site_ps_desktop->performance_score : $site->ps_desktop_score,
														$site_ps_desktop ? $site_ps_desktop->accessibility_score : null,
														$site_ps_desktop ? $site_ps_desktop->seo_score : null
													);
												}
												?>
											</div>
											<?php if ( (int) $site->ps_flagged === 1 ) : ?>
												<div class="dw-cell-sub">
													<span class="dw-flag-text">
														&#9873;
														<?php echo 'error' === $site->ps_status ? esc_html__( 'Scan failed', 'dw-wp-monitor' ) : esc_html__( 'Score dropped', 'dw-wp-monitor' ); ?>
													</span>
												</div>
											<?php endif; ?>
										<?php endif; ?>
									</td>

									<td>
										<div class="dw-indicators">
											<?php if ( null !== $ssl_days ) : ?>
												<span class="dw-badge <?php echo $ssl_days <= 14 ? 'dw-badge-red' : ( $ssl_days <= 30 ? 'dw-badge-amber' : 'dw-badge-muted' ); ?>" title="<?php echo esc_attr( 'SSL expires: ' . $site->ssl_expiry_at . ' UTC' ); ?>">
													SSL <?php echo (int) $ssl_days; ?>d
												</span>
											<?php endif; ?>
											<?php if ( (int) $site->wp_debug === 1 ) : ?>
												<span class="dw-badge dw-badge-amber" title="<?php esc_attr_e( 'WP_DEBUG is enabled', 'dw-wp-monitor' ); ?>">DEBUG</span>
											<?php endif; ?>
											<?php if ( (int) $site->blog_public === 0 ) : ?>
												<span class="dw-badge dw-badge-red" title="<?php esc_attr_e( 'Search engines discouraged', 'dw-wp-monitor' ); ?>">NOINDEX</span>
											<?php endif; ?>
											<?php if ( (int) $site->health_critical > 0 ) : ?>
												<?php
												$crit_tooltip = __( 'Site Health critical issue — click to inspect', 'dw-wp-monitor' );
												if ( ! empty( $site_payload['site_health']['critical_issues'] ) && is_array( $site_payload['site_health']['critical_issues'] ) ) {
													$labels = array();
													foreach ( $site_payload['site_health']['critical_issues'] as $ci ) {
														if ( ! empty( $ci['label'] ) ) {
															$labels[] = '• ' . $ci['label'];
														}
													}
													if ( ! empty( $labels ) ) {
														$crit_tooltip = "Site Health Critical:\n" . implode( "\n", $labels );
													}
												}
												?>
												<a href="<?php echo esc_url( $detail_url . '#site-health' ); ?>" class="dw-badge dw-badge-red dw-badge-link" title="<?php echo esc_attr( $crit_tooltip ); ?>">
													<?php echo (int) $site->health_critical; ?> Crit
												</a>
											<?php endif; ?>
										</div>
									</td>

									<td class="dw-col-actions">
										<?php if ( $pending_total > 0 ) : ?>
											<button type="button"
												class="button button-small button-primary dw-action-update-site-all"
												data-site-id="<?php echo (int) $site->id; ?>"
												data-site-name="<?php echo esc_attr( $site->name ); ?>"
												data-plugins="<?php echo esc_attr( wp_json_encode( $pending_plugins ) ); ?>"
												data-themes="<?php echo esc_attr( wp_json_encode( $pending_themes ) ); ?>"
												title="<?php esc_attr_e( 'Sequentially update all pending plugins and themes on this site', 'dw-wp-monitor' ); ?>">
												<?php echo esc_html( sprintf( 'Update All (%d)', $pending_total ) ); ?>
											</button>
										<?php endif; ?>
										<a href="<?php echo esc_url( $detail_url ); ?>" class="button button-small <?php echo $pending_total > 0 ? '' : 'button-primary'; ?>"><?php esc_html_e( 'Manage', 'dw-wp-monitor' ); ?></a>
										<button type="button" class="button button-small dw-action-sync" data-site-id="<?php echo (int) $site->id; ?>" title="<?php esc_attr_e( 'Sync WordPress telemetry', 'dw-wp-monitor' ); ?>"><?php esc_html_e( 'Sync', 'dw-wp-monitor' ); ?></button>
										<button type="button" class="button button-small dw-action-ping" data-site-id="<?php echo (int) $site->id; ?>" title="<?php esc_attr_e( 'Ping site now', 'dw-wp-monitor' ); ?>"><?php esc_html_e( 'Ping', 'dw-wp-monitor' ); ?></button>
										<button type="button" class="button button-small dw-action-pagespeed" data-site-id="<?php echo (int) $site->id; ?>" title="<?php esc_attr_e( 'Run PageSpeed scan now', 'dw-wp-monitor' ); ?>"><?php esc_html_e( 'PSI', 'dw-wp-monitor' ); ?></button>
									</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			</section>
		<?php endforeach; ?>
	<?php endif; ?>
</div>
