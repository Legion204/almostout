<?php
/**
 * Public URLs.
 *
 * @package AlmostOut
 */

namespace AlmostOut\Frontend;

defined( 'ABSPATH' ) || exit;

/**
 * Builds reorder and unsubscribe URLs. Tokens are opaque; no customer data in URLs.
 */
final class Urls {

	const REORDER_VAR     = 'almostout_reorder';
	const UNSUBSCRIBE_VAR = 'almostout_unsubscribe';

	/**
	 * Reorder URL.
	 *
	 * @param string $token Raw token.
	 * @return string
	 */
	public static function reorder( $token ) {
		return add_query_arg( self::REORDER_VAR, rawurlencode( $token ), home_url( '/' ) );
	}

	/**
	 * Unsubscribe URL.
	 *
	 * @param string $token Raw token.
	 * @return string
	 */
	public static function unsubscribe( $token ) {
		return add_query_arg( self::UNSUBSCRIBE_VAR, rawurlencode( $token ), home_url( '/' ) );
	}
}
