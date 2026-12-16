<?php
/**
 * Hub-side off-site full backup orchestrator, step-by-step cron worker,
 * snapshot listing, and retention + 24-hour orphan pruning.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DW_WPM_Offsite_Backup {

	const CRON_STATE_OPTION = 'dw_wpm_offsite_cron_state';
	const ORPHAN_MAX_AGE    = 86400; // 24 hours.

	/**
	 * Deterministic bucket prefix for a site.
	 *
	 * @param object $site Site row.
	 * @return string
	 */
	public static function site_prefix( $site ) {
		$slug = sanitize_title( (string) $site->name );
		if ( '' === $slug ) {
			$slug = 'site';
		}
		return sprintf( 'site-%d-%s/', (int) $site->id, $slug );
	}

	/**
	 * Transient key for an in-flight site backup run.
	 *
	 * @param int $site_id Site ID.
	 * @return string
	 */
	private static function run_transient_key( $site_id ) {
		return 'dw_wpm_offsite_run_' . (int) $site_id;
	}

	/**
	 * Step 0: Initialize an off-site full backup run on the child agent.
	 *
	 * @param object $site Site row.
	 * @return array|WP_Error
	 */
	public static function start_run( $site ) {
		if ( ! DW_WPM_S3_Client::is_configured() ) {
			return new WP_Error( 'dw_wpm_s3_unconfigured', __( 'Off-site S3/R2 storage is not configured in Settings.', 'dw-wp-monitor' ) );
		}

		$init = DW_WPM_Agent_Client::request( $site, 'POST', '/full-backup/init', array(), 120 );
		if ( is_wp_error( $init ) ) {
			DW_WPM_DB::log_activity( $site->id, 'offsite_backup_error', 'error', 'Off-site backup init failed: ' . $init->get_error_message() );
			return $init;
		}
		if ( empty( $init['success'] ) || empty( $init['run_id'] ) ) {
			$err = ! empty( $init['error'] ) ? (string) $init['error'] : __( 'Agent failed to initialize full backup.', 'dw-wp-monitor' );
			DW_WPM_DB::log_activity( $site->id, 'offsite_backup_error', 'error', 'Off-site backup init failed: ' . $err );
			return new WP_Error( 'dw_wpm_init_failed', $err );
		}

		$snapshot_id = gmdate( 'Y-m-d-His' );
		$prefix      = self::site_prefix( $site ) . $snapshot_id . '/';

		$steps = array(
			array( 'type' => 'db', 'batch' => 0, 'filename' => 'database.sql.gz', 'label' => 'Database (gzipped SQL)' ),
			array( 'type' => 'config', 'batch' => 0, 'filename' => 'config.zip', 'label' => 'Config (wp-config & .htaccess)' ),
			array( 'type' => 'themes', 'batch' => 0, 'filename' => 'themes.zip', 'label' => 'Themes' ),
			array( 'type' => 'plugins', 'batch' => 0, 'filename' => 'plugins.zip', 'label' => 'Plugins' ),
		);

		$upload_batches = isset( $init['upload_batches_count'] ) ? (int) $init['upload_batches_count'] : 0;
		for ( $i = 0; $i < $upload_batches; $i++ ) {
			$steps[] = array(
				'type'     => 'uploads',
				'batch'    => $i,
				'filename' => sprintf( 'uploads-part-%03d.zip', $i + 1 ),
				'label'    => sprintf( 'Uploads chunk %d of %d', $i + 1, $upload_batches ),
			);
		}

		$state = array(
			'site_id'             => (int) $site->id,
			'run_id'              => (string) $init['run_id'],
			'snapshot_id'         => $snapshot_id,
			'prefix'              => $prefix,
			'wp_version'          => isset( $init['wp_version'] ) ? (string) $init['wp_version'] : (string) $site->wp_version,
			'php_version'         => isset( $init['php_version'] ) ? (string) $init['php_version'] : (string) $site->php_version,
			'table_prefix'        => isset( $init['table_prefix'] ) ? (string) $init['table_prefix'] : 'wp_',
			'site_url'            => isset( $init['site_url'] ) ? (string) $init['site_url'] : (string) $site->url,
			'uploads_total_files' => isset( $init['uploads_total_files'] ) ? (int) $init['uploads_total_files'] : 0,
			'uploads_total_bytes' => isset( $init['uploads_total_bytes'] ) ? (int) $init['uploads_total_bytes'] : 0,
			'steps'               => $steps,
			'next_index'          => 0,
			'parts'               => array(),
			'total_size'          => 0,
			'started_at'          => gmdate( 'c' ),
		);

		set_transient( self::run_transient_key( $site->id ), $state, 4 * HOUR_IN_SECONDS );

		return array(
			'run_id'      => $state['run_id'],
			'snapshot_id' => $snapshot_id,
			'total_steps' => count( $steps ),
			'next_label'  => $steps[0]['label'],
		);
	}

	/**
	 * Execute the next pending step in a site's active off-site backup run.
	 *
	 * @param object $site Site row.
	 * @return array|WP_Error
	 */
	public static function run_next_step( $site ) {
		$t_key = self::run_transient_key( $site->id );
		$state = get_transient( $t_key );
		if ( ! is_array( $state ) || empty( $state['steps'] ) ) {
			return new WP_Error( 'dw_wpm_no_active_run', __( 'No active off-site backup run found for this site.', 'dw-wp-monitor' ) );
		}

		$idx   = (int) $state['next_index'];
		$total = count( $state['steps'] );

		if ( $idx >= $total ) {
			return self::finalize_run( $site, $state );
		}

		$step       = $state['steps'][ $idx ];
		$object_key = $state['prefix'] . $step['filename'];

		// Generate a 15-minute write-only pre-signed PUT URL so master keys never leave the Hub.
		$put_url = DW_WPM_S3_Client::presign_url( 'PUT', $object_key, 900 );
		if ( is_wp_error( $put_url ) ) {
			self::abort_run( $site, $state, $put_url->get_error_message() );
			return $put_url;
		}

		$part_res = DW_WPM_Agent_Client::request(
			$site,
			'POST',
			'/full-backup/part',
			array(
				'run_id'      => $state['run_id'],
				'part_type'   => $step['type'],
				'batch_index' => (int) $step['batch'],
				'put_url'     => $put_url,
			),
			240
		);

		if ( is_wp_error( $part_res ) ) {
			self::abort_run( $site, $state, $step['label'] . ': ' . $part_res->get_error_message() );
			return $part_res;
		}
		if ( empty( $part_res['success'] ) ) {
			$err = ! empty( $part_res['error'] ) ? (string) $part_res['error'] : __( 'Backup part upload failed.', 'dw-wp-monitor' );
			self::abort_run( $site, $state, $step['label'] . ': ' . $err );
			return new WP_Error( 'dw_wpm_part_failed', $err );
		}

		$part_size = isset( $part_res['size'] ) ? (int) $part_res['size'] : 0;
		$state['parts'][] = array(
			'type'       => $step['type'],
			'filename'   => $step['filename'],
			'key'        => $object_key,
			'size'       => $part_size,
			'sha256'     => isset( $part_res['sha256'] ) ? (string) $part_res['sha256'] : '',
			'file_count' => isset( $part_res['file_count'] ) ? (int) $part_res['file_count'] : 0,
		);
		$state['total_size'] += $part_size;
		$state['next_index']  = $idx + 1;

		// If that was the final part, finalize immediately.
		if ( $state['next_index'] >= $total ) {
			return self::finalize_run( $site, $state );
		}

		set_transient( $t_key, $state, 4 * HOUR_IN_SECONDS );

		return array(
			'done'            => false,
			'completed_steps' => $state['next_index'],
			'total_steps'     => $total,
			'completed_label' => $step['label'],
			'completed_size'  => size_format( $part_size, 1 ),
			'next_label'      => $state['steps'][ $state['next_index'] ]['label'],
		);
	}

	/**
	 * Finalize run: upload manifest.json to R2/B2, clean agent temp plan, update DB, and prune old snapshots.
	 *
	 * @param object $site  Site row.
	 * @param array  $state Run state.
	 * @return array|WP_Error
	 */
	private static function finalize_run( $site, $state ) {
		$manifest = array(
			'schema_version' => 1,
			'snapshot_id'    => $state['snapshot_id'],
			'site_id'        => (int) $site->id,
			'site_name'      => (string) $site->name,
			'site_url'       => $state['site_url'],
			'wp_version'     => $state['wp_version'],
			'php_version'    => $state['php_version'],
			'table_prefix'   => $state['table_prefix'],
			'started_at'     => $state['started_at'],
			'completed_at'   => gmdate( 'c' ),
			'total_size'     => (int) $state['total_size'],
			'parts'          => $state['parts'],
		);

		$manifest_key = $state['prefix'] . 'manifest.json';
		$put_manifest = DW_WPM_S3_Client::put_object( $manifest_key, wp_json_encode( $manifest, JSON_PRETTY_PRINT ), 'application/json' );
		if ( is_wp_error( $put_manifest ) ) {
			self::abort_run( $site, $state, 'manifest.json upload failed: ' . $put_manifest->get_error_message() );
			return $put_manifest;
		}

		// Clean up temporary plan file on child agent.
		DW_WPM_Agent_Client::request( $site, 'POST', '/full-backup/cleanup', array( 'run_id' => $state['run_id'] ), 15 );
		delete_transient( self::run_transient_key( $site->id ) );

		DW_WPM_DB::update_site_fields(
			$site->id,
			array(
				'last_offsite_backup_at'   => current_time( 'mysql', true ),
				'last_offsite_backup_size' => (int) $state['total_size'],
			)
		);

		DW_WPM_DB::log_activity(
			$site->id,
			'offsite_backup_ok',
			'info',
			sprintf(
				'Completed off-site full backup %s (%s across %d parts).',
				$state['snapshot_id'],
				size_format( (int) $state['total_size'], 1 ),
				count( $state['parts'] )
			),
			array(
				'snapshot_id' => $state['snapshot_id'],
				'total_size'  => (int) $state['total_size'],
				'parts_count' => count( $state['parts'] ),
				'verified'    => true,
			)
		);

		// Enforce retention + prune any orphaned partial snapshots > 24h old.
		self::prune_site_snapshots( $site );
		DW_WPM_S3_Client::clear_usage_cache();
		self::check_storage_quota( true );

		return array(
			'done'            => true,
			'snapshot_id'     => $state['snapshot_id'],
			'total_size'      => (int) $state['total_size'],
			'total_size_text' => size_format( (int) $state['total_size'], 1 ),
			'parts_count'     => count( $state['parts'] ),
			'completed_steps' => count( $state['steps'] ),
			'total_steps'     => count( $state['steps'] ),
		);
	}

	/**
	 * Abort a failed run and clean up agent temp files.
	 *
	 * @param object $site  Site row.
	 * @param array  $state Run state.
	 * @param string $error Error message.
	 */
	private static function abort_run( $site, $state, $error ) {
		DW_WPM_Agent_Client::request( $site, 'POST', '/full-backup/cleanup', array( 'run_id' => $state['run_id'] ), 15 );
		delete_transient( self::run_transient_key( $site->id ) );
		DW_WPM_DB::log_activity( $site->id, 'offsite_backup_error', 'error', 'Off-site backup failed: ' . $error );
	}

	/**
	 * List completed off-site snapshots for a site from R2/B2.
	 *
	 * @param object $site Site row.
	 * @return array|WP_Error
	 */
	public static function list_snapshots( $site ) {
		if ( ! DW_WPM_S3_Client::is_configured() ) {
			return new WP_Error( 'dw_wpm_s3_unconfigured', __( 'Off-site storage is not configured.', 'dw-wp-monitor' ) );
		}

		$prefix  = self::site_prefix( $site );
		$objects = DW_WPM_S3_Client::list_objects( $prefix );
		if ( is_wp_error( $objects ) ) {
			return $objects;
		}

		$groups = array();
		foreach ( $objects as $obj ) {
			$rel   = substr( $obj['key'], strlen( $prefix ) );
			$slash = strpos( $rel, '/' );
			if ( false === $slash ) {
				continue;
			}
			$snap_id = substr( $rel, 0, $slash );
			$fname   = substr( $rel, $slash + 1 );
			if ( ! isset( $groups[ $snap_id ] ) ) {
				$groups[ $snap_id ] = array(
					'snapshot_id'   => $snap_id,
					'has_manifest'  => false,
					'total_size'    => 0,
					'parts_count'   => 0,
					'last_modified' => 0,
				);
			}
			if ( 'manifest.json' === $fname ) {
				$groups[ $snap_id ]['has_manifest'] = true;
			} else {
				$groups[ $snap_id ]['total_size'] += (int) $obj['size'];
				++$groups[ $snap_id ]['parts_count'];
			}
			if ( (int) $obj['last_modified'] > $groups[ $snap_id ]['last_modified'] ) {
				$groups[ $snap_id ]['last_modified'] = (int) $obj['last_modified'];
			}
		}

		$snapshots = array();
		foreach ( $groups as $g ) {
			if ( ! $g['has_manifest'] ) {
				continue;
			}
			$snapshots[] = array(
				'snapshot_id' => $g['snapshot_id'],
				'created_at'  => $g['last_modified'] ? gmdate( 'Y-m-d H:i:s', $g['last_modified'] ) : $g['snapshot_id'],
				'total_size'  => $g['total_size'],
				'size_human'  => size_format( $g['total_size'], 1 ),
				'parts_count' => $g['parts_count'],
			);
		}

		usort(
			$snapshots,
			static function ( $a, $b ) {
				return strcmp( $b['snapshot_id'], $a['snapshot_id'] );
			}
		);

		return $snapshots;
	}

	/**
	 * Fetch decoded manifest.json for a specific snapshot.
	 *
	 * @param object $site        Site row.
	 * @param string $snapshot_id Snapshot ID (YYYY-MM-DD-HHMMSS).
	 * @return array|WP_Error
	 */
	public static function get_manifest( $site, $snapshot_id ) {
		$snapshot_id = preg_replace( '/[^0-9\-]/', '', (string) $snapshot_id );
		if ( '' === $snapshot_id ) {
			return new WP_Error( 'dw_wpm_bad_snapshot', __( 'Invalid snapshot ID.', 'dw-wp-monitor' ) );
		}

		$key  = self::site_prefix( $site ) . $snapshot_id . '/manifest.json';
		$json = DW_WPM_S3_Client::get_object( $key );
		if ( is_wp_error( $json ) ) {
			return $json;
		}

		$data = json_decode( $json, true );
		if ( ! is_array( $data ) || empty( $data['parts'] ) ) {
			return new WP_Error( 'dw_wpm_bad_manifest', __( 'Snapshot manifest.json is invalid or corrupted.', 'dw-wp-monitor' ) );
		}

		return $data;
	}

	/**
	 * Delete a specific off-site snapshot prefix from R2/B2.
	 *
	 * @param object $site        Site row.
	 * @param string $snapshot_id Snapshot ID.
	 * @return int|WP_Error
	 */
	public static function delete_snapshot( $site, $snapshot_id ) {
		$snapshot_id = preg_replace( '/[^0-9\-]/', '', (string) $snapshot_id );
		if ( '' === $snapshot_id ) {
			return new WP_Error( 'dw_wpm_bad_snapshot', __( 'Invalid snapshot ID.', 'dw-wp-monitor' ) );
		}

		$prefix = self::site_prefix( $site ) . $snapshot_id . '/';
		$res    = DW_WPM_S3_Client::delete_prefix( $prefix );
		if ( ! is_wp_error( $res ) ) {
			DW_WPM_DB::log_activity( $site->id, 'offsite_backup_deleted', 'info', 'Deleted off-site snapshot ' . $snapshot_id . '.' );
			DW_WPM_S3_Client::clear_usage_cache();
			self::check_storage_quota( true );
		}
		return $res;
	}

	/**
	 * Prune old complete snapshots beyond retention AND orphaned incomplete snapshots (>24h without manifest.json).
	 *
	 * @param object $site Site row.
	 */
	public static function prune_site_snapshots( $site ) {
		if ( ! DW_WPM_S3_Client::is_configured() ) {
			return;
		}

		$prefix  = self::site_prefix( $site );
		$objects = DW_WPM_S3_Client::list_objects( $prefix );
		if ( is_wp_error( $objects ) || empty( $objects ) ) {
			return;
		}

		$groups = array();
		foreach ( $objects as $obj ) {
			$rel   = substr( $obj['key'], strlen( $prefix ) );
			$slash = strpos( $rel, '/' );
			if ( false === $slash ) {
				continue;
			}
			$snap_id = substr( $rel, 0, $slash );
			$fname   = substr( $rel, $slash + 1 );
			if ( ! isset( $groups[ $snap_id ] ) ) {
				$groups[ $snap_id ] = array(
					'has_manifest'  => false,
					'last_modified' => 0,
					'keys'          => array(),
				);
			}
			$groups[ $snap_id ]['keys'][] = $obj['key'];
			if ( 'manifest.json' === $fname ) {
				$groups[ $snap_id ]['has_manifest'] = true;
			}
			if ( (int) $obj['last_modified'] > $groups[ $snap_id ]['last_modified'] ) {
				$groups[ $snap_id ]['last_modified'] = (int) $obj['last_modified'];
			}
		}

		$complete   = array();
		$orphan_cut = time() - self::ORPHAN_MAX_AGE;
		$pruned_orp = 0;

		foreach ( $groups as $snap_id => $g ) {
			if ( $g['has_manifest'] ) {
				$complete[] = $snap_id;
			} elseif ( $g['last_modified'] > 0 && $g['last_modified'] < $orphan_cut ) {
				// Orphaned partial snapshot older than 24h — delete all its objects.
				foreach ( $g['keys'] as $k ) {
					DW_WPM_S3_Client::delete_object( $k );
				}
				++$pruned_orp;
			}
		}

		if ( $pruned_orp > 0 ) {
			DW_WPM_DB::log_activity( $site->id, 'offsite_orphan_pruned', 'info', sprintf( 'Pruned %d incomplete/orphaned off-site snapshot(s) older than 24h.', $pruned_orp ) );
		}

		// Keep newest N complete snapshots.
		rsort( $complete );
		$keep = max( 1, min( 12, (int) DW_WPM_Settings::get( 'offsite_retention_count', 2 ) ) );
		if ( count( $complete ) > $keep ) {
			$expired = array_slice( $complete, $keep );
			foreach ( $expired as $old_id ) {
				foreach ( $groups[ $old_id ]['keys'] as $k ) {
					DW_WPM_S3_Client::delete_object( $k );
				}
			}
		}
	}

	/**
	 * Daily orphan cleanup across all sites with off-site backups enabled.
	 */
	public static function prune_all_orphans() {
		if ( ! DW_WPM_S3_Client::is_configured() ) {
			return;
		}
		$sites = DW_WPM_DB::get_sites( false );
		foreach ( $sites as $site ) {
			if ( ! empty( $site->offsite_backup_enabled ) ) {
				self::prune_site_snapshots( $site );
			}
		}
		self::check_storage_quota( true );
	}

	/**
	 * Check S3/R2 storage usage against the configured warning threshold (default 8 GB / 10 GB)
	 * and trigger a dashboard notice + rate-limited email notification when approaching the limit.
	 *
	 * @param bool $force_refresh Bypass cached usage.
	 * @return array|WP_Error
	 */
	public static function check_storage_quota( $force_refresh = false ) {
		if ( ! DW_WPM_S3_Client::is_configured() ) {
			delete_option( 'dw_wpm_s3_quota_warning' );
			return array();
		}

		$usage = DW_WPM_S3_Client::get_bucket_usage( $force_refresh );
		if ( is_wp_error( $usage ) ) {
			return $usage;
		}

		$warn_gb    = max( 0.5, (float) DW_WPM_Settings::get( 'offsite_warn_gb', 8.0 ) );
		$warn_bytes = (int) round( $warn_gb * 1000000000 );

		if ( (int) $usage['total_bytes'] >= $warn_bytes ) {
			update_option(
				'dw_wpm_s3_quota_warning',
				array(
					'total_human'  => $usage['total_human'],
					'total_gb'     => $usage['total_gb'],
					'limit_gb'     => $usage['limit_gb'],
					'warn_gb'      => $warn_gb,
					'percent_used' => $usage['percent_used'],
					'checked_at'   => $usage['checked_at'],
				),
				false
			);

			// Email at most once every 7 days while over the warning threshold.
			if ( ! get_transient( 'dw_wpm_s3_warn_emailed' ) ) {
				DW_WPM_Notifier::notify_storage_warning( $usage, $warn_gb );
				DW_WPM_DB::log_activity(
					0,
					'offsite_quota_warning',
					'warning',
					sprintf( 'Off-site S3 storage reached %s (%.1f%% of %.1f GB limit).', $usage['total_human'], $usage['percent_used'], $usage['limit_gb'] )
				);
				set_transient( 'dw_wpm_s3_warn_emailed', 1, 7 * DAY_IN_SECONDS );
			}
		} else {
			delete_option( 'dw_wpm_s3_quota_warning' );
			delete_transient( 'dw_wpm_s3_warn_emailed' );
		}

		return $usage;
	}

	/**
	 * Start scheduled off-site full backup queue across all opted-in sites.
	 */
	public static function start_scheduled_queue() {
		if ( ! DW_WPM_Settings::get( 'offsite_enabled', false ) || ! DW_WPM_S3_Client::is_configured() ) {
			return;
		}

		$sites = DW_WPM_DB::get_sites( true );
		$ids   = array();
		foreach ( $sites as $site ) {
			if ( ! empty( $site->offsite_backup_enabled ) && ! empty( $site->api_key ) ) {
				$ids[] = (int) $site->id;
			}
		}

		if ( empty( $ids ) ) {
			return;
		}

		update_option(
			self::CRON_STATE_OPTION,
			array(
				'queue'           => $ids,
				'current_site_id' => 0,
			),
			false
		);

		if ( ! wp_next_scheduled( 'dw_wpm_cron_offsite_worker' ) ) {
			wp_schedule_single_event( time() + 15, 'dw_wpm_cron_offsite_worker' );
		}
	}

	/**
	 * Process one step of the scheduled off-site backup queue, then reschedule next tick.
	 */
	public static function process_cron_tick() {
		$cron = get_option( self::CRON_STATE_OPTION, array() );
		if ( ! is_array( $cron ) ) {
			delete_option( self::CRON_STATE_OPTION );
			return;
		}

		$current_id = isset( $cron['current_site_id'] ) ? (int) $cron['current_site_id'] : 0;
		$queue      = isset( $cron['queue'] ) && is_array( $cron['queue'] ) ? $cron['queue'] : array();

		if ( 0 === $current_id ) {
			if ( empty( $queue ) ) {
				delete_option( self::CRON_STATE_OPTION );
				return;
			}
			$current_id = (int) array_shift( $queue );
			$site       = DW_WPM_DB::get_site( $current_id );
			if ( ! $site || (int) $site->is_active !== 1 ) {
				update_option( self::CRON_STATE_OPTION, array( 'queue' => $queue, 'current_site_id' => 0 ), false );
				wp_schedule_single_event( time() + 10, 'dw_wpm_cron_offsite_worker' );
				return;
			}

			$started = self::start_run( $site );
			if ( is_wp_error( $started ) ) {
				// Move on to next site on init error.
				update_option( self::CRON_STATE_OPTION, array( 'queue' => $queue, 'current_site_id' => 0 ), false );
				if ( ! empty( $queue ) ) {
					wp_schedule_single_event( time() + 20, 'dw_wpm_cron_offsite_worker' );
				} else {
					delete_option( self::CRON_STATE_OPTION );
				}
				return;
			}

			update_option( self::CRON_STATE_OPTION, array( 'queue' => $queue, 'current_site_id' => $current_id ), false );
			wp_schedule_single_event( time() + 15, 'dw_wpm_cron_offsite_worker' );
			return;
		}

		$site = DW_WPM_DB::get_site( $current_id );
		if ( ! $site ) {
			update_option( self::CRON_STATE_OPTION, array( 'queue' => $queue, 'current_site_id' => 0 ), false );
			if ( ! empty( $queue ) ) {
				wp_schedule_single_event( time() + 15, 'dw_wpm_cron_offsite_worker' );
			} else {
				delete_option( self::CRON_STATE_OPTION );
			}
			return;
		}

		$step_res = self::run_next_step( $site );
		if ( is_wp_error( $step_res ) || ! empty( $step_res['done'] ) ) {
			update_option( self::CRON_STATE_OPTION, array( 'queue' => $queue, 'current_site_id' => 0 ), false );
			if ( ! empty( $queue ) ) {
				wp_schedule_single_event( time() + 30, 'dw_wpm_cron_offsite_worker' );
			} else {
				delete_option( self::CRON_STATE_OPTION );
			}
			return;
		}

		// More steps remain for current site.
		wp_schedule_single_event( time() + 15, 'dw_wpm_cron_offsite_worker' );
	}
}
