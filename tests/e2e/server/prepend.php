<?php
/**
 * E2E sandbox: loaded with PHP's auto_prepend_file BEFORE wp-config.php, for the sandbox
 * web server and for sandbox WP-CLI calls only (see tests/e2e/bin/sandbox.sh).
 *
 * The constants defined here win over the same ones in wp-config.php (PHP keeps the first
 * definition), so the sandbox runs this site's WordPress files against a SEPARATE database
 * and URL. The live development database is never touched. The site's wp-config.php is
 * not modified.
 *
 * @package AlmostOut\Tests
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress core constants, on purpose.

if ( defined( 'ALMOSTOUT_E2E_SANDBOX' ) ) {
	return; // Already loaded (router.php and auto_prepend_file).
}

$almostout_e2e_db = getenv( 'ALMOSTOUT_E2E_DB' );
$almostout_e2e_db = $almostout_e2e_db ? $almostout_e2e_db : 'wordpress_almostout_e2e';

// Safety guard: only a database whose name ends in "_e2e" may be used.
if ( ! preg_match( '/^[A-Za-z0-9_]+_e2e$/', $almostout_e2e_db ) ) {
	error_log( 'AlmostOut e2e sandbox aborted: database name must end in "_e2e".' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
	exit( 1 );
}

$almostout_e2e_port = getenv( 'ALMOSTOUT_E2E_PORT' );
$almostout_e2e_port = $almostout_e2e_port ? (int) $almostout_e2e_port : 8890;
$almostout_e2e_url  = 'http://127.0.0.1:' . $almostout_e2e_port;

define( 'DB_NAME', $almostout_e2e_db );
define( 'WP_HOME', $almostout_e2e_url );
define( 'WP_SITEURL', $almostout_e2e_url );

// Sandbox-only must-use plugin (mail capture, deterministic background jobs).
define( 'WPMU_PLUGIN_DIR', __DIR__ . '/mu-plugins' );
define( 'WPMU_PLUGIN_URL', $almostout_e2e_url . '/wp-content/plugins/almostout/tests/e2e/server/mu-plugins' );

// Jobs run only when a test asks for them.
define( 'DISABLE_WP_CRON', true );

// No requests to outside services from the sandbox (localhost stays allowed).
define( 'WP_HTTP_BLOCK_EXTERNAL', true );

// Collect PHP notices/warnings raised by the plugin during browser tests.
define( 'ALMOSTOUT_E2E_ARTIFACTS', dirname( __DIR__ ) . '/.artifacts' . ( 8890 === $almostout_e2e_port ? '' : '/' . $almostout_e2e_port ) );
define( 'WP_DEBUG', true );
define( 'WP_DEBUG_DISPLAY', false );
define( 'WP_DEBUG_LOG', ALMOSTOUT_E2E_ARTIFACTS . '/debug.log' );
define( 'WP_ENVIRONMENT_TYPE', 'local' );
define( 'ALMOSTOUT_E2E_SANDBOX', true );
