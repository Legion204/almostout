<?php
/**
 * Dashboard: estimated ad savings and activity.
 *
 * @package AlmostOut
 */

namespace AlmostOut\Admin;

use AlmostOut\Domain\Savings;
use AlmostOut\Repository\Stats;
use AlmostOut\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Everything here is labelled as an estimate.
 */
final class Dashboard {

	const PERIODS = array( '30', '90', '365', 'all' );

	/**
	 * Period labels.
	 *
	 * @return array<string,string>
	 */
	private static function period_labels() {
		return array(
			'30'  => __( 'Last 30 days', 'almostout' ),
			'90'  => __( 'Last 90 days', 'almostout' ),
			'365' => __( 'Last 12 months', 'almostout' ),
			'all' => __( 'All time', 'almostout' ),
		);
	}

	/**
	 * UTC bounds for a period, by calendar days in the store timezone.
	 *
	 * @param string                  $period Period key.
	 * @param \DateTimeImmutable|null $now    Now (for tests).
	 * @return array{0:string|null,1:string} From (inclusive, null = all time), to (exclusive).
	 */
	public static function bounds( $period, $now = null ) {
		$tz    = wp_timezone();
		$utc   = new \DateTimeZone( 'UTC' );
		$now   = $now instanceof \DateTimeImmutable ? $now->setTimezone( $tz ) : new \DateTimeImmutable( 'now', $tz );
		$today = $now->setTime( 0, 0 );
		$to    = $today->modify( '+1 day' )->setTimezone( $utc )->format( 'Y-m-d H:i:s' );
		if ( 'all' === $period ) {
			return array( null, $to );
		}
		$days = in_array( $period, self::PERIODS, true ) ? (int) $period : 30;
		$from = $today->modify( '-' . ( $days - 1 ) . ' days' )->setTimezone( $utc )->format( 'Y-m-d H:i:s' );
		return array( $from, $to );
	}

	/**
	 * Figures and the estimate for a period.
	 *
	 * @param string $period Period key.
	 * @return array{stats:array,savings:array}
	 */
	public static function data( $period ) {
		list( $from, $to ) = self::bounds( $period );
		$stats             = ( new Stats() )->period( $from, $to, get_woocommerce_currency() );
		$savings           = Savings::calculate(
			array(
				'orders'            => $stats['orders'],
				'return_anyway_pct' => Settings::get( 'return_anyway_pct' ),
				'ad_cost'           => Settings::get( 'ad_cost' ),
				'discounts'         => $stats['discounts'],
				'emails'            => $stats['emails'] + $stats['followups'],
				'cost_per_email'    => Settings::get( 'cost_per_email' ),
				'whatsapp'          => $stats['whatsapp'],
				'cost_per_whatsapp' => Settings::get( 'cost_per_whatsapp' ),
			)
		);
		return array(
			'stats'   => $stats,
			'savings' => $savings,
		);
	}

	/**
	 * Money.
	 *
	 * @param float $amount Amount.
	 * @return string HTML from wc_price().
	 */
	private static function money( $amount ) {
		return wp_kses_post( wc_price( $amount ) );
	}

	/**
	 * Render.
	 */
	public function render() {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'almostout' ) );
		}
		$period = isset( $_GET['period'] ) ? sanitize_key( wp_unslash( $_GET['period'] ) ) : '30'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filter.
		$period = in_array( $period, self::PERIODS, true ) ? $period : '30';
		$data   = self::data( $period );
		$stats  = $data['stats'];
		$est    = $data['savings'];
		$pct    = (float) Settings::get( 'return_anyway_pct' );

		echo '<div class="wrap almostout"><h1>' . esc_html__( 'AlmostOut – Reorder Reminders', 'almostout' ) . '</h1>';
		Checklist::render();

		// Period links.
		$links = array();
		foreach ( self::period_labels() as $key => $label ) {
			$links[] = $key === $period
				? '<strong aria-current="page">' . esc_html( $label ) . '</strong>'
				: '<a href="' . esc_url( admin_url( 'admin.php?page=' . Menu::SLUG . '&period=' . $key ) ) . '">' . esc_html( $label ) . '</a>';
		}
		echo '<p class="almostout-periods">' . implode( ' | ', $links ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Each link escaped above.

		echo '<div class="almostout-box almostout-savings"><h2>' . esc_html__( 'Estimated ad savings', 'almostout' ) . '</h2>';
		if ( ! $est['has_estimate'] ) {
			echo '<p class="almostout-big">—</p><p>';
			printf(
				/* translators: %s: link to settings */
				esc_html__( 'Enter what an ad usually costs you per repeat order in %s to see an estimate. AlmostOut never guesses this number for you.', 'almostout' ),
				'<a href="' . esc_url( admin_url( 'admin.php?page=' . SettingsPage::SLUG ) ) . '">' . esc_html__( 'Settings', 'almostout' ) . '</a>'
			);
			echo '</p>';
		} else {
			$negative = $est['savings'] < 0;
			echo '<p class="almostout-big' . ( $negative ? ' is-negative' : '' ) . '">' . self::money( $est['savings'] ) . ' <span class="almostout-estimated">' . esc_html__( 'Estimated', 'almostout' ) . '</span></p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- money() is escaped.
			if ( $negative ) {
				echo '<p>' . esc_html__( 'This is negative: in this period the discounts and message costs were higher than the ad spend the reminders are estimated to have saved.', 'almostout' ) . '</p>';
			}
			?>
			<table class="widefat striped almostout-breakdown">
				<caption class="screen-reader-text"><?php esc_html_e( 'How the estimate is calculated', 'almostout' ); ?></caption>
				<tbody>
					<tr><th scope="row"><?php esc_html_e( 'Orders placed via a reminder', 'almostout' ); ?></th><td><?php echo esc_html( number_format_i18n( $stats['orders'] ) ); ?></td></tr>
					<tr><th scope="row">
						<?php
						/* translators: %s: percentage */
						echo esc_html( sprintf( __( 'Minus the %s%% you assume would have reordered anyway', 'almostout' ), number_format_i18n( $pct, 0 ) ) );
						?>
					</th><td><?php echo esc_html( number_format_i18n( $est['incremental_orders'], 1 ) ); ?></td></tr>
					<tr><th scope="row">
						<?php
						/* translators: %s: ad cost per order */
						printf( esc_html__( '× your ad cost per order (%s)', 'almostout' ), self::money( (float) Settings::get( 'ad_cost' ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- money() is escaped.
						?>
					</th><td><?php echo self::money( $est['ad_value'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- money() is escaped. ?></td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Minus AlmostOut coupon discounts', 'almostout' ); ?></th><td><?php echo self::money( -$est['discounts'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- money() is escaped. ?></td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Minus message costs', 'almostout' ); ?></th><td><?php echo self::money( -$est['message_costs'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- money() is escaped. ?></td></tr>
					<tr class="almostout-total"><th scope="row"><?php esc_html_e( 'Estimated ad savings', 'almostout' ); ?></th><td><?php echo self::money( $est['savings'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- money() is escaped. ?></td></tr>
				</tbody>
			</table>
			<?php
		}
		echo '<p class="almostout-muted">' . esc_html__( 'Estimated, not measured. It uses your own ad cost and your assumption about customers who would have come back anyway; change both in Settings. An order counts when the customer clicked a reminder link and ordered within 7 days in the same browser, or used an AlmostOut coupon. Cancelled and fully refunded orders are left out.', 'almostout' ) . '</p>';
		echo '</div>';

		$rows = array(
			array( __( 'Reminder emails sent', 'almostout' ), number_format_i18n( $stats['emails'] ) ),
			array( __( 'Follow-up emails sent', 'almostout' ), number_format_i18n( $stats['followups'] ) ),
			array( __( 'WhatsApp messages opened', 'almostout' ), number_format_i18n( $stats['whatsapp'] ) ),
			array( __( 'Reorder link clicks', 'almostout' ), number_format_i18n( $stats['clicks'] ) ),
			array( __( 'Orders placed via a reminder', 'almostout' ), number_format_i18n( $stats['orders'] ) ),
		);
		?>
		<div class="almostout-box">
			<h2><?php esc_html_e( 'Activity', 'almostout' ); ?></h2>
			<table class="widefat striped almostout-breakdown">
				<tbody>
					<?php foreach ( $rows as $row ) : ?>
						<tr><th scope="row"><?php echo esc_html( $row[0] ); ?></th><td><?php echo esc_html( $row[1] ); ?></td></tr>
					<?php endforeach; ?>
					<tr><th scope="row"><?php esc_html_e( 'Revenue from those orders, after refunds', 'almostout' ); ?></th><td><?php echo self::money( $stats['revenue'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- money() is escaped. ?></td></tr>
				</tbody>
			</table>
			<p class="almostout-muted"><?php esc_html_e( 'WhatsApp messages are counted when you open them; AlmostOut cannot see whether you sent them.', 'almostout' ); ?></p>
			<?php
			if ( $stats['other_currency_orders'] ) {
				echo '<p class="almostout-muted">' . esc_html(
					sprintf(
						/* translators: %d: number of orders */
						_n( '%d order in another currency is not included in the amounts.', '%d orders in other currencies are not included in the amounts.', $stats['other_currency_orders'], 'almostout' ),
						$stats['other_currency_orders']
					)
				) . '</p>';
			}
			?>
		</div>
		</div>
		<?php
	}
}
