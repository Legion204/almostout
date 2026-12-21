<?php
/**
 * Personal discount coupon on the customer page.
 *
 * @package AlmostOut
 */

namespace AlmostOut\Admin;

use AlmostOut\Coupons;
use AlmostOut\Domain\ContactStatus;
use AlmostOut\Repository\Contacts;
use AlmostOut\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Creates a single-use coupon for one customer. Nothing is sent by this.
 */
final class CustomerCoupon {

	const ACTION = 'almostout_customer_coupon';

	/**
	 * Register hooks.
	 */
	public function register() {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle_request' ) );
	}

	/**
	 * Validate the terms and create the coupon.
	 *
	 * @param int   $contact_id Contact ID.
	 * @param array $input      Unslashed type, amount, days, min_spend.
	 * @return \WC_Coupon|\WP_Error
	 */
	public static function create( $contact_id, array $input ) {
		$contact = ( new Contacts() )->find( (int) $contact_id );
		if ( ! $contact ) {
			return new \WP_Error( 'almostout_contact', __( 'Customer not found.', 'almostout' ) );
		}
		$text   = static function ( $key ) use ( $input ) {
			return isset( $input[ $key ] ) && is_scalar( $input[ $key ] ) ? trim( (string) $input[ $key ] ) : '';
		};
		$type   = 'fixed_cart' === $text( 'type' ) ? 'fixed_cart' : 'percent';
		$amount = (float) wc_format_decimal( $text( 'amount' ) );
		$days   = (int) $text( 'days' );
		$min    = (float) wc_format_decimal( $text( 'min_spend' ) );
		if ( $amount <= 0 || ( 'percent' === $type && $amount > 100 ) ) {
			return new \WP_Error( 'almostout_amount', __( 'Please enter a discount above 0. A percentage can be at most 100.', 'almostout' ) );
		}
		if ( $days < 1 || $days > 365 ) {
			return new \WP_Error( 'almostout_days', __( 'A coupon can be valid for 1 to 365 days.', 'almostout' ) );
		}
		if ( $min < 0 ) {
			return new \WP_Error( 'almostout_min_spend', __( 'The minimum spend cannot be negative.', 'almostout' ) );
		}
		$coupon = Coupons::for_customer(
			$contact,
			array(
				'coupon_type'        => $type,
				'coupon_amount'      => $amount,
				'coupon_expiry_days' => $days,
				'coupon_min_spend'   => $min,
			)
		);
		return $coupon ? $coupon : new \WP_Error( 'almostout_save', __( 'Could not save. Please try again.', 'almostout' ) );
	}

	/**
	 * Status badge of a coupon.
	 *
	 * @param \WC_Coupon $coupon Coupon.
	 * @return string
	 */
	private static function status( $coupon ) {
		if ( Coupons::is_usable( $coupon ) ) {
			return Ui::badge( __( 'Active', 'almostout' ), 'success' );
		}
		return $coupon->get_usage_count() > 0
			? Ui::badge( __( 'Used', 'almostout' ), 'info', 'cart' )
			: Ui::badge( __( 'Expired', 'almostout' ), 'neutral' );
	}

	/**
	 * Render the card.
	 *
	 * @param object $contact Contact row.
	 */
	public static function render( $contact ) {
		$s        = Settings::all();
		$currency = SettingsPage::currency();
		$fields   = array(
			/* translators: %s: currency symbol */
			'amount'    => array( sprintf( __( 'Discount (%% or %s)', 'almostout' ), $currency ), $s['coupon_amount'], 'min="0.01" step="any"' ),
			'days'      => array( __( 'Valid for (days)', 'almostout' ), $s['coupon_expiry_days'], 'min="1" max="365"' ),
			/* translators: %s: currency symbol */
			'min_spend' => array( sprintf( __( 'Minimum spend (%s, 0 for none)', 'almostout' ), $currency ), $s['coupon_min_spend'], 'min="0" step="any"' ),
		);
		$coupons = Coupons::of_contact( (int) $contact->id );
		?>
		<section class="almostout-box" id="almostout-coupon">
			<h2><?php echo Ui::icon( 'tag' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in icon(). ?><?php esc_html_e( 'Discount coupon', 'almostout' ); ?></h2>
			<?php if ( $coupons ) : ?>
				<ul class="almostout-coupons">
					<?php foreach ( $coupons as $coupon ) : ?>
						<?php
						$code    = strtoupper( $coupon->get_code() );
						$expires = $coupon->get_date_expires();
						$terms   = array(
							/* translators: %s: discount, e.g. "10%" */
							sprintf( __( '%s off', 'almostout' ), Coupons::label( $coupon ) ),
						);
						if ( (float) $coupon->get_minimum_amount() > 0 ) {
							/* translators: %s: amount */
							$terms[] = sprintf( __( 'minimum spend %s', 'almostout' ), html_entity_decode( wp_strip_all_tags( wc_price( $coupon->get_minimum_amount() ) ), ENT_QUOTES, 'UTF-8' ) );
						}
						if ( $expires ) {
							/* translators: %s: date */
							$terms[] = sprintf( __( 'until %s', 'almostout' ), wp_date( get_option( 'date_format' ), $expires->getTimestamp() ) );
						}
						?>
						<li>
							<div class="almostout-coupon-head">
								<a href="<?php echo esc_url( (string) get_edit_post_link( $coupon->get_id(), 'raw' ) ); ?>"><?php echo esc_html( $code ); ?></a>
								<?php echo self::status( $coupon ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in badge(). ?>
							</div>
							<span class="almostout-muted"><?php echo esc_html( implode( ' · ', $terms ) ); ?></span>
							<?php if ( Coupons::is_usable( $coupon ) ) : ?>
								<button type="button" class="button button-small" data-clipboard-text="<?php echo esc_attr( $code ); ?>" data-almostout-copied="<?php esc_attr_e( 'Copied', 'almostout' ); ?>" hidden><?php esc_html_e( 'Copy code', 'almostout' ); ?></button>
							<?php endif; ?>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
				<input type="hidden" name="contact" value="<?php echo (int) $contact->id; ?>">
				<?php wp_nonce_field( self::ACTION . '_' . (int) $contact->id, '_wpnonce', false ); ?>
				<div class="almostout-fields is-two">
					<div class="almostout-field">
						<label for="almostout-coupon-type"><?php esc_html_e( 'Discount type', 'almostout' ); ?></label>
						<select id="almostout-coupon-type" name="coupon[type]">
							<option value="percent" <?php selected( $s['coupon_type'], 'percent' ); ?>><?php esc_html_e( 'Percentage discount', 'almostout' ); ?></option>
							<option value="fixed_cart" <?php selected( $s['coupon_type'], 'fixed_cart' ); ?>><?php esc_html_e( 'Fixed cart discount', 'almostout' ); ?></option>
						</select>
					</div>
					<?php foreach ( $fields as $key => list( $label, $value, $attributes ) ) : ?>
						<div class="almostout-field">
							<label for="almostout-coupon-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></label>
							<input type="number" id="almostout-coupon-<?php echo esc_attr( $key ); ?>" name="coupon[<?php echo esc_attr( $key ); ?>]" value="<?php echo esc_attr( (string) $value ); ?>" required <?php echo $attributes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed strings above. ?>>
						</div>
					<?php endforeach; ?>
				</div>
				<p class="almostout-muted">
					<?php
					echo esc_html(
						ContactStatus::has_email( $contact )
							? __( 'Works once, only with this customer\'s email.', 'almostout' )
							: __( 'Works once. This customer has no email, so anyone with the code can use it.', 'almostout' )
					);
					echo ' ' . esc_html__( 'The discount is applied when they open a reorder link from an open reminder. Creating it does not send anything.', 'almostout' );
					?>
				</p>
				<button type="submit" class="button button-primary"><?php esc_html_e( 'Create coupon', 'almostout' ); ?></button>
			</form>
		</section>
		<?php
	}

	/**
	 * Admin-post handler.
	 */
	public function handle_request() {
		$contact_id = isset( $_POST['contact'] ) ? absint( $_POST['contact'] ) : 0;
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'almostout' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION . '_' . $contact_id );

		$input  = isset( $_POST['coupon'] ) ? array_map( 'sanitize_text_field', array_filter( (array) wp_unslash( $_POST['coupon'] ), 'is_scalar' ) ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each value is sanitised here.
		$result = self::create( $contact_id, $input );
		if ( is_wp_error( $result ) ) {
			DuePage::flash( 'error', $result->get_error_message() );
		} else {
			/* translators: %s: coupon code */
			DuePage::flash( 'success', sprintf( __( 'Coupon %s created. Nothing was sent to the customer.', 'almostout' ), strtoupper( $result->get_code() ) ) );
		}
		wp_safe_redirect( CustomerPage::url( $contact_id ) );
		exit;
	}
}
