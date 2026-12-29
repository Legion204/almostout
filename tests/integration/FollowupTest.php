<?php
/**
 * Follow-up coupon: scheduling, restrictions, one per cycle, pre-send checks.
 *
 * @package AlmostOut\Tests
 */

namespace AlmostOut\Tests\Integration;

use AlmostOut\Coupons;
use AlmostOut\Install;
use AlmostOut\Repository\Contacts;
use AlmostOut\Repository\Events;
use AlmostOut\Repository\Reminders;
use AlmostOut\Scheduler;
use AlmostOut\Sender;
use AlmostOut\Settings;
use AlmostOut\Tests\TestCase;

/**
 * Follow-up tests.
 */
class FollowupTest extends TestCase {

	/**
	 * Products.
	 *
	 * @var \WC_Product[]
	 */
	private $p = array();

	/**
	 * Sender.
	 *
	 * @var Sender
	 */
	private $sender;

	public function set_up() {
		parent::set_up();
		$this->p = array(
			'ghee'  => $this->make_product( array( 'name' => 'Pure Ghee', 'refill_days' => 30, 'price' => '950' ) ),
			'honey' => $this->make_product( array( 'name' => 'Honey', 'refill_days' => 30, 'price' => '480' ) ),
			'gift'  => $this->make_product( array( 'name' => 'Gift Box', 'price' => '2000' ) ),
		);
		Settings::update(
			array(
				'followup_enabled'         => true,
				'followup_days_after'      => 5,
				'coupon_type'              => 'percent',
				'coupon_amount'            => 10,
				'coupon_expiry_days'       => 7,
				'coupon_min_spend'         => 500,
				'coupon_excluded_products' => array( $this->p['gift']->get_id() ),
			)
		);
		$this->sender = new Sender();
	}

	/**
	 * A reminder whose first email was sent; returns its ID.
	 *
	 * @param array $order_args Order args.
	 * @return int
	 */
	private function sent_reminder( array $order_args = array() ) {
		$order = $this->make_order( array_merge( array( 'items' => array( array( $this->p['ghee'], 1 ), array( $this->p['honey'], 1 ) ) ), $order_args ) );
		$this->process( $order );
		$id = (int) $this->reminders_for( 'rahim@example.com' )[0]->id;
		$this->assertSame( 'sent', $this->sender->send_reminder( $id ) );
		reset_phpmailer_instance();
		return $id;
	}

	/**
	 * Coupons created by AlmostOut.
	 *
	 * @return int[]
	 */
	private function our_coupons() {
		return get_posts(
			array(
				'post_type'   => 'shop_coupon',
				'post_status' => 'any',
				'fields'      => 'ids',
				'meta_key'    => Coupons::META_REMINDER, // phpcs:ignore WordPress.DB.SlowDBQuery
				'numberposts' => -1,
			)
		);
	}

	public function test_followup_is_scheduled_after_due_date_only_when_enabled() {
		$id       = $this->sent_reminder();
		$reminder = ( new Reminders() )->find( $id );
		$this->assertSame( 'scheduled', $reminder->followup_state );
		$this->assertSame( strtotime( $reminder->due_at . ' UTC' ) + 5 * DAY_IN_SECONDS, $this->next_send( $id, Scheduler::HOOK_FOLLOWUP ) );
	}

	public function test_followup_waits_after_a_late_first_email() {
		$this->process( $this->make_order( array( 'items' => array( array( $this->p['ghee'], 1 ) ), 'completed_days' => 90 ) ) ); // 60 days overdue.
		$id = (int) $this->reminders_for( 'rahim@example.com' )[0]->id;
		$this->assertSame( 'sent', $this->sender->send_now( $id ) );

		$reminder = ( new Reminders() )->find( $id );
		$expected = strtotime( $reminder->reminder_sent_at . ' UTC' ) + 5 * DAY_IN_SECONDS;
		$this->assertSame( 'scheduled', $reminder->followup_state );
		$this->assertSame( $expected, strtotime( $reminder->followup_at . ' UTC' ) );
		$this->assertSame( $expected, $this->next_send( $id, Scheduler::HOOK_FOLLOWUP ) );
	}

	public function test_followup_is_off_by_default() {
		delete_option( Settings::OPTION );
		$this->assertFalse( Settings::get( 'followup_enabled' ) );
		$id = $this->sent_reminder();
		$this->assertSame( 'none', ( new Reminders() )->find( $id )->followup_state );
		$this->assertFalse( $this->next_send( $id, Scheduler::HOOK_FOLLOWUP ) );
	}

	public function test_sends_once_with_a_restricted_single_use_coupon() {
		$id = $this->sent_reminder();
		$this->assertSame( 'sent', $this->sender->send_followup( $id ) );

		$coupons = $this->our_coupons();
		$this->assertCount( 1, $coupons );
		$coupon = new \WC_Coupon( $coupons[0] );
		$this->assertSame( 'percent', $coupon->get_discount_type() );
		$this->assertEquals( 10, $coupon->get_amount() );
		$this->assertSame( 1, $coupon->get_usage_limit() );
		$this->assertSame( 1, $coupon->get_usage_limit_per_user() );
		$this->assertSame( array( 'rahim@example.com' ), $coupon->get_email_restrictions() );
		$this->assertEquals( 500, $coupon->get_minimum_amount() );
		$this->assertSame( array( $this->p['gift']->get_id() ), $coupon->get_excluded_product_ids() );
		$expires = $coupon->get_date_expires();
		$this->assertNotNull( $expires );
		$this->assertGreaterThan( time() + 6 * DAY_IN_SECONDS, $expires->getTimestamp() );
		$this->assertLessThanOrEqual( time() + 8 * DAY_IN_SECONDS, $expires->getTimestamp() );
		$this->assertSame( (string) $coupon->get_id(), ( new Reminders() )->find( $id )->coupon_id );

		$mail = $this->sent_mails()[0];
		$this->assertStringContainsString( 'Rahim, 10% off your Pure Ghee and Honey refill', $mail['subject'] );
		$this->assertStringContainsString( strtoupper( $coupon->get_code() ), $mail['body'] );
		$this->assertMatchesRegularExpression( '/almostout_reorder=[A-Za-z0-9_-]{43}/', $mail['body'] );
		$this->assertSame( 'sent', ( new Reminders() )->find( $id )->followup_state );
		$this->assertSame( 1, Events::count( Events::FOLLOWUP_SENT, $id ) );

		global $wpdb;
		$this->assertSame( '1', $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE reminder_id = %d AND channel = 'followup'", Install::table( 'links' ), $id ) ) );

		$this->assertSame( 'not_claimed', $this->sender->send_followup( $id ) );
		$this->assertCount( 1, $this->sent_mails() );
		$this->assertCount( 1, $this->our_coupons() );
	}

	public function test_at_most_one_coupon_per_refill_cycle() {
		$id       = $this->sent_reminder();
		$reminder = ( new Reminders() )->find( $id );
		$contact  = ( new Contacts() )->find( (int) $reminder->contact_id );
		$first    = Coupons::for_reminder( $reminder, $contact );
		$second   = Coupons::for_reminder( ( new Reminders() )->find( $id ), $contact );
		$this->assertSame( $first->get_id(), $second->get_id() );
		$this->assertCount( 1, $this->our_coupons() );
	}

	public function test_coupon_restrictions_are_enforced_by_woocommerce() {
		$id     = $this->sent_reminder();
		$this->sender->send_followup( $id );
		$coupon = new \WC_Coupon( $this->our_coupons()[0] );

		$make_order = function ( $email, array $items ) {
			$order = new \WC_Order();
			$order->set_billing_email( $email );
			foreach ( $items as $row ) {
				$order->add_product( $row[0], $row[1] );
			}
			$order->calculate_totals( false );
			$order->save();
			return $order;
		};

		// Wrong email.
		$other = $make_order( 'someone.else@example.com', array( array( $this->p['ghee'], 1 ) ) );
		$this->assertInstanceOf( \WP_Error::class, $other->apply_coupon( $coupon->get_code() ) );

		// Below minimum spend (480 < 500).
		$small = $make_order( 'rahim@example.com', array( array( $this->p['honey'], 1 ) ) );
		$this->assertInstanceOf( \WP_Error::class, $small->apply_coupon( $coupon->get_code() ) );

		// Only excluded products.
		$gift = $make_order( 'rahim@example.com', array( array( $this->p['gift'], 1 ) ) );
		$this->assertInstanceOf( \WP_Error::class, $gift->apply_coupon( $coupon->get_code() ) );

		// Valid: right email, above minimum.
		$good = $make_order( 'rahim@example.com', array( array( $this->p['ghee'], 1 ) ) );
		$this->assertTrue( $good->apply_coupon( $coupon->get_code() ) );
		$this->assertEquals( 95, $good->get_discount_total() );
		$good->set_status( 'processing' );
		$good->save();
		$coupon = new \WC_Coupon( $coupon->get_id() );
		$this->assertSame( 1, $coupon->get_usage_count() );

		// Single use: a second order is refused.
		$again = $make_order( 'rahim@example.com', array( array( $this->p['ghee'], 1 ) ) );
		$this->assertInstanceOf( \WP_Error::class, $again->apply_coupon( $coupon->get_code() ) );

		// Expired.
		$coupon->set_usage_count( 0 );
		$coupon->set_date_expires( time() - HOUR_IN_SECONDS );
		$coupon->save();
		$late = $make_order( 'rahim@example.com', array( array( $this->p['ghee'], 1 ) ) );
		$this->assertInstanceOf( \WP_Error::class, $late->apply_coupon( $coupon->get_code() ) );
	}

	public function test_no_coupon_when_customer_reordered_everything() {
		$id = $this->sent_reminder( array( 'completed_days' => 5 ) );
		remove_all_actions( 'woocommerce_order_status_processing' );
		$this->make_order( array( 'items' => array( array( $this->p['ghee'], 1 ), array( $this->p['honey'], 1 ) ), 'status' => 'processing', 'created_days' => 0 ) );
		reset_phpmailer_instance();
		$this->assertSame( 'cancelled', $this->sender->send_followup( $id ) );
		$this->assertCount( 0, $this->our_coupons() );
		$this->assertCount( 0, $this->sent_mails() );
	}

	public function test_reordering_one_item_keeps_followup_for_the_other() {
		$id = $this->sent_reminder( array( 'completed_days' => 5 ) );
		$this->process( $this->make_order( array( 'items' => array( array( $this->p['ghee'], 1 ) ), 'status' => 'processing', 'created_days' => 0 ) ) );
		reset_phpmailer_instance();
		$this->assertSame( 'sent', $this->sender->send_followup( $id ) );
		$body = $this->sent_mails()[0]['body'];
		$this->assertStringContainsString( 'Honey', $body );
		$this->assertStringNotContainsString( 'Pure Ghee', $body );
	}

	public function test_unsubscribed_or_disabled_means_no_coupon() {
		$id = $this->sent_reminder();
		( new Contacts() )->unsubscribe( ( new Reminders() )->find( $id )->contact_id );
		$this->assertSame( 'skipped', $this->sender->send_followup( $id ) );
		$this->assertCount( 0, $this->our_coupons() );

		$this->tear_down();
		$this->set_up();
		$id = $this->sent_reminder();
		Settings::update( array( 'followup_enabled' => false ) );
		$this->assertSame( 'skipped', $this->sender->send_followup( $id ) );
		$this->assertCount( 0, $this->our_coupons() );
	}

	public function test_failed_followup_becomes_needs_review() {
		$id = $this->sent_reminder();
		add_filter( 'pre_wp_mail', '__return_false' );
		$this->assertSame( 'needs_review', $this->sender->send_followup( $id ) );
		remove_filter( 'pre_wp_mail', '__return_false' );
		$this->assertSame( 'needs_review', ( new Reminders() )->find( $id )->followup_state );
		$this->assertSame( 'not_claimed', $this->sender->send_followup( $id ) );
	}
}
