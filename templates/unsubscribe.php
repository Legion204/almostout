<?php
/**
 * Unsubscribe page.
 *
 * Override by copying to yourtheme/almostout/unsubscribe.php.
 *
 * @package AlmostOut
 *
 * @var string $state      confirm|done|invalid
 * @var string $token      Raw token (posted back).
 * @var string $action_url Form action.
 * @var string $shop_url   Shop URL.
 */

defined( 'ABSPATH' ) || exit;

$almostout_block_theme = function_exists( 'wp_is_block_theme' ) && wp_is_block_theme();

if ( $almostout_block_theme ) {
	?>
	<!DOCTYPE html>
	<html <?php language_attributes(); ?>>
	<head>
		<meta charset="<?php bloginfo( 'charset' ); ?>" />
		<meta name="viewport" content="width=device-width, initial-scale=1" />
		<meta name="robots" content="noindex, nofollow" />
		<?php wp_head(); ?>
	</head>
	<body <?php body_class(); ?>>
	<?php
} else {
	get_header();
}
?>
<main class="almostout-unsubscribe" style="max-width:560px; margin:48px auto; padding:0 16px;">
	<?php if ( 'confirm' === $state ) : ?>
		<h1><?php esc_html_e( 'Stop refill reminders?', 'almostout' ); ?></h1>
		<p><?php echo esc_html( sprintf( /* translators: %s: store name */ __( 'You will no longer get emails or WhatsApp messages from %s reminding you when you may be running low on something you bought.', 'almostout' ), get_bloginfo( 'name' ) ) ); ?></p>
		<form method="post" action="<?php echo esc_url( $action_url ); ?>">
			<input type="hidden" name="token" value="<?php echo esc_attr( $token ); ?>" />
			<button type="submit" class="button wp-element-button"><?php esc_html_e( 'Unsubscribe', 'almostout' ); ?></button>
		</form>
	<?php elseif ( 'done' === $state ) : ?>
		<h1><?php esc_html_e( 'You are unsubscribed', 'almostout' ); ?></h1>
		<p><?php esc_html_e( 'You will not get any more refill reminders. Order confirmations and other order emails are not affected.', 'almostout' ); ?></p>
		<p><a href="<?php echo esc_url( $shop_url ); ?>"><?php esc_html_e( 'Continue shopping', 'almostout' ); ?></a></p>
	<?php else : ?>
		<h1><?php esc_html_e( 'This link is not valid', 'almostout' ); ?></h1>
		<p><?php esc_html_e( 'Please use the unsubscribe link from your most recent reminder email.', 'almostout' ); ?></p>
	<?php endif; ?>
</main>
<?php
if ( $almostout_block_theme ) {
	wp_footer();
	echo '</body></html>';
} else {
	get_footer();
}
