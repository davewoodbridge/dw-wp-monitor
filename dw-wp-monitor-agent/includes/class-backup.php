<?php
/**
 * Lightweight on-server backup engine for DW WP Monitor Agent.
 *
 * Backs up:
 *  - Full WordPress database (streaming pure-PHP $wpdb SQL dump, no mysqldump required)
 *  - Core config files (wp-config.php, .htaccess)
 *  - Installed themes (wp-content/themes)
 *  - Optionally installed plugins (wp-content/plugins) when requested
 *
 * Always skips wp-content/uploads (media) and backup directories to stay fast & compact.
 * Stores archives outside ABSPATH (above webroot) whenever writable, falling back to
 * a locked-down directory with randomized filenames.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DW_WPM_Agent_Backup {

	const DIR_NAME = 'dw-wpm-backups';

	/**
	 * Resolve and ensure the backup storage directory exists.
	 * Prefers one level above ABSPATH (outside public_html) when writable.
	 *
	 * @return array|WP_Error { path: string, above_webroot: bool }
	 */
	public static function get_storage_info() {
		$abspath_clean = untrailingslashit( ABSPATH );
		$parent_dir    = dirname( $abspath_clean );
		$above_path    = trailingslashit( $parent_dir ) . self::DIR_NAME;

		// Prefer storing backups outside public_html when parent is writable.
		if ( $parent_dir && $parent_dir !== $abspath_clean && is_dir( $parent_dir ) && ( is_dir( $above_path ) ? is_writable( $above_path ) : is_writable( $parent_dir ) ) ) {
			if ( ! is_dir( $above_path ) ) {
				wp_mkdir_p( $above_path );
			}
			if ( is_dir( $above_path ) && is_writable( $above_path ) ) {
				self::harden_directory( $above_path );
				return array(
					'path'          => $above_path,
					'above_webroot' => true,
				);
			}
		}

		// Fallback inside wp-content with strict deny rules and randomized filenames.
		$fallback = trailingslashit( WP_CONTENT_DIR ) . self::DIR_NAME;
		if ( ! is_dir( $fallback ) ) {
			wp_mkdir_p( $fallback );
		}
		if ( ! is_dir( $fallback ) || ! is_writable( $fallback ) ) {
			return new WP_Error( 'dw_wpm_backup_dir_unwritable', __( 'Backup storage directory is not writable.', 'dw-wp-monitor-agent' ) );
		}

		self::harden_directory( $fallback );
		return array(
			'path'          => $fallback,
			'above_webroot' => false,
		);
	}

	/**
	 * Protect backup directory from direct HTTP listing/access.
	 *
	 * @param string $dir Directory path.
	 */
	private static function harden_directory( $dir ) {
		$index = trailingslashit( $dir ) . 'index.php';
		if ( ! file_exists( $index ) ) {
			@file_put_contents( $index, "<?php // Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents,WordPress.PHP.NoSilencedErrors.Discouraged
		}

		$htaccess = trailingslashit( $dir ) . '.htaccess';
		if ( ! file_exists( $htaccess ) ) {
			$rules = "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder deny,allow\nDeny from all\n</IfModule>\nOptions -Indexes\n";
			@file_put_contents( $htaccess, $rules ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents,WordPress.PHP.NoSilencedErrors.Discouraged
		}
	}

	/**
	 * Create a new compressed zip backup snapshot.
	 *
	 * @param bool $include_plugins Whether to also include wp-content/plugins.
	 * @param int  $max_keep        Maximum snapshots to retain after creation.
	 * @return array|WP_Error
	 */
	public static function create_backup( $include_plugins = false, $max_keep = 4 ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'dw_wpm_no_ziparchive', __( 'PHP ZipArchive extension is not enabled on this server.', 'dw-wp-monitor-agent' ) );
		}

		$storage = self::get_storage_info();
		if ( is_wp_error( $storage ) ) {
			return $storage;
		}

		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		$started = microtime( true );
		try {
			$rand = bin2hex( random_bytes( 6 ) );
		} catch ( Exception $e ) {
			$rand = strtolower( wp_generate_password( 12, false, false ) );
		}

		$filename = sprintf( 'dw-backup-%s-%s.zip', gmdate( 'Y-m-d-His' ), $rand );
		$zip_path = trailingslashit( $storage['path'] ) . $filename;
		$sql_path = trailingslashit( $storage['path'] ) . 'tmp-' . $rand . '.sql';

		// 1. Stream database dump to temporary SQL file.
		$db_info = self::dump_database_to_file( $sql_path );
		if ( is_wp_error( $db_info ) ) {
			@unlink( $sql_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink,WordPress.PHP.NoSilencedErrors.Discouraged
			return $db_info;
		}

		// 2. Assemble ZIP archive.
		$zip = new ZipArchive();
		if ( true !== $zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
			@unlink( $sql_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink,WordPress.PHP.NoSilencedErrors.Discouraged
			return new WP_Error( 'dw_wpm_zip_open_failed', __( 'Could not create backup ZIP archive.', 'dw-wp-monitor-agent' ) );
		}

		// Add SQL dump.
		$zip->addFile( $sql_path, 'database.sql' );

		// Add core config files (wp-config.php & .htaccess).
		$config_files = array();
		if ( file_exists( ABSPATH . 'wp-config.php' ) && is_readable( ABSPATH . 'wp-config.php' ) ) {
			$zip->addFile( ABSPATH . 'wp-config.php', 'config/wp-config.php' );
			$config_files[] = 'wp-config.php';
		} elseif ( file_exists( dirname( untrailingslashit( ABSPATH ) ) . '/wp-config.php' ) && is_readable( dirname( untrailingslashit( ABSPATH ) ) . '/wp-config.php' ) ) {
			$zip->addFile( dirname( untrailingslashit( ABSPATH ) ) . '/wp-config.php', 'config/wp-config.php' );
			$config_files[] = 'wp-config.php (parent)';
		}
		if ( file_exists( ABSPATH . '.htaccess' ) && is_readable( ABSPATH . '.htaccess' ) ) {
			$zip->addFile( ABSPATH . '.htaccess', 'config/.htaccess' );
			$config_files[] = '.htaccess';
		}

		// Add themes directory.
		$themes_root  = get_theme_root();
		$themes_count = self::add_directory_to_zip( $zip, $themes_root, 'themes' );

		// Optionally add plugins directory.
		$plugins_count = 0;
		if ( $include_plugins && defined( 'WP_PLUGIN_DIR' ) && is_dir( WP_PLUGIN_DIR ) ) {
			$plugins_count = self::add_directory_to_zip( $zip, WP_PLUGIN_DIR, 'plugins' );
		}

		$duration_s = round( microtime( true ) - $started, 2 );

		$manifest = array(
			'created_at_utc'  => gmdate( 'c' ),
			'site_url'        => home_url( '/' ),
			'wp_version'      => get_bloginfo( 'version' ),
			'php_version'     => PHP_VERSION,
			'agent_version'   => DW_WPM_AGENT_VERSION,
			'tables_dumped'   => (int) $db_info['tables'],
			'rows_dumped'     => (int) $db_info['rows'],
			'config_files'    => $config_files,
			'theme_files'     => $themes_count,
			'include_plugins' => (bool) $include_plugins,
			'plugin_files'    => $plugins_count,
			'duration_sec'    => $duration_s,
		);
		$zip->addFromString( 'manifest.json', wp_json_encode( $manifest, JSON_PRETTY_PRINT ) );

		$closed = $zip->close();
		@unlink( $sql_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink,WordPress.PHP.NoSilencedErrors.Discouraged

		if ( ! $closed || ! file_exists( $zip_path ) ) {
			@unlink( $zip_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink,WordPress.PHP.NoSilencedErrors.Discouraged
			return new WP_Error( 'dw_wpm_zip_close_failed', __( 'Failed to finalize backup ZIP archive.', 'dw-wp-monitor-agent' ) );
		}

		// Rotate old backups according to retention setting.
		$max_keep = max( 1, min( 20, (int) $max_keep ) );
		self::prune_backups( $storage['path'], $max_keep );

		return array(
			'filename'      => $filename,
			'size'          => (int) filesize( $zip_path ),
			'created_at'    => gmdate( 'Y-m-d H:i:s', filemtime( $zip_path ) ),
			'above_webroot' => $storage['above_webroot'],
			'manifest'      => $manifest,
		);
	}

	/**
	 * List existing backups sorted newest first.
	 *
	 * @return array|WP_Error
	 */
	public static function list_backups() {
		$storage = self::get_storage_info();
		if ( is_wp_error( $storage ) ) {
			return $storage;
		}

		$files   = glob( trailingslashit( $storage['path'] ) . 'dw-backup-*.zip' );
		$backups = array();

		if ( is_array( $files ) ) {
			foreach ( $files as $file ) {
				if ( ! is_file( $file ) ) {
					continue;
				}
				$mtime     = (int) filemtime( $file );
				$backups[] = array(
					'filename'   => basename( $file ),
					'size'       => (int) filesize( $file ),
					'created_at' => gmdate( 'Y-m-d H:i:s', $mtime ),
					'mtime'      => $mtime,
				);
			}
		}

		usort(
			$backups,
			static function ( $a, $b ) {
				return $b['mtime'] - $a['mtime'];
			}
		);

		foreach ( $backups as &$b ) {
			unset( $b['mtime'] );
		}

		return array(
			'above_webroot' => $storage['above_webroot'],
			'backups'       => $backups,
		);
	}

	/**
	 * Validate a backup filename and return its full path if it exists.
	 *
	 * @param string $filename Requested backup filename.
	 * @return string|WP_Error
	 */
	public static function resolve_backup_file( $filename ) {
		$filename = basename( (string) $filename );
		if ( ! preg_match( '/^dw-backup-[0-9]{4}-[0-9]{2}-[0-9]{2}-[0-9]{6}-[a-z0-9]{12}\.zip$/', $filename ) ) {
			return new WP_Error( 'dw_wpm_invalid_backup_name', __( 'Invalid backup filename.', 'dw-wp-monitor-agent' ), array( 'status' => 400 ) );
		}

		$storage = self::get_storage_info();
		if ( is_wp_error( $storage ) ) {
			return $storage;
		}

		$path = trailingslashit( $storage['path'] ) . $filename;
		if ( ! file_exists( $path ) || ! is_file( $path ) ) {
			return new WP_Error( 'dw_wpm_backup_not_found', __( 'Backup file not found.', 'dw-wp-monitor-agent' ), array( 'status' => 404 ) );
		}

		return $path;
	}

	/**
	 * Delete a specific backup file.
	 *
	 * @param string $filename Backup filename.
	 * @return true|WP_Error
	 */
	public static function delete_backup( $filename ) {
		$path = self::resolve_backup_file( $filename );
		if ( is_wp_error( $path ) ) {
			return $path;
		}

		if ( ! @unlink( $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink,WordPress.PHP.NoSilencedErrors.Discouraged
			return new WP_Error( 'dw_wpm_backup_delete_failed', __( 'Could not delete backup file.', 'dw-wp-monitor-agent' ), array( 'status' => 500 ) );
		}

		return true;
	}

	/**
	 * Remove oldest backups beyond $max_keep.
	 *
	 * @param string $dir      Backup directory.
	 * @param int    $max_keep Number of newest backups to keep.
	 */
	private static function prune_backups( $dir, $max_keep ) {
		$files = glob( trailingslashit( $dir ) . 'dw-backup-*.zip' );
		if ( ! is_array( $files ) || count( $files ) <= $max_keep ) {
			return;
		}

		usort(
			$files,
			static function ( $a, $b ) {
				return (int) filemtime( $b ) - (int) filemtime( $a );
			}
		);

		$to_delete = array_slice( $files, $max_keep );
		foreach ( $to_delete as $old_file ) {
			@unlink( $old_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink,WordPress.PHP.NoSilencedErrors.Discouraged
		}
	}

	/**
	 * Recursively add a directory to a ZipArchive using Unix forward slashes.
	 *
	 * @param ZipArchive $zip        Open archive.
	 * @param string     $source_dir Directory to add.
	 * @param string     $zip_prefix Prefix folder inside zip.
	 * @return int Number of files added.
	 */
	private static function add_directory_to_zip( ZipArchive $zip, $source_dir, $zip_prefix ) {
		$source_dir = realpath( $source_dir );
		if ( ! $source_dir || ! is_dir( $source_dir ) ) {
			return 0;
		}

		$count = 0;
		$skip  = array( '.git', 'node_modules', self::DIR_NAME, '.svn' );

		$iter = new RecursiveIteratorIterator(
			new RecursiveCallbackFilterIterator(
				new RecursiveDirectoryIterator( $source_dir, FilesystemIterator::SKIP_DOTS ),
				static function ( $current ) use ( $skip ) {
					$name = $current->getFilename();
					if ( in_array( $name, $skip, true ) ) {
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

		$base_len = strlen( $source_dir ) + 1;
		foreach ( $iter as $file ) {
			if ( ! $file->isFile() || ! $file->isReadable() ) {
				continue;
			}
			$full = $file->getRealPath();
			if ( ! $full ) {
				continue;
			}
			// Skip large pre-existing backup zip archives inside plugins/themes.
			if ( 'zip' === strtolower( pathinfo( $full, PATHINFO_EXTENSION ) ) ) {
				continue;
			}
			$rel   = str_replace( '\\', '/', substr( $full, $base_len ) );
			$entry = trim( $zip_prefix, '/' ) . '/' . $rel;
			if ( $zip->addFile( $full, $entry ) ) {
				++$count;
			}
		}

		return $count;
	}

	/**
	 * Stream all WordPress database tables into an SQL file using chunked $wpdb queries.
	 *
	 * @param string $sql_path Output SQL file path.
	 * @return array|WP_Error { tables: int, rows: int }
	 */
	private static function dump_database_to_file( $sql_path ) {
		global $wpdb;

		$fh = @fopen( $sql_path, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen,WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! $fh ) {
			return new WP_Error( 'dw_wpm_sql_open_failed', __( 'Could not create temporary SQL dump file.', 'dw-wp-monitor-agent' ) );
		}

		fwrite( $fh, "-- DW WP Monitor Agent Database Snapshot\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		fwrite( $fh, '-- Site: ' . home_url( '/' ) . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		fwrite( $fh, '-- Generated: ' . gmdate( 'c' ) . "\n\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		fwrite( $fh, "SET SQL_MODE = \"NO_AUTO_VALUE_ON_ZERO\";\nSET FOREIGN_KEY_CHECKS = 0;\n\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite

		$tables       = $wpdb->get_col( 'SHOW TABLES' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$table_count  = 0;
		$total_rows   = 0;
		$chunk_size   = 250;

		if ( is_array( $tables ) ) {
			foreach ( $tables as $table ) {
				$table_esc = str_replace( '`', '``', (string) $table );
				$create    = $wpdb->get_row( "SHOW CREATE TABLE `{$table_esc}`", ARRAY_N ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				if ( empty( $create[1] ) ) {
					continue;
				}

				++$table_count;
				fwrite( $fh, "-- Table: `{$table_esc}`\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
				fwrite( $fh, "DROP TABLE IF EXISTS `{$table_esc}`;\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
				fwrite( $fh, $create[1] . ";\n\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite

				$offset = 0;
				while ( true ) {
					$rows = $wpdb->get_results(
						$wpdb->prepare( "SELECT * FROM `{$table_esc}` LIMIT %d OFFSET %d", $chunk_size, $offset ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
						ARRAY_A
					);

					if ( empty( $rows ) ) {
						break;
					}

					$cols     = array_keys( $rows[0] );
					$col_list = '`' . implode( '`, `', array_map( static function ( $c ) { return str_replace( '`', '``', $c ); }, $cols ) ) . '`';

					$values_batch = array();
					foreach ( $rows as $row ) {
						$vals = array();
						foreach ( $row as $val ) {
							if ( null === $val ) {
								$vals[] = 'NULL';
							} else {
								$vals[] = "'" . esc_sql( (string) $val ) . "'";
							}
						}
						$values_batch[] = '(' . implode( ', ', $vals ) . ')';
						++$total_rows;
					}

					fwrite( $fh, "INSERT INTO `{$table_esc}` ({$col_list}) VALUES\n" . implode( ",\n", $values_batch ) . ";\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite

					if ( count( $rows ) < $chunk_size ) {
						break;
					}
					$offset += $chunk_size;
				}
				fwrite( $fh, "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			}
		}

		fwrite( $fh, "SET FOREIGN_KEY_CHECKS = 1;\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		return array(
			'tables' => $table_count,
			'rows'   => $total_rows,
		);
	}
}
