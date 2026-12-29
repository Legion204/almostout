<?php
/**
 * Plugin Name:          AlmostOut – Reorder Reminders for WooCommerce
 * Plugin URI:           https://wordpress.org/plugins/almostout/
 * Description:          Reminds past customers just before they run out of a product they bought, with a one-tap reorder link and an optional follow-up coupon.
 * Version:              0.1.0
 * Requires at least:    6.5
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * Author:               Riyadul Islam
 * Author URI:           https://profiles.wordpress.org/riyad204/
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          almostout
 * WC requires at least: 9.0
 * WC tested up to:      11.3
 *
 * @package AlmostOut
 */

defined( 'ABSPATH' ) || exit;

define( 'ALMOSTOUT_VERSION', '0.1.0' );
define( 'ALMOSTOUT_FILE', __FILE__ );
define( 'ALMOSTOUT_DIR', plugin_dir_path( __FILE__ ) );
define( 'ALMOSTOUT_URL', plugin_dir_url( __FILE__ ) );

require_once ALMOSTOUT_DIR . 'includes/autoload.php';

register_activation_hook( __FILE__, array( '\AlmostOut\Install', 'activate' ) );
register_deactivation_hook( __FILE__, array( '\AlmostOut\Install', 'deactivate' ) );

add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', ALMOSTOUT_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', ALMOSTOUT_FILE, true );
		}
	}
);

add_action( 'plugins_loaded', array( '\AlmostOut\Plugin', 'boot' ), 20 );
