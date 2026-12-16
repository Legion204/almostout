<?php
/**
 * Item 3: contact matching, NULL emails, normalised phone.
 *
 * @package AlmostOut\Tests
 */

namespace AlmostOut\Tests\Integration;

use AlmostOut\Install;
use AlmostOut\Repository\Contacts;
use AlmostOut\Tests\TestCase;

/**
 * Contacts tests.
 */
class ContactsTest extends TestCase {

	/**
	 * Repo.
	 *
	 * @var Contacts
	 */
	private $repo;

	public function set_up() {
		parent::set_up();
		$this->repo = new Contacts();
	}

	public function test_missing_email_is_stored_as_null_not_empty_string() {
		global $wpdb;
		$id = $this->repo->resolve( array( 'email' => '', 'phone' => '01712345678', 'country' => 'BD' ) );
		$this->assertGreaterThan( 0, $id );
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT email, email_hash, phone_normalized FROM %i WHERE id = %d', Install::table( 'contacts' ), $id ) );
		$this->assertNull( $row->email );
		$this->assertNull( $row->email_hash );
		$this->assertSame( '8801712345678', $row->phone_normalized );
	}

	public function test_invalid_email_is_stored_as_null() {
		$id = $this->repo->resolve( array( 'email' => 'not-an-email', 'phone' => '01712345678', 'country' => 'BD' ) );
		$this->assertNull( $this->repo->find( $id )->email );
	}

	public function test_several_contacts_without_email_do_not_collide_on_unique_index() {
		$a = $this->repo->resolve( array( 'phone' => '01711111111', 'country' => 'BD' ) );
		$b = $this->repo->resolve( array( 'phone' => '01722222222', 'country' => 'BD' ) );
		$c = $this->repo->resolve( array() );
		$this->assertGreaterThan( 0, $a );
		$this->assertGreaterThan( 0, $b );
		$this->assertGreaterThan( 0, $c );
		$this->assertCount( 3, array_unique( array( $a, $b, $c ) ) );
	}

	public function test_email_matching_is_case_insensitive() {
		$a = $this->repo->resolve( array( 'email' => 'Rahim@Example.com' ) );
		$b = $this->repo->resolve( array( 'email' => ' rahim@example.com ' ) );
		$this->assertSame( $a, $b );
		$this->assertSame( 'rahim@example.com', $this->repo->find( $a )->email );
	}

	public function test_phone_only_customers_match_by_normalised_phone() {
		$a = $this->repo->resolve( array( 'phone' => '01712-345678', 'country' => 'BD' ) );
		$b = $this->repo->resolve( array( 'phone' => '+880 1712 345678', 'country' => 'BD' ) );
		$this->assertSame( $a, $b );
	}

	public function test_different_emails_with_same_phone_are_not_merged() {
		$a = $this->repo->resolve( array( 'email' => 'one@example.com', 'phone' => '01712345678', 'country' => 'BD' ) );
		$b = $this->repo->resolve( array( 'email' => 'two@example.com', 'phone' => '01712345678', 'country' => 'BD' ) );
		$this->assertNotSame( $a, $b );
		$this->assertSame( 'one@example.com', $this->repo->find( $a )->email );
		$this->assertSame( 'two@example.com', $this->repo->find( $b )->email );
	}

	public function test_phone_only_contact_adopts_first_email_but_not_a_second() {
		$phone_only = $this->repo->resolve( array( 'phone' => '01712345678', 'country' => 'BD' ) );
		$with_email = $this->repo->resolve( array( 'email' => 'one@example.com', 'phone' => '01712345678', 'country' => 'BD' ) );
		$this->assertSame( $phone_only, $with_email, 'Phone-only contact gains the email' );

		$other = $this->repo->resolve( array( 'email' => 'two@example.com', 'phone' => '01712345678', 'country' => 'BD' ) );
		$this->assertNotSame( $with_email, $other, 'A different email is a different contact' );
	}

	public function test_phone_only_order_does_not_attach_to_contact_with_email() {
		$with_email = $this->repo->resolve( array( 'email' => 'one@example.com', 'phone' => '01712345678', 'country' => 'BD' ) );
		$phone_only = $this->repo->resolve( array( 'phone' => '01712345678', 'country' => 'BD' ) );
		$this->assertNotSame( $with_email, $phone_only );
		$this->assertNull( $this->repo->find( $phone_only )->email );
	}

	public function test_details_are_refreshed() {
		$id = $this->repo->resolve( array( 'email' => 'a@example.com', 'first_name' => 'Old' ) );
		$this->repo->resolve( array( 'email' => 'a@example.com', 'first_name' => 'New', 'phone' => '01712345678', 'country' => 'BD' ) );
		$c = $this->repo->find( $id );
		$this->assertSame( 'New', $c->first_name );
		$this->assertSame( '8801712345678', $c->phone_normalized );
	}

	public function test_consent_and_unsubscribe() {
		$id = $this->repo->resolve( array( 'email' => 'a@example.com' ) );
		$this->assertTrue( $this->repo->record_consent( $id, 'manual', 'text', '2026-01-01 00:00:00', 'Asked by phone' ) );
		$c = $this->repo->find( $id );
		$this->assertSame( 'manual', $c->consent_status );
		$this->assertSame( 'Asked by phone', $c->consent_note );
		$this->assertTrue( \AlmostOut\Domain\ContactStatus::can_email( $c ) );

		$this->repo->unsubscribe( $id );
		$this->assertFalse( \AlmostOut\Domain\ContactStatus::can_email( $this->repo->find( $id ) ) );
	}
}
