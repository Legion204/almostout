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

	const SLUG    = 'almostout-settings';
	const GROUP   = 'almostout_settings_group';
	const FORM_ID = 'almostout-settings-form';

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
		// An invalid figure keeps the saved one and says so, instead of becoming another number.
		foreach ( self::savings_labels() as $key => $label ) {
			$raw = isset( $input[ $key ] ) ? $input[ $key ] : '';
			if ( ( is_scalar( $raw ) && '' === trim( (string) $raw ) ) || null !== Settings::savings_number( $key, $raw ) ) {
				continue;
			}
			$input[ $key ] = Settings::get( $key );
			add_settings_error(
				Settings::OPTION,
				'almostout_' . $key,
				sprintf(
					'return_anyway_pct' === $key
						/* translators: %s: setting name */
						? __( '%s must be a number from 0 to 100, so it was not changed. Your other settings were saved.', 'almostout' )
						/* translators: %s: setting name */
						: __( '%s must be 0 or more, so it was not changed. Your other settings were saved.', 'almostout' ),
					$label
				)
			);
		}
		return Settings::sanitize( $input );
	}

	/**
	 * Names of the figures behind the savings estimate.
	 *
	 * @return array<string,string>
	 */
	public static function savings_labels() {
		return array(
			'ad_cost'           => __( 'Average customer acquisition cost (CAC)', 'almostout' ),
			'return_anyway_pct' => __( 'Estimated organic reorder rate', 'almostout' ),
			'cost_per_email'    => __( 'Cost per email', 'almostout' ),
			'cost_per_whatsapp' => __( 'Cost per WhatsApp message', 'almostout' ),
		);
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
	 * Print a number input.
	 *
	 * @param array  $s     Settings.
	 * @param string $key   Key.
	 * @param array  $attrs Extra attributes (min, max, step, placeholder).
	 */
	private function number_input( array $s, $key, array $attrs = array() ) {
		$attrs += array(
			'min'  => '0',
			'step' => '1',
		);
		echo '<input type="number" id="almostout-' . esc_attr( $key ) . '" name="' . esc_attr( $this->name( $key ) ) . '" value="' . esc_attr( null === $s[ $key ] ? '' : (string) $s[ $key ] ) . '"';
		foreach ( $attrs as $attr => $value ) {
			echo ' ' . esc_attr( $attr ) . '="' . esc_attr( $value ) . '"';
		}
		echo '>';
	}

	/**
	 * Print a number input with its label above it.
	 *
	 * @param array  $s     Settings.
	 * @param string $key   Key.
	 * @param string $label Label.
	 * @param array  $attrs Extra attributes.
	 */
	private function number_field( array $s, $key, $label, array $attrs = array() ) {
		echo '<div class="almostout-field"><label for="almostout-' . esc_attr( $key ) . '">' . esc_html( $label ) . '</label>';
		$this->number_input( $s, $key, $attrs );
		echo '</div>';
	}

	/**
	 * Print a row with the label on the left and a number input followed by its unit.
	 *
	 * @param array  $s     Settings.
	 * @param string $key   Key.
	 * @param string $label Label.
	 * @param string $unit  Text after the input.
	 * @param string $help  Help text.
	 * @param array  $attrs Extra attributes.
	 */
	private function number_row( array $s, $key, $label, $unit, $help, array $attrs = array() ) {
		echo '<div class="almostout-row"><label class="almostout-row-label" for="almostout-' . esc_attr( $key ) . '">' . esc_html( $label ) . '</label><div><div class="almostout-input-unit">';
		$this->number_input( $s, $key, $attrs );
		echo '<span>' . esc_html( $unit ) . '</span></div>';
		if ( '' !== $help ) {
			echo '<p class="almostout-muted">' . esc_html( $help ) . '</p>';
		}
		echo '</div></div>';
	}

	/**
	 * Print a row with the label on the left and a text area.
	 *
	 * @param array  $s     Settings.
	 * @param string $key   Key.
	 * @param string $label Label.
	 * @param string $help  Help text.
	 */
	private function textarea_row( array $s, $key, $label, $help ) {
		echo '<div class="almostout-row"><label class="almostout-row-label" for="almostout-' . esc_attr( $key ) . '">' . esc_html( $label ) . '</label><div>';
		echo '<textarea rows="2" id="almostout-' . esc_attr( $key ) . '" name="' . esc_attr( $this->name( $key ) ) . '" aria-describedby="almostout-' . esc_attr( $key ) . '-help">' . esc_textarea( (string) $s[ $key ] ) . '</textarea>';
		echo '<p class="almostout-muted" id="almostout-' . esc_attr( $key ) . '-help">' . esc_html( $help ) . '</p></div></div>';
	}

	/**
	 * Print a checkbox or radio button with help text under its label.
	 *
	 * @param string $type    checkbox|radio.
	 * @param string $key     Key.
	 * @param string $value   Value when chosen.
	 * @param bool   $checked Whether it is chosen.
	 * @param string $label   Label.
	 * @param string $help    Help text.
	 */
	private function choice( $type, $key, $value, $checked, $label, $help = '' ) {
		echo '<label class="almostout-choice"><input type="' . esc_attr( $type ) . '" name="' . esc_attr( $this->name( $key ) ) . '" value="' . esc_attr( $value ) . '"' . checked( $checked, true, false ) . '><span><strong>' . esc_html( $label ) . '</strong>';
		if ( '' !== $help ) {
			echo '<span class="almostout-muted">' . esc_html( $help ) . '</span>';
		}
		echo '</span></label>';
	}

	/**
	 * Print a card heading.
	 *
	 * @param string $title Title.
	 * @param string $text  Line under the title.
	 */
	private function heading( $title, $text ) {
		echo '<div><h2>' . esc_html( $title ) . '</h2><p>' . esc_html( $text ) . '</p></div>';
	}

	/**
	 * Render the page.
	 */
	public function render() {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'almostout' ) );
		}
		$s = Settings::all();
		// Both buttons sit outside their forms and point to them by ID.
		$actions = '<button type="submit" class="button" form="' . esc_attr( TestEmail::FORM_ID ) . '">' . Ui::icon( 'email' ) . esc_html__( 'Send test email', 'almostout' ) . '</button>'
			. '<button type="submit" class="button button-primary" form="' . esc_attr( self::FORM_ID ) . '">' . esc_html__( 'Save changes', 'almostout' ) . '</button>';
		?>
		<div class="wrap almostout almostout-settings">
			<?php
			Header::render(
				__( 'AlmostOut settings', 'almostout' ),
				__( 'Reminder timing, customer consent, follow-up coupons and the acquisition savings estimate', 'almostout' ),
				'admin-settings',
				$actions
			);
			settings_errors();
			TestEmail::render_notice();
			TestEmail::render_form();
			?>
			<?php if ( get_option( \AlmostOut\Emails\ReminderEmail::HEADER_DROPPED_OPTION ) ) : ?>
				<div class="notice notice-info"><p>
					<?php esc_html_e( 'Your site sends email with PHP mail(), which cannot carry the one-click unsubscribe headers that Gmail and other mail apps use, so AlmostOut leaves them out. Every reminder still contains a working unsubscribe link. To add the headers, send email through SMTP (for example with an SMTP plugin).', 'almostout' ); ?>
				</p></div>
			<?php endif; ?>
			<form method="post" action="options.php" id="<?php echo esc_attr( self::FORM_ID ); ?>">
				<?php
				settings_fields( self::GROUP );
				$this->render_schedule( $s );
				$this->render_consent( $s );
				$this->render_coupon( $s );
				$this->render_whatsapp( $s );
				$this->render_savings( $s );
				?>
				<section class="almostout-box almostout-danger" id="almostout-data">
					<h2><?php esc_html_e( 'Uninstall and data cleanup', 'almostout' ); ?></h2>
					<?php $this->choice( 'checkbox', 'delete_data_on_uninstall', '1', ! empty( $s['delete_data_on_uninstall'] ), __( 'Delete data on uninstall', 'almostout' ), __( 'When ticked, deleting the plugin also deletes its reminders, contacts, statistics and settings, the refill days on products and the AlmostOut coupons. Orders are never changed.', 'almostout' ) ); ?>
				</section>
				<div class="almostout-save"><button type="submit" class="button button-primary"><?php esc_html_e( 'Save changes', 'almostout' ); ?></button></div>
			</form>
		</div>
		<?php
	}

	/**
	 * Reminder schedule card.
	 *
	 * @param array $s Settings.
	 */
	private function render_schedule( array $s ) {
		?>
		<section class="almostout-box" id="almostout-reminders">
			<div class="almostout-card-head">
				<?php $this->heading( __( 'Reminder schedule', 'almostout' ), __( 'When customers get their refill reminder emails.', 'almostout' ) ); ?>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-settings&tab=email&section=almostout_reminder_email' ) ); ?>"><?php esc_html_e( 'Edit wording in WooCommerce → Emails', 'almostout' ); ?></a>
			</div>
			<div class="almostout-row">
				<span class="almostout-row-label"><?php esc_html_e( 'Automatic emails', 'almostout' ); ?></span>
				<div><?php $this->choice( 'checkbox', 'auto_send', '1', ! empty( $s['auto_send'] ), __( 'Send reminder and follow-up emails automatically', 'almostout' ), __( 'When off, nothing is emailed automatically: send them yourself, one customer at a time, from the Due for refill page.', 'almostout' ) ); ?></div>
			</div>
			<?php
			$this->number_row( $s, 'reminder_days_before', __( 'Remind before run-out', 'almostout' ), __( 'days before they run out', 'almostout' ), __( 'The run-out date is the order completed date plus refill days times quantity. Set "Refill days per unit" on each product.', 'almostout' ), array( 'max' => '60' ) );
			$this->number_row( $s, 'group_window_days', __( 'Combine items due within', 'almostout' ), __( 'days (products due close together go into one email)', 'almostout' ), '', array( 'max' => '30' ) );
			?>
			<div class="almostout-row">
				<label class="almostout-row-label" for="almostout-test-recipient"><?php esc_html_e( 'Send test emails to', 'almostout' ); ?></label>
				<div>
					<?php TestEmail::render_recipient(); ?>
					<p class="almostout-muted"><?php esc_html_e( 'Used by "Send test email" at the top. It is not saved, and the links in a test email do not work.', 'almostout' ); ?></p>
				</div>
			</div>
		</section>
		<?php
	}

	/**
	 * Consent and checkout card.
	 *
	 * @param array $s Settings.
	 */
	private function render_consent( array $s ) {
		$opt_in = 'opt_in' === $s['consent_mode'];
		?>
		<section class="almostout-box" id="almostout-audience">
			<div class="almostout-card-head">
				<?php $this->heading( __( 'Customer consent and checkout', 'almostout' ), __( 'Who gets reminders, and what customers see at checkout.', 'almostout' ) ); ?>
			</div>
			<div class="almostout-row" role="radiogroup" aria-labelledby="almostout-consent-label">
				<span class="almostout-row-label" id="almostout-consent-label"><?php esc_html_e( 'Reminders go to', 'almostout' ); ?></span>
				<div>
					<?php
					$this->choice( 'radio', 'consent_mode', 'opt_out', ! $opt_in, __( 'Every customer, unless they unsubscribe', 'almostout' ), __( 'Shows an opt-out checkbox at checkout.', 'almostout' ) );
					$this->choice( 'radio', 'consent_mode', 'opt_in', $opt_in, __( 'Only customers who tick a box at checkout', 'almostout' ), __( 'Some countries (for example in the EU and the UK) require customers to agree first, with limited exceptions for existing customers. Check what applies to your store.', 'almostout' ) );
					?>
					<p class="almostout-muted"><?php esc_html_e( 'Customers who unsubscribe never get reminder emails, in either mode. Changing this updates the reminders that are not sent yet; customers who are already overdue or were found by the past-order scan are still never emailed automatically.', 'almostout' ); ?></p>
				</div>
			</div>
			<?php
			$this->textarea_row( $s, 'optout_text', __( 'Checkout text (opt-out)', 'almostout' ), __( 'Used with "Every customer". Customers who tick this box are unsubscribed.', 'almostout' ) );
			$this->textarea_row( $s, 'consent_text', __( 'Checkout text (opt-in)', 'almostout' ), __( 'Used with "Only customers who tick a box". The exact text is saved with each order.', 'almostout' ) );
			?>
		</section>
		<?php
	}

	/**
	 * Follow-up coupon card. The fields are dimmed while it is off, never disabled: disabled fields are not saved.
	 *
	 * @param array $s Settings.
	 */
	private function render_coupon( array $s ) {
		$name = $this->name( 'coupon_excluded_products' );
		?>
		<section class="almostout-box" id="almostout-followup">
			<div class="almostout-card-head">
				<?php $this->heading( __( 'Follow-up coupon', 'almostout' ), __( 'One follow-up email with a single-use coupon, locked to the customer\'s email, if they still have not reordered.', 'almostout' ) ); ?>
				<?php $this->choice( 'checkbox', 'followup_enabled', '1', ! empty( $s['followup_enabled'] ), __( 'Enable coupon', 'almostout' ) ); ?>
			</div>
			<div class="almostout-fields<?php echo empty( $s['followup_enabled'] ) ? ' is-off' : ''; ?>" id="almostout-coupon-fields">
				<div class="almostout-field">
					<label for="almostout-coupon_type"><?php esc_html_e( 'Discount type', 'almostout' ); ?></label>
					<select id="almostout-coupon_type" name="<?php echo esc_attr( $this->name( 'coupon_type' ) ); ?>">
						<option value="percent" <?php selected( $s['coupon_type'], 'percent' ); ?>><?php esc_html_e( 'Percentage discount', 'almostout' ); ?></option>
						<option value="fixed_cart" <?php selected( $s['coupon_type'], 'fixed_cart' ); ?>><?php esc_html_e( 'Fixed cart discount', 'almostout' ); ?></option>
					</select>
				</div>
				<?php
				$days = array(
					'min' => '1',
					'max' => '365',
				);
				/* translators: %s: currency symbol */
				$this->number_field( $s, 'coupon_amount', sprintf( __( 'Discount (%% or %s)', 'almostout' ), self::currency() ), array( 'step' => 'any' ) );
				$this->number_field( $s, 'coupon_expiry_days', __( 'Valid for (days)', 'almostout' ), $days );
				$this->number_field( $s, 'followup_days_after', __( 'Send days after run-out', 'almostout' ), array( 'max' => '60' ) + $days );
				/* translators: %s: currency symbol */
				$this->number_field( $s, 'coupon_min_spend', sprintf( __( 'Minimum spend (%s, 0 for none)', 'almostout' ), self::currency() ), array( 'step' => 'any' ) );
				?>
				<div class="almostout-field">
					<label for="almostout-coupon_excluded_products"><?php esc_html_e( 'Excluded products', 'almostout' ); ?></label>
					<select class="wc-product-search" multiple="multiple" style="width:100%;" id="almostout-coupon_excluded_products" name="<?php echo esc_attr( $name ); ?>[]" data-placeholder="<?php esc_attr_e( 'Search for a product…', 'almostout' ); ?>" data-action="woocommerce_json_search_products_and_variations">
						<?php
						foreach ( (array) $s['coupon_excluded_products'] as $product_id ) {
							$product = wc_get_product( $product_id );
							if ( $product ) {
								echo '<option value="' . esc_attr( (string) $product_id ) . '" selected="selected">' . esc_html( wp_strip_all_tags( $product->get_formatted_name() ) ) . '</option>';
							}
						}
						?>
					</select>
				</div>
			</div>
		</section>
		<?php
	}

	/**
	 * WhatsApp message card.
	 *
	 * @param array $s Settings.
	 */
	private function render_whatsapp( array $s ) {
		?>
		<section class="almostout-box" id="almostout-whatsapp">
			<div class="almostout-card-head">
				<?php $this->heading( __( 'WhatsApp message template', 'almostout' ), __( 'Filled in for you when you open WhatsApp from the Due for refill page. You send it yourself.', 'almostout' ) ); ?>
			</div>
			<label class="screen-reader-text" for="almostout-whatsapp_message"><?php esc_html_e( 'WhatsApp message template', 'almostout' ); ?></label>
			<textarea rows="3" id="almostout-whatsapp_message" name="<?php echo esc_attr( $this->name( 'whatsapp_message' ) ); ?>" aria-describedby="almostout-placeholders"><?php echo esc_textarea( (string) $s['whatsapp_message'] ); ?></textarea>
			<p class="almostout-placeholders almostout-muted" id="almostout-placeholders"><?php esc_html_e( 'Placeholders:', 'almostout' ); ?> <code>{first_name}</code> <code>{products}</code> <code>{reorder_link}</code> <code>{store_name}</code></p>
		</section>
		<?php
	}

	/**
	 * Acquisition savings card.
	 *
	 * @param array $s Settings.
	 */
	private function render_savings( array $s ) {
		$labels = self::savings_labels();
		$any    = array( 'step' => 'any' );
		?>
		<section class="almostout-box" id="almostout-savings">
			<div class="almostout-card-head">
				<?php $this->heading( __( 'Estimated net acquisition savings', 'almostout' ), __( 'Your own figures for the estimate on the dashboard. AlmostOut never fills them in for you.', 'almostout' ) ); ?>
			</div>
			<?php
			$this->number_row( $s, 'ad_cost', $labels['ad_cost'], self::currency(), __( 'What you pay in advertising, on average, to acquire one customer. Leave it blank for no estimate.', 'almostout' ), $any );
			$this->number_row( $s, 'return_anyway_pct', $labels['return_anyway_pct'], '%', __( 'Your estimate, from 0 to 100, of how many customers would have reordered without a reminder. AlmostOut cannot measure this.', 'almostout' ), $any + array( 'max' => '100' ) );
			$this->number_row( $s, 'cost_per_email', $labels['cost_per_email'], self::currency(), __( 'What your email service charges per email. Enter 0 if sending is free. If it is blank, messaging costs are shown as unavailable.', 'almostout' ), $any );
			$this->number_row( $s, 'cost_per_whatsapp', $labels['cost_per_whatsapp'], self::currency(), __( 'Enter 0 if you message customers for free.', 'almostout' ), $any );
			?>
			<p class="almostout-formula"><?php echo esc_html( Dashboard::formula() ); ?></p>
		</section>
		<?php
	}

	/**
	 * Currency symbol as plain text. Some symbols come with a non-breaking space, which is removed.
	 *
	 * @return string
	 */
	public static function currency() {
		return trim( str_replace( "\u{00A0}", ' ', html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' ) ) );
	}
}
