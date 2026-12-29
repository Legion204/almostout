<?php
/**
 * Plugin settings: defaults, access and sanitisation.
 *
 * @package AlmostOut
 */

namespace AlmostOut;

defined( 'ABSPATH' ) || exit;

/**
 * Settings stored in a single option.
 */
final class Settings {

	const OPTION = 'almostout_settings';

	/**
	 * Days a reorder link stays valid (after due date or creation, whichever is later).
	 */
	const LINK_LIFETIME_DAYS = 30;

	/**
	 * Figures behind the savings estimate and the highest value each accepts. The lowest is 0.
	 */
	const SAVINGS_MAX = array(
		'ad_cost'           => 1.0E+12,
		'return_anyway_pct' => 100,
		'cost_per_email'    => 1.0E+12,
		'cost_per_whatsapp' => 1.0E+12,
	);

	const DEFAULT_COUPON_PREFIX = 'ALMOSTOUT';

	/**
	 * Default values. The figures behind the savings estimate have no default on purpose: they are
	 * null until the owner sets them.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults() {
		return array(
			'auto_send'                => true,
			'reminder_days_before'     => 3,
			'group_window_days'        => 7,
			'consent_mode'             => 'opt_out',
			'consent_text'             => self::default_consent_text(),
			'optout_text'              => self::default_optout_text(),
			'followup_enabled'         => false,
			'followup_days_after'      => 5,
			'coupon_prefix'            => self::DEFAULT_COUPON_PREFIX,
			'coupon_type'              => 'percent',
			'coupon_amount'            => 10,
			'coupon_expiry_days'       => 7,
			'coupon_min_spend'         => 0,
			'coupon_excluded_products' => array(),
			'whatsapp_message'         => self::default_whatsapp_message(),
			'ad_cost'                  => null,
			'return_anyway_pct'        => null,
			'cost_per_email'           => null,
			'cost_per_whatsapp'        => null,
			'delete_data_on_uninstall' => false,
		);
	}

	/**
	 * Default checkout text in opt-out mode (ticking it unsubscribes).
	 *
	 * @return string
	 */
	public static function default_optout_text() {
		return __( 'Do not send me refill reminders', 'almostout' );
	}

	/**
	 * Default consent checkbox text.
	 *
	 * @return string
	 */
	public static function default_consent_text() {
		return __( 'Remind me by email or WhatsApp when I am almost out of what I bought, and send me occasional offers to reorder. I can unsubscribe at any time.', 'almostout' );
	}

	/**
	 * Default prefilled WhatsApp message. Placeholders: {first_name}, {products}, {reorder_link}, {store_name}.
	 *
	 * @return string
	 */
	public static function default_whatsapp_message() {
		return __( 'Hi {first_name}, you may be almost out of {products} from {store_name}. You can reorder in one tap here: {reorder_link}', 'almostout' );
	}

	/**
	 * All settings merged with defaults.
	 *
	 * @return array<string, mixed>
	 */
	public static function all() {
		$stored = get_option( self::OPTION, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}
		return array_merge( self::defaults(), $stored );
	}

	/**
	 * Get one setting.
	 *
	 * @param string $key Setting key.
	 * @return mixed
	 */
	public static function get( $key ) {
		$all = self::all();
		return array_key_exists( $key, $all ) ? $all[ $key ] : null;
	}

	/**
	 * Update some settings (already sanitised values are re-sanitised).
	 *
	 * @param array<string, mixed> $values Values to merge.
	 */
	public static function update( array $values ) {
		$merged = array_merge( self::all(), $values );
		update_option( self::OPTION, self::sanitize( $merged ), true );
	}

	/**
	 * Whether the owner has entered what the savings estimate needs: the average customer
	 * acquisition cost and the organic reorder rate.
	 *
	 * @return bool
	 */
	public static function savings_ready() {
		return null !== self::get( 'ad_cost' ) && null !== self::get( 'return_anyway_pct' );
	}

	/**
	 * Read one of the savings figures (see SAVINGS_MAX). Blank and invalid values are null:
	 * they are never turned into a number the owner did not enter.
	 *
	 * @param string $key   Setting key.
	 * @param mixed  $value Raw value.
	 * @return float|null
	 */
	public static function savings_number( $key, $value ) {
		$value = is_scalar( $value ) ? trim( (string) $value ) : '';
		if ( ! is_numeric( $value ) ) {
			$value = str_replace( wc_get_price_decimal_separator(), '.', $value );
		}
		$number = is_numeric( $value ) ? (float) $value : -1.0;
		return $number >= 0 && $number <= self::SAVINGS_MAX[ $key ] ? $number : null;
	}

	/**
	 * Read the start of the coupon codes: letters A to Z, digits and hyphens, 20 at most.
	 * Spaces become hyphens and blank means the default.
	 *
	 * @param mixed $value Raw value.
	 * @return string|null Null if it cannot be used.
	 */
	public static function coupon_prefix( $value ) {
		$value = is_scalar( $value ) ? trim( (string) $value ) : '';
		if ( '' === $value ) {
			return self::DEFAULT_COUPON_PREFIX;
		}
		$value = strtoupper( trim( preg_replace( '/[\s-]+/', '-', $value ), '-' ) );
		return 1 === preg_match( '/^[A-Z0-9-]{1,20}$/D', $value ) ? $value : null;
	}

	/**
	 * Sanitise a full settings array. Unknown keys are dropped.
	 *
	 * @param mixed $input Raw input.
	 * @return array<string, mixed>
	 */
	public static function sanitize( $input ) {
		$input    = is_array( $input ) ? $input : array();
		$defaults = self::defaults();
		$out      = array();

		$int   = static function ( $key, $min, $max ) use ( $input, $defaults ) {
			$v = isset( $input[ $key ] ) ? (int) $input[ $key ] : (int) $defaults[ $key ];
			return max( $min, min( $max, $v ) );
		};
		$money = static function ( $key ) use ( $input, $defaults ) {
			$v = isset( $input[ $key ] ) ? $input[ $key ] : $defaults[ $key ];
			return max( 0.0, (float) wc_format_decimal( (string) $v ) );
		};

		$out['reminder_days_before'] = $int( 'reminder_days_before', 0, 60 );
		$out['group_window_days']    = $int( 'group_window_days', 0, 30 );
		$out['followup_days_after']  = $int( 'followup_days_after', 1, 60 );
		$out['coupon_expiry_days']   = $int( 'coupon_expiry_days', 1, 365 );

		foreach ( array( 'auto_send', 'followup_enabled', 'delete_data_on_uninstall' ) as $key ) {
			$out[ $key ] = isset( $input[ $key ] ) ? (bool) $input[ $key ] : (bool) $defaults[ $key ];
		}

		$out['consent_mode'] = ( isset( $input['consent_mode'] ) && 'opt_in' === $input['consent_mode'] ) ? 'opt_in' : 'opt_out';

		$consent             = isset( $input['consent_text'] ) ? sanitize_textarea_field( $input['consent_text'] ) : '';
		$out['consent_text'] = '' !== trim( $consent ) ? $consent : self::default_consent_text();
		$optout              = isset( $input['optout_text'] ) ? sanitize_textarea_field( $input['optout_text'] ) : '';
		$out['optout_text']  = '' !== trim( $optout ) ? $optout : self::default_optout_text();

		$message                 = isset( $input['whatsapp_message'] ) ? sanitize_textarea_field( $input['whatsapp_message'] ) : '';
		$out['whatsapp_message'] = '' !== trim( $message ) ? $message : self::default_whatsapp_message();

		$prefix               = self::coupon_prefix( isset( $input['coupon_prefix'] ) ? $input['coupon_prefix'] : '' );
		$out['coupon_prefix'] = null === $prefix ? self::DEFAULT_COUPON_PREFIX : $prefix;

		$out['coupon_type'] = ( isset( $input['coupon_type'] ) && 'fixed_cart' === $input['coupon_type'] ) ? 'fixed_cart' : 'percent';
		$amount             = $money( 'coupon_amount' );
		if ( 'percent' === $out['coupon_type'] ) {
			$amount = min( 100.0, $amount );
		}
		$out['coupon_amount']    = $amount;
		$out['coupon_min_spend'] = $money( 'coupon_min_spend' );

		$excluded = isset( $input['coupon_excluded_products'] ) ? (array) $input['coupon_excluded_products'] : array();
		$excluded = array_values( array_unique( array_filter( array_map( 'absint', $excluded ) ) ) );

		$out['coupon_excluded_products'] = $excluded;

		foreach ( array_keys( self::SAVINGS_MAX ) as $key ) {
			$out[ $key ] = self::savings_number( $key, isset( $input[ $key ] ) ? $input[ $key ] : null );
		}

		return $out;
	}
}
