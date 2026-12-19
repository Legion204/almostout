<?php
/**
 * Settings page.
 *
 * @package AlmostOut
 */

namespace AlmostOut\Admin;

use AlmostOut\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Settings page using the Settings API (nonce + capability handled by options.php).
 */
final class SettingsPage {

	const SLUG  = 'almostout-settings';
	const GROUP = 'almostout_settings_group';

	/**
	 * Register hooks.
	 */
	public function register() {
		add_action( 'admin_init', array( $this, 'register_setting' ) );
		add_filter( 'option_page_capability_' . self::GROUP, array( $this, 'capability' ) );
	}

	/**
	 * Capability needed to save the settings.
	 *
	 * @return string
	 */
	public function capability() {
		return Menu::CAPABILITY;
	}

	/**
	 * Register the option.
	 */
	public function register_setting() {
		register_setting(
			self::GROUP,
			Settings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize' ),
				'default'           => Settings::defaults(),
				'show_in_rest'      => false,
			)
		);
	}

	/**
	 * Sanitise submitted values. Unchecked checkboxes are absent from POST, so set them false.
	 *
	 * @param mixed $input Raw input.
	 * @return array
	 */
	public function sanitize( $input ) {
		$input = is_array( $input ) ? $input : array();
		foreach ( array( 'auto_send', 'followup_enabled', 'delete_data_on_uninstall' ) as $key ) {
			$input[ $key ] = ! empty( $input[ $key ] );
		}
		if ( ! isset( $input['coupon_excluded_products'] ) ) {
			$input['coupon_excluded_products'] = array();
		}
		return Settings::sanitize( $input );
	}

	/**
	 * Field name helper.
	 *
	 * @param string $key Setting key.
	 * @return string
	 */
	private function name( $key ) {
		return Settings::OPTION . '[' . $key . ']';
	}

	/**
	 * Render a number input row.
	 *
	 * @param array  $s     Settings.
	 * @param string $key   Key.
	 * @param string $label Label.
	 * @param string $help  Help text.
	 * @param array  $attrs Extra attributes (min, max, step).
	 */
	private function number_row( array $s, $key, $label, $help, array $attrs = array() ) {
		$attrs = array_merge(
			array(
				'min'  => '0',
				'step' => '1',
			),
			$attrs
		);
		$value = null === $s[ $key ] ? '' : $s[ $key ];
		echo '<tr><th scope="row"><label for="almostout-' . esc_attr( $key ) . '">' . esc_html( $label ) . '</label></th><td>';
		echo '<input type="number" class="small-text" id="almostout-' . esc_attr( $key ) . '" name="' . esc_attr( $this->name( $key ) ) . '" value="' . esc_attr( (string) $value ) . '"';
		foreach ( $attrs as $attr => $attr_value ) {
			echo ' ' . esc_attr( $attr ) . '="' . esc_attr( $attr_value ) . '"';
		}
		echo ' />';
		if ( $help ) {
			echo '<p class="description">' . esc_html( $help ) . '</p>';
		}
		echo '</td></tr>';
	}

	/**
	 * Render a checkbox row.
	 *
	 * @param array  $s     Settings.
	 * @param string $key   Key.
	 * @param string $label Row label.
	 * @param string $text  Checkbox text.
	 */
	private function checkbox_row( array $s, $key, $label, $text ) {
		echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td><label>';
		echo '<input type="checkbox" name="' . esc_attr( $this->name( $key ) ) . '" value="1" ' . checked( ! empty( $s[ $key ] ), true, false ) . ' /> ';
		echo esc_html( $text ) . '</label></td></tr>';
	}

	/**
	 * Render a textarea row.
	 *
	 * @param array  $s     Settings.
	 * @param string $key   Key.
	 * @param string $label Label.
	 * @param string $help  Help.
	 */
	private function textarea_row( array $s, $key, $label, $help ) {
		echo '<tr><th scope="row"><label for="almostout-' . esc_attr( $key ) . '">' . esc_html( $label ) . '</label></th><td>';
		echo '<textarea class="large-text" rows="3" id="almostout-' . esc_attr( $key ) . '" name="' . esc_attr( $this->name( $key ) ) . '">' . esc_textarea( (string) $s[ $key ] ) . '</textarea>';
		echo '<p class="description">' . esc_html( $help ) . '</p></td></tr>';
	}

	/**
	 * Render the page.
	 */
	public function render() {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'almostout' ) );
		}
		$s        = Settings::all();
		$currency = get_woocommerce_currency_symbol();
		?>
		<div class="wrap almostout">
			<?php Header::render( self::SLUG, __( 'AlmostOut settings', 'almostout' ) ); ?>
			<p><?php esc_html_e( '"Almost out" means your customer is running low on a product they bought from you. It has nothing to do with your store stock.', 'almostout' ); ?></p>
			<?php settings_errors(); ?>
			<?php if ( get_option( \AlmostOut\Emails\ReminderEmail::HEADER_DROPPED_OPTION ) ) : ?>
				<div class="notice notice-info"><p>
					<?php esc_html_e( 'Your site sends email with PHP mail(), which cannot carry the one-click unsubscribe headers that Gmail and other mail apps use, so AlmostOut leaves them out. Every reminder still contains a working unsubscribe link. To add the headers, send email through SMTP (for example with an SMTP plugin).', 'almostout' ); ?>
				</p></div>
			<?php endif; ?>
			<nav class="almostout-jump" aria-label="<?php esc_attr_e( 'Settings sections', 'almostout' ); ?>">
				<?php
				$jump  = array(
					'reminders'  => __( 'Reminders', 'almostout' ),
					'audience'   => __( 'Who gets reminders', 'almostout' ),
					'followup'   => __( 'Follow-up coupon', 'almostout' ),
					'whatsapp'   => __( 'WhatsApp', 'almostout' ),
					'savings'    => __( 'Ad savings estimate', 'almostout' ),
					'data'       => __( 'Data', 'almostout' ),
					'test-email' => __( 'Send a test email', 'almostout' ),
				);
				$links = array();
				foreach ( $jump as $anchor => $label ) {
					$links[] = '<a href="#almostout-' . esc_attr( $anchor ) . '">' . esc_html( $label ) . '</a>';
				}
				echo implode( ' | ', $links ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Each link escaped above.
				?>
			</nav>
			<form method="post" action="options.php">
				<?php settings_fields( self::GROUP ); ?>

				<div class="almostout-box" id="almostout-reminders">
				<h2><?php esc_html_e( 'Reminders', 'almostout' ); ?></h2>
				<table class="form-table" role="presentation">
					<?php
					$this->checkbox_row( $s, 'auto_send', __( 'Automatic emails', 'almostout' ), __( 'Send reminder and follow-up emails automatically. When off, nothing is emailed automatically: send them yourself, one customer at a time, from the Due for refill page.', 'almostout' ) );
					$this->number_row( $s, 'reminder_days_before', __( 'Remind customers this many days before they run out', 'almostout' ), __( 'Set how long one unit lasts on each product ("Refill days per unit"). The run-out date is the order completed date plus refill days times quantity.', 'almostout' ), array( 'max' => '60' ) );
					$this->number_row( $s, 'group_window_days', __( 'Combine items running out within (days)', 'almostout' ), __( 'Products the same customer runs out of within this many days are combined into one email.', 'almostout' ), array( 'max' => '30' ) );
					?>
				</table>
				</div>

				<div class="almostout-box" id="almostout-audience">
				<h2><?php esc_html_e( 'Who gets reminders', 'almostout' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Reminders go to', 'almostout' ); ?></th>
						<td>
							<fieldset>
								<legend class="screen-reader-text"><?php esc_html_e( 'Reminders go to', 'almostout' ); ?></legend>
								<label><input type="radio" name="<?php echo esc_attr( Settings::OPTION ); ?>[consent_mode]" value="opt_out" <?php checked( 'opt_in' !== $s['consent_mode'] ); ?>> <?php esc_html_e( 'Every customer, unless they unsubscribe', 'almostout' ); ?></label><br>
								<label><input type="radio" name="<?php echo esc_attr( Settings::OPTION ); ?>[consent_mode]" value="opt_in" <?php checked( 'opt_in', $s['consent_mode'] ); ?>> <?php esc_html_e( 'Only customers who tick a box at checkout to agree', 'almostout' ); ?></label>
								<p class="description"><?php esc_html_e( 'Customers who unsubscribe never get reminder emails, in either mode. Some countries (for example in the EU and the UK) require customers to agree first, with limited exceptions for existing customers. Check what applies to your store.', 'almostout' ); ?></p>
								<p class="description"><?php esc_html_e( 'Changing this updates the reminders that are not sent yet. Customers whose run-out date has already passed, and customers found by the past-order scan, are never emailed automatically.', 'almostout' ); ?></p>
							</fieldset>
						</td>
					</tr>
					<?php
					$this->textarea_row( $s, 'optout_text', __( 'Checkout text (every customer)', 'almostout' ), __( 'An unticked checkbox at checkout. Customers who tick it are unsubscribed.', 'almostout' ) );
					$this->textarea_row( $s, 'consent_text', __( 'Checkout text (only customers who agree)', 'almostout' ), __( 'An unticked checkbox at checkout. Customers who do not tick it never get automatic reminders. The exact text is saved with each order.', 'almostout' ) );
					?>
				</table>
				</div>

				<div class="almostout-box" id="almostout-followup">
				<h2><?php esc_html_e( 'Follow-up coupon', 'almostout' ); ?></h2>
				<table class="form-table" role="presentation">
					<?php
					$this->checkbox_row( $s, 'followup_enabled', __( 'Follow-up email', 'almostout' ), __( 'If the customer has not reordered, send one follow-up email with a unique coupon', 'almostout' ) );
					$this->number_row(
						$s,
						'followup_days_after',
						__( 'Send follow-up this many days after the run-out date', 'almostout' ),
						'',
						array(
							'min' => '1',
							'max' => '60',
						)
					);
					?>
					<tr>
						<th scope="row"><label for="almostout-coupon_type"><?php esc_html_e( 'Discount type', 'almostout' ); ?></label></th>
						<td>
							<select id="almostout-coupon_type" name="<?php echo esc_attr( $this->name( 'coupon_type' ) ); ?>">
								<option value="percent" <?php selected( $s['coupon_type'], 'percent' ); ?>><?php esc_html_e( 'Percentage discount', 'almostout' ); ?></option>
								<option value="fixed_cart" <?php selected( $s['coupon_type'], 'fixed_cart' ); ?>><?php esc_html_e( 'Fixed cart discount', 'almostout' ); ?></option>
							</select>
						</td>
					</tr>
					<?php
					$this->number_row( $s, 'coupon_amount', __( 'Discount amount', 'almostout' ), '', array( 'step' => 'any' ) );
					$this->number_row(
						$s,
						'coupon_expiry_days',
						__( 'Coupon valid for (days)', 'almostout' ),
						'',
						array(
							'min' => '1',
							'max' => '365',
						)
					);
					/* translators: %s: currency symbol */
					$this->number_row( $s, 'coupon_min_spend', sprintf( __( 'Minimum spend (%s)', 'almostout' ), $currency ), __( '0 means no minimum.', 'almostout' ), array( 'step' => 'any' ) );
					?>
					<tr>
						<th scope="row"><label for="almostout-coupon_excluded_products"><?php esc_html_e( 'Excluded products', 'almostout' ); ?></label></th>
						<td>
							<select class="wc-product-search" multiple="multiple" style="width:50%;" id="almostout-coupon_excluded_products" name="<?php echo esc_attr( $this->name( 'coupon_excluded_products' ) ); ?>[]" data-placeholder="<?php esc_attr_e( 'Search for a product…', 'almostout' ); ?>" data-action="woocommerce_json_search_products_and_variations">
								<?php
								foreach ( (array) $s['coupon_excluded_products'] as $product_id ) {
									$product = wc_get_product( $product_id );
									if ( $product ) {
										echo '<option value="' . esc_attr( (string) $product_id ) . '" selected="selected">' . esc_html( wp_strip_all_tags( $product->get_formatted_name() ) ) . '</option>';
									}
								}
								?>
							</select>
						</td>
					</tr>
				</table>
				</div>

				<div class="almostout-box" id="almostout-whatsapp">
				<h2><?php esc_html_e( 'WhatsApp', 'almostout' ); ?></h2>
				<table class="form-table" role="presentation">
					<?php $this->textarea_row( $s, 'whatsapp_message', __( 'Prefilled message', 'almostout' ), __( 'Placeholders: {first_name}, {products}, {reorder_link}, {store_name}. Messages open in WhatsApp for you to send yourself, one customer at a time.', 'almostout' ) ); ?>
				</table>
				</div>

				<div class="almostout-box" id="almostout-savings">
				<h2><?php esc_html_e( 'Ad savings estimate', 'almostout' ); ?></h2>
				<table class="form-table" role="presentation">
					<?php
					/* translators: %s: currency symbol */
					$this->number_row( $s, 'ad_cost', sprintf( __( 'Your average retargeting ad cost per repeat order (%s)', 'almostout' ), $currency ), __( 'What you usually pay in ads to win back one repeat order. Leave blank until you know it; the estimate stays hidden until this is set.', 'almostout' ), array( 'step' => 'any' ) );
					$this->number_row( $s, 'return_anyway_pct', __( 'Assumption: % of customers who would have reordered anyway', 'almostout' ), __( 'An assumption, not a measurement. These orders are not counted as savings.', 'almostout' ), array( 'max' => '100' ) );
					/* translators: %s: currency symbol */
					$this->number_row( $s, 'cost_per_email', sprintf( __( 'Cost per email sent (%s)', 'almostout' ), $currency ), __( 'Optional, e.g. your email service cost per message.', 'almostout' ), array( 'step' => 'any' ) );
					/* translators: %s: currency symbol */
					$this->number_row( $s, 'cost_per_whatsapp', sprintf( __( 'Cost per WhatsApp message (%s)', 'almostout' ), $currency ), __( 'Optional.', 'almostout' ), array( 'step' => 'any' ) );
					?>
				</table>
				</div>

				<div class="almostout-box" id="almostout-data">
				<h2><?php esc_html_e( 'Data', 'almostout' ); ?></h2>
				<table class="form-table" role="presentation">
					<?php $this->checkbox_row( $s, 'delete_data_on_uninstall', __( 'Uninstall', 'almostout' ), __( 'Delete all AlmostOut data when the plugin is deleted: reminders, contacts, statistics, settings, refill days on products and AlmostOut coupons. Orders are never changed.', 'almostout' ) ); ?>
				</table>
				</div>

				<?php submit_button(); ?>
			</form>
			<?php TestEmail::render_form(); ?>
		</div>
		<?php
	}
}
