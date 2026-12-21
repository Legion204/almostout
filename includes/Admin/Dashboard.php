<?php
/**
 * Dashboard: setup, key figures, recent activity and the savings estimate.
 *
 * @package AlmostOut
 */

namespace AlmostOut\Admin;

use AlmostOut\Domain\Savings;
use AlmostOut\Repository\DueList;
use AlmostOut\Repository\Stats;
use AlmostOut\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Money saved is always labelled as an estimate.
 */
final class Dashboard {

	const PERIODS       = array( '30', '90', '365', 'all' );
	const DUE_SOON_DAYS = 7;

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
		$recent = self::data( '30' );
		$data   = '30' === $period ? $recent : self::data( $period );

		echo '<div class="wrap almostout">';
		Header::render( __( 'AlmostOut', 'almostout' ) );
		TestEmail::render_notice();
		Checklist::render();
		$this->render_key_figures( $recent );
		echo '<div class="almostout-columns">';
		RecentActivity::render();
		echo '<div class="almostout-side">';
		$this->render_quick_actions();
		$this->render_health();
		echo '</div></div>';
		$this->render_results( $period, $data );
		?>
		<div class="almostout-tip">
			<?php echo Ui::icon( 'info' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in icon(). ?>
			<p>
				<?php
				echo wp_kses(
					__( 'Customers are reminded <strong>about their supplies, not your store stock.</strong>', 'almostout' ),
					array( 'strong' => array() )
				);
				?>
			</p>
		</div>
		<?php
		echo '</div>';
	}

	/**
	 * The four key figures.
	 *
	 * @param array{stats:array,savings:array} $data Figures for the last 30 days.
	 */
	private function render_key_figures( array $data ) {
		$last_30 = __( 'in the last 30 days', 'almostout' );
		$est     = $data['savings'];
		$cards   = array(
			array(
				'icon'  => 'groups',
				'tone'  => 'accent',
				'label' => __( 'Due soon', 'almostout' ),
				'value' => esc_html( number_format_i18n( ( new DueList() )->due_soon_customers( self::DUE_SOON_DAYS ) ) ),
				/* translators: %d: number of days */
				'note'  => esc_html( sprintf( __( 'customers in the next %d days', 'almostout' ), self::DUE_SOON_DAYS ) ),
			),
			array(
				'icon'  => 'email',
				'tone'  => 'sky',
				'label' => __( 'Reminders sent', 'almostout' ),
				'value' => esc_html( number_format_i18n( $data['stats']['emails'] ) ),
				'note'  => esc_html( $last_30 ),
			),
			array(
				'icon'  => 'cart',
				'tone'  => 'lavender',
				'label' => __( 'Reorders attributed', 'almostout' ),
				'value' => esc_html( number_format_i18n( $data['stats']['orders'] ) ),
				'note'  => esc_html( $last_30 ),
			),
			array(
				'icon'  => 'money-alt',
				'tone'  => 'accent',
				'label' => __( 'Estimated ad savings', 'almostout' ),
				'value' => $est['has_estimate'] ? self::money( $est['savings'] ) . ' <span class="almostout-estimate-tag">' . esc_html__( 'Estimate', 'almostout' ) . '</span>' : '—',
				'note'  => $est['has_estimate'] ? esc_html( $last_30 ) : '<a href="' . esc_url( admin_url( 'admin.php?page=' . SettingsPage::SLUG . '#almostout-savings' ) ) . '">' . esc_html__( 'Enter your ad cost', 'almostout' ) . '</a>',
				'class' => $est['has_estimate'] && $est['savings'] < 0 ? 'is-negative' : '',
			),
		);
		?>
		<h2 class="screen-reader-text"><?php esc_html_e( 'Key figures', 'almostout' ); ?></h2>
		<dl class="almostout-kpis">
			<?php foreach ( $cards as $card ) : ?>
				<div class="almostout-kpi">
					<dt><span class="almostout-kpi-icon is-<?php echo esc_attr( $card['tone'] ); ?>"><?php echo Ui::icon( $card['icon'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in icon(). ?></span><?php echo esc_html( $card['label'] ); ?></dt>
					<dd class="almostout-kpi-value <?php echo esc_attr( isset( $card['class'] ) ? $card['class'] : '' ); ?>"><?php echo $card['value']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above. ?></dd>
					<dd class="almostout-muted"><?php echo $card['note']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above. ?></dd>
				</div>
			<?php endforeach; ?>
		</dl>
		<?php
	}

	/**
	 * Quick actions.
	 */
	private function render_quick_actions() {
		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- icon(), button() and scan_button() return escaped markup.
		?>
		<section class="almostout-box almostout-actions">
			<h2><?php echo Ui::icon( 'admin-tools' ); ?><?php esc_html_e( 'Quick actions', 'almostout' ); ?></h2>
			<a class="button button-primary" href="<?php echo esc_url( admin_url( 'admin.php?page=' . DuePage::SLUG ) ); ?>"><?php echo Ui::icon( 'groups' ); ?><?php esc_html_e( 'View customers due for refill', 'almostout' ); ?></a>
			<?php echo TestEmail::button( 'button', 'email' ); ?>
			<?php echo DuePage::scan_button( __( 'Scan past orders', 'almostout' ), 'button', 'update' ); ?>
		</section>
		<?php
		// phpcs:enable
	}

	/**
	 * One line of the health card.
	 *
	 * @param string $tone   success|warning.
	 * @param string $title  Title.
	 * @param string $detail Escaped detail HTML.
	 */
	private static function health_line( $tone, $title, $detail ) {
		echo '<div class="almostout-health is-' . esc_attr( $tone ) . '">' . Ui::icon( Ui::BADGE_ICONS[ $tone ] ) . '<div><strong>' . esc_html( $title ) . '</strong><p class="almostout-muted">' . $detail . '</p></div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon() is escaped, $detail is escaped by the caller.
	}

	/**
	 * Whether reminders are going out, and what needs attention.
	 */
	private function render_health() {
		$list = new DueList();
		echo '<section class="almostout-box"><h2>' . Ui::icon( 'shield' ) . esc_html__( 'Reminder health', 'almostout' ) . '</h2>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon() is escaped.

		if ( ! Checklist::reminder_email_enabled() ) {
			self::health_line(
				'warning',
				__( 'The reminder email is turned off', 'almostout' ),
				'<a href="' . esc_url( admin_url( 'admin.php?page=wc-settings&tab=email&section=almostout_reminder_email' ) ) . '">' . esc_html__( 'Open email settings', 'almostout' ) . '</a>'
			);
		} elseif ( ! Settings::get( 'auto_send' ) ) {
			self::health_line(
				'warning',
				__( 'Automatic emails are off', 'almostout' ),
				esc_html__( 'Send reminders yourself from the Due for refill page.', 'almostout' )
			);
		} else {
			$next = $list->next_reminder_at();
			if ( $next && strtotime( $next . ' UTC' ) < time() - HOUR_IN_SECONDS ) {
				self::health_line(
					'warning',
					__( 'Planned emails are running late', 'almostout' ),
					/* translators: %s: date */
					esc_html( sprintf( __( 'One was planned for %s. WordPress sends them in the background when your site gets visits.', 'almostout' ), Ui::date( $next ) ) )
				);
			} else {
				self::health_line(
					'success',
					__( 'Automatic emails are on', 'almostout' ),
					esc_html(
						$next
						? sprintf(
							/* translators: 1: date, 2: time */
							__( 'Next reminder: %1$s at %2$s', 'almostout' ),
							Ui::date( $next ),
							wp_date( get_option( 'time_format' ), strtotime( $next . ' UTC' ) )
						)
						: __( 'No reminders are scheduled right now.', 'almostout' )
					)
				);
			}
		}

		$review = $list->query(
			array(
				'view'     => 'needs_review',
				'per_page' => 1,
			)
		)['total'];
		if ( $review ) {
			self::health_line(
				'warning',
				/* translators: %s: number of reminders */
				sprintf( _n( '%s reminder needs review', '%s reminders need review', $review, 'almostout' ), number_format_i18n( $review ) ),
				'<a href="' . esc_url( admin_url( 'admin.php?page=' . DuePage::SLUG . '&view=needs_review' ) ) . '">' . esc_html__( 'Review now', 'almostout' ) . '</a>'
			);
		}
		echo '</section>';
	}

	/**
	 * Results for a chosen period: activity and how the estimate is worked out.
	 *
	 * @param string                           $period Period key.
	 * @param array{stats:array,savings:array} $data   Figures for the period.
	 */
	private function render_results( $period, array $data ) {
		$stats = $data['stats'];
		$est   = $data['savings'];
		$pct   = (float) Settings::get( 'return_anyway_pct' );
		$links = array();
		foreach ( self::period_labels() as $key => $label ) {
			$links[] = (string) $key === $period
				? '<strong aria-current="true">' . esc_html( $label ) . '</strong>'
				: '<a href="' . esc_url( admin_url( 'admin.php?page=' . Menu::SLUG . '&period=' . $key . '#almostout-results' ) ) . '">' . esc_html( $label ) . '</a>';
		}
		?>
		<section class="almostout-box" id="almostout-results">
			<div class="almostout-box-head">
				<h2><?php echo Ui::icon( 'chart-bar' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in icon(). ?><?php esc_html_e( 'Results and savings estimate', 'almostout' ); ?></h2>
				<p class="almostout-periods"><?php echo implode( ' | ', $links ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Each link escaped above. ?></p>
			</div>
			<div class="almostout-results">
				<?php $this->render_activity( $stats ); ?>
				<div>
		<?php
		if ( ! $est['has_estimate'] ) {
			echo '<p>';
			printf(
				/* translators: %s: link to settings */
				esc_html__( 'Enter what an ad usually costs you per repeat order in %s to see an estimate. AlmostOut never guesses this number for you.', 'almostout' ),
				'<a href="' . esc_url( admin_url( 'admin.php?page=' . SettingsPage::SLUG . '#almostout-savings' ) ) . '">' . esc_html__( 'Settings', 'almostout' ) . '</a>'
			);
			echo '</p>';
		} else {
			$negative = $est['savings'] < 0;
			if ( $negative ) {
				echo '<p>' . esc_html__( 'This is negative: in this period the discounts and message costs were higher than the ad spend the reminders are estimated to have saved.', 'almostout' ) . '</p>';
			}
			?>
			<table class="almostout-table almostout-breakdown">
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
					<tr class="almostout-total<?php echo $negative ? ' is-negative' : ''; ?>"><th scope="row"><?php esc_html_e( 'Estimated ad savings', 'almostout' ); ?></th><td><?php echo self::money( $est['savings'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- money() is escaped. ?></td></tr>
				</tbody>
			</table>
			<?php
		}
		echo '</div></div>';
		echo '<p class="almostout-muted">' . esc_html__( 'Estimated, not measured. It uses your own ad cost and your assumption about customers who would have come back anyway; change both in Settings. An order counts when the customer clicked a reminder link and ordered within 7 days in the same browser, or used an AlmostOut coupon. Cancelled and fully refunded orders are left out.', 'almostout' ) . '</p>';
		echo '</section>';
	}

	/**
	 * Activity figures for a period.
	 *
	 * @param array $stats Stats for the period.
	 */
	private function render_activity( $stats ) {
		$rows = array(
			array( __( 'Reminder emails sent', 'almostout' ), esc_html( number_format_i18n( $stats['emails'] ) ) ),
			array( __( 'Follow-up emails sent', 'almostout' ), esc_html( number_format_i18n( $stats['followups'] ) ) ),
			array( __( 'WhatsApp messages opened', 'almostout' ), esc_html( number_format_i18n( $stats['whatsapp'] ) ) ),
			array( __( 'Reorder link clicks', 'almostout' ), esc_html( number_format_i18n( $stats['clicks'] ) ) ),
			array( __( 'Orders placed via a reminder', 'almostout' ), esc_html( number_format_i18n( $stats['orders'] ) ) ),
			array( __( 'Revenue from those orders, after refunds', 'almostout' ), self::money( $stats['revenue'] ) ),
		);
		?>
		<div>
		<table class="almostout-table almostout-breakdown">
			<caption class="screen-reader-text"><?php esc_html_e( 'Activity', 'almostout' ); ?></caption>
			<tbody>
				<?php foreach ( $rows as $row ) : ?>
					<tr><th scope="row"><?php echo esc_html( $row[0] ); ?></th><td><?php echo $row[1]; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above. ?></td></tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<p class="almostout-muted">
			<?php
			esc_html_e( 'WhatsApp messages are counted when you open them; AlmostOut cannot see whether you sent them.', 'almostout' );
			if ( $stats['other_currency_orders'] ) {
				echo ' ' . esc_html(
					sprintf(
						/* translators: %d: number of orders */
						_n( '%d order in another currency is not included in the amounts.', '%d orders in other currencies are not included in the amounts.', $stats['other_currency_orders'], 'almostout' ),
						$stats['other_currency_orders']
					)
				);
			}
			?>
		</p>
		</div>
		<?php
	}
}
