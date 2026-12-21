<?php
/**
 * Refill due date calculations.
 *
 * @package AlmostOut
 */

namespace AlmostOut\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Pure date maths. Days are added in the store timezone so DST changes do not shift
 * the local time of day; results are returned in UTC.
 */
final class DueDate {

	/**
	 * Due date = completed date + (refill days x quantity).
	 *
	 * @param \DateTimeImmutable $completed   Order completed date (any timezone).
	 * @param int                $refill_days Refill days per unit. 0 or less means off.
	 * @param int                $quantity    Quantity bought (at least 1).
	 * @param \DateTimeZone      $store_tz    Store timezone.
	 * @return \DateTimeImmutable|null UTC due date, or null when reminders are off.
	 */
	public static function calculate( \DateTimeImmutable $completed, $refill_days, $quantity, \DateTimeZone $store_tz ) {
		$refill_days = (int) $refill_days;
		if ( $refill_days <= 0 ) {
			return null;
		}
		$days = $refill_days * max( 1, (int) $quantity );
		return $completed->setTimezone( $store_tz )
			->modify( '+' . $days . ' days' )
			->setTimezone( new \DateTimeZone( 'UTC' ) );
	}

	/**
	 * When to send the first reminder: X days before the due date, never in the past.
	 *
	 * @param \DateTimeImmutable $due        Due date.
	 * @param int                $days_before Days before due date.
	 * @param \DateTimeImmutable $now        Current time.
	 * @param \DateTimeZone      $store_tz   Store timezone.
	 * @return \DateTimeImmutable|null UTC send time, or null if the due date has already passed.
	 */
	public static function remind_at( \DateTimeImmutable $due, $days_before, \DateTimeImmutable $now, \DateTimeZone $store_tz ) {
		if ( $due <= $now ) {
			return null;
		}
		$at = $due->setTimezone( $store_tz )
			->modify( '-' . max( 0, (int) $days_before ) . ' days' )
			->setTimezone( new \DateTimeZone( 'UTC' ) );
		if ( $at < $now ) {
			$at = $now->setTimezone( new \DateTimeZone( 'UTC' ) );
		}
		return $at;
	}

	/**
	 * When to send the follow-up: X days after the due date, or after the first email if
	 * that went out later, so an overdue customer never gets both at once.
	 *
	 * @param \DateTimeImmutable $due        Due date.
	 * @param \DateTimeImmutable $sent       When the first email was sent.
	 * @param int                $days_after Days after due date.
	 * @param \DateTimeZone      $store_tz   Store timezone.
	 * @return \DateTimeImmutable UTC time.
	 */
	public static function followup_at( \DateTimeImmutable $due, \DateTimeImmutable $sent, $days_after, \DateTimeZone $store_tz ) {
		return max( $due, $sent )->setTimezone( $store_tz )
			->modify( '+' . max( 1, (int) $days_after ) . ' days' )
			->setTimezone( new \DateTimeZone( 'UTC' ) );
	}

	/**
	 * Whether two due dates are close enough to share one reminder.
	 *
	 * @param \DateTimeImmutable $a           First due date.
	 * @param \DateTimeImmutable $b           Second due date.
	 * @param int                $window_days Window in days.
	 * @return bool
	 */
	public static function within_window( \DateTimeImmutable $a, \DateTimeImmutable $b, $window_days ) {
		return abs( $a->getTimestamp() - $b->getTimestamp() ) <= max( 0, (int) $window_days ) * 86400;
	}
}
