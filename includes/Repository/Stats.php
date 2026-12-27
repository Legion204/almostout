<?php
/**
 * Figures for the dashboard.
 *
 * @package AlmostOut
 */

namespace AlmostOut\Repository;

use AlmostOut\Install;

defined( 'ABSPATH' ) || exit;

/**
 * Reads order_results and events for a period.
 */
final class Stats {

	/**
	 * Totals for a period.
	 *
	 * An order counts when it was placed via a reminder link or an AlmostOut coupon, is paid
	 * (processing or completed) and is not fully refunded. An order made free by a coupon counts.
	 * Revenue is net of refunds. There is one record per order, so clicks and emails never add up
	 * to more than one order, and discounts are those used on the counted orders only.
	 * Only orders in the store currency are added up; others are counted separately.
	 *
	 * @param string|null $from     UTC start (inclusive), or null for all time.
	 * @param string      $to       UTC end (exclusive).
	 * @param string      $currency Store currency.
	 * @return array{orders:int,revenue:float,discounts:float,other_currency_orders:int,emails:int,followups:int,whatsapp:int,clicks:int}
	 */
	public function period( $from, $to, $currency ) {
		global $wpdb;
		$from    = $from ? $from : '1970-01-01 00:00:00';
		$results = Install::table( 'order_results' );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom tables; figures change constantly.
		$row    = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(*) AS orders, COALESCE(SUM(revenue - refunded), 0) AS revenue, COALESCE(SUM(discount), 0) AS discounts
				FROM %i
				WHERE attribution IS NOT NULL AND order_status IN ('processing','completed') AND ( refunded = 0 OR refunded < revenue )
					AND currency = %s AND order_created_at >= %s AND order_created_at < %s",
				$results,
				$currency,
				$from,
				$to
			)
		);
		$other  = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i
				WHERE attribution IS NOT NULL AND order_status IN ('processing','completed') AND ( refunded = 0 OR refunded < revenue )
					AND currency <> %s AND order_created_at >= %s AND order_created_at < %s",
				$results,
				$currency,
				$from,
				$to
			)
		);
		$events = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT type, COUNT(*) AS n FROM %i WHERE created_at >= %s AND created_at < %s GROUP BY type',
				Install::table( 'events' ),
				$from,
				$to
			),
			OBJECT_K
		);
		// phpcs:enable

		$count = function ( $type ) use ( $events ) {
			return isset( $events[ $type ] ) ? (int) $events[ $type ]->n : 0;
		};

		return array(
			'orders'                => (int) $row->orders,
			'revenue'               => (float) $row->revenue,
			'discounts'             => (float) $row->discounts,
			'other_currency_orders' => $other,
			'emails'                => $count( Events::EMAIL_SENT ),
			'followups'             => $count( Events::FOLLOWUP_SENT ),
			'whatsapp'              => $count( Events::WHATSAPP_OPENED ),
			'clicks'                => $count( Events::CLICK ),
		);
	}
}
