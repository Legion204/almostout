<?php
/**
 * Resolve a send that was interrupted ("needs review").
 *
 * @package AlmostOut
 */

namespace AlmostOut\Admin;

use AlmostOut\Repository\Events;
use AlmostOut\Repository\Reminders;
use AlmostOut\Scheduler;

defined( 'ABSPATH' ) || exit;

/**
 * The store owner checks whether the email arrived and records the outcome.
 * Nothing is ever resent from here.
 */
final class Review {

	const ACTION = 'almostout_review';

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
	 * Buttons for a row.
	 *
	 * @param int    $reminder_id Reminder ID.
	 * @param string $kind        reminder|followup.
	 * @return string
	 */
	public static function buttons( $reminder_id, $kind ) {
		$out = '';
		foreach (
			array(
				'sent'     => __( 'It arrived', 'almostout' ),
				'not_sent' => __( 'It did not arrive', 'almostout' ),
			) as $outcome => $label
		) {
			$out .= sprintf(
				'<form method="post" action="%1$s" class="almostout-inline-form"><input type="hidden" name="action" value="%2$s"><input type="hidden" name="reminder" value="%3$d"><input type="hidden" name="kind" value="%4$s"><input type="hidden" name="outcome" value="%5$s">%6$s<button type="submit" class="button button-small%8$s">%7$s</button></form> ',
				esc_url( admin_url( 'admin-post.php' ) ),
				esc_attr( self::ACTION ),
				(int) $reminder_id,
				esc_attr( $kind ),
				esc_attr( $outcome ),
				wp_nonce_field( self::nonce_action( $reminder_id, $kind ), '_wpnonce', false, false ),
				esc_html( $label ),
				'sent' === $outcome ? ' almostout-button-accent' : ''
			);
		}
		return $out;
	}

	/**
	 * Record the outcome.
	 *
	 * @param int    $reminder_id Reminder ID.
	 * @param string $kind        reminder|followup.
	 * @param string $outcome     sent|not_sent.
	 * @return bool
	 */
	public static function resolve( $reminder_id, $kind, $outcome ) {
		$kind      = 'followup' === $kind ? 'followup' : 'reminder';
		$reminders = new Reminders();
		$reminder  = $reminders->find( (int) $reminder_id );
		if ( ! $reminder ) {
			return false;
		}

		if ( 'sent' !== $outcome ) {
			return $reminders->transition( (int) $reminder_id, $kind, Reminders::STATE_NEEDS_REVIEW, Reminders::STATE_CANCELLED );
		}

		$claimed = $reminder->{$kind . '_claimed_at'};
		$at      = $claimed ? $claimed : current_time( 'mysql', true );
		if ( ! $reminders->transition( (int) $reminder_id, $kind, Reminders::STATE_NEEDS_REVIEW, Reminders::STATE_SENT, array( $kind . '_sent_at' => $at ) ) ) {
			return false;
		}
		Events::log(
			'followup' === $kind ? Events::FOLLOWUP_SENT : Events::EMAIL_SENT,
			array(
				'reminder_id' => (int) $reminder_id,
				'contact_id'  => (int) $reminder->contact_id,
			)
		);
		if ( 'reminder' === $kind ) {
			Scheduler::instance()->schedule_followup( (int) $reminder_id );
		}
		return true;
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
		$outcome = isset( $_POST['outcome'] ) && 'sent' === $_POST['outcome'] ? 'sent' : 'not_sent';

		if ( self::resolve( $reminder_id, $kind, $outcome ) ) {
			DuePage::flash( 'success', __( 'Thanks. The review is recorded; nothing was resent.', 'almostout' ) );
		} else {
			DuePage::flash( 'error', __( 'This send no longer needs review.', 'almostout' ) );
		}
		wp_safe_redirect( CustomerPage::return_url( admin_url( 'admin.php?page=' . DuePage::SLUG . '&view=needs_review' ) ) );
		exit;
	}
}
