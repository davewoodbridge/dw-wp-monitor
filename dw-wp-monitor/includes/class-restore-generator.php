<?php
/**
 * Generates a self-contained, single-file dw-restore.php catastrophic-failure
 * disaster recovery script embedded with 2-hour pre-signed GET URLs, SHA-256
 * checksums, one-time PIN, hard 2-hour auto-expiry, chunked AJAX restore,
 * and serialization-safe URL search-and-replace.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DW_WPM_Restore_Generator {

	const LIFETIME_SECONDS = 7200; // 2 hours.

	/**
	 * Build the standalone dw-restore.php script for a specific off-site snapshot.
	 *
	 * @param object $site        Site row.
	 * @param string $snapshot_id Snapshot ID.
	 * @return array|WP_Error { code: string, filename: string, pin: string, expires_at: int }
	 */
	public static function generate( $site, $snapshot_id ) {
		$manifest = DW_WPM_Offsite_Backup::get_manifest( $site, $snapshot_id );
		if ( is_wp_error( $manifest ) ) {
			return $manifest;
		}

		try {
			$pin = strtoupper( bin2hex( random_bytes( 4 ) ) ); // 8-char hex PIN.
		} catch ( Exception $e ) {
			$pin = strtoupper( wp_generate_password( 8, false, false ) );
		}

		$expires_at   = time() + self::LIFETIME_SECONDS;
		$signed_parts = array();

		foreach ( $manifest['parts'] as $part ) {
			$get_url = DW_WPM_S3_Client::presign_url( 'GET', $part['key'], self::LIFETIME_SECONDS );
			if ( is_wp_error( $get_url ) ) {
				return $get_url;
			}
			$signed_parts[] = array(
				'type'     => (string) $part['type'],
				'filename' => (string) $part['filename'],
				'size'     => (int) $part['size'],
				'sha256'   => (string) $part['sha256'],
				'url'      => $get_url,
			);
		}

		$config = array(
			'site_name'    => (string) $manifest['site_name'],
			'site_url'     => untrailingslashit( (string) $manifest['site_url'] ),
			'snapshot_id'  => (string) $manifest['snapshot_id'],
			'wp_version'   => (string) $manifest['wp_version'],
			'table_prefix' => ! empty( $manifest['table_prefix'] ) ? (string) $manifest['table_prefix'] : 'wp_',
			'expires_at'   => $expires_at,
			'pin_hash'     => hash( 'sha256', $pin ),
			'parts'        => $signed_parts,
		);

		$config_json = wp_json_encode( $config, JSON_UNESCAPED_SLASHES );
		$template    = self::get_script_template();
		$code        = str_replace( '__DW_RESTORE_CONFIG_JSON__', var_export( $config_json, true ), $template );

		$slug     = sanitize_title( (string) $site->name );
		$filename = sprintf( 'dw-restore-%s-%s.php', $slug ? $slug : 'site', $manifest['snapshot_id'] );

		DW_WPM_DB::log_activity(
			$site->id,
			'restore_script_generated',
			'info',
			sprintf( 'Generated dw-restore.php for snapshot %s (expires %s UTC).', $manifest['snapshot_id'], gmdate( 'H:i', $expires_at ) )
		);

		return array(
			'code'       => $code,
			'filename'   => $filename,
			'pin'        => $pin,
			'expires_at' => $expires_at,
		);
	}

	/**
	 * Standalone PHP template for dw-restore.php (zero WordPress dependencies).
	 *
	 * @return string
	 */
	private static function get_script_template() {
		return <<<'PHPEOF'
<?php
/**
 * DW WP Monitor — Single-File Catastrophic Failure Restore Tool
 *
 * Security:
 *  - Hard 2-hour expiration (refuses execution & self-deletes after expiry)
 *  - Constant-time one-time PIN check
 *  - Read-only 2-hour pre-signed S3/R2/B2 GET URLs + SHA-256 verification
 *  - Chunked AJAX execution (no PHP timeouts) + serialization-safe URL replace
 *  - Automatically self-deletes upon completion
 */

@ini_set('display_errors', '0');
@set_time_limit(180);
header('X-Robots-Tag: noindex, nofollow', true);

$DW_CFG = json_decode(__DW_RESTORE_CONFIG_JSON__, true);
if (!is_array($DW_CFG) || empty($DW_CFG['expires_at'])) {
    http_response_code(500);
    exit('Invalid restore bundle.');
}

// Hard auto-expiry guardrail.
if (time() > (int) $DW_CFG['expires_at']) {
    @unlink(__FILE__);
    http_response_code(410);
    echo '<!doctype html><html><body style="font-family:sans-serif;padding:40px;background:#F8F7F4;color:#1C1F1D;"><h2>Restore Script Expired</h2><p>This dw-restore.php script has passed its 2-hour security window and has been disabled. Generate a fresh restore script from DW WP Monitor.</p></body></html>';
    exit;
}

define('DW_WEBROOT', __DIR__);
define('DW_TMP_DIR', __DIR__ . '/.dw-restore-tmp');

// Helper: JSON response.
function dw_json($ok, $data = array()) {
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(array_merge(array('ok' => (bool) $ok), $data));
    exit;
}

// Helper: Stream download URL to local file using cURL.
function dw_download_file($url, $dest) {
    if (!is_dir(DW_TMP_DIR)) {
        @mkdir(DW_TMP_DIR, 0755, true);
    }
    $fh = @fopen($dest, 'wb');
    if (!$fh) {
        return 'Cannot open temp file for writing: ' . basename($dest);
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, array(
        CURLOPT_FILE           => $fh,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT        => 240,
        CURLOPT_CONNECTTIMEOUT => 20,
        CURLOPT_USERAGENT      => 'DW-WP-Restore/1.5',
    ));
    curl_exec($ch);
    $err  = curl_error($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    fclose($fh);
    if ($err !== '') {
        @unlink($dest);
        return 'Download error: ' . $err;
    }
    if ($code < 200 || $code >= 300) {
        @unlink($dest);
        return 'Download returned HTTP ' . $code;
    }
    return true;
}

// Helper: Connect mysqli.
function dw_db_connect($host, $user, $pass, $name) {
    $port   = null;
    $socket = null;
    if (strpos($host, ':') !== false) {
        list($h, $p) = explode(':', $host, 2);
        $host = $h;
        if (ctype_digit($p)) {
            $port = (int) $p;
        } else {
            $socket = $p;
        }
    }
    $db = @new mysqli($host, $user, $pass, $name, $port, $socket);
    if ($db->connect_errno) {
        return 'Database connection failed: ' . $db->connect_error;
    }
    $db->set_charset('utf8mb4');
    return $db;
}

// Helper: Serialization-safe recursive string replacement.
function dw_recursive_replace($search, $replace, $data) {
    if (is_string($data)) {
        // Check if string itself is serialized PHP.
        $trimmed = trim($data);
        if (preg_match('/^(a|O|s|C):\d+:/', $trimmed)) {
            $unser = @unserialize($data);
            if ($unser !== false || $data === 'b:0;') {
                $replaced = dw_recursive_replace($search, $replace, $unser);
                return serialize($replaced);
            }
        }
        $out = str_replace($search, $replace, $data);
        // Also replace JSON-escaped URLs (e.g. Elementor / Gutenberg JSON blocks).
        $s_json = str_replace('/', '\\/', $search);
        $r_json = str_replace('/', '\\/', $replace);
        if ($s_json !== $search) {
            $out = str_replace($s_json, $r_json, $out);
        }
        return $out;
    }
    if (is_array($data)) {
        $new = array();
        foreach ($data as $k => $v) {
            $nk = is_string($k) ? str_replace($search, $replace, $k) : $k;
            $new[$nk] = dw_recursive_replace($search, $replace, $v);
        }
        return $new;
    }
    if (is_object($data)) {
        foreach ($data as $k => $v) {
            $data->$k = dw_recursive_replace($search, $replace, $v);
        }
        return $data;
    }
    return $data;
}

// Helper: Recursive copy (used for fresh WP Core extraction).
function dw_copy_dir($src, $dst, $skip_wp_content = true) {
    if (!is_dir($dst)) {
        @mkdir($dst, 0755, true);
    }
    $items = scandir($src);
    if (!is_array($items)) return;
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') continue;
        if ($skip_wp_content && $item === 'wp-content') continue;
        $s = $src . '/' . $item;
        $d = $dst . '/' . $item;
        if (is_dir($s)) {
            dw_copy_dir($s, $d, false);
        } else {
            @copy($s, $d);
        }
    }
}

function dw_rrmdir($dir) {
    if (!is_dir($dir)) return;
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $f) {
        if ($f->isDir()) @rmdir($f->getRealPath());
        else @unlink($f->getRealPath());
    }
    @rmdir($dir);
}

// Handle AJAX step requests.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['step'])) {
    $pin = strtoupper(trim((string) ($_POST['pin'] ?? '')));
    if (!hash_equals($DW_CFG['pin_hash'], hash('sha256', $pin))) {
        dw_json(false, array('error' => 'Invalid restore PIN.'));
    }

    $step    = (string) $_POST['step'];
    $db_host = trim((string) ($_POST['db_host'] ?? 'localhost'));
    $db_name = trim((string) ($_POST['db_name'] ?? ''));
    $db_user = trim((string) ($_POST['db_user'] ?? ''));
    $db_pass = (string) ($_POST['db_pass'] ?? '');
    $new_url = rtrim(trim((string) ($_POST['new_url'] ?? '')), '/');

    if ($step === 'verify_db') {
        if (!class_exists('ZipArchive')) dw_json(false, array('error' => 'PHP ZipArchive extension is required.'));
        if (!function_exists('curl_init')) dw_json(false, array('error' => 'PHP cURL extension is required.'));
        if (!function_exists('gzopen')) dw_json(false, array('error' => 'PHP zlib (gzopen) extension is required.'));
        $db = dw_db_connect($db_host, $db_user, $db_pass, $db_name);
        if (is_string($db)) dw_json(false, array('error' => $db));
        $db->close();
        dw_json(true, array('message' => 'Database connection & PHP extensions verified.'));
    }

    if ($step === 'wp_core') {
        $ver = preg_replace('/[^0-9.]/', '', (string) $DW_CFG['wp_version']);
        $url = $ver ? "https://wordpress.org/wordpress-{$ver}.zip" : 'https://wordpress.org/latest.zip';
        $zip_file = DW_TMP_DIR . '/wp-core.zip';
        $dl = dw_download_file($url, $zip_file);
        if ($dl !== true) {
            // Fallback to latest.zip if exact version zip is unavailable.
            $dl = dw_download_file('https://wordpress.org/latest.zip', $zip_file);
            if ($dl !== true) dw_json(false, array('error' => 'WordPress Core download failed: ' . $dl));
        }
        $extract_dir = DW_TMP_DIR . '/wp-core-ext';
        $zip = new ZipArchive();
        if ($zip->open($zip_file) !== true) dw_json(false, array('error' => 'Could not open WordPress Core zip.'));
        $zip->extractTo($extract_dir);
        $zip->close();
        @unlink($zip_file);

        $wp_src = is_dir($extract_dir . '/wordpress') ? ($extract_dir . '/wordpress') : $extract_dir;
        dw_copy_dir($wp_src, DW_WEBROOT, true);
        dw_rrmdir($extract_dir);
        dw_json(true, array('message' => 'Installed clean WordPress Core files (' . ($ver ? 'v' . $ver : 'latest') . ').'));
    }

    if ($step === 'extract_part') {
        $idx = (int) ($_POST['part_index'] ?? -1);
        if (!isset($DW_CFG['parts'][$idx])) dw_json(false, array('error' => 'Invalid part index.'));
        $part = $DW_CFG['parts'][$idx];
        $tmp  = DW_TMP_DIR . '/' . basename($part['filename']);

        $dl = dw_download_file($part['url'], $tmp);
        if ($dl !== true) dw_json(false, array('error' => $part['filename'] . ': ' . $dl));

        if (!empty($part['sha256'])) {
            $actual = hash_file('sha256', $tmp);
            if (!hash_equals(strtolower($part['sha256']), strtolower($actual))) {
                @unlink($tmp);
                dw_json(false, array('error' => 'SHA-256 checksum mismatch for ' . $part['filename']));
            }
        }

        if ($part['type'] === 'db') {
            // Keep database.sql.gz in temp dir for chunked SQL import step.
            dw_json(true, array('message' => 'Downloaded & verified ' . $part['filename'] . ' (SHA-256 OK).'));
        }

        $zip = new ZipArchive();
        if ($zip->open($tmp) !== true) {
            @unlink($tmp);
            dw_json(false, array('error' => 'Could not open ' . $part['filename']));
        }

        if ($part['type'] === 'config') {
            // Extract config files to temp first; apply .htaccess now and save wp-config.php as base template.
            $cfg_tmp = DW_TMP_DIR . '/cfg';
            $zip->extractTo($cfg_tmp);
            $zip->close();
            if (file_exists($cfg_tmp . '/.htaccess')) {
                @copy($cfg_tmp . '/.htaccess', DW_WEBROOT . '/.htaccess');
            }
            if (file_exists($cfg_tmp . '/wp-config.php')) {
                @copy($cfg_tmp . '/wp-config.php', DW_TMP_DIR . '/wp-config-orig.php');
            }
        } else {
            $zip->extractTo(DW_WEBROOT);
            $zip->close();
        }
        @unlink($tmp);
        dw_json(true, array('message' => 'Verified & extracted ' . $part['filename'] . ' (SHA-256 OK).'));
    }

    if ($step === 'db_import') {
        $gz_file = DW_TMP_DIR . '/database.sql.gz';
        if (!file_exists($gz_file)) dw_json(false, array('error' => 'database.sql.gz not found in staging directory.'));

        $db = dw_db_connect($db_host, $db_user, $db_pass, $db_name);
        if (is_string($db)) dw_json(false, array('error' => $db));

        $offset  = (int) ($_POST['offset'] ?? 0);
        $gz      = @gzopen($gz_file, 'rb');
        if (!$gz) dw_json(false, array('error' => 'Cannot open database.sql.gz.'));
        if ($offset > 0) {
            gzseek($gz, $offset);
        }

        $db->query('SET FOREIGN_KEY_CHECKS = 0');
        $db->query('SET UNIQUE_CHECKS = 0');

        $start   = microtime(true);
        $buffer  = '';
        $queries = 0;

        while (!gzeof($gz)) {
            $line = gzgets($gz);
            if ($line === false) break;
            $trim = trim($line);
            if ($buffer === '' && ($trim === '' || strpos($trim, '--') === 0 || strpos($trim, '#') === 0)) {
                continue;
            }
            $buffer .= $line;
            if (substr(rtrim($line), -1) === ';') {
                if (!$db->query($buffer)) {
                    $err = $db->error;
                    gzclose($gz);
                    $db->close();
                    dw_json(false, array('error' => 'SQL error: ' . $err));
                }
                $buffer = '';
                ++$queries;
                // Time-box to ~5 seconds per AJAX call to avoid web server timeouts.
                if ((microtime(true) - $start) >= 5.0) {
                    break;
                }
            }
        }

        $done       = gzeof($gz);
        $new_offset = (int) gztell($gz);
        gzclose($gz);
        $db->query('SET UNIQUE_CHECKS = 1');
        $db->query('SET FOREIGN_KEY_CHECKS = 1');
        $db->close();

        if ($done) {
            @unlink($gz_file);
        }
        dw_json(true, array(
            'done'    => $done,
            'offset'  => $new_offset,
            'queries' => $queries,
            'message' => $done ? "Database import complete ({$queries} final statements)." : "Imported {$queries} statements (continuing...)",
        ));
    }

    if ($step === 'search_replace') {
        $old_url = rtrim((string) $DW_CFG['site_url'], '/');
        if ($new_url === '' || $new_url === $old_url) {
            dw_json(true, array('message' => 'URL unchanged — skipped search-and-replace.'));
        }

        $db = dw_db_connect($db_host, $db_user, $db_pass, $db_name);
        if (is_string($db)) dw_json(false, array('error' => $db));

        $updated_rows = 0;
        $tables_res   = $db->query('SHOW FULL TABLES WHERE Table_type = "BASE TABLE"');
        while ($tables_res && ($trow = $tables_res->fetch_array(MYSQLI_NUM))) {
            $table = $trow[0];
            $t_esc = str_replace('`', '``', $table);
            $cols_res = $db->query("SHOW COLUMNS FROM `{$t_esc}`");
            $pk = null;
            $text_cols = array();
            while ($cols_res && ($col = $cols_res->fetch_assoc())) {
                if ($col['Key'] === 'PRI' && $pk === null) $pk = $col['Field'];
                if (preg_match('/(char|text|blob)/i', $col['Type'])) $text_cols[] = $col['Field'];
            }
            if (!$pk || empty($text_cols)) continue;

            $pk_esc = str_replace('`', '``', $pk);
            $sel_cols = array_merge(array($pk), $text_cols);
            $sel_sql  = '`' . implode('`, `', array_map(function($c){ return str_replace('`','``',$c); }, $sel_cols)) . '`';

            $like_old = $db->real_escape_string('%' . $old_url . '%');
            $like_esc = $db->real_escape_string('%' . str_replace('/', '\\/', $old_url) . '%');
            $where_parts = array();
            foreach ($text_cols as $tc) {
                $tc_esc = str_replace('`', '``', $tc);
                $where_parts[] = "`{$tc_esc}` LIKE '{$like_old}' OR `{$tc_esc}` LIKE '{$like_esc}'";
            }

            $rows_res = $db->query("SELECT {$sel_sql} FROM `{$t_esc}` WHERE " . implode(' OR ', $where_parts));
            while ($rows_res && ($row = $rows_res->fetch_assoc())) {
                $sets = array();
                foreach ($text_cols as $tc) {
                    if ($row[$tc] === null || $row[$tc] === '') continue;
                    $new_val = dw_recursive_replace($old_url, $new_url, $row[$tc]);
                    if ($new_val !== $row[$tc]) {
                        $tc_esc = str_replace('`', '``', $tc);
                        $sets[] = "`{$tc_esc}` = '" . $db->real_escape_string($new_val) . "'";
                    }
                }
                if (!empty($sets)) {
                    $pk_val = $db->real_escape_string((string) $row[$pk]);
                    $db->query("UPDATE `{$t_esc}` SET " . implode(', ', $sets) . " WHERE `{$pk_esc}` = '{$pk_val}' LIMIT 1");
                    ++$updated_rows;
                }
            }
        }
        $db->close();
        dw_json(true, array('message' => "Serialization-safe URL replace complete ({$updated_rows} rows updated: {$old_url} -> {$new_url})."));
    }

    if ($step === 'finalize') {
        $cfg_src = file_exists(DW_TMP_DIR . '/wp-config-orig.php')
            ? (string) file_get_contents(DW_TMP_DIR . '/wp-config-orig.php')
            : (file_exists(DW_WEBROOT . '/wp-config-sample.php') ? (string) file_get_contents(DW_WEBROOT . '/wp-config-sample.php') : '');

        if ($cfg_src !== '') {
            $replacements = array(
                'DB_NAME'     => $db_name,
                'DB_USER'     => $db_user,
                'DB_PASSWORD' => $db_pass,
                'DB_HOST'     => $db_host,
            );
            foreach ($replacements as $const => $val) {
                $escaped = str_replace(array('\\', "'"), array('\\\\', "\\'"), $val);
                $cfg_src = preg_replace(
                    "/define\s*\(\s*['\"]" . preg_quote($const, '/') . "['\"]\s*,\s*['\"][^'\"]*['\"]\s*\)\s*;/",
                    "define( '{$const}', '{$escaped}' );",
                    $cfg_src
                );
            }
            $prefix_esc = str_replace(array('\\', "'"), array('\\\\', "\\'"), (string) $DW_CFG['table_prefix']);
            $cfg_src = preg_replace(
                '/\$table_prefix\s*=\s*[\'"][^\'"]*[\'"]\s*;/',
                "\$table_prefix = '{$prefix_esc}';",
                $cfg_src
            );
            @file_put_contents(DW_WEBROOT . '/wp-config.php', $cfg_src);
        }

        dw_rrmdir(DW_TMP_DIR);
        $self_deleted = @unlink(__FILE__);
        dw_json(true, array(
            'self_deleted' => $self_deleted,
            'message'      => $self_deleted
                ? 'wp-config.php updated and dw-restore.php self-deleted cleanly. Your site is restored!'
                : 'Restore complete! Please manually delete ' . basename(__FILE__) . ' via SFTP.',
        ));
    }

    dw_json(false, array('error' => 'Unknown step.'));
}

// Pre-fill DB credentials if wp-config.php already exists in target webroot.
$prefill = array('host' => 'localhost', 'name' => '', 'user' => '', 'pass' => '');
if (file_exists(DW_WEBROOT . '/wp-config.php')) {
    $raw_cfg = (string) @file_get_contents(DW_WEBROOT . '/wp-config.php');
    foreach (array('DB_HOST' => 'host', 'DB_NAME' => 'name', 'DB_USER' => 'user', 'DB_PASSWORD' => 'pass') as $c => $k) {
        if (preg_match("/define\s*\(\s*['\"]" . $c . "['\"]\s*,\s*['\"]([^'\"]*)['\"]\s*\)/", $raw_cfg, $m)) {
            $prefill[$k] = $m[1];
        }
    }
}
$mins_left = max(1, (int) ceil(((int) $DW_CFG['expires_at'] - time()) / 60));
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>DW WP Monitor — Disaster Recovery Restore</title>
<style>
body{margin:0;background:#F8F7F4;color:#1C1F1D;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;line-height:1.5;}
.top{height:6px;background:#2F4F3E;}
.wrap{max-width:720px;margin:32px auto;padding:0 16px;}
.card{background:#fff;border:1px solid #E2E0D8;border-radius:10px;padding:24px;box-shadow:0 2px 8px rgba(28,31,29,.05);}
h1{margin:0 0 4px;font-size:20px;color:#1C1F1D;}
.meta{color:#4A524D;font-size:13px;margin:0 0 20px;}
.pill{display:inline-block;padding:2px 9px;border-radius:999px;font-size:11px;font-weight:700;background:#EBF4EE;color:#1D452D;}
.grid{display:grid;grid-template-columns:1fr 1fr;gap:12px;}
label{display:block;font-size:12px;font-weight:600;color:#4A524D;margin-bottom:4px;}
input{width:100%;box-sizing:border-box;padding:9px 10px;border:1px solid #CCC9BE;border-radius:6px;font-size:14px;}
.full{grid-column:1 / -1;}
.btn{margin-top:18px;background:#2F4F3E;color:#fff;border:0;padding:11px 20px;border-radius:6px;font-size:14px;font-weight:600;cursor:pointer;}
.btn:disabled{opacity:.6;cursor:not-allowed;}
.progress{margin-top:18px;height:10px;background:#E2E0D8;border-radius:999px;overflow:hidden;display:none;}
.bar{height:100%;width:0;background:#2F4F3E;transition:width .25s ease;}
.log{margin-top:14px;background:#1C1F1D;color:#E2E0D8;padding:14px;border-radius:8px;font-family:ui-monospace,monospace;font-size:12px;max-height:280px;overflow:auto;display:none;}
.log .ok{color:#86EFAC;}
.log .err{color:#FCA5A5;}
</style>
</head>
<body>
<div class="top"></div>
<div class="wrap">
  <div class="card">
    <h1>DW WP Monitor — Site Restore</h1>
    <p class="meta">
      <strong><?php echo htmlspecialchars($DW_CFG['site_name'], ENT_QUOTES, 'UTF-8'); ?></strong>
      &middot; Snapshot <code><?php echo htmlspecialchars($DW_CFG['snapshot_id'], ENT_QUOTES, 'UTF-8'); ?></code>
      &middot; WP <?php echo htmlspecialchars($DW_CFG['wp_version'], ENT_QUOTES, 'UTF-8'); ?>
      &middot; <span class="pill">Expires in <?php echo (int) $mins_left; ?> min</span>
    </p>
    <form id="restore-form">
      <div class="grid">
        <div class="full">
          <label for="pin">One-Time Restore PIN (shown in DW WP Monitor)</label>
          <input id="pin" name="pin" required autocomplete="off" placeholder="e.g. A1B2C3D4">
        </div>
        <div>
          <label for="db_host">Database Host</label>
          <input id="db_host" name="db_host" required value="<?php echo htmlspecialchars($prefill['host'], ENT_QUOTES, 'UTF-8'); ?>">
        </div>
        <div>
          <label for="db_name">Database Name</label>
          <input id="db_name" name="db_name" required value="<?php echo htmlspecialchars($prefill['name'], ENT_QUOTES, 'UTF-8'); ?>">
        </div>
        <div>
          <label for="db_user">Database User</label>
          <input id="db_user" name="db_user" required value="<?php echo htmlspecialchars($prefill['user'], ENT_QUOTES, 'UTF-8'); ?>">
        </div>
        <div>
          <label for="db_pass">Database Password</label>
          <input id="db_pass" name="db_pass" type="password" value="<?php echo htmlspecialchars($prefill['pass'], ENT_QUOTES, 'UTF-8'); ?>">
        </div>
        <div class="full">
          <label for="new_url">Target Site URL (leave as-is for same domain, or enter new staging URL for serialization-safe Search &amp; Replace)</label>
          <input id="new_url" name="new_url" value="<?php echo htmlspecialchars($DW_CFG['site_url'], ENT_QUOTES, 'UTF-8'); ?>">
        </div>
      </div>
      <button type="submit" class="btn" id="start-btn">Start Full Restore</button>
    </form>
    <div class="progress" id="progress"><div class="bar" id="bar"></div></div>
    <div class="log" id="log"></div>
  </div>
</div>
<script>
(function(){
  var parts = <?php echo json_encode(array_map(function($p, $i){ return array('index' => $i, 'filename' => $p['filename'], 'type' => $p['type']); }, $DW_CFG['parts'], array_keys($DW_CFG['parts']))); ?>;
  var form = document.getElementById('restore-form');
  var btn  = document.getElementById('start-btn');
  var prog = document.getElementById('progress');
  var bar  = document.getElementById('bar');
  var log  = document.getElementById('log');

  function addLog(msg, cls) {
    log.style.display = 'block';
    var d = document.createElement('div');
    if (cls) d.className = cls;
    d.textContent = msg;
    log.appendChild(d);
    log.scrollTop = log.scrollHeight;
  }

  function postStep(extra) {
    var fd = new FormData(form);
    Object.keys(extra).forEach(function(k){ fd.append(k, extra[k]); });
    return fetch(window.location.href, { method: 'POST', body: fd }).then(function(r){ return r.json(); });
  }

  form.addEventListener('submit', function(e){
    e.preventDefault();
    if (!confirm('This will overwrite WordPress files and database tables in this target environment. Continue?')) return;
    btn.disabled = true;
    prog.style.display = 'block';
    log.innerHTML = '';

    var totalSteps = 5 + parts.length;
    var doneSteps  = 0;
    function tick() {
      doneSteps++;
      bar.style.width = Math.min(100, Math.round((doneSteps / totalSteps) * 100)) + '%';
    }

    async function run() {
      try {
        addLog('1. Verifying PIN, PHP extensions, and database connection...');
        var r = await postStep({ step: 'verify_db' });
        if (!r.ok) throw new Error(r.error);
        addLog('   ' + r.message, 'ok'); tick();

        addLog('2. Downloading & installing clean WordPress Core...');
        r = await postStep({ step: 'wp_core' });
        if (!r.ok) throw new Error(r.error);
        addLog('   ' + r.message, 'ok'); tick();

        for (var i = 0; i < parts.length; i++) {
          addLog('   Downloading & verifying ' + parts[i].filename + '...');
          r = await postStep({ step: 'extract_part', part_index: parts[i].index });
          if (!r.ok) throw new Error(r.error);
          addLog('   ' + r.message, 'ok'); tick();
        }

        addLog('3. Importing database.sql.gz in time-boxed chunks...');
        var offset = 0;
        while (true) {
          r = await postStep({ step: 'db_import', offset: offset });
          if (!r.ok) throw new Error(r.error);
          addLog('   ' + r.message, 'ok');
          if (r.done) break;
          offset = r.offset;
        }
        tick();

        addLog('4. Checking URL search-and-replace...');
        r = await postStep({ step: 'search_replace' });
        if (!r.ok) throw new Error(r.error);
        addLog('   ' + r.message, 'ok'); tick();

        addLog('5. Writing wp-config.php and self-deleting restore script...');
        r = await postStep({ step: 'finalize' });
        if (!r.ok) throw new Error(r.error);
        addLog('   ' + r.message, 'ok'); tick();
        bar.style.width = '100%';
        btn.textContent = 'Restore Complete!';
      } catch (err) {
        addLog('ERROR: ' + (err && err.message ? err.message : 'Restore failed.'), 'err');
        btn.disabled = false;
      }
    }
    run();
  });
})();
</script>
</body>
</html>
PHPEOF;
	}
}
