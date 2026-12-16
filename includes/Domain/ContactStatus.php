<?php
/**
 * Derived contact states (never stored, so they cannot go stale).
 *
 * @package AlmostOut
 */

namespace AlmostOut\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Reads consent / reachability from a contact row.
 */
final class ContactStatus {

	/**
	 * Whether the contact currently has reminder consent: consent was given and
	 * it is newer than any unsubscribe.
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
	 * Whether the contact has unsubscribed and has not consented again since.
	 *
	 * @param object|null $contact Contact row.
	 * @return bool
	 */
	public static function is_unsubscribed( $contact ) {
		return $contact && ! empty( $contact->unsubscribed_at ) && ! self::has_consent( $contact );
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
	 * Whether automatic emails may be sent.
	 *
	 * @param object|null $contact Contact row.
	 * @return bool
	 */
	public static function can_email( $contact ) {
		return self::has_email( $contact ) && self::has_consent( $contact );
	}

	/**
	 * Whether the WhatsApp button may be shown.
	 *
	 * @param object|null $contact Contact row.
	 * @return bool
	 */
	public static function can_whatsapp( $contact ) {
		return $contact && ! empty( $contact->phone_normalized ) && self::has_consent( $contact );
	}

	/**
	 * Label key for the list table: consent | no_consent | unsubscribed.
	 *
	 * @param object|null $contact Contact row.
	 * @return string
	 */
	public static function consent_label( $contact ) {
		if ( self::has_consent( $contact ) ) {
			return 'consent';
		}
		return self::is_unsubscribed( $contact ) ? 'unsubscribed' : 'no_consent';
	}
}
