<?php
/**
 * Admin settings page for DW WP Monitor Agent.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DW_WPM_Agent_Admin {

	/**
	 * Hook into WP Admin.
	 */
	public function init() {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_post_dw_wpm_agent_save_settings', array( $this, 'handle_save_settings' ) );
		add_action( 'admin_post_dw_wpm_agent_regenerate_key', array( $this, 'handle_regenerate_key' ) );
	}

	/**
	 * Register Settings -> DW Monitor Agent page (administrators only).
	 */
	public function register_menu() {
		add_options_page(
			__( 'DW Monitor Agent', 'dw-wp-monitor-agent' ),
			__( 'DW Monitor Agent', 'dw-wp-monitor-agent' ),
			'manage_options',
			'dw-wpm-agent',
			array( $this, 'render_page' )
		);
	}

	/**
	 * Save optional settings (Allowed Hub IPs).
	 */
	public function handle_save_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'dw-wp-monitor-agent' ) );
		}
		check_admin_referer( 'dw_wpm_agent_save_settings' );

		$allowed_ips = isset( $_POST['dw_wpm_agent_allowed_ips'] )
			? sanitize_textarea_field( wp_unslash( $_POST['dw_wpm_agent_allowed_ips'] ) )
			: '';

		update_option( 'dw_wpm_agent_allowed_ips', $allowed_ips, false );

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'    => 'dw-wpm-agent',
					'updated' => '1',
				),
				admin_url( 'options-general.php' )
			)
		);
		exit;
	}

	/**
	 * Regenerate the agent secret key.
	 */
	public function handle_regenerate_key() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'dw-wp-monitor-agent' ) );
		}
		check_admin_referer( 'dw_wpm_agent_regenerate_key' );

		update_option( 'dw_wpm_agent_secret_key', DW_WPM_Agent_Auth::generate_secret_key(), false );

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'        => 'dw-wpm-agent',
					'regenerated' => '1',
				),
				admin_url( 'options-general.php' )
			)
		);
		exit;
	}

	/**
	 * Render the agent settings page.
	 */
	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'dw-wp-monitor-agent' ) );
		}

		$secret_key     = (string) get_option( 'dw_wpm_agent_secret_key', '' );
		$allowed_ips    = (string) get_option( 'dw_wpm_agent_allowed_ips', '' );
		$last_connected = (string) get_option( 'dw_wpm_agent_last_connected', '' );
		$last_ip        = (string) get_option( 'dw_wpm_agent_last_ip', '' );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'DW WP Monitor Agent', 'dw-wp-monitor-agent' ); ?></h1>
			<p><?php esc_html_e( 'Copy the Site URL and Secret Key below into your DW WP Monitor hub dashboard to connect this site.', 'dw-wp-monitor-agent' ); ?></p>

			<?php if ( isset( $_GET['updated'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Agent settings saved.', 'dw-wp-monitor-agent' ); ?></p></div>
			<?php endif; ?>
			<?php if ( isset( $_GET['regenerated'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
				<div class="notice notice-warning is-dismissible"><p><?php esc_html_e( 'Secret key regenerated. Be sure to update the key in your DW WP Monitor hub.', 'dw-wp-monitor-agent' ); ?></p></div>
			<?php endif; ?>

			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Site URL', 'dw-wp-monitor-agent' ); ?></th>
					<td>
						<code><?php echo esc_html( home_url( '/' ) ); ?></code>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Connection Secret Key', 'dw-wp-monitor-agent' ); ?></th>
					<td>
						<input type="password" id="dw-wpm-agent-key" value="<?php echo esc_attr( $secret_key ); ?>" readonly class="large-text code" style="max-width: 560px;" />
						<p style="margin-top: 8px;">
							<button type="button" class="button" onclick="var el=document.getElementById('dw-wpm-agent-key'); el.type = (el.type==='password'?'text':'password');"><?php esc_html_e( 'Show / Hide', 'dw-wp-monitor-agent' ); ?></button>
							<button type="button" class="button" onclick="var el=document.getElementById('dw-wpm-agent-key'); var t=el.type; el.type='text'; el.select(); document.execCommand('copy'); el.type=t; this.textContent='Copied!'; setTimeout(function(b){b.textContent='Copy Key';},1500,this);"><?php esc_html_e( 'Copy Key', 'dw-wp-monitor-agent' ); ?></button>
						</p>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top: 8px;" onsubmit="return confirm('Regenerating the key will disconnect this site until updated in the hub. Continue?');">
							<input type="hidden" name="action" value="dw_wpm_agent_regenerate_key" />
							<?php wp_nonce_field( 'dw_wpm_agent_regenerate_key' ); ?>
							<button type="submit" class="button button-secondary"><?php esc_html_e( 'Regenerate Secret Key', 'dw-wp-monitor-agent' ); ?></button>
						</form>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Last Hub Connection', 'dw-wp-monitor-agent' ); ?></th>
					<td>
						<?php if ( $last_connected ) : ?>
							<strong><?php echo esc_html( $last_connected . ' UTC' ); ?></strong>
							<?php if ( $last_ip ) : ?>
								<span>(IP: <code><?php echo esc_html( $last_ip ); ?></code>)</span>
							<?php endif; ?>
						<?php else : ?>
							<em><?php esc_html_e( 'Not connected yet.', 'dw-wp-monitor-agent' ); ?></em>
						<?php endif; ?>
					</td>
				</tr>
			</table>

			<hr />

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="dw_wpm_agent_save_settings" />
				<?php wp_nonce_field( 'dw_wpm_agent_save_settings' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="dw_wpm_agent_allowed_ips"><?php esc_html_e( 'Allowed Hub IP(s) (Optional)', 'dw-wp-monitor-agent' ); ?></label></th>
						<td>
							<textarea name="dw_wpm_agent_allowed_ips" id="dw_wpm_agent_allowed_ips" rows="3" class="regular-text code"><?php echo esc_textarea( $allowed_ips ); ?></textarea>
							<p class="description"><?php esc_html_e( 'Optional extra security: enter one IP per line (or comma-separated) to restrict API access to your hub server IP. Leave blank to allow any IP with a valid HMAC signature.', 'dw-wp-monitor-agent' ); ?></p>
						</td>
					</tr>
				</table>
				<?php submit_button( __( 'Save Settings', 'dw-wp-monitor-agent' ) ); ?>
			</form>
		</div>
		<?php
	}
}
