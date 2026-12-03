<?php
/**
 * GitHub Releases auto-updater for DW WP Monitor Agent.
 *
 * Hooks into WordPress's native plugin update checker so new GitHub Releases
 * with an attached dw-wp-monitor-agent.zip asset appear automatically in WP Admin
 * AND can be updated remotely from the DW WP Monitor hub.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DW_WPM_Agent_GitHub_Updater {

	const REPO       = 'davewoodbridge/dw-wp-monitor';
	const ASSET_NAME = 'dw-wp-monitor-agent.zip';
	const CACHE_KEY  = 'dw_wpm_github_release_agent';
	const CACHE_TTL  = 21600; // 6 hours.

	/**
	 * Plugin basename (e.g. dw-wp-monitor-agent/dw-wp-monitor-agent.php).
	 *
	 * @var string
	 */
	private $basename;

	/**
	 * Plugin folder slug.
	 *
	 * @var string
	 */
	private $slug = 'dw-wp-monitor-agent';

	/**
	 * Constructor.
	 *
	 * @param string $plugin_file Main plugin file path.
	 */
	public function __construct( $plugin_file ) {
		$this->basename = plugin_basename( $plugin_file );
	}

	/**
	 * Register WordPress update hooks.
	 */
	public function init() {
		add_filter( 'pre_set_site_transient_update_plugins', array( $this, 'check_for_update' ) );
		add_filter( 'plugins_api', array( $this, 'plugin_info' ), 20, 3 );
		add_action( 'upgrader_process_complete', array( $this, 'purge_cache' ), 10, 2 );
		add_action( 'delete_site_transient_update_plugins', array( $this, 'clear_release_cache' ) );
	}

	/**
	 * Fetch latest release metadata from GitHub Releases API (cached).
	 *
	 * @param bool $force_refresh Bypass cache.
	 * @return array|false
	 */
	private function get_latest_release( $force_refresh = false ) {
		if ( ! $force_refresh ) {
			$cached = get_site_transient( self::CACHE_KEY );
			if ( is_array( $cached ) ) {
				return $cached;
			}
			if ( 'none' === $cached ) {
				return false;
			}
		}

		$url     = 'https://api.github.com/repos/' . self::REPO . '/releases/latest';
		$headers = array(
			'Accept'     => 'application/vnd.github+json',
			'User-Agent' => 'DW-WP-Monitor-Agent/' . DW_WPM_AGENT_VERSION,
		);

		if ( defined( 'DW_WPM_GITHUB_TOKEN' ) && DW_WPM_GITHUB_TOKEN ) {
			$headers['Authorization'] = 'Bearer ' . DW_WPM_GITHUB_TOKEN;
		}

		$response = wp_remote_get(
			$url,
			array(
				'timeout' => 15,
				'headers' => $headers,
			)
		);

		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			set_site_transient( self::CACHE_KEY, 'none', 1800 );
			return false;
		}

		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) || empty( $data['tag_name'] ) ) {
			set_site_transient( self::CACHE_KEY, 'none', 1800 );
			return false;
		}

		$package_url = '';
		if ( ! empty( $data['assets'] ) && is_array( $data['assets'] ) ) {
			foreach ( $data['assets'] as $asset ) {
				if ( isset( $asset['name'], $asset['browser_download_url'] ) && self::ASSET_NAME === $asset['name'] ) {
					$package_url = $asset['browser_download_url'];
					break;
				}
			}
		}

		$release = array(
			'version'      => ltrim( (string) $data['tag_name'], 'vV' ),
			'tag_name'     => (string) $data['tag_name'],
			'package_url'  => $package_url,
			'html_url'     => isset( $data['html_url'] ) ? (string) $data['html_url'] : 'https://github.com/' . self::REPO,
			'published_at' => isset( $data['published_at'] ) ? (string) $data['published_at'] : '',
			'body'         => isset( $data['body'] ) ? (string) $data['body'] : '',
		);

		set_site_transient( self::CACHE_KEY, $release, self::CACHE_TTL );
		return $release;
	}

	/**
	 * Inject update info into WordPress's update_plugins transient.
	 *
	 * @param object $transient Update transient object.
	 * @return object
	 */
	public function check_for_update( $transient ) {
		if ( ! is_object( $transient ) || empty( $transient->checked ) ) {
			return $transient;
		}

		$force   = ! empty( $_GET['force-check'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$release = $this->get_latest_release( $force );
		if ( ! $release || empty( $release['package_url'] ) ) {
			return $transient;
		}

		$update_obj = (object) array(
			'id'           => 'github.com/' . self::REPO . '/' . $this->slug,
			'slug'         => $this->slug,
			'plugin'       => $this->basename,
			'new_version'  => $release['version'],
			'url'          => $release['html_url'],
			'package'      => $release['package_url'],
			'icons'        => array(),
			'banners'      => array(),
			'tested'       => get_bloginfo( 'version' ),
			'requires_php' => '7.4',
		);

		$installed_version = ! empty( $transient->checked[ $this->basename ] )
			? (string) $transient->checked[ $this->basename ]
			: DW_WPM_AGENT_VERSION;

		if ( version_compare( $release['version'], $installed_version, '>' ) ) {
			$transient->response[ $this->basename ] = $update_obj;
			unset( $transient->no_update[ $this->basename ] );
		} else {
			$transient->no_update[ $this->basename ] = $update_obj;
			unset( $transient->response[ $this->basename ] );
		}

		return $transient;
	}

	/**
	 * Provide details for the "View version X.Y.Z details" modal in WP Admin.
	 *
	 * @param false|object|array $result Default result.
	 * @param string             $action API action.
	 * @param object             $args   Request arguments.
	 * @return false|object|array
	 */
	public function plugin_info( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || empty( $args->slug ) || $this->slug !== $args->slug ) {
			return $result;
		}

		$release = $this->get_latest_release();
		if ( ! $release ) {
			return $result;
		}

		$changelog = ! empty( $release['body'] )
			? nl2br( esc_html( $release['body'] ) )
			: esc_html__( 'See GitHub release notes for details.', 'dw-wp-monitor-agent' );

		return (object) array(
			'name'          => 'DW WP Monitor Agent',
			'slug'          => $this->slug,
			'version'       => $release['version'],
			'author'        => '<a href="https://davewoodbridge.com">Dave Woodbridge</a>',
			'homepage'      => 'https://github.com/' . self::REPO,
			'requires'      => '6.0',
			'requires_php'  => '7.4',
			'last_updated'  => $release['published_at'],
			'download_link' => $release['package_url'],
			'sections'      => array(
				'description' => esc_html__( 'Lightweight companion agent for DW WP Monitor. Exposes authenticated REST endpoints for site health telemetry and remote plugin updates.', 'dw-wp-monitor-agent' ),
				'changelog'   => $changelog,
			),
		);
	}

	/**
	 * Clear cached release info after plugin upgrade.
	 *
	 * @param WP_Upgrader $upgrader Upgrader instance.
	 * @param array       $options  Upgrade options.
	 */
	public function purge_cache( $upgrader, $options ) {
		if ( isset( $options['action'], $options['type'] ) && 'update' === $options['action'] && 'plugin' === $options['type'] ) {
			$this->clear_release_cache();
		}
	}

	/**
	 * Clear release transient when WordPress refreshes update checks.
	 */
	public function clear_release_cache() {
		delete_site_transient( self::CACHE_KEY );
	}
}
