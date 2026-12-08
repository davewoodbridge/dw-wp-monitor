<?php
/**
 * Google PageSpeed Insights v5 assessment & weekly staggered queue.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DW_WPM_PageSpeed {

	const API_ENDPOINT = 'https://www.googleapis.com/pagespeedonline/v5/runPagespeed';
	const QUEUE_OPTION = 'dw_wpm_pagespeed_queue';

	/**
	 * Enqueue all active sites for the weekly PageSpeed run and start processing.
	 */
	public static function start_weekly_queue() {
		if ( ! DW_WPM_Settings::get( 'pagespeed_enabled', true ) ) {
			return;
		}

		$sites = DW_WPM_DB::get_sites( true );
		$ids   = array();
		foreach ( $sites as $site ) {
			if ( isset( $site->monitor_pagespeed ) && (int) $site->monitor_pagespeed !== 1 ) {
				continue;
			}
			$ids[] = (int) $site->id;
		}

		if ( empty( $ids ) ) {
			return;
		}

		update_option( self::QUEUE_OPTION, $ids, false );

		if ( ! wp_next_scheduled( 'dw_wpm_cron_pagespeed_worker' ) ) {
			wp_schedule_single_event( time() + 15, 'dw_wpm_cron_pagespeed_worker' );
		}
	}

	/**
	 * Process one site from the staggered PageSpeed queue, then schedule the next.
	 */
	public static function process_next_in_queue() {
		$queue = get_option( self::QUEUE_OPTION, array() );
		if ( ! is_array( $queue ) || empty( $queue ) ) {
			delete_option( self::QUEUE_OPTION );
			return;
		}

		$site_id = (int) array_shift( $queue );
		update_option( self::QUEUE_OPTION, $queue, false );

		$site = DW_WPM_DB::get_site( $site_id );
		if ( $site && (int) $site->is_active === 1 && ( ! isset( $site->monitor_pagespeed ) || (int) $site->monitor_pagespeed === 1 ) ) {
			self::run_for_site( $site );
		}

		if ( ! empty( $queue ) ) {
			wp_schedule_single_event( time() + 45, 'dw_wpm_cron_pagespeed_worker' );
		} else {
			delete_option( self::QUEUE_OPTION );
		}
	}

	/**
	 * Run PageSpeed Insights for a single site according to configured strategy.
	 *
	 * @param object $site Site row.
	 * @return array Results keyed by strategy.
	 */
	public static function run_for_site( $site ) {
		$strategy_setting = (string) DW_WPM_Settings::get( 'pagespeed_strategy', 'mobile' );
		$strategies       = ( 'both' === $strategy_setting )
			? array( 'mobile', 'desktop' )
			: array( 'desktop' === $strategy_setting ? 'desktop' : 'mobile' );

		$drop_threshold = (int) DW_WPM_Settings::get( 'pagespeed_drop_threshold', 15 );
		$min_score      = (int) DW_WPM_Settings::get( 'pagespeed_min_score', 60 );

		$results        = array();
		$site_updates   = array(
			'ps_last_run_at' => current_time( 'mysql', true ),
		);
		$any_error      = false;
		$any_drop       = false;
		$last_error_msg = '';

		foreach ( $strategies as $strategy ) {
			$res                  = self::fetch_psi( $site->url, $strategy );
			$results[ $strategy ] = $res;

			if ( is_wp_error( $res ) ) {
				$any_error      = true;
				$last_error_msg = $res->get_error_message();

				DW_WPM_DB::log_pagespeed(
					array(
						'site_id'       => $site->id,
						'strategy'      => $strategy,
						'status'        => 'error',
						'error_message' => $last_error_msg,
					)
				);
				DW_WPM_DB::log_activity(
					$site->id,
					'pagespeed_error',
					'error',
					sprintf( 'PageSpeed (%s) failed: %s', $strategy, $last_error_msg )
				);
				DW_WPM_Notifier::notify_pagespeed_fail( $site, $strategy, $last_error_msg );
				continue;
			}

			DW_WPM_DB::log_pagespeed(
				array(
					'site_id'              => $site->id,
					'strategy'             => $strategy,
					'performance_score'    => $res['performance'],
					'accessibility_score'  => $res['accessibility'],
					'best_practices_score' => $res['best_practices'],
					'seo_score'            => $res['seo'],
					'lcp_ms'               => $res['lcp_ms'],
					'cls'                  => $res['cls'],
					'tbt_ms'               => $res['tbt_ms'],
					'status'               => 'ok',
					'error_message'        => '',
				)
			);

			$prev_score = ( 'mobile' === $strategy ) ? $site->ps_mobile_score : $site->ps_desktop_score;
			$prev_int   = ( null !== $prev_score && '' !== $prev_score ) ? (int) $prev_score : null;
			$new_score  = (int) $res['performance'];

			if ( 'mobile' === $strategy ) {
				$site_updates['ps_mobile_prev_score'] = $prev_int;
				$site_updates['ps_mobile_score']      = $new_score;
			} else {
				$site_updates['ps_desktop_prev_score'] = $prev_int;
				$site_updates['ps_desktop_score']      = $new_score;
			}

			// Evaluate drop or below-floor threshold.
			$reasons = array();
			if ( null !== $prev_int && ( $prev_int - $new_score ) >= $drop_threshold ) {
				$reasons[] = sprintf( 'Dropped by %d points (from %d to %d)', $prev_int - $new_score, $prev_int, $new_score );
			}
			if ( $new_score < $min_score ) {
				$reasons[] = sprintf( 'Score (%d) is below minimum threshold (%d)', $new_score, $min_score );
			}

			if ( ! empty( $reasons ) ) {
				$any_drop   = true;
				$reason_str = implode( '; ', $reasons );
				DW_WPM_DB::log_activity(
					$site->id,
					'pagespeed_drop',
					'warning',
					sprintf( 'PageSpeed (%s) alert: %s', $strategy, $reason_str )
				);
				DW_WPM_Notifier::notify_pagespeed_drop( $site, $strategy, $new_score, $prev_int, $reason_str );
			} else {
				DW_WPM_DB::log_activity(
					$site->id,
					'pagespeed_ok',
					'info',
					sprintf( 'PageSpeed (%s) scored %d/100.', $strategy, $new_score )
				);
			}
		}

		if ( $any_error ) {
			$site_updates['ps_status']     = 'error';
			$site_updates['ps_last_error'] = $last_error_msg;
			$site_updates['ps_flagged']    = 1;
		} elseif ( $any_drop ) {
			$site_updates['ps_status']     = 'drop';
			$site_updates['ps_last_error'] = '';
			$site_updates['ps_flagged']    = 1;
		} else {
			$site_updates['ps_status']     = 'ok';
			$site_updates['ps_last_error'] = '';
			$site_updates['ps_flagged']    = 0;
		}

		DW_WPM_DB::update_site_fields( $site->id, $site_updates );

		return $results;
	}

	/**
	 * Query Google PageSpeed Insights v5 API.
	 *
	 * @param string $url      Target URL.
	 * @param string $strategy mobile|desktop.
	 * @return array|WP_Error
	 */
	private static function fetch_psi( $url, $strategy ) {
		$api_key = (string) DW_WPM_Settings::get( 'pagespeed_api_key', '' );

		$query = self::API_ENDPOINT
			. '?url=' . rawurlencode( $url )
			. '&strategy=' . rawurlencode( $strategy )
			. '&category=performance&category=accessibility&category=best-practices&category=seo';

		if ( '' !== $api_key ) {
			$query .= '&key=' . rawurlencode( $api_key );
		}

		$response = wp_remote_get(
			$query,
			array(
				'timeout' => 60,
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( 200 !== $code || ! is_array( $body ) ) {
			$msg = ( is_array( $body ) && ! empty( $body['error']['message'] ) )
				? $body['error']['message']
				: sprintf( 'PageSpeed API returned HTTP %d.', $code );
			return new WP_Error( 'dw_wpm_psi_http_' . $code, $msg );
		}

		if ( empty( $body['lighthouseResult']['categories']['performance'] ) ) {
			return new WP_Error( 'dw_wpm_psi_missing_result', __( 'PageSpeed API response did not contain Lighthouse performance data.', 'dw-wp-monitor' ) );
		}

		$cats   = $body['lighthouseResult']['categories'];
		$audits = isset( $body['lighthouseResult']['audits'] ) ? $body['lighthouseResult']['audits'] : array();

		$score = static function ( $cat_key ) use ( $cats ) {
			if ( isset( $cats[ $cat_key ]['score'] ) && is_numeric( $cats[ $cat_key ]['score'] ) ) {
				return (int) round( (float) $cats[ $cat_key ]['score'] * 100 );
			}
			return null;
		};

		return array(
			'performance'    => $score( 'performance' ),
			'accessibility'  => $score( 'accessibility' ),
			'best_practices' => $score( 'best-practices' ),
			'seo'            => $score( 'seo' ),
			'lcp_ms'         => isset( $audits['largest-contentful-paint']['numericValue'] ) ? (int) round( $audits['largest-contentful-paint']['numericValue'] ) : null,
			'cls'            => isset( $audits['cumulative-layout-shift']['numericValue'] ) ? round( (float) $audits['cumulative-layout-shift']['numericValue'], 3 ) : null,
			'tbt_ms'         => isset( $audits['total-blocking-time']['numericValue'] ) ? (int) round( $audits['total-blocking-time']['numericValue'] ) : null,
		);
	}
}
