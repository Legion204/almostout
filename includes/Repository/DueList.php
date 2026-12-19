<?php
/**
 * Queries for the "Due for refill" page.
 *
 * @package AlmostOut
 */

namespace AlmostOut\Repository;

use AlmostOut\Install;

defined( 'ABSPATH' ) || exit;

/**
 * Open reminders joined with their contact. "No email" and "no consent" are derived here, never stored.
 */
final class DueList {

	const VIEWS = array( 'all', 'upcoming', 'overdue', 'no_email', 'needs_review' );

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
		$now    = current_time( 'mysql', true );

		switch ( $view ) {
			case 'upcoming':
				$sql     .= ' AND r.due_at >= %s';
				$values[] = $now;
				break;
			case 'overdue':
				$sql     .= ' AND r.due_at < %s';
				$values[] = $now;
				break;
			case 'no_email':
				$sql .= ' AND c.email_hash IS NULL';
				break;
			case 'needs_review':
				$sql .= " AND ( r.reminder_state = 'needs_review' OR r.followup_state = 'needs_review' )";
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
			$sql .= ' )';
		}
		return array( $sql, $values );
	}

	/**
	 * A page of open reminders.
	 *
	 * @param array $args view, search, orderby (due_at|customer), order (asc|desc), per_page, paged.
	 * @return array{rows:object[],total:int}
	 */
	public function query( array $args ) {
		global $wpdb;
		$args                   = wp_parse_args(
			$args,
			array(
				'view'     => 'all',
				'search'   => '',
				'orderby'  => 'due_at',
				'order'    => 'asc',
				'per_page' => 20,
				'paged'    => 1,
			)
		);
		$view                   = in_array( $args['view'], self::VIEWS, true ) ? $args['view'] : 'all';
		list( $where, $values ) = $this->where( $view, $args['search'] );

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
	 * Open items for a set of reminders, grouped by reminder ID.
	 *
	 * @param int[] $reminder_ids Reminder IDs.
	 * @return array<int,object[]>
	 */
	public function items( array $reminder_ids ) {
		global $wpdb;
		$reminder_ids = array_values( array_filter( array_map( 'absint', $reminder_ids ) ) );
		if ( ! $reminder_ids ) {
			return array();
		}
		$in = implode( ',', array_fill( 0, count( $reminder_ids ), '%d' ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $in holds %d placeholders only.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE status = 'open' AND reminder_id IN ($in) ORDER BY due_at, id",
				array_merge( array( Install::table( 'reminder_items' ) ), $reminder_ids )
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
