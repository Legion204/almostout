<?php
/**
 * Personal data export and erasure (Tools → Export / Erase Personal Data).
 *
 * @package AlmostOut
 */

namespace AlmostOut;

use AlmostOut\Domain\ContactStatus;
use AlmostOut\Repository\Contacts;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the exporter, the eraser and the suggested privacy policy text.
 */
final class Privacy {

	const PER_PAGE = 100;

	/**
	 * Register hooks.
	 */
	public function register() {
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'add_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'add_eraser' ) );
		add_action( 'admin_init', array( $this, 'policy_text' ) );
	}

	/**
	 * Add the exporter.
	 *
	 * @param array $exporters Exporters.
	 * @return array
	 */
	public function add_exporter( $exporters ) {
		$exporters['almostout'] = array(
			'exporter_friendly_name' => __( 'AlmostOut refill reminders', 'almostout' ),
			'callback'               => array( __CLASS__, 'export' ),
		);
		return $exporters;
	}

	/**
	 * Add the eraser.
	 *
	 * @param array $erasers Erasers.
	 * @return array
	 */
	public function add_eraser( $erasers ) {
		$erasers['almostout'] = array(
			'eraser_friendly_name' => __( 'AlmostOut refill reminders', 'almostout' ),
			'callback'             => array( __CLASS__, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * Suggested privacy policy text.
	 */
	public function policy_text() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$text  = '<p>' . esc_html__( 'When you order from us, we store your name, email address, phone number and which products you bought, so we can remind you shortly before you are likely to run out. If you agreed to reminders or asked not to get them, we store when and how. Each reminder includes a link to unsubscribe at any time, and you can also tick a box at checkout.', 'almostout' ) . '</p>';
		$text .= '<p>' . esc_html__( 'We record when a reminder is sent, when its reorder link is used, and whether an order was placed through it. This information stays on this website and is not sent to any other service. You can ask us to export or erase it.', 'almostout' ) . '</p>';
		wp_add_privacy_policy_content( __( 'AlmostOut – Reorder Reminders', 'almostout' ), wp_kses_post( $text ) );
	}

	/**
	 * Date in the store timezone, or empty.
	 *
	 * @param string|null $utc UTC datetime.
	 * @return string
	 */
	private static function date( $utc ) {
		return $utc ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( $utc . ' UTC' ) ) : '';
	}

	/**
	 * Exporter callback.
	 *
	 * @param string $email Email address.
	 * @param int    $page  Page, from 1.
	 * @return array
	 */
	public static function export( $email, $page = 1 ) {
		global $wpdb;
		$page    = max( 1, (int) $page );
		$contact = ( new Contacts() )->find_by_email( $email );
		if ( ! $contact ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}

		$data = array();
		if ( 1 === $page ) {
			$consent = ContactStatus::consent_label( $contact );
			$labels  = array(
				'consent'      => __( 'Agreed to refill reminders', 'almostout' ),
				'unsubscribed' => __( 'Unsubscribed', 'almostout' ),
				'no_consent'   => __( 'Has not agreed to refill reminders', 'almostout' ),
				'default'      => __( 'Gets refill reminders unless unsubscribed', 'almostout' ),
			);
			$fields  = array(
				__( 'Email', 'almostout' )           => (string) $contact->email,
				__( 'Name', 'almostout' )            => trim( $contact->first_name . ' ' . $contact->last_name ),
				__( 'Phone', 'almostout' )           => (string) $contact->phone,
				__( 'Reminder status', 'almostout' ) => $labels[ $consent ],
				__( 'Agreed on', 'almostout' )       => self::date( $contact->consent_at ),
				__( 'Agreed to this wording', 'almostout' ) => (string) $contact->consent_text,
				__( 'How you agreed', 'almostout' )  => 'manual' === $contact->consent_status ? (string) $contact->consent_note : ( 'checkout' === $contact->consent_status ? __( 'Checkbox at checkout', 'almostout' ) : '' ),
				__( 'Unsubscribed on', 'almostout' ) => self::date( $contact->unsubscribed_at ),
			);
			$rows    = array();
			foreach ( $fields as $name => $value ) {
				if ( '' !== $value ) {
					$rows[] = array(
						'name'  => $name,
						'value' => $value,
					);
				}
			}
			$data[] = array(
				'group_id'          => 'almostout-contact',
				'group_label'       => __( 'Refill reminders', 'almostout' ),
				'group_description' => __( 'Your refill reminder settings.', 'almostout' ),
				'item_id'           => 'almostout-contact-' . (int) $contact->id,
				'data'              => $rows,
			);
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom tables.
		$items  = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT i.*, r.reminder_sent_at, r.followup_sent_at FROM %i i INNER JOIN %i r ON r.id = i.reminder_id WHERE i.contact_id = %d ORDER BY i.id LIMIT %d OFFSET %d',
				Install::table( 'reminder_items' ),
				Install::table( 'reminders' ),
				$contact->id,
				self::PER_PAGE,
				( $page - 1 ) * self::PER_PAGE
			)
		);
		$status = array(
			'open'      => __( 'Waiting', 'almostout' ),
			'reordered' => __( 'Bought again', 'almostout' ),
			'cancelled' => __( 'Cancelled', 'almostout' ),
		);
		foreach ( (array) $items as $item ) {
			$product = wc_get_product( $item->variation_id ? (int) $item->variation_id : (int) $item->product_id );
			$rows    = array(
				array(
					'name'  => __( 'Product', 'almostout' ),
					'value' => $product ? wp_strip_all_tags( $product->get_name() ) : '#' . (int) $item->product_id,
				),
				array(
					'name'  => __( 'Quantity', 'almostout' ),
					'value' => (int) $item->quantity,
				),
				array(
					'name'  => __( 'Order', 'almostout' ),
					'value' => '#' . (int) $item->order_id,
				),
				array(
					'name'  => __( 'Expected to run out', 'almostout' ),
					'value' => self::date( $item->due_at ),
				),
				array(
					'name'  => __( 'Status', 'almostout' ),
					'value' => isset( $status[ $item->status ] ) ? $status[ $item->status ] : $item->status,
				),
			);
			if ( $item->reminder_sent_at ) {
				$rows[] = array(
					'name'  => __( 'Reminder email sent', 'almostout' ),
					'value' => self::date( $item->reminder_sent_at ),
				);
			}
			if ( $item->followup_sent_at ) {
				$rows[] = array(
					'name'  => __( 'Follow-up email sent', 'almostout' ),
					'value' => self::date( $item->followup_sent_at ),
				);
			}
			$data[] = array(
				'group_id'          => 'almostout-items',
				'group_label'       => __( 'Refill reminder products', 'almostout' ),
				'group_description' => __( 'Products we planned to remind you about.', 'almostout' ),
				'item_id'           => 'almostout-item-' . (int) $item->id,
				'data'              => $rows,
			);
		}

		return array(
			'data' => $data,
			'done' => count( (array) $items ) < self::PER_PAGE,
		);
	}

	/**
	 * Eraser callback. Removes the contact and everything linked to it. Order results and the
	 * event log keep their anonymous amounts and counts (for the dashboard) but lose the link
	 * to the person.
	 *
	 * @param string $email Email address.
	 * @param int    $page  Page (unused: everything is erased at once).
	 * @return array
	 */
	public static function erase( $email, $page = 1 ) {
		unset( $page );
		$result  = array(
			'items_removed'  => false,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
		$contact = ( new Contacts() )->find_by_email( $email );
		if ( ! $contact ) {
			return $result;
		}
		self::erase_contact( (int) $contact->id );
		$result['items_removed'] = true;
		return $result;
	}

	/**
	 * Delete a contact and all its AlmostOut data.
	 *
	 * @param int $contact_id Contact ID.
	 */
	public static function erase_contact( $contact_id ) {
		global $wpdb;
		$contact_id = (int) $contact_id;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom tables.
		$reminder_ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE contact_id = %d', Install::table( 'reminders' ), $contact_id ) ) );

		foreach ( $reminder_ids as $reminder_id ) {
			Scheduler::instance()->unschedule( $reminder_id, Scheduler::HOOK_SEND );
			Scheduler::instance()->unschedule( $reminder_id, Scheduler::HOOK_FOLLOWUP );
		}

		// Coupons carry the email address as a restriction.
		$coupon_ids = get_posts(
			array(
				'post_type'   => 'shop_coupon',
				'post_status' => 'any',
				'fields'      => 'ids',
				'numberposts' => -1,
				'meta_key'    => Coupons::META_CONTACT, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Erasure, rare.
				'meta_value'  => $contact_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Erasure, rare.
			)
		);
		foreach ( $coupon_ids as $coupon_id ) {
			$coupon = new \WC_Coupon( $coupon_id );
			if ( $coupon->get_usage_count() > 0 ) {
				// Used: orders refer to it, so keep the coupon but remove the person from it.
				$coupon->set_email_restrictions( array() );
				$coupon->set_used_by( array() );
				$coupon->delete_meta_data( Coupons::META_CONTACT );
				$coupon->save();
			} else {
				wp_delete_post( $coupon_id, true );
			}
		}

		if ( $reminder_ids ) {
			$in   = implode( ',', array_fill( 0, count( $reminder_ids ), '%d' ) );
			$args = array_merge( array( Install::table( 'links' ) ), $reminder_ids );
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $in holds %d placeholders only.
			$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE reminder_id IN ($in)", $args ) );
			$wpdb->query( $wpdb->prepare( "UPDATE %i SET reminder_id = NULL, contact_id = NULL, link_id = NULL, order_id = NULL WHERE reminder_id IN ($in)", array_merge( array( Install::table( 'events' ) ), $reminder_ids ) ) );
			$wpdb->query( $wpdb->prepare( "UPDATE %i SET reminder_id = NULL, contact_id = NULL WHERE reminder_id IN ($in)", array_merge( array( Install::table( 'order_results' ) ), $reminder_ids ) ) );
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		}
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET reminder_id = NULL, contact_id = NULL, link_id = NULL, order_id = NULL WHERE contact_id = %d', Install::table( 'events' ), $contact_id ) );
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET reminder_id = NULL, contact_id = NULL WHERE contact_id = %d', Install::table( 'order_results' ), $contact_id ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE contact_id = %d', Install::table( 'reminder_items' ), $contact_id ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE contact_id = %d', Install::table( 'reminders' ), $contact_id ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE contact_id = %d', Install::table( 'unsubscribe_tokens' ), $contact_id ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id = %d', Install::table( 'contacts' ), $contact_id ) );
		// phpcs:enable
	}
}
