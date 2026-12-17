<?php
/**
 * Per-contact MySQL named locks.
 *
 * @package AlmostOut
 */

namespace AlmostOut;

defined( 'ABSPATH' ) || exit;

/**
 * Serialises "add item to reminder" and "claim reminder for sending" for one contact,
 * so an item can never be attached to a reminder while it is being sent.
 */
final class Lock {

	/**
	 * Lock name for a contact (max 64 chars, unique per site).
	 *
	 * @param int $contact_id Contact ID.
	 * @return string
	 */
	private static function name( $contact_id ) {
		global $wpdb;
		return 'almostout_' . substr( md5( DB_NAME . '|' . $wpdb->prefix ), 0, 16 ) . '_c' . (int) $contact_id;
	}

	/**
	 * Acquire the lock.
	 *
	 * @param int $contact_id Contact ID.
	 * @param int $timeout    Seconds to wait.
	 * @return bool
	 */
	public static function acquire( $contact_id, $timeout = 10 ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Named lock.
		return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', self::name( $contact_id ), $timeout ) );
	}

	/**
	 * Release the lock.
	 *
	 * @param int $contact_id Contact ID.
	 */
	public static function release( $contact_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Named lock.
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::name( $contact_id ) ) );
	}

	/**
	 * Run a callback while holding the lock.
	 *
	 * @param int      $contact_id Contact ID.
	 * @param callable $callback   Callback.
	 * @return mixed Callback result.
	 * @throws \RuntimeException When the lock cannot be acquired.
	 */
	public static function with( $contact_id, callable $callback ) {
		if ( ! self::acquire( $contact_id ) ) {
			throw new \RuntimeException( 'AlmostOut: could not acquire contact lock.' );
		}
		try {
			return $callback();
		} finally {
			self::release( $contact_id );
		}
	}
}
