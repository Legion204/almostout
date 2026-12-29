<?php
/**
 * Record consent manually for one customer (for example, the customer agreed by phone or in the shop).
 *
 * @package AlmostOut
 */

namespace AlmostOut\Admin;

use AlmostOut\Domain\ContactStatus;
use AlmostOut\Repository\Contacts;
use AlmostOut\Scheduler;

defined( 'ABSPATH' ) || exit;

/**
 * One customer at a time, with the date and a note on how consent was given.
 * Recording consent never emails items that are already overdue.
 */
final class ManualConsent {

	const ACTION = 'almostout_manual_consent';

	/**
	 * Register hooks.
	 */
	public function register() {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle_request' ) );
	}

	/**
	 * URL of the form for a contact.
	 *
	 * @param int  $contact_id    Contact ID.
	 * @param bool $from_customer Whether to return to the customer's page afterwards.
	 * @return string
	 */
	public static function form_url( $contact_id, $from_customer = false ) {
		$args = array(
			'page'    => DuePage::SLUG,
			'action'  => 'consent',
			'contact' => (int) $contact_id,
		);
		if ( $from_customer ) {
			$args['from'] = CustomerPage::ACTION;
		}
		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	/**
	 * Validate and record consent.
	 *
	 * @param int    $contact_id Contact ID.
	 * @param string $date       Date the customer agreed, Y-m-d in the store timezone.
	 * @param string $note       How consent was given.
	 * @param bool   $confirmed  The owner confirmed the customer agreed.
	 * @param int    $user_id    Admin user recording it.
	 * @return true|\WP_Error
	 */
	public static function record( $contact_id, $date, $note, $confirmed, $user_id = 0 ) {
		$contacts = new Contacts();
		$contact  = $contacts->find( (int) $contact_id );
		if ( ! $contact ) {
			return new \WP_Error( 'almostout_contact', __( 'Customer not found.', 'almostout' ) );
		}
		if ( ! $confirmed ) {
			return new \WP_Error( 'almostout_confirm', __( 'Please confirm that the customer agreed to receive reminders.', 'almostout' ) );
		}
		$note = trim( sanitize_textarea_field( (string) $note ) );
		if ( '' === $note ) {
			return new \WP_Error( 'almostout_note', __( 'Please describe how the customer agreed, for example "Agreed by phone".', 'almostout' ) );
		}

		$tz  = wp_timezone();
		$day = \DateTimeImmutable::createFromFormat( '!Y-m-d', (string) $date, $tz );
		if ( ! $day || $day->format( 'Y-m-d' ) !== $date ) {
			return new \WP_Error( 'almostout_date', __( 'Please enter a valid date.', 'almostout' ) );
		}
		$now   = new \DateTimeImmutable( 'now', $tz );
		$today = $now->format( 'Y-m-d' );
		if ( $date > $today ) {
			return new \WP_Error( 'almostout_date', __( 'The date cannot be in the future.', 'almostout' ) );
		}
		// Today: the current time. An earlier day: the start of that day in the store timezone.
		$at  = $date === $today ? $now : $day;
		$utc = $at->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );

		if ( ! empty( $contact->unsubscribed_at ) && strtotime( $utc . ' UTC' ) <= strtotime( $contact->unsubscribed_at . ' UTC' ) ) {
			return new \WP_Error(
				'almostout_unsubscribed',
				sprintf(
					/* translators: %s: date the customer unsubscribed */
					__( 'This customer unsubscribed on %s. Consent can only be recorded if they agreed again after that.', 'almostout' ),
					wp_date( get_option( 'date_format' ), strtotime( $contact->unsubscribed_at . ' UTC' ) )
				)
			);
		}

		$user = $user_id ? get_userdata( (int) $user_id ) : null;
		$text = $user
			/* translators: %s: admin user name */
			? sprintf( __( 'Recorded manually by %s', 'almostout' ), $user->user_login )
			: __( 'Recorded manually', 'almostout' );

		if ( ! $contacts->record_consent( (int) $contact->id, 'manual', $text, $utc, substr( $note, 0, 500 ) ) ) {
			return new \WP_Error( 'almostout_save', __( 'Could not save. Please try again.', 'almostout' ) );
		}
		// Only reminders that are not yet due get scheduled; scanned and overdue ones never email.
		Scheduler::instance()->schedule_contact( (int) $contact->id );
		return true;
	}

	/**
	 * Render the form.
	 *
	 * @param int $contact_id Contact ID.
	 */
	public static function render( $contact_id ) {
		$contact       = ( new Contacts() )->find( (int) $contact_id );
		$from_customer = $contact && isset( $_GET['from'] ) && CustomerPage::ACTION === $_GET['from']; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only routing.
		$back          = $from_customer ? CustomerPage::url( (int) $contact->id ) : admin_url( 'admin.php?page=' . DuePage::SLUG );
		$back_label    = $from_customer ? __( 'Back to customer', 'almostout' ) : __( 'Back to Due for refill', 'almostout' );
		$refused       = self::take_refused( (int) $contact_id );
		Header::open( __( 'Record consent', 'almostout' ), null, null, '', '', '<a href="' . esc_url( $back ) . '">' . Ui::icon( 'left' ) . esc_html( $back_label ) . '</a>' );
		DuePage::print_flash();
		if ( ! $contact ) {
			echo Ui::notice( 'error', __( 'Customer not found.', 'almostout' ), false ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in notice().
			Header::close();
			return;
		}
		$name  = trim( $contact->first_name . ' ' . $contact->last_name );
		$today = wp_date( 'Y-m-d' );
		$rows  = array(
			__( 'Email', 'almostout' )          => ContactStatus::has_email( $contact ) ? $contact->email : __( 'No email', 'almostout' ),
			__( 'Phone', 'almostout' )          => $contact->phone ? $contact->phone : '—',
			__( 'Current status', 'almostout' ) => DueTable::consent_text( $contact ),
		);
		?>
		<div class="almostout-columns">
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="almostout-box ao-consent">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
				<input type="hidden" name="contact" value="<?php echo (int) $contact->id; ?>">
				<?php if ( $from_customer ) : ?>
					<input type="hidden" name="from" value="<?php echo esc_attr( CustomerPage::ACTION ); ?>">
				<?php endif; ?>
				<?php wp_nonce_field( self::ACTION . '_' . (int) $contact->id ); ?>
				<div class="almostout-field">
					<label for="almostout-consent-date"><?php esc_html_e( 'Date the customer agreed', 'almostout' ); ?></label>
					<input type="date" id="almostout-consent-date" name="consent_date" required max="<?php echo esc_attr( $today ); ?>" value="<?php echo esc_attr( $refused ? $refused['date'] : $today ); ?>"<?php self::invalid( $refused, 'date' ); ?>>
					<?php self::field_error( $refused, 'date' ); ?>
				</div>
				<div class="almostout-field">
					<label for="almostout-consent-note"><?php esc_html_e( 'How they agreed', 'almostout' ); ?></label>
					<textarea id="almostout-consent-note" name="consent_note" rows="3" maxlength="500" required placeholder="<?php esc_attr_e( 'For example: Agreed by phone when I called about their order.', 'almostout' ); ?>"<?php self::invalid( $refused, 'note' ); ?>><?php echo esc_textarea( $refused ? $refused['note'] : '' ); ?></textarea>
					<?php self::field_error( $refused, 'note' ); ?>
				</div>
				<div>
					<label class="ao-option"><input type="checkbox" name="consent_confirm" value="1" required<?php self::invalid( $refused, 'confirm' ); ?>> <span><?php esc_html_e( 'This customer agreed to receive refill reminders.', 'almostout' ); ?></span></label>
					<?php self::field_error( $refused, 'confirm' ); ?>
				</div>
				<div class="almostout-consent-buttons">
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Record consent', 'almostout' ); ?></button>
					<a class="button" href="<?php echo esc_url( $back ); ?>"><?php esc_html_e( 'Cancel', 'almostout' ); ?></a>
				</div>
			</form>
			<div>
				<section class="almostout-box">
					<h2><?php echo esc_html( '' !== $name ? $name : __( '(no name)', 'almostout' ) ); ?></h2>
					<dl class="almostout-details">
						<?php foreach ( $rows as $label => $value ) : ?>
							<div><dt><?php echo esc_html( $label ); ?></dt><dd><?php echo esc_html( $value ); ?></dd></div>
						<?php endforeach; ?>
					</dl>
				</section>
				<div class="almostout-tip"><?php echo Ui::icon( 'info' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in icon(). ?><p><?php esc_html_e( 'Only record consent if this customer told you they want refill reminders, for example by phone, in person or in a message. Reminders that are already due are never emailed because of this; future reminders will be.', 'almostout' ); ?></p></div>
			</div>
		</div>
		<?php
		Header::close();
	}

	/**
	 * Keep a refused form for a minute, so the page can show it again with the field marked.
	 *
	 * @param int       $contact_id Contact ID.
	 * @param \WP_Error $error      Error from record().
	 * @param string    $date       Date entered.
	 * @param string    $note       Note entered.
	 */
	private static function keep_refused( $contact_id, \WP_Error $error, $date, $note ) {
		$fields = array(
			'almostout_date'         => 'date',
			'almostout_unsubscribed' => 'date',
			'almostout_note'         => 'note',
			'almostout_confirm'      => 'confirm',
		);
		$code   = $error->get_error_code();
		$field  = isset( $fields[ $code ] ) ? $fields[ $code ] : '';
		set_transient(
			'almostout_consent_' . get_current_user_id(),
			array(
				'contact' => (int) $contact_id,
				'field'   => $field,
				'message' => $error->get_error_message(),
				'date'    => $date,
				'note'    => $note,
			),
			MINUTE_IN_SECONDS
		);
		DuePage::flash( 'error', '' !== $field ? __( 'Consent was not recorded. Correct the marked field and try again.', 'almostout' ) : $error->get_error_message() );
	}

	/**
	 * Read and forget the refused form of this customer.
	 *
	 * @param int $contact_id Contact ID.
	 * @return array|null
	 */
	private static function take_refused( $contact_id ) {
		$key     = 'almostout_consent_' . get_current_user_id();
		$refused = get_transient( $key );
		if ( ! is_array( $refused ) ) {
			return null;
		}
		delete_transient( $key );
		return $contact_id === $refused['contact'] ? $refused : null;
	}

	/**
	 * Print the attributes that mark a refused field and put the cursor in it.
	 *
	 * @param array|null $refused Refused form.
	 * @param string     $field   Field: date, note or confirm.
	 */
	private static function invalid( $refused, $field ) {
		if ( $refused && $field === $refused['field'] ) {
			echo ' aria-invalid="true" aria-describedby="almostout-consent-error" autofocus';
		}
	}

	/**
	 * Print why a field was refused.
	 *
	 * @param array|null $refused Refused form.
	 * @param string     $field   Field: date, note or confirm.
	 */
	private static function field_error( $refused, $field ) {
		if ( $refused && $field === $refused['field'] ) {
			echo '<p class="ao-field-error" id="almostout-consent-error">' . Ui::icon( 'alert' ) . '<span>' . esc_html( $refused['message'] ) . '</span></p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in icon().
		}
	}

	/**
	 * Short form shown inside the Due for refill table.
	 *
	 * @param object $row Due list row (reminder joined with contact fields).
	 * @return string
	 */
	public static function inline_form( $row ) {
		$id      = (int) $row->id;
		$contact = (int) $row->contact_id;
		$name    = trim( $row->first_name . ' ' . $row->last_name );
		$today   = wp_date( 'Y-m-d' );
		ob_start();
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="almostout-consent-form">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
			<input type="hidden" name="contact" value="<?php echo (int) $contact; ?>">
			<?php wp_nonce_field( self::ACTION . '_' . $contact, '_wpnonce', false ); ?>
			<h3>
				<?php
				/* translators: %s: customer name */
				echo esc_html( sprintf( __( 'Record consent for %s', 'almostout' ), '' !== $name ? $name : __( 'this customer', 'almostout' ) ) );
				?>
			</h3>
			<div class="almostout-field">
				<label for="almostout-consent-note-<?php echo (int) $id; ?>">
					<?php
					/* translators: %s: customer name */
					echo esc_html( sprintf( __( 'How %s agreed', 'almostout' ), '' !== $name ? $name : __( 'this customer', 'almostout' ) ) );
					?>
				</label>
				<select id="almostout-consent-note-<?php echo (int) $id; ?>" name="consent_note">
					<option><?php esc_html_e( 'Asked over WhatsApp', 'almostout' ); ?></option>
					<option><?php esc_html_e( 'Confirmed by phone', 'almostout' ); ?></option>
					<option><?php esc_html_e( 'In-store request', 'almostout' ); ?></option>
				</select>
			</div>
			<div class="almostout-field">
				<label for="almostout-consent-date-<?php echo (int) $id; ?>"><?php esc_html_e( 'Date agreed', 'almostout' ); ?></label>
				<input type="date" id="almostout-consent-date-<?php echo (int) $id; ?>" name="consent_date" required max="<?php echo esc_attr( $today ); ?>" value="<?php echo esc_attr( $today ); ?>">
			</div>
			<label class="almostout-consent-confirm"><input type="checkbox" name="consent_confirm" value="1" required> <?php esc_html_e( 'This customer agreed to receive refill reminders.', 'almostout' ); ?></label>
			<div class="almostout-consent-buttons">
				<button type="submit" class="button button-small button-primary"><?php esc_html_e( 'Save consent', 'almostout' ); ?></button>
				<button type="button" class="button button-small" data-almostout-close><?php esc_html_e( 'Cancel', 'almostout' ); ?></button>
				<a href="<?php echo esc_url( self::form_url( $contact ) ); ?>"><?php esc_html_e( 'Write your own note', 'almostout' ); ?></a>
			</div>
		</form>
		<?php
		return ob_get_clean();
	}

	/**
	 * Admin-post handler.
	 */
	public function handle_request() {
		$contact_id = isset( $_POST['contact'] ) ? absint( $_POST['contact'] ) : 0;
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'almostout' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION . '_' . $contact_id );
		$from_customer = isset( $_POST['from'] ) && CustomerPage::ACTION === $_POST['from'];

		$date   = isset( $_POST['consent_date'] ) ? sanitize_text_field( wp_unslash( $_POST['consent_date'] ) ) : '';
		$note   = isset( $_POST['consent_note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['consent_note'] ) ) : '';
		$result = self::record( $contact_id, $date, $note, ! empty( $_POST['consent_confirm'] ), get_current_user_id() );

		if ( is_wp_error( $result ) ) {
			self::keep_refused( $contact_id, $result, $date, $note );
			wp_safe_redirect( self::form_url( $contact_id, $from_customer ) );
			exit;
		}
		DuePage::flash( 'success', __( 'Consent recorded.', 'almostout' ) );
		wp_safe_redirect( $from_customer ? CustomerPage::url( $contact_id ) : CustomerPage::return_url( admin_url( 'admin.php?page=' . DuePage::SLUG ) ) );
		exit;
	}
}
