<?php
/**
 * Random tokens; only hashes are stored.
 *
 * @package AlmostOut
 */

namespace AlmostOut\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Token generation and hashing.
 */
final class Token {

	/**
	 * Generate a URL-safe random token (256 bits).
	 *
	 * @return string 43 characters.
	 */
	public static function generate() {
		return rtrim( strtr( base64_encode( random_bytes( 32 ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- URL-safe encoding of random bytes.
	}

	/**
	 * Hash a token for storage and lookup.
	 *
	 * @param string $token Raw token.
	 * @return string 64 hex characters.
	 */
	public static function hash( $token ) {
		return hash( 'sha256', (string) $token );
	}

	/**
	 * Whether a string looks like a token we issued (cheap pre-check before a DB lookup).
	 *
	 * @param mixed $token Raw input.
	 * @return bool
	 */
	public static function is_well_formed( $token ) {
		return is_string( $token ) && 1 === preg_match( '/^[A-Za-z0-9_-]{43}$/', $token );
	}
}
