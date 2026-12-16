<?php
/**
 * WordPress test suite configuration.
 *
 * Uses this site's WordPress core files and database credentials, but a SEPARATE
 * database (default "wordpress_almostout_tests"). The live site database is never used:
 * tests/bootstrap.php aborts unless the database name ends in "_tests".
 *
 * Optional overrides: environment variables ALMOSTOUT_TESTS_DB_NAME / _USER / _PASSWORD / _HOST,
 * or an untracked tests/wp-tests-config-local.php that defines the DB_* constants.
 *
 * @package AlmostOut\Tests
 */

// This file is included more than once (by our bootstrap and by the WP test bootstrap).
$table_prefix = 'wptests_'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

if ( defined( 'ALMOSTOUT_TESTS_CONFIG_LOADED' ) ) {
	return;
}
define( 'ALMOSTOUT_TESTS_CONFIG_LOADED', true );

define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );

if ( file_exists( __DIR__ . '/wp-tests-config-local.php' ) ) {
	require __DIR__ . '/wp-tests-config-local.php';
}

if ( ! function_exists( 'almostout_tests_wp_config_value' ) ) {
	/**
	 * Read a constant from the site's wp-config.php without executing it.
	 *
	 * @param string $name Constant name.
	 * @return string|null
	 */
	function almostout_tests_wp_config_value( $name ) {
		$file = ABSPATH . 'wp-config.php';
		if ( ! is_readable( $file ) ) {
			return null;
		}
		$src = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( preg_match( "/define\(\s*['\"]" . preg_quote( $name, '/' ) . "['\"]\s*,\s*['\"]([^'\"]*)['\"]\s*\)/", $src, $m ) ) {
			return $m[1];
		}
		return null;
	}
}

$almostout_env = static function ( $key, $fallback ) {
	$v = getenv( 'ALMOSTOUT_TESTS_' . $key );
	return false === $v ? $fallback : $v;
};

defined( 'DB_NAME' ) || define( 'DB_NAME', $almostout_env( 'DB_NAME', 'wordpress_almostout_tests' ) );
defined( 'DB_USER' ) || define( 'DB_USER', $almostout_env( 'DB_USER', (string) almostout_tests_wp_config_value( 'DB_USER' ) ) );
defined( 'DB_PASSWORD' ) || define( 'DB_PASSWORD', $almostout_env( 'DB_PASSWORD', (string) almostout_tests_wp_config_value( 'DB_PASSWORD' ) ) );
defined( 'DB_HOST' ) || define( 'DB_HOST', $almostout_env( 'DB_HOST', (string) almostout_tests_wp_config_value( 'DB_HOST' ) ) );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );

define( 'WP_TESTS_DOMAIN', 'example.org' );
define( 'WP_TESTS_EMAIL', 'admin@example.org' );
define( 'WP_TESTS_TITLE', 'AlmostOut Tests' );
define( 'WP_PHP_BINARY', 'php' );
define( 'WPLANG', '' );
define( 'WP_DEBUG', true );

define( 'AUTH_KEY', 'almostout-tests' );
define( 'SECURE_AUTH_KEY', 'almostout-tests' );
define( 'LOGGED_IN_KEY', 'almostout-tests' );
define( 'NONCE_KEY', 'almostout-tests' );
define( 'AUTH_SALT', 'almostout-tests' );
define( 'SECURE_AUTH_SALT', 'almostout-tests' );
define( 'LOGGED_IN_SALT', 'almostout-tests' );
define( 'NONCE_SALT', 'almostout-tests' );
