<?php
/**
 * QA: WhatsApp message and link generation.
 *
 * @package AlmostOut\Tests
 */

namespace AlmostOut\Tests\QA;

use AlmostOut\Admin\WhatsApp;
use AlmostOut\Repository\Contacts;
use AlmostOut\Repository\Links;
use AlmostOut\Settings;

/**
 * WhatsApp.
 */
class WhatsAppTest extends QaTestCase {

	/**
	 * Open reminder for a customer with a phone number.
	 *
	 * @param array $order Order overrides.
	 * @param array $names Product names.
	 * @return int
	 */
	private function reminder_with( array $order = array(), array $names = array( 'Pure Ghee' ) ) {
		$items = array();
		foreach ( $names as $name ) {
			$items[] = array( $this->make_product( array( 'name' => $name, 'refill_days' => 30 ) ), 1 );
		}
		$this->process( $this->make_order( array_merge( array( 'items' => $items ), $order ) ) );
		return (int) $this->reminder( isset( $order['email'] ) ? $order['email'] : 'rahim@example.com' )->id;
	}

	/**
	 * Decode the message from a wa.me URL.
	 *
	 * @param string $url URL.
	 * @return array [ number, text ]
	 */
	private function decode( $url ) {
		$this->assertStringStartsWith( 'https://wa.me/', $url );
		$parts = wp_parse_url( $url );
		parse_str( $parts['query'], $q );
		return array( ltrim( $parts['path'], '/' ), $q['text'] );
	}

	public function test_message_uses_the_template_with_name_products_link_and_store() {
		update_option( 'blogname', 'Rahim &amp; Sons' );
		$id                 = $this->reminder_with( array(), array( 'Pure Ghee', 'Honey', 'Rice', 'Tea' ) );
		list( $number, $text ) = $this->decode( WhatsApp::open( $id ) );
		$this->assertSame( '8801712345678', $number, 'local BD number gets the country code' );
		$this->assertMatchesRegularExpression( '/^Hi Rahim, you may be almost out of Pure Ghee, Honey and 2 more from Rahim & Sons\. You can reorder in one tap here: http\S+\?almostout_reorder=[A-Za-z0-9_-]{43}$/', $text );
		preg_match( '/almostout_reorder=([A-Za-z0-9_-]{43})/', $text, $m );
		$link = ( new Links() )->find_valid( $m[1] );
		$this->assertSame( Links::CHANNEL_WHATSAPP, $link->channel );
		$this->assertSame( (string) $id, (string) $link->reminder_id );
	}

	public function test_missing_first_name_reads_naturally_and_custom_templates_work() {
		$id                = $this->reminder_with( array( 'first_name' => '' ) );
		list( , $text )    = $this->decode( WhatsApp::open( $id ) );
		$this->assertStringStartsWith( 'Hi, you may be almost out of Pure Ghee', $text );

		Settings::update( array( 'whatsapp_message' => "Salaam {first_name}!\n{products} – {reorder_link}" ) );
		list( , $text ) = $this->decode( WhatsApp::open( $id ) );
		$this->assertMatchesRegularExpression( "/^Salaam!\nPure Ghee – http/", $text );
	}

	public function test_customer_data_cannot_inject_placeholders_or_break_the_url() {
		$id             = $this->reminder_with( array( 'first_name' => '{reorder_link} & <b>x</b>?a=1#' ) );
		list( , $text ) = $this->decode( WhatsApp::open( $id ) );
		$this->assertSame( 1, substr_count( $text, 'almostout_reorder=' ), 'a placeholder in a name is not expanded' );
		$this->assertStringContainsString( '{reorder_link} & <b>x</b>?a=1#', $text );
		$this->assertSame( 'https://wa.me/8801712345678?text=a%20%26%20b%3Fc%3D1%23', WhatsApp::url( '+880 (171) 234-5678', 'a & b?c=1#' ), 'number is digits only, text is fully encoded' );
	}

	public function test_no_message_without_a_phone_after_unsubscribe_or_when_closed() {
		$no_phone = $this->reminder_with( array( 'phone' => '', 'email' => 'nophone@example.com' ) );
		$this->assertWPError( WhatsApp::open( $no_phone ) );

		$id = $this->reminder_with();
		( new Contacts() )->unsubscribe( (int) $this->fresh( $id )->contact_id );
		$this->assertWPError( WhatsApp::open( $id ) );

		$this->assertWPError( WhatsApp::open( 999999 ) );
	}

	public function test_opt_in_mode_needs_consent_before_whatsapp() {
		$id = $this->reminder_with( array( 'consent' => false, 'email' => 'noconsent@example.com', 'phone' => '01811111111' ) );
		$this->assertWPError( WhatsApp::open( $id ) );
		Settings::update( array( 'consent_mode' => 'opt_out' ) );
		$this->assertIsString( WhatsApp::open( $id ) );
	}
}
