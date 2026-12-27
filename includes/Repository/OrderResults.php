<?php
/**
 * Order results repository (attributed orders).
 *
 * @package AlmostOut
 */

namespace AlmostOut\Repository;

use AlmostOut\Install;

defined( 'ABSPATH' ) || exit;

/**
 * One record per attributed order, with revenue, discount and refunded amounts kept
 * separately. Upserted whenever the order changes (status, refunds).
 */
final class OrderResults {

	/**
	 * Table name.
	 *
	 * @return string
	 */
	private function table() {
		return Install::table( 'order_results' );
	}

	/**
	 * Insert or update the record for an order.
	 *
	 * @param int   $order_id Order ID.
	 * @param array $data     Keys: reminder_id, contact_id, attribution, order_status, currency, revenue, discount, refunded, order_created_at.
	 * @return bool
	 */
	public function upsert( $order_id, array $data ) {
		global $wpdb;
		$now = current_time( 'mysql', true );

		$attribution = isset( $data['attribution'] ) && in_array( $data['attribution'], array( 'link', 'coupon', 'both' ), true ) ? $data['attribution'] : 'link';
		$reminder_id = empty( $data['reminder_id'] ) ? null : absint( $data['reminder_id'] );
		$contact_id  = empty( $data['contact_id'] ) ? null : absint( $data['contact_id'] );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$result = $wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (order_id, reminder_id, contact_id, attribution, order_status, currency, revenue, discount, refunded, order_created_at, updated_at)
				VALUES (%d, NULLIF(%d, 0), NULLIF(%d, 0), %s, %s, %s, %f, %f, %f, %s, %s)
				ON DUPLICATE KEY UPDATE
					reminder_id = COALESCE(VALUES(reminder_id), reminder_id),
					contact_id = COALESCE(VALUES(contact_id), contact_id),
					attribution = VALUES(attribution),
					order_status = VALUES(order_status),
					currency = VALUES(currency),
					revenue = VALUES(revenue),
					discount = VALUES(discount),
					refunded = VALUES(refunded),
					updated_at = VALUES(updated_at)',
				$this->table(),
				$order_id,
				(int) $reminder_id,
				(int) $contact_id,
				$attribution,
				isset( $data['order_status'] ) ? substr( (string) $data['order_status'], 0, 30 ) : '',
				isset( $data['currency'] ) ? substr( (string) $data['currency'], 0, 3 ) : '',
				isset( $data['revenue'] ) ? (float) $data['revenue'] : 0.0,
				isset( $data['discount'] ) ? (float) $data['discount'] : 0.0,
				isset( $data['refunded'] ) ? (float) $data['refunded'] : 0.0,
				isset( $data['order_created_at'] ) ? (string) $data['order_created_at'] : $now,
				$now
			)
		);
		return false !== $result;
	}

	/**
	 * Change only the status of an order's record, if it has one.
	 *
	 * @param int    $order_id Order ID.
	 * @param string $status   Order status.
	 */
	public function set_status( $order_id, $status ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$wpdb->update(
			$this->table(),
			array(
				'order_status' => $status,
				'updated_at'   => current_time( 'mysql', true ),
			),
			array( 'order_id' => (int) $order_id )
		);
	}

	/**
	 * Get the record for an order.
	 *
	 * @param int $order_id Order ID.
	 * @return object|null
	 */
	public function get( $order_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE order_id = %d', $this->table(), $order_id ) );
		return $row ? $row : null;
	}

	/**
	 * Count records for an order (used by tests to prove there is only one).
	 *
	 * @param int $order_id Order ID.
	 * @return int
	 */
	public function count_for_order( $order_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE order_id = %d', $this->table(), $order_id ) );
	}
}
