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

	public function test_the_wordpress_page_fade_is_off_on_our_pages_only() {
		$menu = new \AlmostOut\Admin\Menu();
		foreach ( array( 'toplevel_page_almostout' => false, 'almostout_page_almostout-due' => false, 'almostout_page_almostout-settings' => false, 'index.php' => true, 'post.php' => true ) as $hook => $kept ) {
			set_current_screen( 'post.php' === $hook ? 'product' : $hook );
			wp_enqueue_style( 'wp-view-transitions-admin', 'https://example.com/fade.css' );
			$menu->enqueue( $hook );
			$this->assertSame( $kept, wp_style_is( 'wp-view-transitions-admin' ), $hook );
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
					'coupon_prefix'            => 'MY-SHOP',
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
		// Every section and the save button are in the one settings form.
		$form = substr( $html, strpos( $html, 'id="almostout-settings-form"' ) );
		$form = substr( $form, 0, strpos( $form, '</form>' ) );
		$this->assertSame( 6, substr_count( $form, '<section' ) );
		$this->assertStringContainsString( '<button type="submit" class="button button-primary', $form );
		$this->assertMatchesRegularExpression( '/name="recipient" form="almostout-test-form" value="owner@example.com"/', $html );
	}

	public function test_savings_figures_have_no_invented_default() {
		delete_option( Settings::OPTION );
		foreach ( array_keys( Settings::SAVINGS_MAX ) as $key ) {
			$this->assertNull( Settings::get( $key ), $key );
		}
		$this->assertFalse( Settings::savings_ready() );
		Settings::update( array( 'ad_cost' => 0 ) );
		$this->assertFalse( Settings::savings_ready() );
		Settings::update( array( 'return_anyway_pct' => 0 ) );
		$this->assertTrue( Settings::savings_ready() );
		$this->assertFalse( Settings::get( 'followup_enabled' ) );
	}

	public function test_sanitize_clamps_and_keeps_blank_savings_figures_null() {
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
		$this->assertNull( $out['return_anyway_pct'], 'Out of range is not turned into 100' );
		$this->assertEquals( 100, $out['coupon_amount'] );
		$this->assertSame( 0, $out['reminder_days_before'] );
		$this->assertSame( Settings::default_consent_text(), $out['consent_text'] );
		$this->assertArrayNotHasKey( 'evil', $out );

		$out = Settings::sanitize( array( 'ad_cost' => '0' ) );
		$this->assertSame( 0.0, $out['ad_cost'], 'Explicit 0 is a real value' );
	}

	public function test_coupon_prefix_is_cleaned_or_refused() {
		foreach ( array( 'ghee' => 'GHEE', ' My  shop- ' => 'MY-SHOP', '' => 'ALMOSTOUT', 'A2' => 'A2' ) as $raw => $clean ) {
			$this->assertSame( $clean, Settings::coupon_prefix( $raw ), $raw );
		}
		foreach ( array( 'SAVE%', 'ঘি', '<b>x</b>', '-', str_repeat( 'A', 21 ) ) as $bad ) {
			$this->assertNull( Settings::coupon_prefix( $bad ), $bad );
		}

		// Through the form: a refused prefix keeps the saved one, says so and opens its section.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		Settings::update( array( 'coupon_prefix' => 'GHEE' ) );
		$page = new \AlmostOut\Admin\SettingsPage();
		$out  = $page->sanitize( array( 'coupon_prefix' => 'SAVE%', 'coupon_amount' => '20' ) );
		$this->assertSame( 'GHEE', $out['coupon_prefix'] );
		$this->assertEquals( 20, $out['coupon_amount'] );
		ob_start();
		$page->render();
		$html = ob_get_clean();
		$this->assertStringContainsString( 'data-almostout-show="almostout-followup"', $html );
		$this->assertStringContainsString( 'letters A to Z', $html );
		$this->assertStringContainsString( 'GHEE-7KQ2M9XP', $html );
		$GLOBALS['wp_settings_errors'] = array();
	}

	public function test_savings_numbers_are_read_exactly_or_not_at_all() {
		$this->assertSame( 1000.0, Settings::savings_number( 'ad_cost', '1e3' ) );
		$this->assertSame( 0.0005, Settings::savings_number( 'cost_per_email', ' 0.0005 ' ) );
		$this->assertSame( 37.5, Settings::savings_number( 'return_anyway_pct', '37.5' ) );
		$this->assertSame( 100.0, Settings::savings_number( 'return_anyway_pct', '100' ) );
		foreach ( array( '', 'abc', '12abc', '-1', '1e999', array( 5 ), null, '<b>5</b>' ) as $bad ) {
			$this->assertNull( Settings::savings_number( 'ad_cost', $bad ), var_export( $bad, true ) );
		}
		$this->assertNull( Settings::savings_number( 'return_anyway_pct', '100.1' ) );
		update_option( 'woocommerce_price_decimal_sep', ',' );
		$this->assertSame( 12.5, Settings::savings_number( 'ad_cost', '12,5' ) );
	}

	public function test_invalid_savings_figures_keep_the_saved_value_and_show_an_error() {
		global $wp_settings_errors;
		$wp_settings_errors = array();
		Settings::update( array( 'ad_cost' => 150, 'return_anyway_pct' => 40 ) );
		$page = new \AlmostOut\Admin\SettingsPage();
		$out  = $page->sanitize( array( 'ad_cost' => '-5', 'return_anyway_pct' => '101', 'cost_per_email' => '', 'cost_per_whatsapp' => '0' ) );
		$this->assertSame( 150.0, $out['ad_cost'] );
		$this->assertSame( 40.0, $out['return_anyway_pct'] );
		$this->assertNull( $out['cost_per_email'] );
		$this->assertSame( 0.0, $out['cost_per_whatsapp'] );
		$this->assertSame( array( 'almostout_ad_cost', 'almostout_return_anyway_pct' ), wp_list_pluck( get_settings_errors( Settings::OPTION ), 'code' ) );
		$wp_settings_errors = array();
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
