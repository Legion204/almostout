<?php
/**
 * Applies the follow-up coupon once the shopper's email is known.
 *
 * @package AlmostOut
 */

namespace AlmostOut\Frontend;

use AlmostOut\Coupons;

defined( 'ABSPATH' ) || exit;

/**
 * Follow-up coupons are restricted to the customer's billing email. A guest arriving from a
 * reorder link has no email in the cart yet, and AlmostOut never fills one in (that would
 * expose customer data to anyone holding the link). So the code waits in the session and is
 * applied automatically as soon as the shopper enters a matching email at checkout.
 */
final class PendingCoupon {

	const SESSION_KEY = 'almostout_pending_coupon';

	/**
	 * Register hooks.
	 */
	public function register() {
		add_action( 'woocommerce_store_api_cart_update_customer_from_request', array( $this, 'from_customer' ), 10, 1 );
		add_action( 'woocommerce_store_api_checkout_update_customer_from_request', array( $this, 'from_customer' ), 10, 1 );
		add_action( 'woocommerce_checkout_update_order_review', array( $this, 'from_order_review' ), 10, 1 );
		add_action( 'woocommerce_after_checkout_validation', array( $this, 'from_checkout' ), 10, 2 );
	}

	/**
	 * Remember a code for later.
	 *
	 * @param string $code Coupon code.
	 */
	public static function remember( $code ) {
		if ( WC()->session ) {
			WC()->session->set( self::SESSION_KEY, (string) $code );
		}
	}

	/**
	 * Pending code, if any.
	 *
	 * @return string
	 */
	public static function pending() {
		return WC()->session ? (string) WC()->session->get( self::SESSION_KEY, '' ) : '';
	}

	/**
	 * Whether the coupon's email restriction allows these emails.
	 *
	 * @param \WC_Coupon $coupon Coupon.
	 * @param string[]   $emails Emails.
	 * @return bool
	 */
	public static function emails_allowed( $coupon, array $emails ) {
		$restrictions = $coupon->get_email_restrictions();
		if ( ! $restrictions ) {
			return true;
		}
		$emails = array_values( array_filter( array_map( 'strtolower', array_map( 'sanitize_email', $emails ) ) ) );
		if ( ! $emails ) {
			return false;
		}
		return \Automattic\WooCommerce\Utilities\DiscountsUtil::is_coupon_emails_allowed( $emails, $restrictions );
	}

	/**
	 * Emails known for the current shopper (logged-in user and cart billing email).
	 *
	 * @return string[]
	 */
	public static function known_emails() {
		$emails = array();
		if ( is_user_logged_in() ) {
			$emails[] = wp_get_current_user()->user_email;
		}
		if ( WC()->customer ) {
			$emails[] = WC()->customer->get_billing_email();
		}
		return $emails;
	}

	/**
	 * Try to apply the pending code for an email.
	 *
	 * @param string $email Email just entered (optional).
	 * @return bool True if the coupon is now on the cart.
	 */
	public static function maybe_apply( $email = '' ) {
		$code = self::pending();
		if ( '' === $code || ! WC()->cart ) {
			return false;
		}
		$coupon = new \WC_Coupon( $code );
		if ( ! Coupons::is_usable( $coupon ) ) {
			WC()->session->set( self::SESSION_KEY, null );
			return false;
		}
		if ( WC()->cart->has_discount( $coupon->get_code() ) ) {
			WC()->session->set( self::SESSION_KEY, null );
			return true;
		}
		$emails = array_merge( self::known_emails(), array( (string) $email ) );
		if ( ! self::emails_allowed( $coupon, $emails ) ) {
			return false; // Wrong or no email yet: keep waiting, show no error.
		}
		if ( '' !== (string) $email && WC()->customer && '' === (string) WC()->customer->get_billing_email() ) {
			WC()->customer->set_billing_email( sanitize_email( $email ) );
		}
		$applied = WC()->cart->apply_coupon( $coupon->get_code() );
		if ( $applied ) {
			WC()->session->set( self::SESSION_KEY, null );
		}
		return (bool) $applied;
	}

	/**
	 * Block checkout: the customer object was updated from the request.
	 *
	 * @param \WC_Customer $customer Customer.
	 */
	public function from_customer( $customer ) {
		self::maybe_apply( $customer instanceof \WC_Customer ? $customer->get_billing_email() : '' );
	}

	/**
	 * Classic checkout: order review refresh.
	 *
	 * @param string $post_data URL-encoded form data.
	 */
	public function from_order_review( $post_data ) {
		$fields = array();
		parse_str( (string) $post_data, $fields );
		self::maybe_apply( isset( $fields['billing_email'] ) ? (string) $fields['billing_email'] : '' );
	}

	/**
	 * Classic checkout: just before the order is created.
	 *
	 * @param array     $data   Posted data.
	 * @param \WP_Error $errors Errors.
	 */
	public function from_checkout( $data, $errors ) {
		if ( $errors instanceof \WP_Error && $errors->has_errors() ) {
			return;
		}
		self::maybe_apply( isset( $data['billing_email'] ) ? (string) $data['billing_email'] : '' );
	}
}
