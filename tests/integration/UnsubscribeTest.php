<?php
/**
 * Unsubscribe: GET confirms only, POST unsubscribes, bad tokens rejected; test email.
 *
 * @package AlmostOut\Tests
 */

namespace AlmostOut\Tests\Integration;

use AlmostOut\Admin\TestEmail;
use AlmostOut\Domain\ContactStatus;
use AlmostOut\Domain\Token;
use AlmostOut\Emails\ReminderEmail;
use AlmostOut\Frontend\Unsubscribe;
use AlmostOut\Repository\Contacts;
use AlmostOut\Repository\Events;
use AlmostOut\Repository\UnsubscribeTokens;
use AlmostOut\Tests\TestCase;

/**
 * Unsubscribe tests.
 */
class UnsubscribeTest extends TestCase {

	public function test_get_only_confirms_and_post_unsubscribes() {
		$contacts = new Contacts();
		$id       = $contacts->resolve( array( 'email' => 'mitu@example.com', 'phone' => '01712345678', 'country' => 'BD' ) );
		$contacts->record_consent( $id, 'checkout', 'x', gmdate( 'Y-m-d H:i:s', time() - 60 ) );
		$token = ( new UnsubscribeTokens() )->create( $id );
		$page  = new Unsubscribe();

		$this->assertSame( 'confirm', $page->handle( 'GET', $token ) );
		$this->assertTrue( ContactStatus::can_email( $contacts->find( $id ) ), 'A GET (e.g. link scanner) changes nothing' );

		$this->assertSame( 'done', $page->handle( 'POST', $token ) );
		$contact = $contacts->find( $id );
		$this->assertFalse( ContactStatus::can_email( $contact ) );
		$this->assertFalse( ContactStatus::can_whatsapp( $contact ), 'Unsubscribing also hides WhatsApp' );
		$this->assertSame( 1, Events::count( Events::UNSUBSCRIBED ) );

		$this->assertSame( 'done', $page->handle( 'POST', $token ), 'Repeat is harmless' );
	}

	public function test_old_tokens_keep_working() {
		$contacts = new Contacts();
		$id       = $contacts->resolve( array( 'email' => 'mitu@example.com' ) );
		$old      = ( new UnsubscribeTokens() )->create( $id );
		( new UnsubscribeTokens() )->create( $id );
		$this->assertSame( 'done', ( new Unsubscribe() )->handle( 'POST', $old ) );
	}

	public function test_invalid_tokens_rejected() {
		$page = new Unsubscribe();
		$this->assertSame( 'invalid', $page->handle( 'POST', Token::generate() ) );
		$this->assertSame( 'invalid', $page->handle( 'POST', '' ) );
		$this->assertSame( 'invalid', $page->handle( 'GET', "1' OR '1'='1" ) );
	}

	public function test_product_list_wording() {
		$this->assertSame( 'Ghee', ReminderEmail::product_list( array( 'Ghee' ) ) );
		$this->assertSame( 'Ghee and Honey', ReminderEmail::product_list( array( 'Ghee', 'Honey' ) ) );
		$this->assertSame( 'Ghee, Honey and 2 more', ReminderEmail::product_list( array( 'Ghee', 'Honey', 'Coffee', 'Tea' ) ) );
	}

	public function test_header_length_rule() {
		$this->assertFalse( ReminderEmail::header_survives( 'mail', '<https://shop.example.com/?almostout_unsubscribe=' . Token::generate() . '>' ) );
		$this->assertTrue( ReminderEmail::header_survives( 'smtp', '<https://shop.example.com/?almostout_unsubscribe=' . Token::generate() . '>' ) );
	}

	public function test_test_email_sends_without_creating_records() {
		global $wpdb;
		reset_phpmailer_instance();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->make_product( array( 'name' => 'Sample Honey', 'refill_days' => 20 ) );

		$this->assertTrue( TestEmail::send( 'owner@example.com' ) );
		$mails = $this->sent_mails( '[Test]' );
		$this->assertCount( 1, $mails );
		$this->assertSame( 'owner@example.com', $mails[0]['to'][0][0] );
		$this->assertStringContainsString( 'Sample Honey', $mails[0]['body'] );
		$this->assertNotFalse( get_option( TestEmail::SENT_OPT ) );
		foreach ( array( 'links', 'unsubscribe_tokens', 'reminders', 'contacts' ) as $table ) {
			$this->assertSame( '0', $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', \AlmostOut\Install::table( $table ) ) ), $table );
		}
	}
}
