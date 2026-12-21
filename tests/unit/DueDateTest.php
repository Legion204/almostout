<?php
/**
 * Due date maths.
 *
 * @package AlmostOut\Tests
 */

namespace AlmostOut\Tests\Unit;

use AlmostOut\Domain\DueDate;
use PHPUnit\Framework\TestCase;

/**
 * DueDate tests.
 */
class DueDateTest extends TestCase {

	private function utc( $s ) {
		return new \DateTimeImmutable( $s, new \DateTimeZone( 'UTC' ) );
	}

	public function test_due_is_completed_plus_days_times_quantity() {
		$due = DueDate::calculate( $this->utc( '2026-01-01 10:00:00' ), 30, 2, new \DateTimeZone( 'UTC' ) );
		$this->assertSame( '2026-03-02 10:00:00', $due->format( 'Y-m-d H:i:s' ) );
	}

	public function test_zero_or_blank_days_is_off() {
		$this->assertNull( DueDate::calculate( $this->utc( '2026-01-01' ), 0, 1, new \DateTimeZone( 'UTC' ) ) );
		$this->assertNull( DueDate::calculate( $this->utc( '2026-01-01' ), '', 1, new \DateTimeZone( 'UTC' ) ) );
	}

	public function test_quantity_below_one_counts_as_one() {
		$due = DueDate::calculate( $this->utc( '2026-01-01 00:00:00' ), 10, 0, new \DateTimeZone( 'UTC' ) );
		$this->assertSame( '2026-01-11', $due->format( 'Y-m-d' ) );
	}

	public function test_days_are_added_in_store_timezone_across_dst() {
		$tz  = new \DateTimeZone( 'Europe/London' );
		// 09:00 London (UTC+0) on 1 March; DST starts 29 March 2026.
		$due = DueDate::calculate( $this->utc( '2026-03-01 09:00:00' ), 30, 1, $tz );
		$this->assertSame( '2026-03-31 09:00', $due->setTimezone( $tz )->format( 'Y-m-d H:i' ) );
		$this->assertSame( 'UTC', $due->getTimezone()->getName() );
	}

	public function test_remind_at_is_days_before_due() {
		$at = DueDate::remind_at( $this->utc( '2026-02-10 10:00:00' ), 3, $this->utc( '2026-01-01' ), new \DateTimeZone( 'UTC' ) );
		$this->assertSame( '2026-02-07 10:00:00', $at->format( 'Y-m-d H:i:s' ) );
	}

	public function test_remind_at_is_never_in_the_past() {
		$now = $this->utc( '2026-02-09 12:00:00' );
		$at  = DueDate::remind_at( $this->utc( '2026-02-10 10:00:00' ), 3, $now, new \DateTimeZone( 'UTC' ) );
		$this->assertEquals( $now, $at );
	}

	public function test_remind_at_is_null_when_due_already_passed() {
		$this->assertNull( DueDate::remind_at( $this->utc( '2026-02-10' ), 3, $this->utc( '2026-02-11' ), new \DateTimeZone( 'UTC' ) ) );
	}

	public function test_followup_at() {
		$due = $this->utc( '2026-02-10 10:00:00' );
		$utc = new \DateTimeZone( 'UTC' );
		$this->assertSame( '2026-02-15 10:00:00', DueDate::followup_at( $due, $this->utc( '2026-02-07 10:00:00' ), 5, $utc )->format( 'Y-m-d H:i:s' ) );
		// First email sent late: count from that email.
		$this->assertSame( '2026-04-06 09:00:00', DueDate::followup_at( $due, $this->utc( '2026-04-01 09:00:00' ), 5, $utc )->format( 'Y-m-d H:i:s' ) );
	}

	public function test_within_window() {
		$this->assertTrue( DueDate::within_window( $this->utc( '2026-02-01' ), $this->utc( '2026-02-08' ), 7 ) );
		$this->assertFalse( DueDate::within_window( $this->utc( '2026-02-01' ), $this->utc( '2026-02-08 00:00:01' ), 7 ) );
	}
}
