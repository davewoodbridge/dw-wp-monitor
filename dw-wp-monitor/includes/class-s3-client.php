<?php
/**
 * Zero-dependency pure-PHP S3-compatible (AWS SigV4) client.
 *
 * Works with Cloudflare R2, Backblaze B2, DigitalOcean Spaces, MinIO, and AWS S3
 * using path-style requests and pre-signed PUT/GET URLs so master keys never leave the Hub.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DW_WPM_S3_Client {

	/**
	 * Load decrypted S3 configuration from plugin settings.
	 *
	 * @return array
	 */
	public static function get_config() {
		$endpoint = trim( (string) DW_WPM_Settings::get( 'offsite_endpoint', '' ) );
		$endpoint = untrailingslashit( $endpoint );
		if ( '' !== $endpoint && 0 !== strpos( $endpoint, 'http://' ) && 0 !== strpos( $endpoint, 'https://' ) ) {
			$endpoint = 'https://' . $endpoint;
		}

		$region = trim( (string) DW_WPM_Settings::get( 'offsite_region', 'auto' ) );
		if ( '' === $region ) {
			$region = 'auto';
		}

		$secret_enc = (string) DW_WPM_Settings::get( 'offsite_secret_key', '' );
		$secret     = '' !== $secret_enc ? DW_WPM_Crypto::decrypt( $secret_enc ) : '';

		return array(
			'provider'   => (string) DW_WPM_Settings::get( 'offsite_provider', 'r2' ),
			'endpoint'   => $endpoint,
			'bucket'     => trim( (string) DW_WPM_Settings::get( 'offsite_bucket', '' ) ),
			'region'     => $region,
			'access_key' => trim( (string) DW_WPM_Settings::get( 'offsite_access_key', '' ) ),
			'secret_key' => $secret,
		);
	}

	/**
	 * Check whether off-site S3 credentials are fully configured.
	 *
	 * @return bool
	 */
	public static function is_configured() {
		$c = self::get_config();
		return ( '' !== $c['endpoint'] && '' !== $c['bucket'] && '' !== $c['access_key'] && '' !== $c['secret_key'] );
	}

	/**
	 * Encode an S3 object key preserving forward slashes.
	 *
	 * @param string $key Object key.
	 * @return string
	 */
	private static function encode_key( $key ) {
		$segments = explode( '/', ltrim( (string) $key, '/' ) );
		$encoded  = array_map( 'rawurlencode', $segments );
		return implode( '/', $encoded );
	}

	/**
	 * Derive AWS SigV4 signing key.
	 *
	 * @param string $secret_key Secret key.
	 * @param string $date_stamp YYYYMMDD.
	 * @param string $region     Region.
	 * @param string $service    Service ('s3').
	 * @return string Binary signing key.
	 */
	private static function signing_key( $secret_key, $date_stamp, $region, $service = 's3' ) {
		$k_date    = hash_hmac( 'sha256', $date_stamp, 'AWS4' . $secret_key, true );
		$k_region  = hash_hmac( 'sha256', $region, $k_date, true );
		$k_service = hash_hmac( 'sha256', $service, $k_region, true );
		return hash_hmac( 'sha256', 'aws4_request', $k_service, true );
	}

	/**
	 * Generate a short-lived SigV4 pre-signed PUT or GET URL for an object key.
	 *
	 * @param string $method  'PUT' or 'GET'.
	 * @param string $key     Object key inside bucket.
	 * @param int    $expires Lifetime in seconds (default 900 = 15 min).
	 * @return string|WP_Error
	 */
	public static function presign_url( $method, $key, $expires = 900 ) {
		if ( ! self::is_configured() ) {
			return new WP_Error( 'dw_wpm_s3_unconfigured', __( 'Off-site S3 storage is not configured in Settings.', 'dw-wp-monitor' ) );
		}

		$c      = self::get_config();
		$parsed = wp_parse_url( $c['endpoint'] );
		if ( empty( $parsed['host'] ) ) {
			return new WP_Error( 'dw_wpm_s3_bad_endpoint', __( 'Invalid S3 endpoint URL.', 'dw-wp-monitor' ) );
		}

		$method     = strtoupper( $method );
		$host       = $parsed['host'] . ( ! empty( $parsed['port'] ) ? ':' . $parsed['port'] : '' );
		$scheme     = ! empty( $parsed['scheme'] ) ? $parsed['scheme'] : 'https';
		$base_path  = ! empty( $parsed['path'] ) ? rtrim( $parsed['path'], '/' ) : '';
		$canon_uri  = $base_path . '/' . rawurlencode( $c['bucket'] ) . '/' . self::encode_key( $key );
		$amz_date   = gmdate( 'Ymd\THis\Z' );
		$date_stamp = gmdate( 'Ymd' );
		$scope      = "{$date_stamp}/{$c['region']}/s3/aws4_request";
		$expires    = max( 60, min( 86400, (int) $expires ) );

		$query_params = array(
			'X-Amz-Algorithm'     => 'AWS4-HMAC-SHA256',
			'X-Amz-Credential'    => $c['access_key'] . '/' . $scope,
			'X-Amz-Date'          => $amz_date,
			'X-Amz-Expires'       => (string) $expires,
			'X-Amz-SignedHeaders' => 'host',
		);
		ksort( $query_params );

		$qs_parts = array();
		foreach ( $query_params as $k => $v ) {
			$qs_parts[] = rawurlencode( $k ) . '=' . rawurlencode( $v );
		}
		$canon_qs = implode( '&', $qs_parts );

		$canon_headers  = "host:{$host}\n";
		$signed_headers = 'host';
		$canon_request  = "{$method}\n{$canon_uri}\n{$canon_qs}\n{$canon_headers}\n{$signed_headers}\nUNSIGNED-PAYLOAD";

		$string_to_sign = "AWS4-HMAC-SHA256\n{$amz_date}\n{$scope}\n" . hash( 'sha256', $canon_request );
		$signature      = hash_hmac( 'sha256', $string_to_sign, self::signing_key( $c['secret_key'], $date_stamp, $c['region'] ) );

		return "{$scheme}://{$host}{$canon_uri}?{$canon_qs}&X-Amz-Signature={$signature}";
	}

	/**
	 * Execute a signed SigV4 HTTP request directly from the Hub.
	 *
	 * @param string $method       HTTP method.
	 * @param string $key          Object key (empty string for bucket-level calls).
	 * @param array  $query_params Query parameters.
	 * @param string $body         Request body.
	 * @param string $content_type Optional Content-Type header.
	 * @param int    $timeout      Timeout in seconds.
	 * @return array|WP_Error { code: int, body: string }
	 */
	private static function signed_request( $method, $key = '', $query_params = array(), $body = '', $content_type = '', $timeout = 30 ) {
		if ( ! self::is_configured() ) {
			return new WP_Error( 'dw_wpm_s3_unconfigured', __( 'Off-site S3 storage is not configured in Settings.', 'dw-wp-monitor' ) );
		}

		$c      = self::get_config();
		$parsed = wp_parse_url( $c['endpoint'] );
		if ( empty( $parsed['host'] ) ) {
			return new WP_Error( 'dw_wpm_s3_bad_endpoint', __( 'Invalid S3 endpoint URL.', 'dw-wp-monitor' ) );
		}

		$method    = strtoupper( $method );
		$host      = $parsed['host'] . ( ! empty( $parsed['port'] ) ? ':' . $parsed['port'] : '' );
		$scheme    = ! empty( $parsed['scheme'] ) ? $parsed['scheme'] : 'https';
		$base_path = ! empty( $parsed['path'] ) ? rtrim( $parsed['path'], '/' ) : '';
		$canon_uri = $base_path . '/' . rawurlencode( $c['bucket'] ) . ( '' !== $key ? '/' . self::encode_key( $key ) : '' );

		ksort( $query_params );
		$qs_parts = array();
		foreach ( $query_params as $k => $v ) {
			$qs_parts[] = rawurlencode( (string) $k ) . '=' . rawurlencode( (string) $v );
		}
		$canon_qs = implode( '&', $qs_parts );

		$amz_date     = gmdate( 'Ymd\THis\Z' );
		$date_stamp   = gmdate( 'Ymd' );
		$payload_hash = hash( 'sha256', (string) $body );
		$scope        = "{$date_stamp}/{$c['region']}/s3/aws4_request";

		$headers_to_sign = array(
			'host'                 => $host,
			'x-amz-content-sha256' => $payload_hash,
			'x-amz-date'           => $amz_date,
		);
		if ( '' !== $content_type ) {
			$headers_to_sign['content-type'] = $content_type;
		}
		ksort( $headers_to_sign );

		$canon_headers  = '';
		$signed_keys    = array();
		foreach ( $headers_to_sign as $hk => $hv ) {
			$canon_headers .= $hk . ':' . trim( $hv ) . "\n";
			$signed_keys[]  = $hk;
		}
		$signed_headers = implode( ';', $signed_keys );

		$canon_request  = "{$method}\n{$canon_uri}\n{$canon_qs}\n{$canon_headers}\n{$signed_headers}\n{$payload_hash}";
		$string_to_sign = "AWS4-HMAC-SHA256\n{$amz_date}\n{$scope}\n" . hash( 'sha256', $canon_request );
		$signature      = hash_hmac( 'sha256', $string_to_sign, self::signing_key( $c['secret_key'], $date_stamp, $c['region'] ) );

		$auth_header = "AWS4-HMAC-SHA256 Credential={$c['access_key']}/{$scope}, SignedHeaders={$signed_headers}, Signature={$signature}";

		$req_headers = array(
			'Authorization'        => $auth_header,
			'x-amz-content-sha256' => $payload_hash,
			'x-amz-date'           => $amz_date,
		);
		if ( '' !== $content_type ) {
			$req_headers['Content-Type'] = $content_type;
		}

		$url = "{$scheme}://{$host}{$canon_uri}" . ( '' !== $canon_qs ? '?' . $canon_qs : '' );

		$args = array(
			'method'  => $method,
			'timeout' => $timeout,
			'headers' => $req_headers,
		);
		if ( '' !== $body || in_array( $method, array( 'PUT', 'POST' ), true ) ) {
			$args['body'] = $body;
		}

		$response = wp_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$resp = (string) wp_remote_retrieve_body( $response );

		if ( $code < 200 || $code >= 300 ) {
			$msg = sprintf( 'S3 HTTP %d', $code );
			if ( preg_match( '#<Message>(.*?)</Message>#s', $resp, $m ) ) {
				$msg .= ': ' . wp_strip_all_tags( $m[1] );
			}
			return new WP_Error( 'dw_wpm_s3_http_' . $code, $msg );
		}

		return array(
			'code' => $code,
			'body' => $resp,
		);
	}

	/**
	 * Test bucket connectivity and credentials.
	 *
	 * @return true|WP_Error
	 */
	public static function test_connection() {
		$res = self::signed_request(
			'GET',
			'',
			array(
				'list-type' => '2',
				'max-keys'  => '1',
			),
			'',
			'',
			15
		);

		return is_wp_error( $res ) ? $res : true;
	}

	/**
	 * Upload a small object (e.g. manifest.json) directly from the Hub.
	 *
	 * @param string $key          Object key.
	 * @param string $body         Raw body.
	 * @param string $content_type MIME type.
	 * @return true|WP_Error
	 */
	public static function put_object( $key, $body, $content_type = 'application/json' ) {
		$res = self::signed_request( 'PUT', $key, array(), $body, $content_type, 30 );
		return is_wp_error( $res ) ? $res : true;
	}

	/**
	 * Download a small object (e.g. manifest.json) directly to the Hub.
	 *
	 * @param string $key Object key.
	 * @return string|WP_Error
	 */
	public static function get_object( $key ) {
		$res = self::signed_request( 'GET', $key, array(), '', '', 20 );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		return $res['body'];
	}

	/**
	 * Delete a single object by key.
	 *
	 * @param string $key Object key.
	 * @return true|WP_Error
	 */
	public static function delete_object( $key ) {
		$res = self::signed_request( 'DELETE', $key, array(), '', '', 20 );
		return is_wp_error( $res ) ? $res : true;
	}

	/**
	 * List all objects under an optional key prefix using ListObjectsV2 pagination.
	 *
	 * @param string $prefix Key prefix.
	 * @return array|WP_Error List of [ 'key' => string, 'size' => int, 'last_modified' => int ].
	 */
	public static function list_objects( $prefix = '' ) {
		$objects            = array();
		$continuation_token = '';
		$pages              = 0;

		do {
			$params = array(
				'list-type' => '2',
				'max-keys'  => '1000',
			);
			if ( '' !== $prefix ) {
				$params['prefix'] = $prefix;
			}
			if ( '' !== $continuation_token ) {
				$params['continuation-token'] = $continuation_token;
			}

			$res = self::signed_request( 'GET', '', $params, '', '', 25 );
			if ( is_wp_error( $res ) ) {
				return $res;
			}

			$xml = @simplexml_load_string( $res['body'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( false === $xml ) {
				return new WP_Error( 'dw_wpm_s3_bad_xml', __( 'Invalid XML returned by S3 ListObjectsV2.', 'dw-wp-monitor' ) );
			}

			if ( isset( $xml->Contents ) ) {
				foreach ( $xml->Contents as $item ) {
					$objects[] = array(
						'key'           => (string) $item->Key,
						'size'          => (int) $item->Size,
						'last_modified' => strtotime( (string) $item->LastModified ),
					);
				}
			}

			$is_truncated       = ( isset( $xml->IsTruncated ) && 'true' === strtolower( (string) $xml->IsTruncated ) );
			$continuation_token = ( $is_truncated && isset( $xml->NextContinuationToken ) ) ? (string) $xml->NextContinuationToken : '';
			++$pages;
		} while ( '' !== $continuation_token && $pages < 50 );

		return $objects;
	}

	/**
	 * Delete all objects under a given prefix.
	 *
	 * @param string $prefix Prefix to delete.
	 * @return int|WP_Error Number of objects deleted.
	 */
	public static function delete_prefix( $prefix ) {
		$objects = self::list_objects( $prefix );
		if ( is_wp_error( $objects ) ) {
			return $objects;
		}

		$deleted = 0;
		foreach ( $objects as $obj ) {
			$res = self::delete_object( $obj['key'] );
			if ( ! is_wp_error( $res ) ) {
				++$deleted;
			}
		}
		return $deleted;
	}

	/**
	 * Calculate total storage used in the configured S3/R2/B2 bucket (cached 6 hours).
	 *
	 * @param bool $force_refresh Bypass transient cache.
	 * @return array|WP_Error
	 */
	public static function get_bucket_usage( $force_refresh = false ) {
		$cache_key = 'dw_wpm_s3_usage_cache';
		if ( ! $force_refresh ) {
			$cached = get_transient( $cache_key );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}

		$objects = self::list_objects( '' );
		if ( is_wp_error( $objects ) ) {
			return $objects;
		}

		$total_bytes = 0;
		$by_prefix   = array();

		foreach ( $objects as $obj ) {
			$sz           = (int) $obj['size'];
			$total_bytes += $sz;
			$slash        = strpos( (string) $obj['key'], '/' );
			$top          = ( false !== $slash ) ? substr( (string) $obj['key'], 0, $slash ) : '(root)';
			if ( ! isset( $by_prefix[ $top ] ) ) {
				$by_prefix[ $top ] = array(
					'prefix'  => $top,
					'bytes'   => 0,
					'objects' => 0,
				);
			}
			$by_prefix[ $top ]['bytes'] += $sz;
			++$by_prefix[ $top ]['objects'];
		}

		uasort(
			$by_prefix,
			static function ( $a, $b ) {
				return $b['bytes'] - $a['bytes'];
			}
		);

		$sites_list = array();
		foreach ( $by_prefix as $p ) {
			$sites_list[] = array(
				'prefix'     => $p['prefix'],
				'bytes'      => $p['bytes'],
				'size_human' => size_format( $p['bytes'], 2 ),
				'objects'    => $p['objects'],
			);
		}

		$limit_gb    = max( 1.0, (float) DW_WPM_Settings::get( 'offsite_limit_gb', 10.0 ) );
		$limit_bytes = (int) round( $limit_gb * 1000000000 ); // Decimal GB (matches Cloudflare R2 10 GB free tier).
		$pct         = $limit_bytes > 0 ? round( ( $total_bytes / $limit_bytes ) * 100, 1 ) : 0.0;

		$usage = array(
			'total_bytes'  => $total_bytes,
			'total_human'  => size_format( $total_bytes, 2 ),
			'total_gb'     => round( $total_bytes / 1000000000, 3 ),
			'limit_gb'     => $limit_gb,
			'percent_used' => $pct,
			'object_count' => count( $objects ),
			'by_site'      => $sites_list,
			'checked_at'   => current_time( 'mysql', true ),
		);

		set_transient( $cache_key, $usage, 6 * HOUR_IN_SECONDS );
		return $usage;
	}

	/**
	 * Clear cached bucket usage so next read fetches fresh totals.
	 */
	public static function clear_usage_cache() {
		delete_transient( 'dw_wpm_s3_usage_cache' );
	}
}
