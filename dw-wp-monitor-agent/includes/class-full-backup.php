<?php
/**
 * Chunked off-site full backup engine for DW WP Monitor Agent.
 *
 * Builds modular backup parts (database.sql.gz, config.zip, themes.zip, plugins.zip,
 * uploads-part-00N.zip) and streams each part directly to a short-lived pre-signed
 * S3 PUT URL via cURL CURLOPT_INFILE — zero master credentials on the child site,
 * zero RAM buffering, and immediate temp file cleanup.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DW_WPM_Agent_Full_Backup {

	const CHUNK_TARGET_BYTES = 62914560; // 60 MB.

	/**
	 * Directories always excluded from full backups.
	 *
	 * @return array
	 */
	private static function excluded_dirs() {
		return array(
			'cache',
			'w3tc-config',
			'updraft',
			'ai1wm-backups',
			'backups-dup-lite',
			'backups-dup-pro',
			'dw-wpm-backups',
			'et-cache',
			'litespeed',
			'wflogs',
			'node_modules',
			'.git',
			'.svn',
		);
	}

	/**
	 * File extensions excluded so we never back up existing backup archives/dumps.
	 *
	 * @return array
	 */
	private static function excluded_extensions() {
		return array( 'zip', 'tar', 'gz', 'tgz', 'wpress', 'sql', 'jpa', 'daf' );
	}

	/**
	 * Already-compressed extensions stored without re-compression (CM_STORE) for speed.
	 *
	 * @return array
	 */
	private static function store_only_extensions() {
		return array( 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'mp4', 'mov', 'm4v', 'webm', 'avi', 'mp3', 'ogg', 'wav', 'pdf', 'woff', 'woff2' );
	}

	/**
	 * Resolve temporary staging directory for full-backup runs.
	 *
	 * @return string|WP_Error
	 */
	private static function get_tmp_dir() {
		$storage = DW_WPM_Agent_Backup::get_storage_info();
		if ( is_wp_error( $storage ) ) {
			return $storage;
		}
		$tmp = trailingslashit( $storage['path'] ) . 'offsite-tmp';
		if ( ! is_dir( $tmp ) ) {
			wp_mkdir_p( $tmp );
			@file_put_contents( $tmp . '/index.php', "<?php // Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents,WordPress.PHP.NoSilencedErrors.Discouraged
		}
		if ( ! is_dir( $tmp ) || ! is_writable( $tmp ) ) {
			return new WP_Error( 'dw_wpm_tmp_unwritable', __( 'Off-site staging directory is not writable.', 'dw-wp-monitor-agent' ) );
		}
		return $tmp;
	}

	/**
	 * Step 0: Initialize a full-backup run by scanning wp-content/uploads into ~60 MB chunks.
	 *
	 * @return array|WP_Error
	 */
	public static function init_run() {
		global $wpdb;

		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'dw_wpm_no_ziparchive', __( 'PHP ZipArchive extension is not enabled.', 'dw-wp-monitor-agent' ) );
		}
		if ( ! function_exists( 'curl_init' ) ) {
			return new WP_Error( 'dw_wpm_no_curl', __( 'PHP cURL extension is required for streaming off-site uploads.', 'dw-wp-monitor-agent' ) );
		}

		$tmp = self::get_tmp_dir();
		if ( is_wp_error( $tmp ) ) {
			return $tmp;
		}

		// Clean any stale staging files older than 6 hours.
		self::cleanup_stale_tmp( $tmp );

		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 180 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		try {
			$run_id = gmdate( 'YmdHis' ) . '-' . bin2hex( random_bytes( 6 ) );
		} catch ( Exception $e ) {
			$run_id = gmdate( 'YmdHis' ) . '-' . strtolower( wp_generate_password( 12, false, false ) );
		}

		$uploads      = wp_upload_dir();
		$uploads_base = ! empty( $uploads['basedir'] ) ? realpath( $uploads['basedir'] ) : '';
		$batches      = array();
		$total_files  = 0;
		$total_bytes  = 0;

		if ( $uploads_base && is_dir( $uploads_base ) ) {
			$skip_dirs = self::excluded_dirs();
			$skip_exts = self::excluded_extensions();
			$base_len  = strlen( $uploads_base ) + 1;

			$iter = new RecursiveIteratorIterator(
				new RecursiveCallbackFilterIterator(
					new RecursiveDirectoryIterator( $uploads_base, FilesystemIterator::SKIP_DOTS ),
					static function ( $current ) use ( $skip_dirs ) {
						$name = $current->getFilename();
						if ( $current->isDir() && in_array( $name, $skip_dirs, true ) ) {
							return false;
						}
						if ( $current->isFile() && in_array( $name, array( '.DS_Store', 'Thumbs.db' ), true ) ) {
							return false;
						}
						return true;
					}
				),
				RecursiveIteratorIterator::LEAVES_ONLY
			);

			$current_batch = array();
			$current_bytes = 0;

			foreach ( $iter as $file ) {
				if ( ! $file->isFile() || ! $file->isReadable() ) {
					continue;
				}
				$full = $file->getRealPath();
				if ( ! $full ) {
					continue;
				}
				$ext = strtolower( pathinfo( $full, PATHINFO_EXTENSION ) );
				if ( in_array( $ext, $skip_exts, true ) ) {
					continue;
				}

				$size = (int) $file->getSize();
				$rel  = str_replace( '\\', '/', substr( $full, $base_len ) );

				// Handle oversized single files (>60 MB) in their own dedicated chunk.
				if ( $size > self::CHUNK_TARGET_BYTES ) {
					if ( ! empty( $current_batch ) ) {
						$batches[]     = $current_batch;
						$current_batch = array();
						$current_bytes = 0;
					}
					$batches[] = array( $rel );
				} else {
					if ( ! empty( $current_batch ) && ( $current_bytes + $size ) > self::CHUNK_TARGET_BYTES ) {
						$batches[]     = $current_batch;
						$current_batch = array();
						$current_bytes = 0;
					}
					$current_batch[] = $rel;
					$current_bytes  += $size;
				}

				++$total_files;
				$total_bytes += $size;
			}

			if ( ! empty( $current_batch ) ) {
				$batches[] = $current_batch;
			}
		}

		$plan = array(
			'run_id'       => $run_id,
			'uploads_base' => $uploads_base,
			'batches'      => $batches,
			'created_at'   => time(),
		);

		$plan_file = trailingslashit( $tmp ) . 'plan-' . $run_id . '.json';
		if ( false === file_put_contents( $plan_file, wp_json_encode( $plan ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			return new WP_Error( 'dw_wpm_plan_write_failed', __( 'Could not write backup plan file.', 'dw-wp-monitor-agent' ) );
		}

		return array(
			'run_id'               => $run_id,
			'upload_batches_count' => count( $batches ),
			'uploads_total_files'  => $total_files,
			'uploads_total_bytes'  => $total_bytes,
			'wp_version'           => get_bloginfo( 'version' ),
			'php_version'          => PHP_VERSION,
			'table_prefix'         => $wpdb->prefix,
			'site_url'             => home_url( '/' ),
			'agent_version'        => DW_WPM_AGENT_VERSION,
		);
	}

	/**
	 * Build a single backup part and stream it directly to the provided pre-signed S3 PUT URL.
	 *
	 * @param string $run_id      Run identifier from init_run().
	 * @param string $part_type   'db', 'config', 'themes', 'plugins', or 'uploads'.
	 * @param int    $batch_index 0-based index for 'uploads' parts.
	 * @param string $put_url     Short-lived pre-signed S3 PUT URL.
	 * @return array|WP_Error
	 */
	public static function build_and_upload_part( $run_id, $part_type, $batch_index, $put_url ) {
		if ( ! preg_match( '/^[0-9]{14}-[a-z0-9]{12}$/', (string) $run_id ) ) {
			return new WP_Error( 'dw_wpm_bad_run_id', __( 'Invalid backup run ID.', 'dw-wp-monitor-agent' ) );
		}
		if ( empty( $put_url ) || 0 !== strpos( (string) $put_url, 'https://' ) ) {
			return new WP_Error( 'dw_wpm_bad_put_url', __( 'Valid HTTPS pre-signed PUT URL is required.', 'dw-wp-monitor-agent' ) );
		}

		$tmp = self::get_tmp_dir();
		if ( is_wp_error( $tmp ) ) {
			return $tmp;
		}

		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		$started    = microtime( true );
		$file_count = 0;

		switch ( $part_type ) {
			case 'db':
				$filename = 'database.sql.gz';
				$tmp_file = trailingslashit( $tmp ) . $run_id . '-' . $filename;
				$res      = self::dump_database_gzipped( $tmp_file );
				if ( is_wp_error( $res ) ) {
					@unlink( $tmp_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink,WordPress.PHP.NoSilencedErrors.Discouraged
					return $res;
				}
				$file_count = (int) $res['tables'];
				break;

			case 'config':
				$filename = 'config.zip';
				$tmp_file = trailingslashit( $tmp ) . $run_id . '-' . $filename;
				$res      = self::zip_config_files( $tmp_file );
				if ( is_wp_error( $res ) ) {
					@unlink( $tmp_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink,WordPress.PHP.NoSilencedErrors.Discouraged
					return $res;
				}
				$file_count = (int) $res;
				break;

			case 'themes':
				$filename = 'themes.zip';
				$tmp_file = trailingslashit( $tmp ) . $run_id . '-' . $filename;
				$res      = self::zip_directory( get_theme_root(), $tmp_file, 'wp-content/themes' );
				if ( is_wp_error( $res ) ) {
					@unlink( $tmp_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink,WordPress.PHP.NoSilencedErrors.Discouraged
					return $res;
				}
				$file_count = (int) $res;
				break;

			case 'plugins':
				$filename = 'plugins.zip';
				$tmp_file = trailingslashit( $tmp ) . $run_id . '-' . $filename;
				$res      = self::zip_directory( WP_PLUGIN_DIR, $tmp_file, 'wp-content/plugins' );
				if ( is_wp_error( $res ) ) {
					@unlink( $tmp_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink,WordPress.PHP.NoSilencedErrors.Discouraged
					return $res;
				}
				$file_count = (int) $res;
				break;

			case 'uploads':
				$plan_file = trailingslashit( $tmp ) . 'plan-' . $run_id . '.json';
				if ( ! file_exists( $plan_file ) ) {
					return new WP_Error( 'dw_wpm_missing_plan', __( 'Backup plan file not found (run expired).', 'dw-wp-monitor-agent' ) );
				}
				$plan = json_decode( (string) file_get_contents( $plan_file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
				if ( ! is_array( $plan ) || ! isset( $plan['batches'][ $batch_index ] ) ) {
					return new WP_Error( 'dw_wpm_bad_batch', __( 'Requested uploads batch index does not exist.', 'dw-wp-monitor-agent' ) );
				}
				$filename = sprintf( 'uploads-part-%03d.zip', (int) $batch_index + 1 );
				$tmp_file = trailingslashit( $tmp ) . $run_id . '-' . $filename;
				$res      = self::zip_uploads_batch( $plan['uploads_base'], $plan['batches'][ $batch_index ], $tmp_file );
				if ( is_wp_error( $res ) ) {
					@unlink( $tmp_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink,WordPress.PHP.NoSilencedErrors.Discouraged
					return $res;
				}
				$file_count = (int) $res;
				break;

			default:
				return new WP_Error( 'dw_wpm_bad_part', __( 'Unsupported backup part type.', 'dw-wp-monitor-agent' ) );
		}

		if ( ! file_exists( $tmp_file ) ) {
			return new WP_Error( 'dw_wpm_part_missing', __( 'Backup part file was not created.', 'dw-wp-monitor-agent' ) );
		}

		$size   = (int) filesize( $tmp_file );
		$sha256 = (string) hash_file( 'sha256', $tmp_file );

		// Stream directly to S3/R2/B2 via cURL PUT.
		$upload = self::stream_put_file( $tmp_file, $put_url );
		@unlink( $tmp_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink,WordPress.PHP.NoSilencedErrors.Discouraged

		if ( is_wp_error( $upload ) ) {
			return $upload;
		}

		return array(
			'filename'     => $filename,
			'part_type'    => $part_type,
			'size'         => $size,
			'sha256'       => $sha256,
			'file_count'   => $file_count,
			'duration_sec' => round( microtime( true ) - $started, 2 ),
		);
	}

	/**
	 * Remove temporary plan file after run completes or aborts.
	 *
	 * @param string $run_id Run ID.
	 */
	public static function cleanup_run( $run_id ) {
		if ( ! preg_match( '/^[0-9]{14}-[a-z0-9]{12}$/', (string) $run_id ) ) {
			return;
		}
		$tmp = self::get_tmp_dir();
		if ( is_wp_error( $tmp ) ) {
			return;
		}
		$files = glob( trailingslashit( $tmp ) . '*' . $run_id . '*' );
		if ( is_array( $files ) ) {
			foreach ( $files as $f ) {
				@unlink( $f ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink,WordPress.PHP.NoSilencedErrors.Discouraged
			}
		}
	}

	/**
	 * Remove abandoned temp files older than 6 hours.
	 *
	 * @param string $tmp Temp dir.
	 */
	private static function cleanup_stale_tmp( $tmp ) {
		$files = glob( trailingslashit( $tmp ) . '*' );
		if ( ! is_array( $files ) ) {
			return;
		}
		$cutoff = time() - ( 6 * HOUR_IN_SECONDS );
		foreach ( $files as $f ) {
			if ( is_file( $f ) && 'index.php' !== basename( $f ) && (int) filemtime( $f ) < $cutoff ) {
				@unlink( $f ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink,WordPress.PHP.NoSilencedErrors.Discouraged
			}
		}
	}

	/**
	 * Stream a local file to a pre-signed S3 PUT URL using cURL CURLOPT_INFILE (constant low RAM).
	 *
	 * @param string $file_path Local file path.
	 * @param string $put_url   Pre-signed HTTPS PUT URL.
	 * @return true|WP_Error
	 */
	private static function stream_put_file( $file_path, $put_url ) {
		$fh = @fopen( $file_path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen,WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! $fh ) {
			return new WP_Error( 'dw_wpm_stream_open', __( 'Could not open backup part for streaming upload.', 'dw-wp-monitor-agent' ) );
		}

		$size = (int) filesize( $file_path );
		$ch   = curl_init( $put_url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_init
		curl_setopt_array( // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt_array
			$ch,
			array(
				CURLOPT_PUT            => true,
				CURLOPT_INFILE         => $fh,
				CURLOPT_INFILESIZE     => $size,
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_TIMEOUT        => 240,
				CURLOPT_CONNECTTIMEOUT => 20,
				CURLOPT_HTTPHEADER     => array( 'Expect:' ),
			)
		);

		$resp_body = curl_exec( $ch ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_exec
		$curl_err  = curl_error( $ch ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_error
		$http_code = (int) curl_getinfo( $ch, CURLINFO_HTTP_CODE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_getinfo
		curl_close( $ch ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_close
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		if ( '' !== $curl_err ) {
			return new WP_Error( 'dw_wpm_curl_put_err', 'S3 upload error: ' . $curl_err );
		}
		if ( $http_code < 200 || $http_code >= 300 ) {
			$detail = '';
			if ( is_string( $resp_body ) && preg_match( '#<Message>(.*?)</Message>#s', $resp_body, $m ) ) {
				$detail = ': ' . wp_strip_all_tags( $m[1] );
			}
			return new WP_Error( 'dw_wpm_s3_put_' . $http_code, sprintf( 'S3 PUT returned HTTP %d%s', $http_code, $detail ) );
		}

		return true;
	}

	/**
	 * Streaming gzipped pure-PHP $wpdb dump with LIMIT 500 batching, $wpdb->flush(),
	 * binary/blob hex encoding (0x...), NULL safety, FK checks off, and views after base tables.
	 *
	 * @param string $gz_path Output .sql.gz file path.
	 * @return array|WP_Error { tables: int, rows: int }
	 */
	private static function dump_database_gzipped( $gz_path ) {
		global $wpdb;

		if ( ! function_exists( 'gzopen' ) ) {
			return new WP_Error( 'dw_wpm_no_zlib', __( 'PHP zlib extension (gzopen) is required for gzipped database dumps.', 'dw-wp-monitor-agent' ) );
		}

		$gz = @gzopen( $gz_path, 'wb6' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! $gz ) {
			return new WP_Error( 'dw_wpm_gz_open_failed', __( 'Could not create gzipped SQL dump file.', 'dw-wp-monitor-agent' ) );
		}

		gzwrite( $gz, "-- DW WP Monitor Full Off-Site Database Snapshot\n" );
		gzwrite( $gz, '-- Site: ' . home_url( '/' ) . "\n" );
		gzwrite( $gz, '-- Generated: ' . gmdate( 'c' ) . "\n\n" );
		gzwrite( $gz, "SET SQL_MODE = \"NO_AUTO_VALUE_ON_ZERO\";\nSET FOREIGN_KEY_CHECKS = 0;\nSET UNIQUE_CHECKS = 0;\n\n" );

		$raw_tables  = $wpdb->get_results( 'SHOW FULL TABLES', ARRAY_N ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$base_tables = array();
		$views       = array();

		if ( is_array( $raw_tables ) ) {
			foreach ( $raw_tables as $rt ) {
				$t_name = (string) $rt[0];
				$t_type = isset( $rt[1] ) ? strtoupper( (string) $rt[1] ) : 'BASE TABLE';
				if ( 'VIEW' === $t_type ) {
					$views[] = $t_name;
				} else {
					$base_tables[] = $t_name;
				}
			}
		}

		$table_count = 0;
		$total_rows  = 0;
		$chunk_size  = 500;

		foreach ( $base_tables as $table ) {
			$table_esc = str_replace( '`', '``', $table );
			$create    = $wpdb->get_row( "SHOW CREATE TABLE `{$table_esc}`", ARRAY_N ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			if ( empty( $create[1] ) ) {
				continue;
			}

			// Detect binary/blob/bit columns for safe hex literal encoding.
			$columns     = $wpdb->get_results( "SHOW COLUMNS FROM `{$table_esc}`", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$binary_cols = array();
			if ( is_array( $columns ) ) {
				foreach ( $columns as $col ) {
					$type = isset( $col['Type'] ) ? strtolower( (string) $col['Type'] ) : '';
					if ( preg_match( '/\b(blob|tinyblob|mediumblob|longblob|binary|varbinary|bit)\b/', $type ) ) {
						$binary_cols[ $col['Field'] ] = true;
					}
				}
			}

			++$table_count;
			gzwrite( $gz, "-- Table: `{$table_esc}`\n" );
			gzwrite( $gz, "DROP TABLE IF EXISTS `{$table_esc}`;\n" );
			gzwrite( $gz, $create[1] . ";\n\n" );

			$offset = 0;
			while ( true ) {
				$rows = $wpdb->get_results(
					$wpdb->prepare( "SELECT * FROM `{$table_esc}` LIMIT %d OFFSET %d", $chunk_size, $offset ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
					ARRAY_A
				);

				if ( empty( $rows ) ) {
					$wpdb->flush();
					break;
				}

				$cols     = array_keys( $rows[0] );
				$col_list = '`' . implode( '`, `', array_map( static function ( $c ) { return str_replace( '`', '``', $c ); }, $cols ) ) . '`';

				// Emit in 100-row INSERT statements so max_allowed_packet is never exceeded on restore.
				$row_chunks = array_chunk( $rows, 100 );
				foreach ( $row_chunks as $rc ) {
					$values_batch = array();
					foreach ( $rc as $row ) {
						$vals = array();
						foreach ( $row as $col_name => $val ) {
							if ( null === $val ) {
								$vals[] = 'NULL';
							} elseif ( isset( $binary_cols[ $col_name ] ) && '' !== $val ) {
								$vals[] = '0x' . bin2hex( (string) $val );
							} else {
								$vals[] = "'" . esc_sql( (string) $val ) . "'";
							}
						}
						$values_batch[] = '(' . implode( ', ', $vals ) . ')';
						++$total_rows;
					}
					gzwrite( $gz, "INSERT INTO `{$table_esc}` ({$col_list}) VALUES\n" . implode( ",\n", $values_batch ) . ";\n" );
				}

				$fetched = count( $rows );
				$wpdb->flush();
				if ( $fetched < $chunk_size ) {
					break;
				}
				$offset += $chunk_size;
			}
			gzwrite( $gz, "\n" );
		}

		// Export SQL views after all base tables exist.
		foreach ( $views as $view ) {
			$view_esc = str_replace( '`', '``', $view );
			$create   = $wpdb->get_row( "SHOW CREATE VIEW `{$view_esc}`", ARRAY_N ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			if ( ! empty( $create[1] ) ) {
				gzwrite( $gz, "-- View: `{$view_esc}`\n" );
				gzwrite( $gz, "DROP VIEW IF EXISTS `{$view_esc}`;\n" );
				gzwrite( $gz, $create[1] . ";\n\n" );
			}
		}

		gzwrite( $gz, "SET UNIQUE_CHECKS = 1;\nSET FOREIGN_KEY_CHECKS = 1;\n" );
		gzclose( $gz );

		return array(
			'tables' => $table_count,
			'rows'   => $total_rows,
		);
	}

	/**
	 * Zip wp-config.php and .htaccess into config.zip.
	 *
	 * @param string $zip_path Output zip path.
	 * @return int|WP_Error File count.
	 */
	private static function zip_config_files( $zip_path ) {
		$zip = new ZipArchive();
		if ( true !== $zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
			return new WP_Error( 'dw_wpm_zip_open', __( 'Could not create config.zip.', 'dw-wp-monitor-agent' ) );
		}

		$count = 0;
		if ( file_exists( ABSPATH . 'wp-config.php' ) && is_readable( ABSPATH . 'wp-config.php' ) ) {
			$zip->addFile( ABSPATH . 'wp-config.php', 'wp-config.php' );
			++$count;
		} elseif ( file_exists( dirname( untrailingslashit( ABSPATH ) ) . '/wp-config.php' ) && is_readable( dirname( untrailingslashit( ABSPATH ) ) . '/wp-config.php' ) ) {
			$zip->addFile( dirname( untrailingslashit( ABSPATH ) ) . '/wp-config.php', 'wp-config.php' );
			++$count;
		}
		if ( file_exists( ABSPATH . '.htaccess' ) && is_readable( ABSPATH . '.htaccess' ) ) {
			$zip->addFile( ABSPATH . '.htaccess', '.htaccess' );
			++$count;
		}

		// Ensure archive is valid even if empty.
		if ( 0 === $count ) {
			$zip->addFromString( '.dw-config-empty', '' );
		}

		$zip->close();
		return $count;
	}

	/**
	 * Zip a full directory (themes or plugins) with junk/cache/archive exclusions.
	 *
	 * @param string $source_dir Source folder.
	 * @param string $zip_path   Output zip path.
	 * @param string $zip_prefix Archive path prefix.
	 * @return int|WP_Error File count.
	 */
	private static function zip_directory( $source_dir, $zip_path, $zip_prefix ) {
		$source_dir = realpath( $source_dir );
		$zip        = new ZipArchive();
		if ( true !== $zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
			return new WP_Error( 'dw_wpm_zip_open', __( 'Could not create zip archive.', 'dw-wp-monitor-agent' ) );
		}

		$count = 0;
		if ( $source_dir && is_dir( $source_dir ) ) {
			$skip_dirs = self::excluded_dirs();
			$skip_exts = self::excluded_extensions();
			$store_ext = self::store_only_extensions();
			$base_len  = strlen( $source_dir ) + 1;

			$iter = new RecursiveIteratorIterator(
				new RecursiveCallbackFilterIterator(
					new RecursiveDirectoryIterator( $source_dir, FilesystemIterator::SKIP_DOTS ),
					static function ( $current ) use ( $skip_dirs ) {
						$name = $current->getFilename();
						if ( $current->isDir() && in_array( $name, $skip_dirs, true ) ) {
							return false;
						}
						if ( $current->isFile() && in_array( $name, array( '.DS_Store', 'Thumbs.db' ), true ) ) {
							return false;
						}
						return true;
					}
				),
				RecursiveIteratorIterator::LEAVES_ONLY
			);

			foreach ( $iter as $file ) {
				if ( ! $file->isFile() || ! $file->isReadable() ) {
					continue;
				}
				$full = $file->getRealPath();
				if ( ! $full ) {
					continue;
				}
				$ext = strtolower( pathinfo( $full, PATHINFO_EXTENSION ) );
				if ( in_array( $ext, $skip_exts, true ) ) {
					continue;
				}
				$rel   = str_replace( '\\', '/', substr( $full, $base_len ) );
				$entry = trim( $zip_prefix, '/' ) . '/' . $rel;
				if ( $zip->addFile( $full, $entry ) ) {
					if ( in_array( $ext, $store_ext, true ) && method_exists( $zip, 'setCompressionName' ) ) {
						$zip->setCompressionName( $entry, ZipArchive::CM_STORE );
					}
					++$count;
				}
			}
		}

		if ( 0 === $count ) {
			$zip->addFromString( trim( $zip_prefix, '/' ) . '/.empty', '' );
		}

		$zip->close();
		return $count;
	}

	/**
	 * Zip a single batch of relative file paths from wp-content/uploads.
	 * Uses CM_STORE for media and >60 MB files for maximum speed.
	 *
	 * @param string $uploads_base Absolute path to wp-content/uploads.
	 * @param array  $rel_files    List of relative paths.
	 * @param string $zip_path     Output zip path.
	 * @return int|WP_Error File count.
	 */
	private static function zip_uploads_batch( $uploads_base, $rel_files, $zip_path ) {
		$zip = new ZipArchive();
		if ( true !== $zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
			return new WP_Error( 'dw_wpm_zip_open', __( 'Could not create uploads batch zip.', 'dw-wp-monitor-agent' ) );
		}

		$store_ext = self::store_only_extensions();
		$count     = 0;

		foreach ( $rel_files as $rel ) {
			$full = trailingslashit( $uploads_base ) . ltrim( (string) $rel, '/' );
			if ( ! is_file( $full ) || ! is_readable( $full ) ) {
				continue;
			}
			$entry = 'wp-content/uploads/' . ltrim( str_replace( '\\', '/', (string) $rel ), '/' );
			if ( $zip->addFile( $full, $entry ) ) {
				$ext  = strtolower( pathinfo( $full, PATHINFO_EXTENSION ) );
				$size = (int) filesize( $full );
				if ( ( $size > self::CHUNK_TARGET_BYTES || in_array( $ext, $store_ext, true ) ) && method_exists( $zip, 'setCompressionName' ) ) {
					$zip->setCompressionName( $entry, ZipArchive::CM_STORE );
				}
				++$count;
			}
		}

		if ( 0 === $count ) {
			$zip->addFromString( 'wp-content/uploads/.empty', '' );
		}

		$zip->close();
		return $count;
	}
}
