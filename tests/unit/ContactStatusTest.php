<?php
/**
 * Item 4: no_consent / no_email are derived from the contact, never stored.
 *
 * @package AlmostOut\Tests
 */

namespace AlmostOut\Tests\Unit;

use AlmostOut\Domain\ContactStatus;
use PHPUnit\Framework\TestCase;

/**
 * ContactStatus tests.
 */
class ContactStatusTest extends TestCase {

	private function contact( array $props ) {
		return (object) array_merge(
			array(
				'email'            => 'a@example.com',
				'phone_normalized' => '8801712345678',
				'consent_status'   => 'none',
				'consent_at'       => null,
				'unsubscribed_at'  => null,
			),
			$props
		);
	}

	public function test_no_consent() {
		$c = $this->contact( array() );
		$this->assertFalse( ContactStatus::can_email( $c, 'opt_in' ) );
		$this->assertFalse( ContactStatus::can_whatsapp( $c, 'opt_in' ) );
		$this->assertSame( 'no_consent', ContactStatus::consent_label( $c, 'opt_in' ) );
	}

	public function test_consent() {
		$c = $this->contact( array( 'consent_status' => 'checkout', 'consent_at' => '2026-01-01 00:00:00' ) );
		$this->assertTrue( ContactStatus::can_email( $c, 'opt_in' ) );
		$this->assertTrue( ContactStatus::can_whatsapp( $c, 'opt_in' ) );
	}

	public function test_no_email_is_derived() {
		$c = $this->contact( array( 'email' => null, 'consent_status' => 'manual', 'consent_at' => '2026-01-01 00:00:00' ) );
		$this->assertFalse( ContactStatus::can_email( $c, 'opt_in' ) );
		$this->assertTrue( ContactStatus::can_whatsapp( $c, 'opt_in' ) );
	}

	public function test_unsubscribe_after_consent_stops_email_and_whatsapp() {
		$c = $this->contact( array( 'consent_status' => 'checkout', 'consent_at' => '2026-01-01 00:00:00', 'unsubscribed_at' => '2026-02-01 00:00:00' ) );
		$this->assertFalse( ContactStatus::can_email( $c, 'opt_in' ) );
		$this->assertFalse( ContactStatus::can_whatsapp( $c, 'opt_in' ) );
		$this->assertSame( 'unsubscribed', ContactStatus::consent_label( $c, 'opt_in' ) );
	}

	public function test_newer_consent_after_unsubscribe_reenables() {
		$c = $this->contact( array( 'consent_status' => 'checkout', 'consent_at' => '2026-03-01 00:00:00', 'unsubscribed_at' => '2026-02-01 00:00:00' ) );
		$this->assertTrue( ContactStatus::can_email( $c, 'opt_in' ) );
	}

	public function test_opt_out_mode_contacts_everyone_until_they_unsubscribe() {
		$c = $this->contact( array() );
		$this->assertTrue( ContactStatus::can_email( $c, 'opt_out' ) );
		$this->assertTrue( ContactStatus::can_whatsapp( $c, 'opt_out' ) );
		$this->assertSame( 'default', ContactStatus::consent_label( $c, 'opt_out' ) );
		$this->assertFalse( ContactStatus::has_consent( $c ) );

		$c = $this->contact( array( 'unsubscribed_at' => '2026-02-01 00:00:00' ) );
		$this->assertFalse( ContactStatus::can_email( $c, 'opt_out' ) );
		$this->assertFalse( ContactStatus::can_whatsapp( $c, 'opt_out' ) );
		$this->assertSame( 'unsubscribed', ContactStatus::consent_label( $c, 'opt_out' ) );

		// Only a newer explicit consent brings them back.
		$c = $this->contact( array( 'consent_status' => 'manual', 'consent_at' => '2026-03-01 00:00:00', 'unsubscribed_at' => '2026-02-01 00:00:00' ) );
		$this->assertTrue( ContactStatus::can_email( $c, 'opt_out' ) );

		$c = $this->contact( array( 'email' => null ) );
		$this->assertFalse( ContactStatus::can_email( $c, 'opt_out' ) );
	}

	public function test_unknown_mode_means_opt_out() {
		$this->assertSame( 'opt_out', ContactStatus::mode( 'something' ) );
		$this->assertSame( 'opt_in', ContactStatus::mode( 'opt_in' ) );
	}
}
