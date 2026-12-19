<?php
/**
 * Automatic sending can be turned off; the owner sends from the Due page.
 *
 * @package AlmostOut\Tests
 */

namespace AlmostOut\Tests\Integration;

use AlmostOut\Admin\DueTable;
use AlmostOut\Admin\ManualSend;
use AlmostOut\Repository\Contacts;
use AlmostOut\Repository\Events;
use AlmostOut\Repository\Reminders;
use AlmostOut\Scan;
use AlmostOut\Scheduler;
use AlmostOut\Sender;
use AlmostOut\Settings;
use AlmostOut\Tests\TestCase;

/**
 * Manual send tests.
 */
class ManualSendTest extends TestCase {

	/**
	 * Product.
	 *
	 * @var \WC_Product
	 */
	private $ghee;

	/**
	 * Sender.
	 *
	 * @var Sender
	 */
	private $sender;

	public function set_up() {
		parent::set_up();
		delete_option( Scan::OPTION );
		$this->ghee   = $this->make_product( array( 'name' => 'Pure Ghee', 'refill_days' => 30 ) );
		$this->sender = new Sender();
		$emails = WC()->mailer()->get_emails();
		$emails['AlmostOut_Reminder_Email']->enabled = 'yes';
		$emails['AlmostOut_Followup_Email']->enabled = 'yes';
		reset_phpmailer_instance();
	}

	/**
	 * Reminder and follow-up emails captured so far.
	 *
	 * @return array
	 */
	private function almostout_mails() {
		return array_merge( $this->sent_mails( 'running low' ), $this->sent_mails( ' off your ' ) );
	}

	/**
	 * Process an order and return its reminder.
	 *
	 * @param array $args make_order args.
	 * @return object
	 */
	private function reminder( array $args = array() ) {
		$this->process( $this->make_order( array_merge( array( 'items' => array( array( $this->ghee, 1 ) ), 'completed_days' => 25 ), $args ) ) );
		$rows = $this->reminders_for( isset( $args['email'] ) ? $args['email'] : 'rahim@example.com' );
		return end( $rows );
	}

	public function test_automatic_sending_is_on_by_default() {
		$this->assertTrue( Settings::defaults()['auto_send'] );
		$this->assertNotFalse( $this->next_send( $this->reminder()->id ) );
	}

	public function test_auto_off_schedules_nothing_and_queued_jobs_do_not_send() {
		$queued = $this->reminder( array( 'email' => 'queued@example.com' ) );
		$this->assertNotFalse( $this->next_send( $queued->id ) );

		Settings::update( array( 'auto_send' => false ) );
		$this->assertNotFalse( as_next_scheduled_action( Scheduler::HOOK_RECONCILE, array(), Scheduler::GROUP ) );

		// A job queued before the switch fires anyway: nothing is sent.
		$this->assertSame( 'auto_off', $this->sender->send_reminder( $queued->id ) );
		$this->assertSame( Reminders::STATE_NONE, ( new Reminders() )->find( $queued->id )->reminder_state );
		$this->assertCount( 0, $this->almostout_mails() );

		$new = $this->reminder();
		$this->assertSame( Reminders::STATE_NONE, $new->reminder_state );
		$this->assertFalse( $this->next_send( $new->id ) );
	}

	public function test_reconcile_after_switching_off_and_on() {
		$reminder = $this->reminder();
		Settings::update( array( 'auto_send' => false ) );
		Scheduler::instance()->reconcile_all();
		$this->assertFalse( $this->next_send( $reminder->id ) );

		Settings::update( array( 'auto_send' => true ) );
		Scheduler::instance()->reconcile_all();
		$this->assertNotFalse( $this->next_send( $reminder->id ) );
	}

	public function test_manual_send_sends_once_and_never_again() {
		Settings::update( array( 'auto_send' => false ) );
		$reminder = $this->reminder();

		$this->assertSame( 'sent', $this->sender->send_now( $reminder->id ) );
		$this->assertCount( 1, $this->sent_mails( 'running low' ) );
		$row = ( new Reminders() )->find( $reminder->id );
		$this->assertSame( Reminders::STATE_SENT, $row->reminder_state );
		$this->assertSame( 1, Events::count( Events::EMAIL_SENT, $reminder->id ) );

		$again = $this->sender->send_now( $reminder->id );
		$this->assertWPError( $again );
		$this->assertCount( 1, $this->sent_mails( 'running low' ) );
	}

	public function test_manual_send_of_a_scheduled_reminder_removes_the_planned_job() {
		$reminder = $this->reminder();
		$this->assertNotFalse( $this->next_send( $reminder->id ) );
		$this->assertSame( 'sent', $this->sender->send_now( $reminder->id ) );
		$this->assertFalse( $this->next_send( $reminder->id ) );
		$this->assertSame( 'not_claimed', $this->sender->send_reminder( $reminder->id ) );
		$this->assertCount( 1, $this->sent_mails( 'running low' ) );
	}

	public function test_manual_send_never_reaches_unsubscribed_or_emailless_customers() {
		$reminder = $this->reminder();
		( new Contacts() )->unsubscribe( (int) $reminder->contact_id );
		$this->assertWPError( $this->sender->send_now( $reminder->id ) );

		$no_email = $this->reminder( array( 'email' => '', 'phone' => '01999888777' ) );
		global $wpdb;
		$no_email = $wpdb->get_row( $wpdb->prepare( 'SELECT r.* FROM %i r JOIN %i c ON c.id = r.contact_id WHERE c.email IS NULL', \AlmostOut\Install::table( 'reminders' ), \AlmostOut\Install::table( 'contacts' ) ) );
		$this->assertWPError( $this->sender->send_now( $no_email->id ) );
		$this->assertCount( 0, $this->almostout_mails() );
	}

	public function test_manual_send_works_for_scanned_and_overdue_reminders() {
		Settings::update( array( 'consent_mode' => 'opt_out' ) );
		$this->make_order( array( 'email' => 'old@example.com', 'items' => array( array( $this->ghee, 1 ) ), 'completed_days' => 25, 'consent' => false ) );
		add_filter( 'almostout_scan_batch_size', fn() => 50 );
		Scan::start();
		Scan::run_batch();
		remove_all_filters( 'almostout_scan_batch_size' );
		$scanned = $this->reminders_for( 'old@example.com' )[0];
		$this->assertSame( 'scan', $scanned->source );
		$this->assertSame( 'sent', $this->sender->send_now( $scanned->id ) );

		$overdue = $this->reminder( array( 'completed_days' => 40 ) );
		$this->assertFalse( $this->next_send( $overdue->id ) );
		$this->assertSame( 'sent', $this->sender->send_now( $overdue->id ) );
		$this->assertCount( 2, $this->sent_mails( 'running low' ) );
	}

	public function test_out_of_stock_manual_send_sends_nothing_and_can_be_retried() {
		Settings::update( array( 'auto_send' => false ) );
		$reminder = $this->reminder();
		$this->ghee->set_stock_status( 'outofstock' );
		$this->ghee->save();

		$this->assertSame( 'out_of_stock', $this->sender->send_now( $reminder->id ) );
		$this->assertSame( Reminders::STATE_NONE, ( new Reminders() )->find( $reminder->id )->reminder_state );
		$this->assertFalse( $this->next_send( $reminder->id ) );
		$this->assertCount( 0, $this->almostout_mails() );

		$this->ghee->set_stock_status( 'instock' );
		$this->ghee->save();
		$this->assertSame( 'sent', $this->sender->send_now( $reminder->id ) );
	}

	public function test_manual_follow_up_when_automatic_sending_is_off() {
		Settings::update(
			array(
				'auto_send'        => false,
				'followup_enabled' => true,
			)
		);
		$reminder = $this->reminder();
		$this->assertWPError( $this->sender->send_now( $reminder->id, 'followup' ) ); // Reminder not sent yet.

		$this->assertSame( 'sent', $this->sender->send_now( $reminder->id ) );
		$row = ( new Reminders() )->find( $reminder->id );
		$this->assertSame( Reminders::STATE_NONE, $row->followup_state ); // Not planned automatically.
		$this->assertFalse( $this->next_send( $reminder->id, Scheduler::HOOK_FOLLOWUP ) );

		$this->assertSame( 'sent', $this->sender->send_now( $reminder->id, 'followup' ) );
		$row = ( new Reminders() )->find( $reminder->id );
		$this->assertSame( Reminders::STATE_SENT, $row->followup_state );
		$this->assertNotEmpty( $row->coupon_id );
		$this->assertWPError( $this->sender->send_now( $reminder->id, 'followup' ) );
	}

	public function test_due_table_shows_send_buttons() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		set_current_screen( 'almostout_page_almostout-due' );
		Settings::update( array( 'auto_send' => false ) );
		$this->reminder();
		$this->reminder( array( 'email' => 'nila@example.com', 'phone' => '01811111111' ) );
		( new Contacts() )->unsubscribe( (int) ( new Contacts() )->find_by_email( 'nila@example.com' )->id );

		$table = new DueTable();
		$table->prepare_items();
		ob_start();
		$table->display();
		$html = ob_get_clean();

		$this->assertSame( 1, substr_count( $html, 'Send email now' ) );
		$this->assertStringContainsString( 'automatic emails are off', $html );
		$this->assertStringContainsString( 'Unsubscribed', $html );
	}

	public function test_handler_checks_capability_and_nonce() {
		$_POST    = array(
			'reminder' => '1',
			'kind'     => 'reminder',
		);
		$_REQUEST = $_POST;
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'customer' ) ) );
		try {
			( new ManualSend() )->handle_request();
			$this->fail( 'Expected wp_die.' );
		} catch ( \WPDieException $e ) {
			$this->assertStringContainsString( 'permission', $e->getMessage() );
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_POST['_wpnonce']    = 'bad';
		$_REQUEST['_wpnonce'] = 'bad';
		try {
			( new ManualSend() )->handle_request();
			$this->fail( 'Expected wp_die.' );
		} catch ( \WPDieException $e ) {
			$this->assertStringContainsString( 'link you followed has expired', $e->getMessage() );
		}
		$this->assertCount( 0, $this->almostout_mails() );
		$_POST    = array();
		$_REQUEST = array();
	}
}
