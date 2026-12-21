<?php
/**
 * Stage F: uninstall.
 *
 * @package AlmostOut\Tests
 */

namespace AlmostOut\Tests\Integration;

use AlmostOut\Coupons;
use AlmostOut\Install;
use AlmostOut\Product\RefillFields;
use AlmostOut\Scheduler;
use AlmostOut\Settings;
use AlmostOut\Tests\TestCase;
use AlmostOut\Uninstall;

/**
 * Uninstall tests.
 */
class UninstallTest extends TestCase {

	/**
	 * Whether a table exists.
	 *
	 * @param string $suffix Table suffix.
	 * @return bool
	 */
	private function table_exists( $suffix ) {
		global $wpdb;
		$name = Install::table( $suffix );
		return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $name ) ) === $name;
	}

	/**
	 * A pending reminder send.
	 *
	 * @return int Reminder ID.
	 */
	private function pending_send() {
		$product           = $this->make_product( array( 'refill_days' => 30 ) );
		$order             = $this->make_order( array( 'items' => array( array( $product, 1 ) ), 'completed_days' => 25 ) );
		$this->created_ids = array( $order, $product );
		$this->process( $order );
		$id = (int) $this->reminders_for( 'rahim@example.com' )[0]->id;
		$this->assertNotFalse( $this->next_send( $id ) );
		return $id;
	}

	/**
	 * Order and product made by pending_send().
	 *
	 * @var \WC_Data[]
	 */
	private $created_ids = array();

	public function test_keeps_data_unless_opted_in_but_always_stops_jobs() {
		Settings::update( array( 'delete_data_on_uninstall' => false ) );
		$id = $this->pending_send();

		Uninstall::run();

		$this->assertFalse( $this->next_send( $id ) );
		foreach ( Install::TABLES as $suffix ) {
			$this->assertTrue( $this->table_exists( $suffix ), $suffix );
		}
		$this->assertNotFalse( get_option( Settings::OPTION ) );
		$this->assertCount( 1, $this->reminders_for( 'rahim@example.com' ) );
	}

	public function test_deletes_everything_when_opted_in() {
		global $wpdb;
		Settings::update( array( 'delete_data_on_uninstall' => true ) );
		$id      = $this->pending_send();
		$product = $this->make_product( array( 'refill_days' => 15 ) );

		$ours = new \WC_Coupon();
		$ours->set_code( 'almostout-test1' );
		$ours->update_meta_data( Coupons::META_REMINDER, $id );
		$ours->save();
		$by_hand = new \WC_Coupon(); // Made on the customer page, without an open reminder.
		$by_hand->set_code( 'almostout-test2' );
		$by_hand->update_meta_data( Coupons::META_CONTACT, 1 );
		$by_hand->save();
		$theirs = new \WC_Coupon();
		$theirs->set_code( 'summer-sale' );
		$theirs->save();
		update_option( 'woocommerce_almostout_reminder_settings', array( 'enabled' => 'yes' ) );
		set_transient( 'almostout_flash_1', array( 'x' ), 60 );

		// Real DROP TABLE (the test database only): the suite normally rewrites it to DROP TEMPORARY TABLE.
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		try {
			Uninstall::run();

			$this->assertFalse( $this->next_send( $id ) );
			foreach ( Install::TABLES as $suffix ) {
				$this->assertFalse( $this->table_exists( $suffix ), $suffix );
			}
			foreach ( Uninstall::OPTIONS as $option ) {
				$this->assertFalse( get_option( $option ), $option );
			}
			$this->assertFalse( get_transient( 'almostout_flash_1' ) );
			$this->assertSame( '', get_post_meta( $product->get_id(), RefillFields::META_KEY, true ) );
			$this->assertNull( get_post( $ours->get_id() ) );
			$this->assertNull( get_post( $by_hand->get_id() ) );
			$this->assertNotNull( get_post( $theirs->get_id() ) );
		} finally {
			// DROP TABLE commits, so clean up for real and restore the schema for the other tests.
			wp_delete_post( $theirs->get_id(), true );
			wp_delete_post( $product->get_id(), true );
			foreach ( $this->created_ids as $object ) {
				$object->delete( true );
			}
			delete_option( Settings::OPTION );
			Install::install();
			$wpdb->query( 'COMMIT' );
			add_filter( 'query', array( $this, '_create_temporary_tables' ) );
			add_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		}
		$this->assertTrue( $this->table_exists( 'contacts' ) );
	}
}
