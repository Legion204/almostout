<?php
/**
 * Refill reminder email (plain text).
 *
 * Override by copying to yourtheme/woocommerce/emails/plain/almostout-reminder.php.
 *
 * @package AlmostOut
 *
 * @var string    $email_heading
 * @var string    $body
 * @var array     $items
 * @var string    $reorder_url
 * @var string    $unsubscribe_url
 * @var string    $reason_text
 * @var string    $coupon_code
 * @var string    $coupon_expires
 * @var string    $coupon_amount
 * @var string    $additional_content
 * @var \WC_Email $email
 */

defined( 'ABSPATH' ) || exit;

echo '= ' . esc_html( wp_strip_all_tags( $email_heading ) ) . " =\n\n";
echo esc_html( wp_strip_all_tags( wptexturize( $body ) ) ) . "\n\n";

foreach ( $items as $almostout_row ) {
	/* translators: 1: product name, 2: quantity */
	echo '- ' . esc_html( sprintf( __( '%1$s (you bought %2$d)', 'almostout' ), $almostout_row['name'], (int) $almostout_row['quantity'] ) ) . "\n";
}
echo "\n";

if ( ! empty( $coupon_code ) ) {
	/* translators: 1: discount, 2: coupon code, 3: expiry date */
	echo esc_html( sprintf( __( 'As a thank-you, here is %1$s off your refill with code %2$s, valid until %3$s. It is applied automatically when you use the link below.', 'almostout' ), $coupon_amount, $coupon_code, $coupon_expires ) ) . "\n\n";
}

echo esc_html__( 'Reorder in one tap:', 'almostout' ) . "\n" . esc_url_raw( $reorder_url ) . "\n\n";
echo esc_html__( 'Not running low yet? No need to do anything.', 'almostout' ) . "\n\n";

if ( $additional_content ) {
	echo esc_html( wp_strip_all_tags( wptexturize( $additional_content ) ) ) . "\n\n";
}

if ( ! empty( $unsubscribe_url ) ) {
	if ( ! empty( $reason_text ) ) {
		echo esc_html( $reason_text ) . "\n";
	}
	echo esc_html__( 'Unsubscribe from reminders:', 'almostout' ) . "\n" . esc_url_raw( $unsubscribe_url ) . "\n\n";
}

echo "----------------------------------------\n\n";
echo wp_kses_post( apply_filters( 'woocommerce_email_footer_text', get_option( 'woocommerce_email_footer_text' ) ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core email hook.
