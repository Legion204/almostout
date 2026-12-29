<?php
/**
 * Frame of the AlmostOut pages: top bar with tabs, title and page area.
 *
 * @package AlmostOut
 */

namespace AlmostOut\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Every AlmostOut page starts with open() and ends with close().
 */
final class Header {

	/**
	 * Start a page.
	 *
	 * The hr marks where WordPress moves admin notices, so they appear under the title.
	 *
	 * @param string      $title    Page title.
	 * @param string|null $subtitle Line under the title. Default: what the plugin does. Null for none.
	 * @param string|null $actions  Escaped HTML for the end of the top bar. Null for the documentation link.
	 * @param string      $status   Escaped HTML beside the title, such as a badge.
	 * @param string      $classes  Extra classes of the wrapper.
	 * @param string      $back     Escaped HTML of the link back to the page above, or empty.
	 * @param string      $side     Escaped HTML beside the page area, or empty. Then call close( true ).
	 */
	public static function open( $title, $subtitle = '', $actions = null, $status = '', $classes = '', $back = '', $side = '' ) {
		?>
		<div class="<?php echo esc_attr( trim( 'wrap almostout-wrap ' . $classes ) ); ?>">
			<?php include ALMOSTOUT_DIR . 'assets/icons.svg'; // The icon shapes, once per page; Ui::icon() refers to them. ?>
			<div class="ao-top">
				<div class="ao-logo"><span aria-hidden="true"><?php include ALMOSTOUT_DIR . 'assets/images/almostout-icon.svg'; // Not an img: that would appear a moment after the page. ?></span><?php esc_html_e( 'AlmostOut', 'almostout' ); ?></div>
				<?php self::tabs(); ?>
				<div class="ao-top-actions"><?php echo null === $actions ? self::documentation_link() : $actions; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by the caller. ?></div>
			</div>
			<?php echo '' !== $side ? '<div class="ao-set">' . $side : ''; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by the caller. ?>
			<div class="ao-page">
				<?php if ( '' !== $back ) : ?>
					<p class="ao-back"><?php echo $back; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by the caller. ?></p>
				<?php endif; ?>
				<?php if ( '' !== $title ) : ?>
				<div class="ao-title">
					<div>
						<h1><?php echo esc_html( $title ); ?></h1>
						<?php if ( null !== $subtitle ) : ?>
							<p><?php echo esc_html( '' !== $subtitle ? $subtitle : __( 'Customer reorder reminders', 'almostout' ) ); ?></p>
						<?php endif; ?>
					</div>
					<?php echo $status; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by the caller. ?>
				</div>
				<?php endif; ?>
				<hr class="wp-header-end">
		<?php
	}

	/**
	 * Ask the browser to keep the page before this one on screen until this one is complete, up to
	 * the element close() prints. Otherwise a part of it can show first. Browsers that do not know
	 * this ignore it.
	 */
	public static function wait_for_page() {
		echo '<link rel="expect" href="#almostout-page-end" blocking="render">' . "\n";
	}

	/**
	 * End the page started by open().
	 *
	 * @param bool $side Whether open() got something to print beside the page area.
	 */
	public static function close( $side = false ) {
		echo '<span id="almostout-page-end" hidden></span>' . ( $side ? '</div></div></div>' : '</div></div>' );
	}

	/**
	 * Links to the AlmostOut pages. The customer and consent pages belong to Due for refill.
	 */
	private static function tabs() {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen check.
		$tabs = array(
			Menu::SLUG         => __( 'Dashboard', 'almostout' ),
			DuePage::SLUG      => __( 'Due for refill', 'almostout' ),
			SettingsPage::SLUG => __( 'Settings', 'almostout' ),
		);
		echo '<nav class="ao-tabs" aria-label="' . esc_attr__( 'AlmostOut', 'almostout' ) . '">';
		foreach ( $tabs as $slug => $label ) {
			echo '<a href="' . esc_url( admin_url( 'admin.php?page=' . $slug ) ) . '"' . ( $slug === $page ? ' aria-current="page"' : '' ) . '>' . esc_html( $label ) . '</a>';
		}
		echo '</nav>';
	}

	/**
	 * Link to the documentation.
	 *
	 * @param string $classes Link classes.
	 * @return string Escaped HTML.
	 */
	public static function documentation_link( $classes = 'button button-small' ) {
		return '<a class="' . esc_attr( $classes ) . '" href="' . esc_url( ALMOSTOUT_URL . 'readme.txt' ) . '" target="_blank">' . Ui::icon( 'book' ) . esc_html__( 'View documentation', 'almostout' )
			. ' <span class="screen-reader-text">' . esc_html__( '(opens in a new tab)', 'almostout' ) . '</span></a>';
	}
}
