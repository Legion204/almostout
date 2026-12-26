<?php
/**
 * QA: Action Scheduler jobs — names, groups, a job that crashes, interrupted sends, the
 * recovery sweep, busy customers and jobs for reminders that no longer exist.
 *
 * @package AlmostOut\Tests
 */

namespace AlmostOut\Tests\QA;

use AlmostOut\Admin\Review;
use AlmostOut\Repository\Events;
use AlmostOut\Repository\Reminders;
use AlmostOut\Scheduler;
use AlmostOut\Sender;
use AlmostOut\Settings;

/**
 * Background jobs.
 */
class ActionSchedulerTest extends QaTestCase {

	/**
	 * A reminder whose send job is due now.
	 *
	 * @return int Reminder ID.
	 */
	private function due_now() {
		$product = $this->make_product( array( 'refill_days' => 30 ) );
		$this->completed( $product, 1, array( 'completed_days' => 28 ) );
		$id = (int) $this->reminder()->id;
		$this->assertCount( 1, $this->actions( Scheduler::HOOK_SEND, $id ) );
		return $id;
	}

	/**
	 * Run one Action Scheduler action the way the queue runner does.
	 *
	 * @param int $action_id Action ID.
	 * @return string Final AS status.
	 */
	private function run_action( $action_id ) {
		\ActionScheduler::runner()->process_action( $action_id, 'QA test' );
		return \ActionScheduler::store()->get_status( $action_id );
	}

	/**
	 * Hold the customer's lock from a second database connection.
	 *
	 * @param int $contact_id Contact ID.
	 * @return \mysqli
	 */
	private function hold_lock( $contact_id ) {
		global $wpdb;
		$name = 'almostout_' . substr( md5( DB_NAME . '|' . $wpdb->prefix ), 0, 16 ) . '_c' . (int) $contact_id;
		$db   = mysqli_connect( DB_HOST, DB_USER, DB_PASSWORD, DB_NAME ); // phpcs:ignore WordPress.DB.RestrictedFunctions
		$this->assertSame( '1', (string) mysqli_query( $db, "SELECT GET_LOCK('" . mysqli_real_escape_string( $db, $name ) . "', 1)" )->fetch_row()[0] ); // phpcs:ignore WordPress.DB.RestrictedFunctions
		return $db;
	}

	public function test_every_job_uses_the_almostout_group_and_reminder_id_args() {
		Settings::update( array( 'followup_enabled' => true ) );
		$id = $this->due_now();
		$this->run_action( $this->actions( Scheduler::HOOK_SEND, $id )[0] );
		$this->assertSame( 'sent', $this->fresh( $id )->reminder_state );

		global $wpdb;
		$rows = $wpdb->get_results(
			"SELECT a.hook, a.args, g.slug FROM {$wpdb->prefix}actionscheduler_actions a LEFT JOIN {$wpdb->prefix}actionscheduler_groups g ON g.group_id = a.group_id WHERE a.hook LIKE 'almostout\\_%'"
		);
		$this->assertNotEmpty( $rows );
		foreach ( $rows as $row ) {
			$this->assertSame( 'almostout', $row->slug, $row->hook );
			$this->assertContains( $row->hook, array( Scheduler::HOOK_PROCESS_ORDER, Scheduler::HOOK_SEND, Scheduler::HOOK_FOLLOWUP, Scheduler::HOOK_SWEEP, Scheduler::HOOK_RECONCILE, 'almostout_scan_batch' ) );
		}
		$this->assertCount( 1, $this->actions( Scheduler::HOOK_FOLLOWUP, $id ) );
	}

	public function test_the_hourly_sweep_is_scheduled_once() {
		delete_transient( 'almostout_sweep_checked' );
		as_unschedule_all_actions( Scheduler::HOOK_SWEEP, array(), Scheduler::GROUP );
		Scheduler::instance()->ensure_sweep();
		delete_transient( 'almostout_sweep_checked' );
		Scheduler::instance()->ensure_sweep();
		$jobs = as_get_scheduled_actions( array( 'hook' => Scheduler::HOOK_SWEEP, 'status' => 'pending' ), 'ids' );
		$this->assertCount( 1, $jobs );
		$this->assertTrue( \ActionScheduler::store()->fetch_action( $jobs[0] )->get_schedule()->is_recurring() );
	}

	public function test_a_job_that_crashes_is_marked_failed_then_recovered_by_the_sweep_and_never_resent() {
		$id     = $this->due_now();
		$action = $this->actions( Scheduler::HOOK_SEND, $id )[0];
		$crash  = static function () {
			throw new \RuntimeException( 'Simulated fatal during the pre-send checks' );
		};
		add_filter( 'woocommerce_product_is_in_stock', $crash );
		$status = $this->run_action( $action );
		remove_filter( 'woocommerce_product_is_in_stock', $crash );

		$this->assertSame( 'failed', $status, 'Action Scheduler records the crash' );
		$this->assertSame( 'claimed', $this->fresh( $id )->reminder_state, 'the send was interrupted' );
		$this->assertCount( 0, $this->mails_to( 'rahim@example.com' ) );

		// The sweep leaves fresh claims alone.
		$this->assertSame( array(), ( new Sender() )->sweep() );

		// 20 minutes later the hourly sweep marks it for review.
		( new Reminders() )->update( $id, array( 'reminder_claimed_at' => gmdate( 'Y-m-d H:i:s', time() - 20 * MINUTE_IN_SECONDS ) ) );
		$this->assertSame( array( $id ), ( new Sender() )->sweep() );
		$this->assertSame( 'needs_review', $this->fresh( $id )->reminder_state );
		$this->assertContains( Events::NEEDS_REVIEW, $this->events( $id ) );

		// Nothing sends it again automatically; the owner decides.
		$this->assertSame( 'not_claimed', ( new Sender() )->send_reminder( $id ) );
		$this->assertTrue( Review::resolve( $id, 'reminder', 'not_sent' ) );
		$this->assertSame( 'cancelled', $this->fresh( $id )->reminder_state );
		$this->assertCount( 0, $this->mails_to( 'rahim@example.com' ) );
	}

	public function test_busy_customer_send_is_retried_a_minute_later() {
		$id = $this->due_now();
		as_unschedule_all_actions( Scheduler::HOOK_SEND, array( $id ), Scheduler::GROUP );
		$db = $this->hold_lock( (int) $this->fresh( $id )->contact_id );
		try {
			$this->assertSame( 'retry', ( new Sender() )->send_reminder( $id ) );
		} finally {
			mysqli_close( $db ); // phpcs:ignore WordPress.DB.RestrictedFunctions
		}
		$this->assertSame( 'scheduled', $this->fresh( $id )->reminder_state );
		$next = $this->next_send( $id );
		$this->assertEqualsWithDelta( time() + MINUTE_IN_SECONDS, $next, 15 );
		$this->assertSame( 'sent', ( new Sender() )->send_reminder( $id ), 'and goes out once the customer is free' );
	}

	public function test_busy_customer_order_processing_is_retried() {
		$product = $this->make_product( array( 'refill_days' => 30 ) );
		$order   = $this->make_order( array( 'items' => array( array( $product, 1 ) ) ) );
		$contact = ( new \AlmostOut\Repository\Contacts() )->resolve( \AlmostOut\Checkout\Consent::contact_data( $order ) );
		as_unschedule_all_actions( Scheduler::HOOK_PROCESS_ORDER );
		$db = $this->hold_lock( $contact );
		try {
			$this->process( $order );
		} finally {
			mysqli_close( $db ); // phpcs:ignore WordPress.DB.RestrictedFunctions
		}
		$this->assertSame( array(), $this->reminders_for( 'rahim@example.com' ) );
		$next = as_next_scheduled_action( Scheduler::HOOK_PROCESS_ORDER, array( $order->get_id() ), Scheduler::GROUP );
		$this->assertEqualsWithDelta( time() + MINUTE_IN_SECONDS, $next, 15 );
	}

	public function test_jobs_for_reminders_that_no_longer_exist_do_nothing() {
		$this->assertSame( 'not_claimed', ( new Sender() )->send_reminder( 999999 ) );
		$this->assertSame( 'not_claimed', ( new Sender() )->send_followup( 999999 ) );
		Scheduler::instance()->process_order( 999999 );
		$this->assertCount( 0, tests_retrieve_phpmailer_instance()->mock_sent );
	}

	public function test_a_job_queued_before_automatic_emails_were_turned_off_sends_nothing() {
		$id = $this->due_now();
		Settings::update( array( 'auto_send' => false ) );
		$this->assertSame( 'complete', $this->run_action( $this->actions( Scheduler::HOOK_SEND, $id )[0] ) );
		$this->assertSame( 'none', $this->fresh( $id )->reminder_state );
		$this->assertCount( 0, $this->mails_to( 'rahim@example.com' ) );
	}

	public function test_changing_who_gets_reminders_queues_one_reconcile_job() {
		as_unschedule_all_actions( Scheduler::HOOK_RECONCILE );
		Settings::update( array( 'consent_mode' => 'opt_out' ) );
		Settings::update( array( 'consent_mode' => 'opt_in' ) );
		Settings::update( array( 'reminder_days_before' => 5 ) );
		$this->assertCount( 1, as_get_scheduled_actions( array( 'hook' => Scheduler::HOOK_RECONCILE, 'status' => 'pending' ), 'ids' ) );
	}
}
