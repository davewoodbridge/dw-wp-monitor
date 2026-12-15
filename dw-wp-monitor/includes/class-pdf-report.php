<?php
/**
 * Zero-dependency pure-PHP 1-page branded PDF generator for DW WP Monitor.
 *
 * Styled with the davewoodbridge.com editorial color palette (#F8F7F4, #2F4F3E,
 * #1C1F1D, #4A524D, #E2E0D8) and exact vector stylized "D" favicon mark.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DW_WPM_PDF_Report {

	const PAGE_W = 612.0; // US Letter width in pt (8.5 in).
	const PAGE_H = 792.0; // US Letter height in pt (11 in).

	/**
	 * Accumulated PDF drawing commands for the single page.
	 *
	 * @var string
	 */
	private $stream = '';

	/**
	 * Build a complete 1-page PDF binary string from report data.
	 *
	 * @param array $report Structured report data from DW_WPM_Monthly_Report::collect_data().
	 * @return string Raw PDF bytes.
	 */
	public static function render( $report ) {
		$pdf = new self();
		$pdf->draw_page( $report );
		return $pdf->output_binary();
	}

	/**
	 * Draw the full 1-page editorial summary layout.
	 *
	 * @param array $r Report data.
	 */
	private function draw_page( $r ) {
		// Palette matching davewoodbridge.com/style.css.
		$c_bg          = '#F8F7F4';
		$c_surface     = '#FFFFFF';
		$c_border      = '#E2E0D8';
		$c_text        = '#1C1F1D';
		$c_muted       = '#4A524D';
		$c_accent      = '#2F4F3E';
		$c_success_bg  = '#EBF4EE';
		$c_success_txt = '#1D452D';
		$c_warn_bg     = '#FEF3C7';
		$c_warn_txt    = '#92400E';
		$c_err_bg      = '#FCEEEE';
		$c_err_txt     = '#8A2121';

		// 1. Page background + top forest accent strip.
		$this->rect( 0, 0, self::PAGE_W, self::PAGE_H, $c_bg );
		$this->rect( 0, 0, self::PAGE_W, 8, $c_accent );

		// 2. Branded Header (y = 22..78).
		$this->draw_stylized_d_logo( 36, 24, 42 );

		$this->text( 88, 41, 'Monthly Website Care Report', 16, true, $c_text );
		$sender_line = trim( $r['sender_name'] . ( $r['sender_website'] ? '  |  ' . $r['sender_website'] : '' ) );
		$this->text( 88, 57, $sender_line, 8.5, false, $c_muted );

		// Right side of header: Site Name, URL, Period pill.
		$this->text_right( 576, 37, $this->truncate( $r['site_name'], 34 ), 13, true, $c_accent );
		$clean_url = preg_replace( '#^https?://#', '', (string) $r['site_url'] );
		$this->text_right( 576, 51, $this->truncate( $clean_url, 42 ), 8.5, false, $c_muted );
		$this->pill_right( 576, 58, strtoupper( $r['period_label'] ), $c_success_bg, $c_success_txt, 7.5 );

		// Header divider.
		$this->line( 36, 84, 576, 84, $c_border, 1.0 );

		// 3. KPI Summary Cards (4 cards normally, or 5 compact cards when Off-Site Backups are active).
		$show_offsite = ! empty( $r['offsite_backups_enabled'] ) || ( ! empty( $r['backup_count'] ) && (int) $r['backup_count'] > 0 );
		$card_y       = 98;
		$card_h       = 76;
		$card_w       = $show_offsite ? 100 : 126;
		$gap          = $show_offsite ? 10 : 12;

		// KPI 1: Uptime.
		if ( empty( $r['monitor_uptime'] ) ) {
			$uptime_val = 'Not Tracked';
			$uptime_sub = 'Uptime pings disabled';
			$uptime_col = $c_muted;
		} else {
			$uptime_val = null !== $r['uptime']['uptime_pct'] ? number_format( (float) $r['uptime']['uptime_pct'], 2 ) . '%' : 'Monitored';
			$uptime_sub = $r['uptime']['total'] > 0
				? ( $show_offsite ? sprintf( 'Avg %d ms', (int) $r['uptime']['avg_ms'] ) : sprintf( 'Avg %d ms  |  %d checks', (int) $r['uptime']['avg_ms'], (int) $r['uptime']['total'] ) )
				: 'Active monitoring';
			$uptime_col = $c_accent;
		}

		// KPI 2: Updates Completed.
		$upd_total = (int) $r['updates_summary']['total'];
		$upd_core  = isset( $r['updates_summary']['core'] ) ? (int) $r['updates_summary']['core'] : 0;
		$upd_sub   = $upd_core > 0
			? sprintf( '%d core | %d plg | %d thm', $upd_core, (int) $r['updates_summary']['plugins'], (int) $r['updates_summary']['themes'] )
			: sprintf(
				'%d plugin%s | %d theme%s',
				(int) $r['updates_summary']['plugins'],
				1 === (int) $r['updates_summary']['plugins'] ? '' : 's',
				(int) $r['updates_summary']['themes'],
				1 === (int) $r['updates_summary']['themes'] ? '' : 's'
			);

		// KPI 3: Mobile PageSpeed.
		$ps_m = isset( $r['pagespeed']['mobile'] ) ? $r['pagespeed']['mobile'] : null;
		if ( empty( $r['monitor_pagespeed'] ) ) {
			$perf_val = 'Not Tracked';
			$perf_sub = 'PageSpeed disabled';
			$perf_col = $c_muted;
		} else {
			$perf_val = ( $ps_m && null !== $ps_m->performance_score ) ? ( (int) $ps_m->performance_score . ' / 100' ) : 'Pending';
			$perf_sub = $ps_m
				? sprintf(
					'A11y %s | SEO %s',
					null !== $ps_m->accessibility_score ? (int) $ps_m->accessibility_score : '-',
					null !== $ps_m->seo_score ? (int) $ps_m->seo_score : '-'
				)
				: 'Weekly scan';
			$perf_col = ( $ps_m && null !== $ps_m->performance_score ) ? $this->score_color( (int) $ps_m->performance_score ) : $c_muted;
		}

		// KPI 4: Security & SSL.
		$ssl_val = 'HTTPS Active';
		$ssl_col = $c_accent;
		if ( null !== $r['ssl_days'] ) {
			$ssl_val = $r['ssl_days'] > 0 ? sprintf( 'SSL %dd left', (int) $r['ssl_days'] ) : 'SSL Expired';
			$ssl_col = $r['ssl_days'] <= 14 ? $c_err_txt : ( $r['ssl_days'] <= 30 ? $c_warn_txt : $c_accent );
		}
		$env_sub = sprintf(
			'WP %s | PHP %s',
			$r['wp_version'] ? $r['wp_version'] : '-',
			$r['php_version'] ? preg_replace( '/^(\d+\.\d+).*$/', '$1', $r['php_version'] ) : '-'
		);

		$kpi_cards = array(
			array( 'UPTIME', $uptime_val, $uptime_sub, $uptime_col ),
			array( $show_offsite ? 'UPDATES' : 'UPDATES COMPLETED', (string) $upd_total, $upd_sub, $c_accent ),
		);

		if ( $show_offsite ) {
			$b_count     = isset( $r['backup_count'] ) ? (int) $r['backup_count'] : 0;
			$b_sub       = $b_count > 0
				? sprintf( '%d verified off-site', $b_count )
				: '0 in this period';
			$kpi_cards[] = array( 'OFF-SITE BACKUPS', (string) $b_count, $b_sub, $b_count > 0 ? $c_accent : $c_muted );
		}

		$kpi_cards[] = array( $show_offsite ? 'PAGESPEED' : 'PAGESPEED (MOBILE)', $perf_val, $perf_sub, $perf_col );
		$kpi_cards[] = array( 'SECURITY & CORE', $ssl_val, $env_sub, $ssl_col );

		foreach ( $kpi_cards as $k_idx => $kc ) {
			$kx = 36 + $k_idx * ( $card_w + $gap );
			$this->draw_kpi_card( $kx, $card_y, $card_w, $card_h, $kc[0], $kc[1], $kc[2], $kc[3], $show_offsite );
		}

		// 4. Two-Column Middle Section (y = 188..342).
		$mid_y = 188;
		$mid_h = 154;
		$mid_w = 264;

		// Left Card: Core & Environment Health.
		$this->rounded_rect( 36, $mid_y, $mid_w, $mid_h, 6, $c_surface, $c_border, 0.75 );
		$this->text( 50, $mid_y + 22, 'Environment & Site Health', 10.5, true, $c_text );
		$this->line( 50, $mid_y + 30, 36 + $mid_w - 14, $mid_y + 30, $c_border, 0.6 );

		$env_rows = array(
			array(
				'label' => 'WordPress Core',
				'value' => $r['wp_version'] ? 'v' . $r['wp_version'] : 'Not synced',
				'pill'  => $r['wp_update_available'] ? array( 'Update Ready', $c_warn_bg, $c_warn_txt ) : array( 'Up to Date', $c_success_bg, $c_success_txt ),
			),
			array(
				'label' => 'PHP Runtime',
				'value' => $r['php_version'] ? 'PHP ' . $r['php_version'] : '-',
				'pill'  => ( $r['php_version'] && version_compare( $r['php_version'], '8.1', '<' ) )
					? array( 'Upgrade Soon', $c_warn_bg, $c_warn_txt )
					: array( 'Supported', $c_success_bg, $c_success_txt ),
			),
			array(
				'label' => 'Active Theme',
				'value' => $this->truncate( $r['active_theme'] ? $r['active_theme'] : '-', 24 ),
				'pill'  => null,
			),
			array(
				'label' => 'SSL Certificate',
				'value' => $r['ssl_expiry_label'] ? $r['ssl_expiry_label'] : 'HTTPS',
				'pill'  => ( null !== $r['ssl_days'] && $r['ssl_days'] <= 14 )
					? array( 'Renewing', $c_err_bg, $c_err_txt )
					: array( 'Valid', $c_success_bg, $c_success_txt ),
			),
			array(
				'label' => 'Site Health',
				'value' => $r['health_critical'] > 0 ? sprintf( '%d critical item(s)', (int) $r['health_critical'] ) : 'No critical issues',
				'pill'  => $r['health_critical'] > 0
					? array( 'Attention', $c_err_bg, $c_err_txt )
					: array( 'Healthy', $c_success_bg, $c_success_txt ),
			),
		);

		$ry = $mid_y + 48;
		foreach ( $env_rows as $er ) {
			$this->text( 50, $ry, $er['label'], 8.5, false, $c_muted );
			if ( $er['pill'] ) {
				$this->text( 138, $ry, $er['value'], 8.5, true, $c_text );
				$this->pill_right( 36 + $mid_w - 14, $ry - 9, $er['pill'][0], $er['pill'][1], $er['pill'][2], 6.8 );
			} else {
				$this->text( 138, $ry, $er['value'], 8.5, true, $c_text );
			}
			$ry += 21;
		}

		// Right Card: PageSpeed Insights Summary.
		$rx = 36 + $mid_w + 12;
		$this->rounded_rect( $rx, $mid_y, $mid_w, $mid_h, 6, $c_surface, $c_border, 0.75 );
		$this->text( $rx + 14, $mid_y + 22, 'PageSpeed Insights (Mobile)', 10.5, true, $c_text );
		$this->line( $rx + 14, $mid_y + 30, $rx + $mid_w - 14, $mid_y + 30, $c_border, 0.6 );

		if ( empty( $r['monitor_pagespeed'] ) ) {
			$this->text( $rx + 14, $mid_y + 68, 'PageSpeed monitoring is disabled for this site.', 8.5, false, $c_muted );
			$this->text( $rx + 14, $mid_y + 84, 'Enable PageSpeed Scans in site settings if you would', 8.0, false, $c_muted );
			$this->text( $rx + 14, $mid_y + 96, 'like weekly Lighthouse scores included in this report.', 8.0, false, $c_muted );
		} elseif ( $ps_m ) {
			$bars = array(
				array( 'Performance', $ps_m->performance_score ),
				array( 'Accessibility', $ps_m->accessibility_score ),
				array( 'Best Practices', $ps_m->best_practices_score ),
				array( 'SEO', $ps_m->seo_score ),
			);
			$by = $mid_y + 48;
			foreach ( $bars as $bar ) {
				$score = null !== $bar[1] ? (int) $bar[1] : 0;
				$col   = $this->score_color( $score );
				$this->text( $rx + 14, $by, $bar[0], 8.5, false, $c_muted );
				// Bar track.
				$bar_x = $rx + 98;
				$bar_w = 114;
				$this->rounded_rect( $bar_x, $by - 7, $bar_w, 7, 3, '#ECEAE2', null, 0 );
				$fill_w = max( 4, round( ( min( 100, max( 0, $score ) ) / 100 ) * $bar_w, 1 ) );
				$this->rounded_rect( $bar_x, $by - 7, $fill_w, 7, 3, $col, null, 0 );
				$this->text_right( $rx + $mid_w - 14, $by, ( null !== $bar[1] ? $score . '/100' : '-' ), 8.5, true, $c_text );
				$by += 21;
			}

			// Core Web Vitals mini strip.
			$cwv_y = $mid_y + 135;
			$this->line( $rx + 14, $cwv_y - 11, $rx + $mid_w - 14, $cwv_y - 11, $c_border, 0.5 );
			$lcp = null !== $ps_m->lcp_ms ? number_format( $ps_m->lcp_ms / 1000, 2 ) . 's' : '-';
			$cls = null !== $ps_m->cls ? (string) $ps_m->cls : '-';
			$tbt = null !== $ps_m->tbt_ms ? (int) $ps_m->tbt_ms . 'ms' : '-';
			$this->text( $rx + 14, $cwv_y, "Core Web Vitals:   LCP {$lcp}   |   CLS {$cls}   |   TBT {$tbt}", 7.5, false, $c_muted );
		} else {
			$this->text( $rx + 14, $mid_y + 68, 'No PageSpeed scan recorded for this period yet.', 8.5, false, $c_muted );
			$this->text( $rx + 14, $mid_y + 84, 'Weekly assessments run automatically and will appear', 8.0, false, $c_muted );
			$this->text( $rx + 14, $mid_y + 96, 'here after the next scheduled scan.', 8.0, false, $c_muted );
		}

		// 5. Completed Maintenance & Updates Section.
		// Adjust height cleanly when the Off-Site Backup Log card is rendered below it.
		$maint_y = 356;
		$maint_h = $show_offsite ? 202 : 362;
		$this->rounded_rect( 36, $maint_y, 540, $maint_h, 6, $c_surface, $c_border, 0.75 );

		$this->text( 50, $maint_y + 23, 'Completed Maintenance & Updates', 11, true, $c_text );
		$count_label = sprintf( '%d logged action%s in %s', count( $r['completed_items'] ), 1 === count( $r['completed_items'] ) ? '' : 's', $r['period_label'] );
		$this->text_right( 562, $maint_y + 23, $count_label, 8.5, false, $c_muted );

		$items = $r['completed_items'];
		if ( empty( $items ) ) {
			// Reassuring zero-intervention summary box.
			$this->rounded_rect( 50, $maint_y + 40, 512, 62, 6, $c_success_bg, '#C7DFCF', 0.75 );
			$this->text( 66, $maint_y + 60, 'All Systems Monitored & Up to Date', 10.5, true, $c_success_txt );
			$this->text( 66, $maint_y + 76, 'Continuous uptime monitoring, SSL verification, and weekly performance checks ran throughout', 8.5, false, $c_text );
			$this->text( 66, $maint_y + 89, $r['period_label'] . '. All software remained current with no emergency maintenance required.', 8.5, false, $c_text );

			if ( ! $show_offsite ) {
				// Show ongoing care checklist when full card height is available.
				$this->text( 50, $maint_y + 130, 'Ongoing Care Checklist Included This Month', 9.5, true, $c_text );
				$checks = array(
					'Automated uptime & latency checks monitored continuously',
					'SSL certificate validity and expiration monitored automatically',
					'WordPress core, plugin, and theme versions audited for security updates',
					'Google PageSpeed Insights performance, accessibility, and SEO tracked',
				);
				$cy = $maint_y + 150;
				foreach ( $checks as $chk ) {
					$this->rounded_rect( 50, $cy - 7, 10, 10, 2, $c_accent, null, 0 );
					$this->text( 52.5, $cy + 0.5, 'v', 7, true, '#FFFFFF' );
					$this->text( 68, $cy + 1, $chk, 8.5, false, $c_muted );
					$cy += 22;
				}
			}
		} else {
			// Table Header.
			$th_y = $maint_y + 34;
			$this->rect( 50, $th_y, 512, 21, $c_bg );
			$this->line( 50, $th_y + 21, 562, $th_y + 21, $c_border, 0.75 );
			$this->text( 58, $th_y + 13.5, 'DATE', 7.5, true, $c_muted );
			$this->text( 126, $th_y + 13.5, 'TYPE', 7.5, true, $c_muted );
			$this->text( 194, $th_y + 13.5, 'COMPLETED WORK', 7.5, true, $c_muted );
			$this->text_right( 554, $th_y + 13.5, 'STATUS', 7.5, true, $c_muted );

			$max_rows = $show_offsite ? 6 : 11;
			$row_h    = $show_offsite ? 22.5 : 25;
			$total_it = count( $items );
			$visible  = $total_it > $max_rows ? array_slice( $items, 0, $max_rows - 1 ) : $items;
			$row_y    = $th_y + 21;

			foreach ( $visible as $idx => $item ) {
				if ( $idx % 2 === 1 ) {
					$this->rect( 50, $row_y, 512, $row_h, '#FCFBF9' );
				}
				$this->line( 50, $row_y + $row_h, 562, $row_y + $row_h, '#EFECE4', 0.5 );

				$ty = $row_y + ( $row_h * 0.64 );
				$this->text( 58, $ty, $item['date'], 8, false, $c_muted );

				// Type pill.
				if ( 'CORE' === $item['type'] ) {
					$type_bg  = '#DBEAFE';
					$type_txt = '#1E40AF';
				} elseif ( 'THEME' === $item['type'] ) {
					$type_bg  = '#EDE9FE';
					$type_txt = '#5B21B6';
				} elseif ( 'UPTIME' === $item['type'] ) {
					$type_bg  = $c_warn_bg;
					$type_txt = $c_warn_txt;
				} else {
					$type_bg  = $c_success_bg;
					$type_txt = $c_success_txt;
				}
				$this->pill( 126, $row_y + 5, $item['type'], $type_bg, $type_txt, 6.8 );

				$this->text( 194, $ty, $this->truncate( $item['summary'], 56 ), 8.2, false, $c_text );

				$st_bg  = $item['ok'] ? $c_success_bg : $c_warn_bg;
				$st_txt = $item['ok'] ? $c_success_txt : $c_warn_txt;
				$this->pill_right( 554, $row_y + 5, $item['status_label'], $st_bg, $st_txt, 6.8 );

				$row_y += $row_h;
			}

			if ( $total_it > $max_rows ) {
				$extra = $total_it - count( $visible );
				$this->rect( 50, $row_y, 512, $row_h, $c_bg );
				$this->text( 58, $row_y + ( $row_h * 0.64 ), sprintf( '+ %d additional maintenance action%s completed and verified during %s.', $extra, 1 === $extra ? '' : 's', $r['period_label'] ), 8, true, $c_accent );
			}
		}

		// 5b. Conditional Off-Site Backup Log Card (y = 570..718).
		// Only rendered if off-site backups are enabled for this site OR at least 1 backup ran in period.
		if ( $show_offsite ) {
			$bk_y     = 570;
			$bk_h     = 148;
			$backups  = isset( $r['backups'] ) && is_array( $r['backups'] ) ? $r['backups'] : array();
			$bk_count = count( $backups );

			$this->rounded_rect( 36, $bk_y, 540, $bk_h, 6, $c_surface, $c_border, 0.75 );
			$this->text( 50, $bk_y + 21, 'Off-Site Backup Log', 10.5, true, $c_text );
			$bk_right = sprintf( '%d Off-Site Backup%s Completed', $bk_count, 1 === $bk_count ? '' : 's' );
			$this->text_right( 562, $bk_y + 21, $bk_right, 8.5, true, $bk_count > 0 ? $c_accent : $c_muted );

			if ( 0 === $bk_count ) {
				$this->rounded_rect( 50, $bk_y + 36, 512, 52, 6, $c_bg, $c_border, 0.6 );
				$this->text( 64, $bk_y + 56, 'Off-Site Full Backups Enabled', 9.2, true, $c_text );
				$this->text( 64, $bk_y + 72, 'No completed off-site backup snapshots were recorded during ' . $r['period_label'] . '.', 8.2, false, $c_muted );
			} else {
				$bth_y = $bk_y + 31;
				$this->rect( 50, $bth_y, 512, 20, $c_bg );
				$this->line( 50, $bth_y + 20, 562, $bth_y + 20, $c_border, 0.75 );
				$this->text( 58, $bth_y + 13, 'DATE & TIME (UTC)', 7.2, true, $c_muted );
				$this->text( 218, $bth_y + 13, 'SNAPSHOT', 7.2, true, $c_muted );
				$this->text( 380, $bth_y + 13, 'ARCHIVE SIZE', 7.2, true, $c_muted );
				$this->text_right( 554, $bth_y + 13, 'STATUS', 7.2, true, $c_muted );

				$max_bk  = 4;
				$vis_bk  = $bk_count > $max_bk ? array_slice( $backups, 0, $max_bk - 1 ) : $backups;
				$brow_y  = $bth_y + 20;
				$brow_h  = 22;

				foreach ( $vis_bk as $b_idx => $bk ) {
					if ( $b_idx % 2 === 1 ) {
						$this->rect( 50, $brow_y, 512, $brow_h, '#FCFBF9' );
					}
					$this->line( 50, $brow_y + $brow_h, 562, $brow_y + $brow_h, '#EFECE4', 0.5 );

					$bty = $brow_y + 14;
					$this->text( 58, $bty, $bk['date_time'], 8, false, $c_text );
					$this->text( 218, $bty, $this->truncate( $bk['snapshot_id'], 26 ), 7.8, false, $c_muted );
					$this->text( 380, $bty, $bk['size_human'], 8, true, $c_text );
					$this->pill_right( 554, $brow_y + 4.5, $bk['status'], $c_success_bg, $c_success_txt, 6.8 );

					$brow_y += $brow_h;
				}

				if ( $bk_count > $max_bk ) {
					$extra_bk = $bk_count - count( $vis_bk );
					$this->rect( 50, $brow_y, 512, $brow_h, $c_bg );
					$this->text( 58, $brow_y + 14, sprintf( '+ %d additional verified off-site backup%s completed during %s.', $extra_bk, 1 === $extra_bk ? '' : 's', $r['period_label'] ), 7.8, true, $c_accent );
				}
			}
		}

		// 6. Footer (y = 732..772).
		$this->line( 36, 734, 576, 734, $c_border, 0.75 );
		$this->text( 36, 750, $this->truncate( $r['footer_note'], 86 ), 8, false, $c_muted );
		$gen_meta = sprintf( '%s  |  Generated %s', $r['sender_website'] ? $r['sender_website'] : $r['sender_name'], gmdate( 'Y-m-d' ) );
		$this->text_right( 576, 750, $gen_meta, 7.5, false, $c_muted );
	}

	/**
	 * Draw a KPI summary card.
	 */
	private function draw_kpi_card( $x, $y, $w, $h, $label, $value, $sub, $val_color, $compact = false ) {
		$pad     = $compact ? 9 : 12;
		$val_sz  = $compact ? 13 : 15;
		$lbl_sz  = $compact ? 6.6 : 7.2;
		$sub_sz  = $compact ? 6.8 : 7.2;
		$val_max = $compact ? 13 : 16;
		$sub_max = $compact ? 20 : 24;

		$this->rounded_rect( $x, $y, $w, $h, 6, '#FFFFFF', '#E2E0D8', 0.75 );
		// Subtle top accent bar inside card.
		$this->rect( $x + $pad, $y + 10, 20, 2.5, $val_color );
		$this->text( $x + $pad, $y + 25, $label, $lbl_sz, true, '#4A524D' );
		$this->text( $x + $pad, $y + 47, $this->truncate( $value, $val_max ), $val_sz, true, $val_color );
		$this->text( $x + $pad, $y + 64, $this->truncate( $sub, $sub_max ), $sub_sz, false, '#4A524D' );
	}

	/**
	 * Draw the exact stylized "D" favicon mark from davewoodbridge/assets/favicon.svg.
	 *
	 * SVG viewBox 0 0 64 64:
	 *   <rect width="64" height="64" rx="14" fill="#2F4F3E"/>
	 *   <path fill="#F8F7F4" fill-rule="evenodd" d="M17 14H30A18 18 0 0 1 30 50H17ZM24 21V43H30A11 11 0 0 0 30 21Z"/>
	 *
	 * @param float $x    Top-left X (top-down).
	 * @param float $y    Top-left Y (top-down).
	 * @param float $size Square width/height in pt.
	 */
	private function draw_stylized_d_logo( $x, $y, $size ) {
		$s = $size / 64.0;
		$k = 0.55228475; // Cubic Bezier quarter-circle constant.

		// Forest-green rounded square background (#2F4F3E).
		$this->rounded_rect( $x, $y, $size, $size, 14.0 * $s, '#2F4F3E', null, 0 );

		// Helper converting SVG (sx, sy) to PDF coordinates.
		$px = static function ( $sx ) use ( $x, $s ) {
			return sprintf( '%.2f', $x + ( $sx * $s ) );
		};
		$py = static function ( $sy ) use ( $y, $s ) {
			return sprintf( '%.2f', self::PAGE_H - ( $y + ( $sy * $s ) ) );
		};

		// Stylized "D" even-odd path in warm off-white (#F8F7F4).
		$this->stream .= $this->rgb_fill( '#F8F7F4' );

		// Outer D: M 17 14 -> L 30 14 -> right semicircle (cx=30, cy=32, r=18) to (30,50) -> L 17 50 -> close.
		$r1 = 18.0;
		$c1 = $r1 * $k;
		$this->stream .= $px( 17 ) . ' ' . $py( 14 ) . " m\n";
		$this->stream .= $px( 30 ) . ' ' . $py( 14 ) . " l\n";
		// Top-right quarter arc: (30, 14) -> (48, 32).
		$this->stream .= $px( 30 + $c1 ) . ' ' . $py( 14 ) . ' ' . $px( 48 ) . ' ' . $py( 32 - $c1 ) . ' ' . $px( 48 ) . ' ' . $py( 32 ) . " c\n";
		// Bottom-right quarter arc: (48, 32) -> (30, 50).
		$this->stream .= $px( 48 ) . ' ' . $py( 32 + $c1 ) . ' ' . $px( 30 + $c1 ) . ' ' . $py( 50 ) . ' ' . $px( 30 ) . ' ' . $py( 50 ) . " c\n";
		$this->stream .= $px( 17 ) . ' ' . $py( 50 ) . " l h\n";

		// Inner cutout: M 24 21 -> L 24 43 -> L 30 43 -> right semicircle (cx=30, cy=32, r=11) up to (30, 21) -> close.
		$r2 = 11.0;
		$c2 = $r2 * $k;
		$this->stream .= $px( 24 ) . ' ' . $py( 21 ) . " m\n";
		$this->stream .= $px( 24 ) . ' ' . $py( 43 ) . " l\n";
		$this->stream .= $px( 30 ) . ' ' . $py( 43 ) . " l\n";
		// Bottom-right quarter arc upward: (30, 43) -> (41, 32).
		$this->stream .= $px( 30 + $c2 ) . ' ' . $py( 43 ) . ' ' . $px( 41 ) . ' ' . $py( 32 + $c2 ) . ' ' . $px( 41 ) . ' ' . $py( 32 ) . " c\n";
		// Top-right quarter arc upward: (41, 32) -> (30, 21).
		$this->stream .= $px( 41 ) . ' ' . $py( 32 - $c2 ) . ' ' . $px( 30 + $c2 ) . ' ' . $py( 21 ) . ' ' . $px( 30 ) . ' ' . $py( 21 ) . " c\n";
		$this->stream .= "h f*\n";
	}

	/**
	 * Color helper for PageSpeed score thresholds.
	 */
	private function score_color( $score ) {
		if ( $score >= 90 ) {
			return '#2F4F3E';
		}
		if ( $score >= 50 ) {
			return '#B45309';
		}
		return '#8A2121';
	}

	/**
	 * Draw a filled rectangle (top-down coordinates).
	 */
	private function rect( $x, $y, $w, $h, $fill_hex ) {
		$py            = self::PAGE_H - $y - $h;
		$this->stream .= $this->rgb_fill( $fill_hex );
		$this->stream .= sprintf( "%.2f %.2f %.2f %.2f re f\n", $x, $py, $w, $h );
	}

	/**
	 * Draw a rounded rectangle with optional fill and stroke.
	 */
	private function rounded_rect( $x, $y, $w, $h, $r, $fill_hex = null, $stroke_hex = null, $line_w = 0.75 ) {
		$r  = min( $r, $w / 2.0, $h / 2.0 );
		$k  = 0.55228475 * $r;
		$x0 = $x;
		$x1 = $x + $w;
		$y0 = self::PAGE_H - $y;      // Top in PDF coords.
		$y1 = self::PAGE_H - $y - $h; // Bottom in PDF coords.

		if ( $fill_hex ) {
			$this->stream .= $this->rgb_fill( $fill_hex );
		}
		if ( $stroke_hex ) {
			$this->stream .= $this->rgb_stroke( $stroke_hex );
			$this->stream .= sprintf( "%.2f w\n", $line_w );
		}

		$this->stream .= sprintf( "%.2f %.2f m\n", $x0 + $r, $y0 );
		$this->stream .= sprintf( "%.2f %.2f l\n", $x1 - $r, $y0 );
		$this->stream .= sprintf( "%.2f %.2f %.2f %.2f %.2f %.2f c\n", $x1 - $r + $k, $y0, $x1, $y0 - $r + $k, $x1, $y0 - $r );
		$this->stream .= sprintf( "%.2f %.2f l\n", $x1, $y1 + $r );
		$this->stream .= sprintf( "%.2f %.2f %.2f %.2f %.2f %.2f c\n", $x1, $y1 + $r - $k, $x1 - $r + $k, $y1, $x1 - $r, $y1 );
		$this->stream .= sprintf( "%.2f %.2f l\n", $x0 + $r, $y1 );
		$this->stream .= sprintf( "%.2f %.2f %.2f %.2f %.2f %.2f c\n", $x0 + $r - $k, $y1, $x0, $y1 + $r - $k, $x0, $y1 + $r );
		$this->stream .= sprintf( "%.2f %.2f l\n", $x0, $y0 - $r );
		$this->stream .= sprintf( "%.2f %.2f %.2f %.2f %.2f %.2f c\n", $x0, $y0 - $r + $k, $x0 + $r - $k, $y0, $x0 + $r, $y0 );

		if ( $fill_hex && $stroke_hex ) {
			$this->stream .= "h B\n";
		} elseif ( $fill_hex ) {
			$this->stream .= "h f\n";
		} elseif ( $stroke_hex ) {
			$this->stream .= "h S\n";
		}
	}

	/**
	 * Draw a straight line (top-down coordinates).
	 */
	private function line( $x1, $y1, $x2, $y2, $stroke_hex, $width = 0.75 ) {
		$this->stream .= $this->rgb_stroke( $stroke_hex );
		$this->stream .= sprintf( "%.2f w %.2f %.2f m %.2f %.2f l S\n", $width, $x1, self::PAGE_H - $y1, $x2, self::PAGE_H - $y2 );
	}

	/**
	 * Draw left-aligned text at baseline (top-down y).
	 */
	private function text( $x, $y, $text, $size = 9, $bold = false, $color = '#1C1F1D' ) {
		$font          = $bold ? '/F2' : '/F1';
		$clean         = $this->escape_pdf_text( $text );
		$this->stream .= $this->rgb_fill( $color );
		$this->stream .= sprintf( "BT %s %.2f Tf %.2f %.2f Td (%s) Tj ET\n", $font, $size, $x, self::PAGE_H - $y, $clean );
	}

	/**
	 * Draw right-aligned text ending at $x_right.
	 */
	private function text_right( $x_right, $y, $text, $size = 9, $bold = false, $color = '#1C1F1D' ) {
		$w = $this->estimate_text_width( $text, $size, $bold );
		$this->text( $x_right - $w, $y, $text, $size, $bold, $color );
	}

	/**
	 * Draw a left-aligned status pill.
	 */
	private function pill( $x, $y, $label, $bg_hex, $txt_hex, $size = 7.0 ) {
		$w = $this->estimate_text_width( $label, $size, true ) + 10;
		$h = $size + 6;
		$this->rounded_rect( $x, $y, $w, $h, $h / 2.0, $bg_hex, null, 0 );
		$this->text( $x + 5, $y + $size + 2.2, $label, $size, true, $txt_hex );
	}

	/**
	 * Draw a right-aligned status pill ending at $x_right.
	 */
	private function pill_right( $x_right, $y, $label, $bg_hex, $txt_hex, $size = 7.0 ) {
		$w = $this->estimate_text_width( $label, $size, true ) + 10;
		$this->pill( $x_right - $w, $y, $label, $bg_hex, $txt_hex, $size );
	}

	/**
	 * Approximate Helvetica text width in points for alignment.
	 */
	private function estimate_text_width( $text, $size, $bold ) {
		$text   = $this->to_ascii_latin( $text );
		$factor = $bold ? 0.55 : 0.51;
		$width  = 0.0;
		$len    = strlen( $text );
		for ( $i = 0; $i < $len; $i++ ) {
			$ch = $text[ $i ];
			if ( false !== strpos( 'ilI1.,:;\'|! ', $ch ) ) {
				$width += 0.28;
			} elseif ( false !== strpos( 'MWm@%', $ch ) ) {
				$width += 0.85;
			} elseif ( ctype_upper( $ch ) ) {
				$width += 0.66;
			} else {
				$width += $factor;
			}
		}
		return $width * $size;
	}

	/**
	 * Convert hex color (#RRGGBB) to PDF fill RGB operator.
	 */
	private function rgb_fill( $hex ) {
		$rgb = $this->hex_to_rgb( $hex );
		return sprintf( "%.3f %.3f %.3f rg\n", $rgb[0], $rgb[1], $rgb[2] );
	}

	/**
	 * Convert hex color (#RRGGBB) to PDF stroke RGB operator.
	 */
	private function rgb_stroke( $hex ) {
		$rgb = $this->hex_to_rgb( $hex );
		return sprintf( "%.3f %.3f %.3f RG\n", $rgb[0], $rgb[1], $rgb[2] );
	}

	private function hex_to_rgb( $hex ) {
		$hex = ltrim( (string) $hex, '#' );
		if ( 6 !== strlen( $hex ) ) {
			return array( 0, 0, 0 );
		}
		return array(
			hexdec( substr( $hex, 0, 2 ) ) / 255.0,
			hexdec( substr( $hex, 2, 2 ) ) / 255.0,
			hexdec( substr( $hex, 4, 2 ) ) / 255.0,
		);
	}

	/**
	 * Normalize UTF-8 text to WinAnsi/ASCII safe characters for standard PDF Helvetica fonts.
	 */
	private function to_ascii_latin( $text ) {
		$text = (string) $text;
		$map  = array(
			"\xE2\x80\x94" => '-', // em-dash
			"\xE2\x80\x93" => '-', // en-dash
			"\xE2\x80\x98" => "'",
			"\xE2\x80\x99" => "'",
			"\xE2\x80\x9C" => '"',
			"\xE2\x80\x9D" => '"',
			"\xE2\x86\x92" => '->',
			"\xC2\xB7"     => '|',
			"\xE2\x80\xA2" => '-',
		);
		$text = strtr( $text, $map );
		if ( function_exists( 'iconv' ) ) {
			$conv = @iconv( 'UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $text ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( false !== $conv ) {
				return $conv;
			}
		}
		return preg_replace( '/[^\x20-\x7E]/', '', $text );
	}

	private function escape_pdf_text( $text ) {
		$text = $this->to_ascii_latin( $text );
		return str_replace( array( '\\', '(', ')' ), array( '\\\\', '\\(', '\\)' ), $text );
	}

	private function truncate( $text, $max ) {
		$text = (string) $text;
		if ( strlen( $text ) <= $max ) {
			return $text;
		}
		return substr( $text, 0, max( 1, $max - 3 ) ) . '...';
	}

	/**
	 * Assemble the final PDF 1.4 binary document with xref table.
	 *
	 * @return string
	 */
	private function output_binary() {
		$objects = array();

		// 1: Catalog.
		$objects[1] = "<< /Type /Catalog /Pages 2 0 R >>";
		// 2: Pages.
		$objects[2] = "<< /Type /Pages /Kids [3 0 R] /Count 1 >>";
		// 3: Page (US Letter).
		$objects[3] = sprintf(
			"<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.0f %.0f] /Resources << /Font << /F1 4 0 R /F2 5 0 R >> >> /Contents 6 0 R >>",
			self::PAGE_W,
			self::PAGE_H
		);
		// 4: Helvetica Regular.
		$objects[4] = "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>";
		// 5: Helvetica Bold.
		$objects[5] = "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>";
		// 6: Content stream.
		$stream_len = strlen( $this->stream );
		$objects[6] = "<< /Length {$stream_len} >>\nstream\n" . $this->stream . "endstream";

		$pdf     = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
		$offsets = array( 0 );

		foreach ( $objects as $num => $body ) {
			$offsets[ $num ] = strlen( $pdf );
			$pdf            .= "{$num} 0 obj\n{$body}\nendobj\n";
		}

		$xref_pos = strlen( $pdf );
		$count    = count( $objects ) + 1;
		$pdf     .= "xref\n0 {$count}\n0000000000 65535 f \n";
		for ( $i = 1; $i < $count; $i++ ) {
			$pdf .= sprintf( "%010d 00000 n \n", $offsets[ $i ] );
		}

		$pdf .= "trailer\n<< /Size {$count} /Root 1 0 R >>\nstartxref\n{$xref_pos}\n%%EOF\n";
		return $pdf;
	}
}
