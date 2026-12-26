<?php
/**
 * QA: HPOS compatibility. The whole QA suite runs twice — with HPOS (default) and with
 * ALMOSTOUT_TESTS_HPOS=no on the legacy posts storage — and this class proves which
 * storage each run really used.
 *
 * @package AlmostOut\Tests
 */

namespace AlmostOut\Tests\QA;

use AlmostOut\Attribution;
use AlmostOut\Checkout\Consent;
use AlmostOut\Sender;
use Automattic\WooCommerce\Utilities\OrderUtil;

/**
 * HPOS.
 */
class HposTest extends QaTestCase {

	public function test_the_requested_order_storage_is_active() {
		$want_hpos = 'no' !== getenv( 'ALMOSTOUT_TESTS_HPOS' );
		$this->assertSame( $want_hpos, OrderUtil::custom_orders_table_usage_is_enabled() );
		$order = $this->make_order( array( 'items' => array() ) );
		$this->assertSame( $want_hpos ? 'shop_order' : 'shop_order', $order->get_type() );
		$this->assertSame( $want_hpos, ! get_post( $order->get_id() ) || 'shop_order_placehold' === get_post_type( $order->get_id() ) );
	}

	public function test_order_meta_is_read_and_written_through_woocommerce_crud_only() {
		$order = $this->make_order( array( 'items' => array() ) );
		$order->update_meta_data( Attribution::META_REMINDER, 5 );
		$order->save();
		$fresh = wc_get_order( $order->get_id() );
		$this->assertSame( 'yes', $fresh->get_meta( Consent::META_CONSENT ) );
		$this->assertSame( '5', (string) $fresh->get_meta( Attribution::META_REMINDER ) );
		if ( OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$this->assertSame( '', (string) get_post_meta( $order->get_id(), Consent::META_CONSENT, true ), 'nothing in wp_postmeta under HPOS' );
		}
	}

	public function test_send_time_repurchase_lookup_works_on_this_storage() {
		$product = $this->make_product( array( 'refill_days' => 30 ) );
		$this->completed( $product, 1, array( 'completed_days' => 28 ) );
		$id = (int) $this->reminder()->id;
		// A later paid order that AlmostOut never processed (e.g. imported): found by billing email at send time.
		remove_all_actions( 'woocommerce_order_status_processing' );
		$this->make_order( array( 'items' => array( array( $product, 1 ) ), 'email' => 'RAHIM@example.com', 'status' => 'processing', 'created_days' => 0 ) );
		$this->assertSame( 'cancelled', ( new Sender() )->send_reminder( $id ) );
		$this->assertSame( 'bought_again', $this->fresh( $id )->close_reason );
		$this->assertCount( 0, $this->mails_to( 'rahim@example.com' ) );
	}
}
