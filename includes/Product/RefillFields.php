<?php
/**
 * "Refill days per unit" fields on products and variations.
 *
 * @package AlmostOut
 */

namespace AlmostOut\Product;

use AlmostOut\Admin\Ui;
use AlmostOut\Domain\RefillDays;

defined( 'ABSPATH' ) || exit;

/**
 * Admin product fields, stored through WooCommerce CRUD.
 */
final class RefillFields {

	const META_KEY = '_almostout_refill_days';

	/**
	 * Register hooks.
	 */
	public function register() {
		add_action( 'woocommerce_product_options_general_product_data', array( $this, 'render_product_field' ) );
		add_action( 'woocommerce_admin_process_product_object', array( $this, 'save_product' ) );
		add_action( 'woocommerce_variation_options_pricing', array( $this, 'render_variation_field' ), 20, 3 );
		add_action( 'woocommerce_admin_process_variation_object', array( $this, 'save_variation' ), 10, 2 );
	}

	/**
	 * Effective refill days for a product or variation (0 = off).
	 *
	 * @param \WC_Product|int $product Product, variation or ID.
	 * @return int
	 */
	public static function for_product( $product ) {
		$product = $product instanceof \WC_Product ? $product : wc_get_product( $product );
		if ( ! $product ) {
			return 0;
		}
		$own = $product->get_meta( self::META_KEY, true );
		if ( $product->is_type( 'variation' ) ) {
			$parent = wc_get_product( $product->get_parent_id() );
			return RefillDays::resolve( $own, $parent ? $parent->get_meta( self::META_KEY, true ) : null );
		}
		return RefillDays::resolve( $own );
	}

	/**
	 * Field on the General tab.
	 */
	public function render_product_field() {
		global $product_object;
		$value = $product_object instanceof \WC_Product ? $product_object->get_meta( self::META_KEY, true ) : '';

		?>
		<div class="options_group almostout-wrap">
			<?php
			woocommerce_wp_text_input(
				array(
					'id'                => 'almostout_refill_days',
					'value'             => RefillDays::parse( $value ),
					'label'             => __( 'Refill days per unit', 'almostout' ),
					'placeholder'       => __( 'Off', 'almostout' ),
					'description'       => __( 'days', 'almostout' ),
					'type'              => 'number',
					'style'             => 'width:90px;',
					'custom_attributes' => array(
						'min'              => '0',
						'max'              => '3650',
						'step'             => '1',
						'aria-describedby' => 'almostout-refill-help',
					),
				)
			);
			?>
			<p class="form-field almostout-refill-help" id="almostout-refill-help">
				<?php esc_html_e( 'How long 1 unit usually lasts the customer, for example 30 for a monthly jar. Leave blank to never send reminders for this product.', 'almostout' ); ?>
				<span class="show_if_variable"><?php esc_html_e( 'This is the default for all variations. A variation can set its own on the Variations tab.', 'almostout' ); ?></span>
				<span class="almostout-refill-formula"><strong><?php esc_html_e( 'AlmostOut:', 'almostout' ); ?></strong> <?php esc_html_e( 'run-out date = completed date + (refill days × quantity)', 'almostout' ); ?></span>
			</p>
		</div>
		<?php
	}

	/**
	 * Save the product field. WooCommerce has already verified the product meta box nonce.
	 *
	 * @param \WC_Product $product Product.
	 */
	public function save_product( $product ) {
		if ( ! current_user_can( 'edit_post', $product->get_id() ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified by WooCommerce (woocommerce_meta_nonce) before this hook.
		$raw = isset( $_POST['almostout_refill_days'] ) ? sanitize_text_field( wp_unslash( $_POST['almostout_refill_days'] ) ) : '';
		self::apply( $product, RefillDays::parse( $raw ), false );
	}

	/**
	 * Field inside each variation's pricing area.
	 *
	 * @param int      $loop           Variation index.
	 * @param array    $variation_data Variation data.
	 * @param \WP_Post $variation      Variation post.
	 */
	public function render_variation_field( $loop, $variation_data, $variation ) {
		$product = wc_get_product( $variation->ID );
		$value   = $product ? RefillDays::parse( $product->get_meta( self::META_KEY, true ) ) : '';
		$default = $product ? self::for_product( $product->get_parent_id() ) : 0;
		$help    = $default
			/* translators: %s: number of days */
			? sprintf( _n( 'AlmostOut: leave blank to use the product default of %s day. 0 turns reminders off for this variation.', 'AlmostOut: leave blank to use the product default of %s days. 0 turns reminders off for this variation.', $default, 'almostout' ), number_format_i18n( $default ) )
			: __( 'AlmostOut: how many days one unit of this variation lasts the customer. Leave blank for no reminders: the product has no default.', 'almostout' );

		woocommerce_wp_text_input(
			array(
				'id'                => 'almostout_refill_days_' . $loop,
				'name'              => 'almostout_refill_days[' . $loop . ']',
				'value'             => $value,
				'label'             => __( 'Refill days per unit', 'almostout' ),
				'placeholder'       => $default ? (string) $default : __( 'Off', 'almostout' ),
				'description'       => $help,
				'type'              => 'number',
				'wrapper_class'     => 'form-row form-row-full',
				'custom_attributes' => array(
					'min'  => '0',
					'max'  => '3650',
					'step' => '1',
				),
			)
		);
	}

	/**
	 * Save a variation field. WooCommerce has already verified the save-variations nonce.
	 *
	 * @param \WC_Product_Variation $variation Variation.
	 * @param int                   $i         Index.
	 */
	public function save_variation( $variation, $i ) {
		if ( ! current_user_can( 'edit_post', $variation->get_parent_id() ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified by WooCommerce (save-variations) before this hook.
		$raw = isset( $_POST['almostout_refill_days'][ $i ] ) ? sanitize_text_field( wp_unslash( $_POST['almostout_refill_days'][ $i ] ) ) : '';
		self::apply( $variation, RefillDays::parse( $raw ), true );
	}

	/**
	 * Store or remove the meta. Products: blank and 0 both mean off and are removed.
	 * Variations: blank (inherit) is removed, 0 is kept as an explicit "off".
	 *
	 * @param \WC_Product $product     Product.
	 * @param string|int  $value       Parsed value.
	 * @param bool        $is_variation Whether this is a variation.
	 */
	public static function apply( $product, $value, $is_variation ) {
		if ( '' === $value || ( ! $is_variation && 0 === $value ) ) {
			$product->delete_meta_data( self::META_KEY );
		} else {
			$product->update_meta_data( self::META_KEY, (int) $value );
		}
	}
}
