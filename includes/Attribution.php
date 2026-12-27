<?php
/**
 * Attributes orders to reminders (reorder link or coupon) and keeps order results in sync.
 *
 * @package AlmostOut
 */

namespace AlmostOut;

use AlmostOut\Repository\OrderResults;

defined( 'ABSPATH' ) || exit;

/**
 * An order counts as "through a reorder link" when it is placed in the same session after a
 * link click, or when it uses an AlmostOut coupon. One order_results row per such order holds
 * revenue, AlmostOut discount and refunded amount, updated on every status change and refund.
 */
final class Attribution {

	const SESSION_KEY   = 'almostout_attribution';
	const META_REMINDER = '_almostout_reminder_id';
	const META_LINK     = '_almostout_link_id';

	/**
	 * Clicks older than this are not attributed.
	 */
	const WINDOW = 7 * DAY_IN_SECONDS;

	/**
	 * Register hooks.
	 */
	public function register() {
		add_action( 'woocommerce_checkout_create_order', array( $this, 'tag_order' ), 20, 1 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( $this, 'tag_order' ), 20, 1 );
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'after_checkout_id' ), 30, 1 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'after_checkout' ), 30, 1 );

		add_action( 'woocommerce_order_status_changed', array( $this, 'sync_by_id' ), 20, 1 );
		add_action( 'woocommerce_order_refunded', array( $this, 'sync_by_id' ), 20, 1 );
		add_action( 'woocommerce_refund_deleted', array( $this, 'sync_after_refund_deleted' ), 20, 2 );

		add_action( 'woocommerce_trash_order', array( $this, 'order_removed' ) );
		add_action( 'woocommerce_before_delete_order', array( $this, 'order_removed' ) );
		add_action( 'wp_trash_post', array( $this, 'order_post_removed' ) );
		add_action( 'before_delete_post', array( $this, 'order_post_removed' ) );
		add_action( 'untrashed_post', array( $this, 'sync_by_id' ) ); // With HPOS, restoring changes the order status.
	}

	/**
	 * Remember a reorder-link click in the visitor's session.
	 *
	 * @param int $reminder_id Reminder ID.
	 * @param int $link_id     Link ID.
	 */
	public static function remember_click( $reminder_id, $link_id ) {
		if ( WC()->session ) {
			WC()->session->set(
				self::SESSION_KEY,
				array(
					'reminder_id' => (int) $reminder_id,
					'link_id'     => (int) $link_id,
					'at'          => time(),
				)
			);
		}
	}

	/**
	 * Copy the click from the session onto the order being created (no save; checkout saves).
	 *
	 * @param \WC_Order $order Order.
	 */
	public function tag_order( $order ) {
		if ( ! $order instanceof \WC_Order || ! WC()->session ) {
			return;
		}
		$click = WC()->session->get( self::SESSION_KEY );
		if ( ! is_array( $click ) || empty( $click['reminder_id'] ) || empty( $click['at'] ) || time() - (int) $click['at'] > self::WINDOW ) {
			return;
		}
		$order->update_meta_data( self::META_REMINDER, (int) $click['reminder_id'] );
		$order->update_meta_data( self::META_LINK, (int) $click['link_id'] );
	}

	/**
	 * Classic checkout passes an ID.
	 *
	 * @param int $order_id Order ID.
	 */
	public function after_checkout_id( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( $order ) {
			$this->after_checkout( $order );
		}
	}

	/**
	 * After checkout: forget the click (one order per click) and record results.
	 *
	 * @param \WC_Order $order Order.
	 */
	public function after_checkout( $order ) {
		if ( WC()->session && $order instanceof \WC_Order && $order->get_meta( self::META_REMINDER, true ) ) {
			WC()->session->set( self::SESSION_KEY, null );
		}
		if ( $order instanceof \WC_Order ) {
			self::sync( $order );
		}
	}

	/**
	 * Sync by order ID.
	 *
	 * @param int $order_id Order ID.
	 */
	public function sync_by_id( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( $order instanceof \WC_Order && 'shop_order' === $order->get_type() ) {
			self::sync( $order );
		}
	}

	/**
	 * An order was trashed or deleted: its record stays but no longer counts.
	 *
	 * @param int $order_id Order ID.
	 */
	public function order_removed( $order_id ) {
		( new OrderResults() )->set_status( (int) $order_id, 'trash' );
	}

	/**
	 * The same for orders stored as posts and removed as posts.
	 *
	 * @param int $post_id Post ID.
	 */
	public function order_post_removed( $post_id ) {
		if ( 'shop_order' === get_post_type( $post_id ) ) {
			$this->order_removed( $post_id );
		}
	}

	/**
	 * A refund was deleted: resync its parent order.
	 *
	 * @param int $refund_id Refund ID.
	 * @param int $order_id  Order ID.
	 */
	public function sync_after_refund_deleted( $refund_id, $order_id ) {
		unset( $refund_id );
		$this->sync_by_id( $order_id );
	}

	/**
	 * Refunded total read from the data store (WC_Order::get_total_refunded() is cached in the
	 * object cache and is not cleared when a refund is deleted).
	 *
	 * @param \WC_Order $order Order.
	 * @return float
	 */
	private static function total_refunded( $order ) {
		$store = $order->get_data_store();
		if ( $store && is_callable( array( $store, 'get_total_refunded' ) ) ) {
			return (float) $store->get_total_refunded( $order );
		}
		return (float) $order->get_total_refunded();
	}

	/**
	 * Create or update the order_results row for an attributed order. An order that was
	 * recorded stays attributed, even if its coupon is deleted later.
	 *
	 * @param \WC_Order $order Order.
	 * @return bool True if the order is attributed and was recorded.
	 */
	public static function sync( $order ) {
		$link_reminder   = (int) $order->get_meta( self::META_REMINDER, true );
		$coupon_reminder = 0;
		$discount        = 0.0;

		foreach ( $order->get_items( 'coupon' ) as $coupon_item ) {
			if ( ! Coupons::is_ours( $coupon_item->get_code() ) ) {
				continue;
			}
			$discount   += (float) $coupon_item->get_discount();
			$reminder_id = Coupons::reminder_of( $coupon_item->get_code() );
			if ( $reminder_id ) {
				$coupon_reminder = $reminder_id;
			}
		}

		$results  = new OrderResults();
		$recorded = $results->get( $order->get_id() );
		if ( ! $link_reminder && ! $coupon_reminder && ! $recorded ) {
			return false;
		}

		if ( $link_reminder && $coupon_reminder ) {
			$attribution = 'both';
		} elseif ( $recorded && ! $coupon_reminder ) {
			$attribution = $recorded->attribution;
		} else {
			$attribution = $link_reminder ? 'link' : 'coupon';
		}
		$reminder_id = $link_reminder ? $link_reminder : $coupon_reminder;
		$reminder    = ( new Repository\Reminders() )->find( $reminder_id );

		return $results->upsert(
			$order->get_id(),
			array(
				'reminder_id'      => $reminder_id,
				'contact_id'       => $reminder ? (int) $reminder->contact_id : 0,
				'attribution'      => $attribution,
				'order_status'     => $order->get_status(),
				'currency'         => $order->get_currency(),
				'revenue'          => (float) $order->get_total(),
				'discount'         => $discount,
				'refunded'         => self::total_refunded( $order ),
				'order_created_at' => gmdate( 'Y-m-d H:i:s', $order->get_date_created() ? $order->get_date_created()->getTimestamp() : time() ),
			)
		);
	}
}
