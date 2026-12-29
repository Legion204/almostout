<?php
/**
 * Refill reminder email (HTML).
 *
 * Override by copying to yourtheme/woocommerce/emails/almostout-reminder.php.
 *
 * @package AlmostOut
 *
 * @var string    $email_heading
 * @var string    $body
 * @var array     $items  Rows with name, quantity, image_url.
 * @var string    $reorder_url
 * @var string    $unsubscribe_url
 * @var string    $coupon_code
 * @var string    $coupon_expires
 * @var string    $coupon_amount
 * @var string    $additional_content
 * @var string    $reason_text Why the customer gets this email.
 * @var string    $button_color      The shop's WooCommerce base colour.
 * @var string    $button_text_color Black or white, whichever is readable on it.
 * @var \WC_Email $email
 */

defined( 'ABSPATH' ) || exit;

$almostout_start = is_rtl() ? 'right' : 'left';
$almostout_end   = is_rtl() ? 'left' : 'right';

do_action( 'woocommerce_email_header', $email_heading, $email ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core email hook.
?>

<?php echo wp_kses_post( wpautop( wptexturize( $body ) ) ); ?>

<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="width:100%; border-collapse:collapse; border-bottom:1px solid #d9dce2; margin:0 0 24px;">
	<?php foreach ( $items as $almostout_row ) : ?>
		<tr>
			<td style="padding:16px 0; border:0; border-top:1px solid #d9dce2; font-size:16px; font-weight:bold; text-align:<?php echo esc_attr( $almostout_start ); ?>; vertical-align:middle;">
				<?php if ( ! empty( $almostout_row['image_url'] ) ) : ?>
					<img src="<?php echo esc_url( $almostout_row['image_url'] ); ?>" alt="" width="40" height="40" style="vertical-align:middle; margin:0; margin-<?php echo esc_attr( $almostout_end ); ?>:8px;" />
				<?php endif; ?>
				<?php echo esc_html( $almostout_row['name'] ); ?>
			</td>
			<td style="padding:16px 0; padding-<?php echo esc_attr( $almostout_start ); ?>:16px; border:0; border-top:1px solid #d9dce2; font-size:15px; text-align:<?php echo esc_attr( $almostout_end ); ?>; vertical-align:middle; white-space:nowrap;">
				<?php
				/* translators: %s: quantity */
				echo esc_html( sprintf( __( 'You bought %s', 'almostout' ), number_format_i18n( (int) $almostout_row['quantity'] ) ) );
				?>
			</td>
		</tr>
	<?php endforeach; ?>
</table>

<?php if ( ! empty( $coupon_code ) ) : ?>
	<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="width:100%; border-collapse:collapse; margin:0 0 24px;">
		<tr>
			<td align="center" style="padding:18px; border:2px dashed #808791; font-size:14px; line-height:1.6; text-align:center;">
				<?php esc_html_e( 'Your coupon code', 'almostout' ); ?><br>
				<strong style="font-size:22px; letter-spacing:1px; word-break:break-word;"><?php echo esc_html( $coupon_code ); ?></strong><br>
				<?php
				/* translators: 1: discount (e.g. 10%), 2: expiry date */
				echo esc_html( sprintf( __( '%1$s off your refill, valid until %2$s. It is applied automatically when you use the button below.', 'almostout' ), $coupon_amount, $coupon_expires ) );
				?>
			</td>
		</tr>
	</table>
<?php endif; ?>

<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="width:100%; border-collapse:separate; margin:0 0 24px;">
	<tr>
		<td align="center" bgcolor="<?php echo esc_attr( $button_color ); ?>" style="padding:0; border:0; border-radius:4px; background:<?php echo esc_attr( $button_color ); ?>; text-align:center;">
			<a href="<?php echo esc_url( $reorder_url ); ?>" style="display:block; padding:16px 24px; color:<?php echo esc_attr( $button_text_color ); ?>; font-size:17px; font-weight:bold; text-decoration:none;"><?php esc_html_e( 'Reorder in one tap', 'almostout' ); ?></a>
		</td>
	</tr>
</table>

<p style="margin:0 0 16px;"><?php esc_html_e( 'Not running low yet? No need to do anything.', 'almostout' ); ?></p>

<?php
if ( $additional_content ) {
	echo wp_kses_post( wpautop( wptexturize( $additional_content ) ) );
}
?>

<?php if ( ! empty( $unsubscribe_url ) ) : ?>
	<p style="font-size:13px; line-height:1.5; margin:24px 0 0;">
		<?php echo esc_html( isset( $reason_text ) ? $reason_text : __( 'You are getting this because you ordered these products from us.', 'almostout' ) ); ?>
		<a href="<?php echo esc_url( $unsubscribe_url ); ?>" style="color:inherit;"><?php esc_html_e( 'Unsubscribe from reminders', 'almostout' ); ?></a>
	</p>
<?php endif; ?>

<?php
do_action( 'woocommerce_email_footer', $email ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core email hook.
