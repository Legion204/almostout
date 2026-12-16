<?php
/**
 * Unsubscribe tokens repository.
 *
 * @package AlmostOut
 */

namespace AlmostOut\Repository;

use AlmostOut\Domain\Token;
use AlmostOut\Install;

defined( 'ABSPATH' ) || exit;

/**
 * Per-contact unsubscribe tokens. They do not expire, so an old email can always
 * be used to unsubscribe. Only hashes are stored.
 */
final class UnsubscribeTokens {

	/**
	 * Table name.
	 *
	 * @return string
	 */
	private function table() {
		return Install::table( 'unsubscribe_tokens' );
	}

	/**
	 * Create a token for a contact.
	 *
	 * @param int $contact_id Contact ID.
	 * @return string|null Raw token.
	 */
	public function create( $contact_id ) {
		global $wpdb;
		$token = Token::generate();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table.
		$ok = $wpdb->insert(
			$this->table(),
			array(
				'contact_id' => (int) $contact_id,
				'token_hash' => Token::hash( $token ),
				'created_at' => current_time( 'mysql', true ),
			)
		);
		return $ok ? $token : null;
	}

	/**
	 * Contact ID for a raw token.
	 *
	 * @param mixed $token Raw token.
	 * @return int|null
	 */
	public function find_contact_id( $token ) {
		global $wpdb;
		if ( ! Token::is_well_formed( $token ) ) {
			return null;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$id = $wpdb->get_var( $wpdb->prepare( 'SELECT contact_id FROM %i WHERE token_hash = %s', $this->table(), Token::hash( $token ) ) );
		return null === $id ? null : (int) $id;
	}
}
