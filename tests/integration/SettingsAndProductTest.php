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

	public function test_product_field_shows_the_saved_refill_days_and_loads_its_styles() {
		require_once WC_ABSPATH . 'includes/admin/wc-meta-box-functions.php';
		global $product_object;
		$product_object = $this->make_product( array( 'name' => 'Ghee', 'refill_days' => 30 ) );
		ob_start();
		( new RefillFields() )->render_product_field();
		$html           = ob_get_clean();
		$product_object = null;
		$this->assertMatchesRegularExpression( '/name="almostout_refill_days"[^>]* value="30"/', $html );
		$this->assertStringContainsString( 'aria-describedby="almostout-refill-help"', $html );

		$menu = new \AlmostOut\Admin\Menu();
		foreach ( array( 'post' => false, 'product' => true ) as $type => $loaded ) {
			wp_dequeue_style( 'almostout-admin' );
			set_current_screen( $type );
			$menu->enqueue( 'post.php' );
			$this->assertSame( $loaded, wp_style_is( 'almostout-admin' ), $type );
		}
	}

	/**
	 * Saving the page untouched must change nothing: a field missing from the form would silently reset its setting.
	 */
	public function test_saving_the_settings_page_unchanged_keeps_every_setting() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$product = $this->make_product( array( 'name' => 'Ghee' ) );
		foreach ( array( true, false ) as $on ) {
			\AlmostOut\Settings::update(
				array(
					'auto_send'                => $on,
					'reminder_days_before'     => 4,
					'group_window_days'        => 9,
					'consent_mode'             => $on ? 'opt_in' : 'opt_out',
					'consent_text'             => 'Yes & "please"',
					'optout_text'              => 'No <3 thanks',
					'followup_enabled'         => $on,
					'followup_days_after'      => 6,
					'coupon_type'              => 'fixed_cart',
					'coupon_amount'            => 12.5,
					'coupon_expiry_days'       => 8,
					'coupon_min_spend'         => 20,
					'coupon_excluded_products' => array( $product->get_id() ),
					'whatsapp_message'         => 'Hi {first_name}: {reorder_link}',
					'ad_cost'                  => $on ? 150.25 : null,
					'return_anyway_pct'        => 40,
					'cost_per_email'           => 0.01,
					'cost_per_whatsapp'        => 0.05,
					'delete_data_on_uninstall' => $on,
				)
			);
			$page = new \AlmostOut\Admin\SettingsPage();
			ob_start();
			$page->render();
			$html = ob_get_clean();

			$doc = new \DOMDocument();
			libxml_use_internal_errors( true );
			$doc->loadHTML( '<?xml encoding="utf-8"?>' . $html );
			libxml_clear_errors();
			$pairs = array();
			foreach ( ( new \DOMXPath( $doc ) )->query( '//form[@id="almostout-settings-form"]//*[starts-with(@name, "almostout_settings[")]' ) as $el ) {
				$name = rawurlencode( $el->getAttribute( 'name' ) ) . '=';
				if ( 'select' === $el->nodeName ) {
					foreach ( $el->getElementsByTagName( 'option' ) as $option ) {
						if ( $option->hasAttribute( 'selected' ) ) {
							$pairs[] = $name . rawurlencode( $option->getAttribute( 'value' ) );
						}
					}
				} elseif ( 'textarea' === $el->nodeName ) {
					$pairs[] = $name . rawurlencode( $el->textContent );
				} elseif ( ! in_array( $el->getAttribute( 'type' ), array( 'checkbox', 'radio' ), true ) || $el->hasAttribute( 'checked' ) ) {
					$pairs[] = $name . rawurlencode( $el->getAttribute( 'value' ) );
				}
			}
			parse_str( implode( '&', $pairs ), $post );
			$this->assertEquals( \AlmostOut\Settings::all(), $page->sanitize( $post['almostout_settings'] ) );
		}
	}

	public function test_settings_page_sends_the_test_email_from_its_own_form() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator', 'user_email' => 'owner@example.com' ) ) );
		ob_start();
		( new \AlmostOut\Admin\SettingsPage() )->render();
		$html = ob_get_clean();
		$this->assertSame( 2, substr_count( $html, '<form' ) );
		$this->assertStringContainsString( 'class="button" form="almostout-test-form"', $html );
		$this->assertStringContainsString( 'class="button button-primary" form="almostout-settings-form"', $html );
		$this->assertMatchesRegularExpression( '/name="recipient" form="almostout-test-form" value="owner@example.com"/', $html );
	}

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
