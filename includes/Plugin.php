<?php
/**
 * Main plugin wiring.
 *
 * @package AlmostOut
 */

namespace AlmostOut;

defined( 'ABSPATH' ) || exit;

/**
 * Boots services once WooCommerce is available.
 */
final class Plugin {

	/**
	 * Whether boot() already ran.
	 *
	 * @var bool
	 */
	private static $booted = false;

	/**
	 * Entry point on plugins_loaded.
	 */
	public static function boot() {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		if ( ! self::woocommerce_active() ) {
			add_action( 'admin_notices', array( __CLASS__, 'missing_woocommerce_notice' ) );
			return;
		}

		Install::maybe_upgrade();

		( new Product\RefillFields() )->register();
		( new Product\RefillList() )->register();
		( new Checkout\Consent() )->register();
		Scheduler::instance()->register();
		( new Sender() )->register();
		( new Frontend\Unsubscribe() )->register();
		( new Frontend\Reorder() )->register();
		( new Frontend\PendingCoupon() )->register();
		( new Attribution() )->register();
		( new Scan() )->register();
		( new Privacy() )->register();
		add_filter( 'woocommerce_email_classes', array( __CLASS__, 'register_emails' ) );

		if ( is_admin() ) {
			( new Admin\Menu() )->register();
		}
	}

	/**
	 * Register email classes with WooCommerce.
	 *
	 * @param array $emails Email instances.
	 * @return array
	 */
	public static function register_emails( $emails ) {
		$emails['AlmostOut_Reminder_Email'] = new Emails\ReminderEmail();
		$emails['AlmostOut_Followup_Email'] = new Emails\FollowupEmail();
		return $emails;
	}

	/**
	 * Whether WooCommerce is loaded.
	 *
	 * @return bool
	 */
	public static function woocommerce_active() {
		return class_exists( 'WooCommerce' ) && function_exists( 'WC' );
	}

	/**
	 * Admin notice shown when WooCommerce is not active.
	 */
	public static function missing_woocommerce_notice() {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		echo '<div class="notice notice-warning"><p>';
		esc_html_e( 'AlmostOut – Reorder Reminders needs WooCommerce to be installed and active. Reminders are paused until WooCommerce is active again.', 'almostout' );
		echo '</p></div>';
	}
}
