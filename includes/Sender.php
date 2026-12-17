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
	 * @param int $reminder_id Reminder ID.
	 * @return string Outcome (for tests and logs): sent|not_claimed|skipped|cancelled|retry|needs_review.
	 */
	public function send_reminder( $reminder_id ) {
		$reminder_id = (int) $reminder_id;
		$reminder    = $this->reminders->find( $reminder_id );
		if ( ! $reminder ) {
			return 'not_claimed';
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
			if ( (int) $reminder->reminder_attempts < self::MAX_STOCK_ATTEMPTS ) {
				$this->finish( $reminder_id, Reminders::STATE_SCHEDULED );
				Scheduler::instance()->schedule_action( time() + DAY_IN_SECONDS, Scheduler::HOOK_SEND, $reminder_id );
				return 'retry';
			}
			$this->finish( $reminder_id, Reminders::STATE_SKIPPED );
			return 'skipped';
		}

		try {
			$sent = $email->trigger( $this->build_data( $reminder, $contact, $check['sendable'], Links::CHANNEL_REMINDER ) );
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
		/**
		 * Fires after a reminder email was sent.
		 *
		 * @param int $reminder_id Reminder ID.
		 */
		do_action( 'almostout_reminder_sent', $reminder_id );
		return 'sent';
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
	 * The reminder WC_Email instance.
	 *
	 * @return Emails\ReminderEmail|null
	 */
	private function email() {
		$emails = WC()->mailer()->get_emails();
		return isset( $emails['AlmostOut_Reminder_Email'] ) ? $emails['AlmostOut_Reminder_Email'] : null;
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
		);
	}
}
