<?php
/**
 * One customer: reminders, products, order history, details and coupon.
 *
 * @package AlmostOut
 */

namespace AlmostOut\Admin;

use AlmostOut\Domain\ContactStatus;
use AlmostOut\Product\RefillFields;
use AlmostOut\Repository\Contacts;
use AlmostOut\Repository\CustomerOrders;
use AlmostOut\Repository\DueList;

defined( 'ABSPATH' ) || exit;

/**
 * Opened from the customer's name on the Due for refill page.
 */
final class CustomerPage {

	const ACTION          = 'customer';
	const ORDERS_PER_PAGE = 10;

	const STATUS_TONES = array(
		'completed'  => 'success',
		'processing' => 'info',
		'on-hold'    => 'warning',
		'pending'    => 'warning',
		'failed'     => 'error',
	);

	/**
	 * URL of a customer's page.
	 *
	 * @param int $contact_id Contact ID.
	 * @return string
	 */
	public static function url( $contact_id ) {
		return add_query_arg(
			array(
				'page'    => DuePage::SLUG,
				'action'  => self::ACTION,
				'contact' => (int) $contact_id,
			),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * The customer page the current form was submitted from, or the given page.
	 *
	 * @param string $fallback URL used when the form was on another page.
	 * @return string
	 */
	public static function return_url( $fallback ) {
		$query = array();
		wp_parse_str( (string) wp_parse_url( (string) wp_get_referer(), PHP_URL_QUERY ), $query );
		return isset( $query['page'], $query['action'], $query['contact'] ) && DuePage::SLUG === $query['page'] && self::ACTION === $query['action']
			? self::url( absint( $query['contact'] ) )
			: $fallback;
	}

	/**
	 * Render the page.
	 *
	 * @param int $contact_id Contact ID.
	 */
	public static function render( $contact_id ) {
		$contact = ( new Contacts() )->find( (int) $contact_id );
		$name    = $contact ? trim( $contact->first_name . ' ' . $contact->last_name ) : '';
		if ( '' === $name ) {
			$name = $contact ? __( '(no name)', 'almostout' ) : __( 'Customer', 'almostout' );
		}
		$back = '<a href="' . esc_url( admin_url( 'admin.php?page=' . DuePage::SLUG ) ) . '">' . Ui::icon( 'left' ) . esc_html__( 'Back to Due for refill', 'almostout' ) . '</a>';
		Header::open( $name, null, null, $contact ? self::contact_status( $contact ) : '', 'ao-customer', $back );
		DuePage::print_flash();
		if ( ! $contact ) {
			echo Ui::notice( 'error', __( 'Customer not found.', 'almostout' ), false ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in notice().
			Header::close();
			return;
		}

		$orders = new CustomerOrders( $contact );
		$table  = new DueTable( (int) $contact->id );
		$table->prepare_items();

		self::render_figures( $orders, $table->items );
		?>
		<div class="almostout-columns">
			<div>
				<?php // The list lays out its rows by the width of this box. ?>
				<div class="ao-rows"><?php $table->display(); ?></div>
				<?php
				self::render_products( $orders, $table->open_items() );
				self::render_orders( $orders, (int) $contact->id );
				?>
			</div>
			<div>
				<?php
				self::render_details( $contact, $orders );
				CustomerCoupon::render( $contact );
				?>
			</div>
		</div>
		<?php
		Header::close();
	}

	/**
	 * Whether this customer can get reminders, for the header.
	 *
	 * @param object $contact Contact row.
	 * @return string
	 */
	private static function contact_status( $contact ) {
		if ( ContactStatus::is_unsubscribed( $contact ) ) {
			return Ui::badge( __( 'Unsubscribed', 'almostout' ), 'error' );
		}
		if ( ! ContactStatus::may_contact( $contact ) ) {
			return Ui::badge( __( 'No consent', 'almostout' ), 'warning', 'info' );
		}
		return ContactStatus::has_email( $contact )
			? Ui::badge( __( 'Can be emailed', 'almostout' ), 'success' )
			: Ui::badge( __( 'No email', 'almostout' ), 'neutral' );
	}

	/**
	 * Amounts per currency as escaped HTML.
	 *
	 * @param array<string,float> $amounts Amounts keyed by currency.
	 * @return string
	 */
	private static function money( array $amounts ) {
		$out = array();
		foreach ( $amounts ? $amounts : array( get_woocommerce_currency() => 0.0 ) as $currency => $amount ) {
			$out[] = wp_kses_post( wc_price( $amount, array( 'currency' => $currency ) ) );
		}
		return implode( ' + ', $out );
	}

	/**
	 * Key figures.
	 *
	 * @param CustomerOrders $orders    Orders.
	 * @param object[]       $reminders Open reminders, soonest first.
	 */
	private static function render_figures( CustomerOrders $orders, array $reminders ) {
		$paid  = $orders->paid();
		$spent = $orders->spent();
		$last  = $paid && $paid[0]->get_date_created() ? $paid[0]->get_date_created()->getTimestamp() : 0;
		$due   = $reminders ? strtotime( $reminders[0]->due_at . ' UTC' ) : 0;

		$average = $spent && 1 === count( $spent )
			/* translators: %s: amount */
			? sprintf( __( 'Average %s per order', 'almostout' ), self::money( array( key( $spent ) => reset( $spent ) / count( $paid ) ) ) )
			: esc_html__( 'After refunds', 'almostout' );
		$due_note = $due
			/* translators: %s: date */
			? sprintf( $due < time() ? __( 'Ran out about %s', 'almostout' ) : __( 'On %s', 'almostout' ), Ui::date( $reminders[0]->due_at ) )
			: __( 'No open reminder', 'almostout' );

		Ui::figures(
			array(
				array(
					'label' => __( 'Paid orders', 'almostout' ),
					'value' => esc_html( number_format_i18n( count( $paid ) ) . ( $orders->is_truncated() ? '+' : '' ) ),
					'note'  => $orders->is_truncated()
						/* translators: %d: number of orders */
						? esc_html( sprintf( __( 'Figures cover the latest %d orders', 'almostout' ), CustomerOrders::LIMIT ) )
						: esc_html__( 'Processing and completed', 'almostout' ),
				),
				array(
					'label' => __( 'Total spent', 'almostout' ),
					'value' => self::money( $spent ),
					'note'  => $average,
				),
				array(
					'label' => __( 'Time since last order', 'almostout' ),
					'value' => $last ? esc_html( human_time_diff( $last ) ) : '—',
					'note'  => $last ? esc_html( wp_date( get_option( 'date_format' ), $last ) ) : esc_html__( 'No paid orders', 'almostout' ),
				),
				array(
					'label' => $due && $due < time() ? __( 'Overdue by', 'almostout' ) : __( 'Next run-out in', 'almostout' ),
					'value' => $due ? esc_html( human_time_diff( $due ) ) : '—',
					'note'  => esc_html( $due_note ),
				),
			)
		);
	}

	/**
	 * Products the customer bought.
	 *
	 * @param CustomerOrders $orders Orders.
	 * @param object[]       $open   Open reminder items.
	 */
	private static function render_products( CustomerOrders $orders, array $open ) {
		$due = array();
		foreach ( $open as $item ) {
			$key = (int) $item->product_id . ':' . (int) $item->variation_id;
			if ( ! isset( $due[ $key ] ) || $item->due_at < $due[ $key ] ) {
				$due[ $key ] = $item->due_at;
			}
		}
		$products = $orders->products();
		?>
		<section class="almostout-box almostout-recent">
			<div class="almostout-box-head">
				<h2><?php esc_html_e( 'Products bought', 'almostout' ); ?></h2>
			</div>
			<?php if ( ! $products ) : ?>
				<p class="almostout-empty"><?php esc_html_e( 'No products in paid orders yet.', 'almostout' ); ?></p>
			<?php else : ?>
				<table class="ao-list" role="table">
					<thead role="rowgroup">
						<tr role="row">
							<th scope="col" role="columnheader"><?php esc_html_e( 'Product', 'almostout' ); ?></th>
							<th scope="col" role="columnheader"><?php esc_html_e( 'Bought', 'almostout' ); ?></th>
							<th scope="col" role="columnheader"><?php esc_html_e( 'Last bought', 'almostout' ); ?></th>
							<th scope="col" role="columnheader"><?php esc_html_e( 'Expected to run out', 'almostout' ); ?></th>
						</tr>
					</thead>
					<tbody role="rowgroup">
						<?php foreach ( $products as $row ) : ?>
							<?php
							$id      = $row['variation_id'] ? $row['variation_id'] : $row['product_id'];
							$product = $id ? wc_get_product( $id ) : null;
							$days    = $product ? RefillFields::for_product( $product ) : 0;
							$key     = $row['product_id'] . ':' . $row['variation_id'];
							if ( ! $product ) {
								$cycle = __( '(deleted product)', 'almostout' );
							} elseif ( $days ) {
								/* translators: %s: number of days one unit lasts */
								$cycle = sprintf( _n( '%s day per unit', '%s days per unit', $days, 'almostout' ), number_format_i18n( $days ) );
							} else {
								$cycle = __( 'No refill days set', 'almostout' );
							}
							$link = $product ? get_edit_post_link( $row['product_id'], 'raw' ) : '';
							/* translators: %s: number of units */
							$units = sprintf( _n( '%s unit', '%s units', $row['units'], 'almostout' ), number_format_i18n( $row['units'] ) );
							/* translators: %s: number of orders */
							$times = sprintf( _n( 'in %s order', 'in %s orders', $row['orders'], 'almostout' ), number_format_i18n( $row['orders'] ) );
							?>
							<tr role="row">
								<td role="cell" class="column-customer is-first">
									<strong>
										<?php if ( $link ) : ?>
											<a href="<?php echo esc_url( $link ); ?>"><?php echo esc_html( $row['name'] ); ?></a>
										<?php else : ?>
											<?php echo esc_html( $row['name'] ); ?>
										<?php endif; ?>
									</strong>
									<div class="almostout-muted"><?php echo esc_html( $cycle ); ?></div>
								</td>
								<td role="cell"><span class="ao-label"><?php esc_html_e( 'Bought', 'almostout' ); ?></span><div><?php echo esc_html( $units ); ?></div><div class="almostout-muted"><?php echo esc_html( $times ); ?></div></td>
								<td role="cell" class="almostout-nowrap"><span class="ao-label"><?php esc_html_e( 'Last bought', 'almostout' ); ?></span><?php echo esc_html( wp_date( get_option( 'date_format' ), $row['last'] ) ); ?></td>
								<td role="cell" class="almostout-nowrap"><span class="ao-label"><?php esc_html_e( 'Expected to run out', 'almostout' ); ?></span><?php echo esc_html( isset( $due[ $key ] ) ? Ui::date( $due[ $key ] ) : '—' ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * Order history, newest first.
	 *
	 * @param CustomerOrders $orders     Orders.
	 * @param int            $contact_id Contact ID.
	 */
	private static function render_orders( CustomerOrders $orders, $contact_id ) {
		$all   = $orders->all();
		$pages = max( 1, (int) ceil( count( $all ) / self::ORDERS_PER_PAGE ) );
		$page  = isset( $_GET['orders_page'] ) ? min( $pages, max( 1, absint( $_GET['orders_page'] ) ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only paging.
		$links = $pages > 1 ? paginate_links(
			array(
				'base'         => add_query_arg( 'orders_page', '%#%', self::url( $contact_id ) ),
				'format'       => '',
				'total'        => $pages,
				'current'      => $page,
				'add_fragment' => '#almostout-orders',
			)
		) : '';
		?>
		<section class="almostout-box almostout-recent" id="almostout-orders">
			<div class="almostout-box-head">
				<h2><?php esc_html_e( 'Order history', 'almostout' ); ?></h2>
			</div>
			<?php if ( ! $all ) : ?>
				<p class="almostout-empty"><?php esc_html_e( 'No orders found for this customer.', 'almostout' ); ?></p>
			<?php else : ?>
				<table class="ao-list" role="table">
					<thead role="rowgroup">
						<tr role="row">
							<th scope="col" role="columnheader"><?php esc_html_e( 'Order', 'almostout' ); ?></th>
							<th scope="col" role="columnheader"><?php esc_html_e( 'Products', 'almostout' ); ?></th>
							<th scope="col" role="columnheader"><?php esc_html_e( 'Status', 'almostout' ); ?></th>
							<th scope="col" role="columnheader"><?php esc_html_e( 'Total', 'almostout' ); ?></th>
						</tr>
					</thead>
					<tbody role="rowgroup">
						<?php
						foreach ( array_slice( $all, ( $page - 1 ) * self::ORDERS_PER_PAGE, self::ORDERS_PER_PAGE ) as $order ) {
							self::render_order( $order );
						}
						?>
					</tbody>
				</table>
				<?php if ( $links ) : ?>
					<nav class="almostout-pages" aria-label="<?php esc_attr_e( 'Order history pages', 'almostout' ); ?>"><?php echo wp_kses_post( $links ); ?></nav>
				<?php endif; ?>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * One row of the order history.
	 *
	 * @param \WC_Order $order Order.
	 */
	private static function render_order( $order ) {
		$status   = $order->get_status();
		$tone     = isset( self::STATUS_TONES[ $status ] ) ? self::STATUS_TONES[ $status ] : 'neutral';
		$created  = $order->get_date_created();
		$refunded = (float) $order->get_total_refunded();
		$lines    = array();
		foreach ( $order->get_items() as $item ) {
			$lines[] = esc_html(
				sprintf(
					/* translators: 1: product name, 2: quantity */
					_n( '%1$s · %2$s unit', '%1$s · %2$s units', (int) $item->get_quantity(), 'almostout' ),
					wp_strip_all_tags( $item->get_name() ),
					number_format_i18n( (int) $item->get_quantity() )
				)
			);
		}
		?>
		<tr role="row">
			<td role="cell" class="column-customer is-first">
				<strong><a href="<?php echo esc_url( $order->get_edit_order_url() ); ?>">
					<?php
					/* translators: %s: order number */
					echo esc_html( sprintf( __( 'Order #%s', 'almostout' ), $order->get_order_number() ) );
					?>
				</a></strong>
				<?php if ( $created ) : ?>
					<div class="almostout-muted"><?php echo esc_html( wp_date( get_option( 'date_format' ), $created->getTimestamp() ) ); ?></div>
				<?php endif; ?>
			</td>
			<td role="cell" class="column-products"><?php echo implode( '<br>', $lines ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above. ?></td>
			<td role="cell" class="column-email"><?php echo Ui::badge( wc_get_order_status_name( $status ), $tone ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in badge(). ?></td>
			<td role="cell" class="almostout-nowrap">
				<span class="ao-label"><?php esc_html_e( 'Total', 'almostout' ); ?></span>
				<div><?php echo wp_kses_post( wc_price( $order->get_total(), array( 'currency' => $order->get_currency() ) ) ); ?></div>
				<?php if ( $refunded > 0 ) : ?>
					<div class="almostout-muted">
						<?php
						/* translators: %s: amount */
						echo wp_kses_post( sprintf( __( '%s refunded', 'almostout' ), wc_price( $refunded, array( 'currency' => $order->get_currency() ) ) ) );
						?>
					</div>
				<?php endif; ?>
			</td>
		</tr>
		<?php
	}

	/**
	 * Contact details.
	 *
	 * @param object         $contact Contact row.
	 * @param CustomerOrders $orders  Orders; the address comes from the latest one.
	 */
	private static function render_details( $contact, CustomerOrders $orders ) {
		$latest  = $orders->all() ? $orders->all()[0] : null;
		$address = '';
		if ( $latest ) {
			$countries = WC()->countries->get_countries();
			$country   = $latest->get_billing_country();
			$address   = implode( ', ', array_filter( array( $latest->get_billing_address_1(), $latest->get_billing_address_2(), $latest->get_billing_city(), $latest->get_billing_postcode(), isset( $countries[ $country ] ) ? html_entity_decode( $countries[ $country ], ENT_QUOTES, 'UTF-8' ) : $country ) ) );
		}
		$user = $contact->customer_id ? get_userdata( (int) $contact->customer_id ) : null;
		$rows = array(
			__( 'Email', 'almostout' )           => ContactStatus::has_email( $contact ) ? '<a href="' . esc_url( 'mailto:' . $contact->email ) . '">' . esc_html( $contact->email ) . '</a>' : esc_html__( 'No email', 'almostout' ),
			__( 'Phone', 'almostout' )           => esc_html( $contact->phone ? $contact->phone : '—' ),
			__( 'Billing address', 'almostout' ) => esc_html( '' !== $address ? $address : '—' ),
			__( 'Account', 'almostout' )         => $user ? '<a href="' . esc_url( get_edit_user_link( $user->ID ) ) . '">' . esc_html( $user->user_login ) . '</a>' : esc_html__( 'Guest', 'almostout' ),
			__( 'Reminders', 'almostout' )       => esc_html( DueTable::consent_text( $contact ) ),
		);
		if ( 'manual' === $contact->consent_status && $contact->consent_note ) {
			$rows[ __( 'How they agreed', 'almostout' ) ] = esc_html( $contact->consent_note );
		}
		?>
		<section class="almostout-box">
			<h2><?php esc_html_e( 'Customer details', 'almostout' ); ?></h2>
			<dl class="almostout-details">
				<?php foreach ( $rows as $label => $value ) : ?>
					<div><dt><?php echo esc_html( $label ); ?></dt><dd><?php echo $value; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above. ?></dd></div>
				<?php endforeach; ?>
			</dl>
			<a class="button ao-wide" href="<?php echo esc_url( ManualConsent::form_url( (int) $contact->id, true ) ); ?>"><?php echo esc_html( ContactStatus::has_consent( $contact ) ? __( 'Update consent record', 'almostout' ) : __( 'Record consent', 'almostout' ) ); ?></a>
		</section>
		<?php
	}
}
