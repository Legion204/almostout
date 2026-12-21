<?php
/**
 * "Recent activity" table on the dashboard.
 *
 * @package AlmostOut
 */

namespace AlmostOut\Admin;

use AlmostOut\Repository\DueList;
use AlmostOut\Repository\Reminders;

defined( 'ABSPATH' ) || exit;

/**
 * The reminders that changed last. The full list and its actions are on the Due page.
 */
final class RecentActivity {

	const LIMIT = 5;

	/**
	 * Short status of a reminder.
	 *
	 * @param object $row Row from DueList::recent().
	 * @return string
	 */
	private static function status( $row ) {
		if ( 'open' !== $row->status ) {
			return Ui::badge( __( 'Reordered', 'almostout' ), 'success', 'cart' );
		}
		switch ( $row->reminder_state ) {
			case Reminders::STATE_SENT:
				return Reminders::STATE_NEEDS_REVIEW === $row->followup_state
					? Ui::badge( __( 'Follow-up needs review', 'almostout' ), 'warning' )
					: Ui::badge( __( 'Sent', 'almostout' ), 'success' );
			case Reminders::STATE_SCHEDULED:
				return Ui::badge( __( 'Reminder scheduled', 'almostout' ), 'info' );
			case Reminders::STATE_CLAIMED:
				return Ui::badge( __( 'Sending…', 'almostout' ), 'info' );
			case Reminders::STATE_NEEDS_REVIEW:
				return Ui::badge( __( 'Needs review', 'almostout' ), 'warning' );
			default:
				return Ui::badge( __( 'Not emailed', 'almostout' ), 'neutral' );
		}
	}

	/**
	 * Products as text, one per line.
	 *
	 * @param object[] $items Reminder items.
	 * @return string
	 */
	private static function products( array $items ) {
		$lines = array();
		foreach ( $items as $item ) {
			$product = wc_get_product( $item->variation_id ? (int) $item->variation_id : (int) $item->product_id );
			$name    = $product ? wp_strip_all_tags( $product->get_name() ) : __( '(deleted product)', 'almostout' );
			$lines[] = esc_html(
				sprintf(
					/* translators: 1: product name, 2: quantity */
					_n( '%1$s · %2$s unit', '%1$s · %2$s units', (int) $item->quantity, 'almostout' ),
					$name,
					number_format_i18n( (int) $item->quantity )
				)
			);
		}
		return implode( '<br>', $lines );
	}

	/**
	 * Render the card.
	 */
	public static function render() {
		$rows = ( new DueList() )->recent( self::LIMIT );
		?>
		<section class="almostout-box almostout-recent">
			<div class="almostout-box-head">
				<h2><?php echo Ui::icon( 'backup' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in icon(). ?><?php esc_html_e( 'Recent activity', 'almostout' ); ?></h2>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . DuePage::SLUG ) ); ?>"><?php esc_html_e( 'View all', 'almostout' ); ?> <span aria-hidden="true">→</span></a>
			</div>
			<?php if ( ! $rows ) : ?>
				<p class="almostout-empty"><?php esc_html_e( 'No customers here yet. Customers appear when their completed orders include products with refill days set.', 'almostout' ); ?></p>
			<?php else : ?>
				<div class="almostout-table-scroll">
				<table class="almostout-table">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( 'Customer', 'almostout' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Products', 'almostout' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Expected to run out', 'almostout' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Status', 'almostout' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $rows as $row ) : ?>
							<?php $name = trim( $row->first_name . ' ' . $row->last_name ); ?>
							<tr>
								<td class="almostout-table-name"><?php echo esc_html( '' !== $name ? $name : __( '(no name)', 'almostout' ) ); ?></td>
								<td><?php echo self::products( $row->items ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in products(). ?></td>
								<td class="almostout-nowrap"><?php echo esc_html( Ui::date( $row->due_at ) ); ?></td>
								<td><?php echo self::status( $row ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in badge(). ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				</div>
			<?php endif; ?>
		</section>
		<?php
	}
}
