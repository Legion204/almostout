<?php
/**
 * "Schedule again": put back missing background jobs of planned emails.
 *
 * @package AlmostOut
 */

namespace AlmostOut\Admin;

use AlmostOut\Scheduler;

defined( 'ABSPATH' ) || exit;

/**
 * Button on the dashboard, shown when planned emails have no job to send them.
 */
final class JobRecovery {

	const ACTION = 'almostout_recover_jobs';

	/**
	 * Register hooks.
	 */
	public function register() {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle_request' ) );
	}

	/**
	 * The button.
	 *
	 * @return string Escaped HTML.
	 */
	public static function button() {
		return Ui::post_button( self::ACTION, __( 'Schedule again', 'almostout' ), 'button button-small almostout-button-accent' );
	}

	/**
	 * Message for a result.
	 *
	 * @param array{restored:int,waiting:int,failed:int} $result Result of Scheduler::recover_jobs().
	 * @return array{0:string,1:string} Type (success|error) and message.
	 */
	public static function message( array $result ) {
		$parts = array();
		if ( $result['restored'] ) {
			/* translators: %s: number of emails */
			$parts[] = sprintf( _n( '%s email is scheduled again.', '%s emails are scheduled again.', $result['restored'], 'almostout' ), number_format_i18n( $result['restored'] ) );
		}
		if ( $result['waiting'] ) {
			/* translators: %s: number of emails */
			$parts[] = sprintf( _n( '%s email is too late or can no longer be sent automatically, so it was not scheduled. You can check the customer on the Due for refill page.', '%s emails are too late or can no longer be sent automatically, so they were not scheduled. You can check the customers on the Due for refill page.', $result['waiting'], 'almostout' ), number_format_i18n( $result['waiting'] ) );
		}
		if ( $result['failed'] ) {
			/* translators: %s: number of emails */
			$parts[] = sprintf( _n( '%s email could not be scheduled. Please try again in a few minutes.', '%s emails could not be scheduled. Please try again in a few minutes.', $result['failed'], 'almostout' ), number_format_i18n( $result['failed'] ) );
		}
		return array(
			$result['failed'] ? 'error' : 'success',
			$parts ? implode( ' ', $parts ) : __( 'Every planned email already has its background job.', 'almostout' ),
		);
	}

	/**
	 * Admin-post handler.
	 */
	public function handle_request() {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'almostout' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION );
		if ( Scheduler::is_ready() ) {
			list( $type, $message ) = self::message( Scheduler::instance()->recover_jobs() );
			DuePage::flash( $type, $message );
		} else {
			DuePage::flash( 'error', __( 'Action Scheduler, which sends the emails in the background, is not available right now. AlmostOut schedules the emails again as soon as it is.', 'almostout' ) );
			update_option( \AlmostOut\Install::RESTORE_JOBS_OPTION, 1, false );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=' . Menu::SLUG ) );
		exit;
	}
}
