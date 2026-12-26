<?php
/**
 * Plugin Name: AlmostOut E2E sandbox helpers
 * Description: Loaded only by the e2e sandbox server (WPMU_PLUGIN_DIR is set in prepend.php). Captures every email to a file instead of sending it, and stops background jobs from running on their own.
 *
 * @package AlmostOut\Tests
 */

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'ALMOSTOUT_E2E_SANDBOX' ) ) {
	return; // Never active outside the sandbox.
}

/**
 * Capture mail: write each message as JSON, send nothing.
 */
add_filter(
	'pre_wp_mail',
	static function ( $short_circuit, $atts ) {
		$dir = ALMOSTOUT_E2E_ARTIFACTS . '/mail';
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		$to      = is_array( $atts['to'] ) ? $atts['to'] : explode( ',', (string) $atts['to'] );
		$headers = is_array( $atts['headers'] ) ? $atts['headers'] : explode( "\n", str_replace( "\r\n", "\n", (string) $atts['headers'] ) );
		$record  = array(
			'to'      => array_map( 'trim', $to ),
			'subject' => (string) $atts['subject'],
			'message' => (string) $atts['message'],
			'headers' => array_values( array_filter( array_map( 'trim', $headers ) ) ),
			'time'    => microtime( true ),
		);
		$name = sprintf( '%s/%.6f-%s.json', $dir, $record['time'], wp_generate_password( 6, false ) );
		file_put_contents( $name, wp_json_encode( $record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		return true;
	},
	10,
	2
);

// Background jobs run only when a test runs them (WP-CLI), so every step is deterministic.
add_filter( 'action_scheduler_allow_async_request_runner', '__return_false' );

// Every response says which database served it; the browser tests refuse any page without it.
$almostout_e2e_header = static function () {
	if ( ! headers_sent() ) {
		header( 'X-AlmostOut-Sandbox: ' . DB_NAME );
	}
};
add_action( 'send_headers', $almostout_e2e_header );
add_action( 'admin_init', $almostout_e2e_header );
add_action( 'login_init', $almostout_e2e_header );
add_action( 'rest_api_init', $almostout_e2e_header );
