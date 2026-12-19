<?php
/**
 * Default mode: every customer gets reminders unless they unsubscribe.
 *
 * @package AlmostOut\Tests
 */

namespace AlmostOut\Tests\Integration;

use AlmostOut\Admin\ManualConsent;
use AlmostOut\Admin\WhatsApp;
use AlmostOut\Checkout\Consent;
use AlmostOut\Frontend\Unsubscribe;
use AlmostOut\Repository\Contacts;
use AlmostOut\Repository\Reminders;
use AlmostOut\Repository\UnsubscribeTokens;
use AlmostOut\Scan;
use AlmostOut\Scheduler;
use AlmostOut\Settings;
use AlmostOut\Tests\TestCase;

/**
 * Opt-out mode tests.
 */
class OptOutTest extends TestCase {

	/**
	 * Product.
	 *
	 * @var \WC_Product
	 */
	private $ghee;

	public function set_up() {
		parent::set_up();
		Settings::update( array( 'consent_mode' => 'opt_out' ) );
		delete_option( Scan::OPTION );
		$this->ghee = $this->make_product( array( 'name' => 'Pure Ghee', 'refill_days' => 30 ) );
	}

	/**
	 * A completed order without any box ticked, run out in 5 days.
	 *
	 * @param array $args Extra make_order args.
	 * @return \WC_Order
	 */
	private function order( array $args = array() ) {
		return $this->make_order(
			array_merge(
				array(
					'items'          => array( array( $this->ghee, 1 ) ),
					'completed_days' => 25,
					'consent'        => false,
				),
				$args
			)
		);
	}

	/**
	 * The contact.
	 *
	 * @return object
	 */
	private function contact() {
		return ( new Contacts() )->find_by_email( 'rahim@example.com' );
	}

	public function test_opt_out_is_the_default() {
		$this->assertSame( 'opt_out', Settings::defaults()['consent_mode'] );
		$this->assertSame( Settings::get( 'optout_text' ), Consent::label() );
	}

	public function test_customer_without_any_tick_gets_a_reminder() {
		$this->process( $this->order() );
		$reminder = $this->reminders_for( 'rahim@example.com' )[0];
		$this->assertSame( Reminders::STATE_SCHEDULED, $reminder->reminder_state );
		$this->assertNotFalse( $this->next_send( $reminder->id ) );
		$this->assertSame( 'none', $this->contact()->consent_status );
	}

	public function test_ticking_the_opt_out_box_unsubscribes() {
		$order = $this->order();
		( new Consent() )->apply_to_order( $order, true );
		$order->save();
		$this->assertTrue( Consent::order_has_optout( $order ) );
		$this->assertFalse( Consent::order_has_consent( $order ) );

		$this->process( $order );
		$contact = $this->contact();
		$this->assertNotEmpty( $contact->unsubscribed_at );
		$reminder = $this->reminders_for( 'rahim@example.com' )[0];
		$this->assertFalse( $this->next_send( $reminder->id ) );
		$this->assertSame( Reminders::STATE_NONE, $reminder->reminder_state );

		// A later order without the tick does not subscribe them again.
		$this->process( $this->order( array( 'completed_days' => 1 ) ) );
		foreach ( $this->reminders_for( 'rahim@example.com' ) as $row ) {
			$this->assertFalse( $this->next_send( $row->id ) );
		}
	}

	public function test_unsubscribing_cancels_the_planned_email() {
		$this->process( $this->order() );
		$reminder = $this->reminders_for( 'rahim@example.com' )[0];
		$this->assertNotFalse( $this->next_send( $reminder->id ) );

		$token = ( new UnsubscribeTokens() )->create( (int) $this->contact()->id );
		$this->assertSame( 'done', ( new Unsubscribe() )->handle( 'POST', $token ) );

		$this->assertFalse( $this->next_send( $reminder->id ) );
		$this->assertSame( Reminders::STATE_NONE, ( new Reminders() )->find( $reminder->id )->reminder_state );
		$this->assertWPError( WhatsApp::open( $reminder->id ) );
	}

	public function test_manual_consent_after_unsubscribe_brings_them_back() {
		$this->process( $this->order() );
		$contact = $this->contact();
		( new Contacts() )->unsubscribe( (int) $contact->id, gmdate( 'Y-m-d H:i:s', time() - 2 * DAY_IN_SECONDS ) );
		Scheduler::instance()->schedule_contact( (int) $contact->id );
		$reminder = $this->reminders_for( 'rahim@example.com' )[0];
		$this->assertFalse( $this->next_send( $reminder->id ) );

		$this->assertTrue( ManualConsent::record( $contact->id, wp_date( 'Y-m-d' ), 'Asked to get them again', true ) );
		$this->assertNotFalse( $this->next_send( $reminder->id ) );
	}

	public function test_old_opt_out_order_reprocessed_does_not_undo_newer_consent() {
		$order = $this->order();
		( new Consent() )->apply_to_order( $order, true );
		$order->update_meta_data( Consent::META_OPTOUT_AT, gmdate( 'Y-m-d H:i:s', time() - 10 * DAY_IN_SECONDS ) );
		$order->save();
		$this->process( $order );
		$contact = $this->contact();
		$this->assertTrue( ManualConsent::record( $contact->id, wp_date( 'Y-m-d' ), 'By phone', true ) );

		$this->process( $order ); // For example after a status change.
		$this->assertTrue( \AlmostOut\Domain\ContactStatus::can_email( $this->contact() ) );
	}

	public function test_scanned_and_overdue_reminders_are_still_never_emailed() {
		$this->order( array( 'email' => 'old@example.com' ) );
		add_filter( 'almostout_scan_batch_size', fn() => 50 );
		Scan::start();
		Scan::run_batch();
		remove_all_filters( 'almostout_scan_batch_size' );
		$scanned = $this->reminders_for( 'old@example.com' )[0];
		$this->assertSame( 'scan', $scanned->source );
		$this->assertFalse( $this->next_send( $scanned->id ) );

		$this->process( $this->order( array( 'completed_days' => 40 ) ) ); // Ran out 10 days ago.
		$overdue = $this->reminders_for( 'rahim@example.com' )[0];
		$this->assertFalse( $this->next_send( $overdue->id ) );
	}

	public function test_switching_mode_updates_unsent_reminders() {
		$this->process( $this->order() );
		$reminder = $this->reminders_for( 'rahim@example.com' )[0];
		$this->assertNotFalse( $this->next_send( $reminder->id ) );

		Settings::update( array( 'consent_mode' => 'opt_in' ) );
		$this->assertNotFalse( as_next_scheduled_action( Scheduler::HOOK_RECONCILE, array(), Scheduler::GROUP ) );
		Scheduler::instance()->reconcile_all();
		$this->assertFalse( $this->next_send( $reminder->id ) );

		Settings::update( array( 'consent_mode' => 'opt_out' ) );
		Scheduler::instance()->reconcile_all();
		$this->assertNotFalse( $this->next_send( $reminder->id ) );
	}

	public function test_email_footer_says_why() {
		$email          = WC()->mailer()->get_emails()['AlmostOut_Reminder_Email'];
		$email->enabled = 'yes';
		$data           = array(
			'recipient'       => 'rahim@example.com',
			'first_name'      => 'Rahim',
			'items'           => array(
				array(
					'name'     => 'Ghee',
					'quantity' => 1,
				),
			),
			'unsubscribe_url' => home_url( '/?u=1' ),
		);

		reset_phpmailer_instance();
		$email->trigger( $data + array( 'consented' => false ) );
		$this->assertStringContainsString( 'because you ordered these products from us', tests_retrieve_phpmailer_instance()->get_sent()->body );

		reset_phpmailer_instance();
		$email->trigger( $data + array( 'consented' => true ) );
		$this->assertStringContainsString( 'because you asked to be reminded', tests_retrieve_phpmailer_instance()->get_sent()->body );
	}
}
