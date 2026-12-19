<?php
/**
 * List table for the "Due for refill" page.
 *
 * @package AlmostOut
 */

namespace AlmostOut\Admin;

use AlmostOut\Domain\ContactStatus;
use AlmostOut\Repository\DueList;
use AlmostOut\Repository\Reminders;
use AlmostOut\Settings;
use Automattic\WooCommerce\Utilities\OrderUtil;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Customers with open refill reminders.
 */
class DueTable extends \WP_List_Table {

	const PER_PAGE = 20;

	/**
	 * Query.
	 *
	 * @var DueList
	 */
	private $list;

	/**
	 * Open items keyed by reminder ID.
	 *
	 * @var array<int,object[]>
	 */
	private $items_by_reminder = array();

	/**
	 * View counts.
	 *
	 * @var array<string,int>
	 */
	private $counts = array();

	/**
	 * Constructor.
	 */
	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'almostout-reminder',
				'plural'   => 'almostout-reminders',
				'ajax'     => false,
			)
		);
		$this->list = new DueList();
	}

	/**
	 * Current view.
	 *
	 * @return string
	 */
	private function view() {
		$view = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : 'all'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filter.
		return in_array( $view, DueList::VIEWS, true ) ? $view : 'all';
	}

	/**
	 * Columns.
	 *
	 * @return array
	 */
	public function get_columns() {
		return array(
			'customer' => __( 'Customer', 'almostout' ),
			'products' => __( 'Products', 'almostout' ),
			'due'      => __( 'Runs out around', 'almostout' ),
			'email'    => __( 'Email reminder', 'almostout' ),
			'whatsapp' => __( 'WhatsApp', 'almostout' ),
		);
	}

	/**
	 * Sortable columns.
	 *
	 * @return array
	 */
	protected function get_sortable_columns() {
		return array(
			'customer' => array( 'customer', false ),
			'due'      => array( 'due_at', false ),
		);
	}

	/**
	 * Primary column.
	 *
	 * @return string
	 */
	protected function get_default_primary_column_name() {
		return 'customer';
	}

	/**
	 * Load rows.
	 */
	public function prepare_items() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only list filters.
		$orderby = isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : 'due_at';
		$order   = isset( $_GET['order'] ) ? sanitize_key( wp_unslash( $_GET['order'] ) ) : 'asc';
		$search  = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		// phpcs:enable

		$result = $this->list->query(
			array(
				'view'     => $this->view(),
				'search'   => $search,
				'orderby'  => $orderby,
				'order'    => $order,
				'per_page' => self::PER_PAGE,
				'paged'    => $this->get_pagenum(),
			)
		);

		$this->items             = $result['rows'];
		$this->items_by_reminder = $this->list->items( wp_list_pluck( $this->items, 'id' ) );
		$this->counts            = $this->list->counts();
		$this->_column_headers   = array( $this->get_columns(), array(), $this->get_sortable_columns(), 'customer' );
		$this->set_pagination_args(
			array(
				'total_items' => $result['total'],
				'per_page'    => self::PER_PAGE,
			)
		);
	}

	/**
	 * View links.
	 *
	 * @return array
	 */
	protected function get_views() {
		$labels  = array(
			'all'          => __( 'All', 'almostout' ),
			'upcoming'     => __( 'Coming up', 'almostout' ),
			'overdue'      => __( 'Already due', 'almostout' ),
			'no_email'     => __( 'No email', 'almostout' ),
			'needs_review' => __( 'Needs review', 'almostout' ),
		);
		$current = $this->view();
		$views   = array();
		foreach ( $labels as $view => $label ) {
			$url            = 'all' === $view ? admin_url( 'admin.php?page=' . DuePage::SLUG ) : admin_url( 'admin.php?page=' . DuePage::SLUG . '&view=' . $view );
			$views[ $view ] = sprintf(
				'<a href="%1$s"%2$s>%3$s <span class="count">(%4$s)</span></a>',
				esc_url( $url ),
				$view === $current ? ' class="current" aria-current="page"' : '',
				esc_html( $label ),
				esc_html( number_format_i18n( isset( $this->counts[ $view ] ) ? $this->counts[ $view ] : 0 ) )
			);
		}
		return $views;
	}

	/**
	 * Empty state.
	 */
	public function no_items() {
		esc_html_e( 'No customers here yet. Customers appear when their completed orders include products with refill days set.', 'almostout' );
	}

	/**
	 * Human date in the store timezone.
	 *
	 * @param string $utc UTC datetime.
	 * @return string
	 */
	private static function date( $utc ) {
		return wp_date( get_option( 'date_format' ), strtotime( $utc . ' UTC' ) );
	}

	/**
	 * Consent status as text.
	 *
	 * @param object $contact Contact (or joined row).
	 * @return string
	 */
	public static function consent_text( $contact ) {
		switch ( ContactStatus::consent_label( $contact ) ) {
			case 'consent':
				return 'manual' === $contact->consent_status
					/* translators: %s: date */
					? sprintf( __( 'Agreed (recorded manually, %s)', 'almostout' ), self::date( $contact->consent_at ) )
					/* translators: %s: date */
					: sprintf( __( 'Agreed at checkout (%s)', 'almostout' ), self::date( $contact->consent_at ) );
			case 'unsubscribed':
				/* translators: %s: date */
				return sprintf( __( 'Unsubscribed (%s)', 'almostout' ), self::date( $contact->unsubscribed_at ) );
			case 'default':
				return __( 'Gets reminders unless they unsubscribe', 'almostout' );
			default:
				return __( 'Has not agreed to reminders', 'almostout' );
		}
	}

	/**
	 * Customer column.
	 *
	 * @param object $row Row.
	 * @return string
	 */
	protected function column_customer( $row ) {
		$name = trim( $row->first_name . ' ' . $row->last_name );
		$out  = '<strong>' . esc_html( '' !== $name ? $name : __( '(no name)', 'almostout' ) ) . '</strong><br>';
		$out .= ContactStatus::has_email( $row ) ? esc_html( $row->email ) : '<em>' . esc_html__( 'No email', 'almostout' ) . '</em>';
		$out .= $row->phone ? '<br>' . esc_html( $row->phone ) : '';
		$out .= '<br><span class="almostout-muted">' . esc_html( self::consent_text( $row ) ) . '</span>';
		return $out;
	}

	/**
	 * Row actions for the customer column.
	 *
	 * @param object $row         Row.
	 * @param string $column_name Column.
	 * @param string $primary     Primary column.
	 * @return string
	 */
	protected function handle_row_actions( $row, $column_name, $primary ) {
		if ( $column_name !== $primary ) {
			return '';
		}
		$label = ContactStatus::has_consent( $row ) ? __( 'Update consent record', 'almostout' ) : __( 'Record consent', 'almostout' );
		return $this->row_actions(
			array(
				'consent' => '<a href="' . esc_url( ManualConsent::form_url( (int) $row->contact_id ) ) . '">' . esc_html( $label ) . '</a>',
			)
		);
	}

	/**
	 * Products column.
	 *
	 * @param object $row Row.
	 * @return string
	 */
	protected function column_products( $row ) {
		$items = isset( $this->items_by_reminder[ (int) $row->id ] ) ? $this->items_by_reminder[ (int) $row->id ] : array();
		$lines = array();
		foreach ( $items as $item ) {
			$product = wc_get_product( $item->variation_id ? (int) $item->variation_id : (int) $item->product_id );
			$name    = $product ? $product->get_name() : __( '(deleted product)', 'almostout' );
			$order   = sprintf(
				'<a href="%1$s">#%2$d</a>',
				esc_url( OrderUtil::get_order_admin_edit_url( (int) $item->order_id ) ),
				(int) $item->order_id
			);
			/* translators: 1: product name, 2: quantity, 3: order link */
			$lines[] = sprintf( esc_html__( '%1$s × %2$d (order %3$s)', 'almostout' ), esc_html( wp_strip_all_tags( $name ) ), (int) $item->quantity, $order );
		}
		return implode( '<br>', $lines );
	}

	/**
	 * Due column.
	 *
	 * @param object $row Row.
	 * @return string
	 */
	protected function column_due( $row ) {
		$due  = strtotime( $row->due_at . ' UTC' );
		$diff = human_time_diff( $due, time() );
		/* translators: %s: time span, e.g. "3 days" */
		$rel = $due >= time() ? sprintf( __( 'in %s', 'almostout' ), $diff ) : sprintf( __( '%s ago', 'almostout' ), $diff );
		return esc_html( self::date( $row->due_at ) ) . '<br><span class="almostout-muted">' . esc_html( $rel ) . '</span>';
	}

	/**
	 * Email column: status plus "send now" buttons when a manual send is possible.
	 *
	 * @param object $row Row.
	 * @return string
	 */
	protected function column_email( $row ) {
		$buttons = trim( ManualSend::button( $row, 'reminder' ) . ' ' . ManualSend::button( $row, 'followup' ) );
		return $this->email_status( $row ) . ( '' !== $buttons ? '<br>' . $buttons : '' );
	}

	/**
	 * A status badge. The text carries the meaning; the colour only repeats it.
	 *
	 * @param string $text Text.
	 * @param string $tone success|info|warning|error|neutral.
	 * @return string
	 */
	private static function badge( $text, $tone ) {
		return '<span class="almostout-badge is-' . esc_attr( $tone ) . '">' . esc_html( $text ) . '</span>';
	}

	/**
	 * A muted detail line under a badge.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function detail( $text ) {
		return '<br><span class="almostout-muted">' . esc_html( $text ) . '</span>';
	}

	/**
	 * What happened to the email, or why none goes out.
	 *
	 * @param object $row Row.
	 * @return string
	 */
	private function email_status( $row ) {
		switch ( $row->reminder_state ) {
			case Reminders::STATE_SENT:
				/* translators: %s: date */
				$out = self::badge( sprintf( __( 'Sent %s', 'almostout' ), self::date( $row->reminder_sent_at ) ), 'success' );
				if ( Reminders::STATE_SENT === $row->followup_state ) {
					/* translators: %s: date */
					$out .= self::detail( sprintf( __( 'Follow-up sent %s', 'almostout' ), self::date( $row->followup_sent_at ) ) );
				} elseif ( Reminders::STATE_SCHEDULED === $row->followup_state ) {
					/* translators: %s: date */
					$out .= self::detail( sprintf( __( 'Follow-up planned for %s', 'almostout' ), self::date( $row->followup_at ) ) );
				} elseif ( Reminders::STATE_NEEDS_REVIEW === $row->followup_state ) {
					$out .= '<br>' . self::badge( __( 'Follow-up needs review', 'almostout' ), 'warning' ) . self::detail( __( 'Sending was interrupted. Did it arrive?', 'almostout' ) ) . '<br>' . Review::buttons( (int) $row->id, 'followup' );
				}
				return $out;
			case Reminders::STATE_SCHEDULED:
				/* translators: %s: date */
				return self::badge( sprintf( __( 'Planned for %s', 'almostout' ), self::date( $row->remind_at ) ), 'info' );
			case Reminders::STATE_CLAIMED:
				return self::badge( __( 'Sending…', 'almostout' ), 'info' );
			case Reminders::STATE_NEEDS_REVIEW:
				return self::badge( __( 'Needs review', 'almostout' ), 'warning' ) . self::detail( __( 'Sending was interrupted. It is not retried automatically, so the customer never gets two emails. Did it arrive?', 'almostout' ) ) . '<br>' . Review::buttons( (int) $row->id, 'reminder' );
			case Reminders::STATE_CANCELLED:
				return self::badge( __( 'Not sent', 'almostout' ), 'neutral' ) . self::detail( __( 'An interrupted send was checked and did not arrive.', 'almostout' ) );
			case Reminders::STATE_SKIPPED:
				return self::badge( __( 'Not sent', 'almostout' ), 'neutral' ) . self::detail( __( 'The products were out of stock, the customer could not be emailed, or the email was turned off.', 'almostout' ) );
		}

		$not_emailed = __( 'Not emailed', 'almostout' );
		if ( 'scan' === $row->source ) {
			return self::badge( $not_emailed, 'neutral' ) . self::detail( __( 'Found by the past-order scan', 'almostout' ) );
		}
		if ( ! ContactStatus::has_email( $row ) ) {
			return self::badge( $not_emailed, 'neutral' ) . self::detail( __( 'No email address', 'almostout' ) );
		}
		if ( ContactStatus::is_unsubscribed( $row ) ) {
			return self::badge( __( 'Unsubscribed', 'almostout' ), 'error' );
		}
		if ( ! ContactStatus::may_contact( $row ) ) {
			return self::badge( $not_emailed, 'neutral' ) . self::detail( __( 'Has not agreed to reminders', 'almostout' ) );
		}
		if ( ! Settings::get( 'auto_send' ) ) {
			return self::badge( __( 'Not sent yet', 'almostout' ), 'warning' ) . self::detail( __( 'Automatic emails are off', 'almostout' ) );
		}
		return self::badge( __( 'Already due', 'almostout' ), 'neutral' ) . self::detail( __( 'It was already due when consent was given, so it is not emailed.', 'almostout' ) );
	}

	/**
	 * WhatsApp column.
	 *
	 * @param object $row Row.
	 * @return string
	 */
	protected function column_whatsapp( $row ) {
		if ( ContactStatus::is_unsubscribed( $row ) ) {
			return '<span class="almostout-muted">' . esc_html__( 'Unsubscribed', 'almostout' ) . '</span>';
		}
		if ( empty( $row->phone_normalized ) ) {
			return '<span class="almostout-muted">' . esc_html__( 'No usable phone number', 'almostout' ) . '</span>';
		}
		if ( ! ContactStatus::can_whatsapp( $row ) ) {
			return '<span class="almostout-muted">' . esc_html__( 'Needs consent first', 'almostout' ) . '</span>';
		}
		$out = WhatsApp::button( (int) $row->id );
		if ( ! empty( $row->whatsapp_opened_at ) ) {
			/* translators: %s: date */
			$out .= '<br><span class="almostout-muted">' . esc_html( sprintf( __( 'Opened %s', 'almostout' ), self::date( $row->whatsapp_opened_at ) ) ) . '</span>';
		}
		return $out;
	}
}
