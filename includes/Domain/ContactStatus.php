<?php
/**
 * Derived contact states (never stored, so they cannot go stale).
 *
 * @package AlmostOut
 */

namespace AlmostOut\Domain;

use AlmostOut\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Reads consent / reachability from a contact row.
 *
 * Two modes, chosen in Settings:
 * - opt_out (default): every customer may get reminders unless they unsubscribed.
 * - opt_in: only customers with a consent record (checkout box or recorded manually).
 *
 * In both modes an unsubscribe wins over any earlier consent, and only a newer explicit
 * consent (checkout box in opt-in mode, or recorded manually) re-enables reminders.
 */
final class ContactStatus {

	const MODE_OPT_OUT = 'opt_out';
	const MODE_OPT_IN  = 'opt_in';

	/**
	 * Current mode.
	 *
	 * @param string|null $mode Explicit mode, or null for the store setting.
	 * @return string
	 */
	public static function mode( $mode = null ) {
		if ( null === $mode ) {
			$mode = Settings::get( 'consent_mode' );
		}
		return self::MODE_OPT_IN === $mode ? self::MODE_OPT_IN : self::MODE_OPT_OUT;
	}

	/**
	 * Whether the contact has an explicit consent record that is newer than any unsubscribe.
	 *
	 * @param object|null $contact Contact row.
	 * @return bool
	 */
	public static function has_consent( $contact ) {
		if ( ! $contact || empty( $contact->consent_status ) || 'none' === $contact->consent_status || empty( $contact->consent_at ) ) {
			return false;
		}
		if ( empty( $contact->unsubscribed_at ) ) {
			return true;
		}
		return strtotime( $contact->consent_at . ' UTC' ) > strtotime( $contact->unsubscribed_at . ' UTC' );
	}

	/**
	 * Whether the contact unsubscribed (and did not agree again afterwards).
	 *
	 * @param object|null $contact Contact row.
	 * @return bool
	 */
	public static function is_unsubscribed( $contact ) {
		return $contact && ! empty( $contact->unsubscribed_at ) && ! self::has_consent( $contact );
	}

	/**
	 * Whether reminders may be sent to this contact at all.
	 *
	 * @param object|null $contact Contact row.
	 * @param string|null $mode    Mode, or null for the store setting.
	 * @return bool
	 */
	public static function may_contact( $contact, $mode = null ) {
		if ( ! $contact || self::is_unsubscribed( $contact ) ) {
			return false;
		}
		return self::has_consent( $contact ) || self::MODE_OPT_OUT === self::mode( $mode );
	}

	/**
	 * Whether the contact has an email address.
	 *
	 * @param object|null $contact Contact row.
	 * @return bool
	 */
	public static function has_email( $contact ) {
		return $contact && null !== $contact->email && '' !== $contact->email;
	}

	/**
	 * Whether reminder emails may be sent.
	 *
	 * @param object|null $contact Contact row.
	 * @param string|null $mode    Mode, or null for the store setting.
	 * @return bool
	 */
	public static function can_email( $contact, $mode = null ) {
		return self::has_email( $contact ) && self::may_contact( $contact, $mode );
	}

	/**
	 * Whether the WhatsApp button may be shown.
	 *
	 * @param object|null $contact Contact row.
	 * @param string|null $mode    Mode, or null for the store setting.
	 * @return bool
	 */
	public static function can_whatsapp( $contact, $mode = null ) {
		return $contact && ! empty( $contact->phone_normalized ) && self::may_contact( $contact, $mode );
	}

	/**
	 * Label: consent, unsubscribed, default (opt-out mode, no record) or no_consent (opt-in mode, no record).
	 *
	 * @param object|null $contact Contact row.
	 * @param string|null $mode    Mode, or null for the store setting.
	 * @return string
	 */
	public static function consent_label( $contact, $mode = null ) {
		if ( self::has_consent( $contact ) ) {
			return 'consent';
		}
		if ( self::is_unsubscribed( $contact ) ) {
			return 'unsubscribed';
		}
		return self::MODE_OPT_OUT === self::mode( $mode ) ? 'default' : 'no_consent';
	}
}
