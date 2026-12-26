<?php
/**
 * QA: the planned follow-up follows the customer's consent and the shop's settings
 * (regressions for BUG-3 in QA-REPORT.md).
 *
 * @package AlmostOut\Tests
 */

namespace AlmostOut\Tests\QA;

use AlmostOut\Frontend\Unsubscribe;
use AlmostOut\Repository\Contacts;
use AlmostOut\Repository\Reminders;
use AlmostOut\Scheduler;
use AlmostOut\Sender;
use AlmostOut\Settings;

/**
 * Follow-up lifecycle.
 */
class FollowupLifecycleTest extends QaTestCase {

	public function set_up() {
		parent::set_up();
		Settings::update(
			array(
				'followup_enabled'    => true,
				'followup_days_after' => 5,
			)
		);
	}

	/**
	 * A sent reminder with its follow-up planned.
	 *
	 * @return int Reminder ID.
	 */
	private function sent_with_followup() {
		$product = $this->make_product( array( 'refill_days' => 30 ) );
		$this->completed( $product, 1, array( 'completed_days' => 5 ) );
		$id = (int) $this->reminder()->id;
		$this->make_due_now( $id );
		$this->assertSame( 'sent', ( new Sender() )->send_reminder( $id ) );
		$this->assertSame( 'scheduled', $this->fresh( $id )->followup_state );
		$this->assertCount( 1, $this->actions( Scheduler::HOOK_FOLLOWUP, $id ) );
		return $id;
	}

	/**
	 * Unsubscribe through the link in the email.
	 *
	 * @param int $id Reminder ID.
	 */
	private function unsubscribe( $id ) {
		$mail = $this->mails_to( 'rahim@example.com' )[0];
		$this->assertSame( 1, preg_match( '/almostout_unsubscribe=([A-Za-z0-9_-]{43})/', $mail['body'], $m ) );
		( new Unsubscribe() )->handle( 'POST', $m[1] );
		$this->assertNotEmpty( ( new Contacts() )->find( (int) $this->fresh( $id )->contact_id )->unsubscribed_at );
	}

	/**
	 * Regression for BUG-3: unsubscribing cancels the planned follow-up, so no screen shows a
	 * follow-up that will never go out.
	 */
	public function test_unsubscribing_cancels_the_planned_followup() {
		$id = $this->sent_with_followup();
		$this->unsubscribe( $id );

		$r = $this->fresh( $id );
		$this->assertSame( 'none', $r->followup_state );
		$this->assertNull( $r->followup_at );
		$this->assertSame( array(), $this->actions( Scheduler::HOOK_FOLLOWUP, $id ) );
		$this->assertCount( 1, $this->mails_to( 'rahim@example.com' ), 'only the first reminder was ever sent' );
	}

	/**
	 * Regression for BUG-3: a customer who agrees again gets the follow-up planned again, at
	 * the same time as before.
	 */
	public function test_consent_given_again_plans_the_followup_again() {
		$id     = $this->sent_with_followup();
		$before = $this->fresh( $id )->followup_at;
		$this->unsubscribe( $id );

		$contact_id = (int) $this->fresh( $id )->contact_id;
		( new Contacts() )->record_consent( $contact_id, 'manual', 'Agreed again', gmdate( 'Y-m-d H:i:s', time() + 5 ) );
		Scheduler::instance()->schedule_contact( $contact_id );

		$r = $this->fresh( $id );
		$this->assertSame( 'scheduled', $r->followup_state );
		$this->assertSame( $before, $r->followup_at );
		$this->assertCount( 1, $this->actions( Scheduler::HOOK_FOLLOWUP, $id ) );
	}

	/**
	 * Regression for BUG-3: turning automatic sending off cancels the follow-up; turning it on
	 * again plans it again.
	 */
	public function test_auto_send_off_and_on_again_plans_the_followup_again() {
		$id = $this->sent_with_followup();
		Settings::update( array( 'auto_send' => false ) );
		Scheduler::instance()->reconcile_all();
		$this->assertSame( 'none', $this->fresh( $id )->followup_state );
		$this->assertSame( array(), $this->actions( Scheduler::HOOK_FOLLOWUP, $id ) );

		Settings::update( array( 'auto_send' => true ) );
		Scheduler::instance()->reconcile_all();
		$this->assertSame( 'scheduled', $this->fresh( $id )->followup_state );
		$this->assertCount( 1, $this->actions( Scheduler::HOOK_FOLLOWUP, $id ) );
	}

	/**
	 * Regression for BUG-3: turning follow-ups off cancels planned ones (and queues the
	 * re-check); turning them on plans them again.
	 */
	public function test_followups_off_and_on_again() {
		$id = $this->sent_with_followup();
		as_unschedule_all_actions( Scheduler::HOOK_RECONCILE, array(), Scheduler::GROUP );
		Settings::update( array( 'followup_enabled' => false ) );
		$this->assertTrue( as_has_scheduled_action( Scheduler::HOOK_RECONCILE, array(), Scheduler::GROUP ), 'changing follow-ups queues the re-check' );
		Scheduler::instance()->reconcile_all();
		$this->assertSame( 'none', $this->fresh( $id )->followup_state );
		$this->assertSame( array(), $this->actions( Scheduler::HOOK_FOLLOWUP, $id ) );

		Settings::update( array( 'followup_enabled' => true ) );
		Scheduler::instance()->reconcile_all();
		$this->assertSame( 'scheduled', $this->fresh( $id )->followup_state );
		$this->assertCount( 1, $this->actions( Scheduler::HOOK_FOLLOWUP, $id ) );
	}

	/**
	 * Regression for BUG-3 (edge): a follow-up whose time passed meanwhile is never sent late.
	 */
	public function test_a_followup_whose_time_passed_is_not_planned_again() {
		$id = $this->sent_with_followup();
		Settings::update( array( 'auto_send' => false ) );
		Scheduler::instance()->reconcile_all();
		// The run-out date and the first email were 10 days ago: the follow-up was due 5 days ago.
		$ago = gmdate( 'Y-m-d H:i:s', time() - 10 * DAY_IN_SECONDS );
		( new Reminders() )->update( $id, array( 'due_at' => $ago, 'reminder_sent_at' => $ago ) );

		Settings::update( array( 'auto_send' => true ) );
		Scheduler::instance()->reconcile_all();
		$this->assertSame( 'none', $this->fresh( $id )->followup_state );
		$this->assertSame( array(), $this->actions( Scheduler::HOOK_FOLLOWUP, $id ) );
	}

	/**
	 * Regression for BUG-3 (edge): a follow-up already sent or skipped is never planned again.
	 */
	public function test_a_finished_followup_is_not_planned_again() {
		$id = $this->sent_with_followup();
		( new Reminders() )->update( $id, array( 'followup_state' => 'skipped' ) );
		as_unschedule_all_actions( Scheduler::HOOK_FOLLOWUP, array( $id ), Scheduler::GROUP );
		Scheduler::instance()->reconcile_all();
		$this->assertSame( 'skipped', $this->fresh( $id )->followup_state );
		$this->assertSame( array(), $this->actions( Scheduler::HOOK_FOLLOWUP, $id ) );
	}
}
