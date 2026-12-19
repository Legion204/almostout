<?php
/**
 * "Due for refill" admin page.
 *
 * @package AlmostOut
 */

namespace AlmostOut\Admin;

use AlmostOut\Scan;

defined( 'ABSPATH' ) || exit;

/**
 * Lists customers due for a refill and hosts the past-order scan and manual consent.
 */
final class DuePage {

	const SLUG        = 'almostout-due';
	const SCAN_ACTION = 'almostout_start_scan';

	/**
	 * Register hooks.
	 */
	public function register() {
		add_action( 'admin_post_' . self::SCAN_ACTION, array( $this, 'handle_scan' ) );
		( new WhatsApp() )->register();
		( new ManualConsent() )->register();
		( new Review() )->register();
		( new ManualSend() )->register();
	}

	/**
	 * Store a one-time notice for the current user.
	 *
	 * @param string $type    success|error.
	 * @param string $message Message.
	 */
	public static function flash( $type, $message ) {
		set_transient(
			'almostout_flash_' . get_current_user_id(),
			array(
				'type'    => 'error' === $type ? 'error' : 'success',
				'message' => (string) $message,
			),
			MINUTE_IN_SECONDS
		);
	}

	/**
	 * Print and clear the one-time notice.
	 */
	private static function print_flash() {
		$key   = 'almostout_flash_' . get_current_user_id();
		$flash = get_transient( $key );
		if ( ! is_array( $flash ) ) {
			return;
		}
		delete_transient( $key );
		printf(
			'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
			esc_attr( $flash['type'] ),
			esc_html( $flash['message'] )
		);
	}

	/**
	 * Render the page.
	 */
	public function render() {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'almostout' ) );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only routing.
		$action  = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : '';
		$contact = isset( $_GET['contact'] ) ? absint( $_GET['contact'] ) : 0;
		$search  = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		$view    = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : '';
		// phpcs:enable

		if ( 'consent' === $action && $contact ) {
			self::print_flash();
			ManualConsent::render( $contact );
			return;
		}

		$table = new DueTable();
		$table->prepare_items();

		echo '<div class="wrap almostout"><h1 class="wp-heading-inline">' . esc_html__( 'Due for refill', 'almostout' ) . '</h1><hr class="wp-header-end">';
		self::print_flash();
		echo '<p class="description">' . esc_html__( 'Customers who are almost out of something they bought from you. Email reminders go out automatically, never to customers who unsubscribed. You can also message customers on WhatsApp yourself, one at a time.', 'almostout' ) . '</p>';
		$this->render_scan_box();

		$table->views();
		?>
		<form method="get" class="almostout-search">
			<input type="hidden" name="page" value="<?php echo esc_attr( self::SLUG ); ?>">
			<?php if ( '' !== $view ) : ?>
				<input type="hidden" name="view" value="<?php echo esc_attr( $view ); ?>">
			<?php endif; ?>
			<p class="search-box">
				<label class="screen-reader-text" for="almostout-search-input"><?php esc_html_e( 'Search customers', 'almostout' ); ?></label>
				<input type="search" id="almostout-search-input" name="s" value="<?php echo esc_attr( $search ); ?>">
				<?php submit_button( __( 'Search customers', 'almostout' ), '', '', false ); ?>
			</p>
		</form>
		<?php
		// Not wrapped in a form: each row's WhatsApp button is its own small form.
		$table->display();
		echo '</div>';
	}

	/**
	 * Past-order scan box.
	 */
	private function render_scan_box() {
		$state = Scan::state();
		echo '<div class="almostout-box">';
		if ( 'running' === $state['status'] ) {
			echo '<p><strong>' . esc_html__( 'Scanning past orders…', 'almostout' ) . '</strong> ';
			/* translators: %s: number of orders */
			echo esc_html( sprintf( _n( '%s order checked so far.', '%s orders checked so far.', $state['orders'], 'almostout' ), number_format_i18n( $state['orders'] ) ) );
			echo ' ' . esc_html__( 'This runs in the background. Reload the page to see progress.', 'almostout' ) . '</p></div>';
			return;
		}
		if ( 'done' === $state['status'] ) {
			echo '<p>' . esc_html(
				sprintf(
					/* translators: 1: date, 2: number of orders, 3: number of products found */
					__( 'Last scan of past orders: %1$s. %2$s orders checked, %3$s products found.', 'almostout' ),
					wp_date( get_option( 'date_format' ), strtotime( $state['finished_at'] . ' UTC' ) ),
					number_format_i18n( $state['orders'] ),
					number_format_i18n( $state['items'] )
				)
			) . '</p>';
		} else {
			echo '<p>' . esc_html(
				sprintf(
					/* translators: %d: number of days */
					__( 'Find customers from the last %d days who are due for a refill. They are listed here only: no emails are sent to them automatically.', 'almostout' ),
					Scan::DAYS
				)
			) . '</p>';
		}
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::SCAN_ACTION ); ?>">
			<?php wp_nonce_field( self::SCAN_ACTION ); ?>
			<?php
			/* translators: %d: number of days */
			submit_button( sprintf( __( 'Scan orders from the last %d days', 'almostout' ), Scan::DAYS ), 'secondary', 'submit', false );
			?>
		</form>
		</div>
		<?php
	}

	/**
	 * Start the scan.
	 */
	public function handle_scan() {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'almostout' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::SCAN_ACTION );
		if ( Scan::start() ) {
			self::flash( 'success', __( 'The scan has started and runs in the background.', 'almostout' ) );
		} else {
			self::flash( 'error', __( 'A scan is already running.', 'almostout' ) );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG ) );
		exit;
	}
}
