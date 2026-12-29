<?php
/**
 * Refill days in the product list: a column, Quick edit and Bulk edit.
 *
 * @package AlmostOut
 */

namespace AlmostOut\Product;

use AlmostOut\Domain\RefillDays;

defined( 'ABSPATH' ) || exit;

/**
 * Sets the product's own value. Variations with a value of their own keep it.
 */
final class RefillList {

	const COLUMN = 'almostout_refill_days';
	const FIELD  = 'almostout_refill_days';
	const CHANGE = 'change_almostout_refill_days';

	/**
	 * Register hooks.
	 */
	public function register() {
		add_filter( 'manage_product_posts_columns', array( $this, 'add_column' ), 20 ); // After WooCommerce sets its own.
		add_action( 'manage_product_posts_custom_column', array( $this, 'render_column' ), 10, 2 );
		add_action( 'woocommerce_product_quick_edit_end', array( $this, 'render_quick_edit' ) );
		add_action( 'woocommerce_product_quick_edit_save', array( $this, 'save_quick_edit' ) );
		add_action( 'woocommerce_product_bulk_edit_end', array( $this, 'render_bulk_edit' ) );
		add_action( 'woocommerce_product_bulk_edit_save', array( $this, 'save_bulk_edit' ) );
	}

	/**
	 * Add the column before the categories.
	 *
	 * @param array $columns Columns.
	 * @return array
	 */
	public function add_column( $columns ) {
		$new = array( self::COLUMN => __( 'Refill days', 'almostout' ) );
		$at  = array_search( 'product_cat', array_keys( $columns ), true );
		return false === $at ? $columns + $new : array_slice( $columns, 0, $at, true ) + $new + array_slice( $columns, $at, null, true );
	}

	/**
	 * Print the column. Quick edit reads the value from the data attribute (assets/products.js).
	 *
	 * @param string $column     Column.
	 * @param int    $product_id Product ID.
	 */
	public function render_column( $column, $product_id ) {
		$product = self::COLUMN === $column ? wc_get_product( $product_id ) : null;
		if ( ! $product ) {
			return;
		}
		$days = RefillFields::for_product( $product );
		/* translators: %s: number of days */
		$text = $days ? sprintf( _n( '%s day', '%s days', $days, 'almostout' ), number_format_i18n( $days ) ) : __( 'Off', 'almostout' );
		echo '<span data-almostout-refill-days="' . esc_attr( $days ? (string) $days : '' ) . '">' . esc_html( $text ) . '</span>';

		$own = $product->is_type( 'variable' ) ? self::count_own_values( $product->get_children() ) : 0;
		if ( $own ) {
			/* translators: %s: number of variations */
			echo '<br><small>' . esc_html( sprintf( _n( '%s variation has its own value', '%s variations have their own value', $own, 'almostout' ), number_format_i18n( $own ) ) ) . '</small>';
		}
	}

	/**
	 * How many variations have a value of their own.
	 *
	 * @param int[] $variation_ids Variation IDs.
	 * @return int
	 */
	private static function count_own_values( array $variation_ids ) {
		update_meta_cache( 'post', $variation_ids ); // One query for all of them.
		$own = 0;
		foreach ( $variation_ids as $id ) {
			$own += '' !== RefillDays::parse( get_post_meta( $id, RefillFields::META_KEY, true ) ) ? 1 : 0;
		}
		return $own;
	}

	/**
	 * Quick edit field. It stays disabled, and so is not sent, until assets/products.js has
	 * filled in the current value: a field left empty by mistake would turn reminders off.
	 */
	public function render_quick_edit() {
		?>
		<br class="clear" />
		<label>
			<span class="title"><?php esc_html_e( 'Refill days', 'almostout' ); ?></span>
			<span class="input-text-wrap">
				<input type="number" name="<?php echo esc_attr( self::FIELD ); ?>" class="text" min="0" max="3650" step="1" placeholder="<?php esc_attr_e( 'Off', 'almostout' ); ?>" value="" disabled>
			</span>
		</label>
		<br class="clear" />
		<?php
	}

	/**
	 * Save Quick edit. WooCommerce has already verified the nonce and saved the product.
	 *
	 * @param \WC_Product $product Product.
	 */
	public function save_quick_edit( $product ) {
		$raw = self::request( self::FIELD );
		if ( null !== $raw ) {
			self::save( $product, RefillDays::parse( $raw ) );
		}
	}

	/**
	 * Bulk edit field. WooCommerce's own script shows the number once "Change to:" is chosen.
	 */
	public function render_bulk_edit() {
		?>
		<div class="inline-edit-group">
			<label class="alignleft">
				<span class="title"><?php esc_html_e( 'Refill days', 'almostout' ); ?></span>
				<span class="input-text-wrap">
					<select class="change_to" name="<?php echo esc_attr( self::CHANGE ); ?>">
						<option value=""><?php esc_html_e( '— No change —', 'almostout' ); ?></option>
						<option value="1"><?php esc_html_e( 'Change to:', 'almostout' ); ?></option>
						<option value="off"><?php esc_html_e( 'Turn off reminders', 'almostout' ); ?></option>
					</select>
				</span>
			</label>
			<label class="change-input">
				<?php // Not type="number": the browser would refuse to send the form because of a wrong number in a field that is hidden again. ?>
				<input type="text" inputmode="numeric" name="<?php echo esc_attr( self::FIELD ); ?>" class="text" aria-label="<?php esc_attr_e( 'Refill days per unit', 'almostout' ); ?>" placeholder="<?php esc_attr_e( 'Days one unit lasts, 1 to 3650', 'almostout' ); ?>" value="">
			</label>
			<p class="description almostout-bulk-help"><?php esc_html_e( 'Variations with their own refill days keep them.', 'almostout' ); ?></p>
		</div>
		<?php
	}

	/**
	 * Save Bulk edit for one product. WooCommerce has already verified the nonce and saved the product.
	 * Anything but a whole number from 1 to 3650 changes nothing.
	 *
	 * @param \WC_Product $product Product.
	 */
	public function save_bulk_edit( $product ) {
		$change = self::request( self::CHANGE );
		if ( 'off' === $change ) {
			self::save( $product, 0 );
			return;
		}
		$raw = trim( (string) self::request( self::FIELD ) );
		if ( '1' === $change && ctype_digit( $raw ) && (int) $raw >= 1 && (int) $raw <= 3650 ) {
			self::save( $product, (int) $raw );
		}
	}

	/**
	 * A value from the request. Quick edit is sent by POST and Bulk edit by GET.
	 *
	 * @param string $key Key.
	 * @return string|null Null when it was not sent.
	 */
	private static function request( $key ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified by WooCommerce (woocommerce_quick_edit_nonce) before these hooks.
		return isset( $_REQUEST[ $key ] ) && is_string( $_REQUEST[ $key ] ) ? sanitize_text_field( wp_unslash( $_REQUEST[ $key ] ) ) : null;
	}

	/**
	 * Store the value of a product.
	 *
	 * @param \WC_Product $product Product.
	 * @param string|int  $value   Parsed value.
	 */
	private static function save( $product, $value ) {
		if ( current_user_can( 'edit_post', $product->get_id() ) ) {
			RefillFields::apply( $product, $value, false );
			$product->save();
		}
	}
}
