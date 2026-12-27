<?php
/**
 * Attribution and order results (item 6: one record per order, updated on refunds and status
 * changes; item 8: a repurchase counts only when attributed to our link or coupon).
 *
 * @package AlmostOut\Tests
 */

namespace AlmostOut\Tests\Integration;

use AlmostOut\Admin\Dashboard;
use AlmostOut\Attribution;
use AlmostOut\Coupons;
use AlmostOut\Repository\Contacts;
use AlmostOut\Repository\Events;
use AlmostOut\Repository\OrderResults;
use AlmostOut\Repository\Reminders;
use AlmostOut\Tests\TestCase;

/**
 * Attribution tests.
 */
class AttributionTest extends TestCase {

	/**
	 * Products.
	 *
	 * @var \WC_Product[]
	 */
	private $p = array();

	/**
	 * First reminder ID.
	 *
	 * @var int
	 */
	private $reminder_id;

	public function set_up() {
		parent::set_up();
		add_filter( 'woocommerce_set_cookie_enabled', '__return_false' );
		wc_load_cart();
		WC()->session->set( Attribution::SESSION_KEY, null );
		$this->p = array(
			'ghee'  => $this->make_product( array( 'name' => 'Ghee', 'refill_days' => 30, 'price' => '1000' ) ),
			'honey' => $this->make_product( array( 'name' => 'Honey', 'refill_days' => 30, 'price' => '500' ) ),
		);
		$first = $this->make_order( array( 'items' => array( array( $this->p['ghee'], 1 ), array( $this->p['honey'], 1 ) ), 'completed_days' => 28 ) );
		$this->process( $first );
		$this->reminder_id = (int) $this->reminders_for( 'rahim@example.com' )[0]->id;
	}

	public function tear_down() {
		remove_filter( 'woocommerce_set_cookie_enabled', '__return_false' );
		parent::tear_down();
	}

	/**
	 * Simulate a checkout: order created from the cart session, tagged, saved, processed.
	 *
	 * @param array       $items  Items.
	 * @param string|null $coupon Coupon code.
	 * @return \WC_Order
	 */
	private function checkout( array $items, $coupon = null ) {
		$order = new \WC_Order();
		$order->set_billing_email( 'rahim@example.com' );
		$order->set_billing_first_name( 'Rahim' );
		foreach ( $items as $row ) {
			$order->add_product( $row[0], $row[1] );
		}
		$order->calculate_totals( false );
		if ( $coupon ) {
			$this->assertTrue( $order->apply_coupon( $coupon ) );
		}
		$attribution = new Attribution();
		$attribution->tag_order( $order );
		$order->save();
		$attribution->after_checkout( $order );
		$order->update_status( 'processing' );
		$this->process( $order );
		return wc_get_order( $order->get_id() );
	}

	public function test_order_after_link_click_is_recorded_once() {
		Attribution::remember_click( $this->reminder_id, 77 );
		$order = $this->checkout( array( array( $this->p['ghee'], 2 ) ) );

		$this->assertSame( (string) $this->reminder_id, $order->get_meta( Attribution::META_REMINDER ) );
		$repo = new OrderResults();
		$row  = $repo->get( $order->get_id() );
		$this->assertSame( 'link', $row->attribution );
		$this->assertSame( 'processing', $row->order_status );
		$this->assertEquals( 2000, (float) $row->revenue );
		$this->assertEquals( 0, (float) $row->discount );
		$this->assertEquals( 0, (float) $row->refunded );
		$this->assertSame( get_woocommerce_currency(), $row->currency );
		$this->assertNull( WC()->session->get( Attribution::SESSION_KEY ), 'One order per click' );

		$order->update_status( 'completed' );
		$this->assertSame( 1, $repo->count_for_order( $order->get_id() ) );
		$this->assertSame( 'completed', $repo->get( $order->get_id() )->order_status );
	}

	public function test_refunds_and_status_changes_update_the_same_record() {
		Attribution::remember_click( $this->reminder_id, 77 );
		$order = $this->checkout( array( array( $this->p['ghee'], 2 ) ) );
		$repo  = new OrderResults();

		$refund = wc_create_refund(
			array(
				'order_id' => $order->get_id(),
				'amount'   => 300,
			)
		);
		$this->assertEquals( 300, (float) $repo->get( $order->get_id() )->refunded );
		$this->assertEquals( 2000, (float) $repo->get( $order->get_id() )->revenue, 'Revenue kept separately from refunds' );

		$refund_id = $refund->get_id();
		$refund->delete( true );
		do_action( 'woocommerce_refund_deleted', $refund_id, $order->get_id() );
		$this->assertEquals( 0, (float) $repo->get( $order->get_id() )->refunded );

		wc_create_refund(
			array(
				'order_id' => $order->get_id(),
				'amount'   => 2000,
			)
		);
		$row = $repo->get( $order->get_id() );
		$this->assertSame( 'refunded', $row->order_status );
		$this->assertEquals( 2000, (float) $row->refunded );

		$order = wc_get_order( $order->get_id() );
		$order->update_status( 'cancelled' );
		$this->assertSame( 'cancelled', $repo->get( $order->get_id() )->order_status );
		$this->assertSame( 1, $repo->count_for_order( $order->get_id() ) );
	}

	public function test_coupon_order_records_our_discount_only() {
		$reminder = ( new Reminders() )->find( $this->reminder_id );
		$contact  = ( new Contacts() )->find( (int) $reminder->contact_id );
		$ours     = Coupons::for_reminder( $reminder, $contact );
		$other    = new \WC_Coupon();
		$other->set_code( 'storewide5' );
		$other->set_discount_type( 'fixed_cart' );
		$other->set_amount( 5 );
		$other->save();

		$order = $this->checkout( array( array( $this->p['ghee'], 1 ) ), $ours->get_code() );
		$order->apply_coupon( 'storewide5' );
		$order->save();
		Attribution::sync( $order );

		$row = ( new OrderResults() )->get( $order->get_id() );
		$this->assertSame( 'coupon', $row->attribution );
		$this->assertEquals( 100, (float) $row->discount, '10% of 1000, not the store-wide coupon' );
		$this->assertSame( (string) $this->reminder_id, $row->reminder_id );
	}

	public function test_link_and_coupon_is_both() {
		$reminder = ( new Reminders() )->find( $this->reminder_id );
		$ours     = Coupons::for_reminder( $reminder, ( new Contacts() )->find( (int) $reminder->contact_id ) );
		Attribution::remember_click( $this->reminder_id, 77 );
		$order = $this->checkout( array( array( $this->p['ghee'], 1 ) ), $ours->get_code() );
		$this->assertSame( 'both', ( new OrderResults() )->get( $order->get_id() )->attribution );
	}

	/**
	 * Item 8: buying again closes the item either way, but only an attributed order is a result.
	 */
	public function test_repurchase_counts_only_when_attributed() {
		$repo = new Reminders();

		// Not attributed: customer comes back on their own.
		$own = $this->checkout( array( array( $this->p['ghee'], 1 ) ) );
		$this->assertNull( ( new OrderResults() )->get( $own->get_id() ) );
		$items = array();
		foreach ( $repo->items( $this->reminder_id ) as $item ) {
			$items[ (int) $item->product_id ] = $item;
		}
		$this->assertSame( 'reordered', $items[ $this->p['ghee']->get_id() ]->status, 'Item still closed' );
		$this->assertSame( 'open', $items[ $this->p['honey']->get_id() ]->status );

		// Attributed: through the link.
		Attribution::remember_click( $this->reminder_id, 77 );
		$linked = $this->checkout( array( array( $this->p['honey'], 1 ) ) );
		$this->assertNotNull( ( new OrderResults() )->get( $linked->get_id() ) );
		$this->assertSame( 'closed', $repo->find( $this->reminder_id )->status );
	}

	public function test_old_clicks_are_not_attributed() {
		WC()->session->set(
			Attribution::SESSION_KEY,
			array(
				'reminder_id' => $this->reminder_id,
				'link_id'     => 1,
				'at'          => time() - 8 * DAY_IN_SECONDS,
			)
		);
		$order = $this->checkout( array( array( $this->p['ghee'], 1 ) ) );
		$this->assertSame( '', $order->get_meta( Attribution::META_REMINDER ) );
		$this->assertNull( ( new OrderResults() )->get( $order->get_id() ) );
	}

	/**
	 * Contact of the reminder.
	 *
	 * @return object
	 */
	private function contact() {
		return ( new Contacts() )->find( (int) ( new Reminders() )->find( $this->reminder_id )->contact_id );
	}

	public function test_many_messages_and_clicks_are_one_conversion() {
		for ( $i = 0; $i < 3; $i++ ) {
			Events::log( Events::EMAIL_SENT, array( 'reminder_id' => $this->reminder_id ) );
			Events::log( Events::CLICK, array( 'reminder_id' => $this->reminder_id ) );
			Attribution::remember_click( $this->reminder_id, 70 + $i );
		}
		Events::log( Events::FOLLOWUP_SENT, array( 'reminder_id' => $this->reminder_id ) );
		$ours  = Coupons::for_reminder( ( new Reminders() )->find( $this->reminder_id ), $this->contact() );
		$order = $this->checkout( array( array( $this->p['ghee'], 1 ) ), $ours->get_code() );
		$order->update_status( 'completed' );
		Attribution::sync( $order );
		Attribution::sync( wc_get_order( $order->get_id() ) );

		$stats = Dashboard::data( '30' )['stats'];
		$this->assertSame( 1, $stats['orders'] );
		$this->assertSame( 100.0, $stats['discounts'], 'the discount is subtracted once' );
		$this->assertSame( 3, $stats['emails'] );
		$this->assertSame( 1, $stats['followups'] );
	}

	public function test_only_redeemed_coupons_cost_anything() {
		$reminder = ( new Reminders() )->find( $this->reminder_id );
		Coupons::for_reminder( $reminder, $this->contact() ); // Issued, never used.
		Attribution::remember_click( $this->reminder_id, 77 );
		$this->checkout( array( array( $this->p['ghee'], 1 ) ) );
		$stats = Dashboard::data( '30' )['stats'];
		$this->assertSame( 1, $stats['orders'] );
		$this->assertSame( 0.0, $stats['discounts'] );
	}

	public function test_discount_survives_deleting_the_used_coupon() {
		$ours  = Coupons::for_reminder( ( new Reminders() )->find( $this->reminder_id ), $this->contact() );
		$order = $this->checkout( array( array( $this->p['ghee'], 1 ) ), $ours->get_code() );
		$ours->delete( true );
		wc_get_order( $order->get_id() )->update_status( 'completed' );

		$row = ( new OrderResults() )->get( $order->get_id() );
		$this->assertSame( 'completed', $row->order_status );
		$this->assertSame( 'coupon', $row->attribution );
		$this->assertEquals( 100, (float) $row->discount );
		$this->assertSame( (string) $this->reminder_id, $row->reminder_id );
	}

	public function test_hand_made_coupon_without_a_reminder_is_a_cost_but_not_a_conversion() {
		( new Reminders() )->update( $this->reminder_id, array( 'status' => 'closed' ) );
		$terms = array( 'coupon_type' => 'fixed_cart', 'coupon_amount' => 60, 'coupon_expiry_days' => 7, 'coupon_min_spend' => 0 );

		$alone = $this->checkout( array( array( $this->p['ghee'], 1 ) ), Coupons::for_customer( $this->contact(), $terms )->get_code() );
		$this->assertNull( ( new OrderResults() )->get( $alone->get_id() ), 'no reminder led to this order' );

		Attribution::remember_click( $this->reminder_id, 77 );
		$linked = $this->checkout( array( array( $this->p['ghee'], 1 ) ), Coupons::for_customer( $this->contact(), $terms )->get_code() );
		$this->assertEquals( 60, (float) ( new OrderResults() )->get( $linked->get_id() )->discount );
	}

	public function test_trashed_and_deleted_orders_stop_counting() {
		$count = static function () {
			return Dashboard::data( '30' )['stats']['orders'];
		};
		Attribution::remember_click( $this->reminder_id, 77 );
		$id = $this->checkout( array( array( $this->p['ghee'], 1 ) ) )->get_id();
		$this->assertSame( 1, $count() );

		wc_get_order( $id )->delete( false );
		$this->assertSame( 0, $count() );

		$hpos = \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		if ( $hpos ) {
			$this->assertTrue( wc_get_order( $id )->untrash() );
		} else {
			add_filter( 'wp_untrash_post_status', 'wp_untrash_post_set_previous_status', 10, 3 );
			wp_untrash_post( $id );
			remove_filter( 'wp_untrash_post_status', 'wp_untrash_post_set_previous_status', 10 );
		}
		$this->assertSame( 1, $count(), 'restored' );

		wc_get_order( $id )->delete( true );
		$this->assertSame( 0, $count() );
	}
}
