<?php
/**
 * Phone number normalisation for wa.me links and matching.
 *
 * @package AlmostOut
 */

namespace AlmostOut\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Normalises phone numbers to international digits without "+" (as wa.me expects).
 */
final class Phone {

	/**
	 * Normalise a phone number.
	 *
	 * @param mixed  $raw          Raw phone as entered.
	 * @param string $calling_code Country calling code for the billing country, e.g. "880" or "+880".
	 * @return string|null Digits only, e.g. "8801712345678", or null when not usable.
	 */
	public static function normalize( $raw, $calling_code = '' ) {
		$raw = trim( (string) $raw );
		if ( '' === $raw ) {
			return null;
		}
		$calling_code = preg_replace( '/\D+/', '', (string) $calling_code );
		$has_plus     = 0 === strpos( ltrim( $raw ), '+' );
		$digits       = preg_replace( '/\D+/', '', $raw );

		if ( '' === $digits ) {
			return null;
		}

		if ( $has_plus ) {
			$number = $digits;
		} elseif ( 0 === strpos( $digits, '00' ) ) {
			$number = substr( $digits, 2 );
		} elseif ( '' !== $calling_code && 0 === strpos( $digits, $calling_code ) && strlen( $digits ) >= 11 ) {
			// Already includes the country code, written without "+".
			$number = $digits;
		} elseif ( '' !== $calling_code ) {
			// National format: drop trunk prefix "0" and add the country code.
			$national = ltrim( $digits, '0' );
			if ( strlen( $national ) < 6 ) {
				return null;
			}
			$number = $calling_code . $national;
		} else {
			return null;
		}

		$length = strlen( $number );
		if ( $length < 8 || $length > 15 || '0' === $number[0] ) {
			return null;
		}
		return $number;
	}
}
