<?php
/**
 * "Send email now" on the Due for refill page.
 *
 * @package AlmostOut
 */

namespace AlmostOut\Admin;

use AlmostOut\Sender;

defined( 'ABSPATH' ) || exit;

/**
 * Sends one customer's reminder or follow-up by hand, through the normal checks.
 */
final class ManualSend {

	const ACTION = 'almostout_send_email';

	/**
	 * Register hooks.
	 */
	public function register() {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle_request' ) );
	}

	/**
	 * Nonce action.
	 *
	 * @param int    $reminder_id Reminder ID.
	 * @param string $kind        reminder|followup.
	 * @return string
	 */
	private static function nonce_action( $reminder_id, $kind ) {
		return self::ACTION . '_' . $kind . '_' . (int) $reminder_id;
	}

	/**
	 * Button for a row, or '' when a manual send is not possible.
	 *
	 * @param object $row  Due list row (reminder joined with contact fields).
	 * @param string $kind reminder|followup.
	 * @return string
	 */
	public static function button( $row, $kind ) {
		if ( null !== Sender::manual_block_reason( $row, $row, $kind ) ) {
			return '';
		}
		$label   = 'followup' === $kind ? __( 'Send follow-up now', 'almostout' ) : __( 'Send email now', 'almostout' );
		$confirm = 'followup' === $kind
			? __( 'Send the follow-up email with a coupon to this customer now?', 'almostout' )
			: __( 'Send the reminder email to this customer now?', 'almostout' );
		return sprintf(
			'<form method="post" action="%1$s" class="almostout-inline-form" onsubmit="return window.confirm(\'%2$s\');"><input type="hidden" name="action" value="%3$s"><input type="hidden" name="reminder" value="%4$d"><input type="hidden" name="kind" value="%5$s">%6$s<button type="submit" class="button button-small %8$s">%9$s%7$s</button></form>',
			esc_url( admin_url( 'admin-post.php' ) ),
			esc_js( $confirm ),
			esc_attr( self::ACTION ),
			(int) $row->id,
			esc_attr( $kind ),
			wp_nonce_field( self::nonce_action( $row->id, $kind ), '_wpnonce', false, false ),
			esc_html( $label ),
			'followup' === $kind ? 'almostout-button-accent' : 'button-primary',
			'followup' === $kind ? '' : Ui::icon( 'mail' )
		);
	}

	/**
	 * Message for a send result.
	 *
	 * @param string $result Result from Sender::send_now().
	 * @param string $kind   reminder|followup.
	 * @return array{0:string,1:string} Type (success|error) and message.
	 */
	public static function message( $result, $kind ) {
		switch ( $result ) {
			case 'sent':
				return array( 'success', 'followup' === $kind ? __( 'Follow-up email sent.', 'almostout' ) : __( 'Reminder email sent.', 'almostout' ) );
			case 'cancelled':
				return array( 'error', __( 'Not sent: the customer has bought these products again, or the order was cancelled or refunded.', 'almostout' ) );
			case 'out_of_stock':
				return array( 'error', __( 'Not sent: the products are out of stock. Try again when they are back.', 'almostout' ) );
			case 'needs_review':
				return array( 'error', __( 'Sending failed. Check that your site can send email. The row is marked "Needs review" so the customer never gets it twice.', 'almostout' ) );
			case 'busy':
				return array( 'error', __( 'This customer is being updated right now. Please try again in a moment.', 'almostout' ) );
			case 'skipped':
				return array( 'error', __( 'Not sent: this customer cannot be emailed.', 'almostout' ) );
			default:
				return array( 'error', __( 'Not sent: this email is already being sent or was sent.', 'almostout' ) );
		}
	}

	/**
	 * Admin-post handler.
	 */
	public function handle_request() {
		$reminder_id = isset( $_POST['reminder'] ) ? absint( $_POST['reminder'] ) : 0;
		$kind        = isset( $_POST['kind'] ) && 'followup' === $_POST['kind'] ? 'followup' : 'reminder';
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'almostout' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::nonce_action( $reminder_id, $kind ) );

		$result = ( new Sender() )->send_now( $reminder_id, $kind );
		if ( is_wp_error( $result ) ) {
			DuePage::flash( 'error', $result->get_error_message() );
		} else {
			list( $type, $message ) = self::message( $result, $kind );
			DuePage::flash( $type, $message );
		}
		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : admin_url( 'admin.php?page=' . DuePage::SLUG ) );
		exit;
	}
}
