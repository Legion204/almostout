<?php
/**
 * Reminders and reminder items repository.
 *
 * @package AlmostOut
 */

namespace AlmostOut\Repository;

use AlmostOut\Install;
use AlmostOut\Scheduler;

defined( 'ABSPATH' ) || exit;

/**
 * A reminder is one refill cycle (one email) holding one or more items.
 *
 * Reminder status: open | closed.
 * Send states (reminder_state / followup_state):
 *   none -> scheduled -> claimed -> sent
 *                             \-> needs_review (interrupted or failed; never resent automatically)
 *   skipped (checks failed at send time), cancelled (nothing left to remind about).
 * Item status: open | reordered | cancelled.
 */
final class Reminders {

	const STATE_NONE         = 'none';
	const STATE_SCHEDULED    = 'scheduled';
	const STATE_CLAIMED      = 'claimed';
	const STATE_SENT         = 'sent';
	const STATE_NEEDS_REVIEW = 'needs_review';
	const STATE_SKIPPED      = 'skipped';
	const STATE_CANCELLED    = 'cancelled';

	/**
	 * Table helper.
	 *
	 * @param string $suffix Suffix.
	 * @return string
	 */
	private function t( $suffix ) {
		return Install::table( $suffix );
	}

	/**
	 * Current UTC time as MySQL datetime.
	 *
	 * @return string
	 */
	private function now() {
		return current_time( 'mysql', true );
	}

	/**
	 * Get a reminder.
	 *
	 * @param int $id ID.
	 * @return object|null
	 */
	public function find( $id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $this->t( 'reminders' ), $id ) );
		return $row ? $row : null;
	}

	/**
	 * Items of a reminder.
	 *
	 * @param int         $reminder_id Reminder ID.
	 * @param string|null $status      Filter by status.
	 * @return object[]
	 */
	public function items( $reminder_id, $status = null ) {
		global $wpdb;
		if ( null === $status ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
			return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE reminder_id = %d ORDER BY id', $this->t( 'reminder_items' ), $reminder_id ) );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE reminder_id = %d AND status = %s ORDER BY id', $this->t( 'reminder_items' ), $reminder_id, $status ) );
	}

	/**
	 * Items created from an order.
	 *
	 * @param int $order_id Order ID.
	 * @return object[]
	 */
	public function items_for_order( $order_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE order_id = %d ORDER BY id', $this->t( 'reminder_items' ), $order_id ) );
	}

	/**
	 * Find an item by order item ID.
	 *
	 * @param int $order_item_id Order item ID.
	 * @return object|null
	 */
	public function find_item_by_order_item( $order_item_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE order_item_id = %d', $this->t( 'reminder_items' ), $order_item_id ) );
		return $row ? $row : null;
	}

	/**
	 * Find an unsent, open reminder for the contact whose due date is within the window.
	 * Never returns a reminder that is claimed or sent (items are never added to those).
	 *
	 * @param int    $contact_id  Contact ID.
	 * @param string $due         Item due date (UTC Y-m-d H:i:s).
	 * @param int    $window_days Window in days.
	 * @param bool   $future_only Only match reminders that are not yet due.
	 * @param string $source      live|scan: live and scanned items never share a reminder.
	 * @return object|null
	 */
	public function find_group( $contact_id, $due, $window_days, $future_only, $source = 'live' ) {
		global $wpdb;
		$window = max( 0, (int) $window_days ) * DAY_IN_SECONDS;
		$min    = gmdate( 'Y-m-d H:i:s', strtotime( $due . ' UTC' ) - $window );
		$max    = gmdate( 'Y-m-d H:i:s', strtotime( $due . ' UTC' ) + $window );
		$floor  = $future_only ? $this->now() : '1970-01-01 00:00:00';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM %i
				WHERE contact_id = %d AND source = %s AND status = 'open' AND reminder_state IN ('none','scheduled')
					AND due_at BETWEEN %s AND %s AND due_at > %s
				ORDER BY ABS(TIMESTAMPDIFF(SECOND, due_at, %s)) ASC, id ASC LIMIT 1",
				$this->t( 'reminders' ),
				$contact_id,
				'scan' === $source ? 'scan' : 'live',
				$min,
				$max,
				$floor,
				$due
			)
		);
		return $row ? $row : null;
	}

	/**
	 * Create a reminder.
	 *
	 * @param int    $contact_id Contact ID.
	 * @param string $due        Due date (UTC).
	 * @param string $source     live|scan.
	 * @return int
	 */
	public function create( $contact_id, $due, $source = 'live' ) {
		global $wpdb;
		$now = $this->now();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table.
		$wpdb->insert(
			$this->t( 'reminders' ),
			array(
				'contact_id'     => (int) $contact_id,
				'status'         => 'open',
				'source'         => 'scan' === $source ? 'scan' : 'live',
				'due_at'         => $due,
				'reminder_state' => self::STATE_NONE,
				'followup_state' => self::STATE_NONE,
				'created_at'     => $now,
				'updated_at'     => $now,
			)
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * Add an item. Returns 0 if the order item is already tracked (duplicate prevention).
	 *
	 * @param array $data Item data.
	 * @return int
	 */
	public function add_item( array $data ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$result = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO %i (reminder_id, contact_id, order_id, order_item_id, product_id, variation_id, quantity, order_created_at, due_at, status, created_at)
				VALUES (%d, %d, %d, %d, %d, %d, %d, %s, %s, 'open', %s)",
				$this->t( 'reminder_items' ),
				$data['reminder_id'],
				$data['contact_id'],
				$data['order_id'],
				$data['order_item_id'],
				$data['product_id'],
				$data['variation_id'],
				max( 1, (int) $data['quantity'] ),
				$data['order_created_at'],
				$data['due_at'],
				$this->now()
			)
		);
		return 1 === $result ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Whether an item was closed only because its order was cancelled, failed or trashed, so
	 * it may be tracked again if that order is completed again.
	 *
	 * @param object $item Item row.
	 * @return bool
	 */
	public static function is_reopenable( $item ) {
		return $item && 'cancelled' === $item->status && 'order_cancelled' === $item->close_reason;
	}

	/**
	 * Track a cancelled item again (its order was completed again). Only an item closed with
	 * reason "order_cancelled" is reopened; every other item stays as it is.
	 *
	 * @param int   $item_id Item ID.
	 * @param array $data    reminder_id, contact_id, product_id, variation_id, quantity, order_created_at, due_at.
	 * @return int Item ID, or 0 if it could not be reopened.
	 */
	public function reopen_item( $item_id, array $data ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$result = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET reminder_id = %d, contact_id = %d, product_id = %d, variation_id = %d, quantity = %d, order_created_at = %s, due_at = %s,
					status = 'open', close_reason = NULL, reorder_order_id = NULL, closed_at = NULL
				WHERE id = %d AND status = 'cancelled' AND close_reason = 'order_cancelled'",
				$this->t( 'reminder_items' ),
				$data['reminder_id'],
				$data['contact_id'],
				$data['product_id'],
				$data['variation_id'],
				max( 1, (int) $data['quantity'] ),
				$data['order_created_at'],
				$data['due_at'],
				$item_id
			)
		);
		return 1 === $result ? (int) $item_id : 0;
	}

	/**
	 * Items closed as "bought again" by this order.
	 *
	 * @param int $order_id The repeat order.
	 * @return object[]
	 */
	public function items_reordered_by( $order_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE reorder_order_id = %d AND status = 'reordered' AND close_reason = 'bought_again'", $this->t( 'reminder_items' ), $order_id ) );
	}

	/**
	 * Open an item again that a repeat order had closed as "bought again" (that order was
	 * cancelled, failed, refunded or trashed, so the customer did not really buy again).
	 *
	 * @param int $item_id Item ID.
	 * @return bool True if it was closed as bought again and is open now.
	 */
	public function reopen_reordered_item( $item_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$result = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET status = 'open', close_reason = NULL, reorder_order_id = NULL, closed_at = NULL
				WHERE id = %d AND status = 'reordered' AND close_reason = 'bought_again'",
				$this->t( 'reminder_items' ),
				$item_id
			)
		);
		return 1 === $result;
	}

	/**
	 * Open a closed reminder again because one of its items is open again. Send states that
	 * closing cancelled go back to "none"; sent, claimed and needs-review states are kept.
	 *
	 * @param int $reminder_id Reminder ID.
	 * @return bool True if it was closed and is open now.
	 */
	public function reopen( $reminder_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$result = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET status = 'open', close_reason = NULL, updated_at = %s,
					reminder_state = IF(reminder_state = 'cancelled', 'none', reminder_state),
					followup_state = IF(followup_state = 'cancelled', 'none', followup_state),
					remind_at = IF(reminder_state = 'none', NULL, remind_at),
					followup_at = IF(followup_state = 'none', NULL, followup_at)
				WHERE id = %d AND status = 'closed'",
				$this->t( 'reminders' ),
				$this->now(),
				$reminder_id
			)
		);
		return 1 === $result;
	}

	/**
	 * Update reminder columns.
	 *
	 * @param int   $id     Reminder ID.
	 * @param array $fields Columns.
	 * @return bool
	 */
	public function update( $id, array $fields ) {
		global $wpdb;
		$fields['updated_at'] = $this->now();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		return false !== $wpdb->update( $this->t( 'reminders' ), $fields, array( 'id' => (int) $id ) );
	}

	/**
	 * Atomically move a send state from one value to another. Only one caller can win.
	 *
	 * @param int    $id    Reminder ID.
	 * @param string $kind  'reminder' or 'followup'.
	 * @param string $from  Expected current state.
	 * @param string $to    New state.
	 * @param array  $extra Extra columns to set (column => value).
	 * @return bool True if this call made the change.
	 */
	public function transition( $id, $kind, $from, $to, array $extra = array() ) {
		global $wpdb;
		$col = 'followup' === $kind ? 'followup_state' : 'reminder_state';
		$set = array( $col => $to ) + $extra + array( 'updated_at' => $this->now() );

		// Only "%i = %s" / "%i = NULL" fragments are joined below: column names go through %i and every value is a placeholder.
		$sql_set = array();
		$values  = array( $this->t( 'reminders' ) );
		foreach ( $set as $column => $value ) {
			$values[] = (string) $column;
			if ( null === $value ) {
				$sql_set[] = '%i = NULL';
				continue;
			}
			$sql_set[] = '%i = %s';
			$values[]  = $value;
		}
		$values[] = $id;
		$values[] = $col;
		$values[] = $from;
		$query    = 'UPDATE %i SET ' . implode( ', ', $sql_set ) . " WHERE id = %d AND status = 'open' AND %i = %s";

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $query is built from fixed placeholder fragments only (see above).
		$result = $wpdb->query( $wpdb->prepare( $query, $values ) );
		return 1 === $result;
	}

	/**
	 * Claim a scheduled reminder (or follow-up) for sending.
	 *
	 * @param int    $id   Reminder ID.
	 * @param string $kind 'reminder' or 'followup'.
	 * @return bool
	 */
	public function claim( $id, $kind = 'reminder' ) {
		global $wpdb;
		$prefix = 'followup' === $kind ? 'followup' : 'reminder';
		$extra  = array( $prefix . '_claimed_at' => $this->now() );
		if ( 'reminder' === $prefix ) {
			$won = $this->transition( $id, 'reminder', self::STATE_SCHEDULED, self::STATE_CLAIMED, $extra );
			if ( $won ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
				$wpdb->query( $wpdb->prepare( 'UPDATE %i SET reminder_attempts = reminder_attempts + 1 WHERE id = %d', $this->t( 'reminders' ), $id ) );
			}
			return $won;
		}
		return $this->transition( $id, 'followup', self::STATE_SCHEDULED, self::STATE_CLAIMED, $extra );
	}

	/**
	 * Mark claims older than $minutes as needing review (the send was interrupted).
	 *
	 * @param int $minutes Age in minutes.
	 * @return int[] Reminder IDs that were marked.
	 */
	public function mark_stale_claims( $minutes = 15 ) {
		global $wpdb;
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - $minutes * MINUTE_IN_SECONDS );
		$marked = array();
		foreach ( array( 'reminder', 'followup' ) as $kind ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
			$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE %i = %s AND %i < %s', $this->t( 'reminders' ), $kind . '_state', self::STATE_CLAIMED, $kind . '_claimed_at', $cutoff ) );
			foreach ( $ids as $id ) {
				if ( $this->transition_any_status( (int) $id, $kind, self::STATE_CLAIMED, self::STATE_NEEDS_REVIEW ) ) {
					$marked[] = (int) $id;
				}
			}
		}
		return $marked;
	}

	/**
	 * Finish a claimed send. Works even if the reminder was closed meanwhile, except that a
	 * closed reminder is never put back to "scheduled".
	 *
	 * @param int    $id   Reminder ID.
	 * @param string $kind 'reminder' or 'followup'.
	 * @param string $to   New state.
	 * @return bool
	 */
	public function transition_from_claimed( $id, $kind, $to ) {
		if ( self::STATE_SCHEDULED === $to ) {
			return $this->transition( $id, $kind, self::STATE_CLAIMED, $to );
		}
		return $this->transition_any_status( $id, $kind, self::STATE_CLAIMED, $to );
	}

	/**
	 * Like transition() but also for closed reminders.
	 *
	 * @param int    $id   Reminder ID.
	 * @param string $kind Kind.
	 * @param string $from From.
	 * @param string $to   To.
	 * @return bool
	 */
	private function transition_any_status( $id, $kind, $from, $to ) {
		global $wpdb;
		$col = 'followup' === $kind ? 'followup_state' : 'reminder_state';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		return 1 === $wpdb->query( $wpdb->prepare( 'UPDATE %i SET %i = %s, updated_at = %s WHERE id = %d AND %i = %s', $this->t( 'reminders' ), $col, $to, $this->now(), $id, $col, $from ) );
	}

	/**
	 * Close one item.
	 *
	 * @param int      $item_id          Item ID.
	 * @param string   $status           reordered|cancelled.
	 * @param string   $reason           Reason.
	 * @param int|null $reorder_order_id Order that replaced it.
	 * @return bool True if it was open and is now closed.
	 */
	public function close_item( $item_id, $status, $reason, $reorder_order_id = null ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$result = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET status = %s, close_reason = %s, reorder_order_id = NULLIF(%d, 0), closed_at = %s WHERE id = %d AND status = 'open'",
				$this->t( 'reminder_items' ),
				'reordered' === $status ? 'reordered' : 'cancelled',
				substr( (string) $reason, 0, 30 ),
				(int) $reorder_order_id,
				$this->now(),
				$item_id
			)
		);
		return 1 === $result;
	}

	/**
	 * Update quantity and due date of an open item.
	 *
	 * @param int    $item_id  Item ID.
	 * @param int    $quantity Quantity.
	 * @param string $due      Due date.
	 */
	public function update_item_quantity( $item_id, $quantity, $due ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$wpdb->update(
			$this->t( 'reminder_items' ),
			array(
				'quantity' => max( 1, (int) $quantity ),
				'due_at'   => $due,
			),
			array(
				'id'     => (int) $item_id,
				'status' => 'open',
			)
		);
	}

	/**
	 * Earliest due date of the reminder's open items, or null if none are open.
	 *
	 * @param int $reminder_id Reminder ID.
	 * @return string|null
	 */
	public function earliest_open_due( $reminder_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$due = $wpdb->get_var( $wpdb->prepare( "SELECT MIN(due_at) FROM %i WHERE reminder_id = %d AND status = 'open'", $this->t( 'reminder_items' ), $reminder_id ) );
		return $due ? $due : null;
	}

	/**
	 * Close the reminder if it has no open items left.
	 *
	 * @param int    $reminder_id Reminder ID.
	 * @param string $reason      Close reason.
	 * @return bool True if it was closed now.
	 */
	public function close_if_empty( $reminder_id, $reason ) {
		global $wpdb;
		if ( null !== $this->earliest_open_due( $reminder_id ) ) {
			return false;
		}
		// Unsent / scheduled send states become cancelled; sent, claimed and needs_review are kept as history.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$result = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET status = 'closed', close_reason = %s, updated_at = %s,
					reminder_state = IF(reminder_state IN ('none','scheduled'), 'cancelled', reminder_state),
					followup_state = IF(followup_state IN ('none','scheduled'), 'cancelled', followup_state)
				WHERE id = %d AND status = 'open'",
				$this->t( 'reminders' ),
				substr( (string) $reason, 0, 30 ),
				$this->now(),
				$reminder_id
			)
		);
		return 1 === $result;
	}

	/**
	 * Open items of a contact for given products, from orders placed before a date
	 * (used to detect "bought again").
	 *
	 * @param int    $contact_id   Contact ID.
	 * @param int[]  $product_ids  Parent product IDs.
	 * @param string $before       UTC datetime; only items from orders created before this.
	 * @param int    $exclude_order Order ID to exclude.
	 * @return object[]
	 */
	public function open_items_for_products( $contact_id, array $product_ids, $before, $exclude_order ) {
		global $wpdb;
		$product_ids = array_values( array_filter( array_map( 'absint', $product_ids ) ) );
		if ( ! $product_ids ) {
			return array();
		}
		$in = implode( ',', array_fill( 0, count( $product_ids ), '%d' ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $in holds %d placeholders only.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE contact_id = %d AND status = 'open' AND product_id IN ($in) AND order_id <> %d AND order_created_at < %s",
				array_merge( array( $this->t( 'reminder_items' ), $contact_id ), $product_ids, array( $exclude_order, $before ) )
			)
		);
		// phpcs:enable
		return $rows;
	}

	/**
	 * SQL for "a planned email has no pending or running background job", for reminders as r.
	 *
	 * @return array{0:string,1:array} Condition and its values.
	 */
	public static function missing_job_sql() {
		global $wpdb;
		$sql    = array();
		$values = array();
		foreach (
			array(
				'reminder_state' => Scheduler::HOOK_SEND,
				'followup_state' => Scheduler::HOOK_FOLLOWUP,
			) as $column => $hook
		) {
			$sql[]  = "( %i = 'scheduled' AND NOT EXISTS ( SELECT 1 FROM %i a WHERE a.hook = %s AND a.status IN ('pending','in-progress') AND a.args = CONCAT('[', r.id, ']') ) )";
			$values = array_merge( $values, array( $column, $wpdb->prefix . 'actionscheduler_actions', $hook ) );
		}
		return array( "r.status = 'open' AND ( " . implode( ' OR ', $sql ) . ' )', $values );
	}

	/**
	 * IDs of open reminders with a planned email (reminder or follow-up) that has no job.
	 *
	 * @param int $limit Most IDs, or 0 for all.
	 * @return int[]
	 */
	public function missing_job_ids( $limit = 0 ) {
		global $wpdb;
		list( $where, $values ) = self::missing_job_sql();
		$values                 = array_merge( array( $this->t( 'reminders' ) ), $values, array( $limit > 0 ? (int) $limit : PHP_INT_MAX ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $where is built from fixed fragments whose values are all placeholders.
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT r.id FROM %i r WHERE $where ORDER BY r.id LIMIT %d", $values ) ) );
	}

	/**
	 * IDs of open reminders whose sends may need planning or cancelling after a settings
	 * change: unsent live reminders, planned follow-ups, and sent reminders without one.
	 *
	 * @return int[]
	 */
	public function reconcile_ids() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE status = 'open' AND ( ( source = 'live' AND reminder_state IN ('none','scheduled') ) OR followup_state = 'scheduled' OR ( reminder_state = 'sent' AND followup_state = 'none' ) ) ORDER BY id", $this->t( 'reminders' ) ) ) );
	}

	/**
	 * Open reminders of a contact (for scheduling after consent is recorded).
	 *
	 * @param int $contact_id Contact ID.
	 * @return object[]
	 */
	public function open_for_contact( $contact_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE contact_id = %d AND status = 'open' ORDER BY due_at", $this->t( 'reminders' ), $contact_id ) );
	}
}
