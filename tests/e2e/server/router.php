<?php
/**
 * Router for PHP's built-in web server (sandbox only): serve real files as they are,
 * send everything else (pretty permalinks) to WordPress.
 *
 * PHP's built-in server does NOT apply auto_prepend_file to the router script, so the
 * sandbox constants are loaded here explicitly, and the request is refused if they are not
 * active (it would otherwise reach the development database).
 *
 * @package AlmostOut\Tests
 */

require_once __DIR__ . '/prepend.php';
if ( ! defined( 'ALMOSTOUT_E2E_SANDBOX' ) || ! preg_match( '/_e2e$/', DB_NAME ) ) {
	http_response_code( 500 );
	exit( 'AlmostOut e2e sandbox constants are not active.' );
}

$almostout_root = rtrim( $_SERVER['DOCUMENT_ROOT'], '/' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
$almostout_path = urldecode( (string) parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput, WordPress.WP.AlternativeFunctions.parse_url_parse_url

if ( '/' !== $almostout_path && file_exists( $almostout_root . $almostout_path ) ) {
	return false; // Static file, or a .php file (gets the prepend through auto_prepend_file).
}

$_SERVER['SCRIPT_NAME']     = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = $almostout_root . '/index.php';
require $almostout_root . '/index.php';
