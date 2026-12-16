<?php
/**
 * Settings defaults and product refill field storage.
 *
 * @package AlmostOut\Tests
 */

namespace AlmostOut\Tests\Integration;

use AlmostOut\Product\RefillFields;
use AlmostOut\Settings;
use AlmostOut\Tests\TestCase;

/**
 * Settings and product tests.
 */
class SettingsAndProductTest extends TestCase {

	public function test_ad_cost_has_no_invented_default() {
		delete_option( Settings::OPTION );
		$this->assertNull( Settings::get( 'ad_cost' ) );
		$this->assertFalse( Settings::has_ad_cost() );
		$this->assertSame( 50, Settings::get( 'return_anyway_pct' ) );
		$this->assertFalse( Settings::get( 'followup_enabled' ) );
	}

	public function test_sanitize_clamps_and_keeps_blank_ad_cost_null() {
		$out = Settings::sanitize(
			array(
				'ad_cost'              => '',
				'return_anyway_pct'    => '150',
				'coupon_amount'        => '250',
				'coupon_type'          => 'percent',
				'reminder_days_before' => '-3',
				'consent_text'         => '  ',
				'evil'                 => 'x',
			)
		);
		$this->assertNull( $out['ad_cost'] );
		$this->assertSame( 100, $out['return_anyway_pct'] );
		$this->assertEquals( 100, $out['coupon_amount'] );
		$this->assertSame( 0, $out['reminder_days_before'] );
		$this->assertSame( Settings::default_consent_text(), $out['consent_text'] );
		$this->assertArrayNotHasKey( 'evil', $out );

		$out = Settings::sanitize( array( 'ad_cost' => '0' ) );
		$this->assertSame( 0.0, $out['ad_cost'], 'Explicit 0 is a real value' );
	}

	public function test_variation_inherits_or_overrides_parent() {
		$parent = new \WC_Product_Variable();
		$parent->set_name( 'Honey' );
		$parent->update_meta_data( RefillFields::META_KEY, 30 );
		$parent->save();

		$inherit = new \WC_Product_Variation();
		$inherit->set_parent_id( $parent->get_id() );
		$inherit->save();

		$override = new \WC_Product_Variation();
		$override->set_parent_id( $parent->get_id() );
		$override->update_meta_data( RefillFields::META_KEY, 60 );
		$override->save();

		$off = new \WC_Product_Variation();
		$off->set_parent_id( $parent->get_id() );
		$off->update_meta_data( RefillFields::META_KEY, 0 );
		$off->save();

		$this->assertSame( 30, RefillFields::for_product( $inherit->get_id() ) );
		$this->assertSame( 60, RefillFields::for_product( $override->get_id() ) );
		$this->assertSame( 0, RefillFields::for_product( $off->get_id() ) );
		$this->assertSame( 0, RefillFields::for_product( $this->make_product()->get_id() ) );
		$this->assertSame( 15, RefillFields::for_product( $this->make_product( array( 'refill_days' => 15 ) ) ) );
	}

	public function test_admin_save_uses_crud_meta() {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		$product = $this->make_product();

		$_POST['almostout_refill_days'] = '21';
		( new RefillFields() )->save_product( $product );
		$product->save();
		$this->assertSame( 21, RefillFields::for_product( $product->get_id() ) );

		$_POST['almostout_refill_days'] = '';
		( new RefillFields() )->save_product( $product );
		$product->save();
		$this->assertSame( '', wc_get_product( $product->get_id() )->get_meta( RefillFields::META_KEY ) );
		unset( $_POST['almostout_refill_days'] );
	}
}
