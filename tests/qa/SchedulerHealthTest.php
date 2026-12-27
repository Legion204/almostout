<?php
/**
 * QA: planned emails without a background job — how they are found, shown and recovered,
 * and recovery when Action Scheduler is unavailable, delayed or refuses a job.
 *
 * @package AlmostOut\Tests
 */

namespace AlmostOut\Tests\QA;

use AlmostOut\Admin\Dashboard;
use AlmostOut\Admin\JobRecovery;
use AlmostOut\Install;
use AlmostOut\Repository\DueList;
use AlmostOut\Repository\Reminders;
use AlmostOut\Scheduler;
use AlmostOut\Sender;
use AlmostOut\Settings;

/**
 * Scheduler health.
 */
class SchedulerHealthTest extends QaTestCase {

	public function set_up() {
		parent::set_up();
		delete_option( Install::RESTORE_JOBS_OPTION );
	}

	public function tear_down() {
		$this->action_scheduler_ready( true );
		parent::tear_down();
	}

	/**
	 * Make Action Scheduler's data store look initialised or not.
	 *
	 * @param bool $ready Ready.
	 */
	private function action_scheduler_ready( $ready ) {
		$property = new \ReflectionProperty( \ActionScheduler::class, 'data_store_initialized' );
		if ( PHP_VERSION_ID < 80100 ) {
			$property->setAccessible( true );
		}
		$property->setValue( null, $ready );
	}

	/**
	 * A planned reminder with its job.
	 *
	 * @param string $email Email.
	 * @return int Reminder ID.
	 */
	private function planned( $email = 'rahim@example.com' ) {
		$this->completed( $this->make_product( array( 'refill_days' => 30 ) ), 1, array( 'email' => $email, 'phone' => '' ) );
		$id = (int) $this->reminder( $email )->id;
		$this->assertCount( 1, $this->actions( Scheduler::HOOK_SEND, $id ) );
		return $id;
	}

	/**
	 * Remove a reminder's job but not its planned state.
	 *
	 * @param int    $id   Reminder ID.
	 * @param string $hook Hook.
	 */
	private function lose_job( $id, $hook = Scheduler::HOOK_SEND ) {
		as_unschedule_all_actions( $hook, array( $id ), Scheduler::GROUP );
		$this->age( $id );
	}

	/**
	 * Make the last change of a reminder five minutes old.
	 *
	 * @param int $id Reminder ID.
	 */
	private function age( $id ) {
		global $wpdb;
		$wpdb->update( Install::table( 'reminders' ), array( 'updated_at' => gmdate( 'Y-m-d H:i:s', time() - 5 * MINUTE_IN_SECONDS ) ), array( 'id' => $id ) );
	}

	/**
	 * Reminder IDs in the "Missing job" view.
	 *
	 * @return int[]
	 */
	private function listed() {
		return array_map( 'intval', wp_list_pluck( ( new DueList() )->query( array( 'view' => 'missing_job' ) )['rows'], 'id' ) );
	}

	/**
	 * Dashboard HTML for an administrator.
	 *
	 * @return string
	 */
	private function dashboard() {
		update_option( 'woocommerce_almostout_reminder_settings', array( 'enabled' => 'yes' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		ob_start();
		( new Dashboard() )->render();
		return ob_get_clean();
	}

	/**
	 * A sent reminder with a planned follow-up whose job is lost.
	 *
	 * @param int $followup_at Planned time.
	 * @return int Reminder ID.
	 */
	private function followup_without_job( $followup_at ) {
		Settings::update( array( 'followup_enabled' => true ) );
		$id = $this->planned();
		$this->make_due_now( $id );
		$this->assertSame( 'sent', ( new Sender() )->send_reminder( $id ) );
		( new Reminders() )->update( $id, array( 'followup_at' => gmdate( 'Y-m-d H:i:s', $followup_at ) ) );
		$this->lose_job( $id, Scheduler::HOOK_FOLLOWUP );
		return $id;
	}

	public function test_only_planned_reminders_without_a_job_are_found_and_shown() {
		$healthy = $this->planned();
		$lost    = $this->planned( 'lost@example.com' );
		$this->assertSame( array(), $this->listed() );
		$this->assertStringNotContainsString( 'no background job', $this->dashboard() );

		$this->lose_job( $lost );
		$this->assertSame( array( $lost ), $this->listed() );
		$this->assertSame( array( $lost ), ( new Reminders() )->missing_job_ids() );
		$html = $this->dashboard();
		$this->assertStringContainsString( '1 reminder is scheduled but has no background job', $html );
		$this->assertStringContainsString( 'view=missing_job', $html );
		$this->assertStringContainsString( 'value="' . JobRecovery::ACTION . '"', $html );

		// A closed reminder needs no job, and one changed seconds ago may still be getting its own.
		( new Reminders() )->update( $lost, array( 'reminder_state' => 'scheduled' ) );
		$this->assertSame( array(), $this->listed() );
		$this->age( $lost );
		( new Reminders() )->update( $healthy, array( 'status' => 'closed' ) );
		$this->lose_job( $healthy );
		$this->assertSame( array( $lost ), $this->listed() );
	}

	public function test_failed_and_cancelled_jobs_do_not_count_but_a_running_one_does() {
		global $wpdb;
		$id     = $this->planned();
		$action = $this->actions( Scheduler::HOOK_SEND, $id )[0];
		$this->age( $id );
		foreach ( array( 'failed' => 1, 'canceled' => 1, 'complete' => 1, 'in-progress' => 0, 'pending' => 0 ) as $status => $missing ) {
			$wpdb->update( $wpdb->prefix . 'actionscheduler_actions', array( 'status' => $status ), array( 'action_id' => $action ) );
			$this->assertCount( $missing, $this->listed(), $status );
		}
	}

	public function test_recovery_schedules_each_missing_job_once_at_the_planned_time() {
		$id      = $this->planned();
		$planned = $this->next_send( $id );
		$this->lose_job( $id );
		$scheduler = Scheduler::instance();
		$this->assertSame( array( 'restored' => 1, 'waiting' => 0, 'failed' => 0 ), $scheduler->recover_jobs() );
		$this->assertSame( array( 'restored' => 0, 'waiting' => 0, 'failed' => 0 ), $scheduler->recover_jobs() );
		$this->assertCount( 1, $this->actions( Scheduler::HOOK_SEND, $id ) );
		$this->assertSame( $planned, $this->next_send( $id ) );
		$this->assertCount( 0, $this->mails_to( 'rahim@example.com' ), 'nothing is emailed by the recovery itself' );
	}

	public function test_recovery_never_sends_late_or_to_customers_who_unsubscribed() {
		$overdue = $this->planned();
		$this->lose_job( $overdue );
		( new Reminders() )->update( $overdue, array( 'due_at' => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ) );
		$left = $this->planned( 'left@example.com' );
		$this->lose_job( $left );
		global $wpdb;
		$wpdb->update( Install::table( 'contacts' ), array( 'unsubscribed_at' => gmdate( 'Y-m-d H:i:s', time() + 1 ) ), array( 'id' => $this->fresh( $left )->contact_id ) );

		$this->assertSame( array( 'restored' => 0, 'waiting' => 2, 'failed' => 0 ), Scheduler::instance()->recover_jobs() );
		foreach ( array( $overdue, $left ) as $id ) {
			$this->assertSame( 'none', $this->fresh( $id )->reminder_state );
			$this->assertSame( 'open', $this->fresh( $id )->status );
			$this->assertFalse( $this->next_send( $id ) );
		}
		$this->assertSame( array(), ( new Reminders() )->missing_job_ids() );
	}

	public function test_followups_are_recovered_unless_they_are_long_overdue() {
		$at = time() + 2 * DAY_IN_SECONDS;
		$id = $this->followup_without_job( $at );
		$this->assertSame( array( $id ), $this->listed() );
		$this->assertSame( 1, Scheduler::instance()->recover_jobs()['restored'] );
		$this->assertSame( $at, $this->next_send( $id, Scheduler::HOOK_FOLLOWUP ) );
		$this->assertSame( 'sent', $this->fresh( $id )->reminder_state );

		( new Reminders() )->update( $id, array( 'followup_at' => gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS ) ) );
		$this->lose_job( $id, Scheduler::HOOK_FOLLOWUP );
		$this->assertSame( 1, Scheduler::instance()->recover_jobs()['waiting'] );
		$this->assertSame( 'none', $this->fresh( $id )->followup_state );
		$this->assertFalse( $this->next_send( $id, Scheduler::HOOK_FOLLOWUP ) );
	}

	public function test_followup_of_a_customer_found_by_the_scan_is_recovered_too() {
		$id = $this->followup_without_job( time() + DAY_IN_SECONDS );
		( new Reminders() )->update( $id, array( 'source' => 'scan' ) );
		$this->assertSame( 1, Scheduler::instance()->recover_jobs()['restored'] );
		$this->assertCount( 1, $this->actions( Scheduler::HOOK_FOLLOWUP, $id ) );
	}

	/**
	 * Regression: the running job counted as "already scheduled", so an out-of-stock retry
	 * was never created and the reminder stayed scheduled forever.
	 */
	public function test_out_of_stock_retry_gets_a_new_job_when_run_by_action_scheduler() {
		$product = $this->make_product( array( 'refill_days' => 30, 'stock_status' => 'outofstock' ) );
		$this->completed( $product, 1, array( 'completed_days' => 28 ) );
		$id    = (int) $this->reminder()->id;
		$first = $this->actions( Scheduler::HOOK_SEND, $id )[0];
		\ActionScheduler::runner()->process_action( $first, 'QA test' );

		$this->assertSame( 'complete', \ActionScheduler::store()->get_status( $first ) );
		$this->assertSame( 'scheduled', $this->fresh( $id )->reminder_state );
		$this->assertCount( 1, $this->actions( Scheduler::HOOK_SEND, $id ) );
		$this->assertEqualsWithDelta( time() + DAY_IN_SECONDS, $this->next_send( $id ), 15 );
		$this->assertSame( gmdate( 'Y-m-d H:i:s', $this->next_send( $id ) ), $this->fresh( $id )->remind_at, 'the new time is shown, not "running late"' );
	}

	public function test_activation_waits_until_action_scheduler_is_available() {
		$id = $this->planned();
		Install::deactivate();
		Install::activate();
		$this->action_scheduler_ready( false );
		$this->assertFalse( Scheduler::is_ready() );
		Scheduler::instance()->maybe_restore_jobs();
		$this->assertStringContainsString( 'Background jobs are not available', $this->dashboard() );
		$this->assertNotFalse( get_option( Install::RESTORE_JOBS_OPTION ), 'still to do' );

		$this->action_scheduler_ready( true );
		Scheduler::instance()->maybe_restore_jobs();
		Scheduler::instance()->maybe_restore_jobs();
		$this->assertCount( 1, $this->actions( Scheduler::HOOK_SEND, $id ) );
		$this->assertFalse( get_option( Install::RESTORE_JOBS_OPTION ) );
	}

	public function test_reminder_planned_while_action_scheduler_is_unavailable_is_scheduled_later() {
		$order = $this->make_order( array( 'items' => array( array( $this->make_product( array( 'refill_days' => 30 ) ), 1 ) ) ) );
		$this->action_scheduler_ready( false );
		$this->process( $order );
		$id = (int) $this->reminder()->id;
		$this->assertSame( 'scheduled', $this->fresh( $id )->reminder_state );

		$this->action_scheduler_ready( true );
		$this->assertCount( 0, $this->actions( Scheduler::HOOK_SEND, $id ) );
		Scheduler::instance()->maybe_restore_jobs();
		$this->assertCount( 1, $this->actions( Scheduler::HOOK_SEND, $id ) );
	}

	public function test_refused_jobs_are_tried_again_after_a_pause() {
		$id = $this->planned();
		Install::deactivate();
		Install::activate();
		add_filter( 'pre_as_schedule_single_action', '__return_zero' );
		Scheduler::instance()->maybe_restore_jobs();
		remove_filter( 'pre_as_schedule_single_action', '__return_zero' );
		$this->assertSame( 'scheduled', $this->fresh( $id )->reminder_state );
		$this->assertGreaterThan( time() + MINUTE_IN_SECONDS, (int) get_option( Install::RESTORE_JOBS_OPTION ) );

		Scheduler::instance()->maybe_restore_jobs();
		$this->assertCount( 0, $this->actions( Scheduler::HOOK_SEND, $id ), 'not on every request' );
		update_option( Install::RESTORE_JOBS_OPTION, time() - 1 );
		Scheduler::instance()->maybe_restore_jobs();
		$this->assertCount( 1, $this->actions( Scheduler::HOOK_SEND, $id ) );
		$this->assertFalse( get_option( Install::RESTORE_JOBS_OPTION ) );
	}

	public function test_many_reminders_are_restored_over_several_requests() {
		$id    = $this->planned();
		$row   = (array) $this->fresh( $id );
		$total = Scheduler::RESTORE_BATCH + 3;
		global $wpdb;
		unset( $row['id'] );
		for ( $i = 1; $i < $total; $i++ ) {
			$wpdb->insert( Install::table( 'reminders' ), $row );
		}
		Install::deactivate();
		Install::activate();
		Scheduler::instance()->maybe_restore_jobs();
		$this->assertCount( 3, ( new Reminders() )->missing_job_ids() );
		$this->assertSame( '1', (string) get_option( Install::RESTORE_JOBS_OPTION ), 'goes on with the next request' );
		Scheduler::instance()->maybe_restore_jobs();
		$this->assertSame( array(), ( new Reminders() )->missing_job_ids() );
		$this->assertFalse( get_option( Install::RESTORE_JOBS_OPTION ) );
		$this->assertCount( $total, as_get_scheduled_actions( array( 'hook' => Scheduler::HOOK_SEND, 'status' => 'pending', 'per_page' => 200 ), 'ids' ) );
	}

	public function test_a_reminder_handled_by_another_request_is_left_alone_and_done_later() {
		global $wpdb;
		$id = $this->planned();
		$this->lose_job( $id );
		$name = 'almostout_' . substr( md5( DB_NAME . '|' . $wpdb->prefix ), 0, 16 ) . '_c' . (int) $this->fresh( $id )->contact_id;
		$db   = mysqli_connect( DB_HOST, DB_USER, DB_PASSWORD, DB_NAME ); // phpcs:ignore WordPress.DB.RestrictedFunctions
		mysqli_query( $db, "SELECT GET_LOCK('" . mysqli_real_escape_string( $db, $name ) . "', 1)" ); // phpcs:ignore WordPress.DB.RestrictedFunctions
		try {
			$this->assertSame( 1, Scheduler::instance()->recover_jobs()['failed'] );
			$this->assertCount( 0, $this->actions( Scheduler::HOOK_SEND, $id ) );
		} finally {
			mysqli_close( $db ); // phpcs:ignore WordPress.DB.RestrictedFunctions
		}
		$this->assertSame( 1, Scheduler::instance()->recover_jobs()['restored'] );
	}

	public function test_the_button_needs_permission_and_a_nonce() {
		$id = $this->planned();
		$this->lose_job( $id );
		foreach ( array( 'editor' => true, 'administrator' => false ) as $role => $with_nonce ) {
			wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
			$_REQUEST = $with_nonce ? array( '_wpnonce' => wp_create_nonce( JobRecovery::ACTION ) ) : array();
			try {
				( new JobRecovery() )->handle_request();
				$this->fail( $role );
			} catch ( \WPDieException $e ) {
				$this->assertCount( 0, $this->actions( Scheduler::HOOK_SEND, $id ), $role );
			}
		}
		$_REQUEST = array();
	}

	public function test_messages_say_what_happened() {
		$this->assertSame( array( 'success', '2 emails are scheduled again.' ), JobRecovery::message( array( 'restored' => 2, 'waiting' => 0, 'failed' => 0 ) ) );
		$this->assertSame( 'error', JobRecovery::message( array( 'restored' => 1, 'waiting' => 0, 'failed' => 1 ) )[0] );
		$this->assertStringContainsString( 'already has', JobRecovery::message( array( 'restored' => 0, 'waiting' => 0, 'failed' => 0 ) )[1] );
	}
}
