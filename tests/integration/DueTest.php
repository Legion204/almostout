<?php
/**
 * Stage D: past-order scan, Due for refill list, WhatsApp button, manual consent.
 *
 * @package AlmostOut\Tests
 */

namespace AlmostOut\Tests\Integration;

use AlmostOut\Admin\DueTable;
use AlmostOut\Admin\ManualConsent;
use AlmostOut\Admin\WhatsApp;
use AlmostOut\Install;
use AlmostOut\Repository\Contacts;
use AlmostOut\Repository\DueList;
use AlmostOut\Repository\Events;
use AlmostOut\Repository\Links;
use AlmostOut\Repository\Reminders;
use AlmostOut\Scan;
use AlmostOut\Scheduler;
use AlmostOut\Sender;
use AlmostOut\Settings;
use AlmostOut\Tests\TestCase;

/**
 * Due page tests.
 */
class DueTest extends TestCase {

	/**
	 * Products.
	 *
	 * @var \WC_Product[]
	 */
	private $p = array();

	public function set_up() {
		parent::set_up();
		delete_option( Scan::OPTION );
		$this->p = array(
			'ghee'   => $this->make_product( array( 'name' => 'Pure Ghee', 'refill_days' => 30 ) ),
			'honey'  => $this->make_product( array( 'name' => 'Honey', 'refill_days' => 30 ) ),
			'coffee' => $this->make_product( array( 'name' => 'Coffee', 'refill_days' => 5 ) ),
		);
		Settings::update( array( 'group_window_days' => 7 ) );
	}

	public function tear_down() {
		remove_all_filters( 'almostout_scan_batch_size' );
		parent::tear_down();
	}

	/**
	 * Run the scan to the end, one order per batch.
	 *
	 * @return array Final state.
	 */
	private function run_scan() {
		add_filter( 'almostout_scan_batch_size', fn() => 1 );
		$this->assertTrue( Scan::start() );
		for ( $i = 0; $i < 50 && Scan::is_running(); $i++ ) {
			Scan::run_batch();
		}
		return Scan::state();
	}

	/**
	 * Open items of a contact.
	 *
	 * @param string $email Email.
	 * @return object[]
	 */
	private function items_for( $email ) {
		global $wpdb;
		$contact = ( new Contacts() )->find_by_email( $email );
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE contact_id = %d ORDER BY order_created_at', Install::table( 'reminder_items' ), $contact->id ) );
	}

	public function test_scan_finds_last_180_days_without_consent_or_emails() {
		$this->make_order( array( 'items' => array( array( $this->p['ghee'], 1 ) ), 'completed_days' => 40 ) );   // Due 10 days ago.
		$this->make_order( array( 'items' => array( array( $this->p['honey'], 1 ) ), 'completed_days' => 10 ) );  // Due in 20 days.
		$this->make_order( array( 'items' => array( array( $this->p['coffee'], 1 ) ), 'completed_days' => 200 ) ); // Too old.

		$state = $this->run_scan();

		$this->assertSame( 'done', $state['status'] );
		$this->assertSame( 2, $state['orders'] );
		$this->assertSame( 2, $state['items'] );

		$reminders = $this->reminders_for( 'rahim@example.com' );
		$this->assertCount( 2, $reminders );
		foreach ( $reminders as $reminder ) {
			$this->assertSame( 'scan', $reminder->source );
			$this->assertSame( Reminders::STATE_NONE, $reminder->reminder_state );
			$this->assertFalse( $this->next_send( $reminder->id ) );
			$this->assertFalse( Scheduler::instance()->maybe_schedule( (int) $reminder->id ) );
		}
		// The ticked box on an old order is not taken as consent.
		$contact = ( new Contacts() )->find_by_email( 'rahim@example.com' );
		$this->assertSame( 'none', $contact->consent_status );
		$this->assertCount( 0, $this->sent_mails( 'running low' ) );
	}

	public function test_scan_is_idempotent_and_later_orders_close_earlier_items() {
		$this->make_order( array( 'items' => array( array( $this->p['ghee'], 1 ) ), 'completed_days' => 100 ) );
		$this->make_order( array( 'items' => array( array( $this->p['ghee'], 1 ) ), 'completed_days' => 20 ) );

		$this->run_scan();
		$items = $this->items_for( 'rahim@example.com' );
		$this->assertCount( 2, $items );
		$this->assertSame( 'reordered', $items[0]->status );
		$this->assertSame( 'open', $items[1]->status );

		$state = $this->run_scan();
		$this->assertSame( 0, $state['items'] );
		$this->assertCount( 2, $this->items_for( 'rahim@example.com' ) );
	}

	public function test_live_items_never_join_a_scanned_reminder() {
		$this->make_order( array( 'items' => array( array( $this->p['ghee'], 1 ) ), 'completed_days' => 25 ) ); // Due in 5 days.
		$this->run_scan();

		$live = $this->make_order( array( 'items' => array( array( $this->p['coffee'], 1 ) ) ) ); // Due in 5 days.
		$this->process( $live );

		$reminders = $this->reminders_for( 'rahim@example.com' );
		$this->assertCount( 2, $reminders );
		$this->assertSame( 'scan', $reminders[0]->source );
		$this->assertSame( 'live', $reminders[1]->source );
		$this->assertFalse( $this->next_send( $reminders[0]->id ) );
		$this->assertNotFalse( $this->next_send( $reminders[1]->id ) );
		$this->assertSame( 'checkout', ( new Contacts() )->find_by_email( 'rahim@example.com' )->consent_status );
	}

	public function test_manual_consent_validation_and_scheduling() {
		$this->process( $this->make_order( array( 'items' => array( array( $this->p['ghee'], 1 ) ), 'completed_days' => 25, 'consent' => false ) ) );  // Due in 5 days.
		$this->process( $this->make_order( array( 'items' => array( array( $this->p['honey'], 1 ) ), 'completed_days' => 40, 'consent' => false ) ) ); // Due 10 days ago.
		$contact = ( new Contacts() )->find_by_email( 'rahim@example.com' );
		$today   = wp_date( 'Y-m-d' );

		$this->assertWPError( ManualConsent::record( $contact->id, $today, 'By phone', false ) );
		$this->assertWPError( ManualConsent::record( $contact->id, $today, '   ', true ) );
		$this->assertWPError( ManualConsent::record( $contact->id, wp_date( 'Y-m-d', time() + 2 * DAY_IN_SECONDS ), 'By phone', true ) );
		$this->assertWPError( ManualConsent::record( $contact->id, '2026-02-31', 'By phone', true ) );
		$this->assertWPError( ManualConsent::record( 999999, $today, 'By phone', true ) );

		// Unsubscribed two days ago: an older consent date is refused.
		global $wpdb;
		$wpdb->update( Install::table( 'contacts' ), array( 'unsubscribed_at' => gmdate( 'Y-m-d H:i:s', time() - 2 * DAY_IN_SECONDS ) ), array( 'id' => $contact->id ) );
		$this->assertWPError( ManualConsent::record( $contact->id, wp_date( 'Y-m-d', time() - 3 * DAY_IN_SECONDS ), 'By phone', true ) );

		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->assertTrue( ManualConsent::record( $contact->id, $today, 'Agreed by phone', true, $admin ) );

		$contact = ( new Contacts() )->find( $contact->id );
		$this->assertSame( 'manual', $contact->consent_status );
		$this->assertSame( 'Agreed by phone', $contact->consent_note );
		$this->assertStringContainsString( get_userdata( $admin )->user_login, $contact->consent_text );
		$this->assertTrue( \AlmostOut\Domain\ContactStatus::can_email( $contact ) );

		$reminders = $this->reminders_for( 'rahim@example.com' );
		$by_due    = array();
		foreach ( $reminders as $reminder ) {
			$by_due[ strtotime( $reminder->due_at . ' UTC' ) > time() ? 'future' : 'overdue' ] = $reminder;
		}
		$this->assertNotFalse( $this->next_send( $by_due['future']->id ) );
		$this->assertFalse( $this->next_send( $by_due['overdue']->id ) );
		$this->assertSame( Reminders::STATE_NONE, ( new Reminders() )->find( $by_due['overdue']->id )->reminder_state );
	}

	public function test_manual_consent_does_not_email_scanned_reminders() {
		$this->make_order( array( 'items' => array( array( $this->p['ghee'], 1 ) ), 'completed_days' => 25 ) ); // Due in 5 days.
		$this->run_scan();
		$contact = ( new Contacts() )->find_by_email( 'rahim@example.com' );

		$this->assertTrue( ManualConsent::record( $contact->id, wp_date( 'Y-m-d' ), 'In the shop', true ) );
		$reminder = $this->reminders_for( 'rahim@example.com' )[0];
		$this->assertFalse( $this->next_send( $reminder->id ) );
	}

	public function test_whatsapp_message_template() {
		$text = WhatsApp::message( 'Hi {first_name}, {products} from {store_name}: {reorder_link}', array( 'products' => 'Ghee', 'store_name' => 'Shop', 'reorder_link' => 'http://x.test/?a=b' ) );
		$this->assertSame( 'Hi, Ghee from Shop: http://x.test/?a=b', $text );
		$this->assertSame( 'https://wa.me/8801712345678?text=Hi%20there%26more', WhatsApp::url( '+880 1712-345678', 'Hi there&more' ) );
	}

	public function test_whatsapp_open_creates_link_and_records_it() {
		$order = $this->make_order( array( 'items' => array( array( $this->p['ghee'], 1 ), array( $this->p['honey'], 1 ) ), 'completed_days' => 25 ) );
		$this->process( $order );
		$reminder = $this->reminders_for( 'rahim@example.com' )[0];

		$url = WhatsApp::open( $reminder->id );
		$this->assertIsString( $url );
		$this->assertStringStartsWith( 'https://wa.me/8801712345678?text=', $url );
		$text = rawurldecode( substr( $url, strpos( $url, '?text=' ) + 6 ) );
		$this->assertStringContainsString( 'Hi Rahim,', $text );
		$this->assertStringContainsString( 'Pure Ghee and Honey', $text );
		$this->assertMatchesRegularExpression( '/almostout_reorder=([A-Za-z0-9_-]{43})/', $text );
		preg_match( '/almostout_reorder=([A-Za-z0-9_-]{43})/', $text, $m );

		$link = ( new Links() )->find_valid( $m[1] );
		$this->assertSame( Links::CHANNEL_WHATSAPP, $link->channel );
		$this->assertSame( (int) $reminder->id, (int) $link->reminder_id );
		$this->assertSame( 1, Events::count( Events::WHATSAPP_OPENED, $reminder->id ) );
		$this->assertNotEmpty( ( new Reminders() )->find( $reminder->id )->whatsapp_opened_at );
		// Opening WhatsApp does not change the email plan.
		$this->assertNotFalse( $this->next_send( $reminder->id ) );
	}

	public function test_whatsapp_requires_consent_and_hides_after_unsubscribe() {
		$this->process( $this->make_order( array( 'items' => array( array( $this->p['ghee'], 1 ) ), 'completed_days' => 25, 'consent' => false ) ) );
		$reminder = $this->reminders_for( 'rahim@example.com' )[0];
		$this->assertWPError( WhatsApp::open( $reminder->id ) );

		$this->process( $this->make_order( array( 'email' => 'nila@example.com', 'phone' => '01811111111', 'items' => array( array( $this->p['ghee'], 1 ) ), 'completed_days' => 25 ) ) );
		$contact  = ( new Contacts() )->find_by_email( 'nila@example.com' );
		$reminder = $this->reminders_for( 'nila@example.com' )[0];
		( new Contacts() )->unsubscribe( $contact->id );
		$this->assertWPError( WhatsApp::open( $reminder->id ) );
		$this->assertSame( 0, Events::count( Events::WHATSAPP_OPENED ) );
	}

	public function test_due_list_views_search_and_orders_without_email() {
		$this->process( $this->make_order( array( 'items' => array( array( $this->p['ghee'], 1 ) ), 'completed_days' => 25 ) ) ); // Upcoming.
		$this->process( $this->make_order( array( 'email' => '', 'phone' => '01999888777', 'first_name' => 'Karim', 'items' => array( array( $this->p['honey'], 1 ) ), 'completed_days' => 40 ) ) ); // Overdue, no email.

		$list   = new DueList();
		$counts = $list->counts();
		$this->assertSame( 2, $counts['all'] );
		$this->assertSame( 1, $counts['ready'] );
		$this->assertSame( 0, $counts['followup'] );
		$this->assertSame( 1, $counts['not_emailed'] );
		$this->assertSame( 0, $counts['needs_review'] );

		$no_email = $list->query( array( 'view' => 'not_emailed' ) )['rows'];
		$this->assertSame( 'Karim', $no_email[0]->first_name );
		$this->assertNull( $no_email[0]->email );

		$this->assertSame( 1, $list->query( array( 'search' => '01999 888' ) )['total'] );
		$this->assertSame( 1, $list->query( array( 'search' => 'rahim@' ) )['total'] );
		$this->assertSame( 0, $list->query( array( 'search' => 'nobody' ) )['total'] );
		$this->assertSame( 'Karim', $list->query( array( 'search' => 'hone' ) )['rows'][0]->first_name ); // By product.
		$this->assertSame( 1, $list->query( array( 'view' => 'ready', 'search' => 'ghee' ) )['total'] );
		$this->assertSame( 0, $list->query( array( 'view' => 'ready', 'search' => 'honey' ) )['total'] );
		$this->assertCount( 1, $list->query( array( 'per_page' => 1, 'paged' => 2 ) )['rows'] );
	}

	/**
	 * The tabs are SQL, the badges and buttons are PHP: both must agree for every kind of customer.
	 */
	public function test_views_match_contact_status_and_manual_send_rules() {
		global $wpdb;
		$contacts = Install::table( 'contacts' );
		$now      = time();
		$ago      = static fn( $days ) => gmdate( 'Y-m-d H:i:s', $now - $days * DAY_IN_SECONDS );
		$kinds    = array(
			'none'         => array(),
			'agreed'       => array( 'consent_status' => 'checkout', 'consent_at' => $ago( 5 ) ),
			'unsubscribed' => array( 'consent_status' => 'checkout', 'consent_at' => $ago( 5 ), 'unsubscribed_at' => $ago( 2 ) ),
			'agreed-again' => array( 'consent_status' => 'manual', 'consent_at' => $ago( 1 ), 'unsubscribed_at' => $ago( 2 ) ),
			'only-unsub'   => array( 'unsubscribed_at' => $ago( 2 ) ),
		);
		foreach ( $kinds as $kind => $fields ) {
			foreach ( array( 'none', 'scheduled', 'skipped', 'cancelled', 'claimed', 'needs_review', 'sent' ) as $state ) {
				foreach ( array( 3, -3 ) as $days ) {
					$wpdb->insert( $contacts, $fields + array( 'email' => "$kind-$state-$days@example.com", 'email_hash' => hash( 'sha256', "$kind$state$days" ), 'consent_status' => 'none', 'created_at' => $ago( 9 ), 'updated_at' => $ago( 9 ) ) );
					$wpdb->insert( Install::table( 'reminders' ), array( 'contact_id' => $wpdb->insert_id, 'due_at' => $ago( $days ), 'reminder_state' => $state, 'created_at' => $ago( 9 ), 'updated_at' => $ago( 9 ) ) );
				}
			}
		}
		$list = new DueList();
		foreach ( array( 'opt_in', 'opt_out' ) as $mode ) {
			foreach ( array( true, false ) as $followups ) {
				Settings::update( array( 'consent_mode' => $mode, 'followup_enabled' => $followups ) );
				$ids  = static fn( $rows ) => array_map( 'intval', array_values( wp_list_pluck( $rows, 'id' ) ) );
				$all  = $list->query( array( 'per_page' => 500 ) )['rows'];
				$this->assertCount( 70, $all );
				$want = array(
					'ready'       => array_filter( $all, static fn( $r ) => null === Sender::manual_block_reason( $r, $r, 'reminder' ) ),
					'followup'    => array_filter( $all, static fn( $r ) => null === Sender::manual_block_reason( $r, $r, 'followup' ) && strtotime( $r->due_at . ' UTC' ) < $now ),
					'not_emailed' => array_filter( $all, static fn( $r ) => in_array( $r->reminder_state, Sender::manual_states(), true ) && ! \AlmostOut\Domain\ContactStatus::can_email( $r ) ),
				);
				foreach ( $want as $view => $rows ) {
					$this->assertSame( $ids( $rows ), $ids( $list->query( array( 'view' => $view, 'per_page' => 500 ) )['rows'] ), "$mode $view" );
				}
			}
		}
	}

	public function test_due_page_keeps_filter_and_search_together() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		set_current_screen( 'almostout_page_almostout-due' );
		$_GET = array( 'view' => 'ready', 's' => 'dog & cat' );
		ob_start();
		( new \AlmostOut\Admin\DuePage() )->render();
		$html = ob_get_clean();
		$_GET = array();

		$this->assertStringContainsString( 'Automatic emails: On', $html );
		$this->assertStringContainsString( 'Scan past orders (180 days)', $html );
		$this->assertStringContainsString( 'view=not_emailed&#038;s=dog%20%26%20cat', $html );
		$this->assertMatchesRegularExpression( '/view=ready[^"]*" aria-current="page"/', $html );
		$this->assertStringContainsString( 'name="view" value="ready"', $html );
		$this->assertStringContainsString( 'No customers match', $html );
		$this->assertStringNotContainsString( 'view=needs_review', $html );

		Settings::update( array( 'auto_send' => false ) );
		ob_start();
		( new \AlmostOut\Admin\DuePage() )->render();
		$this->assertStringContainsString( 'Automatic emails: Off', ob_get_clean() );
	}

	public function test_due_table_renders_rows_with_reasons() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		set_current_screen( 'almostout_page_almostout-due' );
		$this->process( $this->make_order( array( 'items' => array( array( $this->p['ghee'], 1 ) ), 'completed_days' => 25 ) ) );
		$this->process( $this->make_order( array( 'email' => '', 'phone' => '01999888777', 'first_name' => 'Karim', 'consent' => false, 'items' => array( array( $this->p['honey'], 1 ) ), 'completed_days' => 40 ) ) );

		$table = new DueTable();
		$table->prepare_items();
		ob_start();
		$table->display();
		$html = ob_get_clean();

		$this->assertStringContainsString( 'Rahim', $html );
		$this->assertStringContainsString( 'Pure Ghee · 1 unit', $html );
		$this->assertStringContainsString( 'Message on WhatsApp', $html );
		$this->assertStringContainsString( '30 days per unit', $html );
		$this->assertStringContainsString( 'Reminder scheduled', $html );
		$this->assertStringContainsString( 'Auto-send', $html );
		$this->assertStringContainsString( 'Karim', $html );
		$this->assertStringContainsString( 'Phone only', $html );
		$this->assertStringContainsString( 'WhatsApp needs consent first', $html );
		$this->assertStringContainsString( 'action=consent', $html );
		// Only Karim, who has not agreed, gets the consent form in the table.
		$this->assertSame( 1, substr_count( $html, 'class="almostout-consent-form"' ) );
		$this->assertStringContainsString( 'How Karim', $html );
	}

	/**
	 * Admin handlers refuse users without the capability and requests without a valid nonce.
	 *
	 * @dataProvider handlers
	 *
	 * @param string $handler Handler class.
	 * @param string $method  Method.
	 * @param array  $post    POST fields.
	 */
	public function test_admin_handlers_check_capability_and_nonce( $handler, $method, array $post ) {
		$_POST = $post;
		$_REQUEST = $post;

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'customer' ) ) );
		try {
			( new $handler() )->$method();
			$this->fail( 'Expected wp_die for a user without the capability.' );
		} catch ( \WPDieException $e ) {
			$this->assertStringContainsString( 'permission', $e->getMessage() );
		}

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_POST['_wpnonce']    = 'invalid';
		$_REQUEST['_wpnonce'] = 'invalid';
		try {
			( new $handler() )->$method();
			$this->fail( 'Expected wp_die for an invalid nonce.' );
		} catch ( \WPDieException $e ) {
			$this->assertStringContainsString( 'link you followed has expired', $e->getMessage() );
		}
		$this->assertSame( 0, Events::count( Events::WHATSAPP_OPENED ) );
		$this->assertSame( 'idle', Scan::state()['status'] );
		$_POST    = array();
		$_REQUEST = array();
	}

	public function test_a_refused_consent_form_comes_back_filled_in_with_the_field_marked() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$contact = ( new Contacts() )->resolve( array( 'email' => 'refused@example.com', 'first_name' => 'Mina' ) );
		$_POST   = array(
			'contact'         => (string) $contact,
			'consent_date'    => '2026-01-01',
			'consent_note'    => 'Agreed "by phone"',
			'_wpnonce'        => wp_create_nonce( ManualConsent::ACTION . '_' . $contact ),
		);
		$_REQUEST = $_POST;
		$stop     = static function () {
			throw new \RuntimeException( 'redirect' );
		};
		add_filter( 'wp_redirect', $stop );
		try {
			( new ManualConsent() )->handle_request();
			$this->fail( 'No redirect.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'redirect', $e->getMessage() );
		} finally {
			remove_filter( 'wp_redirect', $stop );
			$_POST    = array();
			$_REQUEST = array();
		}
		$this->assertSame( 'none', ( new Contacts() )->find( $contact )->consent_status );

		$render = static function () use ( $contact ) {
			ob_start();
			ManualConsent::render( $contact );
			return ob_get_clean();
		};
		$html = $render();
		$this->assertStringContainsString( 'value="2026-01-01"', $html );
		$this->assertStringContainsString( 'Agreed &quot;by phone&quot;</textarea>', $html );
		$this->assertMatchesRegularExpression( '/name="consent_confirm"[^>]* aria-invalid="true" aria-describedby="almostout-consent-error" autofocus/', $html );
		$this->assertSame( 1, substr_count( $html, 'aria-invalid' ) );
		$this->assertStringContainsString( 'Please confirm that the customer agreed', $html );
		$this->assertStringNotContainsString( 'aria-invalid', $render(), 'Shown once.' );
	}

	/**
	 * Handlers under test.
	 *
	 * @return array
	 */
	public function handlers() {
		return array(
			'whatsapp' => array( WhatsApp::class, 'handle_request', array( 'reminder' => '1' ) ),
			'consent'  => array( ManualConsent::class, 'handle_request', array( 'contact' => '1', 'consent_date' => '2026-01-01', 'consent_note' => 'x', 'consent_confirm' => '1' ) ),
			'scan'     => array( \AlmostOut\Admin\DuePage::class, 'handle_scan', array() ),
		);
	}
}
