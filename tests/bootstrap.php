<?php
/**
 * PHPUnit bootstrap: WordPress test suite + WooCommerce + AlmostOut.
 *
 * @package AlmostOut\Tests
 */

require_once dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/guard.php';

$almostout_config = __DIR__ . '/wp-tests-config.php';
putenv( 'WP_PHPUNIT__TESTS_CONFIG=' . $almostout_config );

// Load the config ourselves first so the database name can be checked before
// the WordPress test installer runs (it drops tables).
require_once $almostout_config;
almostout_tests_assert_safe_db( DB_NAME );

define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', dirname( __DIR__ ) . '/vendor/yoast/phpunit-polyfills' );

$almostout_tests_dir = getenv( 'WP_PHPUNIT__DIR' );
require_once $almostout_tests_dir . '/includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	static function () {
		require_once WP_PLUGIN_DIR . '/woocommerce/woocommerce.php';
		require_once dirname( __DIR__ ) . '/almostout.php';
	}
);

tests_add_filter(
	'init',
	static function () {
		// Install WooCommerce tables and enable HPOS (as on the real store).
		// ALMOSTOUT_TESTS_HPOS=no runs the same tests on the legacy posts order storage.
		WC_Install::install();
		update_option( 'woocommerce_custom_orders_table_enabled', 'no' === getenv( 'ALMOSTOUT_TESTS_HPOS' ) ? 'no' : 'yes' );
		update_option( 'woocommerce_custom_orders_table_data_sync_enabled', 'no' );
		$sync = wc_get_container()->get( \Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer::class );
		if ( method_exists( $sync, 'create_database_tables' ) ) {
			$sync->create_database_tables();
		}
		$GLOBALS['wp_roles'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		wp_roles();
		\AlmostOut\Install::install();
	},
	20
);

require $almostout_tests_dir . '/includes/bootstrap.php';
require_once __DIR__ . '/TestCase.php';
require_once __DIR__ . '/qa/QaTestCase.php';
