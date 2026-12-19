<?php
/**
 * Contacts repository.
 *
 * @package AlmostOut
 */

namespace AlmostOut\Repository;

use AlmostOut\Domain\Email;
use AlmostOut\Domain\Phone;
use AlmostOut\Install;

defined( 'ABSPATH' ) || exit;

/**
 * One row per customer (registered or guest).
 *
 * Matching rules:
 * - With an email: match by email hash. If none, adopt a phone-only contact with the
 *   same normalised phone; otherwise create. Contacts with different emails are never
 *   merged, even if they share a phone.
 * - Without an email: match a phone-only contact by normalised phone; otherwise create.
 *
 * Email and email_hash are NULL (never '') when missing.
 */
final class Contacts {

	/**
	 * Table name.
	 *
	 * @return string
	 */
	private function table() {
		return Install::table( 'contacts' );
	}

	/**
	 * Get a contact.
	 *
	 * @param int $id Contact ID.
	 * @return object|null
	 */
	public function find( $id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $this->table(), $id ) );
		return $row ? $row : null;
	}

	/**
	 * Find by email.
	 *
	 * @param string $email Email.
	 * @return object|null
	 */
	public function find_by_email( $email ) {
		global $wpdb;
		$hash = Email::hash( $email );
		if ( null === $hash ) {
			return null;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE email_hash = %s', $this->table(), $hash ) );
		return $row ? $row : null;
	}

	/**
	 * Find a contact without an email by normalised phone.
	 *
	 * @param string $phone_normalized Normalised phone.
	 * @return object|null
	 */
	public function find_phone_only( $phone_normalized ) {
		global $wpdb;
		if ( '' === (string) $phone_normalized ) {
			return null;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE phone_normalized = %s AND email_hash IS NULL ORDER BY id ASC LIMIT 1',
				$this->table(),
				$phone_normalized
			)
		);
		return $row ? $row : null;
	}

	/**
	 * Calling code for a country using WooCommerce data.
	 *
	 * @param string $country ISO country code.
	 * @return string
	 */
	public static function calling_code( $country ) {
		if ( '' === (string) $country || ! function_exists( 'WC' ) || ! WC()->countries ) {
			return '';
		}
		$code = WC()->countries->get_country_calling_code( strtoupper( $country ) );
		return is_array( $code ) ? (string) reset( $code ) : (string) $code;
	}

	/**
	 * Find or create the contact for these customer details, refreshing stored details.
	 *
	 * @param array $data {
	 *     Customer details.
	 *
	 *     @type string $email       Billing email (optional).
	 *     @type string $phone       Billing phone (optional).
	 *     @type string $country     Billing country (optional).
	 *     @type int    $customer_id Customer user ID, 0 for guests.
	 *     @type string $first_name  First name.
	 *     @type string $last_name   Last name.
	 * }
	 * @return int Contact ID.
	 */
	public function resolve( array $data ) {
		$email = Email::normalize( isset( $data['email'] ) ? $data['email'] : '' );
		if ( null !== $email && ! is_email( $email ) ) {
			$email = null;
		}
		$country = isset( $data['country'] ) ? strtoupper( substr( (string) $data['country'], 0, 2 ) ) : '';
		$phone   = isset( $data['phone'] ) ? trim( (string) $data['phone'] ) : '';
		$normal  = Phone::normalize( $phone, self::calling_code( $country ) );

		$details = array(
			'customer_id'      => isset( $data['customer_id'] ) ? absint( $data['customer_id'] ) : 0,
			'first_name'       => isset( $data['first_name'] ) ? substr( (string) $data['first_name'], 0, 100 ) : '',
			'last_name'        => isset( $data['last_name'] ) ? substr( (string) $data['last_name'], 0, 100 ) : '',
			'phone'            => '' === $phone ? null : substr( $phone, 0, 40 ),
			'phone_normalized' => $normal,
			'country'          => '' === $country ? null : $country,
		);

		if ( null !== $email ) {
			$existing = $this->find_by_email( $email );
			if ( $existing ) {
				$this->refresh( $existing, $details );
				return (int) $existing->id;
			}
			if ( null !== $normal ) {
				$phone_only = $this->find_phone_only( $normal );
				if ( $phone_only && $this->adopt_email( (int) $phone_only->id, $email ) ) {
					$this->refresh( $this->find( (int) $phone_only->id ), $details );
					return (int) $phone_only->id;
				}
			}
			return $this->insert( $email, $details );
		}

		if ( null !== $normal ) {
			$phone_only = $this->find_phone_only( $normal );
			if ( $phone_only ) {
				$this->refresh( $phone_only, $details );
				return (int) $phone_only->id;
			}
		}

		return $this->insert( null, $details );
	}

	/**
	 * Give a phone-only contact an email (only if it still has none).
	 *
	 * @param int    $id    Contact ID.
	 * @param string $email Normalised email.
	 * @return bool
	 */
	private function adopt_email( $id, $email ) {
		global $wpdb;
		$wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$updated = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET email = %s, email_hash = %s, updated_at = %s WHERE id = %d AND email_hash IS NULL',
				$this->table(),
				$email,
				Email::hash( $email ),
				current_time( 'mysql', true ),
				$id
			)
		);
		$wpdb->suppress_errors( false );
		return 1 === $updated;
	}

	/**
	 * Insert a contact. If another request inserted the same email meanwhile, return that one.
	 *
	 * @param string|null $email   Normalised email or null.
	 * @param array       $details Details.
	 * @return int
	 */
	private function insert( $email, array $details ) {
		global $wpdb;
		$now = current_time( 'mysql', true );
		$row = array_merge(
			$details,
			array(
				'email'          => $email,
				'email_hash'     => null === $email ? null : Email::hash( $email ),
				'consent_status' => 'none',
				'created_at'     => $now,
				'updated_at'     => $now,
			)
		);

		$wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table.
		$ok = $wpdb->insert( $this->table(), $row );
		$wpdb->suppress_errors( false );

		if ( $ok ) {
			return (int) $wpdb->insert_id;
		}
		if ( null !== $email ) {
			$existing = $this->find_by_email( $email );
			if ( $existing ) {
				return (int) $existing->id;
			}
		}
		return 0;
	}

	/**
	 * Refresh name/phone/country/customer with newer non-empty values.
	 *
	 * @param object|null $contact Existing row.
	 * @param array       $details New details.
	 */
	private function refresh( $contact, array $details ) {
		global $wpdb;
		if ( ! $contact ) {
			return;
		}
		$update = array();
		foreach ( $details as $key => $value ) {
			if ( null === $value || '' === $value || 0 === $value ) {
				continue;
			}
			if ( (string) $contact->$key !== (string) $value ) {
				$update[ $key ] = $value;
			}
		}
		// A phone-only contact is identified by its phone, so it keeps the phone it was matched on.
		if ( null === $contact->email_hash ) {
			unset( $update['phone'], $update['phone_normalized'] );
		}
		if ( ! $update ) {
			return;
		}
		$update['updated_at'] = current_time( 'mysql', true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$wpdb->update( $this->table(), $update, array( 'id' => (int) $contact->id ) );
	}

	/**
	 * Record consent. Only ever grants; an unticked box never withdraws consent.
	 *
	 * @param int         $id       Contact ID.
	 * @param string      $source   'checkout' or 'manual'.
	 * @param string      $text     Consent wording shown / note context.
	 * @param string|null $at       UTC datetime (Y-m-d H:i:s); defaults to now.
	 * @param string      $note     How consent was given (manual).
	 * @param int|null    $order_id Order where consent was given.
	 * @return bool
	 */
	public function record_consent( $id, $source, $text, $at = null, $note = '', $order_id = null ) {
		global $wpdb;
		$source = in_array( $source, array( 'checkout', 'manual' ), true ) ? $source : 'manual';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$result = $wpdb->update(
			$this->table(),
			array(
				'consent_status'   => $source,
				'consent_text'     => (string) $text,
				'consent_at'       => $at ? $at : current_time( 'mysql', true ),
				'consent_note'     => '' === (string) $note ? null : (string) $note,
				'consent_order_id' => $order_id ? absint( $order_id ) : null,
				'updated_at'       => current_time( 'mysql', true ),
			),
			array( 'id' => (int) $id )
		);
		return false !== $result;
	}

	/**
	 * Mark a contact unsubscribed.
	 *
	 * @param int         $id Contact ID.
	 * @param string|null $at UTC datetime; defaults to now.
	 * @return bool
	 */
	public function unsubscribe( $id, $at = null ) {
		global $wpdb;
		$now = current_time( 'mysql', true );
		$at  = $at ? (string) $at : $now;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$result = $wpdb->update(
			$this->table(),
			array(
				'unsubscribed_at' => $at,
				'updated_at'      => $now,
			),
			array( 'id' => (int) $id )
		);
		return false !== $result;
	}
}
