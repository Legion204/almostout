<?php
/**
 * QA: order tracking through its whole life — guest orders, repeat purchases, multiple
 * orders of the same product, refunds, cancellations, trash/restore and re-completion.
 *
 * @package AlmostOut\Tests
 */

namespace AlmostOut\Tests\QA;

use AlmostOut\Checkout\Consent;
use AlmostOut\Repository\Contacts;
use AlmostOut\Scheduler;
use AlmostOut\Settings;

/**
 * Order lifecycle.
 */
class OrderLifecycleTest extends QaTestCase {

	/**
	 * Products.
	 *
	 * @var \WC_Product[]
	 */
	private $p = array();

	public function set_up() {
		parent::set_up();
		$this->p = array(
			'ghee'  => $this->make_product( array( 'name' => 'Ghee', 'refill_days' => 30 ) ),
			'honey' => $this->make_product( array( 'name' => 'Honey', 'refill_days' => 30 ) ),
			'none'  => $this->make_product( array( 'name' => 'Spoon' ) ),
		);
	}

	public function test_status_hooks_queue_one_background_job_per_order() {
		$order = $this->make_order( array( 'items' => array( array( $this->p['ghee'], 1 ) ), 'status' => 'pending' ) );
		$order->update_status( 'processing' );
		$order->update_status( 'completed' );
		$jobs = as_get_scheduled_actions(
			array(
				'hook'   => Scheduler::HOOK_PROCESS_ORDER,
				'args'   => array( $order->get_id() ),
				'status' => 'pending',
			),
			'ids'
		);
		$this->assertCount( 1, $jobs, 'processing + completed while the job is still pending: one job' );
		$this->assertSame( array(), $this->reminders_for( 'rahim@example.com' ), 'nothing happens until the job runs' );
		$this->process( $order );
		$this->assertCount( 1, $this->reminders_for( 'rahim@example.com' ) );
	}

	public function test_processing_only_tracks_nothing_until_completed() {
		$order = $this->make_order( array( 'items' => array( array( $this->p['ghee'], 1 ) ), 'status' => 'processing' ) );
		$this->process( $order );
		$this->assertSame( array(), $this->reminders_for( 'rahim@example.com' ) );
		$order->update_status( 'completed' );
		$this->process( wc_get_order( $order->get_id() ) );
		$this->assertCount( 1, $this->reminders_for( 'rahim@example.com' ) );
	}

	public function test_on_hold_pending_and_draft_orders_are_ignored() {
		foreach ( array( 'on-hold', 'pending', 'checkout-draft' ) as $status ) {
			$order = $this->make_order( array( 'items' => array( array( $this->p['ghee'], 1 ) ), 'status' => $status ) );
			$this->process( $order );
		}
		$this->assertSame( array(), $this->reminders_for( 'rahim@example.com' ) );
	}

	public function test_guest_checkout_creates_a_contact_without_an_account_and_links_it_later() {
		Settings::update( array( 'consent_mode' => 'opt_out' ) );
		$this->completed( $this->p['ghee'], 1, array( 'consent' => false ) );
		$contact = ( new Contacts() )->find_by_email( 'rahim@example.com' );
		$this->assertSame( '0', (string) $contact->customer_id );
		$this->assertSame( 'scheduled', $this->reminder()->reminder_state, 'opt-out mode: guests get reminders too' );

		// The same person later orders with an account, typing the email differently.
		$user  = self::factory()->user->create( array( 'role' => 'customer' ) );
		$order = $this->make_order(
			array(
				'items'   => array( array( $this->p['honey'], 1 ) ),
				'email'   => 'Rahim@Example.COM',
				'consent' => false,
			)
		);
		$order->set_customer_id( $user );
		$order->save();
		$this->process( $order );

		$again = ( new Contacts() )->find_by_email( 'rahim@example.com' );
		$this->assertSame( (int) $contact->id, (int) $again->id, 'one contact per email' );
		$this->assertSame( (string) $user, (string) $again->customer_id );
	}

	public function test_guest_who_ticks_the_opt_out_box_is_tracked_but_never_emailed() {
		Settings::update( array( 'consent_mode' => 'opt_out' ) );
		$order = $this->make_order( array( 'items' => array( array( $this->p['ghee'], 1 ) ), 'consent' => false, 'status' => 'pending' ) );
		( new Consent() )->apply_to_order( $order, true );
		$order->save();
		( new Consent() )->record_on_contact( $order );
		$order->update_status( 'completed' );
		$this->process( wc_get_order( $order->get_id() ) );
		$r = $this->reminder();
		$this->assertSame( 'none', $r->reminder_state );
		$this->assertFalse( $this->next_send( (int) $r->id ) );
	}

	public function test_products_without_refill_days_are_left_out_of_a_mixed_order() {
		$order = $this->make_order( array( 'items' => array( array( $this->p['ghee'], 1 ), array( $this->p['none'], 3 ) ) ) );
		$this->process( $order );
		$items = $this->items( (int) $this->reminder()->id );
		$this->assertCount( 1, $items );
		$this->assertSame( (string) $this->p['ghee']->get_id(), (string) $items[0]->product_id );
	}

	public function test_same_product_twice_in_one_order_is_two_items_in_one_reminder() {
		$order = new \WC_Order();
		$order->set_billing_email( 'rahim@example.com' );
		$order->add_product( $this->p['ghee'], 1 );
		$order->add_product( $this->p['ghee'], 2 );
		$order->update_meta_data( Consent::META_CONSENT, 'yes' );
		$order->update_meta_data( Consent::META_DATE, gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) );
		$order->save();
		$order->set_status( 'completed' );
		$order->save();
		$this->process( $order );
		$rows = $this->reminders_for( 'rahim@example.com' );
		$items = array();
		foreach ( $rows as $r ) {
			$items = array_merge( $items, $this->items( (int) $r->id ) );
		}
		$this->assertCount( 2, $items );
		$this->assertSame( array( '1', '2' ), array_map( 'strval', wp_list_pluck( $items, 'quantity' ) ) );
	}

	public function test_a_later_order_of_the_same_product_replaces_the_earlier_cycle() {
		$first  = $this->completed( $this->p['ghee'], 1, array( 'completed_days' => 20 ) );
		$old    = $this->reminder();
		$second = $this->completed( $this->p['ghee'], 2 );

		$old = $this->fresh( (int) $old->id );
		$this->assertSame( 'closed', $old->status );
		$this->assertSame( 'bought_again', $old->close_reason );
		$this->assertFalse( $this->next_send( (int) $old->id ), 'the old send job is cancelled' );
		$this->assertSame( (string) $second->get_id(), (string) $this->items( (int) $old->id )[0]->reorder_order_id );

		$open = array_values( array_filter( $this->reminders_for( 'rahim@example.com' ), static function ( $r ) { return 'open' === $r->status; } ) );
		$this->assertCount( 1, $open );
		$item = $this->items( (int) $open[0]->id )[0];
		$this->assertSame( (string) $second->get_id(), (string) $item->order_id );
		$completed = wc_get_order( $second->get_id() )->get_date_completed()->getTimestamp();
		$this->assertEqualsWithDelta( 60, ( strtotime( $item->due_at . ' UTC' ) - $completed ) / DAY_IN_SECONDS, 0.01, 'new cycle: 30 days x 2' );
		unset( $first );
	}

	public function test_a_later_order_of_a_different_product_keeps_the_first_reminder() {
		$this->completed( $this->p['ghee'], 1, array( 'completed_days' => 2 ) );
		$first = $this->reminder();
		$this->completed( $this->p['honey'], 1 );
		$this->assertSame( 'open', $this->fresh( (int) $first->id )->status );
		$this->assertCount( 2, $this->items( (int) $first->id ), 'due within 7 days: combined into one email' );
	}

	public function test_an_unpaid_later_order_does_not_cancel_anything() {
		$this->completed( $this->p['ghee'], 1, array( 'completed_days' => 5 ) );
		$first = $this->reminder();
		foreach ( array( 'pending', 'on-hold', 'failed' ) as $status ) {
			$this->completed( $this->p['ghee'], 1, array( 'status' => $status ) );
		}
		$this->assertSame( 'open', $this->fresh( (int) $first->id )->status );
		$this->assertNotFalse( $this->next_send( (int) $first->id ) );
	}

	public function test_another_customers_order_never_cancels_this_reminder() {
		$this->completed( $this->p['ghee'], 1, array( 'completed_days' => 5 ) );
		$first = $this->reminder();
		$this->completed( $this->p['ghee'], 1, array( 'email' => 'someone@example.com', 'phone' => '01899999999' ) );
		$this->assertSame( 'open', $this->fresh( (int) $first->id )->status );
	}

	/**
	 * Status changes that end an order.
	 *
	 * @return array
	 */
	public function dead_statuses() {
		return array(
			'refunded'  => array( 'refunded' ),
			'cancelled' => array( 'cancelled' ),
			'failed'    => array( 'failed' ),
		);
	}

	/**
	 * @dataProvider dead_statuses
	 *
	 * @param string $status Status.
	 */
	public function test_ending_the_order_cancels_its_reminder_and_jobs( $status ) {
		Settings::update( array( 'followup_enabled' => true ) );
		$order = $this->completed( $this->p['ghee'] );
		$id    = (int) $this->reminder()->id;
		$order->update_status( $status );
		$r = $this->fresh( $id );
		$this->assertSame( 'closed', $r->status );
		$this->assertSame( 'cancelled', $r->reminder_state );
		$this->assertFalse( $this->next_send( $id ) );
		$this->assertSame( 'cancelled', $this->items( $id )[0]->status );
	}

	public function test_full_refund_through_woocommerce_cancels_the_reminder() {
		$order = $this->completed( $this->p['ghee'], 2 );
		$id    = (int) $this->reminder()->id;
		$items = $order->get_items();
		$line  = reset( $items );
		wc_create_refund(
			array(
				'order_id'   => $order->get_id(),
				'amount'     => $order->get_total(),
				'line_items' => array(
					$line->get_id() => array(
						'qty'          => 2,
						'refund_total' => $line->get_total(),
					),
				),
			)
		);
		$this->assertSame( 'refunded', wc_get_order( $order->get_id() )->get_status() );
		$this->assertSame( 'closed', $this->fresh( $id )->status );
		$this->assertFalse( $this->next_send( $id ) );
	}

	public function test_partial_quantity_refund_shortens_the_cycle_and_moves_the_job() {
		$order  = $this->completed( $this->p['ghee'], 3, array( 'completed_days' => 1 ) );
		$id     = (int) $this->reminder()->id;
		$before = $this->next_send( $id );
		$items  = $order->get_items();
		$line   = reset( $items );
		wc_create_refund(
			array(
				'order_id'   => $order->get_id(),
				'amount'     => 10,
				'line_items' => array(
					$line->get_id() => array(
						'qty'          => 1,
						'refund_total' => 10,
					),
				),
			)
		);
		$item      = $this->items( $id )[0];
		$completed = wc_get_order( $order->get_id() )->get_date_completed()->getTimestamp();
		$this->assertSame( '2', (string) $item->quantity );
		$this->assertEqualsWithDelta( 60, ( strtotime( $item->due_at . ' UTC' ) - $completed ) / DAY_IN_SECONDS, 0.01 );
		$after = $this->next_send( $id );
		$this->assertNotFalse( $after );
		$this->assertEqualsWithDelta( 30 * DAY_IN_SECONDS, $before - $after, 60, 'the send moved 30 days earlier' );
	}

	public function test_trashing_or_deleting_the_order_cancels_the_reminder() {
		$order = $this->completed( $this->p['ghee'] );
		$id    = (int) $this->reminder()->id;
		$order->delete( false ); // Trash.
		$this->assertSame( 'closed', $this->fresh( $id )->status, 'trash' );

		$other = $this->completed( $this->p['honey'], 1, array( 'email' => 'b@example.com' ) );
		$id2   = (int) $this->reminder( 'b@example.com' )->id;
		$other->delete( true );
		$this->assertSame( 'closed', $this->fresh( $id2 )->status, 'delete' );
	}

	/**
	 * Regression for BUG-2: an order cancelled by mistake and then completed again never got
	 * its reminder back (its items stayed "cancelled" and were skipped as duplicates).
	 */
	public function test_an_order_completed_again_after_a_cancellation_is_tracked_again() {
		$order = $this->completed( $this->p['ghee'] );
		$order->update_status( 'cancelled' );
		$this->assertSame( 'closed', $this->reminder()->status );

		$order = wc_get_order( $order->get_id() );
		$order->update_status( 'completed' );
		$this->process( wc_get_order( $order->get_id() ) );

		$open = array_values( array_filter( $this->reminders_for( 'rahim@example.com' ), static function ( $r ) { return 'open' === $r->status; } ) );
		$this->assertCount( 1, $open, 'the order has a live reminder again' );
		$this->assertNotFalse( $this->next_send( (int) $open[0]->id ) );
	}

	/**
	 * Regression for BUG-2: restoring a trashed order brings its reminder back.
	 */
	public function test_a_restored_order_is_tracked_again() {
		$order = $this->completed( $this->p['ghee'] );
		$id    = $order->get_id(); // WC_Data::delete() resets the object's ID to 0.
		$order->delete( false );
		$this->assertSame( 'closed', $this->reminder()->status );

		if ( \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$trashed = wc_get_order( $id );
			$this->assertSame( 'trash', $trashed->get_status() );
			$this->assertTrue( $trashed->untrash() );
		} else {
			// Legacy posts storage: restore the previous status, as the Orders screen does.
			add_filter( 'wp_untrash_post_status', 'wp_untrash_post_set_previous_status', 10, 3 );
			$this->assertNotFalse( wp_untrash_post( $id ) );
			remove_filter( 'wp_untrash_post_status', 'wp_untrash_post_set_previous_status', 10 );
		}
		// The owner marks it completed again if WooCommerce restored another status.
		$order = wc_get_order( $id );
		$this->assertCount( 1, $order->get_items(), 'the restored order still has its line' );
		if ( 'completed' !== $order->get_status() ) {
			$order->update_status( 'completed' );
		}
		$this->process( wc_get_order( $order->get_id() ) );

		$open = array_values( array_filter( $this->reminders_for( 'rahim@example.com' ), static function ( $r ) { return 'open' === $r->status; } ) );
		$this->assertCount( 1, $open, 'the restored order has a live reminder again' );
	}

	/**
	 * Regression for BUG-2 (edge): reopening is idempotent and keeps one item per order line.
	 */
	public function test_completing_again_twice_keeps_one_item_and_one_job() {
		$order = $this->completed( $this->p['ghee'] );
		$order->update_status( 'cancelled' );
		$order = wc_get_order( $order->get_id() );
		$order->update_status( 'completed' );
		$this->process( wc_get_order( $order->get_id() ) );
		$this->process( wc_get_order( $order->get_id() ) );
		global $wpdb;
		$items = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE order_id = %d', \AlmostOut\Install::table( 'reminder_items' ), $order->get_id() ) );
		$this->assertCount( 1, $items );
		$this->assertSame( 'open', $items[0]->status );
		$this->assertCount( 1, $this->actions( Scheduler::HOOK_SEND, (int) $items[0]->reminder_id ) );
	}

	/**
	 * Regression for BUG-2 (edge): a fully refunded order set back to completed is not tracked
	 * again, because its refund still exists.
	 */
	public function test_a_fully_refunded_order_set_to_completed_is_not_tracked_again() {
		$order = $this->completed( $this->p['ghee'], 1 );
		$items = $order->get_items();
		$line  = reset( $items );
		wc_create_refund(
			array(
				'order_id'   => $order->get_id(),
				'amount'     => $order->get_total(),
				'line_items' => array( $line->get_id() => array( 'qty' => 1, 'refund_total' => $line->get_total() ) ),
			)
		);
		$order = wc_get_order( $order->get_id() );
		$order->update_status( 'completed' );
		$this->process( wc_get_order( $order->get_id() ) );
		$open = array_filter( $this->reminders_for( 'rahim@example.com' ), static function ( $r ) { return 'open' === $r->status; } );
		$this->assertSame( array(), $open );
	}

	/**
	 * Regression for BUG-4: a repeat order closed the earlier cycle as "bought again"; when
	 * that repeat order is cancelled, the customer did not really buy again, so the earlier
	 * cycle is open again and its email planned again.
	 */
	public function test_cancelling_the_repeat_order_reopens_the_earlier_cycle() {
		$this->completed( $this->p['ghee'], 1, array( 'completed_days' => 5 ) );
		$first     = $this->reminder();
		$planned   = $this->next_send( (int) $first->id );
		$this->assertNotNull( $planned );
		$again     = $this->completed( $this->p['ghee'], 1 );
		$this->assertSame( 'closed', $this->fresh( (int) $first->id )->status );
		$this->assertSame( array(), $this->actions( Scheduler::HOOK_SEND, (int) $first->id ) );

		$again->update_status( 'cancelled' );

		$r = $this->fresh( (int) $first->id );
		$this->assertSame( 'open', $r->status );
		$this->assertNull( $r->close_reason );
		$this->assertSame( 'scheduled', $r->reminder_state );
		$this->assertSame( $planned, $this->next_send( (int) $first->id ), 'planned again at the same time' );
		$item = $this->items( (int) $first->id )[0];
		$this->assertSame( 'open', $item->status );
		$this->assertNull( $item->reorder_order_id );
		// The cancelled repeat order has nothing open of its own.
		foreach ( $this->reminders_for( 'rahim@example.com' ) as $row ) {
			if ( (int) $row->id !== (int) $first->id ) {
				$this->assertSame( 'closed', $row->status );
			}
		}
	}

	/**
	 * Regression for BUG-4: the same for a repeat order that fails, is fully refunded or is trashed.
	 *
	 * @dataProvider data_repeat_order_undone
	 * @param string $how failed|refunded|trash.
	 */
	public function test_a_failed_refunded_or_trashed_repeat_order_reopens_the_earlier_cycle( $how ) {
		$this->completed( $this->p['ghee'], 1, array( 'completed_days' => 5 ) );
		$first = $this->reminder();
		$again = $this->completed( $this->p['ghee'], 1 );
		$this->assertSame( 'closed', $this->fresh( (int) $first->id )->status );

		if ( 'refunded' === $how ) {
			wc_create_refund( array( 'order_id' => $again->get_id(), 'amount' => $again->get_total(), 'line_items' => array() ) );
			$this->assertSame( 'refunded', wc_get_order( $again->get_id() )->get_status() );
		} elseif ( 'trash' === $how ) {
			wc_get_order( $again->get_id() )->delete( false );
		} else {
			$again->update_status( $how );
		}

		$this->assertSame( 'open', $this->fresh( (int) $first->id )->status );
		$this->assertCount( 1, $this->actions( Scheduler::HOOK_SEND, (int) $first->id ) );
	}

	public function data_repeat_order_undone() {
		return array(
			'failed'   => array( 'failed' ),
			'refunded' => array( 'refunded' ),
			'trash'    => array( 'trash' ),
		);
	}

	/**
	 * Regression for BUG-4: a partial refund that gives back every unit of one product of the
	 * repeat order reopens the earlier cycle for that product only.
	 */
	public function test_refunding_one_product_of_the_repeat_order_reopens_only_that_cycle() {
		$ghee  = $this->p['ghee']->get_id();
		$honey = $this->p['honey']->get_id();
		$this->completed( $this->p['ghee'], 1, array( 'completed_days' => 5, 'items' => array( array( $this->p['ghee'], 1 ), array( $this->p['honey'], 1 ) ) ) );
		$this->completed( $this->p['ghee'], 1, array( 'completed_days' => 5, 'email' => 'karim@example.com' ) );
		$first = (int) $this->reminder()->id;
		$karim = (int) $this->reminder( 'karim@example.com' )->id;
		$state = function () use ( $first ) {
			$out = array();
			foreach ( $this->items( $first ) as $item ) {
				$out[ (int) $item->product_id ] = $item->status;
			}
			return $out;
		};
		$this->assertSame( array( $ghee => 'open', $honey => 'open' ), $state() );

		$again = $this->completed( $this->p['ghee'], 1, array( 'items' => array( array( $this->p['ghee'], 2 ), array( $this->p['honey'], 1 ) ) ) );
		$this->assertSame( array( $ghee => 'reordered', $honey => 'reordered' ), $state() );
		$this->assertSame( 'closed', $this->fresh( $first )->status );

		// Refund both units of ghee; the honey is kept, so the order stays completed.
		foreach ( $again->get_items() as $line_id => $line ) {
			if ( $line->get_product_id() === $ghee ) {
				wc_create_refund( array( 'order_id' => $again->get_id(), 'amount' => $line->get_total(), 'line_items' => array( $line_id => array( 'qty' => 2, 'refund_total' => $line->get_total() ) ) ) );
			}
		}
		$this->assertSame( 'completed', wc_get_order( $again->get_id() )->get_status() );
		$this->assertSame( array( $ghee => 'open', $honey => 'reordered' ), $state(), 'only the refunded product goes on' );
		$this->assertSame( 'open', $this->fresh( $first )->status );
		$this->assertCount( 1, $this->actions( Scheduler::HOOK_SEND, $first ) );
		$this->assertSame( 'open', $this->fresh( $karim )->status, 'another customer is never touched' );
	}

	/**
	 * Regression for BUG-4: a cycle whose time to email has passed is reopened but not emailed
	 * late; it waits on the Due page like any other overdue reminder.
	 */
	public function test_a_reopened_overdue_cycle_is_not_emailed_late() {
		$this->completed( $this->p['ghee'], 1, array( 'completed_days' => 40 ) );
		$first = $this->reminder();
		$again = $this->completed( $this->p['ghee'], 1 );
		$again->update_status( 'cancelled' );

		$r = $this->fresh( (int) $first->id );
		$this->assertSame( 'open', $r->status );
		$this->assertSame( 'none', $r->reminder_state );
		$this->assertSame( array(), $this->actions( Scheduler::HOOK_SEND, (int) $first->id ) );
	}

	/**
	 * Regression for BUG-4 (edge): cancelling, then completing the repeat order again closes
	 * the earlier cycle again; a sent reminder keeps its history when reopened.
	 */
	public function test_repeat_order_cancelled_then_completed_again_closes_the_cycle_again() {
		$this->completed( $this->p['ghee'], 1, array( 'completed_days' => 5 ) );
		$first = $this->reminder();
		$again = $this->completed( $this->p['ghee'], 1 );
		$again->update_status( 'cancelled' );
		$this->assertSame( 'open', $this->fresh( (int) $first->id )->status );

		$again = wc_get_order( $again->get_id() );
		$again->update_status( 'completed' );
		$this->process( wc_get_order( $again->get_id() ) );
		$r = $this->fresh( (int) $first->id );
		$this->assertSame( 'closed', $r->status );
		$this->assertSame( 'bought_again', $r->close_reason );
		$this->assertSame( array(), $this->actions( Scheduler::HOOK_SEND, (int) $first->id ) );
	}

	/**
	 * Regression for BUG-4 (edge): a sent reminder closed by a repeat order keeps "sent" when
	 * reopened and is never sent a second time.
	 */
	public function test_a_reopened_sent_reminder_is_not_sent_again() {
		$this->completed( $this->p['ghee'], 1, array( 'completed_days' => 5 ) );
		$first = $this->reminder();
		$this->make_due_now( (int) $first->id );
		$this->assertSame( 'sent', ( new \AlmostOut\Sender() )->send_reminder( (int) $first->id ) );
		$again = $this->completed( $this->p['ghee'], 1 );
		$again->update_status( 'cancelled' );

		$r = $this->fresh( (int) $first->id );
		$this->assertSame( 'open', $r->status );
		$this->assertSame( 'sent', $r->reminder_state );
		$this->assertSame( array(), $this->actions( Scheduler::HOOK_SEND, (int) $first->id ) );
		$this->assertCount( 1, $this->mails_to( 'rahim@example.com' ) );
	}
}
