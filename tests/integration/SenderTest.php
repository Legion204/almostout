<?php
/**
 * Sending: claims and needs-review (item 5), duplicate prevention, pre-send checks,
 * List-Unsubscribe headers.
 *
 * @package AlmostOut\Tests
 */

namespace AlmostOut\Tests\Integration;

use AlmostOut\Install;
use AlmostOut\Repository\Contacts;
use AlmostOut\Repository\Events;
use AlmostOut\Repository\Reminders;
use AlmostOut\Scheduler;
use AlmostOut\Sender;
use AlmostOut\Settings;
use AlmostOut\Tests\TestCase;

/**
 * Sender tests.
 */
class SenderTest extends TestCase {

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
		Settings::update( array( 'reminder_days_before' => 3 ) );
		$this->p      = array(
			'ghee'   => $this->make_product( array( 'name' => 'Pure Ghee', 'refill_days' => 30 ) ),
			'coffee' => $this->make_product( array( 'name' => 'Coffee Beans', 'refill_days' => 30 ) ),
		);
		$this->sender = new Sender();
	}

	/**
	 * Create a scheduled reminder and return its ID.
	 *
	 * @param array $order_args Order args.
	 * @return int
	 */
	private function scheduled( array $order_args = array() ) {
		$order = $this->make_order( array_merge( array( 'items' => array( array( $this->p['ghee'], 1 ), array( $this->p['coffee'], 1 ) ) ), $order_args ) );
		$this->process( $order );
		$email = isset( $order_args['email'] ) ? $order_args['email'] : 'rahim@example.com';
		$row   = $this->reminders_for( $email )[0];
		$this->assertSame( 'scheduled', $row->reminder_state );
		reset_phpmailer_instance();
		return (int) $row->id;
	}

	public function test_sends_once_with_unsubscribe_headers_and_links() {
		$id = $this->scheduled();
		$this->assertSame( 'sent', $this->sender->send_reminder( $id ) );

		$mails = $this->sent_mails();
		$this->assertCount( 1, $mails );
		$mail = $mails[0];
		$this->assertSame( 'rahim@example.com', $mail['to'][0][0] );
		$this->assertStringContainsString( 'Rahim, running low on Pure Ghee and Coffee Beans?', $mail['subject'] );
		// The mock mailer uses PHP mail(), where the headers cannot survive: they are dropped, not mangled.
		$this->assertStringNotContainsString( 'List-Unsubscribe', $mail['header'] );
		$this->assertNotFalse( get_option( \AlmostOut\Emails\ReminderEmail::HEADER_DROPPED_OPTION ) );
		$this->assertMatchesRegularExpression( '/almostout_unsubscribe=[A-Za-z0-9_-]{43}/', $mail['body'], 'Body link always present' );
		$this->assertMatchesRegularExpression( '/almostout_reorder=[A-Za-z0-9_-]{43}/', $mail['body'] );
		$this->assertStringNotContainsString( '%', $mail['subject'] );

		$row = ( new Reminders() )->find( $id );
		$this->assertSame( 'sent', $row->reminder_state );
		$this->assertNotEmpty( $row->reminder_sent_at );
		$this->assertSame( 1, Events::count( Events::EMAIL_SENT, $id ) );

		// Duplicate run (e.g. Action Scheduler retry) sends nothing.
		$this->assertSame( 'not_claimed', $this->sender->send_reminder( $id ) );
		$this->assertCount( 1, $this->sent_mails() );
	}

	public function test_list_unsubscribe_headers_sent_intact_over_smtp() {
		$id   = $this->scheduled();
		$smtp = static function ( $phpmailer ) {
			$phpmailer->Mailer = 'smtp'; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		};
		add_action( 'phpmailer_init', $smtp, 1 );
		$this->sender->send_reminder( $id );
		remove_action( 'phpmailer_init', $smtp, 1 );

		$header = $this->sent_mails()[0]['header'];
		$this->assertMatchesRegularExpression( '/List-Unsubscribe: <http[^>]*almostout_unsubscribe=[A-Za-z0-9_-]{43}>\r?\n/', $header );
		$this->assertStringContainsString( "List-Unsubscribe-Post: List-Unsubscribe=One-Click", $header );
		$this->assertDoesNotMatchRegularExpression( '/List-Unsubscribe:[^\n]*=\?us-ascii\?/', $header );
		$this->assertFalse( get_option( \AlmostOut\Emails\ReminderEmail::HEADER_DROPPED_OPTION ) );
	}

	public function test_only_one_of_two_concurrent_claims_wins() {
		$id   = $this->scheduled();
		$repo = new Reminders();
		$this->assertTrue( $repo->claim( $id ) );
		$this->assertFalse( $repo->claim( $id ) );
		$this->assertSame( 'not_claimed', $this->sender->send_reminder( $id ) );
		$this->assertCount( 0, $this->sent_mails() );
	}

	/**
	 * Item 5: an interrupted send (claimed, never finished) becomes needs_review and is never resent.
	 */
	public function test_interrupted_send_becomes_needs_review_and_is_not_resent() {
		global $wpdb;
		$id   = $this->scheduled();
		$repo = new Reminders();
		$this->assertTrue( $repo->claim( $id ) );

		$this->assertSame( array(), $this->sender->sweep(), 'Fresh claims are left alone' );

		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET reminder_claimed_at = %s WHERE id = %d', Install::table( 'reminders' ), gmdate( 'Y-m-d H:i:s', time() - 16 * MINUTE_IN_SECONDS ), $id ) );
		$this->assertSame( array( $id ), $this->sender->sweep() );
		$this->assertSame( 'needs_review', $repo->find( $id )->reminder_state );
		$this->assertSame( 1, Events::count( Events::NEEDS_REVIEW, $id ) );

		$this->assertSame( 'not_claimed', $this->sender->send_reminder( $id ) );
		Scheduler::instance()->maybe_schedule( $id );
		$this->assertSame( 'needs_review', $repo->find( $id )->reminder_state, 'Not rescheduled automatically' );
		$this->assertCount( 0, $this->sent_mails() );
	}

	public function test_interrupted_follow_up_claim_also_becomes_needs_review() {
		global $wpdb;
		$id = $this->scheduled();
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET followup_state = 'claimed', followup_claimed_at = %s WHERE id = %d", Install::table( 'reminders' ), gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ), $id ) );
		$this->assertSame( array( $id ), $this->sender->sweep() );
		$this->assertSame( 'needs_review', ( new Reminders() )->find( $id )->followup_state );
	}

	public function test_failed_send_becomes_needs_review() {
		$id = $this->scheduled();
		add_filter( 'pre_wp_mail', '__return_false' );
		$this->assertSame( 'needs_review', $this->sender->send_reminder( $id ) );
		remove_filter( 'pre_wp_mail', '__return_false' );
		$this->assertSame( 'needs_review', ( new Reminders() )->find( $id )->reminder_state );
		$this->assertSame( 1, Events::count( Events::SEND_FAILED, $id ) );
		$this->assertSame( 'not_claimed', $this->sender->send_reminder( $id ) );
	}

	public function test_unsubscribed_contact_is_skipped() {
		$id = $this->scheduled();
		( new Contacts() )->unsubscribe( ( new Reminders() )->find( $id )->contact_id );
		$this->assertSame( 'skipped', $this->sender->send_reminder( $id ) );
		$this->assertCount( 0, $this->sent_mails() );
		$this->assertSame( 'skipped', ( new Reminders() )->find( $id )->reminder_state );
	}

	public function test_disabled_email_is_skipped() {
		$id = $this->scheduled();
		$email          = WC()->mailer()->emails['AlmostOut_Reminder_Email'];
		$email->enabled = 'no';
		$this->assertSame( 'skipped', $this->sender->send_reminder( $id ) );
		$email->enabled = 'yes';
		$this->assertCount( 0, $this->sent_mails() );
	}

	public function test_order_cancelled_after_scheduling_cancels_without_hooks() {
		global $wpdb;
		$id    = $this->scheduled();
		$items = ( new Reminders() )->items( $id );
		// Change status directly in the orders table, so our status hooks do not run.
		$wpdb->update( $wpdb->prefix . 'wc_orders', array( 'status' => 'wc-cancelled' ), array( 'id' => $items[0]->order_id ) );
		wp_cache_flush();
		$this->assertSame( 'cancelled', $this->sender->send_reminder( $id ) );
		$this->assertSame( 'closed', ( new Reminders() )->find( $id )->status );
		$this->assertCount( 0, $this->sent_mails() );
	}

	public function test_bought_again_is_detected_at_send_time_and_only_that_item_dropped() {
		$id = $this->scheduled( array( 'completed_days' => 5 ) );
		// A later order for coffee whose processing job has not run yet.
		remove_all_actions( 'woocommerce_order_status_processing' );
		$this->make_order( array( 'items' => array( array( $this->p['coffee'], 1 ) ), 'status' => 'processing', 'created_days' => 0 ) );
		reset_phpmailer_instance();

		$this->assertSame( 'sent', $this->sender->send_reminder( $id ) );
		$mail = $this->sent_mails()[0];
		$this->assertStringContainsString( 'Pure Ghee', $mail['body'] );
		$this->assertStringNotContainsString( 'Coffee Beans', $mail['body'] );

		$by = array();
		foreach ( ( new Reminders() )->items( $id ) as $item ) {
			$by[ (int) $item->product_id ] = $item->status;
		}
		$this->assertSame( 'reordered', $by[ $this->p['coffee']->get_id() ] );
		$this->assertSame( 'open', $by[ $this->p['ghee']->get_id() ] );
	}

	public function test_out_of_stock_items_are_left_out() {
		$id = $this->scheduled();
		$this->p['coffee']->set_stock_status( 'outofstock' );
		$this->p['coffee']->save();
		$this->assertSame( 'sent', $this->sender->send_reminder( $id ) );
		$body = $this->sent_mails()[0]['body'];
		$this->assertStringContainsString( 'Pure Ghee', $body );
		$this->assertStringNotContainsString( 'Coffee Beans', $body );
	}

	public function test_all_out_of_stock_retries_daily_then_skips() {
		global $wpdb;
		$id = $this->scheduled();
		foreach ( $this->p as $product ) {
			$product->set_stock_status( 'outofstock' );
			$product->save();
		}
		$this->assertSame( 'retry', $this->sender->send_reminder( $id ) );
		$this->assertSame( 'scheduled', ( new Reminders() )->find( $id )->reminder_state );
		$next = $this->next_send( $id );
		$this->assertGreaterThan( time() + DAY_IN_SECONDS - 60, $next );

		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET reminder_attempts = %d WHERE id = %d', Install::table( 'reminders' ), Sender::MAX_STOCK_ATTEMPTS, $id ) );
		$this->assertSame( 'skipped', $this->sender->send_reminder( $id ) );
		$this->assertCount( 0, $this->sent_mails() );
	}

	public function test_body_and_subject_are_editable() {
		$id = $this->scheduled();
		update_option(
			'woocommerce_almostout_reminder_settings',
			array(
				'enabled' => 'yes',
				'subject' => 'Refill time for {products}',
				'heading' => 'Custom heading',
				'body'    => 'Custom body for {first_name}.',
			)
		);
		WC()->mailer()->emails['AlmostOut_Reminder_Email']->init_settings();
		$this->sender->send_reminder( $id );
		$mail = $this->sent_mails()[0];
		$this->assertSame( 'Refill time for Pure Ghee and Coffee Beans', $mail['subject'] );
		$this->assertStringContainsString( 'Custom heading', $mail['body'] );
		$this->assertStringContainsString( 'Custom body for Rahim.', $mail['body'] );
		delete_option( 'woocommerce_almostout_reminder_settings' );
		WC()->mailer()->emails['AlmostOut_Reminder_Email']->init_settings();
	}
}
