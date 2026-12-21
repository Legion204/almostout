<?php
/**
 * One customer's order history, for the customer page.
 *
 * @package AlmostOut
 */

namespace AlmostOut\Repository;

use AlmostOut\Install;

defined( 'ABSPATH' ) || exit;

/**
 * Loads the latest orders once and derives the figures and the product list from them.
 */
final class CustomerOrders {

	/**
	 * Most orders loaded for one customer.
	 */
	const LIMIT = 100;

	/**
	 * Orders, newest first.
	 *
	 * @var \WC_Order[]
	 */
	private $orders = array();

	/**
	 * Whether the customer has more orders than were loaded.
	 *
	 * @var bool
	 */
	private $truncated = false;

	/**
	 * Load the orders of a contact.
	 *
	 * @param object $contact Contact row.
	 */
	public function __construct( $contact ) {
		$found = array();
		foreach ( array_merge( $this->matching( $contact ), $this->tracked( (int) $contact->id ) ) as $order ) {
			$found[ $order->get_id() ] = $order;
		}
		usort(
			$found,
			static function ( $a, $b ) {
				return array( self::time( $b ), $b->get_id() ) <=> array( self::time( $a ), $a->get_id() );
			}
		);
		$this->truncated = count( $found ) > self::LIMIT;
		$this->orders    = array_slice( $found, 0, self::LIMIT );
	}

	/**
	 * When an order was placed.
	 *
	 * @param \WC_Order $order Order.
	 * @return int Timestamp.
	 */
	private static function time( $order ) {
		return $order->get_date_created() ? $order->get_date_created()->getTimestamp() : 0;
	}

	/**
	 * Orders with the customer's email or account. Without an email: orders with the same
	 * phone and no email, because an order with an email belongs to another customer.
	 *
	 * @param object $contact Contact row.
	 * @return \WC_Order[]
	 */
	private function matching( $contact ) {
		$args = array(
			'type'    => 'shop_order',
			'status'  => array_values( array_diff( array_keys( wc_get_order_statuses() ), array( 'wc-checkout-draft' ) ) ),
			'orderby' => 'date',
			'order'   => 'DESC',
			'limit'   => self::LIMIT + 1,
		);
		$who  = array_values( array_filter( array( (string) $contact->email, (int) $contact->customer_id ) ) );
		if ( $who ) {
			return wc_get_orders( $args + array( 'customer' => $who ) );
		}
		if ( empty( $contact->phone ) ) {
			return array();
		}
		return array_filter(
			wc_get_orders( $args + array( 'billing_phone' => $contact->phone ) ),
			static function ( $order ) {
				return '' === (string) $order->get_billing_email();
			}
		);
	}

	/**
	 * Orders AlmostOut tracks for this contact, however the customer was matched.
	 *
	 * @param int $contact_id Contact ID.
	 * @return \WC_Order[]
	 */
	private function tracked( $contact_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT order_id FROM %i WHERE contact_id = %d ORDER BY order_id DESC LIMIT %d', Install::table( 'reminder_items' ), $contact_id, self::LIMIT + 1 ) );
		return array_filter(
			array_map( 'wc_get_order', array_map( 'intval', $ids ) ),
			static function ( $order ) {
				return $order instanceof \WC_Order && 'trash' !== $order->get_status();
			}
		);
	}

	/**
	 * Orders, newest first.
	 *
	 * @return \WC_Order[]
	 */
	public function all() {
		return $this->orders;
	}

	/**
	 * Whether older orders were left out.
	 *
	 * @return bool
	 */
	public function is_truncated() {
		return $this->truncated;
	}

	/**
	 * Paid orders only (processing, completed), newest first.
	 *
	 * @return \WC_Order[]
	 */
	public function paid() {
		return array_values(
			array_filter(
				$this->orders,
				static function ( $order ) {
					return $order->has_status( wc_get_is_paid_statuses() );
				}
			)
		);
	}

	/**
	 * Amount paid minus refunds, per currency.
	 *
	 * @return array<string,float>
	 */
	public function spent() {
		$spent = array();
		foreach ( $this->paid() as $order ) {
			$currency           = $order->get_currency();
			$spent[ $currency ] = ( isset( $spent[ $currency ] ) ? $spent[ $currency ] : 0.0 ) + (float) $order->get_total() - (float) $order->get_total_refunded();
		}
		return $spent;
	}

	/**
	 * Products in paid orders, most recently bought first. Refunded units are left out.
	 *
	 * @return array<int,array{product_id:int,variation_id:int,name:string,units:int,orders:int,last:int}>
	 */
	public function products() {
		$products = array();
		foreach ( $this->paid() as $order ) {
			$in_order = array();
			foreach ( $order->get_items() as $item_id => $item ) {
				$units = $item instanceof \WC_Order_Item_Product ? (int) $item->get_quantity() + (int) $order->get_qty_refunded_for_item( $item_id ) : 0;
				if ( $units <= 0 ) {
					continue;
				}
				// A deleted product has no ID on some orders, so fall back to its name.
				$key = $item->get_product_id() ? $item->get_product_id() . ':' . $item->get_variation_id() : $item->get_name();
				if ( ! isset( $products[ $key ] ) ) {
					$products[ $key ] = array(
						'product_id'   => (int) $item->get_product_id(),
						'variation_id' => (int) $item->get_variation_id(),
						'name'         => wp_strip_all_tags( $item->get_name() ),
						'units'        => 0,
						'orders'       => 0,
						'last'         => self::time( $order ),
					);
				}
				$products[ $key ]['units'] += $units;
				$in_order[ $key ]           = true;
			}
			foreach ( array_keys( $in_order ) as $key ) {
				++$products[ $key ]['orders'];
			}
		}
		return array_values( $products );
	}
}
