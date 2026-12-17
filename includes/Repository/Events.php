<?php
/**
 * Events repository (counts for the dashboard).
 *
 * @package AlmostOut
 */

namespace AlmostOut\Repository;

use AlmostOut\Install;

defined( 'ABSPATH' ) || exit;

/**
 * Append-only event log. Holds no personal data, only IDs.
 */
final class Events {

	const EMAIL_SENT      = 'email_sent';
	const FOLLOWUP_SENT   = 'followup_sent';
	const SEND_FAILED     = 'send_failed';
	const NEEDS_REVIEW    = 'needs_review';
	const CLICK           = 'click';
	const WHATSAPP_OPENED = 'whatsapp_opened';
	const UNSUBSCRIBED    = 'unsubscribed';

	/**
	 * Log an event.
	 *
	 * @param string $type Event type.
	 * @param array  $ids  Optional reminder_id, contact_id, link_id, order_id.
	 * @return bool
	 */
	public static function log( $type, array $ids = array() ) {
		global $wpdb;
		$row = array(
			'type'       => substr( (string) $type, 0, 30 ),
			'created_at' => current_time( 'mysql', true ),
		);
		foreach ( array( 'reminder_id', 'contact_id', 'link_id', 'order_id' ) as $key ) {
			if ( ! empty( $ids[ $key ] ) ) {
				$row[ $key ] = absint( $ids[ $key ] );
			}
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table.
		return (bool) $wpdb->insert( Install::table( 'events' ), $row );
	}

	/**
	 * Count events of a type, optionally for a reminder.
	 *
	 * @param string   $type        Type.
	 * @param int|null $reminder_id Reminder ID.
	 * @return int
	 */
	public static function count( $type, $reminder_id = null ) {
		global $wpdb;
		if ( null === $reminder_id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
			return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE type = %s', Install::table( 'events' ), $type ) );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE type = %s AND reminder_id = %d', Install::table( 'events' ), $type, $reminder_id ) );
	}
}
