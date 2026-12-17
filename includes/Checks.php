<?php
/**
 * Pre-send checks shared by the reminder and the follow-up.
 *
 * @package AlmostOut
 */

namespace AlmostOut;

use AlmostOut\Repository\Reminders;

defined( 'ABSPATH' ) || exit;

/**
 * Re-checks each open item right before sending.
 */
final class Checks {

	/**
	 * Order statuses that cancel an item.
	 */
	const DEAD_STATUSES = array( 'refunded', 'cancelled', 'failed', 'trash', 'checkout-draft' );

	/**
	 * Run the checks. Closes items whose order was refunded/cancelled or that were bought again.
	 *
	 * @param int    $reminder_id Reminder ID.
	 * @param object $contact     Contact row.
	 * @return array{open: object[], sendable: array, reason: string}
	 *         open: items still open after the checks; sendable: [ ['item' => row, 'product' => WC_Product, 'quantity' => int] ].
	 */
	public static function run( $reminder_id, $contact ) {
		$repo     = new Reminders();
		$open     = array();
		$sendable = array();
		$reason   = 'nothing_due';
		$items    = $repo->items( $reminder_id, 'open' );
		$reorders = self::later_orders( $contact, $items );

		foreach ( $items as $item ) {
			$order = wc_get_order( (int) $item->order_id );
			if ( ! $order || in_array( $order->get_status(), self::DEAD_STATUSES, true ) ) {
				$repo->close_item( (int) $item->id, 'cancelled', 'order_cancelled' );
				$reason = 'order_cancelled';
				continue;
			}
			$line = $order->get_item( (int) $item->order_item_id );
			if ( $line && ( (int) $line->get_quantity() + (int) $order->get_qty_refunded_for_item( (int) $item->order_item_id ) ) <= 0 ) {
				$repo->close_item( (int) $item->id, 'cancelled', 'refunded' );
				$reason = 'refunded';
				continue;
			}

			$reorder_id = self::bought_again( $reorders, $item );
			if ( $reorder_id ) {
				$repo->close_item( (int) $item->id, 'reordered', 'bought_again', $reorder_id );
				$reason = 'bought_again';
				continue;
			}

			$open[] = $item;
			if ( 'completed' !== $order->get_status() ) {
				continue;
			}
			$product = wc_get_product( $item->variation_id ? (int) $item->variation_id : (int) $item->product_id );
			if ( self::available( $product ) ) {
				$sendable[] = array(
					'item'     => $item,
					'product'  => $product,
					'quantity' => (int) $item->quantity,
				);
			}
		}

		return array(
			'open'     => $open,
			'sendable' => $sendable,
			'reason'   => $reason,
		);
	}

	/**
	 * Whether a product can be bought right now.
	 *
	 * @param \WC_Product|false|null $product Product.
	 * @return bool
	 */
	public static function available( $product ) {
		if ( ! $product instanceof \WC_Product || ! $product->is_purchasable() || ! $product->is_in_stock() ) {
			return false;
		}
		$status_owner = $product->is_type( 'variation' ) ? wc_get_product( $product->get_parent_id() ) : $product;
		return $status_owner && 'publish' === $status_owner->get_status();
	}

	/**
	 * Paid orders from this contact's email placed after the earliest open item's order.
	 *
	 * @param object   $contact Contact row.
	 * @param object[] $items   Open item rows.
	 * @return \WC_Order[]
	 */
	private static function later_orders( $contact, array $items ) {
		$dates = array_filter( wp_list_pluck( $items, 'order_created_at' ) );
		if ( empty( $contact->email ) || ! $dates ) {
			return array();
		}
		$floor  = min(
			array_map(
				'strtotime',
				array_map(
					static function ( $d ) {
						return $d . ' UTC';
					},
					$dates
				)
			)
		);
		$orders = wc_get_orders(
			array(
				'billing_email' => $contact->email,
				'status'        => array( 'wc-processing', 'wc-completed' ),
				'date_created'  => '>' . $floor,
				'limit'         => 50,
				'orderby'       => 'date',
				'order'         => 'ASC',
				'type'          => 'shop_order',
			)
		);
		return is_array( $orders ) ? $orders : array();
	}

	/**
	 * ID of a later order that contains the item's product, or 0.
	 *
	 * @param \WC_Order[] $orders Later orders.
	 * @param object      $item   Item row.
	 * @return int
	 */
	private static function bought_again( array $orders, $item ) {
		$placed = strtotime( $item->order_created_at . ' UTC' );
		foreach ( $orders as $order ) {
			if ( (int) $order->get_id() === (int) $item->order_id || ! $order->get_date_created() || $order->get_date_created()->getTimestamp() <= $placed ) {
				continue;
			}
			foreach ( $order->get_items() as $line ) {
				if ( $line instanceof \WC_Order_Item_Product && (int) $line->get_product_id() === (int) $item->product_id ) {
					return (int) $order->get_id();
				}
			}
		}
		return 0;
	}
}
