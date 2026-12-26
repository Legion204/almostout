<?php
/**
 * QA: follow-up coupon generation, expiry, single use and email restriction, checked
 * with WooCommerce's own coupon validation and usage counting.
 *
 * @package AlmostOut\Tests
 */

namespace AlmostOut\Tests\QA;

use AlmostOut\Coupons;
use AlmostOut\Repository\Contacts;
use AlmostOut\Sender;
use AlmostOut\Settings;

/**
 * Coupons.
 */
class CouponTest extends QaTestCase {

	/**
	 * Product.
	 *
	 * @var \WC_Product
	 */
	private $product;

	public function set_up() {
		parent::set_up();
		add_filter( 'woocommerce_set_cookie_enabled', '__return_false' );
		Settings::update(
			array(
				'followup_enabled'   => true,
				'coupon_type'        => 'percent',
				'coupon_amount'      => 15,
				'coupon_expiry_days' => 7,
			)
		);
		$this->product = $this->make_product( array( 'name' => 'Ghee', 'refill_days' => 30, 'price' => '100' ) );
		if ( function_exists( 'wc_load_cart' ) ) {
			wc_load_cart();
		}
		WC()->cart->empty_cart();
		WC()->cart->remove_coupons();
		reset_phpmailer_instance();
	}

	/**
	 * Send reminder and follow-up; return the coupon.
	 *
	 * @param string $email Email.
	 * @return \WC_Coupon
	 */
	private function followup_coupon( $email = 'rahim@example.com' ) {
		$this->completed( $this->product, 1, array( 'email' => $email, 'completed_days' => 40 ) );
		$id     = (int) $this->reminder( $email )->id;
		$sender = new Sender();
		$this->make_due_now( $id );
		\AlmostOut\Scheduler::instance()->maybe_schedule( $id );
		$this->assertSame( 'sent', $sender->send_reminder( $id ) );
		( new \AlmostOut\Repository\Reminders() )->update( $id, array( 'due_at' => gmdate( 'Y-m-d H:i:s', time() - 6 * DAY_IN_SECONDS ) ) );
		$this->assertSame( 'sent', $sender->send_followup( $id ) );
		$coupon = new \WC_Coupon( (int) $this->fresh( $id )->coupon_id );
		$this->assertGreaterThan( 0, $coupon->get_id() );
		return $coupon;
	}

	/**
	 * Validate a coupon against a cart with the product, for a billing email.
	 *
	 * @param \WC_Coupon $coupon Coupon.
	 * @param string     $email  Billing email.
	 * @return true|\WP_Error
	 */
	private function validate( $coupon, $email ) {
		WC()->cart->empty_cart();
		WC()->cart->add_to_cart( $this->product->get_id(), 1 );
		WC()->customer->set_billing_email( $email );
		$valid = ( new \WC_Discounts( WC()->cart ) )->is_coupon_valid( $coupon );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}
		// Email restrictions and per-user limits are checked at checkout.
		WC()->cart->apply_coupon( $coupon->get_code() );
		$posted = array( 'billing_email' => $email );
		WC()->cart->check_customer_coupons( $posted );
		$ok = WC()->cart->has_discount( $coupon->get_code() );
		WC()->cart->remove_coupons();
		wc_clear_notices();
		return $ok ? true : new \WP_Error( 'rejected_at_checkout' );
	}

	public function test_generated_coupon_terms() {
		$coupon = $this->followup_coupon();
		$this->assertMatchesRegularExpression( '/^almostout-[a-hj-np-z2-9]{8}$/', $coupon->get_code() );
		$this->assertSame( 'percent', $coupon->get_discount_type() );
		$this->assertSame( '15', (string) $coupon->get_amount() );
		$this->assertSame( 1, $coupon->get_usage_limit() );
		$this->assertSame( 1, $coupon->get_usage_limit_per_user() );
		$this->assertSame( array( 'rahim@example.com' ), $coupon->get_email_restrictions() );
		$expires = $coupon->get_date_expires();
		$this->assertNotNull( $expires );
		$end = ( new \DateTimeImmutable( 'now', wp_timezone() ) )->modify( '+7 days' )->setTime( 23, 59, 59 );
		$this->assertSame( $end->getTimestamp(), $expires->getTimestamp(), 'valid to the end of day 7 in the store timezone' );
		$mail = $this->mails_to( 'rahim@example.com' );
		$this->assertStringContainsString( strtoupper( $coupon->get_code() ), strtoupper( end( $mail )['body'] ) );
		$this->assertStringContainsString( '15%', end( $mail )['body'] );
	}

	public function test_coupon_works_for_the_customer_and_not_for_anyone_else() {
		$coupon = $this->followup_coupon();
		$this->assertTrue( $this->validate( $coupon, 'rahim@example.com' ) );
		$this->assertWPError( $this->validate( $coupon, 'someone.else@example.com' ) );
	}

	public function test_coupon_can_be_used_only_once() {
		$coupon = $this->followup_coupon();
		$order  = wc_create_order();
		$order->add_product( $this->product, 1 );
		$order->set_billing_email( 'rahim@example.com' );
		$order->apply_coupon( $coupon->get_code() );
		$order->calculate_totals();
		$order->save();
		$order->update_status( 'processing' ); // WooCommerce counts the use here.

		$coupon = new \WC_Coupon( $coupon->get_id() );
		$this->assertSame( 1, $coupon->get_usage_count() );
		$this->assertFalse( Coupons::is_usable( $coupon ) );
		$this->assertWPError( $this->validate( $coupon, 'rahim@example.com' ), 'second use is rejected' );

		// If that order is cancelled, WooCommerce gives the use back.
		wc_get_order( $order->get_id() )->update_status( 'cancelled' );
		$coupon = new \WC_Coupon( $coupon->get_id() );
		$this->assertSame( 0, $coupon->get_usage_count() );
		$this->assertTrue( Coupons::is_usable( $coupon ) );
	}

	public function test_expired_coupon_is_rejected_by_woocommerce_and_by_almostout() {
		$coupon = $this->followup_coupon();
		$coupon->set_date_expires( time() - HOUR_IN_SECONDS );
		$coupon->save();
		$this->assertFalse( Coupons::is_usable( $coupon ) );
		$this->assertWPError( $this->validate( $coupon, 'rahim@example.com' ) );
	}

	public function test_coupon_still_valid_on_its_last_day() {
		$coupon = $this->followup_coupon();
		$coupon->set_date_expires( time() + 5 * MINUTE_IN_SECONDS );
		$coupon->save();
		$this->assertTrue( Coupons::is_usable( $coupon ) );
		$this->assertTrue( $this->validate( $coupon, 'rahim@example.com' ) );
	}

	public function test_minimum_spend_and_excluded_products_are_enforced() {
		$other = $this->make_product( array( 'name' => 'Spoon', 'price' => '5' ) );
		Settings::update(
			array(
				'coupon_min_spend'         => 500,
				'coupon_excluded_products' => array( $other->get_id() ),
			)
		);
		$coupon = $this->followup_coupon();
		$this->assertEquals( 500, $coupon->get_minimum_amount() );
		$this->assertSame( array( $other->get_id() ), $coupon->get_excluded_product_ids() );
		$this->assertWPError( $this->validate( $coupon, 'rahim@example.com' ), 'cart of 100 is below the 500 minimum' );
	}

	public function test_fixed_amount_coupon_and_percent_is_capped_at_100() {
		Settings::update( array( 'coupon_type' => 'fixed_cart', 'coupon_amount' => 50 ) );
		$coupon = $this->followup_coupon();
		$this->assertSame( 'fixed_cart', $coupon->get_discount_type() );
		$this->assertSame( '50', (string) $coupon->get_amount() );
		Settings::update( array( 'coupon_type' => 'percent', 'coupon_amount' => 250 ) );
		$this->assertSame( 100.0, (float) Settings::get( 'coupon_amount' ) );
	}

	public function test_no_coupon_for_a_customer_without_email() {
		$contact = ( new Contacts() )->find( ( new Contacts() )->resolve( array( 'phone' => '01712345678', 'country' => 'BD' ) ) );
		$this->assertNull( Coupons::for_reminder( (object) array( 'id' => 1, 'coupon_id' => null ), $contact ) );
	}
}
