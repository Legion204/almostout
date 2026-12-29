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
		// So does a coupon prefix that cannot be used.
		if ( null === Settings::coupon_prefix( isset( $input['coupon_prefix'] ) ? $input['coupon_prefix'] : '' ) ) {
			$input['coupon_prefix'] = Settings::get( 'coupon_prefix' );
			add_settings_error( Settings::OPTION, 'almostout_coupon_prefix', __( 'The start of the coupon code can only have letters A to Z, numbers and hyphens, 20 at most, so it was not changed. Your other settings were saved.', 'almostout' ) );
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
	 * Start a row: label on the left, control on the right.
	 *
	 * @param string $label Label.
	 * @param string $id    ID of the control.
	 */
	private function open_row( $label, $id ) {
		echo '<div class="ao-set-f"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label><div>';
	}

	/**
	 * End the row started by open_row().
	 *
	 * @param string $help    Help text under the control, or empty.
	 * @param string $help_id ID of the help text, or empty.
	 */
	private function close_row( $help = '', $help_id = '' ) {
		if ( '' !== $help ) {
			echo '<p class="almostout-muted"' . ( '' !== $help_id ? ' id="' . esc_attr( $help_id ) . '"' : '' ) . '>' . esc_html( $help ) . '</p>';
		}
		echo '</div></div>';
	}

	/**
	 * Print a row with an on/off switch, which is a checkbox.
	 *
	 * @param array  $s     Settings.
	 * @param string $key   Key.
	 * @param string $label Label.
	 * @param string $help  Help text, or empty.
	 */
	private function switch_row( array $s, $key, $label, $help = '' ) {
		$id = 'almostout-' . $key;
		$this->open_row( $label, $id );
		echo '<input type="checkbox" role="switch" class="ao-switch" id="' . esc_attr( $id ) . '" name="' . esc_attr( $this->name( $key ) ) . '" value="1"' . checked( ! empty( $s[ $key ] ), true, false ) . ( '' !== $help ? ' aria-describedby="' . esc_attr( $id ) . '-help"' : '' ) . '>';
		$this->close_row( $help, $id . '-help' );
	}

	/**
	 * Print a row with a number input followed by its unit.
	 *
	 * @param array  $s     Settings.
	 * @param string $key   Key.
	 * @param string $label Label.
	 * @param string $unit  Text after the input.
	 * @param string $help  Help text, or empty.
	 * @param array  $attrs Extra attributes.
	 */
	private function number_row( array $s, $key, $label, $unit, $help = '', array $attrs = array() ) {
		$id = 'almostout-' . $key;
		$this->open_row( $label, $id );
		echo '<div class="almostout-input-unit">';
		$this->number_input( $s, $key, $attrs + array( 'aria-describedby' => $id . '-unit' . ( '' !== $help ? ' ' . $id . '-help' : '' ) ) );
		echo '<span id="' . esc_attr( $id ) . '-unit">' . esc_html( $unit ) . '</span></div>';
		$this->close_row( $help, $id . '-help' );
	}

	/**
	 * Print a row with a text area.
	 *
	 * @param array  $s     Settings.
	 * @param string $key   Key.
	 * @param string $label Label.
	 * @param string $help  Help text.
	 */
	private function textarea_row( array $s, $key, $label, $help ) {
		$id = 'almostout-' . $key;
		$this->open_row( $label, $id );
		echo '<textarea rows="2" id="' . esc_attr( $id ) . '" name="' . esc_attr( $this->name( $key ) ) . '" aria-describedby="' . esc_attr( $id ) . '-help">' . esc_textarea( (string) $s[ $key ] ) . '</textarea>';
		$this->close_row( $help, $id . '-help' );
	}

	/**
	 * Print a checkbox or radio button as a card, with help text under its label.
	 *
	 * @param string $type    checkbox|radio.
	 * @param string $key     Key.
	 * @param string $value   Value when chosen.
	 * @param bool   $checked Whether it is chosen.
	 * @param string $label   Label.
	 * @param string $help    Help text.
	 */
	private function choice( $type, $key, $value, $checked, $label, $help ) {
		echo '<label class="ao-option"><input type="' . esc_attr( $type ) . '" name="' . esc_attr( $this->name( $key ) ) . '" value="' . esc_attr( $value ) . '"' . checked( $checked, true, false ) . '><span><strong>' . esc_html( $label ) . '</strong><span class="almostout-muted">' . esc_html( $help ) . '</span></span></label>';
	}

	/**
	 * Links to the sections, for the side of the page.
	 *
	 * @return string Escaped HTML.
	 */
	private static function navigation() {
		$links = array(
			'almostout-reminders' => array( 'clock', __( 'Reminder schedule', 'almostout' ) ),
			'almostout-audience'  => array( 'users', __( 'Consent and checkout', 'almostout' ) ),
			'almostout-followup'  => array( 'tag', __( 'Follow-up coupon', 'almostout' ) ),
			'almostout-whatsapp'  => array( 'chat', __( 'WhatsApp message', 'almostout' ) ),
			'almostout-savings'   => array( 'chart', __( 'Savings estimate', 'almostout' ) ),
			'almostout-data'      => array( 'trash', __( 'Uninstall', 'almostout' ) ),
		);
		$html  = '<nav class="ao-set-nav" aria-label="' . esc_attr__( 'Settings sections', 'almostout' ) . '">';
		foreach ( $links as $id => list( $icon, $label ) ) {
			$html .= '<a href="#' . esc_attr( $id ) . '"' . ( 'almostout-data' === $id ? ' class="is-danger"' : '' ) . '>' . Ui::icon( $icon ) . esc_html( $label ) . '</a>';
		}
		return $html . '</nav>';
	}

	/**
	 * Start a section. All of them are printed, in one form; assets/settings.js shows one at a time.
	 *
	 * @param string $id    Element ID; the navigation and other pages link to it.
	 * @param string $title Title.
	 * @param string $text  Line under the title.
	 * @param string $link  Escaped HTML of a link after that line, or empty.
	 */
	private function open_section( $id, $title, $text, $link = '' ) {
		echo '<section id="' . esc_attr( $id ) . '" class="ao-set-sec solo" aria-labelledby="' . esc_attr( $id ) . '-title"><div class="almostout-box"><h2 id="' . esc_attr( $id ) . '-title">' . esc_html( $title ) . '</h2><p class="ao-set-intro">' . esc_html( $text ) . ( '' !== $link ? ' ' . $link : '' ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The link is escaped by the caller.
	}

	/**
	 * End the section started by open_section().
	 */
	private function close_section() {
		echo '</div></section>';
	}

	/**
	 * Print the result of saving.
	 *
	 * @param array[] $messages From get_settings_errors().
	 */
	private function render_messages( array $messages ) {
		foreach ( $messages as $message ) {
			$tone = in_array( $message['type'], array( 'success', 'updated' ), true ) ? 'success' : ( in_array( $message['type'], array( 'warning', 'info' ), true ) ? $message['type'] : 'error' );
			echo Ui::notice( $tone, wp_strip_all_tags( $message['message'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in notice().
		}
	}

	/**
	 * Render the page.
	 */
	public function render() {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'almostout' ) );
		}
		$s = Settings::all();
		Header::open( __( 'Settings', 'almostout' ), null, null, '', 'almostout-settings', '', self::navigation() );
		$messages = get_settings_errors();
		$this->render_messages( $messages );
		TestEmail::render_notice();
		TestEmail::render_form();
		if ( get_option( \AlmostOut\Emails\ReminderEmail::HEADER_DROPPED_OPTION ) ) {
			echo Ui::notice( 'info', __( 'Your site sends email with PHP mail(), which cannot carry the one-click unsubscribe headers that Gmail and other mail apps use, so AlmostOut leaves them out. Every reminder still contains a working unsubscribe link. To add the headers, send email through SMTP (for example with an SMTP plugin).', 'almostout' ), false ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in notice().
		}
		// Only the coupon prefix and the savings figures can be refused. Their section must then be the one on show.
		$codes = wp_list_pluck( $messages, 'code' );
		$show  = '';
		if ( in_array( 'almostout_coupon_prefix', $codes, true ) ) {
			$show = 'almostout-followup';
		} elseif ( array_intersect( $codes, preg_filter( '/^/', 'almostout_', array_keys( self::savings_labels() ) ) ) ) {
			$show = 'almostout-savings';
		}
		?>
			<form method="post" action="options.php" id="<?php echo esc_attr( self::FORM_ID ); ?>"<?php echo $show ? ' data-almostout-show="' . esc_attr( $show ) . '"' : ''; ?>>
				<?php
				settings_fields( self::GROUP );
				$this->render_schedule( $s );
				$this->render_consent( $s );
				$this->render_coupon( $s );
				$this->render_whatsapp( $s );
				$this->render_savings( $s );
				$this->open_section( 'almostout-data', __( 'Uninstall and data cleanup', 'almostout' ), __( 'What happens to your data if you delete the plugin.', 'almostout' ) );
				echo '<div class="almostout-danger">';
				$this->choice( 'checkbox', 'delete_data_on_uninstall', '1', ! empty( $s['delete_data_on_uninstall'] ), __( 'Delete data on uninstall', 'almostout' ), __( 'When ticked, deleting the plugin also deletes its reminders, contacts, statistics and settings, the refill days on products and the AlmostOut coupons. Orders are never changed.', 'almostout' ) );
				echo '</div>';
				$this->close_section();
				?>
				<div class="ao-set-save"><span class="almostout-muted"><?php esc_html_e( 'Saves all sections', 'almostout' ); ?></span><button type="submit" class="button button-primary ao-large"><?php esc_html_e( 'Save changes', 'almostout' ); ?></button></div>
			</form>
		<?php
		wp_print_scripts( 'almostout-settings' ); // Here instead of in the footer, so the sections do not all flash up first.
		Header::close( true );
	}

	/**
	 * Reminder schedule section.
	 *
	 * @param array $s Settings.
	 */
	private function render_schedule( array $s ) {
		$this->open_section(
			'almostout-reminders',
			__( 'Reminder schedule', 'almostout' ),
			__( 'When customers get their refill reminder emails.', 'almostout' ),
			'<a href="' . esc_url( admin_url( 'admin.php?page=wc-settings&tab=email&section=almostout_reminder_email' ) ) . '">' . esc_html__( 'Edit wording in WooCommerce → Emails', 'almostout' ) . '</a>'
		);
		$this->switch_row( $s, 'auto_send', __( 'Automatic emails', 'almostout' ), __( 'Sends reminder and follow-up emails automatically. When off, nothing is emailed automatically: send them yourself, one customer at a time, from the Due for refill page.', 'almostout' ) );
		$this->number_row( $s, 'reminder_days_before', __( 'Remind before run-out', 'almostout' ), __( 'days before they run out', 'almostout' ), __( 'The run-out date is the order completed date plus refill days times quantity. Set "Refill days per unit" on each product.', 'almostout' ), array( 'max' => '60' ) );
		$this->number_row( $s, 'group_window_days', __( 'Combine items due within', 'almostout' ), __( 'days', 'almostout' ), __( 'Products due close together go into one email.', 'almostout' ), array( 'max' => '30' ) );
		$this->open_row( __( 'Send test emails to', 'almostout' ), 'almostout-test-recipient' );
		?>
			<div class="ao-input-button">
				<?php TestEmail::render_recipient(); ?>
				<button type="submit" class="button" form="<?php echo esc_attr( TestEmail::FORM_ID ); ?>"><?php echo Ui::icon( 'mail' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in icon(). ?><?php esc_html_e( 'Send test email', 'almostout' ); ?></button>
			</div>
		<?php
		$this->close_row( __( 'It is not saved, and the links in a test email do not work.', 'almostout' ) );
		$this->close_section();
	}

	/**
	 * Consent and checkout section.
	 *
	 * @param array $s Settings.
	 */
	private function render_consent( array $s ) {
		$opt_in = 'opt_in' === $s['consent_mode'];
		$this->open_section( 'almostout-audience', __( 'Customer consent and checkout', 'almostout' ), __( 'Who gets reminders, and what customers see at checkout.', 'almostout' ) );
		echo '<div class="ao-options" role="radiogroup" aria-label="' . esc_attr__( 'Reminders go to', 'almostout' ) . '">';
		$this->choice( 'radio', 'consent_mode', 'opt_out', ! $opt_in, __( 'Every customer, unless they unsubscribe', 'almostout' ), __( 'Shows an opt-out checkbox at checkout.', 'almostout' ) );
		$this->choice( 'radio', 'consent_mode', 'opt_in', $opt_in, __( 'Only customers who tick a box at checkout', 'almostout' ), __( 'Some countries (for example in the EU and the UK) require customers to agree first, with limited exceptions for existing customers. Check what applies to your store.', 'almostout' ) );
		echo '<p class="almostout-muted">' . esc_html__( 'Customers who unsubscribe never get reminder emails, in either mode. Changing this updates the reminders that are not sent yet; customers who are already overdue or were found by the past-order scan are still never emailed automatically.', 'almostout' ) . '</p></div>';
		$this->textarea_row( $s, 'optout_text', __( 'Checkout text (opt-out)', 'almostout' ), __( 'Used with "Every customer". Customers who tick this box are unsubscribed.', 'almostout' ) );
		$this->textarea_row( $s, 'consent_text', __( 'Checkout text (opt-in)', 'almostout' ), __( 'Used with "Only customers who tick a box". The exact text is saved with each order.', 'almostout' ) );
		$this->close_section();
	}

	/**
	 * Follow-up coupon section. The fields are dimmed while it is off, never disabled: disabled fields are not saved.
	 *
	 * @param array $s Settings.
	 */
	private function render_coupon( array $s ) {
		$days = array(
			'min' => '1',
			'max' => '365',
		);
		$any  = array( 'step' => 'any' );
		$unit = __( 'days', 'almostout' );
		$this->open_section( 'almostout-followup', __( 'Follow-up coupon', 'almostout' ), __( 'One follow-up email with a single-use coupon, locked to the customer\'s email, if they still have not reordered.', 'almostout' ) );
		$this->switch_row( $s, 'followup_enabled', __( 'Enable coupon', 'almostout' ) );
		// Outside the dimmed fields: coupons made on a customer's page use it too.
		$this->open_row( __( 'Coupon code starts with', 'almostout' ), 'almostout-coupon_prefix' );
		echo '<input type="text" id="almostout-coupon_prefix" name="' . esc_attr( $this->name( 'coupon_prefix' ) ) . '" value="' . esc_attr( (string) $s['coupon_prefix'] ) . '" maxlength="20" autocomplete="off" spellcheck="false" aria-describedby="almostout-coupon_prefix-help">';
		/* translators: %s: example coupon code */
		$this->close_row( sprintf( __( 'For example %s. The last 8 characters are random and different for every coupon, so nobody can guess a code. Also used for coupons you create on a customer\'s page. Coupons already made keep their code.', 'almostout' ), $s['coupon_prefix'] . '-7KQ2M9XP' ), 'almostout-coupon_prefix-help' );
		echo '<div id="almostout-coupon-fields"' . ( empty( $s['followup_enabled'] ) ? ' class="is-off"' : '' ) . '>';
		$this->open_row( __( 'Discount type', 'almostout' ), 'almostout-coupon_type' );
		?>
			<select id="almostout-coupon_type" name="<?php echo esc_attr( $this->name( 'coupon_type' ) ); ?>">
				<option value="percent" <?php selected( $s['coupon_type'], 'percent' ); ?>><?php esc_html_e( 'Percentage discount', 'almostout' ); ?></option>
				<option value="fixed_cart" <?php selected( $s['coupon_type'], 'fixed_cart' ); ?>><?php esc_html_e( 'Fixed cart discount', 'almostout' ); ?></option>
			</select>
		<?php
		$this->close_row();
		/* translators: %s: currency symbol */
		$this->number_row( $s, 'coupon_amount', __( 'Discount', 'almostout' ), sprintf( __( '%% or %s', 'almostout' ), self::currency() ), '', $any );
		$this->number_row( $s, 'coupon_expiry_days', __( 'Valid for', 'almostout' ), $unit, '', $days );
		$this->number_row( $s, 'followup_days_after', __( 'Send after run-out', 'almostout' ), $unit, '', array( 'max' => '60' ) + $days );
		$this->number_row( $s, 'coupon_min_spend', __( 'Minimum spend', 'almostout' ), self::currency(), __( 'Enter 0 for none.', 'almostout' ), $any );
		$this->open_row( __( 'Excluded products', 'almostout' ), 'almostout-coupon_excluded_products' );
		?>
			<select class="wc-product-search" multiple="multiple" style="width:100%;" id="almostout-coupon_excluded_products" name="<?php echo esc_attr( $this->name( 'coupon_excluded_products' ) ); ?>[]" data-placeholder="<?php esc_attr_e( 'Search for a product…', 'almostout' ); ?>" data-action="woocommerce_json_search_products_and_variations">
				<?php
				foreach ( (array) $s['coupon_excluded_products'] as $product_id ) {
					$product = wc_get_product( $product_id );
					if ( $product ) {
						echo '<option value="' . esc_attr( (string) $product_id ) . '" selected="selected">' . esc_html( wp_strip_all_tags( $product->get_formatted_name() ) ) . '</option>';
					}
				}
				?>
			</select>
		<?php
		$this->close_row();
		echo '</div>';
		$this->close_section();
	}

	/**
	 * WhatsApp message section.
	 *
	 * @param array $s Settings.
	 */
	private function render_whatsapp( array $s ) {
		$this->open_section( 'almostout-whatsapp', __( 'WhatsApp message template', 'almostout' ), __( 'Filled in for you when you open WhatsApp from the Due for refill page. You send it yourself.', 'almostout' ) );
		$this->open_row( __( 'Message', 'almostout' ), 'almostout-whatsapp_message' );
		?>
			<textarea rows="3" id="almostout-whatsapp_message" name="<?php echo esc_attr( $this->name( 'whatsapp_message' ) ); ?>" aria-describedby="almostout-placeholders"><?php echo esc_textarea( (string) $s['whatsapp_message'] ); ?></textarea>
			<p class="almostout-placeholders almostout-muted" id="almostout-placeholders"><?php esc_html_e( 'Placeholders:', 'almostout' ); ?> <code>{first_name}</code> <code>{products}</code> <code>{reorder_link}</code> <code>{store_name}</code></p>
		<?php
		$this->close_row();
		$this->close_section();
	}

	/**
	 * Acquisition savings section.
	 *
	 * @param array $s Settings.
	 */
	private function render_savings( array $s ) {
		$labels = self::savings_labels();
		$any    = array( 'step' => 'any' );
		$this->open_section( 'almostout-savings', __( 'Estimated net acquisition savings', 'almostout' ), __( 'Your own figures for the estimate on the dashboard. AlmostOut never fills them in for you.', 'almostout' ) );
		$this->number_row( $s, 'ad_cost', $labels['ad_cost'], self::currency(), __( 'What you pay in advertising, on average, to acquire one customer. Leave it blank for no estimate.', 'almostout' ), $any );
		$this->number_row( $s, 'return_anyway_pct', $labels['return_anyway_pct'], '%', __( 'Your estimate, from 0 to 100, of how many customers would have reordered without a reminder. AlmostOut cannot measure this.', 'almostout' ), $any + array( 'max' => '100' ) );
		$this->number_row( $s, 'cost_per_email', $labels['cost_per_email'], self::currency(), __( 'What your email service charges per email. Enter 0 if sending is free. If it is blank, messaging costs are shown as unavailable.', 'almostout' ), $any );
		$this->number_row( $s, 'cost_per_whatsapp', $labels['cost_per_whatsapp'], self::currency(), __( 'Enter 0 if you message customers for free.', 'almostout' ), $any );
		echo '<p class="almostout-formula">' . esc_html( Dashboard::formula() ) . '</p>';
		$this->close_section();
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
