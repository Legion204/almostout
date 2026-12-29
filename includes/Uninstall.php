<?php
/**
 * Uninstall cleanup.
 *
 * @package AlmostOut
 */

namespace AlmostOut;

defined( 'ABSPATH' ) || exit;

/**
 * Always stops scheduled jobs. Deletes data only if the store owner opted in under Settings.
 *
 * Orders are never changed: the consent record and the reminder reference saved on an
 * order stay part of that order's history.
 */
final class Uninstall {

	const OPTIONS = array(
		'almostout_settings',
		'almostout_db_version',
		'almostout_scan',
		'almostout_checklist_hidden',
		'almostout_test_email_sent_at',
		'almostout_list_unsubscribe_dropped',
		'almostout_restore_jobs',
		'almostout_coupon_prefixes',
		'woocommerce_almostout_reminder_settings',
		'woocommerce_almostout_followup_settings',
	);

	/**
	 * Run for the current site.
	 */
	public static function run() {
		self::unschedule();
		delete_transient( 'almostout_sweep_checked' );

		$settings = get_option( 'almostout_settings', array() );
		if ( is_array( $settings ) && ! empty( $settings['delete_data_on_uninstall'] ) ) {
			self::delete_data();
		}
	}

	/**
	 * Cancel pending jobs, with or without Action Scheduler loaded.
	 */
	private static function unschedule() {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), Scheduler::GROUP );
			return;
		}
		global $wpdb;
		$actions = $wpdb->prefix . 'actionscheduler_actions';
		$groups  = $wpdb->prefix . 'actionscheduler_groups';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall without Action Scheduler loaded.
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $actions ) ) ) !== $actions ) {
			return;
		}
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE %i a INNER JOIN %i g ON g.group_id = a.group_id SET a.status = 'canceled' WHERE g.slug = %s AND a.status = 'pending'",
				$actions,
				$groups,
				Scheduler::GROUP
			)
		);
		// phpcs:enable
	}

	/**
	 * Delete everything AlmostOut stored.
	 */
	private static function delete_data() {
		global $wpdb;

		// Coupons AlmostOut created.
		$coupon_ids = get_posts(
			array(
				'post_type'   => 'shop_coupon',
				'post_status' => 'any',
				'fields'      => 'ids',
				'numberposts' => -1,
				'meta_query'  => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Uninstall.
					'relation' => 'OR', // Not every coupon has a reminder, and erased customers are removed from theirs.
					array(
						'key'     => Coupons::META_REMINDER,
						'compare' => 'EXISTS',
					),
					array(
						'key'     => Coupons::META_CONTACT,
						'compare' => 'EXISTS',
					),
				),
			)
		);
		foreach ( $coupon_ids as $coupon_id ) {
			wp_delete_post( $coupon_id, true );
		}

		// Refill days on products and variations.
		delete_post_meta_by_key( Product\RefillFields::META_KEY );

		foreach ( Install::TABLES as $suffix ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Removing our own tables on uninstall, as the owner chose.
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', Install::table( $suffix ) ) );
		}

		foreach ( self::OPTIONS as $option ) {
			delete_option( $option );
		}
		// One-time admin notices and other transients.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Finding our transients by prefix.
		$names = $wpdb->get_col( $wpdb->prepare( 'SELECT option_name FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like( '_transient_almostout_' ) . '%' ) );
		foreach ( $names as $name ) {
			delete_transient( substr( $name, strlen( '_transient_' ) ) );
		}
	}
}
