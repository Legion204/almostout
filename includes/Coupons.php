<?php
/**
 * Follow-up coupons.
 *
 * @package AlmostOut
 */

namespace AlmostOut;

use AlmostOut\Repository\Reminders;

defined( 'ABSPATH' ) || exit;

/**
 * Creates one unique coupon per refill cycle: single use, restricted to the customer's
 * billing email, with expiry, minimum spend and excluded products from the settings.
 */
final class Coupons {

	const META_REMINDER = '_almostout_reminder_id';
	const META_CONTACT  = '_almostout_contact_id';

	/**
	 * Get the cycle's coupon, creating it once. Caller must hold the follow-up claim.
	 *
	 * @param object $reminder Reminder row.
	 * @param object $contact  Contact row (must have an email).
	 * @return \WC_Coupon|null
	 */
	public static function for_reminder( $reminder, $contact ) {
		if ( ! empty( $reminder->coupon_id ) ) {
			$existing = new \WC_Coupon( (int) $reminder->coupon_id );
			return $existing->get_id() ? $existing : null;
		}
		if ( empty( $contact->email ) ) {
			return null;
		}

		$settings = Settings::all();
		$coupon   = new \WC_Coupon();
		$coupon->set_code( self::unique_code() );
		$coupon->set_description(
			/* translators: %d: reminder ID */
			sprintf( __( 'AlmostOut follow-up coupon for refill reminder #%d. Created automatically; single use.', 'almostout' ), (int) $reminder->id )
		);
		$coupon->set_discount_type( 'fixed_cart' === $settings['coupon_type'] ? 'fixed_cart' : 'percent' );
		$coupon->set_amount( (float) $settings['coupon_amount'] );
		$coupon->set_individual_use( false );
		$coupon->set_usage_limit( 1 );
		$coupon->set_usage_limit_per_user( 1 );
		$coupon->set_email_restrictions( array( $contact->email ) );
		$coupon->set_date_expires( self::expiry_timestamp( (int) $settings['coupon_expiry_days'] ) );
		if ( (float) $settings['coupon_min_spend'] > 0 ) {
			$coupon->set_minimum_amount( (float) $settings['coupon_min_spend'] );
		}
		$coupon->set_excluded_product_ids( array_map( 'absint', (array) $settings['coupon_excluded_products'] ) );
		$coupon->update_meta_data( self::META_REMINDER, (int) $reminder->id );
		$coupon->update_meta_data( self::META_CONTACT, (int) $contact->id );
		$coupon->save();

		if ( ! $coupon->get_id() ) {
			return null;
		}
		( new Reminders() )->update( (int) $reminder->id, array( 'coupon_id' => $coupon->get_id() ) );
		return $coupon;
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
	 * Unique, hard-to-guess code like ALMOSTOUT-7KQ2M9XP.
	 *
	 * @return string
	 */
	public static function unique_code() {
		$alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
		do {
			$code = 'ALMOSTOUT-';
			for ( $i = 0; $i < 8; $i++ ) {
				$code .= $alphabet[ random_int( 0, strlen( $alphabet ) - 1 ) ];
			}
		} while ( wc_get_coupon_id_by_code( $code ) );
		return $code;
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
