<?php
/**
 * Scheduling, grouping, duplicate prevention, cancellation, bought-again (item 8),
 * never adding to sent reminders (item 9), late consent (item 11).
 *
 * @package AlmostOut\Tests
 */

namespace AlmostOut\Tests\Integration;

use AlmostOut\Checkout\Consent;
use AlmostOut\Repository\Contacts;
use AlmostOut\Repository\Reminders;
use AlmostOut\Scheduler;
use AlmostOut\Settings;
use AlmostOut\Tests\TestCase;

/**
 * Scheduler tests.
 */
class SchedulerTest extends TestCase {

	/**
	 * Products.
	 *
	 * @var \WC_Product[]
	 */
	private $p = array();

	public function set_up() {
		parent::set_up();
		Settings::update(
			array(
				'reminder_days_before' => 3,
				'group_window_days'    => 7,
			)
		);
		$this->p = array(
			'ghee'   => $this->make_product( array( 'name' => 'Ghee', 'refill_days' => 30 ) ),
			'honey'  => $this->make_product( array( 'name' => 'Honey', 'refill_days' => 20 ) ),
			'coffee' => $this->make_product( array( 'name' => 'Coffee', 'refill_days' => 14 ) ),
			'serum'  => $this->make_product( array( 'name' => 'Serum', 'refill_days' => 45 ) ),
			'rice'   => $this->make_product( array( 'name' => 'Rice' ) ),
		);
	}

	public function test_due_date_and_schedule_three_days_before() {
		$order = $this->make_order( array( 'items' => array( array( $this->p['ghee'], 2 ) ), 'completed_days' => 10 ) );
		$this->process( $order );

		$rows = $this->reminders_for( 'rahim@example.com' );
		$this->assertCount( 1, $rows );
		$expected_due = $order->get_date_completed()->getTimestamp() + 60 * DAY_IN_SECONDS;
		$this->assertSame( gmdate( 'Y-m-d H:i:s', $expected_due ), $rows[0]->due_at );
		$this->assertSame( 'scheduled', $rows[0]->reminder_state );
		$this->assertSame( $expected_due - 3 * DAY_IN_SECONDS, $this->next_send( $rows[0]->id ) );
	}

	public function test_store_timezone_is_used_for_day_maths() {
		update_option( 'timezone_string', 'Asia/Dhaka' );
		$order = $this->make_order( array( 'items' => array( array( $this->p['ghee'], 1 ) ), 'completed_days' => 1 ) );
		$this->process( $order );
		$row = $this->reminders_for( 'rahim@example.com' )[0];
		// Dhaka has no DST, so 30 local days is exactly 30 x 24h.
		$this->assertSame( gmdate( 'Y-m-d H:i:s', $order->get_date_completed()->getTimestamp() + 30 * DAY_IN_SECONDS ), $row->due_at );
		update_option( 'timezone_string', '' );
	}

	public function test_processing_twice_creates_one_item_and_one_action() {
		$order = $this->make_order( array( 'items' => array( array( $this->p['ghee'], 1 ) ), 'completed_days' => 1 ) );
		$this->process( $order );
		$this->process( $order );
		do_action( 'woocommerce_order_status_completed', $order->get_id() );
		$this->process( $order );

		$rows = $this->reminders_for( 'rahim@example.com' );
		$this->assertCount( 1, $rows );
		$this->assertCount( 1, ( new Reminders() )->items( $rows[0]->id ) );
		$actions = as_get_scheduled_actions(
			array(
				'hook'   => Scheduler::HOOK_SEND,
				'args'   => array( (int) $rows[0]->id ),
				'status' => \ActionScheduler_Store::STATUS_PENDING,
			),
			'ids'
		);
		$this->assertCount( 1, $actions );
	}

	public function test_products_without_refill_days_are_ignored() {
		$order = $this->make_order( array( 'items' => array( array( $this->p['rice'], 3 ) ) ) );
		$this->process( $order );
		$this->assertCount( 0, $this->reminders_for( 'rahim@example.com' ) );
	}

	public function test_no_consent_creates_item_but_never_schedules() {
		$order = $this->make_order( array( 'items' => array( array( $this->p['ghee'], 1 ) ), 'consent' => false ) );
		$this->process( $order );
		$row = $this->reminders_for( 'rahim@example.com' )[0];
		$this->assertSame( 'none', $row->reminder_state );
		$this->assertFalse( $this->next_send( $row->id ) );
	}

	public function test_order_without_email_is_tracked_but_not_scheduled() {
		global $wpdb;
		$order = $this->make_order( array( 'items' => array( array( $this->p['ghee'], 1 ) ), 'email' => '' ) );
		$this->process( $order );
		$items = ( new Reminders() )->items_for_order( $order->get_id() );
		$this->assertCount( 1, $items );
		$reminder = ( new Reminders() )->find( $items[0]->reminder_id );
		$this->assertSame( 'none', $reminder->reminder_state );
		$this->assertNull( ( new Contacts() )->find( $reminder->contact_id )->email );
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE reminder_state = 'no_email'", \AlmostOut\Install::table( 'reminders' ) ) ) );
	}

	public function test_overdue_is_never_scheduled_in_the_past() {
		$order = $this->make_order( array( 'items' => array( array( $this->p['coffee'], 1 ) ), 'completed_days' => 20 ) );
		$this->process( $order );
		$row = $this->reminders_for( 'rahim@example.com' )[0];
		$this->assertSame( 'none', $row->reminder_state );
		$this->assertFalse( $this->next_send( $row->id ) );
	}

	public function test_reminder_window_passed_but_not_due_is_scheduled_now() {
		// Coffee 14 days, completed 13 days ago: due tomorrow, remind time (3 days before) already passed.
		$order = $this->make_order( array( 'items' => array( array( $this->p['coffee'], 1 ) ), 'completed_days' => 13 ) );
		$this->process( $order );
		$row  = $this->reminders_for( 'rahim@example.com' )[0];
		$next = $this->next_send( $row->id );
		$this->assertNotFalse( $next );
		$this->assertGreaterThanOrEqual( time() - 5, $next );
		$this->assertLessThanOrEqual( time() + 5, $next );
	}

	public function test_items_due_close_together_share_one_reminder() {
		// Honey 20d and coffee 14d from the same order: 6 days apart (window 7).
		$order = $this->make_order( array( 'items' => array( array( $this->p['honey'], 1 ), array( $this->p['coffee'], 1 ) ) ) );
		$this->process( $order );
		$rows = $this->reminders_for( 'rahim@example.com' );
		$this->assertCount( 1, $rows );
		$this->assertCount( 2, ( new Reminders() )->items( $rows[0]->id ) );
		$this->assertSame( gmdate( 'Y-m-d H:i:s', $order->get_date_completed()->getTimestamp() + 14 * DAY_IN_SECONDS ), $rows[0]->due_at, 'Reminder due = earliest item' );
	}

	public function test_items_due_far_apart_get_separate_reminders() {
		$order = $this->make_order( array( 'items' => array( array( $this->p['coffee'], 1 ), array( $this->p['serum'], 1 ) ) ) );
		$this->process( $order );
		$this->assertCount( 2, $this->reminders_for( 'rahim@example.com' ) );
	}

	public function test_items_from_two_orders_are_combined() {
		$a = $this->make_order( array( 'items' => array( array( $this->p['ghee'], 1 ) ), 'completed_days' => 5 ) );
		$b = $this->make_order( array( 'items' => array( array( $this->p['honey'], 1 ) ), 'completed_days' => 0 ) );
		$this->process( $a );
		$this->process( $b );
		$rows = $this->reminders_for( 'rahim@example.com' );
		$this->assertCount( 1, $rows );
		$this->assertCount( 2, ( new Reminders() )->items( $rows[0]->id ) );
	}

	/**
	 * Item 9: never add items to a reminder that has already been sent (or is being sent).
	 */
	public function test_items_are_never_added_to_a_sent_or_claimed_reminder() {
		$repo = new Reminders();
		$a    = $this->make_order( array( 'items' => array( array( $this->p['ghee'], 1 ) ), 'completed_days' => 5 ) );
		$this->process( $a );
		$first = $this->reminders_for( 'rahim@example.com' )[0];

		$this->assertTrue( $repo->claim( (int) $first->id ) );
		$b = $this->make_order( array( 'items' => array( array( $this->p['honey'], 1 ) ), 'completed_days' => 0 ) );
		$this->process( $b );
		$rows = $this->reminders_for( 'rahim@example.com' );
		$this->assertCount( 2, $rows, 'Claimed reminder not reused' );
		$this->assertCount( 1, $repo->items( $first->id ) );

		$repo->transition_from_claimed( (int) $first->id, 'reminder', 'sent' );
		$c = $this->make_order( array( 'items' => array( array( $this->p['coffee'], 2 ) ), 'completed_days' => 3 ) );
		$this->process( $c );
		$this->assertCount( 1, $repo->items( $first->id ), 'Sent reminder never gains items' );
	}

	public function test_refunded_or_cancelled_order_cancels_its_reminder() {
		foreach ( array( 'refunded', 'cancelled' ) as $i => $status ) {
			$email = "c{$i}@example.com";
			$order = $this->make_order( array( 'items' => array( array( $this->p['ghee'], 1 ) ), 'email' => $email ) );
			$this->process( $order );
			$row = $this->reminders_for( $email )[0];
			$this->assertNotFalse( $this->next_send( $row->id ) );

			$order->update_status( $status );
			$row = $this->reminders_for( $email )[0];
			$this->assertSame( 'closed', $row->status, $status );
			$this->assertSame( 'cancelled', $row->reminder_state, $status );
			$this->assertFalse( $this->next_send( $row->id ), $status );
		}
	}

	public function test_partial_refund_cancels_only_the_refunded_item() {
		$order = $this->make_order( array( 'items' => array( array( $this->p['honey'], 1 ), array( $this->p['coffee'], 1 ) ) ) );
		$this->process( $order );
		$items = array_values( $order->get_items() );
		wc_create_refund(
			array(
				'order_id'   => $order->get_id(),
				'amount'     => $items[1]->get_total(),
				'line_items' => array(
					$items[1]->get_id() => array(
						'qty'          => 1,
						'refund_total' => $items[1]->get_total(),
					),
				),
			)
		);
		$row  = $this->reminders_for( 'rahim@example.com' )[0];
		$open = ( new Reminders() )->items( $row->id, 'open' );
		$this->assertCount( 1, $open );
		$this->assertSame( (string) $this->p['honey']->get_id(), $open[0]->product_id );
		$this->assertSame( 'open', ( new Reminders() )->find( $row->id )->status );
	}

	/**
	 * Item 8: buying one item again cancels only that item.
	 */
	public function test_buying_one_item_again_cancels_only_that_item() {
		$repo  = new Reminders();
		$first = $this->make_order( array( 'items' => array( array( $this->p['honey'], 1 ), array( $this->p['coffee'], 1 ) ), 'completed_days' => 5 ) );
		$this->process( $first );
		$reminder = $this->reminders_for( 'rahim@example.com' )[0];
		$this->assertCount( 2, $repo->items( $reminder->id, 'open' ) );

		// Customer buys coffee again (processing is enough).
		$again = $this->make_order( array( 'items' => array( array( $this->p['coffee'], 1 ) ), 'status' => 'processing', 'created_days' => 0 ) );
		$this->process( $again );

		$items = $repo->items( $reminder->id );
		$by    = array();
		foreach ( $items as $item ) {
			$by[ (int) $item->product_id ] = $item;
		}
		$this->assertSame( 'reordered', $by[ $this->p['coffee']->get_id() ]->status );
		$this->assertSame( (string) $again->get_id(), $by[ $this->p['coffee']->get_id() ]->reorder_order_id );
		$this->assertSame( 'open', $by[ $this->p['honey']->get_id() ]->status );

		$reminder = $repo->find( $reminder->id );
		$this->assertSame( 'open', $reminder->status, 'Combined reminder stays open' );
		$this->assertSame( 'scheduled', $reminder->reminder_state );
		$this->assertSame( $by[ $this->p['honey']->get_id() ]->due_at, $reminder->due_at, 'Due date moves to remaining item' );
		$this->assertNotFalse( $this->next_send( $reminder->id ) );
	}

	public function test_buying_the_only_item_again_closes_the_reminder() {
		$first = $this->make_order( array( 'items' => array( array( $this->p['ghee'], 1 ) ), 'completed_days' => 5 ) );
		$this->process( $first );
		$id = (int) $this->reminders_for( 'rahim@example.com' )[0]->id;

		$again = $this->make_order( array( 'items' => array( array( $this->p['ghee'], 1 ) ), 'completed_days' => 0, 'created_days' => 0 ) );
		$this->process( $again );

		$this->assertSame( 'closed', ( new Reminders() )->find( $id )->status );
		$this->assertFalse( $this->next_send( $id ) );
	}

	/**
	 * Item 10: an unticked box on a later order does not withdraw earlier consent.
	 */
	public function test_later_order_without_consent_keeps_earlier_consent() {
		$a = $this->make_order( array( 'items' => array( array( $this->p['ghee'], 1 ) ), 'completed_days' => 2 ) );
		$this->process( $a );
		$b = $this->make_order( array( 'items' => array( array( $this->p['serum'], 1 ) ), 'consent' => false ) );
		$this->process( $b );

		$contact = ( new Contacts() )->find_by_email( 'rahim@example.com' );
		$this->assertTrue( \AlmostOut\Domain\ContactStatus::can_email( $contact ) );
		foreach ( $this->reminders_for( 'rahim@example.com' ) as $row ) {
			$this->assertSame( 'scheduled', $row->reminder_state );
		}
	}

	/**
	 * Item 11: consent recorded later never schedules overdue items automatically.
	 */
	public function test_late_consent_schedules_future_items_only() {
		$overdue = $this->make_order( array( 'items' => array( array( $this->p['coffee'], 1 ) ), 'completed_days' => 20, 'consent' => false ) );
		$future  = $this->make_order( array( 'items' => array( array( $this->p['serum'], 1 ) ), 'completed_days' => 1, 'consent' => false ) );
		$this->process( $overdue );
		$this->process( $future );
		foreach ( $this->reminders_for( 'rahim@example.com' ) as $row ) {
			$this->assertSame( 'none', $row->reminder_state );
		}

		// A later checkout with the box ticked.
		$later = $this->make_order( array( 'items' => array( array( $this->p['rice'], 1 ) ), 'consent' => true, 'consent_date' => current_time( 'mysql', true ) ) );
		$this->process( $later );

		$states = array();
		foreach ( $this->reminders_for( 'rahim@example.com' ) as $row ) {
			$states[ strtotime( $row->due_at . ' UTC' ) < time() ? 'overdue' : 'future' ] = $row->reminder_state;
		}
		$this->assertSame( 'none', $states['overdue'] );
		$this->assertSame( 'scheduled', $states['future'] );
	}

	public function test_older_order_consent_does_not_override_a_later_unsubscribe() {
		$contacts = new Contacts();
		$id       = $contacts->resolve( array( 'email' => 'rahim@example.com' ) );
		$contacts->unsubscribe( $id );
		$order = $this->make_order(
			array(
				'items'        => array( array( $this->p['ghee'], 1 ) ),
				'consent_date' => gmdate( 'Y-m-d H:i:s', time() - 10 * DAY_IN_SECONDS ),
			)
		);
		$this->assertFalse( Consent::sync_from_order( $order, $id ) );
		$this->assertFalse( \AlmostOut\Domain\ContactStatus::can_email( $contacts->find( $id ) ) );
	}
}
