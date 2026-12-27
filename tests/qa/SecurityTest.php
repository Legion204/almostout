<?php
/**
 * QA: permissions, nonces, sanitising, SQL safety and secret tokens.
 *
 * @package AlmostOut\Tests
 */

namespace AlmostOut\Tests\QA;

use AlmostOut\Admin;
use AlmostOut\Frontend\Reorder;
use AlmostOut\Frontend\Unsubscribe;
use AlmostOut\Repository\Contacts;
use AlmostOut\Repository\DueList;
use AlmostOut\Sender;
use AlmostOut\Settings;

/**
 * Security.
 */
class SecurityTest extends QaTestCase {

	/**
	 * Every admin-post handler: [ action, callable ].
	 *
	 * @return array
	 */
	private function handlers() {
		return array(
			Admin\ManualSend::ACTION     => array( new Admin\ManualSend(), 'handle_request' ),
			Admin\WhatsApp::ACTION       => array( new Admin\WhatsApp(), 'handle_request' ),
			Admin\Review::ACTION         => array( new Admin\Review(), 'handle_request' ),
			Admin\ManualConsent::ACTION  => array( new Admin\ManualConsent(), 'handle_request' ),
			Admin\CustomerCoupon::ACTION => array( new Admin\CustomerCoupon(), 'handle_request' ),
			Admin\TestEmail::ACTION      => array( new Admin\TestEmail(), 'handle' ),
			Admin\Checklist::ACTION      => array( new Admin\Checklist(), 'handle_toggle' ),
			Admin\DuePage::SCAN_ACTION   => array( new Admin\DuePage(), 'handle_scan' ),
		);
	}

	/**
	 * Call a handler and return the wp_die response code (0 if it did not die).
	 *
	 * @param callable $handler Handler.
	 * @param array    $post    POST data.
	 * @return int
	 */
	private function call( $handler, array $post ) {
		$_POST    = $post;
		$_REQUEST = $post;
		try {
			call_user_func( $handler );
		} catch ( \WPDieException $e ) {
			return 403; // wp_die() from the capability check or wp_nonce_ays().
		} finally {
			$_POST    = array();
			$_REQUEST = array();
		}
		return 0;
	}

	public function test_every_admin_action_refuses_users_without_manage_woocommerce_and_forged_nonces() {
		$product = $this->make_product( array( 'refill_days' => 30 ) );
		$this->completed( $product, 1, array( 'completed_days' => 28 ) );
		$reminder = $this->reminder();
		$post     = array(
			'reminder'        => (string) $reminder->id,
			'contact'         => (string) $reminder->contact_id,
			'kind'            => 'reminder',
			'outcome'         => 'sent',
			'consent_date'    => gmdate( 'Y-m-d' ),
			'consent_confirm' => '1',
			'coupon'          => array( 'coupon_amount' => '90' ),
			'to'              => 'attacker@example.com',
			'_wpnonce'        => 'forged',
		);

		foreach ( array( 'subscriber', 'customer', 'editor', 'author' ) as $role ) {
			wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
			foreach ( $this->handlers() as $action => $handler ) {
				$this->assertSame( 403, $this->call( $handler, $post ), "$action as $role" );
			}
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		foreach ( $this->handlers() as $action => $handler ) {
			$this->assertSame( 403, $this->call( $handler, $post ), "$action as admin with a forged nonce" );
			$this->assertSame( 403, $this->call( $handler, array_diff_key( $post, array( '_wpnonce' => 1 ) ) ), "$action as admin without a nonce" );
		}

		$this->assertCount( 0, $this->mails_to( 'rahim@example.com' ), 'no reminder was sent' );
		foreach ( tests_retrieve_phpmailer_instance()->mock_sent as $mail ) {
			$this->assertStringNotContainsString( 'attacker@example.com', wp_json_encode( $mail['to'] ), 'no test email to the attacker' );
		}
		$this->assertSame( 'scheduled', $this->fresh( (int) $reminder->id )->reminder_state );
		$this->assertSame( array(), \AlmostOut\Coupons::of_contact( (int) $reminder->contact_id ) );
	}

	public function test_a_nonce_for_one_reminder_does_not_work_for_another() {
		$product = $this->make_product( array( 'refill_days' => 30 ) );
		$this->completed( $product, 1, array( 'completed_days' => 28 ) );
		$this->completed( $this->make_product( array( 'refill_days' => 30 ) ), 1, array( 'email' => 'victim@example.com', 'completed_days' => 28 ) );
		$mine   = (int) $this->reminder()->id;
		$victim = (int) $this->reminder( 'victim@example.com' )->id;
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
		$nonce = wp_create_nonce( Admin\ManualSend::ACTION . '_reminder_' . $mine );
		$this->assertSame(
			403,
			$this->call(
				array( new Admin\ManualSend(), 'handle_request' ),
				array( 'reminder' => (string) $victim, 'kind' => 'reminder', '_wpnonce' => $nonce )
			)
		);
		$this->assertSame( 'scheduled', $this->fresh( $victim )->reminder_state );
	}

	public function test_screens_need_manage_woocommerce_and_shop_managers_can_save_settings() {
		$this->assertSame( 'manage_woocommerce', Admin\Menu::CAPABILITY );
		( new Admin\SettingsPage() )->register();
		$this->assertSame( 'manage_woocommerce', apply_filters( 'option_page_capability_' . Admin\SettingsPage::GROUP, 'manage_options' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		foreach ( array( array( new Admin\SettingsPage(), 'render' ), array( new Admin\Dashboard(), 'render' ), array( new Admin\DuePage(), 'render' ) ) as $screen ) {
			ob_start();
			try {
				call_user_func( $screen );
				$this->fail( get_class( $screen[0] ) . ' rendered for an editor' );
			} catch ( \WPDieException $e ) {
				$this->assertStringContainsString( 'permission', $e->getMessage() );
			} finally {
				ob_end_clean();
			}
		}
	}

	public function test_settings_are_sanitised() {
		Settings::update(
			array(
				'consent_text'             => 'Remind me <script>alert(1)</script><b>now</b>',
				'optout_text'              => '<img src=x onerror=alert(1)>',
				'whatsapp_message'         => "Hi {first_name} <a href='javascript:alert(1)'>x</a>",
				'consent_mode'             => "opt_in' OR 1=1",
				'reminder_days_before'     => '9999',
				'group_window_days'        => '-4',
				'followup_days_after'      => array( 'x' ),
				'coupon_amount'            => '1000',
				'coupon_type'              => 'free_shipping',
				'coupon_excluded_products' => array( '12', 'abc', '-3', '12', '0' ),
				'ad_cost'                  => '-50',
				'auto_send'                => 'no',
			)
		);
		$s = Settings::all();
		$this->assertStringNotContainsString( '<', $s['consent_text'] );
		$this->assertStringNotContainsString( 'alert', $s['consent_text'], 'script tags are removed with their content' );
		$this->assertStringStartsWith( 'Remind me', $s['consent_text'] );
		$this->assertSame( Settings::default_optout_text(), $s['optout_text'], 'nothing left after stripping: the default is used' );
		$this->assertStringNotContainsString( 'javascript:', $s['whatsapp_message'] );
		$this->assertSame( 'opt_out', $s['consent_mode'] );
		$this->assertSame( 60, $s['reminder_days_before'] );
		$this->assertSame( 0, $s['group_window_days'] );
		$this->assertSame( 1, $s['followup_days_after'] );
		$this->assertSame( 'percent', $s['coupon_type'] );
		$this->assertSame( 100.0, $s['coupon_amount'] );
		$this->assertSame( array( 12, 3 ), $s['coupon_excluded_products'] );
		$this->assertNull( $s['ad_cost'], 'an invalid cost is not set, never a made-up 0' );
		$this->assertTrue( $s['auto_send'], 'any non-empty string is on (checkbox semantics)' );
		$this->assertSame( array_keys( Settings::defaults() ), array_keys( $s ), 'no unknown keys are stored' );
	}

	public function test_due_list_search_is_parameterised_and_wildcards_are_literal() {
		global $wpdb;
		$product = $this->make_product( array( 'name' => 'Ghee', 'refill_days' => 30 ) );
		$this->completed( $product );
		$this->completed( $product, 1, array( 'email' => 'other@example.com', 'first_name' => 'Karim', 'phone' => '01811111111' ) );
		$list = new DueList();
		$wpdb->last_error = '';
		foreach ( array( "' OR 1=1 -- ", '%', '_', '\\', "Rahim' UNION SELECT user_pass FROM {$wpdb->users} -- ", '%%%' ) as $search ) {
			$result = $list->query( array( 'search' => $search ) );
			$this->assertSame( 0, $result['total'], var_export( $search, true ) );
			$this->assertSame( '', $wpdb->last_error, var_export( $search, true ) );
		}
		$this->assertSame( 1, $list->query( array( 'search' => 'Karim' ) )['total'] );
		$this->assertSame( 2, $list->query( array( 'search' => 'Ghee' ) )['total'] );
		$this->assertSame( 2, $list->query( array( 'view' => "all' OR '1'='1", 'orderby' => 'id; DROP TABLE x', 'order' => 'desc; --' ) )['total'], 'unknown view/order fall back to safe defaults' );
		$this->assertSame( '', $wpdb->last_error );
	}

	public function test_secret_tokens_are_hashed_and_guessing_does_nothing() {
		global $wpdb;
		$product = $this->make_product( array( 'refill_days' => 30 ) );
		$this->completed( $product, 1, array( 'completed_days' => 28 ) );
		$id = (int) $this->reminder()->id;
		$this->assertSame( 'sent', ( new Sender() )->send_reminder( $id ) );
		$body = $this->mails_to( 'rahim@example.com' )[0]['body'];
		preg_match( '/almostout_reorder=([A-Za-z0-9_-]{43})/', $body, $r );
		preg_match( '/almostout_unsubscribe=([A-Za-z0-9_-]{43})/', $body, $u );

		foreach ( array( 'links', 'unsubscribe_tokens' ) as $table ) {
			$dump = wp_json_encode( $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i', \AlmostOut\Install::table( $table ) ) ) );
			$this->assertStringNotContainsString( $r[1], $dump );
			$this->assertStringNotContainsString( $u[1], $dump );
		}
		$this->assertSame( 'invalid', ( new Unsubscribe() )->handle( 'POST', strrev( $u[1] ) ) );
		$this->assertSame( 'invalid', ( new Unsubscribe() )->handle( 'POST', $r[1] ), 'a reorder token is not an unsubscribe token' );
		$this->assertNull( ( new Contacts() )->find_by_email( 'rahim@example.com' )->unsubscribed_at );
	}

	public function test_email_subject_cannot_be_used_to_inject_headers() {
		$product = $this->make_product( array( 'name' => 'Ghee', 'refill_days' => 30 ) );
		$this->completed( $product, 1, array( 'first_name' => "Eve\r\nBcc: attacker@example.com", 'completed_days' => 28 ) );
		$this->assertSame( 'sent', ( new Sender() )->send_reminder( (int) $this->reminder()->id ) );
		$mail = tests_retrieve_phpmailer_instance()->get_sent();
		$this->assertStringNotContainsString( 'attacker@example.com', implode( ',', array_map( 'wp_json_encode', $mail->bcc ) ) );
		$this->assertStringNotContainsString( "\nBcc:", $mail->header );
	}

	public function test_reorder_link_never_adds_private_or_draft_products() {
		add_filter( 'woocommerce_set_cookie_enabled', '__return_false' );
		wc_load_cart();
		WC()->cart->empty_cart();
		$product = $this->make_product( array( 'name' => 'Secret Batch', 'refill_days' => 30 ) );
		$this->completed( $product, 1, array( 'completed_days' => 28 ) );
		$id = (int) $this->reminder()->id;
		$this->assertSame( 'sent', ( new Sender() )->send_reminder( $id ) );
		preg_match( '/almostout_reorder=([A-Za-z0-9_-]{43})/', $this->mails_to( 'rahim@example.com' )[0]['body'], $r );
		foreach ( array( 'private', 'draft' ) as $status ) {
			$product->set_status( $status );
			$product->save();
			WC()->cart->empty_cart();
			( new Reorder() )->handle( $r[1] );
			$this->assertTrue( WC()->cart->is_empty(), $status );
		}
		remove_filter( 'woocommerce_set_cookie_enabled', '__return_false' );
	}
}
