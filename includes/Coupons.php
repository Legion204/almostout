<?php
/**
 * Follow-up coupons and coupons made by hand for one customer.
 *
 * @package AlmostOut
 */

namespace AlmostOut;

use AlmostOut\Repository\Reminders;

defined( 'ABSPATH' ) || exit;

/**
 * Every coupon is unique, single use and restricted to the customer's billing email. The
 * follow-up creates at most one per refill cycle, with the terms from the settings.
 */
final class Coupons {

	const META_REMINDER = '_almostout_reminder_id';
	const META_CONTACT  = '_almostout_contact_id';
	const META_MANUAL   = '_almostout_manual';

	/** Option: code prefixes used so far besides the default, to recognise deleted coupons. */
	const PREFIXES_OPTION = 'almostout_coupon_prefixes';

	/**
	 * Get the cycle's coupon, creating it once. Caller must hold the follow-up claim.
	 * A coupon the store owner made for this customer is used if it still works.
	 *
	 * @param object $reminder Reminder row.
	 * @param object $contact  Contact row (must have an email).
	 * @return \WC_Coupon|null
	 */
	public static function for_reminder( $reminder, $contact ) {
		if ( ! empty( $reminder->coupon_id ) ) {
			$existing = new \WC_Coupon( (int) $reminder->coupon_id );
			if ( ! $existing->get_id() ) {
				return null;
			}
			if ( ! $existing->get_meta( self::META_MANUAL, true ) || self::is_usable( $existing ) ) {
				return $existing;
			}
		}
		if ( empty( $contact->email ) ) {
			return null;
		}
		$coupon = self::create(
			$contact,
			Settings::all(),
			/* translators: %d: reminder ID */
			sprintf( __( 'AlmostOut follow-up coupon for refill reminder #%d. Created automatically; single use.', 'almostout' ), (int) $reminder->id ),
			(int) $reminder->id
		);
		if ( $coupon ) {
			( new Reminders() )->update( (int) $reminder->id, array( 'coupon_id' => $coupon->get_id() ) );
		}
		return $coupon;
	}

	/**
	 * The coupon the store owner made by hand for this reminder's customer, if it still works.
	 * Never creates one.
	 *
	 * @param object $reminder Reminder row.
	 * @return \WC_Coupon|null
	 */
	public static function personal_for( $reminder ) {
		if ( empty( $reminder->coupon_id ) ) {
			return null;
		}
		$coupon = new \WC_Coupon( (int) $reminder->coupon_id );
		return self::is_usable( $coupon ) && $coupon->get_meta( self::META_MANUAL, true ) ? $coupon : null;
	}

	/**
	 * Create a coupon by hand for one customer and attach it to their open reminders, so
	 * reorder links apply it, the reminder email shows it, and a later follow-up email offers
	 * it instead of a second one.
	 *
	 * @param object $contact Contact row.
	 * @param array  $terms   coupon_type, coupon_amount, coupon_expiry_days, coupon_min_spend.
	 * @return \WC_Coupon|null
	 */
	public static function for_customer( $contact, array $terms ) {
		$reminders = new Reminders();
		$open      = array_values( $reminders->open_for_contact( (int) $contact->id ) );
		$coupon    = self::create(
			$contact,
			$terms + Settings::all(),
			__( 'AlmostOut coupon created by hand for one customer; single use.', 'almostout' ),
			$open ? (int) $open[0]->id : 0,
			true
		);
		if ( $coupon ) {
			foreach ( $open as $reminder ) {
				$reminders->update( (int) $reminder->id, array( 'coupon_id' => $coupon->get_id() ) );
			}
		}
		return $coupon;
	}

	/**
	 * Create a single-use coupon, restricted to the customer's email if there is one.
	 *
	 * @param object $contact     Contact row.
	 * @param array  $terms       Coupon settings (see Settings::defaults()).
	 * @param string $description Description for the store owner.
	 * @param int    $reminder_id Reminder the coupon counts for, or 0.
	 * @param bool   $manual      Whether the store owner made it by hand.
	 * @return \WC_Coupon|null
	 */
	private static function create( $contact, array $terms, $description, $reminder_id, $manual = false ) {
		$coupon = new \WC_Coupon();
		$coupon->set_code( self::unique_code() );
		$coupon->set_description( $description );
		$coupon->set_discount_type( 'fixed_cart' === $terms['coupon_type'] ? 'fixed_cart' : 'percent' );
		$coupon->set_amount( (float) $terms['coupon_amount'] );
		$coupon->set_individual_use( false );
		$coupon->set_usage_limit( 1 );
		$coupon->set_usage_limit_per_user( 1 );
		$coupon->set_email_restrictions( empty( $contact->email ) ? array() : array( $contact->email ) );
		$coupon->set_date_expires( self::expiry_timestamp( (int) $terms['coupon_expiry_days'] ) );
		if ( (float) $terms['coupon_min_spend'] > 0 ) {
			$coupon->set_minimum_amount( (float) $terms['coupon_min_spend'] );
		}
		$coupon->set_excluded_product_ids( array_map( 'absint', (array) $terms['coupon_excluded_products'] ) );
		if ( $reminder_id ) {
			$coupon->update_meta_data( self::META_REMINDER, (int) $reminder_id );
		}
		if ( $manual ) {
			$coupon->update_meta_data( self::META_MANUAL, 'yes' );
		}
		$coupon->update_meta_data( self::META_CONTACT, (int) $contact->id );
		$coupon->save();
		return $coupon->get_id() ? $coupon : null;
	}

	/**
	 * AlmostOut coupons of a contact, newest first: follow-up coupons and those made by hand.
	 *
	 * @param int $contact_id Contact ID.
	 * @param int $limit      Most coupons to return.
	 * @return \WC_Coupon[]
	 */
	public static function of_contact( $contact_id, $limit = 5 ) {
		$ids = get_posts(
			array(
				'post_type'   => 'shop_coupon',
				'post_status' => 'publish',
				'fields'      => 'ids',
				'numberposts' => (int) $limit,
				'orderby'     => 'ID',
				'meta_key'    => self::META_CONTACT, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- One customer's page, limited.
				'meta_value'  => (int) $contact_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- One customer's page, limited.
			)
		);
		return array_map(
			static function ( $id ) {
				return new \WC_Coupon( $id );
			},
			$ids
		);
	}

	/**
	 * Expiry: end of the day, N days from now, in the store timezone.
	 *
	 * @param int $days Days valid.
	 * @return int Timestamp.
	 */
	public static function expiry_timestamp( $days ) {
		$end = new \DateTimeImmutable( 'now', wp_timezone() );
		return $end->modify( '+' . max( 1, (int) $days ) . ' days' )->setTime( 23, 59, 59 )->getTimestamp();
	}

	/**
	 * Unique, hard-to-guess code like ALMOSTOUT-7KQ2M9XP. The owner chooses the part before
	 * the last hyphen in Settings; the 8 random characters are always added.
	 *
	 * @return string
	 */
	public static function unique_code() {
		$prefix = (string) Settings::get( 'coupon_prefix' );
		$used   = self::used_prefixes();
		if ( ! in_array( $prefix, $used, true ) ) {
			$used[] = $prefix;
			update_option( self::PREFIXES_OPTION, $used, false );
		}
		$alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
		do {
			$code = $prefix . '-';
			for ( $i = 0; $i < 8; $i++ ) {
				$code .= $alphabet[ random_int( 0, strlen( $alphabet ) - 1 ) ];
			}
		} while ( wc_get_coupon_id_by_code( $code ) );
		return $code;
	}

	/**
	 * Every prefix coupon codes have started with, the default included.
	 *
	 * @return string[]
	 */
	private static function used_prefixes() {
		return array_values( array_unique( array_merge( array( Settings::DEFAULT_COUPON_PREFIX ), (array) get_option( self::PREFIXES_OPTION, array() ) ) ) );
	}

	/**
	 * Whether a coupon was made by AlmostOut; returns its reminder ID or 0.
	 *
	 * @param \WC_Coupon|string $coupon Coupon or code.
	 * @return int
	 */
	public static function reminder_of( $coupon ) {
		if ( ! $coupon instanceof \WC_Coupon ) {
			$coupon = new \WC_Coupon( (string) $coupon );
		}
		return $coupon->get_id() ? (int) $coupon->get_meta( self::META_REMINDER, true ) : 0;
	}

	/**
	 * Whether AlmostOut made the coupon with this code, for a reminder or by hand. A deleted
	 * coupon is recognised by its code, so orders that used it keep their discount.
	 *
	 * @param string $code Coupon code.
	 * @return bool
	 */
	public static function is_ours( $code ) {
		$coupon = new \WC_Coupon( (string) $code );
		if ( ! $coupon->get_id() ) {
			$prefixes = implode( '|', array_map( 'preg_quote', self::used_prefixes() ) );
			return 1 === preg_match( '/^(?:' . $prefixes . ')-[a-hj-np-z2-9]{8}$/i', (string) $code );
		}
		foreach ( array( self::META_REMINDER, self::META_CONTACT, self::META_MANUAL ) as $key ) {
			if ( $coupon->get_meta( $key, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether the coupon can still be used (exists, not expired, not used up).
	 *
	 * @param \WC_Coupon $coupon Coupon.
	 * @return bool
	 */
	public static function is_usable( $coupon ) {
		if ( ! $coupon instanceof \WC_Coupon || ! $coupon->get_id() || 'publish' !== get_post_status( $coupon->get_id() ) ) {
			return false;
		}
		$expires = $coupon->get_date_expires();
		if ( $expires && $expires->getTimestamp() < time() ) {
			return false;
		}
		return ! $coupon->get_usage_limit() || $coupon->get_usage_count() < $coupon->get_usage_limit();
	}

	/**
	 * Human label for the discount, e.g. "10%" or "৳100.00".
	 *
	 * @param \WC_Coupon $coupon Coupon.
	 * @return string
	 */
	public static function label( $coupon ) {
		if ( $coupon->is_type( 'percent' ) ) {
			return wc_format_localized_decimal( (string) (float) $coupon->get_amount() ) . '%';
		}
		return html_entity_decode( wp_strip_all_tags( wc_price( $coupon->get_amount() ) ), ENT_QUOTES, 'UTF-8' );
	}
}
