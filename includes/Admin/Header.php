<?php
/**
 * Shared page header: title and tabs.
 *
 * @package AlmostOut
 */

namespace AlmostOut\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Prints the title and the tabs that link the AlmostOut pages.
 */
final class Header {

	/**
	 * Tabs, by page slug.
	 *
	 * @return array<string,string>
	 */
	private static function tabs() {
		return array(
			Menu::SLUG         => __( 'Dashboard', 'almostout' ),
			DuePage::SLUG      => __( 'Due for refill', 'almostout' ),
			SettingsPage::SLUG => __( 'Settings', 'almostout' ),
		);
	}

	/**
	 * Print the header. WordPress moves admin notices below the hr.
	 *
	 * @param string $current Slug of the current tab.
	 * @param string $title   Page title.
	 */
	public static function render( $current, $title ) {
		echo '<h1 class="wp-heading-inline">' . esc_html( $title ) . '</h1>';
		echo '<nav class="nav-tab-wrapper almostout-tabs" aria-label="' . esc_attr__( 'AlmostOut pages', 'almostout' ) . '">';
		foreach ( self::tabs() as $slug => $label ) {
			$active = $slug === $current;
			printf(
				'<a href="%1$s" class="nav-tab%2$s"%3$s>%4$s</a>',
				esc_url( admin_url( 'admin.php?page=' . $slug ) ),
				$active ? ' nav-tab-active' : '',
				$active ? ' aria-current="page"' : '',
				esc_html( $label )
			);
		}
		echo '</nav><hr class="wp-header-end">';
	}
}
