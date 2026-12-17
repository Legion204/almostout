<?php
/**
 * Admin menu.
 *
 * @package AlmostOut
 */

namespace AlmostOut\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the AlmostOut admin pages.
 */
final class Menu {

	const CAPABILITY = 'manage_woocommerce';
	const SLUG       = 'almostout';

	/**
	 * Settings page instance.
	 *
	 * @var SettingsPage
	 */
	private $settings;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->settings = new SettingsPage();
	}

	/**
	 * Register hooks.
	 */
	public function register() {
		add_action( 'admin_menu', array( $this, 'add_pages' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		$this->settings->register();
		( new TestEmail() )->register();
	}

	/**
	 * Add menu pages.
	 */
	public function add_pages() {
		add_menu_page(
			__( 'AlmostOut – Reorder Reminders', 'almostout' ),
			__( 'AlmostOut', 'almostout' ),
			self::CAPABILITY,
			self::SLUG,
			array( $this, 'render_dashboard' ),
			'dashicons-update',
			56
		);
		add_submenu_page( self::SLUG, __( 'Dashboard', 'almostout' ), __( 'Dashboard', 'almostout' ), self::CAPABILITY, self::SLUG, array( $this, 'render_dashboard' ) );
		add_submenu_page( self::SLUG, __( 'Due for refill', 'almostout' ), __( 'Due for refill', 'almostout' ), self::CAPABILITY, self::SLUG . '-due', array( $this, 'render_due' ) );
		add_submenu_page( self::SLUG, __( 'AlmostOut settings', 'almostout' ), __( 'Settings', 'almostout' ), self::CAPABILITY, SettingsPage::SLUG, array( $this->settings, 'render' ) );
	}

	/**
	 * Whether the current screen is one of ours.
	 *
	 * @param string $hook Hook suffix.
	 * @return bool
	 */
	private function is_our_screen( $hook ) {
		return false !== strpos( (string) $hook, self::SLUG );
	}

	/**
	 * Enqueue admin assets on our pages only.
	 *
	 * @param string $hook Hook suffix.
	 */
	public function enqueue( $hook ) {
		if ( ! $this->is_our_screen( $hook ) ) {
			return;
		}
		wp_enqueue_style( 'almostout-admin', ALMOSTOUT_URL . 'assets/admin.css', array(), ALMOSTOUT_VERSION );
		if ( SettingsPage::SLUG === ( isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '' ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen check.
			wp_enqueue_script( 'wc-enhanced-select' );
			wp_enqueue_style( 'woocommerce_admin_styles' );
		}
	}

	/**
	 * Dashboard placeholder (built in stage E).
	 */
	public function render_dashboard() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'almostout' ) );
		}
		echo '<div class="wrap almostout"><h1>' . esc_html__( 'AlmostOut – Reorder Reminders', 'almostout' ) . '</h1>';
		echo '<p>' . esc_html__( 'Reminds your past customers shortly before they run out of what they bought from you, so they reorder from you instead of you paying for retargeting ads.', 'almostout' ) . '</p>';
		echo '</div>';
	}

	/**
	 * Due for refill placeholder (built in stage D).
	 */
	public function render_due() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'almostout' ) );
		}
		echo '<div class="wrap almostout"><h1>' . esc_html__( 'Due for refill', 'almostout' ) . '</h1>';
		echo '<p>' . esc_html__( 'Customers who are almost out of a product they bought from you will appear here.', 'almostout' ) . '</p>';
		echo '</div>';
	}
}
