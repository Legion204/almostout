<?php
/**
 * Optional reminder consent checkbox at checkout (classic and block checkout).
 *
 * @package AlmostOut
 */

namespace AlmostOut\Checkout;

use AlmostOut\Repository\Contacts;
use AlmostOut\Scheduler;
use AlmostOut\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Saves consent, its exact wording and date on the order (CRUD), and on the contact.
 * An unticked box never withdraws earlier consent.
 */
final class Consent {

	const FIELD_ID       = 'almostout/consent';
	const BLOCK_META_KEY = '_wc_other/almostout/consent';
	const META_CONSENT   = '_almostout_consent';
	const META_TEXT      = '_almostout_consent_text';
	const META_DATE      = '_almostout_consent_date';
	const POST_FIELD     = 'almostout_consent';

	/**
	 * Register hooks.
	 */
	public function register() {
		if ( Settings::get( 'consent_enabled' ) ) {
			add_action( 'woocommerce_init', array( $this, 'register_block_field' ) );
			add_action( 'woocommerce_review_order_before_submit', array( $this, 'render_classic_field' ) );
		}
		add_action( 'woocommerce_checkout_create_order', array( $this, 'save_classic' ), 10, 2 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( $this, 'save_block' ), 10, 1 );
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'record_on_contact_by_id' ), 20, 1 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'record_on_contact' ), 20, 1 );
		add_action( 'woocommerce_admin_order_data_after_billing_address', array( $this, 'render_admin' ) );
	}

	/**
	 * Block checkout: optional checkbox in the "Additional order information" area.
	 */
	public function register_block_field() {
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			return;
		}
		woocommerce_register_additional_checkout_field(
			array(
				'id'                         => self::FIELD_ID,
				'label'                      => Settings::get( 'consent_text' ),
				'optionalLabel'              => Settings::get( 'consent_text' ),
				'location'                   => 'order',
				'type'                       => 'checkbox',
				'required'                   => false,
				'show_in_order_confirmation' => false,
			)
		);
	}

	/**
	 * Classic checkout: unticked checkbox above the place-order button.
	 */
	public function render_classic_field() {
		echo '<div class="almostout-consent">';
		woocommerce_form_field(
			self::POST_FIELD,
			array(
				'type'     => 'checkbox',
				'class'    => array( 'form-row-wide' ),
				'label'    => esc_html( Settings::get( 'consent_text' ) ),
				'required' => false,
				'default'  => 0,
			),
			0
		);
		echo '</div>';
	}

	/**
	 * Classic checkout save. WooCommerce verified the checkout nonce before this hook.
	 *
	 * @param \WC_Order $order Order.
	 * @param array     $data  Posted data.
	 */
	public function save_classic( $order, $data ) {
		unset( $data );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by WC_Checkout::process_checkout().
		$ticked = Settings::get( 'consent_enabled' ) && ! empty( $_POST[ self::POST_FIELD ] );
		$this->apply_to_order( $order, $ticked );
	}

	/**
	 * Block checkout save: the field value has already been stored by WooCommerce.
	 *
	 * @param \WC_Order $order Order.
	 */
	public function save_block( $order ) {
		$value  = $order->get_meta( self::BLOCK_META_KEY, true );
		$ticked = Settings::get( 'consent_enabled' ) && ( true === $value || '1' === (string) $value );
		$this->apply_to_order( $order, $ticked );
	}

	/**
	 * Store consent on the order (without saving; the caller saves).
	 *
	 * @param \WC_Order $order  Order.
	 * @param bool      $ticked Whether the box was ticked.
	 */
	public function apply_to_order( $order, $ticked ) {
		if ( $ticked ) {
			$order->update_meta_data( self::META_CONSENT, 'yes' );
			$order->update_meta_data( self::META_TEXT, (string) Settings::get( 'consent_text' ) );
			$order->update_meta_data( self::META_DATE, current_time( 'mysql', true ) );
		} else {
			// This order did not consent. Earlier consent on the contact is untouched.
			$order->delete_meta_data( self::META_CONSENT );
			$order->delete_meta_data( self::META_TEXT );
			$order->delete_meta_data( self::META_DATE );
		}
	}

	/**
	 * Whether an order carries consent.
	 *
	 * @param \WC_Order $order Order.
	 * @return bool
	 */
	public static function order_has_consent( $order ) {
		return 'yes' === $order->get_meta( self::META_CONSENT, true );
	}

	/**
	 * Classic hook passes an ID.
	 *
	 * @param int $order_id Order ID.
	 */
	public function record_on_contact_by_id( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( $order ) {
			$this->record_on_contact( $order );
		}
	}

	/**
	 * After checkout: resolve the contact and record consent if the box was ticked.
	 *
	 * @param \WC_Order $order Order.
	 * @return int Contact ID (0 if none).
	 */
	public function record_on_contact( $order ) {
		if ( ! $order instanceof \WC_Order ) {
			return 0;
		}
		$contacts   = new Contacts();
		$contact_id = $contacts->resolve( self::contact_data( $order ) );
		self::sync_from_order( $order, $contact_id );
		return $contact_id;
	}

	/**
	 * Copy consent from an order to the contact if the order's consent is newer than
	 * both the contact's existing consent and any unsubscribe. Never withdraws consent.
	 *
	 * @param \WC_Order $order      Order.
	 * @param int       $contact_id Contact ID.
	 * @return bool True if consent was recorded now.
	 */
	public static function sync_from_order( $order, $contact_id ) {
		if ( ! $contact_id || ! self::order_has_consent( $order ) ) {
			return false;
		}
		$date = (string) $order->get_meta( self::META_DATE, true );
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $date ) ) {
			$date = current_time( 'mysql', true );
		}
		$contacts = new Contacts();
		$contact  = $contacts->find( $contact_id );
		if ( ! $contact ) {
			return false;
		}
		$ts = strtotime( $date . ' UTC' );
		if ( ! empty( $contact->consent_at ) && strtotime( $contact->consent_at . ' UTC' ) >= $ts ) {
			return false;
		}
		if ( ! empty( $contact->unsubscribed_at ) && strtotime( $contact->unsubscribed_at . ' UTC' ) >= $ts ) {
			return false;
		}
		$contacts->record_consent( $contact_id, 'checkout', (string) $order->get_meta( self::META_TEXT, true ), $date, '', $order->get_id() );
		Scheduler::instance()->schedule_contact( $contact_id );
		return true;
	}

	/**
	 * Contact details from an order.
	 *
	 * @param \WC_Order $order Order.
	 * @return array
	 */
	public static function contact_data( $order ) {
		return array(
			'email'       => $order->get_billing_email(),
			'phone'       => $order->get_billing_phone(),
			'country'     => $order->get_billing_country(),
			'customer_id' => $order->get_customer_id(),
			'first_name'  => $order->get_billing_first_name(),
			'last_name'   => $order->get_billing_last_name(),
		);
	}

	/**
	 * Show consent on the admin order screen.
	 *
	 * @param \WC_Order $order Order.
	 */
	public function render_admin( $order ) {
		echo '<p class="almostout-order-consent"><strong>' . esc_html__( 'Refill reminder consent (AlmostOut):', 'almostout' ) . '</strong><br />';
		if ( self::order_has_consent( $order ) ) {
			$date = (string) $order->get_meta( self::META_DATE, true );
			$ts   = strtotime( $date . ' UTC' );
			/* translators: %s: date and time */
			echo esc_html( sprintf( __( 'Given at checkout on %s', 'almostout' ), $ts ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $ts ) : $date ) );
			echo '<br /><em>' . esc_html( (string) $order->get_meta( self::META_TEXT, true ) ) . '</em>';
		} else {
			esc_html_e( 'Not given with this order.', 'almostout' );
		}
		echo '</p>';
	}
}
