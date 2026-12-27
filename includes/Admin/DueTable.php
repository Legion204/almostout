<?php
/**
 * List table for the "Due for refill" page.
 *
 * @package AlmostOut
 */

namespace AlmostOut\Admin;

use AlmostOut\Domain\ContactStatus;
use AlmostOut\Product\RefillFields;
use AlmostOut\Repository\DueList;
use AlmostOut\Repository\Reminders;
use AlmostOut\Sender;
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
	 * Contact ID when the table shows one customer (on their page), or 0 for the full list.
	 *
	 * @var int
	 */
	private $contact_id;

	/**
	 * Constructor.
	 *
	 * @param int $contact_id Show only this contact's reminders.
	 */
	public function __construct( $contact_id = 0 ) {
		$this->contact_id = (int) $contact_id;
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
		$columns = array(
			'customer' => __( 'Customer', 'almostout' ),
			'products' => __( 'Products & cycle', 'almostout' ),
			'due'      => __( 'Expected run-out', 'almostout' ),
			'email'    => __( 'Email status / reason', 'almostout' ),
			'actions'  => __( 'Actions', 'almostout' ),
		);
		if ( $this->contact_id ) {
			unset( $columns['customer'] );
		}
		return $columns;
	}

	/**
	 * Sortable columns.
	 *
	 * @return array
	 */
	protected function get_sortable_columns() {
		if ( $this->contact_id ) {
			return array();
		}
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
		return $this->contact_id ? 'products' : 'customer';
	}

	/**
	 * Load rows.
	 */
	public function prepare_items() {
		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns(), $this->get_default_primary_column_name() );
		if ( $this->contact_id ) {
			$this->items             = $this->list->query(
				array(
					'contact'  => $this->contact_id,
					'per_page' => 100,
				)
			)['rows'];
			$this->items_by_reminder = $this->list->items( wp_list_pluck( $this->items, 'id' ) );
			return;
		}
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
		$this->set_pagination_args(
			array(
				'total_items' => $result['total'],
				'per_page'    => self::PER_PAGE,
			)
		);
	}

	/**
	 * Open items of the loaded reminders.
	 *
	 * @return object[]
	 */
	public function open_items() {
		return $this->items_by_reminder ? array_merge( ...array_values( $this->items_by_reminder ) ) : array();
	}

	/**
	 * Filter tabs and search. The filter and the search text are kept together.
	 */
	public function render_toolbar() {
		$labels  = array(
			'all'          => __( 'All due', 'almostout' ),
			'ready'        => __( 'Ready to email', 'almostout' ),
			'followup'     => __( 'Follow-up due', 'almostout' ),
			'not_emailed'  => __( 'Not emailed', 'almostout' ),
			'needs_review' => __( 'Needs review', 'almostout' ),
			'missing_job'  => __( 'Missing job', 'almostout' ),
		);
		$current = $this->view();
		$search  = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filter.
		foreach ( array( 'needs_review', 'missing_job' ) as $rare ) {
			if ( ! $this->counts[ $rare ] && $rare !== $current ) {
				unset( $labels[ $rare ] ); // Only shown when there is something to do.
			}
		}
		?>
		<div class="almostout-box almostout-toolbar">
			<nav class="almostout-filters" aria-label="<?php esc_attr_e( 'Filter due customers', 'almostout' ); ?>">
				<?php
				foreach ( $labels as $view => $label ) {
					$args = array( 'page' => DuePage::SLUG );
					if ( 'all' !== $view ) {
						$args['view'] = $view;
					}
					if ( '' !== $search ) {
						$args['s'] = rawurlencode( $search );
					}
					printf(
						'<a href="%1$s"%2$s>%3$s (%4$s)</a>',
						esc_url( add_query_arg( $args, admin_url( 'admin.php' ) ) ),
						$view === $current ? ' aria-current="page"' : '',
						esc_html( $label ),
						esc_html( number_format_i18n( $this->counts[ $view ] ) )
					);
				}
				?>
			</nav>
			<form method="get" class="almostout-search" role="search">
				<input type="hidden" name="page" value="<?php echo esc_attr( DuePage::SLUG ); ?>">
				<?php if ( 'all' !== $current ) : ?>
					<input type="hidden" name="view" value="<?php echo esc_attr( $current ); ?>">
				<?php endif; ?>
				<label class="screen-reader-text" for="almostout-search-input"><?php esc_html_e( 'Search customer or product', 'almostout' ); ?></label>
				<input type="search" id="almostout-search-input" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php esc_attr_e( 'Search customer or product…', 'almostout' ); ?>">
				<button type="submit"><?php echo Ui::icon( 'search' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in icon(). ?><span class="screen-reader-text"><?php esc_html_e( 'Search', 'almostout' ); ?></span></button>
			</form>
		</div>
		<?php
	}

	/**
	 * Table classes: automatic column widths and no stripes.
	 *
	 * @return string[]
	 */
	protected function get_table_classes() {
		return array( 'widefat', $this->_args['plural'] );
	}

	/**
	 * Print the table in a card, with page links below only when there is more than one page.
	 */
	public function display() {
		if ( ! $this->contact_id ) {
			$this->screen->render_screen_reader_content( 'heading_list' );
		}
		?>
		<div class="almostout-box almostout-due<?php echo $this->contact_id ? ' almostout-recent' : ''; ?>">
			<?php if ( $this->contact_id ) : ?>
				<div class="almostout-box-head">
					<h2><?php echo Ui::icon( 'bell' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in icon(). ?><?php esc_html_e( 'Open refill reminders', 'almostout' ); ?></h2>
				</div>
			<?php endif; ?>
			<table class="wp-list-table <?php echo esc_attr( implode( ' ', $this->get_table_classes() ) ); ?>">
				<thead><tr><?php $this->print_column_headers(); ?></tr></thead>
				<tbody id="the-list"><?php $this->display_rows_or_placeholder(); ?></tbody>
			</table>
		</div>
		<?php
		if ( $this->get_pagination_arg( 'total_pages' ) > 1 ) {
			$this->display_tablenav( 'bottom' );
		}
	}

	/**
	 * A row, followed by its hidden consent form when the customer has not agreed yet.
	 *
	 * @param object $row Row.
	 */
	public function single_row( $row ) {
		parent::single_row( $row );
		if ( self::needs_consent( $row ) ) {
			// "inline-edit-row" is WordPress's class for a full-width form row; it keeps the small-screen table layout off it.
			echo '<tr id="' . esc_attr( self::drawer_id( $row ) ) . '" class="inline-edit-row almostout-drawer" hidden><td colspan="' . (int) $this->get_column_count() . '">';
			echo ManualConsent::inline_form( $row ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in inline_form().
			echo '</td></tr>';
		}
	}

	/**
	 * Whether recording consent is what this customer needs before they can be contacted.
	 *
	 * @param object $row Row.
	 * @return bool
	 */
	private static function needs_consent( $row ) {
		return 'no_consent' === ContactStatus::consent_label( $row ) && ( ContactStatus::has_email( $row ) || ! empty( $row->phone_normalized ) );
	}

	/**
	 * ID of a row's consent form.
	 *
	 * @param object $row Row.
	 * @return string
	 */
	private static function drawer_id( $row ) {
		return 'almostout-consent-' . (int) $row->id;
	}

	/**
	 * Empty state.
	 */
	public function no_items() {
		if ( $this->contact_id ) {
			esc_html_e( 'No open reminders. The next one starts when an order with refill days is completed.', 'almostout' );
			return;
		}
		if ( 'all' !== $this->view() || ! empty( $_GET['s'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filter.
			esc_html_e( 'No customers match this filter or search.', 'almostout' );
			return;
		}
		esc_html_e( 'No customers here yet. Customers appear when their completed orders include products with refill days set.', 'almostout' );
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
					? sprintf( __( 'Agreed (recorded manually, %s)', 'almostout' ), Ui::date( $contact->consent_at ) )
					/* translators: %s: date */
					: sprintf( __( 'Agreed at checkout (%s)', 'almostout' ), Ui::date( $contact->consent_at ) );
			case 'unsubscribed':
				/* translators: %s: date */
				return sprintf( __( 'Unsubscribed (%s)', 'almostout' ), Ui::date( $contact->unsubscribed_at ) );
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
		if ( ContactStatus::has_email( $row ) ) {
			$reach = $row->email;
		} elseif ( $row->phone ) {
			/* translators: %s: phone number */
			$reach = sprintf( __( 'No email · %s', 'almostout' ), $row->phone );
		} else {
			$reach = __( 'No email or phone', 'almostout' );
		}
		return '<strong><a href="' . esc_url( CustomerPage::url( (int) $row->contact_id ) ) . '">' . esc_html( '' !== $name ? $name : __( '(no name)', 'almostout' ) ) . '</a></strong>' . self::detail( $reach );
	}

	/**
	 * Consent link under the customer, and the button that expands the row on small screens.
	 * Customers who still need consent get a button in the Actions column instead, and the
	 * customer page has its own consent button.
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
		if ( $this->contact_id || self::needs_consent( $row ) ) {
			return '<button type="button" class="toggle-row"><span class="screen-reader-text">' . esc_html__( 'Show more details', 'almostout' ) . '</span></button>';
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
		$out   = '';
		foreach ( $items as $item ) {
			$product = wc_get_product( $item->variation_id ? (int) $item->variation_id : (int) $item->product_id );
			$name    = $product ? wp_strip_all_tags( $product->get_name() ) : __( '(deleted product)', 'almostout' );
			$days    = $product ? RefillFields::for_product( $product ) : 0;
			$out    .= '<div class="almostout-product">' . esc_html(
				sprintf(
					/* translators: 1: product name, 2: quantity */
					_n( '%1$s · %2$s unit', '%1$s · %2$s units', (int) $item->quantity, 'almostout' ),
					$name,
					number_format_i18n( (int) $item->quantity )
				)
			);
			$out .= '<br><span class="almostout-muted"><a href="' . esc_url( OrderUtil::get_order_admin_edit_url( (int) $item->order_id ) ) . '">';
			/* translators: %d: order number */
			$out .= esc_html( sprintf( __( 'Order #%d', 'almostout' ), (int) $item->order_id ) ) . '</a>';
			if ( $days ) {
				/* translators: %s: number of days one unit lasts */
				$out .= ' · ' . esc_html( sprintf( _n( '%s day per unit', '%s days per unit', $days, 'almostout' ), number_format_i18n( $days ) ) );
			}
			$out .= '</span></div>';
		}
		return $out;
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
		$out  = '<span class="almostout-nowrap">' . esc_html( Ui::date( $row->due_at ) ) . '</span>';
		if ( $due >= time() ) {
			/* translators: %s: time span, e.g. "3 days" */
			return $out . self::detail( sprintf( __( 'in %s', 'almostout' ), $diff ) );
		}
		/* translators: %s: time span, e.g. "3 days" */
		return $out . '<br><span class="almostout-muted is-overdue">' . esc_html( sprintf( __( '%s overdue', 'almostout' ), $diff ) ) . '</span>';
	}

	/**
	 * A muted detail line.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function detail( $text ) {
		return '<br><span class="almostout-muted">' . esc_html( $text ) . '</span>';
	}

	/**
	 * Email column: what happened to the email, or why none goes out.
	 *
	 * @param object $row Row.
	 * @return string
	 */
	protected function column_email( $row ) {
		$unsent = in_array( $row->reminder_state, Sender::manual_states(), true );
		if ( $unsent && ! ContactStatus::can_email( $row ) ) {
			return self::blocked_status( $row );
		}
		switch ( $row->reminder_state ) {
			case Reminders::STATE_SENT:
				return self::sent_status( $row );
			case Reminders::STATE_SCHEDULED:
				return Ui::badge( __( 'Reminder scheduled', 'almostout' ), 'info' ) . self::detail(
					strtotime( $row->remind_at . ' UTC' ) < time() - HOUR_IN_SECONDS
						/* translators: %s: date */
						? sprintf( __( 'Running late, planned for %s', 'almostout' ), Ui::date( $row->remind_at ) )
						/* translators: %s: date */
						: sprintf( __( 'Auto-send %s', 'almostout' ), Ui::date( $row->remind_at ) )
				);
			case Reminders::STATE_CLAIMED:
				return Ui::badge( __( 'Sending…', 'almostout' ), 'info' );
			case Reminders::STATE_NEEDS_REVIEW:
				return Ui::badge( __( 'Needs review', 'almostout' ), 'warning' ) . self::detail( __( 'Sending was interrupted. It is not retried automatically, so the customer never gets two emails. Did it arrive?', 'almostout' ) );
			case Reminders::STATE_CANCELLED:
				return Ui::badge( __( 'Not sent', 'almostout' ), 'neutral' ) . self::detail( __( 'An interrupted send was checked and did not arrive.', 'almostout' ) );
			case Reminders::STATE_SKIPPED:
				return Ui::badge( __( 'Not sent', 'almostout' ), 'neutral' ) . self::detail( __( 'The products were out of stock, the customer could not be emailed, or the email was turned off.', 'almostout' ) );
		}

		if ( 'scan' === $row->source ) {
			$why = __( 'Found by the past-order scan, not emailed automatically', 'almostout' );
		} elseif ( ! Settings::get( 'auto_send' ) ) {
			$why = __( 'Automatic emails are off', 'almostout' );
		} else {
			$why = __( 'Not emailed automatically because it was already due', 'almostout' );
		}
		return Ui::badge( __( 'Ready to email', 'almostout' ), 'info', 'email' ) . self::detail( $why );
	}

	/**
	 * Status when the reminder was sent.
	 *
	 * @param object $row Row.
	 * @return string
	 */
	private static function sent_status( $row ) {
		/* translators: %s: date */
		$sent = sprintf( __( 'Reminder sent %s', 'almostout' ), Ui::date( $row->reminder_sent_at ) );
		if ( Reminders::STATE_NEEDS_REVIEW === $row->followup_state ) {
			return Ui::badge( __( 'Follow-up needs review', 'almostout' ), 'warning' ) . self::detail( __( 'Sending was interrupted. Did it arrive?', 'almostout' ) );
		}
		if ( Reminders::STATE_SENT === $row->followup_state ) {
			/* translators: %s: date */
			return Ui::badge( __( 'Follow-up sent', 'almostout' ), 'success' ) . self::detail( $sent ) . self::detail( sprintf( __( 'Follow-up sent %s', 'almostout' ), Ui::date( $row->followup_sent_at ) ) );
		}
		$planned = Reminders::STATE_SCHEDULED === $row->followup_state
			/* translators: %s: date */
			? self::detail( sprintf( __( 'Follow-up planned for %s', 'almostout' ), Ui::date( $row->followup_at ) ) )
			: '';
		if ( strtotime( $row->due_at . ' UTC' ) < time() && null === Sender::manual_block_reason( $row, $row, 'followup' ) ) {
			/* translators: %s: "Reminder sent" and the date */
			return Ui::badge( __( 'Follow-up due', 'almostout' ), 'warning', 'tag' ) . self::detail( sprintf( __( '%s · not reordered', 'almostout' ), $sent ) ) . $planned;
		}
		return Ui::badge( __( 'Sent', 'almostout' ), 'success' ) . self::detail( $sent ) . $planned;
	}

	/**
	 * Status when the customer cannot be emailed.
	 *
	 * @param object $row Row.
	 * @return string
	 */
	private static function blocked_status( $row ) {
		if ( ContactStatus::is_unsubscribed( $row ) ) {
			/* translators: %s: date */
			return Ui::badge( __( 'Unsubscribed', 'almostout' ), 'error' ) . self::detail( sprintf( __( 'On %s · no longer emailed', 'almostout' ), Ui::date( $row->unsubscribed_at ) ) );
		}
		if ( ! ContactStatus::has_email( $row ) ) {
			$phone = empty( $row->phone_normalized ) ? __( 'No usable phone number either', 'almostout' ) : __( 'Phone only', 'almostout' );
			/* translators: %s: "Phone only" or "No usable phone number either" */
			return Ui::badge( __( 'No email', 'almostout' ), 'neutral', 'email' ) . self::detail( 'scan' === $row->source ? sprintf( __( 'Past-order scan · %s', 'almostout' ), $phone ) : $phone );
		}
		return Ui::badge( __( 'No consent', 'almostout' ), 'warning', 'info' ) . self::detail( __( 'Has not agreed to reminders', 'almostout' ) );
	}

	/**
	 * Actions column: only what is possible for this customer now.
	 *
	 * @param object $row Row.
	 * @return string
	 */
	protected function column_actions( $row ) {
		$buttons = ManualSend::button( $row, 'reminder' ) . ManualSend::button( $row, 'followup' );
		foreach ( array( 'reminder', 'followup' ) as $kind ) {
			if ( Reminders::STATE_NEEDS_REVIEW === $row->{$kind . '_state'} ) {
				$buttons .= Review::buttons( (int) $row->id, $kind );
			}
		}
		if ( self::needs_consent( $row ) ) {
			$buttons .= '<a class="button button-small" href="' . esc_url( ManualConsent::form_url( (int) $row->contact_id ) ) . '" data-almostout-drawer="' . esc_attr( self::drawer_id( $row ) ) . '">' . esc_html__( 'Record consent', 'almostout' ) . '</a>';
		}

		$note = '';
		if ( ContactStatus::can_whatsapp( $row ) ) {
			$buttons .= WhatsApp::button( (int) $row->id, ! ContactStatus::has_email( $row ) );
			if ( ! empty( $row->whatsapp_opened_at ) ) {
				/* translators: %s: date */
				$note = sprintf( __( 'WhatsApp opened %s', 'almostout' ), Ui::date( $row->whatsapp_opened_at ) );
			}
		} elseif ( ContactStatus::is_unsubscribed( $row ) ) {
			// After a send the badge says "Sent", so say here why nothing more is possible.
			$note = Reminders::STATE_SENT === $row->reminder_state ? __( 'Unsubscribed', 'almostout' ) : __( 'Blocked', 'almostout' );
		} elseif ( ! empty( $row->phone_normalized ) ) {
			$note = __( 'WhatsApp needs consent first', 'almostout' );
		} elseif ( '' === $buttons ) {
			$note = __( 'No way to reach this customer', 'almostout' );
			if ( ContactStatus::has_email( $row ) ) {
				$note = __( 'No usable phone number for WhatsApp', 'almostout' );
			}
		}
		return ( '' !== $buttons ? '<div class="almostout-row-buttons">' . $buttons . '</div>' : '' )
			. ( '' !== $note ? '<span class="almostout-muted">' . esc_html( $note ) . '</span>' : '' );
	}
}
