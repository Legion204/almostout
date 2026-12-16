<?php
/**
 * Reorder links repository.
 *
 * @package AlmostOut
 */

namespace AlmostOut\Repository;

use AlmostOut\Domain\Token;
use AlmostOut\Install;
use AlmostOut\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Reorder links. Only the token hash is stored. Every link is its own row, so creating
 * a new link never invalidates earlier ones.
 */
final class Links {

	const CHANNEL_REMINDER = 'reminder';
	const CHANNEL_FOLLOWUP = 'followup';
	const CHANNEL_WHATSAPP = 'whatsapp';

	/**
	 * Table name.
	 *
	 * @return string
	 */
	private function table() {
		return Install::table( 'links' );
	}

	/**
	 * Expiry = 30 days after the due date or after creation, whichever is later.
	 *
	 * @param \DateTimeImmutable $due     Due date.
	 * @param \DateTimeImmutable $created Creation time.
	 * @return \DateTimeImmutable UTC.
	 */
	public static function expiry( \DateTimeImmutable $due, \DateTimeImmutable $created ) {
		$base = $due > $created ? $due : $created;
		return $base->setTimezone( new \DateTimeZone( 'UTC' ) )->modify( '+' . Settings::LINK_LIFETIME_DAYS . ' days' );
	}

	/**
	 * Create a link.
	 *
	 * @param int                     $reminder_id Reminder ID.
	 * @param string                  $channel     One of the CHANNEL_* constants.
	 * @param \DateTimeImmutable      $due         Reminder due date.
	 * @param \DateTimeImmutable|null $now         Creation time (for tests); defaults to now.
	 * @return array{id:int, token:string, expires_at:string}|null Raw token is returned once and never stored.
	 */
	public function create( $reminder_id, $channel, \DateTimeImmutable $due, $now = null ) {
		global $wpdb;
		if ( ! in_array( $channel, array( self::CHANNEL_REMINDER, self::CHANNEL_FOLLOWUP, self::CHANNEL_WHATSAPP ), true ) ) {
			return null;
		}
		$now     = $now instanceof \DateTimeImmutable ? $now : new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );
		$token   = Token::generate();
		$expires = self::expiry( $due, $now )->format( 'Y-m-d H:i:s' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table.
		$ok = $wpdb->insert(
			$this->table(),
			array(
				'reminder_id' => (int) $reminder_id,
				'channel'     => $channel,
				'token_hash'  => Token::hash( $token ),
				'expires_at'  => $expires,
				'created_at'  => $now->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' ),
			)
		);
		if ( ! $ok ) {
			return null;
		}
		return array(
			'id'         => (int) $wpdb->insert_id,
			'token'      => $token,
			'expires_at' => $expires,
		);
	}

	/**
	 * Find a link by raw token if it has not expired.
	 *
	 * @param mixed                   $token Raw token.
	 * @param \DateTimeImmutable|null $now   Current time (for tests).
	 * @return object|null
	 */
	public function find_valid( $token, $now = null ) {
		global $wpdb;
		if ( ! Token::is_well_formed( $token ) ) {
			return null;
		}
		$now = $now instanceof \DateTimeImmutable ? $now : new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table; must not be cached.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE token_hash = %s AND expires_at > %s',
				$this->table(),
				Token::hash( $token ),
				$now->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' )
			)
		);
		return $row ? $row : null;
	}

	/**
	 * Delete all links for reminders (privacy erasure / uninstall helpers).
	 *
	 * @param int[] $reminder_ids Reminder IDs.
	 */
	public function delete_for_reminders( array $reminder_ids ) {
		global $wpdb;
		$reminder_ids = array_filter( array_map( 'absint', $reminder_ids ) );
		if ( ! $reminder_ids ) {
			return;
		}
		$placeholders = implode( ',', array_fill( 0, count( $reminder_ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Placeholder list is built from %d only.
		$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE reminder_id IN ($placeholders)", array_merge( array( $this->table() ), $reminder_ids ) ) );
	}
}
