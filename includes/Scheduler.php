<?php
/**
 * Turns completed orders into reminder items, groups them and schedules sends.
 *
 * @package AlmostOut
 */

namespace AlmostOut;

use AlmostOut\Checkout\Consent;
use AlmostOut\Domain\ContactStatus;
use AlmostOut\Domain\DueDate;
use AlmostOut\Product\RefillFields;
use AlmostOut\Repository\Contacts;
use AlmostOut\Repository\Reminders;

defined( 'ABSPATH' ) || exit;

/**
 * Scheduling and cancellation.
 */
final class Scheduler {

	const GROUP              = 'almostout';
	const HOOK_PROCESS_ORDER = 'almostout_process_order';
	const HOOK_SEND          = 'almostout_send_reminder';
	const HOOK_FOLLOWUP      = 'almostout_send_followup';
	const HOOK_SWEEP         = 'almostout_sweep';
	const HOOK_RECONCILE     = 'almostout_reconcile';

	/**
	 * Reminders handled per request when missing jobs are put back automatically.
	 */
	const RESTORE_BATCH = 50;

	/**
	 * Seconds to wait before trying again when Action Scheduler did not take a job.
	 */
	const RETRY_DELAY = 5 * MINUTE_IN_SECONDS;

	/**
	 * Singleton.
	 *
	 * @var Scheduler|null
	 */
	private static $instance = null;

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
	 * Instance.
	 *
	 * @return Scheduler
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {
		$this->reminders = new Reminders();
		$this->contacts  = new Contacts();
	}

	/**
	 * Register hooks.
	 */
	public function register() {
		add_action( 'woocommerce_order_status_completed', array( $this, 'enqueue_order' ) );
		add_action( 'woocommerce_order_status_processing', array( $this, 'enqueue_order' ) );
		add_action( self::HOOK_PROCESS_ORDER, array( $this, 'process_order' ) );

		add_action( 'woocommerce_order_status_refunded', array( $this, 'cancel_order' ) );
		add_action( 'woocommerce_order_status_cancelled', array( $this, 'cancel_order' ) );
		add_action( 'woocommerce_order_status_failed', array( $this, 'cancel_order' ) );
		add_action( 'woocommerce_trash_order', array( $this, 'cancel_order' ) );
		add_action( 'woocommerce_before_delete_order', array( $this, 'cancel_order' ) );
		add_action( 'wp_trash_post', array( $this, 'cancel_order_post' ) );
		add_action( 'woocommerce_order_refunded', array( $this, 'handle_partial_refund' ), 10, 1 );

		add_action( 'action_scheduler_init', array( $this, 'ensure_sweep' ) );
		add_action( 'action_scheduler_init', array( $this, 'maybe_restore_jobs' ) );

		add_action( 'update_option_' . Settings::OPTION, array( $this, 'settings_changed' ), 10, 2 );
		add_action( self::HOOK_RECONCILE, array( $this, 'reconcile_all' ) );
	}

	/**
	 * Whether Action Scheduler is loaded and its data store can be used.
	 *
	 * @return bool
	 */
	public static function is_ready() {
		return function_exists( 'as_schedule_single_action' ) && class_exists( 'ActionScheduler' ) && \ActionScheduler::is_initialized();
	}

	/**
	 * Store timezone.
	 *
	 * @return \DateTimeZone
	 */
	private function tz() {
		return wp_timezone();
	}

	/**
	 * Now in UTC.
	 *
	 * @return \DateTimeImmutable
	 */
	private function now() {
		return new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );
	}

	/**
	 * UTC MySQL datetime from a WC_DateTime/timestamp.
	 *
	 * @param \WC_DateTime|null $date Date.
	 * @return string
	 */
	private function mysql( $date ) {
		return gmdate( 'Y-m-d H:i:s', $date ? $date->getTimestamp() : time() );
	}

	/**
	 * Process orders in the background so checkout and admin stay fast.
	 *
	 * @param int $order_id Order ID.
	 */
	public function enqueue_order( $order_id ) {
		$args = array( (int) $order_id );
		if ( function_exists( 'as_enqueue_async_action' ) && ! as_has_scheduled_action( self::HOOK_PROCESS_ORDER, $args, self::GROUP ) ) {
			as_enqueue_async_action( self::HOOK_PROCESS_ORDER, $args, self::GROUP );
		}
	}

	/**
	 * Process a paid order: close items the customer has now bought again, and, if the
	 * order is completed, create reminder items for it.
	 *
	 * @param int $order_id Order ID.
	 */
	public function process_order( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order || 'shop_order' !== $order->get_type() ) {
			return;
		}
		$status = $order->get_status();
		if ( ! in_array( $status, array( 'processing', 'completed' ), true ) ) {
			return;
		}

		$contact_id = $this->contacts->resolve( Consent::contact_data( $order ) );
		if ( ! $contact_id ) {
			return;
		}
		Consent::sync_from_order( $order, $contact_id );

		try {
			Lock::with(
				$contact_id,
				function () use ( $order, $contact_id, $status ) {
					$this->close_repurchased( $order, $contact_id );
					if ( 'completed' === $status ) {
						$this->create_items( $order, $contact_id, 'live' );
					}
				}
			);
		} catch ( \RuntimeException $e ) {
			// Busy: try again shortly.
			if ( function_exists( 'as_schedule_single_action' ) ) {
				as_schedule_single_action( time() + MINUTE_IN_SECONDS, self::HOOK_PROCESS_ORDER, array( (int) $order_id ), self::GROUP );
			}
		}
	}

	/**
	 * Past-order scan: like process_order, but the items are marked as scanned (never
	 * emailed automatically) and consent is not taken from the old order.
	 *
	 * @param \WC_Order $order Order.
	 * @return int|false Items created, or false when the contact is busy.
	 */
	public function scan_order( $order ) {
		if ( ! $order instanceof \WC_Order || 'shop_order' !== $order->get_type() ) {
			return 0;
		}
		$status = $order->get_status();
		if ( ! in_array( $status, array( 'processing', 'completed' ), true ) ) {
			return 0;
		}
		$contact_id = $this->contacts->resolve( Consent::contact_data( $order ) );
		if ( ! $contact_id ) {
			return 0;
		}
		try {
			return Lock::with(
				$contact_id,
				function () use ( $order, $contact_id, $status ) {
					$this->close_repurchased( $order, $contact_id );
					return 'completed' === $status ? $this->create_items( $order, $contact_id, 'scan' ) : 0;
				}
			);
		} catch ( \RuntimeException $e ) {
			return false;
		}
	}

	/**
	 * Close open items of this contact for products in this order, from earlier orders.
	 * Only those items close; the rest of a combined reminder stays.
	 *
	 * @param \WC_Order $order      The new order.
	 * @param int       $contact_id Contact ID.
	 */
	private function close_repurchased( $order, $contact_id ) {
		$product_ids = array();
		foreach ( $order->get_items() as $item ) {
			if ( $item instanceof \WC_Order_Item_Product && $item->get_product_id() ) {
				$product_ids[] = $item->get_product_id();
			}
		}
		$items = $this->reminders->open_items_for_products( $contact_id, $product_ids, $this->mysql( $order->get_date_created() ), $order->get_id() );
		$touch = array();
		foreach ( $items as $item ) {
			if ( $this->reminders->close_item( (int) $item->id, 'reordered', 'bought_again', $order->get_id() ) ) {
				$touch[ (int) $item->reminder_id ] = true;
			}
		}
		foreach ( array_keys( $touch ) as $reminder_id ) {
			$this->after_items_changed( $reminder_id, 'bought_again' );
		}
	}

	/**
	 * Create reminder items for a completed order. Caller must hold the contact lock.
	 *
	 * @param \WC_Order $order      Order.
	 * @param int       $contact_id Contact ID.
	 * @param string    $source     live|scan.
	 * @return int Number of items created.
	 */
	public function create_items( $order, $contact_id, $source = 'live' ) {
		$completed = $order->get_date_completed();
		$completed = new \DateTimeImmutable( '@' . ( $completed ? $completed->getTimestamp() : time() ) );
		$created   = 0;
		$touched   = array();

		foreach ( $order->get_items() as $item_id => $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}
			$existing = $this->reminders->find_item_by_order_item( $item_id );
			if ( $existing && ! Reminders::is_reopenable( $existing ) ) {
				continue; // Already tracked: duplicate prevention.
			}
			$product = $item->get_product();
			if ( ! $product ) {
				continue;
			}
			$days = RefillFields::for_product( $product );
			$qty  = (int) $item->get_quantity() + (int) $order->get_qty_refunded_for_item( $item_id );
			if ( $days <= 0 || $qty <= 0 ) {
				continue;
			}
			$due = DueDate::calculate( $completed, $days, $qty, $this->tz() );
			$due = $due->format( 'Y-m-d H:i:s' );

			$future      = strtotime( $due . ' UTC' ) > time();
			$reminder    = $this->reminders->find_group( $contact_id, $due, (int) Settings::get( 'group_window_days' ), $future, $source );
			$reminder_id = $reminder ? (int) $reminder->id : $this->reminders->create( $contact_id, $due, $source );

			$data = array(
				'reminder_id'      => $reminder_id,
				'contact_id'       => $contact_id,
				'order_id'         => $order->get_id(),
				'order_item_id'    => $item_id,
				'product_id'       => $item->get_product_id(),
				'variation_id'     => $item->get_variation_id(),
				'quantity'         => $qty,
				'order_created_at' => $this->mysql( $order->get_date_created() ),
				'due_at'           => $due,
			);
			// An order completed again after it was cancelled or restored from the trash: track it again.
			$new = $existing ? $this->reminders->reopen_item( (int) $existing->id, $data ) : $this->reminders->add_item( $data );
			if ( $new ) {
				++$created;
				$touched[ $reminder_id ] = true;
			} elseif ( ! $reminder ) {
				$this->reminders->close_if_empty( $reminder_id, 'duplicate' );
			}
		}

		foreach ( array_keys( $touched ) as $reminder_id ) {
			$this->refresh_due( $reminder_id );
			if ( 'live' === $source ) {
				$this->maybe_schedule( $reminder_id );
			}
		}
		return $created;
	}

	/**
	 * Set the reminder due date to its earliest open item.
	 *
	 * @param int $reminder_id Reminder ID.
	 */
	private function refresh_due( $reminder_id ) {
		$due = $this->reminders->earliest_open_due( $reminder_id );
		if ( $due ) {
			$this->reminders->update( $reminder_id, array( 'due_at' => $due ) );
		}
	}

	/**
	 * Schedule (or reschedule / unschedule) the first reminder email.
	 * Only unsent reminders are touched. Due dates in the past are never scheduled.
	 *
	 * @param int $reminder_id Reminder ID.
	 * @return bool Whether a send is now scheduled.
	 */
	public function maybe_schedule( $reminder_id ) {
		$reminder = $this->reminders->find( $reminder_id );
		if ( ! $reminder || 'open' !== $reminder->status || ! in_array( $reminder->reminder_state, array( Reminders::STATE_NONE, Reminders::STATE_SCHEDULED ), true ) ) {
			return false;
		}
		if ( 'live' !== $reminder->source ) {
			return false; // Reminders found by the past-order scan are never emailed automatically.
		}
		$contact = $this->contacts->find( (int) $reminder->contact_id );
		$at      = null;
		if ( Settings::get( 'auto_send' ) && ContactStatus::can_email( $contact ) ) {
			$at = DueDate::remind_at(
				new \DateTimeImmutable( $reminder->due_at, new \DateTimeZone( 'UTC' ) ),
				(int) Settings::get( 'reminder_days_before' ),
				$this->now(),
				$this->tz()
			);
		}

		$this->unschedule( $reminder_id, self::HOOK_SEND );
		if ( null === $at ) {
			if ( Reminders::STATE_SCHEDULED === $reminder->reminder_state ) {
				$this->reminders->transition( $reminder_id, 'reminder', Reminders::STATE_SCHEDULED, Reminders::STATE_NONE, array( 'remind_at' => null ) );
			}
			return false;
		}

		$this->reminders->update(
			$reminder_id,
			array(
				'reminder_state' => Reminders::STATE_SCHEDULED,
				'remind_at'      => $at->format( 'Y-m-d H:i:s' ),
			)
		);
		return $this->schedule_action( $at->getTimestamp(), self::HOOK_SEND, $reminder_id );
	}

	/**
	 * After the first reminder was sent: schedule the follow-up (if enabled) X days after the
	 * due date, or after the first email if that was sent later.
	 *
	 * @param int  $reminder_id Reminder ID.
	 * @param bool $future_only Plan it only if its time is still to come (when planning it
	 *                          again later, so a follow-up is never sent late).
	 * @return bool
	 */
	public function schedule_followup( $reminder_id, $future_only = false ) {
		if ( ! Settings::get( 'followup_enabled' ) || ! Settings::get( 'auto_send' ) ) {
			return false;
		}
		$reminder = $this->reminders->find( $reminder_id );
		if ( ! $reminder || 'open' !== $reminder->status || Reminders::STATE_SENT !== $reminder->reminder_state ) {
			return false;
		}
		$at = DueDate::followup_at(
			new \DateTimeImmutable( $reminder->due_at, new \DateTimeZone( 'UTC' ) ),
			new \DateTimeImmutable( $reminder->reminder_sent_at ? $reminder->reminder_sent_at : 'now', new \DateTimeZone( 'UTC' ) ),
			(int) Settings::get( 'followup_days_after' ),
			$this->tz()
		);
		if ( $future_only && $at <= $this->now() ) {
			return false;
		}
		if ( ! $this->reminders->transition( $reminder_id, 'followup', Reminders::STATE_NONE, Reminders::STATE_SCHEDULED, array( 'followup_at' => $at->format( 'Y-m-d H:i:s' ) ) ) ) {
			return false;
		}
		return $this->schedule_action( $at->getTimestamp(), self::HOOK_FOLLOWUP, $reminder_id );
	}

	/**
	 * After consent, an opt-out or an unsubscribe: schedule or unschedule this contact's
	 * unsent reminders. Overdue and scanned reminders are never scheduled.
	 *
	 * @param int $contact_id Contact ID.
	 */
	public function schedule_contact( $contact_id ) {
		foreach ( $this->reminders->open_for_contact( $contact_id ) as $reminder ) {
			$this->recheck( $reminder );
		}
	}

	/**
	 * Schedule an unscheduled live reminder, or cancel a scheduled one whose customer can no
	 * longer be emailed. A scheduled send that may still go out keeps its time (including
	 * out-of-stock retries). The follow-up is handled the same way.
	 *
	 * @param object $reminder Reminder row.
	 */
	private function recheck( $reminder ) {
		if ( ! $reminder || 'open' !== $reminder->status ) {
			return;
		}
		$can_email = Settings::get( 'auto_send' ) && ContactStatus::can_email( $this->contacts->find( (int) $reminder->contact_id ) );
		if ( 'live' === $reminder->source ) {
			if ( Reminders::STATE_NONE === $reminder->reminder_state ) {
				$this->maybe_schedule( (int) $reminder->id );
			} elseif ( Reminders::STATE_SCHEDULED === $reminder->reminder_state && ! $can_email ) {
				$this->maybe_schedule( (int) $reminder->id ); // Unschedules: automatic sending is off or the customer cannot be emailed.
			}
		}
		$this->recheck_followup( $reminder, $can_email && Settings::get( 'followup_enabled' ) );
	}

	/**
	 * Cancel a planned follow-up that can no longer go out (automatic sending or follow-ups
	 * are off, or the customer unsubscribed or withdrew consent), or plan it again once it
	 * can, if its time is still to come.
	 *
	 * @param object $reminder Reminder row.
	 * @param bool   $allowed  Whether a follow-up may be sent to this customer now.
	 */
	private function recheck_followup( $reminder, $allowed ) {
		$reminder_id = (int) $reminder->id;
		if ( Reminders::STATE_SCHEDULED === $reminder->followup_state && ! $allowed ) {
			$this->unschedule( $reminder_id, self::HOOK_FOLLOWUP );
			$this->reminders->transition( $reminder_id, 'followup', Reminders::STATE_SCHEDULED, Reminders::STATE_NONE, array( 'followup_at' => null ) );
		} elseif ( $allowed && Reminders::STATE_NONE === $reminder->followup_state && Reminders::STATE_SENT === $reminder->reminder_state ) {
			$this->schedule_followup( $reminder_id, true );
		}
	}

	/**
	 * When "who gets reminders", automatic sending or follow-ups change, re-check planned sends in the background.
	 *
	 * @param mixed $old_value Old settings.
	 * @param mixed $new_value New settings.
	 */
	public function settings_changed( $old_value, $new_value ) {
		$old_mode = is_array( $old_value ) && isset( $old_value['consent_mode'] ) ? $old_value['consent_mode'] : 'opt_out';
		$new_mode = is_array( $new_value ) && isset( $new_value['consent_mode'] ) ? $new_value['consent_mode'] : 'opt_out';
		$old_auto = ! is_array( $old_value ) || ! isset( $old_value['auto_send'] ) || (bool) $old_value['auto_send'];
		$new_auto = ! is_array( $new_value ) || ! isset( $new_value['auto_send'] ) || (bool) $new_value['auto_send'];
		$old_fu   = is_array( $old_value ) && ! empty( $old_value['followup_enabled'] );
		$new_fu   = is_array( $new_value ) && ! empty( $new_value['followup_enabled'] );
		if ( ( $old_mode !== $new_mode || $old_auto !== $new_auto || $old_fu !== $new_fu ) && function_exists( 'as_enqueue_async_action' ) && ! as_has_scheduled_action( self::HOOK_RECONCILE, array(), self::GROUP ) ) {
			as_enqueue_async_action( self::HOOK_RECONCILE, array(), self::GROUP );
		}
	}

	/**
	 * Re-check every unsent live reminder and every follow-up against the current settings.
	 */
	public function reconcile_all() {
		foreach ( $this->reminders->reconcile_ids() as $reminder_id ) {
			$this->recheck( $this->reminders->find( $reminder_id ) );
		}
	}

	/**
	 * Schedule an Action Scheduler action once. Only a pending job counts as scheduled: a job
	 * that is running now may be the one asking for its own retry. If the job cannot be
	 * created, it is put back as soon as Action Scheduler works (see maybe_restore_jobs()).
	 *
	 * @param int    $timestamp   When.
	 * @param string $hook        Hook.
	 * @param int    $reminder_id Reminder ID.
	 * @return bool Whether a job is pending now.
	 */
	public function schedule_action( $timestamp, $hook, $reminder_id ) {
		$args = array( (int) $reminder_id );
		if ( ! self::is_ready() ) {
			update_option( Install::RESTORE_JOBS_OPTION, 1, false );
			return false;
		}
		$pending = as_get_scheduled_actions(
			array(
				'hook'     => $hook,
				'args'     => $args,
				'group'    => self::GROUP,
				'status'   => \ActionScheduler_Store::STATUS_PENDING,
				'per_page' => 1,
			),
			'ids'
		);
		if ( $pending || as_schedule_single_action( max( time(), (int) $timestamp ), $hook, $args, self::GROUP ) ) {
			return true;
		}
		update_option( Install::RESTORE_JOBS_OPTION, time() + self::RETRY_DELAY, false );
		return false;
	}

	/**
	 * Unschedule pending actions for a reminder.
	 *
	 * @param int    $reminder_id Reminder ID.
	 * @param string $hook        Hook.
	 */
	public function unschedule( $reminder_id, $hook ) {
		if ( self::is_ready() ) {
			as_unschedule_all_actions( $hook, array( (int) $reminder_id ), self::GROUP );
		}
	}

	/**
	 * After items were closed: refresh the due date or close the reminder and its jobs.
	 *
	 * @param int    $reminder_id Reminder ID.
	 * @param string $reason      Close reason.
	 */
	private function after_items_changed( $reminder_id, $reason ) {
		if ( $this->reminders->close_if_empty( $reminder_id, $reason ) ) {
			$this->unschedule( $reminder_id, self::HOOK_SEND );
			$this->unschedule( $reminder_id, self::HOOK_FOLLOWUP );
			return;
		}
		$reminder = $this->reminders->find( $reminder_id );
		if ( $reminder && in_array( $reminder->reminder_state, array( Reminders::STATE_NONE, Reminders::STATE_SCHEDULED ), true ) ) {
			$this->refresh_due( $reminder_id );
			if ( Reminders::STATE_SCHEDULED === $reminder->reminder_state ) {
				$this->maybe_schedule( $reminder_id );
			}
		}
	}

	/**
	 * Refunded / cancelled / failed / trashed / deleted order: close its items.
	 *
	 * @param int $order_id Order ID.
	 */
	public function cancel_order( $order_id ) {
		$items = $this->reminders->items_for_order( (int) $order_id );
		$touch = array();
		foreach ( $items as $item ) {
			if ( $this->reminders->close_item( (int) $item->id, 'cancelled', 'order_cancelled' ) ) {
				$touch[ (int) $item->reminder_id ] = true;
			}
		}
		foreach ( array_keys( $touch ) as $reminder_id ) {
			$this->after_items_changed( $reminder_id, 'order_cancelled' );
		}
		$this->reopen_reordered( (int) $order_id );
	}

	/**
	 * A repeat order that closed earlier cycles as "bought again" was cancelled, failed,
	 * refunded or trashed: the customer did not really buy again, so those cycles go on.
	 * A reopened reminder is planned again like any other (never late: one whose time has
	 * passed waits on the Due page); the send-time checks still catch any other later order.
	 *
	 * @param int        $order_id    The repeat order.
	 * @param int[]|null $product_ids Only items for these products (a partial refund), or null for all.
	 */
	private function reopen_reordered( $order_id, $product_ids = null ) {
		$touch = array();
		foreach ( $this->reminders->items_reordered_by( $order_id ) as $item ) {
			if ( null !== $product_ids && ! in_array( (int) $item->product_id, $product_ids, true ) ) {
				continue;
			}
			if ( $this->reminders->reopen_reordered_item( (int) $item->id ) ) {
				$touch[ (int) $item->reminder_id ] = true;
			}
		}
		foreach ( array_keys( $touch ) as $reminder_id ) {
			$this->reminders->reopen( $reminder_id );
			$this->refresh_due( $reminder_id );
			$this->recheck( $this->reminders->find( $reminder_id ) );
		}
	}

	/**
	 * Trashing on the posts table (non-HPOS stores).
	 *
	 * @param int $post_id Post ID.
	 */
	public function cancel_order_post( $post_id ) {
		if ( 'shop_order' === get_post_type( $post_id ) ) {
			$this->cancel_order( $post_id );
		}
	}

	/**
	 * Partial refund: close fully refunded items; shorten the cycle for partly refunded ones.
	 *
	 * @param int $order_id Order ID.
	 */
	public function handle_partial_refund( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		$touch = array();
		foreach ( $this->reminders->items_for_order( (int) $order_id ) as $row ) {
			if ( 'open' !== $row->status ) {
				continue;
			}
			$remaining = (int) $row->quantity;
			$line      = $order->get_item( (int) $row->order_item_id );
			if ( $line ) {
				$remaining = (int) $line->get_quantity() + (int) $order->get_qty_refunded_for_item( (int) $row->order_item_id );
			}
			if ( $remaining <= 0 ) {
				if ( $this->reminders->close_item( (int) $row->id, 'cancelled', 'refunded' ) ) {
					$touch[ (int) $row->reminder_id ] = true;
				}
				continue;
			}
			if ( $remaining < (int) $row->quantity ) {
				$reminder = $this->reminders->find( (int) $row->reminder_id );
				if ( $reminder && in_array( $reminder->reminder_state, array( Reminders::STATE_NONE, Reminders::STATE_SCHEDULED ), true ) ) {
					$days      = RefillFields::for_product( $row->variation_id ? (int) $row->variation_id : (int) $row->product_id );
					$completed = $order->get_date_completed();
					if ( $days > 0 && $completed ) {
						$due = DueDate::calculate( new \DateTimeImmutable( '@' . $completed->getTimestamp() ), $days, $remaining, $this->tz() );
						$this->reminders->update_item_quantity( (int) $row->id, $remaining, $due->format( 'Y-m-d H:i:s' ) );
						$touch[ (int) $row->reminder_id ] = true;
					}
				}
			}
		}
		foreach ( array_keys( $touch ) as $reminder_id ) {
			$this->after_items_changed( $reminder_id, 'refunded' );
		}

		// Products this order no longer really bought (every unit refunded): earlier cycles it closed go on.
		$bought = array();
		foreach ( $order->get_items() as $line_id => $line ) {
			if ( $line instanceof \WC_Order_Item_Product && $line->get_product_id() ) {
				$pid            = (int) $line->get_product_id();
				$bought[ $pid ] = ( isset( $bought[ $pid ] ) ? $bought[ $pid ] : 0 ) + (int) $line->get_quantity() + (int) $order->get_qty_refunded_for_item( $line_id );
			}
		}
		$refunded = array_keys(
			array_filter(
				$bought,
				static function ( $qty ) {
					return $qty <= 0;
				}
			)
		);
		if ( $refunded ) {
			$this->reopen_reordered( (int) $order_id, $refunded );
		}
	}

	/**
	 * Put back missing jobs after the plugin was activated again, or after Action Scheduler
	 * could not take a job. Works in batches, one per request, and is only finished when no
	 * job is missing: an interrupted or failed attempt is repeated.
	 */
	public function maybe_restore_jobs() {
		$retry_at = (int) get_option( Install::RESTORE_JOBS_OPTION );
		if ( ! $retry_at || $retry_at > time() || ! self::is_ready() ) {
			return;
		}
		$result = $this->recover_jobs( self::RESTORE_BATCH );
		if ( ! $this->reminders->missing_job_ids( 1 ) ) {
			delete_option( Install::RESTORE_JOBS_OPTION );
			return;
		}
		// Carry on with the next request, or wait a little when nothing worked.
		$progress = ! $result['failed'] && ( $result['restored'] || $result['waiting'] );
		update_option( Install::RESTORE_JOBS_OPTION, $progress ? 1 : time() + self::RETRY_DELAY, false );
	}

	/**
	 * Schedule a job again for every planned email that has none. A reminder is planned again
	 * from its due date and a follow-up keeps its planned time. Neither is sent late: a
	 * reminder past its due date, or a follow-up more than a day late, waits on the Due page.
	 *
	 * Each reminder is checked again while holding its customer's lock, so running this twice
	 * at the same time never creates a second job.
	 *
	 * @param int $limit Most reminders to handle, or 0 for all.
	 * @return array{restored:int,waiting:int,failed:int} Emails scheduled again, no longer planned, and not scheduled.
	 */
	public function recover_jobs( $limit = 0 ) {
		$result = array(
			'restored' => 0,
			'waiting'  => 0,
			'failed'   => 0,
		);
		if ( ! self::is_ready() ) {
			return $result;
		}
		foreach ( $this->reminders->missing_job_ids( $limit ) as $reminder_id ) {
			$reminder = $this->reminders->find( $reminder_id );
			if ( ! $reminder ) {
				continue;
			}
			$contact_id = (int) $reminder->contact_id;
			if ( ! Lock::acquire( $contact_id, 1 ) ) {
				++$result['failed'];
				continue;
			}
			try {
				foreach ( array( self::HOOK_SEND, self::HOOK_FOLLOWUP ) as $hook ) {
					$outcome = $this->recover_job( $reminder_id, $hook );
					if ( $outcome ) {
						++$result[ $outcome ];
					}
				}
			} finally {
				Lock::release( $contact_id );
			}
		}
		return $result;
	}

	/**
	 * Schedule one missing job again. Caller must hold the contact lock.
	 *
	 * @param int    $reminder_id Reminder ID.
	 * @param string $hook        HOOK_SEND or HOOK_FOLLOWUP.
	 * @return string restored|waiting|failed, or '' when no job is missing.
	 */
	private function recover_job( $reminder_id, $hook ) {
		$reminder = $this->reminders->find( $reminder_id );
		$kind     = self::HOOK_FOLLOWUP === $hook ? 'followup' : 'reminder';
		if ( ! $reminder || 'open' !== $reminder->status || Reminders::STATE_SCHEDULED !== $reminder->{$kind . '_state'} || as_has_scheduled_action( $hook, array( (int) $reminder_id ), self::GROUP ) ) {
			return '';
		}
		if ( 'reminder' === $kind ) {
			if ( $this->maybe_schedule( $reminder_id ) ) {
				return 'restored';
			}
			return Reminders::STATE_SCHEDULED === $this->reminders->find( $reminder_id )->reminder_state ? 'failed' : 'waiting';
		}
		$at      = $reminder->followup_at ? strtotime( $reminder->followup_at . ' UTC' ) : time();
		$allowed = Settings::get( 'followup_enabled' ) && Settings::get( 'auto_send' ) && ContactStatus::can_email( $this->contacts->find( (int) $reminder->contact_id ) );
		if ( ! $allowed || $at < time() - DAY_IN_SECONDS ) {
			$this->reminders->transition( $reminder_id, 'followup', Reminders::STATE_SCHEDULED, Reminders::STATE_NONE, array( 'followup_at' => null ) );
			return 'waiting';
		}
		return $this->schedule_action( $at, self::HOOK_FOLLOWUP, $reminder_id ) ? 'restored' : 'failed';
	}

	/**
	 * Hourly sweep that marks interrupted sends as needing review.
	 */
	public function ensure_sweep() {
		if ( ! self::is_ready() || get_transient( 'almostout_sweep_checked' ) ) {
			return;
		}
		$scheduled = as_has_scheduled_action( self::HOOK_SWEEP, array(), self::GROUP )
			|| as_schedule_recurring_action( time() + HOUR_IN_SECONDS, HOUR_IN_SECONDS, self::HOOK_SWEEP, array(), self::GROUP );
		set_transient( 'almostout_sweep_checked', 1, $scheduled ? HOUR_IN_SECONDS : self::RETRY_DELAY );
	}
}
