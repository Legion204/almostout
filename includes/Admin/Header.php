<?php
/**
 * Shared page header.
 *
 * @package AlmostOut
 */

namespace AlmostOut\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Prints the plugin icon, title and header actions. The AlmostOut submenu links the pages.
 */
final class Header {

	/**
	 * Print the header. WordPress moves admin notices below the hr.
	 *
	 * @param string      $title    Page title.
	 * @param string      $subtitle Line under the title, or empty for the default.
	 * @param string      $icon     Dashicon name.
	 * @param string|null $actions  Escaped HTML for the right side, or null for the default.
	 */
	public static function render( $title, $subtitle = '', $icon = 'bell', $actions = null ) {
		?>
		<div class="almostout-header">
			<div class="almostout-header-brand">
				<span class="almostout-header-icon"><?php echo Ui::icon( $icon ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in icon(). ?></span>
				<div>
					<h1><?php echo esc_html( $title ); ?></h1>
					<p><?php echo esc_html( '' !== $subtitle ? $subtitle : __( 'Customer reorder reminders', 'almostout' ) ); ?></p>
				</div>
			</div>
			<div class="almostout-header-actions">
				<?php
				if ( null !== $actions ) {
					echo $actions; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by the caller.
				} else {
					self::default_actions();
				}
				?>
			</div>
		</div>
		<hr class="wp-header-end">
		<?php
	}

	/**
	 * Documentation link and WooCommerce status.
	 */
	private static function default_actions() {
		?>
				<a class="button" href="<?php echo esc_url( ALMOSTOUT_URL . 'readme.txt' ); ?>" target="_blank">
					<?php echo Ui::icon( 'book' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in icon(). ?>
					<?php esc_html_e( 'View documentation', 'almostout' ); ?>
					<span class="screen-reader-text"><?php esc_html_e( '(opens in a new tab)', 'almostout' ); ?></span>
				</a>
				<?php if ( class_exists( 'WooCommerce' ) ) : ?>
					<span class="almostout-connected">
						<?php echo Ui::icon( 'yes-alt' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in icon(). ?>
						<?php esc_html_e( 'WooCommerce connected', 'almostout' ); ?>
					</span>
				<?php endif; ?>
		<?php
	}
}
