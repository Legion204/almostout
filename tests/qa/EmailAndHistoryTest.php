<?php
/**
 * QA: reminder email generation and delivery, reorder link and checkout, and the
 * reminder history (events) through a full cycle.
 *
 * @package AlmostOut\Tests
 */

namespace AlmostOut\Tests\QA;

use AlmostOut\Attribution;
use AlmostOut\Frontend\Reorder;
use AlmostOut\Frontend\Unsubscribe;
use AlmostOut\Repository\Events;
use AlmostOut\Repository\Links;
use AlmostOut\Scheduler;
use AlmostOut\Sender;
use AlmostOut\Settings;

/**
 * Email and history.
 */
class EmailAndHistoryTest extends QaTestCase {

	public function set_up() {
		parent::set_up();
		reset_phpmailer_instance();
		add_filter( 'woocommerce_set_cookie_enabled', '__return_false' );
		wc_load_cart();
		WC()->cart->empty_cart();
		WC()->session->set( Attribution::SESSION_KEY, null );
		wc_clear_notices();
		wp_set_current_user( 0 );
	}

	public function tear_down() {
		WC()->cart->empty_cart();
		remove_filter( 'woocommerce_set_cookie_enabled', '__return_false' );
		parent::tear_down();
	}

	/**
	 * A sent reminder for one product.
	 *
	 * @param string $name Product name.
	 * @return array [ reminder id, mail, product, order ]
	 */
	private function send_one( $name = 'Pure Ghee 500g' ) {
		$product = $this->make_product( array( 'name' => $name, 'refill_days' => 30 ) );
		$order   = $this->completed( $product, 2, array( 'completed_days' => 28 ) );
		$id      = (int) $this->reminder()->id;
		$this->assertSame( 'sent', ( new Sender() )->send_reminder( $id ) );
		$mails = $this->mails_to( 'rahim@example.com' );
		$this->assertCount( 1, $mails );
		return array( $id, $mails[0], $product, $order );
	}

	/**
	 * Reorder token from a mail body.
	 *
	 * @param array $mail Mail.
	 * @return string
	 */
	private function token( array $mail ) {
		$this->assertSame( 1, preg_match( '/almostout_reorder=([A-Za-z0-9_-]{43})/', $mail['body'], $m ) );
		return $m[1];
	}

	public function test_html_email_content_headers_and_plain_text_version() {
		list( , $mail ) = $this->send_one();
		$this->assertSame( 'Rahim, running low on Pure Ghee 500g?', $mail['subject'] );
		$this->assertStringContainsString( 'Content-Type: text/html', $mail['header'] );
		// List-Unsubscribe headers are only kept over SMTP (covered by SenderTest and the e2e journey).
		$this->assertMatchesRegularExpression( '/href="[^"]+almostout_unsubscribe=[A-Za-z0-9_-]{43}"/', $mail['body'] );
		$this->assertStringContainsString( 'Pure Ghee 500g', $mail['body'] );
		$this->assertMatchesRegularExpression( '/<td[^>]*>\s*2\s*<\/td>/', $mail['body'], 'quantity bought' );
		$this->assertStringContainsString( 'Reorder in one tap', $mail['body'] );
		$this->assertStringNotContainsString( '{first_name}', $mail['body'] );

		// Plain text version.
		$emails = WC()->mailer()->get_emails();
		$emails['AlmostOut_Reminder_Email']->update_option( 'email_type', 'plain' );
		$emails['AlmostOut_Reminder_Email']->email_type = 'plain'; // WooCommerce reads it when the email object is built.
		reset_phpmailer_instance();
		$product = $this->make_product( array( 'name' => 'Honey', 'refill_days' => 30 ) );
		$this->completed( $product, 1, array( 'email' => 'plain@example.com', 'completed_days' => 28 ) );
		$this->assertSame( 'sent', ( new Sender() )->send_reminder( (int) $this->reminder( 'plain@example.com' )->id ) );
		$plain = $this->mails_to( 'plain@example.com' )[0];
		$this->assertStringContainsString( 'text/plain', $plain['header'] );
		$this->assertStringContainsString( 'Honey', $plain['body'] );
		$this->assertMatchesRegularExpression( '/almostout_reorder=[A-Za-z0-9_-]{43}/', $plain['body'] );
		$this->assertStringNotContainsString( '<table', $plain['body'] );
		$emails['AlmostOut_Reminder_Email']->update_option( 'email_type', 'html' );
		$emails['AlmostOut_Reminder_Email']->email_type = 'html';
	}

	public function test_product_names_with_html_are_escaped_in_the_email() {
		list( , $mail ) = $this->send_one( 'Ghee <img src=x onerror=alert(1)> & Co' );
		$this->assertStringNotContainsString( '<img src=x', $mail['body'] );
		$this->assertStringNotContainsString( 'onerror', $mail['subject'] );
		$this->assertStringContainsString( 'Ghee', $mail['body'] );
	}

	public function test_delivery_failure_is_recorded_and_never_retried_automatically() {
		$product = $this->make_product( array( 'refill_days' => 30 ) );
		$this->completed( $product, 1, array( 'completed_days' => 28 ) );
		$id = (int) $this->reminder()->id;
		add_filter( 'pre_wp_mail', '__return_false' );
		$this->assertSame( 'needs_review', ( new Sender() )->send_reminder( $id ) );
		remove_filter( 'pre_wp_mail', '__return_false' );
		$this->assertSame( 'needs_review', $this->fresh( $id )->reminder_state );
		$this->assertSame( array( Events::SEND_FAILED ), $this->events( $id ) );
		// The job that was queued earlier finds nothing to send.
		$this->assertSame( 'not_claimed', ( new Sender() )->send_reminder( $id ) );
		$this->assertCount( 0, $this->mails_to( 'rahim@example.com' ) );
	}

	public function test_reorder_link_fills_the_cart_and_a_checkout_order_closes_the_cycle() {
		Settings::update( array( 'followup_enabled' => true ) );
		list( $id, $mail, $product ) = $this->send_one();
		$this->assertCount( 1, $this->actions( Scheduler::HOOK_FOLLOWUP, $id ) );

		$result = ( new Reorder() )->handle( $this->token( $mail ) );
		$this->assertTrue( $result['valid'] );
		$this->assertSame( wc_get_checkout_url(), $result['redirect'] );
		$contents = array_values( WC()->cart->get_cart() );
		$this->assertCount( 1, $contents );
		$this->assertSame( $product->get_id(), $contents[0]['product_id'] );
		$this->assertSame( 2, $contents[0]['quantity'] );
		$this->assertFalse( is_user_logged_in() );

		// Checkout: WooCommerce creates the order from the cart (as WC_Checkout does).
		$order = wc_create_order();
		foreach ( WC()->cart->get_cart() as $line ) {
			$order->add_product( $line['data'], $line['quantity'] );
		}
		$order->set_billing_email( 'rahim@example.com' );
		( new Attribution() )->tag_order( $order );
		$order->calculate_totals();
		$order->save();
		( new Attribution() )->after_checkout( $order );
		$order->update_status( 'processing' );
		$this->process( wc_get_order( $order->get_id() ) );

		$r = $this->fresh( $id );
		$this->assertSame( 'closed', $r->status );
		$this->assertSame( 'cancelled', $r->followup_state );
		$this->assertSame( array(), $this->actions( Scheduler::HOOK_FOLLOWUP, $id ) );
		$this->assertSame( (string) $id, (string) wc_get_order( $order->get_id() )->get_meta( Attribution::META_REMINDER ) );
	}

	public function test_history_records_each_step_once() {
		list( $id, $mail ) = $this->send_one();
		( new Reorder() )->handle( $this->token( $mail ) );
		( new Reorder() )->handle( $this->token( $mail ) ); // A second click (or a mail scanner).
		\AlmostOut\Admin\WhatsApp::open( $id );

		$this->assertSame( 1, preg_match( '/almostout_unsubscribe=([A-Za-z0-9_-]{43})/', $mail['body'], $m ) );
		( new Unsubscribe() )->handle( 'GET', $m[1] );
		$this->assertSame( array( Events::EMAIL_SENT, Events::CLICK, Events::CLICK, Events::WHATSAPP_OPENED ), $this->events( $id ), 'opening the unsubscribe page logs nothing' );
		Settings::update( array( 'consent_mode' => 'opt_in' ) );
		( new Unsubscribe() )->handle( 'POST', $m[1] );

		global $wpdb;
		$all = $wpdb->get_col( $wpdb->prepare( 'SELECT type FROM %i WHERE contact_id = %d ORDER BY id', \AlmostOut\Install::table( 'events' ), $this->fresh( $id )->contact_id ) );
		$this->assertSame( array( Events::EMAIL_SENT, Events::CLICK, Events::CLICK, Events::WHATSAPP_OPENED, Events::UNSUBSCRIBED ), $all );
		$this->assertNotEmpty( $this->fresh( $id )->reminder_sent_at );
		$this->assertNotEmpty( $this->fresh( $id )->whatsapp_opened_at );
	}

	public function test_links_are_per_channel_and_the_reminder_link_lasts_30_days_after_the_run_out_date() {
		list( $id ) = $this->send_one();
		global $wpdb;
		$links = $wpdb->get_results( $wpdb->prepare( 'SELECT channel, expires_at FROM %i WHERE reminder_id = %d', \AlmostOut\Install::table( 'links' ), $id ) );
		$this->assertCount( 1, $links );
		$this->assertSame( Links::CHANNEL_REMINDER, $links[0]->channel );
		$this->assertEqualsWithDelta( strtotime( $this->fresh( $id )->due_at . ' UTC' ) + 30 * DAY_IN_SECONDS, strtotime( $links[0]->expires_at . ' UTC' ), 2 );
	}
}
