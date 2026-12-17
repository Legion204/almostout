<?php
/**
 * One-tap reorder link: tokens, cart contents, availability, coupon, no login, no customer data.
 *
 * @package AlmostOut\Tests
 */

namespace AlmostOut\Tests\Integration;

use AlmostOut\Attribution;
use AlmostOut\Domain\Token;
use AlmostOut\Frontend\Reorder;
use AlmostOut\Repository\Events;
use AlmostOut\Repository\Links;
use AlmostOut\Repository\Reminders;
use AlmostOut\Tests\TestCase;

/**
 * Reorder tests.
 */
class ReorderTest extends TestCase {

	/**
	 * Products.
	 *
	 * @var \WC_Product[]
	 */
	private $p = array();

	public function set_up() {
		parent::set_up();
		add_filter( 'woocommerce_set_cookie_enabled', '__return_false' );
		wc_load_cart();
		WC()->cart->empty_cart();
		WC()->session->set( Attribution::SESSION_KEY, null );
		WC()->session->set( \AlmostOut\Frontend\PendingCoupon::SESSION_KEY, null );
		WC()->customer->set_billing_email( '' );
		wc_clear_notices();
		wp_set_current_user( 0 );
		\AlmostOut\Settings::update( array( 'group_window_days' => 30 ) );
		$this->p = array(
			'ghee'  => $this->make_product( array( 'name' => 'Ghee', 'refill_days' => 30, 'price' => '950' ) ),
			'honey' => $this->make_product( array( 'name' => 'Honey', 'refill_days' => 20, 'price' => '480' ) ),
		);
	}

	public function tear_down() {
		WC()->cart->empty_cart();
		remove_filter( 'woocommerce_set_cookie_enabled', '__return_false' );
		parent::tear_down();
	}

	/**
	 * Reminder for an order and a fresh link token.
	 *
	 * @param array $items Items.
	 * @return array{reminder_id:int, token:string, link_id:int}
	 */
	private function reminder_with_link( array $items ) {
		$order = $this->make_order( array( 'items' => $items ) );
		$this->process( $order );
		$id   = (int) ( new Reminders() )->items_for_order( $order->get_id() )[0]->reminder_id;
		$link = ( new Links() )->create( $id, Links::CHANNEL_REMINDER, $this->utc( '+10 days' ) );
		return array(
			'reminder_id' => $id,
			'token'       => $link['token'],
			'link_id'     => $link['id'],
		);
	}

	/**
	 * Cart contents as product_id => quantity.
	 *
	 * @return array
	 */
	private function cart() {
		$out = array();
		foreach ( WC()->cart->get_cart() as $line ) {
			$key         = $line['variation_id'] ? $line['variation_id'] : $line['product_id'];
			$out[ $key ] = ( isset( $out[ $key ] ) ? $out[ $key ] : 0 ) + $line['quantity'];
		}
		return $out;
	}

	public function test_adds_original_items_and_quantities_then_goes_to_checkout() {
		$r      = $this->reminder_with_link( array( array( $this->p['ghee'], 1 ), array( $this->p['honey'], 2 ) ) );
		$result = ( new Reorder() )->handle( $r['token'] );

		$this->assertTrue( $result['valid'] );
		$this->assertSame( wc_get_checkout_url(), $result['redirect'] );
		$this->assertSame(
			array(
				$this->p['ghee']->get_id()  => 1,
				$this->p['honey']->get_id() => 2,
			),
			$this->cart()
		);
		$this->assertSame( 1, Events::count( Events::CLICK, $r['reminder_id'] ) );
		$this->assertSame( $r['reminder_id'], WC()->session->get( Attribution::SESSION_KEY )['reminder_id'] );
	}

	public function test_keeps_existing_cart_items_and_does_not_double_on_second_click() {
		$other = $this->make_product( array( 'name' => 'Tea' ) );
		WC()->cart->add_to_cart( $other->get_id(), 3 );
		WC()->cart->add_to_cart( $this->p['ghee']->get_id(), 1 );

		$r = $this->reminder_with_link( array( array( $this->p['ghee'], 2 ) ) );
		( new Reorder() )->handle( $r['token'] );
		( new Reorder() )->handle( $r['token'] );

		$cart = $this->cart();
		$this->assertSame( 3, $cart[ $other->get_id() ], 'Existing item kept' );
		$this->assertSame( 3, $cart[ $this->p['ghee']->get_id() ], '1 already in cart + 2 from the link, once' );
		$this->assertSame( 2, Events::count( Events::CLICK, $r['reminder_id'] ), 'Clicks are counted, not people' );
	}

	public function test_variations_including_any_attributes() {
		$attr = new \WC_Product_Attribute();
		$attr->set_name( 'Size' );
		$attr->set_options( array( '1kg', '5kg' ) );
		$attr->set_visible( true );
		$attr->set_variation( true );
		$parent = new \WC_Product_Variable();
		$parent->set_name( 'Cat Food' );
		$parent->set_attributes( array( $attr ) );
		$parent->update_meta_data( \AlmostOut\Product\RefillFields::META_KEY, 25 );
		$parent->save();
		$fixed = new \WC_Product_Variation();
		$fixed->set_parent_id( $parent->get_id() );
		$fixed->set_attributes( array( 'size' => '1kg' ) );
		$fixed->set_regular_price( '700' );
		$fixed->save();
		$any = new \WC_Product_Variation();
		$any->set_parent_id( $parent->get_id() );
		$any->set_attributes( array( 'size' => '' ) ); // "Any size".
		$any->set_regular_price( '3100' );
		$any->save();
		\WC_Product_Variable::sync( $parent->get_id() );

		$order = new \WC_Order();
		$order->set_billing_email( 'cat@example.com' );
		$order->add_product( wc_get_product( $fixed->get_id() ), 1 );
		$order->add_product( wc_get_product( $any->get_id() ), 2, array( 'variation' => array( 'attribute_size' => '5kg' ) ) );
		$order->save();
		$order->update_status( 'completed' );
		$this->process( $order );
		$id   = (int) ( new Reminders() )->items_for_order( $order->get_id() )[0]->reminder_id;
		$link = ( new Links() )->create( $id, Links::CHANNEL_REMINDER, $this->utc( '+10 days' ) );

		$result = ( new Reorder() )->handle( $link['token'] );
		$this->assertSame( array(), $result['skipped'] );
		$lines = array_values( WC()->cart->get_cart() );
		$by    = array();
		foreach ( $lines as $line ) {
			$by[ $line['variation_id'] ] = $line;
		}
		$this->assertSame( 1, $by[ $fixed->get_id() ]['quantity'] );
		$this->assertSame( 2, $by[ $any->get_id() ]['quantity'] );
		$this->assertSame( '5kg', $by[ $any->get_id() ]['variation']['attribute_size'] );
	}

	public function test_unavailable_products_are_skipped_with_a_notice() {
		$r = $this->reminder_with_link( array( array( $this->p['ghee'], 1 ), array( $this->p['honey'], 1 ) ) );
		$this->p['honey']->set_stock_status( 'outofstock' );
		$this->p['honey']->save();

		$result = ( new Reorder() )->handle( $r['token'] );
		$this->assertSame( array( 'Honey' ), $result['skipped'] );
		$this->assertSame( array( $this->p['ghee']->get_id() => 1 ), $this->cart() );
		$this->assertStringContainsString( 'Honey is not available right now', wc_get_notices( 'notice' )[0]['notice'] );
	}

	public function test_everything_unavailable_goes_to_shop() {
		$r = $this->reminder_with_link( array( array( $this->p['ghee'], 1 ) ) );
		$this->p['ghee']->set_status( 'draft' );
		$this->p['ghee']->save();
		$result = ( new Reorder() )->handle( $r['token'] );
		$this->assertTrue( WC()->cart->is_empty() );
		$this->assertSame( wc_get_page_permalink( 'shop' ), $result['redirect'] );
	}

	public function test_items_from_cancelled_orders_are_not_added() {
		$r     = $this->reminder_with_link( array( array( $this->p['ghee'], 1 ) ) );
		$items = ( new Reminders() )->items( $r['reminder_id'] );
		( new Reminders() )->close_item( (int) $items[0]->id, 'cancelled', 'order_cancelled' );
		( new Reorder() )->handle( $r['token'] );
		$this->assertTrue( WC()->cart->is_empty() );
	}

	public function test_invalid_and_expired_tokens_do_nothing() {
		$r      = $this->reminder_with_link( array( array( $this->p['ghee'], 1 ) ) );
		$result = ( new Reorder() )->handle( Token::generate() );
		$this->assertFalse( $result['valid'] );
		$this->assertTrue( WC()->cart->is_empty() );
		$this->assertSame( 0, Events::count( Events::CLICK ) );

		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET expires_at = %s WHERE id = %d', \AlmostOut\Install::table( 'links' ), gmdate( 'Y-m-d H:i:s', time() - 1 ), $r['link_id'] ) );
		$this->assertFalse( ( new Reorder() )->handle( $r['token'] )['valid'] );
		$this->assertTrue( WC()->cart->is_empty() );
	}

	public function test_never_logs_in_or_exposes_customer_data() {
		$user  = self::factory()->user->create( array( 'role' => 'customer', 'user_email' => 'rahim@example.com' ) );
		$order = $this->make_order( array( 'items' => array( array( $this->p['ghee'], 1 ) ) ) );
		$order->set_customer_id( $user );
		$order->set_billing_address_1( 'House 12, Road 5' );
		$order->save();
		$this->process( $order );
		$id   = (int) ( new Reminders() )->items_for_order( $order->get_id() )[0]->reminder_id;
		$link = ( new Links() )->create( $id, Links::CHANNEL_REMINDER, $this->utc( '+10 days' ) );

		( new Reorder() )->handle( $link['token'] );
		$this->assertSame( 0, get_current_user_id() );
		$this->assertFalse( is_user_logged_in() );
		$this->assertSame( '', (string) WC()->customer->get_billing_email() );
		$this->assertSame( '', (string) WC()->customer->get_billing_address_1() );
		$this->assertFalse( WC()->cart->is_empty() );
	}

	public function test_guest_coupon_waits_for_matching_email_then_applies() {
		$r      = $this->reminder_with_link( array( array( $this->p['ghee'], 1 ) ) );
		$coupon = $this->coupon_for( $r['reminder_id'] );
		$result = ( new Reorder() )->handle( $r['token'] );

		$this->assertSame( array(), wc_get_notices( 'error' ), 'No confusing coupon error' );
		$this->assertSame( '', $result['coupon'] );
		$this->assertSame( $coupon->get_code(), $result['coupon_pending'] );
		$this->assertFalse( WC()->cart->has_discount( $coupon->get_code() ) );
		$this->assertSame( '', (string) WC()->customer->get_billing_email(), 'Email is never filled in for the visitor' );

		// Block checkout sends a different email: still waiting, no error.
		WC()->customer->set_billing_email( 'someone.else@example.com' );
		( new \AlmostOut\Frontend\PendingCoupon() )->from_customer( WC()->customer );
		$this->assertFalse( WC()->cart->has_discount( $coupon->get_code() ) );
		$this->assertSame( array(), wc_get_notices( 'error' ) );

		// Then the right email: applied.
		WC()->customer->set_billing_email( 'Rahim@Example.com' );
		( new \AlmostOut\Frontend\PendingCoupon() )->from_customer( WC()->customer );
		$this->assertTrue( WC()->cart->has_discount( $coupon->get_code() ) );
		$this->assertSame( '', \AlmostOut\Frontend\PendingCoupon::pending() );
	}

	public function test_classic_checkout_applies_pending_coupon_from_posted_email() {
		$r      = $this->reminder_with_link( array( array( $this->p['ghee'], 1 ) ) );
		$coupon = $this->coupon_for( $r['reminder_id'] );
		( new Reorder() )->handle( $r['token'] );
		( new \AlmostOut\Frontend\PendingCoupon() )->from_order_review( 'billing_first_name=R&billing_email=rahim%40example.com' );
		$this->assertTrue( WC()->cart->has_discount( $coupon->get_code() ) );
	}

	public function test_logged_in_customer_with_matching_email_gets_coupon_immediately() {
		wp_set_current_user( self::factory()->user->create( array( 'user_email' => 'rahim@example.com' ) ) );
		$r      = $this->reminder_with_link( array( array( $this->p['ghee'], 1 ) ) );
		$coupon = $this->coupon_for( $r['reminder_id'] );
		$result = ( new Reorder() )->handle( $r['token'] );
		$this->assertSame( $coupon->get_code(), $result['coupon'] );
		$this->assertTrue( WC()->cart->has_discount( $coupon->get_code() ) );
		wp_set_current_user( 0 );
	}

	public function test_expired_coupon_is_not_applied() {
		$r      = $this->reminder_with_link( array( array( $this->p['ghee'], 1 ) ) );
		$coupon = $this->coupon_for( $r['reminder_id'] );
		$coupon->set_date_expires( time() - DAY_IN_SECONDS );
		$coupon->save();
		$result = ( new Reorder() )->handle( $r['token'] );
		$this->assertSame( '', $result['coupon'] );
		$this->assertSame( '', $result['coupon_pending'] );
		$this->assertFalse( WC()->cart->has_discount( $coupon->get_code() ) );
		$this->assertFalse( WC()->cart->is_empty(), 'Items are still added' );
	}

	/**
	 * Create the cycle coupon for a reminder.
	 *
	 * @param int $reminder_id Reminder ID.
	 * @return \WC_Coupon
	 */
	private function coupon_for( $reminder_id ) {
		$reminder = ( new Reminders() )->find( $reminder_id );
		$contact  = ( new \AlmostOut\Repository\Contacts() )->find( (int) $reminder->contact_id );
		return \AlmostOut\Coupons::for_reminder( $reminder, $contact );
	}
}
