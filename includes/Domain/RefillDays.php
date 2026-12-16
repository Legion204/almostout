<?php
/**
 * Refill days resolution.
 *
 * @package AlmostOut
 */

namespace AlmostOut\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves refill days for a product or variation.
 */
final class RefillDays {

	/**
	 * Parse a stored or submitted value. Blank stays blank ('' = not set).
	 *
	 * @param mixed $value Raw value.
	 * @return string|int '' when not set, otherwise a non-negative integer.
	 */
	public static function parse( $value ) {
		if ( null === $value || '' === trim( (string) $value ) ) {
			return '';
		}
		return max( 0, min( 3650, (int) $value ) );
	}

	/**
	 * Effective refill days. A blank variation value inherits the parent; 0 on the
	 * variation turns reminders off for it even if the parent has a value.
	 *
	 * @param mixed $own    Value on the product or variation.
	 * @param mixed $parent_value Value on the parent product (for variations), else null.
	 * @return int 0 means reminders are off.
	 */
	public static function resolve( $own, $parent_value = null ) {
		$own = self::parse( $own );
		if ( '' !== $own ) {
			return (int) $own;
		}
		$parent_value = self::parse( $parent_value );
		return '' === $parent_value ? 0 : (int) $parent_value;
	}
}
