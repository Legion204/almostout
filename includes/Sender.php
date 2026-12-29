<?php
/**
 * Sends reminder emails after re-checking everything.
 *
 * @package AlmostOut
 */

namespace AlmostOut;

use AlmostOut\Domain\ContactStatus;
use AlmostOut\Frontend\Urls;
use AlmostOut\Repository\Contacts;
use AlmostOut\Repository\Events;
use AlmostOut\Repository\Links;
use AlmostOut\Repository\Reminders;

defined( 'ABSPATH' ) || exit;

/**
 * Reminder sender.
 */
final class Sender {

	/**
	 * Days to keep re-checking when every product is out of stock.
	 */
	const MAX_STOCK_ATTEMPTS = 7;

	/**
	 * Claims older than this many minutes are treated as interrupted.
	 */
	const STALE_CLAIM_MINUTES = 15;

	/**
	 * Reminders repository.
	 *
	 * @var Reminders
	 */
	private $reminders;

	/**
	 * Contacts repository.
	 *
	 * @var Contacts
	 */
	private $contacts;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->reminders = new Reminders();
		$this->contacts  = new Contacts();
	}

	/**
	 * Register hooks.
	 */
	public function register() {
		add_action( Scheduler::HOOK_SEND, array( $this, 'send_reminder' ) );
		add_action( Scheduler::HOOK_FOLLOWUP, array( $this, 'send_followup' ) );
		add_action( Scheduler::HOOK_SWEEP, array( $this, 'sweep' ) );
	}

	/**
	 * Mark interrupted sends (claimed but never finished) as needing review. Never resends.
	 *
	 * @return int[] Reminder IDs marked.
	 */
	public function sweep() {
		$marked = $this->reminders->mark_stale_claims( self::STALE_CLAIM_MINUTES );
		foreach ( $marked as $id ) {
			Events::log( Events::NEEDS_REVIEW, array( 'reminder_id' => $id ) );
		}
		return $marked;
	}

	/**
	 * Action Scheduler callback for the first reminder.
	 *
	 * @param int  $reminder_id Reminder ID.
	 * @param bool $manual      Sent by the store owner from the Due page (not by a scheduled job).
	 * @return string Outcome (for tests and logs): sent|not_claimed|skipped|cancelled|retry|needs_review.
	 */
	public function send_reminder( $reminder_id, $manual = false ) {
		$reminder_id = (int) $reminder_id;
		$manual      = true === $manual;
		$reminder    = $this->reminders->find( $reminder_id );
		if ( ! $reminder ) {
			return 'not_claimed';
		}
		if ( ! $manual && ! Settings::get( 'auto_send' ) ) {
			// Automatic sending was turned off after this job was queued.
			$this->reminders->transition( $reminder_id, 'reminder', Reminders::STATE_SCHEDULED, Reminders::STATE_NONE, array( 'remind_at' => null ) );
			return 'auto_off';
		}

		// Claim under the contact lock, so no item can be added while we decide what to send.
		try {
			$claimed = Lock::with(
				(int) $reminder->contact_id,
				function () use ( $reminder_id ) {
					return $this->reminders->claim( $reminder_id, 'reminder' );
				}
			);
		} catch ( \RuntimeException $e ) {
			if ( $manual ) {
				return 'busy';
			}
			Scheduler::instance()->schedule_action( time() + MINUTE_IN_SECONDS, Scheduler::HOOK_SEND, $reminder_id );
			return 'retry';
		}
		if ( ! $claimed ) {
			return 'not_claimed';
		}

		$reminder = $this->reminders->find( $reminder_id );
		$contact  = $this->contacts->find( (int) $reminder->contact_id );

		if ( ! ContactStatus::can_email( $contact ) ) {
			$this->finish( $reminder_id, Reminders::STATE_SKIPPED );
			return 'skipped';
		}

		$email = $this->email();
		if ( ! $email || ! $email->is_enabled() ) {
			$this->finish( $reminder_id, Reminders::STATE_SKIPPED );
			return 'skipped';
		}

		$check = Checks::run( $reminder_id, $contact );
		if ( empty( $check['open'] ) ) {
			$this->finish( $reminder_id, Reminders::STATE_CANCELLED );
			$this->reminders->close_if_empty( $reminder_id, $check['reason'] );
			Scheduler::instance()->unschedule( $reminder_id, Scheduler::HOOK_FOLLOWUP );
			return 'cancelled';
		}
		if ( empty( $check['sendable'] ) ) {
			if ( $manual ) {
				// Out of stock: nothing sent, and the owner can try again later.
				$this->finish( $reminder_id, Reminders::STATE_NONE );
				return 'out_of_stock';
			}
			if ( (int) $reminder->reminder_attempts < self::MAX_STOCK_ATTEMPTS ) {
				$retry_at = time() + DAY_IN_SECONDS;
				$this->finish( $reminder_id, Reminders::STATE_SCHEDULED );
				$this->reminders->update( $reminder_id, array( 'remind_at' => gmdate( 'Y-m-d H:i:s', $retry_at ) ) );
				Scheduler::instance()->schedule_action( $retry_at, Scheduler::HOOK_SEND, $reminder_id );
				return 'retry';
			}
			$this->finish( $reminder_id, Reminders::STATE_SKIPPED );
			return 'skipped';
		}

		try {
			$data   = $this->build_data( $reminder, $contact, $check['sendable'], Links::CHANNEL_REMINDER );
			$coupon = Coupons::personal_for( $reminder );
			$sent   = $email->trigger( $coupon ? array_merge( $data, self::coupon_data( $coupon ) ) : $data );
		} catch ( \Throwable $e ) {
			$sent = false;
		}

		if ( ! $sent ) {
			$this->finish( $reminder_id, Reminders::STATE_NEEDS_REVIEW );
			Events::log(
				Events::SEND_FAILED,
				array(
					'reminder_id' => $reminder_id,
					'contact_id'  => (int) $contact->id,
				)
			);
			return 'needs_review';
		}

		$this->reminders->transition(
			$reminder_id,
			'reminder',
			Reminders::STATE_CLAIMED,
			Reminders::STATE_SENT,
			array( 'reminder_sent_at' => current_time( 'mysql', true ) )
		);
		Events::log(
			Events::EMAIL_SENT,
			array(
				'reminder_id' => $reminder_id,
				'contact_id'  => (int) $contact->id,
			)
		);
		Scheduler::instance()->schedule_followup( $reminder_id );
		/**
		 * Fires after a reminder email was sent.
		 *
		 * @param int $reminder_id Reminder ID.
		 */
		do_action( 'almostout_reminder_sent', $reminder_id );
		return 'sent';
	}

	/**
	 * Action Scheduler callback for the follow-up with a coupon. Sent at most once per
	 * refill cycle, after repeating every pre-send check.
	 *
	 * @param int  $reminder_id Reminder ID.
	 * @param bool $manual      Sent by the store owner from the Due page.
	 * @return string Outcome: sent|not_claimed|skipped|cancelled|needs_review.
	 */
	public function send_followup( $reminder_id, $manual = false ) {
		$reminder_id = (int) $reminder_id;
		$manual      = true === $manual;
		$reminder    = $this->reminders->find( $reminder_id );
		if ( ! $reminder || Reminders::STATE_SENT !== $reminder->reminder_state ) {
			return 'not_claimed';
		}
		if ( ! $manual && ! Settings::get( 'auto_send' ) ) {
			$this->reminders->transition( $reminder_id, 'followup', Reminders::STATE_SCHEDULED, Reminders::STATE_NONE, array( 'followup_at' => null ) );
			return 'auto_off';
		}
		try {
			$claimed = Lock::with(
				(int) $reminder->contact_id,
				function () use ( $reminder_id ) {
					return $this->reminders->claim( $reminder_id, 'followup' );
				}
			);
		} catch ( \RuntimeException $e ) {
			if ( $manual ) {
				return 'busy';
			}
			Scheduler::instance()->schedule_action( time() + MINUTE_IN_SECONDS, Scheduler::HOOK_FOLLOWUP, $reminder_id );
			return 'not_claimed';
		}
		if ( ! $claimed ) {
			return 'not_claimed';
		}

		$reminder = $this->reminders->find( $reminder_id );
		$contact  = $this->contacts->find( (int) $reminder->contact_id );
		$email    = $this->email( 'AlmostOut_Followup_Email' );

		if ( ! Settings::get( 'followup_enabled' ) || ! ContactStatus::can_email( $contact ) || ! $email || ! $email->is_enabled() ) {
			$this->reminders->transition_from_claimed( $reminder_id, 'followup', Reminders::STATE_SKIPPED );
			return 'skipped';
		}

		$check = Checks::run( $reminder_id, $contact );
		if ( empty( $check['open'] ) ) {
			$this->reminders->transition_from_claimed( $reminder_id, 'followup', Reminders::STATE_CANCELLED );
			$this->reminders->close_if_empty( $reminder_id, $check['reason'] );
			return 'cancelled';
		}
		if ( empty( $check['sendable'] ) ) {
			$this->reminders->transition_from_claimed( $reminder_id, 'followup', $manual ? Reminders::STATE_NONE : Reminders::STATE_SKIPPED );
			return $manual ? 'out_of_stock' : 'skipped';
		}

		$coupon = Coupons::for_reminder( $reminder, $contact );
		if ( ! $coupon ) {
			$this->reminders->transition_from_claimed( $reminder_id, 'followup', Reminders::STATE_NEEDS_REVIEW );
			return 'needs_review';
		}

		$data = array_merge( $this->build_data( $reminder, $contact, $check['sendable'], Links::CHANNEL_FOLLOWUP ), self::coupon_data( $coupon ) );

		try {
			$sent = $email->trigger( $data );
		} catch ( \Throwable $e ) {
			$sent = false;
		}
		if ( ! $sent ) {
			$this->reminders->transition_from_claimed( $reminder_id, 'followup', Reminders::STATE_NEEDS_REVIEW );
			Events::log(
				Events::SEND_FAILED,
				array(
					'reminder_id' => $reminder_id,
					'contact_id'  => (int) $contact->id,
				)
			);
			return 'needs_review';
		}

		$this->reminders->transition_from_claimed( $reminder_id, 'followup', Reminders::STATE_SENT );
		$this->reminders->update( $reminder_id, array( 'followup_sent_at' => current_time( 'mysql', true ) ) );
		Events::log(
			Events::FOLLOWUP_SENT,
			array(
				'reminder_id' => $reminder_id,
				'contact_id'  => (int) $contact->id,
			)
		);
		return 'sent';
	}

	/**
	 * States from which the store owner may send by hand (same for reminder and follow-up).
	 *
	 * @return string[]
	 */
	public static function manual_states() {
		return array( Reminders::STATE_NONE, Reminders::STATE_SCHEDULED, Reminders::STATE_SKIPPED, Reminders::STATE_CANCELLED );
	}

	/**
	 * Why a manual send is not possible right now, or null when it is.
	 *
	 * @param object|null $reminder Reminder row.
	 * @param object|null $contact  Contact row.
	 * @param string      $kind     reminder|followup.
	 * @return string|null
	 */
	public static function manual_block_reason( $reminder, $contact, $kind ) {
		if ( ! $reminder || 'open' !== $reminder->status ) {
			return __( 'This customer is no longer due for a refill.', 'almostout' );
		}
		if ( ! ContactStatus::has_email( $contact ) ) {
			return __( 'This customer has no email address.', 'almostout' );
		}
		if ( ! ContactStatus::may_contact( $contact ) ) {
			return ContactStatus::is_unsubscribed( $contact )
				? __( 'This customer unsubscribed.', 'almostout' )
				: __( 'This customer has not agreed to reminders.', 'almostout' );
		}
		if ( 'followup' === $kind ) {
			if ( ! Settings::get( 'followup_enabled' ) ) {
				return __( 'The follow-up coupon is turned off in Settings.', 'almostout' );
			}
			if ( Reminders::STATE_SENT !== $reminder->reminder_state ) {
				return __( 'Send the reminder first.', 'almostout' );
			}
			$state = $reminder->followup_state;
		} else {
			$state = $reminder->reminder_state;
		}
		if ( ! in_array( $state, self::manual_states(), true ) ) {
			return Reminders::STATE_SENT === $state
				? __( 'This email was already sent.', 'almostout' )
				: __( 'This email is being sent or needs review first.', 'almostout' );
		}
		return null;
	}

	/**
	 * Send a reminder (or follow-up) now, by hand, for one customer.
	 *
	 * Runs the same claim and pre-send checks as an automatic send, so an email is never
	 * sent twice and never to someone who unsubscribed. Works for scanned and overdue
	 * reminders too: the store owner decides.
	 *
	 * @param int    $reminder_id Reminder ID.
	 * @param string $kind        reminder|followup.
	 * @return string|\WP_Error Result (sent, cancelled, skipped, out_of_stock, needs_review, busy, not_claimed).
	 */
	public function send_now( $reminder_id, $kind = 'reminder' ) {
		$kind     = 'followup' === $kind ? 'followup' : 'reminder';
		$reminder = $this->reminders->find( (int) $reminder_id );
		$contact  = $reminder ? $this->contacts->find( (int) $reminder->contact_id ) : null;
		$reason   = self::manual_block_reason( $reminder, $contact, $kind );
		if ( null !== $reason ) {
			return new \WP_Error( 'almostout_cannot_send', $reason );
		}
		$email = $this->email( 'followup' === $kind ? 'AlmostOut_Followup_Email' : 'AlmostOut_Reminder_Email' );
		if ( ! $email || ! $email->is_enabled() ) {
			return new \WP_Error( 'almostout_email_off', __( 'This email is turned off in WooCommerce → Settings → Emails.', 'almostout' ) );
		}

		$hook  = 'followup' === $kind ? Scheduler::HOOK_FOLLOWUP : Scheduler::HOOK_SEND;
		$state = 'followup' === $kind ? $reminder->followup_state : $reminder->reminder_state;
		Scheduler::instance()->unschedule( (int) $reminder->id, $hook );
		if ( Reminders::STATE_SCHEDULED !== $state && ! $this->reminders->transition( (int) $reminder->id, $kind, $state, Reminders::STATE_SCHEDULED ) ) {
			return 'not_claimed';
		}
		return 'followup' === $kind ? $this->send_followup( (int) $reminder->id, true ) : $this->send_reminder( (int) $reminder->id, true );
	}

	/**
	 * Move a claimed reminder to its final (or retry) state.
	 *
	 * @param int    $reminder_id Reminder ID.
	 * @param string $state       New state.
	 */
	private function finish( $reminder_id, $state ) {
		$this->reminders->transition_from_claimed( $reminder_id, 'reminder', $state );
	}

	/**
	 * A registered AlmostOut WC_Email instance.
	 *
	 * @param string $key Email class key.
	 * @return Emails\ReminderEmail|null
	 */
	private function email( $key = 'AlmostOut_Reminder_Email' ) {
		$emails = WC()->mailer()->get_emails();
		return isset( $emails[ $key ] ) ? $emails[ $key ] : null;
	}

	/**
	 * Coupon details passed to the email.
	 *
	 * @param \WC_Coupon $coupon Coupon.
	 * @return array
	 */
	private static function coupon_data( $coupon ) {
		$expires = $coupon->get_date_expires();
		return array(
			'coupon_code'    => strtoupper( $coupon->get_code() ), // As in the admin; WooCommerce accepts either case.
			'coupon_amount'  => Coupons::label( $coupon ),
			'coupon_expires' => $expires ? wp_date( get_option( 'date_format' ), $expires->getTimestamp() ) : '',
		);
	}

	/**
	 * Data passed to the email: items, reorder link, unsubscribe link.
	 *
	 * @param object $reminder Reminder row.
	 * @param object $contact  Contact row.
	 * @param array  $items    Sendable items: [ ['product' => WC_Product, 'quantity' => int], ... ].
	 * @param string $channel  Link channel.
	 * @return array
	 */
	public function build_data( $reminder, $contact, array $items, $channel ) {
		$link  = ( new Links() )->create( (int) $reminder->id, $channel, new \DateTimeImmutable( $reminder->due_at, new \DateTimeZone( 'UTC' ) ) );
		$unsub = ( new Repository\UnsubscribeTokens() )->create( (int) $contact->id );
		return array(
			'recipient'       => $contact->email,
			'first_name'      => $contact->first_name,
			'items'           => $items,
			'due_at'          => $reminder->due_at,
			'reorder_url'     => $link ? Urls::reorder( $link['token'] ) : home_url( '/' ),
			'unsubscribe_url' => $unsub ? Urls::unsubscribe( $unsub ) : '',
			'reminder_id'     => (int) $reminder->id,
			'consented'       => ContactStatus::has_consent( $contact ),
		);
	}
}
