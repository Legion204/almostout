<?php
/**
 * Email normalisation.
 *
 * @package AlmostOut
 */

namespace AlmostOut\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Email helpers.
 */
final class Email {

	/**
	 * Normalise an email, or null when empty.
	 *
	 * @param mixed $email Raw email.
	 * @return string|null
	 */
	public static function normalize( $email ) {
		$email = strtolower( trim( (string) $email ) );
		return '' === $email ? null : $email;
	}

	/**
	 * Hash of a normalised email, or null when empty.
	 *
	 * @param mixed $email Raw email.
	 * @return string|null
	 */
	public static function hash( $email ) {
		$email = self::normalize( $email );
		return null === $email ? null : hash( 'sha256', $email );
	}
}
