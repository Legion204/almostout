<?php
/**
 * Base test case with helpers.
 *
 * @package AlmostOut\Tests
 */

namespace AlmostOut\Tests;

/**
 * Integration test base.
 */
abstract class TestCase extends \WP_UnitTestCase {

	/**
	 * Create a simple product.
	 *
	 * @param array $props Extra props: refill_days, price, stock_status.
	 * @return \WC_Product_Simple
	 */
	protected function make_product( array $props = array() ) {
		$product = new \WC_Product_Simple();
		$product->set_name( isset( $props['name'] ) ? $props['name'] : 'Test Ghee 500g' );
		$product->set_regular_price( isset( $props['price'] ) ? $props['price'] : '10' );
		$product->set_status( 'publish' );
		if ( isset( $props['stock_status'] ) ) {
			$product->set_stock_status( $props['stock_status'] );
		}
		if ( isset( $props['refill_days'] ) ) {
			$product->update_meta_data( \AlmostOut\Product\RefillFields::META_KEY, $props['refill_days'] );
		}
		$product->save();
		return $product;
	}

	/**
	 * UTC datetime helper.
	 *
	 * @param string $time Time string.
	 * @return \DateTimeImmutable
	 */
	protected function utc( $time ) {
		return new \DateTimeImmutable( $time, new \DateTimeZone( 'UTC' ) );
	}
}
