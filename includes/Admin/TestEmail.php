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

	/**
	 * Register hooks.
	 */
	public function register() {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
	}

	/**
	 * Render the form (outside the settings form).
	 */
	public static function render_form() {
		$current = wp_get_current_user();
		$status  = isset( $_GET[ self::NOTICE_KEY ] ) ? sanitize_key( wp_unslash( $_GET[ self::NOTICE_KEY ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only.
		if ( 'sent' === $status ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Test email sent. If it does not arrive, check your spam folder and your site\'s email sending setup.', 'almostout' ) . '</p></div>';
		} elseif ( 'failed' === $status ) {
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html__( 'The test email could not be sent. Check that the "AlmostOut: refill reminder" email is enabled in WooCommerce > Settings > Emails, and that your site can send email.', 'almostout' ) . '</p></div>';
		} elseif ( 'invalid' === $status ) {
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html__( 'Please enter a valid email address.', 'almostout' ) . '</p></div>';
		}
		?>
		<div class="almostout-box" id="almostout-test-email">
		<h2><?php esc_html_e( 'Send a test email', 'almostout' ); ?></h2>
		<p><?php esc_html_e( 'Sends a sample refill reminder so you can see what customers receive. The links in a test email do not work.', 'almostout' ); ?></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>" />
			<?php wp_nonce_field( self::ACTION ); ?>
			<label for="almostout-test-recipient" class="screen-reader-text"><?php esc_html_e( 'Send to', 'almostout' ); ?></label>
			<input type="email" id="almostout-test-recipient" name="recipient" class="regular-text" value="<?php echo esc_attr( $current->user_email ); ?>" required />
			<?php submit_button( __( 'Send test email', 'almostout' ), 'secondary', 'submit', false ); ?>
			<p class="description">
				<?php
				printf(
					/* translators: %s: link to WooCommerce email settings */
					esc_html__( 'Edit the subject, heading and text in %s.', 'almostout' ),
					'<a href="' . esc_url( admin_url( 'admin.php?page=wc-settings&tab=email&section=almostout_reminder_email' ) ) . '">' . esc_html__( 'WooCommerce > Settings > Emails', 'almostout' ) . '</a>'
				);
				?>
			</p>
		</form>
		</div>
		<?php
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

		wp_safe_redirect( add_query_arg( self::NOTICE_KEY, $status, admin_url( 'admin.php?page=' . SettingsPage::SLUG ) ) );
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
