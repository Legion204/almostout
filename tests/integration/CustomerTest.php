<?php
/**
 * Customer page: order history, products, details and the personal coupon.
 *
 * @package AlmostOut\Tests
 */

namespace AlmostOut\Tests\Integration;

use AlmostOut\Admin\CustomerCoupon;
use AlmostOut\Admin\CustomerPage;
use AlmostOut\Admin\DuePage;
use AlmostOut\Admin\DueTable;
use AlmostOut\Coupons;
use AlmostOut\Domain\ContactStatus;
use AlmostOut\Frontend\Reorder;
use AlmostOut\Repository\Contacts;
use AlmostOut\Repository\CustomerOrders;
use AlmostOut\Repository\Links;
use AlmostOut\Repository\Reminders;
use AlmostOut\Sender;
use AlmostOut\Settings;
use AlmostOut\Tests\TestCase;

/**
 * Customer page tests.
 */
class CustomerTest extends TestCase {

	const TERMS = array(
		'type'      => 'percent',
		'amount'    => '15',
		'days'      => '10',
		'min_spend' => '0',
	);

	/**
	 * Products.
	 *
	 * @var \WC_Product[]
	 */
	private $p = array();

	public function set_up() {
		parent::set_up();
		$this->p = array(
			'ghee' => $this->make_product( array( 'name' => 'Pure Ghee', 'refill_days' => 30 ) ),
			'mug'  => $this->make_product( array( 'name' => 'Clay Mug' ) ),
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		set_current_screen( 'almostout_page_almostout-due' );
	}

	public function tear_down() {
		$_GET = array();
		unset( $_SERVER['HTTP_REFERER'], $_REQUEST['_wp_http_referer'] );
		parent::tear_down();
	}

	/**
	 * Contact by email.
	 *
	 * @param string $email Email.
	 * @return object
	 */
	private function contact( $email = 'rahim@example.com' ) {
		return ( new Contacts() )->find_by_email( $email );
	}

	/**
	 * The page through the Due page's own routing.
	 *
	 * @param int   $contact_id Contact ID.
	 * @param array $args       Extra query args.
	 * @return string
	 */
	private function page( $contact_id, array $args = array() ) {
		$_GET = array( 'page' => DuePage::SLUG, 'action' => 'customer', 'contact' => (string) $contact_id ) + $args;
		ob_start();
		( new DuePage() )->render();
		return ob_get_clean();
	}

	public function test_due_list_links_to_the_customer_and_the_page_shows_everything() {
		$order = $this->make_order( array( 'items' => array( array( $this->p['ghee'], 2 ), array( $this->p['mug'], 1 ) ), 'completed_days' => 25 ) );
		$this->process( $order );
		$other = $this->make_order( array( 'email' => 'nila@example.com', 'phone' => '01811111111', 'first_name' => 'Nila', 'items' => array( array( $this->p['ghee'], 1 ) ), 'completed_days' => 25 ) );
		$this->process( $other );
		$contact = $this->contact();

		$table = new DueTable();
		$table->prepare_items();
		ob_start();
		$table->display();
		$this->assertStringContainsString( esc_url( CustomerPage::url( $contact->id ) ), ob_get_clean() );

		$html = $this->page( $contact->id );
		$this->assertStringContainsString( '<h1>Rahim</h1>', $html );
		$this->assertStringContainsString( 'rahim@example.com', $html );
		$this->assertStringContainsString( '01712345678', $html );
		$this->assertStringContainsString( 'Order #' . $order->get_id(), $html );
		$this->assertStringContainsString( 'Clay Mug', $html );
		$this->assertStringContainsString( 'No refill days set', $html );
		$this->assertStringContainsString( 'Reminder scheduled', $html );
		$this->assertStringContainsString( 'Create coupon', $html );
		$this->assertStringNotContainsString( 'Nila', $html );
		$this->assertStringNotContainsString( 'Order #' . $other->get_id(), $html );

		$this->assertStringContainsString( 'Customer not found', $this->page( 999999 ) );
	}

	public function test_order_history_figures_leave_out_unpaid_and_refunded() {
		$this->make_order( array( 'items' => array( array( $this->p['ghee'], 1 ) ), 'completed_days' => 60 ) );
		$latest = $this->make_order( array( 'items' => array( array( $this->p['ghee'], 3 ), array( $this->p['mug'], 1 ) ), 'completed_days' => 5 ) );
		$this->process( $latest );
		$this->make_order( array( 'items' => array( array( $this->p['mug'], 9 ) ), 'status' => 'cancelled', 'completed_days' => 2 ) );
		$items = $latest->get_items();
		wc_create_refund(
			array(
				'order_id'   => $latest->get_id(),
				'amount'     => 10,
				'line_items' => array( key( $items ) => array( 'qty' => 1, 'refund_total' => 10 ) ),
			)
		);

		$orders = new CustomerOrders( $this->contact() );
		$this->assertCount( 3, $orders->all() );
		$this->assertSame( 'cancelled', $orders->all()[0]->get_status() ); // Newest first.
		$this->assertCount( 2, $orders->paid() );
		$this->assertEquals( array( get_woocommerce_currency() => 40.0 ), $orders->spent() ); // 10 + 40 − 10.

		$products = array_column( $orders->products(), null, 'name' );
		$this->assertSame( 3, $products['Pure Ghee']['units'] ); // 1 + 3 − 1.
		$this->assertSame( 2, $products['Pure Ghee']['orders'] );
		$this->assertSame( 1, $products['Clay Mug']['units'] );
	}

	public function test_history_matches_account_and_phone_without_mixing_customers() {
		$user = self::factory()->user->create( array( 'role' => 'customer' ) );
		$old  = $this->make_order( array( 'email' => 'old@example.com', 'items' => array( array( $this->p['mug'], 1 ) ) ) );
		$old->set_customer_id( $user );
		$old->save();
		$new = $this->make_order( array( 'items' => array( array( $this->p['ghee'], 1 ) ) ) );
		$new->set_customer_id( $user );
		$new->save();
		$this->process( wc_get_order( $new->get_id() ) );
		$this->assertCount( 2, ( new CustomerOrders( $this->contact() ) )->all() );

		// Phone only: the order with an email and the same phone belongs to someone else.
		$phone = $this->make_order( array( 'email' => '', 'phone' => '01999888777', 'first_name' => 'Karim', 'items' => array( array( $this->p['ghee'], 1 ) ) ) );
		$this->process( $phone );
		$this->make_order( array( 'email' => 'nila@example.com', 'phone' => '01999888777', 'items' => array( array( $this->p['ghee'], 1 ) ) ) );
		$karim = ( new Contacts() )->find_phone_only( '8801999888777' );
		$found = ( new CustomerOrders( $karim ) )->all();
		$this->assertCount( 1, $found );
		$this->assertSame( $phone->get_id(), $found[0]->get_id() );
	}

	public function test_order_history_is_paged() {
		for ( $i = 1; $i <= 12; $i++ ) {
			$order = $this->make_order( array( 'items' => array( array( $this->p['ghee'], 1 ) ), 'completed_days' => $i ) );
		}
		$this->process( $order );
		$id = $this->contact()->id;
		$this->assertSame( 10, substr_count( strstr( $this->page( $id ), 'id="almostout-orders"' ), 'almostout-badge is-success' ) );
		$second = strstr( $this->page( $id, array( 'orders_page' => '2' ) ), 'id="almostout-orders"' );
		$this->assertSame( 2, substr_count( $second, 'almostout-badge is-success' ) );
		$this->assertStringContainsString( 'orders_page=1', $second );
	}

	public function test_coupon_is_restricted_attached_and_applied_by_the_reorder_link() {
		$this->process( $this->make_order( array( 'items' => array( array( $this->p['ghee'], 1 ) ), 'completed_days' => 25 ) ) );
		$contact  = $this->contact();
		$reminder = $this->reminders_for( 'rahim@example.com' )[0];

		reset_phpmailer_instance();
		$coupon = CustomerCoupon::create( $contact->id, self::TERMS );
		$this->assertInstanceOf( \WC_Coupon::class, $coupon );
		$this->assertSame( 'percent', $coupon->get_discount_type() );
		$this->assertEquals( 15, $coupon->get_amount() );
		$this->assertSame( 1, $coupon->get_usage_limit() );
		$this->assertSame( array( 'rahim@example.com' ), $coupon->get_email_restrictions() );
		$this->assertSame( (string) $coupon->get_id(), ( new Reminders() )->find( $reminder->id )->coupon_id );
		$this->assertCount( 0, $this->sent_mails() );

		$html = $this->page( $contact->id );
		$this->assertStringContainsString( strtoupper( $coupon->get_code() ), $html );
		$this->assertStringContainsString( '15% off', $html );

		$link = ( new Links() )->create( (int) $reminder->id, Links::CHANNEL_WHATSAPP, $this->utc( $reminder->due_at ) );
		wc_load_cart();
		WC()->cart->empty_cart();
		$result = ( new Reorder() )->handle( $link['token'] );
		$this->assertSame( $coupon->get_code(), $result['coupon_pending'] ); // Waits until the customer's email is entered.
		WC()->cart->empty_cart();
	}

	public function test_follow_up_offers_the_personal_coupon_unless_it_no_longer_works() {
		$this->process( $this->make_order( array( 'items' => array( array( $this->p['ghee'], 1 ) ), 'completed_days' => 25 ) ) );
		$contact = $this->contact();
		$id      = $this->reminders_for( 'rahim@example.com' )[0]->id;
		$coupon  = CustomerCoupon::create( $contact->id, self::TERMS );
		$this->assertSame( $coupon->get_id(), Coupons::for_reminder( ( new Reminders() )->find( $id ), $contact )->get_id() );

		$coupon->set_date_expires( time() - HOUR_IN_SECONDS );
		$coupon->save();
		$fresh = Coupons::for_reminder( ( new Reminders() )->find( $id ), $contact );
		$this->assertNotSame( $coupon->get_id(), $fresh->get_id() );
		$this->assertTrue( Coupons::is_usable( $fresh ) );
	}

	/**
	 * Send one customer's first reminder, with or without a personal coupon.
	 *
	 * @param string $email  Customer email.
	 * @param string $coupon none|valid|expired.
	 * @param bool   $manual Sent with "Send email now" instead of automatically.
	 * @return array{0:string,1:string} Decoded email body and coupon code.
	 */
	private function reminder_with_coupon( $email, $coupon, $manual ) {
		$this->process( $this->make_order( array( 'email' => $email, 'phone' => '', 'items' => array( array( $this->p['ghee'], 1 ) ), 'completed_days' => 25 ) ) );
		$id   = (int) $this->reminders_for( $email )[0]->id;
		$code = '';
		if ( 'none' !== $coupon ) {
			$made = CustomerCoupon::create( $this->contact( $email )->id, self::TERMS );
			$code = $made->get_code();
			if ( 'expired' === $coupon ) {
				$made->set_date_expires( time() - HOUR_IN_SECONDS );
				$made->save();
			}
		}
		WC()->mailer()->get_emails()['AlmostOut_Reminder_Email']->enabled = 'yes';
		reset_phpmailer_instance();
		$sender = new Sender();
		$this->assertSame( 'sent', $manual ? $sender->send_now( $id ) : $sender->send_reminder( $id ) );
		$mails = $this->sent_mails( 'running low' );
		$this->assertCount( 1, $mails );
		return array( quoted_printable_decode( $mails[0]['body'] ), $code );
	}

	public function test_first_reminder_shows_the_personal_coupon() {
		foreach ( array( 'by-hand@example.com' => true, 'automatic@example.com' => false ) as $email => $manual ) {
			list( $body, $code ) = $this->reminder_with_coupon( $email, 'valid', $manual );
			$this->assertStringContainsString( strtoupper( $code ), $body, $email );
			$this->assertStringContainsString( '15% off your refill', $body, $email );
		}
	}

	public function test_first_reminder_has_no_coupon_without_a_working_personal_one() {
		list( $body ) = $this->reminder_with_coupon( 'none@example.com', 'none', true );
		$this->assertStringNotContainsString( 'off your refill', $body );
		$this->assertSame( array(), Coupons::of_contact( $this->contact( 'none@example.com' )->id ) ); // None is made either.

		list( $body, $code ) = $this->reminder_with_coupon( 'expired@example.com', 'expired', true );
		$this->assertStringNotContainsString( strtoupper( $code ), strtoupper( $body ) );
		$this->assertStringNotContainsString( 'off your refill', $body );
	}

	public function test_codes_start_with_the_chosen_word_and_deleted_ones_are_still_recognised() {
		Settings::update( array( 'coupon_prefix' => 'ghee' ) );
		list( $body, $code ) = $this->reminder_with_coupon( 'prefix@example.com', 'valid', true );
		$this->assertMatchesRegularExpression( '/^ghee-[a-hj-np-z2-9]{8}$/', $code );
		$this->assertStringContainsString( strtoupper( $code ), $body );

		// Renamed since, and the coupon is gone.
		Settings::update( array( 'coupon_prefix' => 'HONEY' ) );
		( new \WC_Coupon( $code ) )->delete( true );
		$this->assertTrue( Coupons::is_ours( $code ) );
		$this->assertTrue( Coupons::is_ours( 'almostout-abcdefgh' ) );
		$this->assertFalse( Coupons::is_ours( 'other-abcdefgh' ) );
	}

	public function test_coupon_terms_are_checked() {
		$this->process( $this->make_order( array( 'items' => array( array( $this->p['ghee'], 1 ) ) ) ) );
		$id = $this->contact()->id;
		foreach ( array( array( 'amount' => '0' ), array( 'amount' => '-5' ), array( 'amount' => '101' ), array( 'amount' => 'abc' ), array( 'days' => '0' ), array( 'days' => '366' ), array( 'min_spend' => '-1' ) ) as $bad ) {
			$this->assertWPError( CustomerCoupon::create( $id, $bad + self::TERMS ), wp_json_encode( $bad ) );
		}
		$this->assertWPError( CustomerCoupon::create( 999999, self::TERMS ) );
		$this->assertSame( array(), Coupons::of_contact( $id ) );
		$fixed = CustomerCoupon::create( $id, array( 'type' => 'fixed_cart', 'amount' => '150', 'min_spend' => '500' ) + self::TERMS );
		$this->assertSame( 'fixed_cart', $fixed->get_discount_type() );
		$this->assertEquals( 500, $fixed->get_minimum_amount() );
	}

	public function test_coupon_handler_checks_capability_and_nonce() {
		$_POST = array( 'contact' => '1' );
		foreach ( array( 'customer' => 'permission', 'administrator' => 'link you followed has expired' ) as $role => $message ) {
			wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
			$_REQUEST = array( '_wpnonce' => 'invalid' );
			try {
				( new CustomerCoupon() )->handle_request();
				$this->fail( 'Expected wp_die.' );
			} catch ( \WPDieException $e ) {
				$this->assertStringContainsString( $message, $e->getMessage() );
			}
		}
		$_POST    = array();
		$_REQUEST = array();
	}

	public function test_forms_on_the_customer_page_return_to_it() {
		$list                         = admin_url( 'admin.php?page=almostout-due' );
		$_REQUEST['_wp_http_referer'] = CustomerPage::url( 7 );
		$this->assertSame( CustomerPage::url( 7 ), CustomerPage::return_url( $list ) );
		$_REQUEST['_wp_http_referer'] = $list . '&view=ready';
		$this->assertSame( $list, CustomerPage::return_url( $list ) );
	}

	public function test_unsubscribed_customer_can_get_a_coupon_but_no_email_button() {
		$this->process( $this->make_order( array( 'items' => array( array( $this->p['ghee'], 1 ) ), 'completed_days' => 40 ) ) );
		$contact = $this->contact();
		( new Contacts() )->unsubscribe( $contact->id );
		$this->assertFalse( ContactStatus::can_email( $this->contact() ) );
		$html = $this->page( $contact->id );
		$this->assertStringContainsString( 'Unsubscribed', $html );
		$this->assertStringNotContainsString( 'Send email now', $html );
		$this->assertInstanceOf( \WC_Coupon::class, CustomerCoupon::create( $contact->id, self::TERMS ) );
	}
}
