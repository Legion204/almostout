<?php
/**
 * One-tap reorder links.
 *
 * @package AlmostOut
 */

namespace AlmostOut\Frontend;

use AlmostOut\Attribution;
use AlmostOut\Checks;
use AlmostOut\Coupons;
use AlmostOut\Repository\Events;
use AlmostOut\Repository\Links;
use AlmostOut\Repository\Reminders;

defined( 'ABSPATH' ) || exit;

/**
 * Adds the reminder's original items (with variations and quantities) to the visitor's cart,
 * applies the cycle's coupon if there is one, and redirects to checkout.
 *
 * Never logs the visitor in and never puts customer details into the cart or checkout:
 * anyone holding the link only gets a cart with those products.
 */
final class Reorder {

	const CART_ITEM_KEY = 'almostout_reminder_id';

	/**
	 * Register hooks.
	 */
	public function register() {
		add_action( 'template_redirect', array( $this, 'maybe_handle' ), 1 );
	}

	/**
	 * Handle the request if it is ours.
	 */
	public function maybe_handle() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The secret token is the authorisation; links come from emails.
		if ( ! isset( $_GET[ Urls::REORDER_VAR ] ) ) {
			return;
		}
		$this->no_cache();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- See above.
		$token  = sanitize_text_field( wp_unslash( $_GET[ Urls::REORDER_VAR ] ) );
		$result = $this->handle( $token );
		wp_safe_redirect( $result['redirect'] );
		exit;
	}

	/**
	 * Prevent caching and indexing; keep the token out of Referer headers.
	 */
	private function no_cache() {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Standard cache-plugin constant.
		}
		nocache_headers();
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'Referrer-Policy: no-referrer' );
	}

	/**
	 * Core logic (testable without redirecting).
	 *
	 * @param string $token Raw token.
	 * @return array{redirect: string, added: string[], skipped: string[], coupon: string, coupon_pending: string, valid: bool}
	 */
	public function handle( $token ) {
		$result = array(
			'redirect'       => wc_get_page_permalink( 'shop' ),
			'added'          => array(),
			'skipped'        => array(),
			'coupon'         => '',
			'coupon_pending' => '',
			'valid'          => false,
		);

		if ( ! $this->ensure_cart() ) {
			return $result;
		}

		$link = ( new Links() )->find_valid( $token );
		if ( ! $link ) {
			$this->notice( __( 'This reorder link has expired or is not valid. You can still order from the shop.', 'almostout' ), 'notice' );
			return $result;
		}
		$repo     = new Reminders();
		$reminder = $repo->find( (int) $link->reminder_id );
		if ( ! $reminder ) {
			$this->notice( __( 'This reorder link has expired or is not valid. You can still order from the shop.', 'almostout' ), 'notice' );
			return $result;
		}
		$result['valid'] = true;

		// Link clicks may include email scanners; they are counted as clicks, not people.
		Events::log(
			Events::CLICK,
			array(
				'reminder_id' => (int) $reminder->id,
				'contact_id'  => (int) $reminder->contact_id,
				'link_id'     => (int) $link->id,
			)
		);
		Attribution::remember_click( (int) $reminder->id, (int) $link->id );

		foreach ( $repo->items( (int) $reminder->id ) as $item ) {
			if ( 'cancelled' === $item->status ) {
				continue; // The original order was refunded or cancelled.
			}
			$this->add_item( $item, $reminder, $result );
		}

		if ( $result['skipped'] ) {
			$this->notice(
				sprintf(
					/* translators: %s: list of product names */
					_n( '%s is not available right now, so it was not added to your cart.', 'These items are not available right now, so they were not added to your cart: %s', count( $result['skipped'] ), 'almostout' ),
					implode( ', ', $result['skipped'] )
				),
				'notice'
			);
		}

		if ( ! empty( $reminder->coupon_id ) ) {
			$coupon = new \WC_Coupon( (int) $reminder->coupon_id );
			if ( Coupons::is_usable( $coupon ) && ! WC()->cart->is_empty() ) {
				PendingCoupon::remember( $coupon->get_code() );
				if ( PendingCoupon::maybe_apply() ) {
					$result['coupon'] = $coupon->get_code();
				} else {
					$result['coupon_pending'] = $coupon->get_code();
					$this->notice(
						sprintf(
							/* translators: %s: coupon code */
							__( 'Your refill discount (code %s) will be applied automatically at checkout when you enter the email address the offer was sent to.', 'almostout' ),
							strtoupper( $coupon->get_code() )
						),
						'notice'
					);
				}
			}
		}

		if ( WC()->cart->is_empty() ) {
			return $result;
		}
		$result['redirect'] = wc_get_checkout_url();
		return $result;
	}

	/**
	 * Add one item to the cart unless it was already added from this reminder.
	 *
	 * @param object $item     Item row.
	 * @param object $reminder Reminder row.
	 * @param array  $result   Result (by reference).
	 */
	private function add_item( $item, $reminder, array &$result ) {
		$product_id   = (int) $item->product_id;
		$variation_id = (int) $item->variation_id;
		$product      = wc_get_product( $variation_id ? $variation_id : $product_id );
		$name         = $product ? wp_strip_all_tags( $product->get_name() ) : __( 'A product', 'almostout' );

		if ( ! Checks::available( $product ) ) {
			$result['skipped'][] = $name;
			return;
		}

		$attributes = $variation_id ? $this->variation_attributes( $product, $item ) : array();
		$data       = array( self::CART_ITEM_KEY => (int) $reminder->id );
		$cart_id    = WC()->cart->generate_cart_id( $product_id, $variation_id, $attributes, $data );
		if ( WC()->cart->find_product_in_cart( $cart_id ) ) {
			$result['added'][] = $name; // Already there from an earlier click: do not double the quantity.
			return;
		}

		$added = WC()->cart->add_to_cart( $product_id, max( 1, (int) $item->quantity ), $variation_id, $attributes, $data );
		if ( $added ) {
			$result['added'][] = $name;
		} else {
			$result['skipped'][] = $name;
		}
	}

	/**
	 * Variation attributes, filling "any" attributes from the original order line.
	 *
	 * @param \WC_Product $variation Variation.
	 * @param object      $item      Item row.
	 * @return array
	 */
	private function variation_attributes( $variation, $item ) {
		$attributes = $variation->get_variation_attributes();
		$line       = null;
		$order      = wc_get_order( (int) $item->order_id );
		if ( $order ) {
			$line = $order->get_item( (int) $item->order_item_id );
		}
		foreach ( $attributes as $key => $value ) {
			if ( '' !== (string) $value || ! $line ) {
				continue;
			}
			$from_order = $line->get_meta( substr( $key, strlen( 'attribute_' ) ), true );
			if ( '' !== (string) $from_order ) {
				$attributes[ $key ] = $from_order;
			}
		}
		return $attributes;
	}

	/**
	 * Make sure the WooCommerce session and cart exist for this visitor.
	 *
	 * @return bool
	 */
	private function ensure_cart() {
		if ( ! WC()->cart && function_exists( 'wc_load_cart' ) ) {
			wc_load_cart();
		}
		if ( ! WC()->cart || ! WC()->session ) {
			return false;
		}
		if ( ! WC()->session->has_session() ) {
			WC()->session->set_customer_session_cookie( true );
		}
		return true;
	}

	/**
	 * Add a store notice if possible.
	 *
	 * @param string $message Message.
	 * @param string $type    Notice type.
	 */
	private function notice( $message, $type ) {
		if ( function_exists( 'wc_add_notice' ) && WC()->session ) {
			wc_add_notice( $message, $type );
		}
	}
}
