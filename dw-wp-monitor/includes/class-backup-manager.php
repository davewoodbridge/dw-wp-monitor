<?php
/**
 * Hub-side backup orchestration, weekly staggered queue, and authenticated download proxy.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DW_WPM_Backup_Manager {

	const QUEUE_OPTION = 'dw_wpm_backup_queue';

	/**
	 * Enqueue all active sites for the weekly on-server backup run.
	 */
	public static function start_weekly_queue() {
		if ( ! DW_WPM_Settings::get( 'backups_enabled', true ) ) {
			return;
		}

		$sites = DW_WPM_DB::get_sites( true );
		$ids   = array();
		foreach ( $sites as $site ) {
			if ( ! empty( $site->api_key ) && ( ! isset( $site->monitor_sync ) || (int) $site->monitor_sync === 1 ) ) {
				$ids[] = (int) $site->id;
			}
		}

		if ( empty( $ids ) ) {
			return;
		}

		update_option( self::QUEUE_OPTION, $ids, false );

		if ( ! wp_next_scheduled( 'dw_wpm_cron_backups_worker' ) ) {
			wp_schedule_single_event( time() + 15, 'dw_wpm_cron_backups_worker' );
		}
	}

	/**
	 * Process one site from the weekly backup queue, then schedule the next.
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
		if ( $site && (int) $site->is_active === 1 ) {
			self::run_for_site( $site );
		}

		if ( ! empty( $queue ) ) {
			wp_schedule_single_event( time() + 30, 'dw_wpm_cron_backups_worker' );
		} else {
			delete_option( self::QUEUE_OPTION );
		}
	}

	/**
	 * Trigger an on-server backup on a child site via its Agent.
	 *
	 * @param object $site Site DB row.
	 * @return array|WP_Error
	 */
	public static function run_for_site( $site ) {
		$include_plugins = (bool) DW_WPM_Settings::get( 'backups_include_plugins', false );
		$max_keep        = (int) DW_WPM_Settings::get( 'backups_retention_count', 4 );

		$res = DW_WPM_Agent_Client::request(
			$site,
			'POST',
			'/backup',
			array(
				'include_plugins' => $include_plugins,
				'max_keep'        => $max_keep,
			),
			180
		);

		if ( is_wp_error( $res ) ) {
			DW_WPM_DB::log_activity( $site->id, 'backup_error', 'error', 'Backup failed: ' . $res->get_error_message() );
			return $res;
		}

		if ( empty( $res['success'] ) || empty( $res['backup'] ) ) {
			$err = ! empty( $res['error'] ) ? (string) $res['error'] : __( 'Backup failed on remote site.', 'dw-wp-monitor' );
			DW_WPM_DB::log_activity( $site->id, 'backup_error', 'error', 'Backup failed: ' . $err );
			return new WP_Error( 'dw_wpm_backup_failed', $err );
		}

		$backup = $res['backup'];
		$size   = isset( $backup['size'] ) ? (int) $backup['size'] : 0;

		DW_WPM_DB::update_site_fields(
			$site->id,
			array(
				'last_backup_at'   => current_time( 'mysql', true ),
				'last_backup_size' => $size,
			)
		);

		DW_WPM_DB::log_activity(
			$site->id,
			'backup_ok',
			'info',
			sprintf(
				'Created on-server backup %s (%s%s).',
				isset( $backup['filename'] ) ? $backup['filename'] : '',
				size_format( $size, 1 ),
				$include_plugins ? ', incl. plugins' : ''
			)
		);

		return $backup;
	}

	/**
	 * Fetch list of backups stored on a child site.
	 *
	 * @param object $site Site DB row.
	 * @return array|WP_Error
	 */
	public static function list_for_site( $site ) {
		return DW_WPM_Agent_Client::request( $site, 'GET', '/backups', array(), 20 );
	}

	/**
	 * Delete a specific backup on a child site.
	 *
	 * @param object $site     Site DB row.
	 * @param string $filename Backup zip filename.
	 * @return array|WP_Error
	 */
	public static function delete_for_site( $site, $filename ) {
		$res = DW_WPM_Agent_Client::request(
			$site,
			'POST',
			'/backup-delete',
			array( 'filename' => basename( $filename ) ),
			20
		);

		if ( ! is_wp_error( $res ) ) {
			DW_WPM_DB::log_activity( $site->id, 'backup_deleted', 'info', 'Deleted backup ' . basename( $filename ) . '.' );
		}

		return $res;
	}

	/**
	 * Proxy-download a backup zip from a child site via signed HMAC request.
	 *
	 * @param object $site     Site DB row.
	 * @param string $filename Backup zip filename.
	 * @return array|WP_Error { binary: string, filename: string }
	 */
	public static function fetch_backup_binary( $site, $filename ) {
		$filename = basename( (string) $filename );
		$secret   = DW_WPM_Crypto::decrypt( $site->api_key );
		if ( '' === $secret ) {
			return new WP_Error( 'dw_wpm_no_key', __( 'No API secret key configured for this site.', 'dw-wp-monitor' ) );
		}

		$route = DW_WPM_Agent_Client::AGENT_NAMESPACE . '/backup-download';
		$url   = untrailingslashit( $site->url ) . '/wp-json' . $route . '?filename=' . rawurlencode( $filename );

		$timestamp = (string) time();
		try {
			$nonce = bin2hex( random_bytes( 16 ) );
		} catch ( Exception $e ) {
			$nonce = wp_generate_password( 32, false, false );
		}

		$payload   = $timestamp . "\n" . $nonce . "\nGET\n" . $route . "\n";
		$signature = hash_hmac( 'sha256', $payload, $secret );

		$response = wp_remote_get(
			$url,
			array(
				'timeout'     => 120,
				'redirection' => 3,
				'headers'     => array(
					'X-DW-WPM-Timestamp' => $timestamp,
					'X-DW-WPM-Nonce'     => $nonce,
					'X-DW-WPM-Signature' => $signature,
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			return new WP_Error( 'dw_wpm_backup_dl_' . $code, sprintf( 'Failed to download backup (HTTP %d).', $code ) );
		}

		return array(
			'binary'   => wp_remote_retrieve_body( $response ),
			'filename' => $filename,
		);
	}
}
