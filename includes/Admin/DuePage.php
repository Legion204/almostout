<?php
/**
 * "Due for refill" admin page.
 *
 * @package AlmostOut
 */

namespace AlmostOut\Admin;

use AlmostOut\Scan;
use AlmostOut\Settings;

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
		( new CustomerCoupon() )->register();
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
	public static function print_flash() {
		$key   = 'almostout_flash_' . get_current_user_id();
		$flash = get_transient( $key );
		if ( ! is_array( $flash ) ) {
			return;
		}
		delete_transient( $key );
		echo Ui::notice( $flash['type'], $flash['message'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in notice().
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
		// phpcs:enable

		if ( 'consent' === $action && $contact ) {
			self::print_flash();
			ManualConsent::render( $contact );
			return;
		}

		if ( CustomerPage::ACTION === $action ) {
			CustomerPage::render( $contact );
			return;
		}

		$table = new DueTable();
		$table->prepare_items();

		Header::open(
			__( 'Due for refill', 'almostout' ),
			__( 'Customers who are almost out, including those without an email or consent', 'almostout' ),
			self::scan_button( self::scan_label(), 'button button-small', 'sync' ),
			self::email_status()
		);
		self::print_flash();
		$scan = Scan::state();
		if ( 'running' === $scan['status'] ) {
			echo Ui::notice( 'info', self::scan_text( $scan ), false ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in notice().
		}

		// Not wrapped in a form: each row's buttons are their own small forms.
		$table->display();
		?>
		<div class="ao-list-foot">
			<?php if ( 'done' === $scan['status'] ) : ?>
				<p class="almostout-muted"><?php echo esc_html( self::scan_text( $scan ) ); ?></p>
			<?php endif; ?>
			<?php $table->render_pages(); ?>
		</div>
		<?php self::render_guide(); ?>
		<div class="almostout-tip">
			<?php echo Ui::icon( 'info' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in icon(). ?>
			<p><?php esc_html_e( 'Emails you send here go through the same checks as automatic ones (in stock, valid order, not reordered, not unsubscribed) and are never sent twice. WhatsApp opens with your message filled in; AlmostOut does not send it for you.', 'almostout' ); ?></p>
		</div>
		<?php
		Header::close();
	}

	/**
	 * Whether automatic emails are on, linked to where that is changed.
	 *
	 * @return string
	 */
	private static function email_status() {
		if ( ! Checklist::reminder_email_enabled() ) {
			$url  = admin_url( 'admin.php?page=wc-settings&tab=email&section=almostout_reminder_email' );
			$text = __( 'Reminder email: Off', 'almostout' );
		} elseif ( ! Settings::get( 'auto_send' ) ) {
			$url  = admin_url( 'admin.php?page=' . SettingsPage::SLUG );
			$text = __( 'Automatic emails: Off', 'almostout' );
		} else {
			return Ui::badge( __( 'Automatic emails: On', 'almostout' ), 'success' );
		}
		return '<a href="' . esc_url( $url ) . '">' . Ui::badge( $text, 'warning' ) . '</a>';
	}

	/**
	 * Button that starts the past-order scan, or shows that one is running.
	 *
	 * @param string $label   Button label.
	 * @param string $classes Button classes.
	 * @param string $icon    Icon name, or empty.
	 * @return string
	 */
	public static function scan_button( $label, $classes = 'button', $icon = '' ) {
		$running = Scan::is_running();
		return Ui::post_button( self::SCAN_ACTION, $running ? __( 'Scanning past orders…', 'almostout' ) : $label, $classes, $icon, array(), $running );
	}

	/**
	 * Label of the scan button.
	 *
	 * @return string
	 */
	public static function scan_label() {
		/* translators: %d: number of days */
		return sprintf( __( 'Scan past orders (%d days)', 'almostout' ), Scan::DAYS );
	}

	/**
	 * Progress of a running past-order scan, or the result of the last one.
	 *
	 * @param array $state Scan state with status "running" or "done".
	 * @return string
	 */
	private static function scan_text( array $state ) {
		if ( 'running' === $state['status'] ) {
			return sprintf(
				/* translators: %s: number of orders */
				_n( 'Scanning past orders: %s order checked so far.', 'Scanning past orders: %s orders checked so far.', $state['orders'], 'almostout' ),
				number_format_i18n( $state['orders'] )
			) . ' ' . __( 'This runs in the background. Reload the page to see progress.', 'almostout' );
		}
		return sprintf(
			/* translators: 1: date, 2: number of orders, 3: number of products found */
			__( 'Last scan of past orders: %1$s. %2$s orders checked, %3$s products found.', 'almostout' ),
			Ui::date( $state['finished_at'] ),
			number_format_i18n( $state['orders'] ),
			number_format_i18n( $state['items'] )
		);
	}

	/**
	 * What each status in the list means.
	 */
	private static function render_guide() {
		$guide = array(
			array( Ui::badge( __( 'Ready to email', 'almostout' ), 'info', 'mail' ), __( 'Due and waiting for you to send. The row says why it was not emailed automatically.', 'almostout' ) ),
			array( Ui::badge( __( 'Reminder scheduled', 'almostout' ), 'info' ), __( 'The email goes out automatically on the date shown.', 'almostout' ) ),
			array( Ui::badge( __( 'Sent', 'almostout' ), 'success' ), __( 'The reminder email was sent.', 'almostout' ) ),
			array( Ui::badge( __( 'Follow-up due', 'almostout' ), 'warning', 'tag' ), __( 'The reminder was sent, and the customer has not reordered.', 'almostout' ) ),
			array( Ui::badge( __( 'Needs review', 'almostout' ), 'warning' ), __( 'Sending was interrupted. Say whether the email arrived.', 'almostout' ) ),
			array( Ui::badge( __( 'No consent', 'almostout' ), 'warning', 'info' ), __( 'The customer has not agreed to reminders.', 'almostout' ) ),
			array( Ui::badge( __( 'No email', 'almostout' ), 'neutral' ), __( 'There is no email address for this customer.', 'almostout' ) ),
			array( Ui::badge( __( 'Not sent', 'almostout' ), 'neutral' ), __( 'The email was skipped or did not arrive. The row says more.', 'almostout' ) ),
			array( Ui::badge( __( 'Unsubscribed', 'almostout' ), 'error' ), __( 'The customer asked not to get reminders and must not be contacted.', 'almostout' ) ),
		);
		?>
		<details class="almostout-box ao-guide">
			<summary><?php esc_html_e( 'What the statuses mean', 'almostout' ); ?></summary>
			<dl>
				<?php foreach ( $guide as $entry ) : ?>
					<div>
						<dt><?php echo $entry[0]; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in badge(). ?></dt>
						<dd><?php echo esc_html( $entry[1] ); ?></dd>
					</div>
				<?php endforeach; ?>
			</dl>
		</details>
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
			self::flash( 'success', __( 'The scan has started and runs in the background. Customers it finds are listed here and never emailed automatically.', 'almostout' ) );
		} else {
			self::flash( 'error', __( 'A scan is already running.', 'almostout' ) );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG ) );
		exit;
	}
}
