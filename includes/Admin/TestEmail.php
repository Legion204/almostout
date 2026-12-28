<?php
/**
 * "Send test email" button handler.
 *
 * @package AlmostOut
 */

namespace AlmostOut\Admin;

use AlmostOut\Product\RefillFields;

defined( 'ABSPATH' ) || exit;

/**
 * Sends a sample reminder to an address the owner chooses. Writes no reminders, links or tokens.
 */
final class TestEmail {

	const ACTION     = 'almostout_send_test_email';
	const SENT_OPT   = 'almostout_test_email_sent_at';
	const NOTICE_KEY = 'almostout_test_email';
	const FORM_ID    = 'almostout-test-form';

	/**
	 * Register hooks.
	 */
	public function register() {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
	}

	/**
	 * One-click button that sends the test to the current user and returns to the dashboard.
	 *
	 * @param string $classes Button classes.
	 * @param string $icon    Icon name, or empty.
	 * @return string
	 */
	public static function button( $classes, $icon = '' ) {
		return Ui::post_button(
			self::ACTION,
			__( 'Send test email', 'almostout' ),
			$classes,
			$icon,
			array(
				'recipient' => wp_get_current_user()->user_email,
				'return'    => 'dashboard',
			)
		);
	}

	/**
	 * Print the result of the last test send, if this page load follows one.
	 */
	public static function render_notice() {
		$status = isset( $_GET[ self::NOTICE_KEY ] ) ? sanitize_key( wp_unslash( $_GET[ self::NOTICE_KEY ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only.
		if ( 'sent' === $status ) {
			echo Ui::notice( 'success', __( 'Test email sent. If it does not arrive, check your spam folder and your site\'s email sending setup.', 'almostout' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in notice().
		} elseif ( 'failed' === $status ) {
			echo Ui::notice( 'error', __( 'The test email could not be sent. Check that the "AlmostOut: refill reminder" email is enabled in WooCommerce > Settings > Emails, and that your site can send email.', 'almostout' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in notice().
		} elseif ( 'invalid' === $status ) {
			echo Ui::notice( 'error', __( 'Please enter a valid email address.', 'almostout' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in notice().
		}
	}

	/**
	 * Print the form for the Settings page. Its recipient field and button sit elsewhere on
	 * the page and point here by ID, because HTML forms cannot be nested.
	 */
	public static function render_form() {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="<?php echo esc_attr( self::FORM_ID ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
			<?php wp_nonce_field( self::ACTION, '_wpnonce', false ); ?>
		</form>
		<?php
	}

	/**
	 * Print the recipient field of that form.
	 */
	public static function render_recipient() {
		echo '<input type="email" id="almostout-test-recipient" name="recipient" form="' . esc_attr( self::FORM_ID ) . '" value="' . esc_attr( wp_get_current_user()->user_email ) . '" required>';
	}

	/**
	 * Handle the POST.
	 */
	public function handle() {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'almostout' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION );

		$recipient = isset( $_POST['recipient'] ) ? sanitize_email( wp_unslash( $_POST['recipient'] ) ) : '';
		$status    = is_email( $recipient ) ? ( self::send( $recipient ) ? 'sent' : 'failed' ) : 'invalid';

		$page = isset( $_POST['return'] ) && 'dashboard' === $_POST['return'] ? Menu::SLUG : SettingsPage::SLUG;

		wp_safe_redirect( add_query_arg( self::NOTICE_KEY, $status, admin_url( 'admin.php?page=' . $page ) ) );
		exit;
	}

	/**
	 * Send the test email.
	 *
	 * @param string $recipient Email address.
	 * @return bool
	 */
	public static function send( $recipient ) {
		$emails = WC()->mailer()->get_emails();
		if ( empty( $emails['AlmostOut_Reminder_Email'] ) ) {
			return false;
		}
		$email = $emails['AlmostOut_Reminder_Email'];
		$user  = wp_get_current_user();

		$subject_filter = static function ( $subject ) {
			/* translators: %s: email subject */
			return sprintf( __( '[Test] %s', 'almostout' ), $subject );
		};
		add_filter( 'woocommerce_email_subject_almostout_reminder', $subject_filter );
		$sent = $email->trigger(
			array(
				'recipient'       => $recipient,
				'first_name'      => $user->exists() ? ( $user->first_name ? $user->first_name : $user->display_name ) : '',
				'items'           => self::sample_items(),
				'reorder_url'     => home_url( '/' ),
				'unsubscribe_url' => home_url( '/' ),
			)
		);
		remove_filter( 'woocommerce_email_subject_almostout_reminder', $subject_filter );

		if ( $sent ) {
			update_option( self::SENT_OPT, time(), false );
		}
		return $sent;
	}

	/**
	 * Up to two real products that have refill days, or placeholders.
	 *
	 * @return array
	 */
	private static function sample_items() {
		$ids   = wc_get_products(
			array(
				'limit'        => 2,
				'status'       => 'publish',
				'stock_status' => 'instock',
				'return'       => 'ids',
				'meta_key'     => RefillFields::META_KEY, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Admin-only, limit 2.
				'meta_value'   => '0', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Admin-only, limit 2.
				'meta_compare' => '>',
			)
		);
		$items = array();
		foreach ( $ids as $id ) {
			$product = wc_get_product( $id );
			if ( $product ) {
				$items[] = array(
					'product'  => $product,
					'quantity' => 1,
				);
			}
		}
		if ( ! $items ) {
			$items[] = array(
				'name'     => __( 'Sample product', 'almostout' ),
				'quantity' => 1,
			);
		}
		return $items;
	}
}
