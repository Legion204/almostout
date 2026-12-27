<?php
/**
 * Schema and install.
 *
 * @package AlmostOut\Tests
 */

namespace AlmostOut\Tests\Integration;

use AlmostOut\Install;
use AlmostOut\Settings;
use AlmostOut\Tests\TestCase;

/**
 * Install tests.
 */
class InstallTest extends TestCase {

	public function test_all_tables_exist_with_version() {
		global $wpdb;
		foreach ( Install::TABLES as $suffix ) {
			$table = Install::table( $suffix );
			$this->assertSame( $table, $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ), $suffix );
		}
		$this->assertSame( Install::DB_VERSION, get_option( Install::DB_VERSION_OPTION ) );
	}

	/**
	 * Unique keys that duplicate prevention relies on.
	 */
	public function test_unique_indexes() {
		global $wpdb;
		$expected = array(
			'contacts'           => 'email_hash',
			'reminder_items'     => 'order_item_id',
			'links'              => 'token_hash',
			'unsubscribe_tokens' => 'token_hash',
			'order_results'      => 'order_id',
		);
		foreach ( $expected as $suffix => $key ) {
			$row = $wpdb->get_row( $wpdb->prepare( 'SHOW INDEX FROM %i WHERE Key_name = %s', Install::table( $suffix ), $key ) );
			$this->assertNotNull( $row, "$suffix.$key missing" );
			$this->assertSame( '0', (string) $row->Non_unique, "$suffix.$key must be unique" ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SHOW INDEX FROM %i WHERE Key_name = %s', Install::table( 'contacts' ), 'phone_normalized' ) );
		$this->assertNotNull( $row, 'phone_normalized index missing' );
	}

	public function test_tests_run_with_hpos_enabled() {
		$this->assertTrue( \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() );
	}

	public function test_upgrade_to_3_unsets_figures_nobody_entered() {
		$run = static function ( array $figures ) {
			update_option( Settings::OPTION, array_merge( Settings::defaults(), $figures ) );
			update_option( Install::DB_VERSION_OPTION, '2' );
			Install::maybe_upgrade();
			return array_intersect_key( Settings::all(), Settings::SAVINGS_MAX );
		};
		// The old defaults, saved without asking.
		$this->assertSame(
			array( 'ad_cost' => null, 'return_anyway_pct' => null, 'cost_per_email' => null, 'cost_per_whatsapp' => null ),
			$run( array( 'ad_cost' => null, 'return_anyway_pct' => 50, 'cost_per_email' => 0, 'cost_per_whatsapp' => 0.0 ) )
		);
		// What the owner entered is kept.
		$this->assertEquals(
			array( 'ad_cost' => 150, 'return_anyway_pct' => 50, 'cost_per_email' => 0.5, 'cost_per_whatsapp' => null ),
			$run( array( 'ad_cost' => 150, 'return_anyway_pct' => 50, 'cost_per_email' => 0.5, 'cost_per_whatsapp' => 0 ) )
		);
		// Runs once: a 0 entered after the upgrade stays.
		Settings::update( array( 'cost_per_email' => 0 ) );
		Install::maybe_upgrade();
		$this->assertSame( 0.0, Settings::get( 'cost_per_email' ) );
	}

	public function test_upgrade_to_2_backfills_order_dates() {
		global $wpdb;
		$product = $this->make_product( array( 'refill_days' => 30 ) );
		$order   = $this->make_order( array( 'items' => array( array( $product, 1 ) ) ) );
		$this->process( $order );
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET order_created_at = NULL', Install::table( 'reminder_items' ) ) );

		update_option( Install::DB_VERSION_OPTION, '1' );
		Install::maybe_upgrade();

		$this->assertSame( Install::DB_VERSION, get_option( Install::DB_VERSION_OPTION ) );
		$this->assertSame(
			gmdate( 'Y-m-d H:i:s', $order->get_date_created()->getTimestamp() ),
			$wpdb->get_var( $wpdb->prepare( 'SELECT order_created_at FROM %i WHERE order_id = %d', Install::table( 'reminder_items' ), $order->get_id() ) )
		);
	}

	public function test_reinstall_is_idempotent() {
		Install::install();
		Install::install();
		$this->assertSame( Install::DB_VERSION, get_option( Install::DB_VERSION_OPTION ) );
	}

	public function test_reminder_status_has_no_consent_or_email_states() {
		$schema = Install::schema();
		$this->assertStringNotContainsString( 'no_consent', $schema );
		$this->assertStringNotContainsString( 'no_email', $schema );
	}
}
