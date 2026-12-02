<?php
/**
 * Silent WP_Upgrader_Skin that captures feedback messages instead of printing HTML.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_Upgrader_Skin' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
}

class DW_WPM_Agent_Upgrader_Skin extends WP_Upgrader_Skin {

	/**
	 * Collected status messages.
	 *
	 * @var array
	 */
	public $messages = array();

	/**
	 * Collected error messages.
	 *
	 * @var array
	 */
	public $errors = array();

	/**
	 * Suppress header output.
	 */
	public function header() {}

	/**
	 * Suppress footer output.
	 */
	public function footer() {}

	/**
	 * Capture error messages.
	 *
	 * @param string|WP_Error $errors Error object or string.
	 */
	public function error( $errors ) {
		if ( is_wp_error( $errors ) ) {
			foreach ( $errors->get_error_messages() as $msg ) {
				$this->errors[] = wp_strip_all_tags( $msg );
			}
		} elseif ( is_string( $errors ) && '' !== $errors ) {
			$this->errors[] = wp_strip_all_tags( $errors );
		}
	}

	/**
	 * Capture feedback messages.
	 *
	 * @param string $feedback Feedback string or key.
	 * @param mixed  ...$args  Optional format arguments.
	 */
	public function feedback( $feedback, ...$args ) {
		if ( isset( $this->upgrader->strings[ $feedback ] ) ) {
			$feedback = $this->upgrader->strings[ $feedback ];
		}

		if ( strpos( $feedback, '%' ) !== false && ! empty( $args ) ) {
			$args     = array_map( 'strip_tags', $args );
			$args     = array_map( 'esc_html', $args );
			$feedback = vsprintf( $feedback, $args );
		}

		if ( ! empty( $feedback ) ) {
			$this->messages[] = wp_strip_all_tags( $feedback );
		}
	}
}
