<?php
/**
 * Queries for the "Due for refill" page.
 *
 * @package AlmostOut
 */

namespace AlmostOut\Repository;

use AlmostOut\Domain\ContactStatus;
use AlmostOut\Install;
use AlmostOut\Sender;
use AlmostOut\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Open reminders joined with their contact. "No email" and "no consent" are derived here, never stored.
 */
final class DueList {

	const VIEWS = array( 'all', 'ready', 'followup', 'not_emailed', 'needs_review', 'missing_job' );

	/**
	 * SQL for ContactStatus::can_email(): fixed fragments only, no values.
	 *
	 * @return string
	 */
	private static function can_email_sql() {
		$consent = "( c.consent_status <> 'none' AND c.consent_at IS NOT NULL AND ( c.unsubscribed_at IS NULL OR c.consent_at > c.unsubscribed_at ) )";
		$may     = ContactStatus::MODE_OPT_OUT === ContactStatus::mode() ? "( c.unsubscribed_at IS NULL OR $consent )" : $consent;
		return "( c.email IS NOT NULL AND c.email <> '' AND $may )";
	}

	/**
	 * WHERE clause and values for a view and search.
	 *
	 * @param string $view   View.
	 * @param string $search Search text.
	 * @return array{0:string,1:array}
	 */
	private function where( $view, $search ) {
		global $wpdb;
		$sql    = "r.status = 'open'";
		$values = array();
		$states = implode( ', ', array_fill( 0, count( Sender::manual_states() ), '%s' ) );

		switch ( $view ) {
			case 'ready': // The reminder can still be sent, automatically or by hand.
				$sql   .= " AND r.reminder_state IN ( $states ) AND " . self::can_email_sql();
				$values = Sender::manual_states();
				break;
			case 'not_emailed': // Not sent, and it cannot be: no email address, no consent or unsubscribed.
				$sql   .= " AND r.reminder_state IN ( $states ) AND NOT " . self::can_email_sql();
				$values = Sender::manual_states();
				break;
			case 'followup': // Reminded, ran out, not reordered, and the follow-up can still be sent.
				$sql     .= Settings::get( 'followup_enabled' ) ? '' : ' AND 1 = 0';
				$sql     .= " AND r.reminder_state = 'sent' AND r.followup_state IN ( $states ) AND r.due_at < %s AND " . self::can_email_sql();
				$values   = Sender::manual_states();
				$values[] = current_time( 'mysql', true );
				break;
			case 'needs_review':
				$sql .= " AND ( r.reminder_state = 'needs_review' OR r.followup_state = 'needs_review' )";
				break;
			case 'missing_job': // Planned, but nothing will send it. A change in the last minute may still be getting its job.
				list( $missing, $values ) = Reminders::missing_job_sql();
				$sql                     .= " AND $missing AND r.updated_at < %s";
				$values[]                 = gmdate( 'Y-m-d H:i:s', time() - MINUTE_IN_SECONDS );
				break;
		}

		$search = trim( (string) $search );
		if ( '' !== $search ) {
			$like   = '%' . $wpdb->esc_like( $search ) . '%';
			$sql   .= ' AND ( c.email LIKE %s OR c.first_name LIKE %s OR c.last_name LIKE %s OR CONCAT(c.first_name, \' \', c.last_name) LIKE %s OR c.phone LIKE %s';
			$values = array_merge( $values, array( $like, $like, $like, $like, $like ) );
			$digits = preg_replace( '/\D+/', '', $search );
			if ( strlen( $digits ) >= 4 ) {
				$sql     .= ' OR c.phone_normalized LIKE %s';
				$values[] = '%' . $wpdb->esc_like( ltrim( $digits, '0' ) ) . '%';
			}
			$sql     .= " OR EXISTS ( SELECT 1 FROM %i i INNER JOIN %i p ON p.ID IN ( i.product_id, i.variation_id ) WHERE i.reminder_id = r.id AND i.status = 'open' AND p.post_title LIKE %s ) )";
			$values[] = Install::table( 'reminder_items' );
			$values[] = $wpdb->posts;
			$values[] = $like;
		}
		return array( $sql, $values );
	}

	/**
	 * A page of open reminders.
	 *
	 * @param array $args view, search, contact (ID, 0 for all), orderby (due_at|customer), order (asc|desc), per_page, paged.
	 * @return array{rows:object[],total:int}
	 */
	public function query( array $args ) {
		global $wpdb;
		$args                   = wp_parse_args(
			$args,
			array(
				'view'     => 'all',
				'search'   => '',
				'contact'  => 0,
				'orderby'  => 'due_at',
				'order'    => 'asc',
				'per_page' => 20,
				'paged'    => 1,
			)
		);
		$view                   = in_array( $args['view'], self::VIEWS, true ) ? $args['view'] : 'all';
		list( $where, $values ) = $this->where( $view, $args['search'] );
		if ( $args['contact'] ) {
			$where   .= ' AND r.contact_id = %d';
			$values[] = (int) $args['contact'];
		}

		$dir    = 'desc' === strtolower( (string) $args['order'] ) ? 'DESC' : 'ASC';
		$order  = 'customer' === $args['orderby'] ? "c.first_name $dir, c.last_name $dir, r.id ASC" : "r.due_at $dir, r.id ASC";
		$limit  = max( 1, (int) $args['per_page'] );
		$offset = ( max( 1, (int) $args['paged'] ) - 1 ) * $limit;
		$tables = array( Install::table( 'reminders' ), Install::table( 'contacts' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $where is built in where() from fixed fragments whose values are all placeholders; $order is chosen from fixed strings.
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT r.*, c.email, c.first_name, c.last_name, c.phone, c.phone_normalized, c.consent_status, c.consent_at, c.unsubscribed_at FROM %i r INNER JOIN %i c ON c.id = r.contact_id WHERE $where ORDER BY $order LIMIT %d OFFSET %d",
				array_merge( $tables, $values, array( $limit, $offset ) )
			)
		);
		$total = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i r INNER JOIN %i c ON c.id = r.contact_id WHERE $where",
				array_merge( $tables, $values )
			)
		);
		// phpcs:enable

		return array(
			'rows'  => $rows ? $rows : array(),
			'total' => $total,
		);
	}

	/**
	 * Count for every view.
	 *
	 * @return array<string,int>
	 */
	public function counts() {
		$counts = array();
		foreach ( self::VIEWS as $view ) {
			$result          = $this->query(
				array(
					'view'     => $view,
					'per_page' => 1,
				)
			);
			$counts[ $view ] = $result['total'];
		}
		return $counts;
	}

	/**
	 * Customers who run out within the next days. Each customer counts once.
	 *
	 * @param int $days Days.
	 * @return int
	 */
	public function due_soon_customers( $days ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table; changes constantly.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT contact_id) FROM %i WHERE status = 'open' AND due_at >= %s AND due_at < %s",
				Install::table( 'reminders' ),
				current_time( 'mysql', true ),
				gmdate( 'Y-m-d H:i:s', time() + $days * DAY_IN_SECONDS )
			)
		);
	}

	/**
	 * When the next reminder email is planned, in UTC, or null if none is.
	 *
	 * @return string|null
	 */
	public function next_reminder_at() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table; changes constantly.
		return $wpdb->get_var( $wpdb->prepare( "SELECT MIN(remind_at) FROM %i WHERE status = 'open' AND reminder_state = 'scheduled'", Install::table( 'reminders' ) ) );
	}

	/**
	 * Reminders that changed last: open ones, and closed ones the customer reordered.
	 * Each row has its items (open, or reordered when the reminder is closed) in ->items.
	 *
	 * @param int $limit Rows.
	 * @return object[]
	 */
	public function recent( $limit ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom tables; changes constantly.
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT r.*, c.first_name, c.last_name FROM %i r INNER JOIN %i c ON c.id = r.contact_id
				WHERE r.status = 'open' OR EXISTS ( SELECT 1 FROM %i i WHERE i.reminder_id = r.id AND i.status = 'reordered' )
				ORDER BY r.updated_at DESC, r.id DESC LIMIT %d",
				Install::table( 'reminders' ),
				Install::table( 'contacts' ),
				Install::table( 'reminder_items' ),
				$limit
			)
		);

		$ids       = wp_list_pluck( $rows, 'id' );
		$open      = $this->items( $ids );
		$reordered = $this->items( $ids, 'reordered' );
		foreach ( $rows as $row ) {
			$items      = 'open' === $row->status ? $open : $reordered;
			$row->items = isset( $items[ (int) $row->id ] ) ? $items[ (int) $row->id ] : array();
		}
		return $rows;
	}

	/**
	 * Items for a set of reminders, grouped by reminder ID.
	 *
	 * @param int[]  $reminder_ids Reminder IDs.
	 * @param string $status       Item status.
	 * @return array<int,object[]>
	 */
	public function items( array $reminder_ids, $status = 'open' ) {
		global $wpdb;
		$reminder_ids = array_values( array_filter( array_map( 'absint', $reminder_ids ) ) );
		if ( ! $reminder_ids ) {
			return array();
		}
		$in = implode( ',', array_fill( 0, count( $reminder_ids ), '%d' ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $in holds %d placeholders only.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE status = %s AND reminder_id IN ($in) ORDER BY due_at, id",
				array_merge( array( Install::table( 'reminder_items' ), $status ), $reminder_ids )
			)
		);
		// phpcs:enable
		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row->reminder_id ][] = $row;
		}
		return $out;
	}
}
