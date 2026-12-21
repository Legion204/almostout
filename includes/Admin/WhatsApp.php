<?php
/**
 * "Message on WhatsApp" button: opens wa.me with a prefilled message, one customer at a time.
 *
 * @package AlmostOut
 */

namespace AlmostOut\Admin;

use AlmostOut\Domain\ContactStatus;
use AlmostOut\Emails\ReminderEmail;
use AlmostOut\Frontend\Urls;
use AlmostOut\Repository\Contacts;
use AlmostOut\Repository\Events;
use AlmostOut\Repository\Links;
use AlmostOut\Repository\Reminders;
use AlmostOut\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Nothing is sent by the plugin: the store owner sends the message from WhatsApp.
 */
final class WhatsApp {

	const ACTION = 'almostout_whatsapp';

	/**
	 * Register hooks.
	 */
	public function register() {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle_request' ) );
	}

	/**
	 * Nonce action for a reminder.
	 *
	 * @param int $reminder_id Reminder ID.
	 * @return string
	 */
	public static function nonce_action( $reminder_id ) {
		return self::ACTION . '_' . (int) $reminder_id;
	}

	/**
	 * Button markup (a small POST form that opens WhatsApp in a new tab).
	 *
	 * @param int  $reminder_id Reminder ID.
	 * @param bool $primary     Whether this is the row's main action.
	 * @return string
	 */
	public static function button( $reminder_id, $primary = false ) {
		return sprintf(
			'<form method="post" action="%1$s" target="_blank" class="almostout-inline-form"><input type="hidden" name="action" value="%2$s"><input type="hidden" name="reminder" value="%3$d">%4$s<button type="submit" class="button button-small%7$s" aria-label="%5$s">%6$s%8$s</button></form>',
			esc_url( admin_url( 'admin-post.php' ) ),
			esc_attr( self::ACTION ),
			(int) $reminder_id,
			wp_nonce_field( self::nonce_action( $reminder_id ), '_wpnonce', false, false ),
			esc_attr__( 'Message on WhatsApp (opens in a new tab)', 'almostout' ),
			Ui::icon( 'whatsapp' ),
			$primary ? ' button-primary' : '',
			esc_html__( 'WhatsApp', 'almostout' )
		);
	}

	/**
	 * Fill the message template.
	 *
	 * @param string $template Template with {first_name}, {products}, {reorder_link}, {store_name}.
	 * @param array  $values   Values for those placeholders (without braces).
	 * @return string
	 */
	public static function message( $template, array $values ) {
		$replace = array();
		foreach ( array( 'first_name', 'products', 'reorder_link', 'store_name' ) as $key ) {
			$replace[ '{' . $key . '}' ] = isset( $values[ $key ] ) ? (string) $values[ $key ] : '';
		}
		$text = strtr( (string) $template, $replace );
		// A missing first name should not leave "Hi ," behind.
		$text = preg_replace( '/ +([,.!?])/', '$1', $text );
		return trim( preg_replace( '/[ \t]{2,}/', ' ', $text ) );
	}

	/**
	 * The wa.me URL.
	 *
	 * @param string $phone Normalised phone (digits with country code).
	 * @param string $text  Message.
	 * @return string
	 */
	public static function url( $phone, $text ) {
		return 'https://wa.me/' . preg_replace( '/\D+/', '', (string) $phone ) . '?text=' . rawurlencode( $text );
	}

	/**
	 * Prepare the WhatsApp message for a reminder and record it as opened.
	 *
	 * @param int $reminder_id Reminder ID.
	 * @return string|\WP_Error The wa.me URL.
	 */
	public static function open( $reminder_id ) {
		$reminders = new Reminders();
		$reminder  = $reminders->find( (int) $reminder_id );
		if ( ! $reminder || 'open' !== $reminder->status ) {
			return new \WP_Error( 'almostout_closed', __( 'This customer is no longer due for a refill.', 'almostout' ) );
		}
		$contact = ( new Contacts() )->find( (int) $reminder->contact_id );
		if ( ! ContactStatus::can_whatsapp( $contact ) ) {
			return new \WP_Error( 'almostout_no_whatsapp', __( 'This customer unsubscribed, has not agreed to reminders, or has no usable phone number.', 'almostout' ) );
		}

		$names = array();
		foreach ( $reminders->items( (int) $reminder->id, 'open' ) as $item ) {
			$product = wc_get_product( $item->variation_id ? (int) $item->variation_id : (int) $item->product_id );
			if ( $product ) {
				$names[] = wp_strip_all_tags( $product->get_name() );
			}
		}
		if ( ! $names ) {
			return new \WP_Error( 'almostout_closed', __( 'This customer is no longer due for a refill.', 'almostout' ) );
		}

		$link = ( new Links() )->create( (int) $reminder->id, Links::CHANNEL_WHATSAPP, new \DateTimeImmutable( $reminder->due_at, new \DateTimeZone( 'UTC' ) ) );
		if ( ! $link ) {
			return new \WP_Error( 'almostout_link', __( 'Could not create the reorder link. Please try again.', 'almostout' ) );
		}

		$text = self::message(
			(string) Settings::get( 'whatsapp_message' ),
			array(
				'first_name'   => $contact->first_name,
				'products'     => ReminderEmail::product_list( $names ),
				'reorder_link' => Urls::reorder( $link['token'] ),
				'store_name'   => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			)
		);

		Events::log(
			Events::WHATSAPP_OPENED,
			array(
				'reminder_id' => (int) $reminder->id,
				'contact_id'  => (int) $contact->id,
				'link_id'     => (int) $link['id'],
			)
		);
		$reminders->update( (int) $reminder->id, array( 'whatsapp_opened_at' => current_time( 'mysql', true ) ) );

		return self::url( $contact->phone_normalized, $text );
	}

	/**
	 * Allow redirecting to WhatsApp.
	 *
	 * @param string[] $hosts Allowed hosts.
	 * @return string[]
	 */
	public static function allow_host( $hosts ) {
		$hosts[] = 'wa.me';
		return $hosts;
	}

	/**
	 * Admin-post handler.
	 */
	public function handle_request() {
		$reminder_id = isset( $_POST['reminder'] ) ? absint( $_POST['reminder'] ) : 0;
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'almostout' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::nonce_action( $reminder_id ) );

		$url = self::open( $reminder_id );
		if ( is_wp_error( $url ) ) {
			wp_die( esc_html( $url->get_error_message() ), esc_html__( 'WhatsApp', 'almostout' ), array( 'back_link' => true ) );
		}
		add_filter( 'allowed_redirect_hosts', array( __CLASS__, 'allow_host' ) );
		wp_safe_redirect( $url );
		exit;
	}
}
