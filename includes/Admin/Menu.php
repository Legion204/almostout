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
	 * Due for refill page instance.
	 *
	 * @var DuePage
	 */
	private $due;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->settings = new SettingsPage();
		$this->due      = new DuePage();
	}

	/**
	 * Register hooks.
	 */
	public function register() {
		add_action( 'admin_menu', array( $this, 'add_pages' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		$this->settings->register();
		$this->due->register();
		( new Checklist() )->register();
		( new TestEmail() )->register();
		( new JobRecovery() )->register();
	}

	/**
	 * Add menu pages.
	 */
	public function add_pages() {
		// One object for both entries: with two, WordPress would print the page twice.
		$dashboard = new Dashboard();
		add_menu_page(
			__( 'AlmostOut – Reorder Reminders', 'almostout' ),
			__( 'AlmostOut', 'almostout' ),
			self::CAPABILITY,
			self::SLUG,
			array( $dashboard, 'render' ),
			self::icon(),
			56
		);
		add_submenu_page( self::SLUG, __( 'Dashboard', 'almostout' ), __( 'Dashboard', 'almostout' ), self::CAPABILITY, self::SLUG, array( $dashboard, 'render' ) );
		add_submenu_page( self::SLUG, __( 'Due for refill', 'almostout' ), __( 'Due for refill', 'almostout' ), self::CAPABILITY, DuePage::SLUG, array( $this->due, 'render' ) );
		add_submenu_page( self::SLUG, __( 'AlmostOut settings', 'almostout' ), __( 'Settings', 'almostout' ), self::CAPABILITY, SettingsPage::SLUG, array( $this->settings, 'render' ) );
	}

	/**
	 * Menu icon as a data URI, the form in which WordPress recolours it to match the other menu icons.
	 *
	 * @return string
	 */
	private static function icon() {
		$svg = (string) file_get_contents( ALMOSTOUT_DIR . 'assets/images/almostout-menu.svg' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A file of this plugin.
		return 'data:image/svg+xml;base64,' . base64_encode( $svg ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- The format add_menu_page() asks for.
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
	 * Enqueue admin assets on our pages, and what the refill days need on the product screen and in the product list.
	 *
	 * @param string $hook Hook suffix.
	 */
	public function enqueue( $hook ) {
		$screen = get_current_screen();
		if ( $screen && 'edit-product' === $screen->id ) {
			wp_enqueue_script( 'almostout-products', ALMOSTOUT_URL . 'assets/products.js', array( 'inline-edit-post' ), ALMOSTOUT_VERSION . '.' . filemtime( ALMOSTOUT_DIR . 'assets/products.js' ), true );
			wp_enqueue_style( 'almostout-admin', ALMOSTOUT_URL . 'assets/admin.css', array(), ALMOSTOUT_VERSION . '.' . filemtime( ALMOSTOUT_DIR . 'assets/admin.css' ) );
			return;
		}
		$is_product = $screen && 'post' === $screen->base && 'product' === $screen->post_type;
		if ( ! $is_product && ! $this->is_our_screen( $hook ) ) {
			return;
		}
		wp_enqueue_style( 'almostout-admin', ALMOSTOUT_URL . 'assets/admin.css', array(), ALMOSTOUT_VERSION . '.' . filemtime( ALMOSTOUT_DIR . 'assets/admin.css' ) );
		if ( ! $is_product ) {
			wp_dequeue_style( 'wp-view-transitions-admin' ); // WordPress 7+ fades between admin pages: with our tabs, the texts of both pages show through each other.
			add_action( 'admin_head', array( Header::class, 'wait_for_page' ) );
		}
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen check.
		if ( DuePage::SLUG === $page ) {
			wp_enqueue_script( 'almostout-due', ALMOSTOUT_URL . 'assets/due.js', array(), ALMOSTOUT_VERSION . '.' . filemtime( ALMOSTOUT_DIR . 'assets/due.js' ), true );
			if ( isset( $_GET['action'] ) && CustomerPage::ACTION === $_GET['action'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen check.
				wp_enqueue_script( 'almostout-customer', ALMOSTOUT_URL . 'assets/customer.js', array( 'clipboard', 'wp-a11y' ), ALMOSTOUT_VERSION . '.' . filemtime( ALMOSTOUT_DIR . 'assets/customer.js' ), true );
			}
		}
		if ( SettingsPage::SLUG === $page ) {
			wp_enqueue_script( 'almostout-settings', ALMOSTOUT_URL . 'assets/settings.js', array(), ALMOSTOUT_VERSION . '.' . filemtime( ALMOSTOUT_DIR . 'assets/settings.js' ), true );
			wp_enqueue_script( 'wc-enhanced-select' );
			wp_enqueue_style( 'woocommerce_admin_styles' );
		}
	}
}
