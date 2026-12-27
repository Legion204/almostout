<?php
/**
 * Installation and versioned database upgrades.
 *
 * @package AlmostOut
 */

namespace AlmostOut;

defined( 'ABSPATH' ) || exit;

/**
 * Creates and upgrades custom tables.
 */
final class Install {

	/**
	 * Current schema version. Bump when the schema changes and add an upgrade step.
	 */
	const DB_VERSION = '3';

	/**
	 * Option that stores the installed schema version.
	 */
	const DB_VERSION_OPTION = 'almostout_db_version';

	/**
	 * Table suffixes (without prefix).
	 */
	const TABLES = array( 'contacts', 'reminders', 'reminder_items', 'links', 'unsubscribe_tokens', 'events', 'order_results' );

	/**
	 * Upgrade steps keyed by the version they upgrade to. Each runs once, in order,
	 * after dbDelta has brought the table structure up to date.
	 *
	 * @return array<string, callable>
	 */
	private static function upgrade_steps() {
		return array(
			'2' => array( __CLASS__, 'upgrade_to_2' ),
			'3' => array( __CLASS__, 'upgrade_to_3' ),
		);
	}

	/**
	 * Option set when jobs may be missing (after activation, or when Action Scheduler did not
	 * take one): the time from which Scheduler::maybe_restore_jobs() puts them back.
	 */
	const RESTORE_JOBS_OPTION = 'almostout_restore_jobs';

	/**
	 * Activation hook. Deactivation removed every job, so the planned reminders and
	 * follow-ups are scheduled again on the next request, once Action Scheduler is ready
	 * (see Scheduler::maybe_restore_jobs()).
	 */
	public static function activate() {
		self::install();
		update_option( self::RESTORE_JOBS_OPTION, 1, false );
		delete_transient( 'almostout_sweep_checked' ); // Recreate the hourly sweep straight away.
	}

	/**
	 * Deactivation hook: stop scheduled jobs, keep all data.
	 */
	public static function deactivate() {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), 'almostout' );
		}
		delete_transient( 'almostout_sweep_checked' );
	}

	/**
	 * Run install if the stored schema version is behind.
	 */
	public static function maybe_upgrade() {
		if ( get_option( self::DB_VERSION_OPTION ) !== self::DB_VERSION ) {
			self::install();
		}
	}

	/**
	 * Create or update tables, then run pending upgrade steps.
	 */
	public static function install() {
		$installed = (string) get_option( self::DB_VERSION_OPTION, '0' );

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( self::schema() );

		foreach ( self::upgrade_steps() as $version => $callback ) {
			if ( version_compare( $installed, (string) $version, '<' ) && is_callable( $callback ) ) {
				call_user_func( $callback );
			}
		}

		update_option( self::DB_VERSION_OPTION, self::DB_VERSION, true );

		if ( false === get_option( Settings::OPTION ) ) {
			add_option( Settings::OPTION, Settings::defaults(), '', true );
		}
	}

	/**
	 * Version 2: backfill reminder_items.order_created_at (added by dbDelta) from the orders.
	 */
	public static function upgrade_to_2() {
		global $wpdb;
		$table = self::table( 'reminder_items' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table, one-off upgrade.
		$order_ids = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT order_id FROM %i WHERE order_created_at IS NULL', $table ) );
		foreach ( $order_ids as $order_id ) {
			$order = function_exists( 'wc_get_order' ) ? wc_get_order( (int) $order_id ) : false;
			if ( ! $order || ! $order->get_date_created() ) {
				continue;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table, one-off upgrade.
			$wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET order_created_at = %s WHERE order_id = %d AND order_created_at IS NULL',
					$table,
					gmdate( 'Y-m-d H:i:s', $order->get_date_created()->getTimestamp() ),
					$order_id
				)
			);
		}
	}

	/**
	 * Version 3: figures behind the savings estimate no longer have defaults. Earlier versions
	 * saved a message cost of 0 and an organic reorder rate of 50 without asking, so those
	 * become "not set". A rate saved together with an acquisition cost is kept.
	 */
	public static function upgrade_to_3() {
		$settings = get_option( Settings::OPTION );
		if ( ! is_array( $settings ) ) {
			return;
		}
		foreach ( array( 'cost_per_email', 'cost_per_whatsapp' ) as $key ) {
			if ( isset( $settings[ $key ] ) && 0.0 === (float) $settings[ $key ] ) {
				$settings[ $key ] = null;
			}
		}
		if ( ! isset( $settings['ad_cost'] ) && isset( $settings['return_anyway_pct'] ) && 50.0 === (float) $settings['return_anyway_pct'] ) {
			$settings['return_anyway_pct'] = null;
		}
		update_option( Settings::OPTION, $settings, true );
	}

	/**
	 * Full table name for a suffix.
	 *
	 * @param string $suffix Table suffix, e.g. 'contacts'.
	 * @return string
	 */
	public static function table( $suffix ) {
		global $wpdb;
		return $wpdb->prefix . 'almostout_' . $suffix;
	}

	/**
	 * Schema for dbDelta. Formatting (two spaces after PRIMARY KEY, one field per line) matters.
	 *
	 * All datetimes are UTC.
	 *
	 * @return string
	 */
	public static function schema() {
		global $wpdb;
		$collate = $wpdb->get_charset_collate();
		$p       = $wpdb->prefix . 'almostout_';

		return "CREATE TABLE {$p}contacts (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  email varchar(254) DEFAULT NULL,
  email_hash char(64) DEFAULT NULL,
  customer_id bigint(20) unsigned NOT NULL DEFAULT 0,
  first_name varchar(100) NOT NULL DEFAULT '',
  last_name varchar(100) NOT NULL DEFAULT '',
  phone varchar(40) DEFAULT NULL,
  phone_normalized varchar(20) DEFAULT NULL,
  country char(2) DEFAULT NULL,
  consent_status varchar(10) NOT NULL DEFAULT 'none',
  consent_text text DEFAULT NULL,
  consent_at datetime DEFAULT NULL,
  consent_note text DEFAULT NULL,
  consent_order_id bigint(20) unsigned DEFAULT NULL,
  unsubscribed_at datetime DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY email_hash (email_hash),
  KEY phone_normalized (phone_normalized),
  KEY customer_id (customer_id)
) $collate;
CREATE TABLE {$p}reminders (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  contact_id bigint(20) unsigned NOT NULL,
  status varchar(20) NOT NULL DEFAULT 'open',
  close_reason varchar(30) DEFAULT NULL,
  source varchar(10) NOT NULL DEFAULT 'live',
  due_at datetime NOT NULL,
  remind_at datetime DEFAULT NULL,
  followup_at datetime DEFAULT NULL,
  reminder_state varchar(20) NOT NULL DEFAULT 'none',
  reminder_claimed_at datetime DEFAULT NULL,
  reminder_attempts smallint(5) unsigned NOT NULL DEFAULT 0,
  reminder_sent_at datetime DEFAULT NULL,
  followup_state varchar(20) NOT NULL DEFAULT 'none',
  followup_claimed_at datetime DEFAULT NULL,
  followup_sent_at datetime DEFAULT NULL,
  coupon_id bigint(20) unsigned DEFAULT NULL,
  whatsapp_opened_at datetime DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY contact_id (contact_id),
  KEY status_due (status,due_at),
  KEY reminder_state (reminder_state,remind_at),
  KEY followup_state (followup_state,followup_at)
) $collate;
CREATE TABLE {$p}reminder_items (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  reminder_id bigint(20) unsigned NOT NULL,
  contact_id bigint(20) unsigned NOT NULL,
  order_id bigint(20) unsigned NOT NULL,
  order_item_id bigint(20) unsigned NOT NULL,
  product_id bigint(20) unsigned NOT NULL,
  variation_id bigint(20) unsigned NOT NULL DEFAULT 0,
  quantity int(10) unsigned NOT NULL DEFAULT 1,
  order_created_at datetime DEFAULT NULL,
  due_at datetime NOT NULL,
  status varchar(20) NOT NULL DEFAULT 'open',
  close_reason varchar(30) DEFAULT NULL,
  reorder_order_id bigint(20) unsigned DEFAULT NULL,
  closed_at datetime DEFAULT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY order_item_id (order_item_id),
  KEY reminder_id (reminder_id),
  KEY order_id (order_id),
  KEY contact_product (contact_id,product_id,status)
) $collate;
CREATE TABLE {$p}links (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  reminder_id bigint(20) unsigned NOT NULL,
  channel varchar(20) NOT NULL,
  token_hash char(64) NOT NULL,
  expires_at datetime NOT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY token_hash (token_hash),
  KEY reminder_id (reminder_id)
) $collate;
CREATE TABLE {$p}unsubscribe_tokens (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  contact_id bigint(20) unsigned NOT NULL,
  token_hash char(64) NOT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY token_hash (token_hash),
  KEY contact_id (contact_id)
) $collate;
CREATE TABLE {$p}events (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  type varchar(30) NOT NULL,
  reminder_id bigint(20) unsigned DEFAULT NULL,
  contact_id bigint(20) unsigned DEFAULT NULL,
  link_id bigint(20) unsigned DEFAULT NULL,
  order_id bigint(20) unsigned DEFAULT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY type_created (type,created_at),
  KEY reminder_id (reminder_id)
) $collate;
CREATE TABLE {$p}order_results (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  order_id bigint(20) unsigned NOT NULL,
  reminder_id bigint(20) unsigned DEFAULT NULL,
  contact_id bigint(20) unsigned DEFAULT NULL,
  attribution varchar(10) NOT NULL DEFAULT 'link',
  order_status varchar(30) NOT NULL DEFAULT '',
  currency char(3) NOT NULL DEFAULT '',
  revenue decimal(19,4) NOT NULL DEFAULT 0,
  discount decimal(19,4) NOT NULL DEFAULT 0,
  refunded decimal(19,4) NOT NULL DEFAULT 0,
  order_created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY order_id (order_id),
  KEY reminder_id (reminder_id),
  KEY order_created_at (order_created_at)
) $collate;";
	}
}
