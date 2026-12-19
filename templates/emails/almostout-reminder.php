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
 * @var \WC_Email $email
 */

defined( 'ABSPATH' ) || exit;

do_action( 'woocommerce_email_header', $email_heading, $email ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core email hook.
?>

<?php echo wp_kses_post( wpautop( wptexturize( $body ) ) ); ?>

<table cellspacing="0" cellpadding="6" border="1" style="width:100%; border-collapse:collapse; margin:0 0 24px;" width="100%">
	<thead>
		<tr>
			<th scope="col" style="text-align:left;"><?php esc_html_e( 'Product', 'almostout' ); ?></th>
			<th scope="col" style="text-align:left;"><?php esc_html_e( 'Quantity you bought', 'almostout' ); ?></th>
		</tr>
	</thead>
	<tbody>
		<?php foreach ( $items as $almostout_row ) : ?>
			<tr>
				<td style="text-align:left; vertical-align:middle;">
					<?php if ( ! empty( $almostout_row['image_url'] ) ) : ?>
						<img src="<?php echo esc_url( $almostout_row['image_url'] ); ?>" alt="" width="40" height="40" style="vertical-align:middle; margin-right:8px;" />
					<?php endif; ?>
					<?php echo esc_html( $almostout_row['name'] ); ?>
				</td>
				<td style="text-align:left; vertical-align:middle;"><?php echo esc_html( (string) $almostout_row['quantity'] ); ?></td>
			</tr>
		<?php endforeach; ?>
	</tbody>
</table>

<?php if ( ! empty( $coupon_code ) ) : ?>
	<p style="margin:0 0 16px;">
		<?php
		echo wp_kses_post(
			sprintf(
				/* translators: 1: discount (e.g. 10%), 2: coupon code, 3: expiry date */
				__( 'As a thank-you, here is %1$s off your refill with code %2$s, valid until %3$s. It is applied automatically when you use the button below.', 'almostout' ),
				'<strong>' . esc_html( $coupon_amount ) . '</strong>',
				'<strong>' . esc_html( $coupon_code ) . '</strong>',
				esc_html( $coupon_expires )
			)
		);
		?>
	</p>
<?php endif; ?>

<p style="margin:0 0 24px; text-align:center;">
	<a href="<?php echo esc_url( $reorder_url ); ?>" style="display:inline-block; padding:12px 24px; background:#2c7a4b; color:#ffffff; text-decoration:none; border-radius:4px; font-weight:bold;"><?php esc_html_e( 'Reorder in one tap', 'almostout' ); ?></a>
</p>

<p style="margin:0 0 16px;"><?php esc_html_e( 'Not running low yet? No need to do anything.', 'almostout' ); ?></p>

<?php
if ( $additional_content ) {
	echo wp_kses_post( wpautop( wptexturize( $additional_content ) ) );
}
?>

<?php if ( ! empty( $unsubscribe_url ) ) : ?>
	<p style="font-size:12px; color:#777777; margin:24px 0 0;">
		<?php echo esc_html( isset( $reason_text ) ? $reason_text : __( 'You are getting this because you ordered these products from us.', 'almostout' ) ); ?>
		<a href="<?php echo esc_url( $unsubscribe_url ); ?>" style="color:#777777;"><?php esc_html_e( 'Unsubscribe from reminders', 'almostout' ); ?></a>
	</p>
<?php endif; ?>

<?php
do_action( 'woocommerce_email_footer', $email ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core email hook.
