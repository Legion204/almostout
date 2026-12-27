<?php
/**
 * Dashboard: setup, key figures, recent activity and the acquisition savings estimate.
 *
 * @package AlmostOut
 */

namespace AlmostOut\Admin;

use AlmostOut\Domain\Savings;
use AlmostOut\Repository\DueList;
use AlmostOut\Repository\Stats;
use AlmostOut\Scheduler;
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
	 * Name of the estimate.
	 *
	 * @return string
	 */
	private static function metric() {
		return __( 'Estimated net acquisition savings', 'almostout' );
	}

	/**
	 * The formula in words.
	 *
	 * @return string
	 */
	public static function formula() {
		return __( 'Estimated net acquisition savings = (reminder-attributed orders × (1 − organic reorder rate) × average customer acquisition cost) − redeemed coupon discounts − messaging costs', 'almostout' );
	}

	/**
	 * Link to the figures behind the estimate.
	 *
	 * @param string $text Link text.
	 * @return string Escaped HTML.
	 */
	private static function savings_link( $text ) {
		return '<a href="' . esc_url( admin_url( 'admin.php?page=' . SettingsPage::SLUG . '#almostout-savings' ) ) . '">' . esc_html( $text ) . '</a>';
	}

	/**
	 * A tag next to an estimated amount.
	 *
	 * @return string Escaped HTML.
	 */
	private static function estimate_tag() {
		return ' <span class="almostout-estimate-tag">' . esc_html__( 'Estimate', 'almostout' ) . '</span>';
	}

	/**
	 * A number of orders; estimates can be fractions.
	 *
	 * @param float $orders Orders.
	 * @return string
	 */
	private static function orders( $orders ) {
		return number_format_i18n( $orders, floor( $orders ) === (float) $orders ? 0 : 2 );
	}

	/**
	 * A percentage without needless zeros.
	 *
	 * @param float $pct Percentage.
	 * @return string
	 */
	private static function percent( $pct ) {
		return wc_format_localized_decimal( (string) round( (float) $pct, 2 ) ) . '%';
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
		DuePage::print_flash();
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
				'label' => __( 'Reminder-attributed orders', 'almostout' ),
				'value' => esc_html( number_format_i18n( $data['stats']['orders'] ) ),
				'note'  => esc_html( $last_30 ),
			),
			self::savings_card( $data['savings'], $last_30 ),
		);
		Ui::figures( $cards );
	}

	/**
	 * Key figure for the estimate. Without everything it needs there is no amount, only the next step.
	 *
	 * @param array  $est    Result of Savings::calculate().
	 * @param string $period Period in words.
	 * @return array See Ui::figures().
	 */
	private static function savings_card( array $est, $period ) {
		$card = array(
			'icon'  => 'money-alt',
			'tone'  => 'accent',
			'label' => self::metric(),
			'value' => '—',
		);
		switch ( $est['status'] ) {
			case Savings::STATUS_SETUP:
				$card['note'] = self::savings_link( in_array( 'ad_cost', $est['missing'], true ) ? __( 'Set your average acquisition cost', 'almostout' ) : __( 'Set your organic reorder rate', 'almostout' ) );
				break;
			case Savings::STATUS_EMPTY:
				$card['note'] = esc_html__( 'No reminder-attributed orders in the last 30 days', 'almostout' );
				break;
			case Savings::STATUS_PARTIAL:
				$card['note'] = self::savings_link( __( 'Set your messaging costs', 'almostout' ) );
				break;
			default:
				$card['value'] = self::money( $est['savings'] ) . self::estimate_tag();
				$card['note']  = esc_html( $period );
				$card['class'] = $est['savings'] < 0 ? 'is-negative' : '';
		}
		return $card;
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
	 * @param string $action Escaped button HTML, or empty.
	 */
	private static function health_line( $tone, $title, $detail, $action = '' ) {
		echo '<div class="almostout-health is-' . esc_attr( $tone ) . '">' . Ui::icon( Ui::BADGE_ICONS[ $tone ] ) . '<div><strong>' . esc_html( $title ) . '</strong><p class="almostout-muted">' . $detail . '</p>' . $action . '</div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon() is escaped, $detail and $action are escaped by the caller.
	}

	/**
	 * Whether reminders are going out, and what needs attention.
	 */
	private function render_health() {
		$list    = new DueList();
		$missing = $list->query(
			array(
				'view'     => 'missing_job',
				'per_page' => 1,
			)
		)['total'];
		echo '<section class="almostout-box"><h2>' . Ui::icon( 'shield' ) . esc_html__( 'Reminder health', 'almostout' ) . '</h2>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon() is escaped.

		if ( ! Scheduler::is_ready() ) {
			self::health_line(
				'warning',
				__( 'Background jobs are not available', 'almostout' ),
				esc_html__( 'Action Scheduler, the part of WooCommerce that sends planned emails, is not running. Planned emails wait until it is.', 'almostout' )
			);
		} elseif ( ! Checklist::reminder_email_enabled() ) {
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
			if ( ! $missing && $next && strtotime( $next . ' UTC' ) < time() - HOUR_IN_SECONDS ) {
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
						$next && strtotime( $next . ' UTC' ) > time() - HOUR_IN_SECONDS
						? sprintf(
							/* translators: 1: date, 2: time */
							__( 'Next reminder: %1$s at %2$s', 'almostout' ),
							Ui::date( $next ),
							wp_date( get_option( 'time_format' ), strtotime( $next . ' UTC' ) )
						)
						: ( $next ? __( 'Some planned emails need your attention.', 'almostout' ) : __( 'No reminders are scheduled right now.', 'almostout' ) )
					)
				);
			}
		}

		if ( $missing ) {
			self::health_line(
				'warning',
				/* translators: %s: number of reminders */
				sprintf( _n( '%s reminder is scheduled but has no background job', '%s reminders are scheduled but have no background job', $missing, 'almostout' ), number_format_i18n( $missing ) ),
				esc_html__( 'The planned emails will not be sent until they are scheduled again.', 'almostout' ) . ' <a href="' . esc_url( admin_url( 'admin.php?page=' . DuePage::SLUG . '&view=missing_job' ) ) . '">' . esc_html__( 'See which ones', 'almostout' ) . '</a>',
				JobRecovery::button()
			);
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
				<?php $this->render_activity( $data['stats'] ); ?>
				<div>
					<?php $this->render_estimate( $data, self::period_labels()[ $period ] ); ?>
				</div>
			</div>
		</section>
		<?php
	}

	/**
	 * The estimate: the figure or what is missing, its parts, and how it is worked out.
	 *
	 * @param array{stats:array,savings:array} $data   Figures for the period.
	 * @param string                           $period Period in words.
	 */
	private function render_estimate( array $data, $period ) {
		$est     = $data['savings'];
		$partial = Savings::STATUS_PARTIAL === $est['status'];
		$amount  = $partial ? $est['before_messages'] : $est['savings'];
		$label   = $partial ? __( 'Estimated savings before messaging costs', 'almostout' ) : self::metric();
		$tone    = null !== $amount && $amount < 0 ? ' is-negative' : '';

		echo '<h3 class="almostout-estimate-title">' . esc_html( $label ) . ' <span class="almostout-muted">' . esc_html( $period ) . '</span></h3>';
		if ( null !== $amount && $est['orders'] ) {
			echo '<p class="almostout-estimate-value' . esc_attr( $tone ) . '">' . self::money( $amount ) . self::estimate_tag() . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Both return escaped HTML.
		}
		echo '<p class="almostout-muted">' . esc_html__( 'Estimated advertising acquisition costs avoided through AlmostOut reminders, after accounting for estimated organic reorders, coupon discounts, and messaging costs.', 'almostout' ) . ' ' . esc_html__( 'This is an estimate, not guaranteed savings.', 'almostout' ) . '</p>';

		if ( Savings::STATUS_SETUP === $est['status'] ) {
			$text = in_array( 'ad_cost', $est['missing'], true )
				? __( 'To see an estimate, set your average customer acquisition cost and organic reorder rate. AlmostOut never guesses these numbers for you.', 'almostout' )
				: __( 'To see an estimate, set your organic reorder rate. AlmostOut never guesses this number for you.', 'almostout' );
			echo '<p>' . esc_html( $text ) . ' ' . self::savings_link( __( 'Open settings', 'almostout' ) ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- savings_link() is escaped.
		} elseif ( $partial ) {
			echo '<p>' . esc_html__( 'Messaging costs are unavailable: messages were sent in this period, but their cost is not set. Enter it, or 0 if sending is free, to see your net savings.', 'almostout' ) . ' ' . self::savings_link( __( 'Open settings', 'almostout' ) ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- savings_link() is escaped.
		} elseif ( Savings::STATUS_EMPTY === $est['status'] ) {
			echo '<p>' . esc_html__( 'No reminder-attributed orders in this period, so there is nothing to estimate yet.', 'almostout' ) . '</p>';
			if ( $est['message_costs'] > 0 ) {
				/* translators: %s: amount */
				echo '<p>' . sprintf( esc_html__( 'Messaging costs in this period: %s', 'almostout' ), self::money( $est['message_costs'] ) ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- money() is escaped.
			}
		} elseif ( $est['savings'] < 0 ) {
			echo '<p>' . esc_html__( 'This is negative: in this period the discounts and messaging costs were higher than the acquisition cost the reminders are estimated to have avoided.', 'almostout' ) . '</p>';
		}

		if ( Savings::STATUS_EMPTY !== $est['status'] ) {
			$this->render_breakdown( $est, $label, $amount, $tone );
		}
		$this->render_method( $data['stats'] );
	}

	/**
	 * The parts of the estimate, in the order of the formula.
	 *
	 * @param array      $est    Result of Savings::calculate().
	 * @param string     $label  Name of the last line.
	 * @param float|null $amount Amount of the last line, or null.
	 * @param string     $tone   Extra class of the last line.
	 */
	private function render_breakdown( array $est, $label, $amount, $tone ) {
		$cac     = Settings::get( 'ad_cost' );
		$rate    = Settings::get( 'return_anyway_pct' );
		$not_set = esc_html__( 'Not set', 'almostout' );
		$rows    = array(
			array( __( 'Reminder-attributed orders', 'almostout' ), esc_html( self::orders( $est['orders'] ) ) ),
			array(
				/* translators: %s: percentage */
				null === $rate ? __( 'Estimated organic reorders', 'almostout' ) : sprintf( __( 'Estimated organic reorders (%s)', 'almostout' ), self::percent( $rate ) ),
				null === $rate ? $not_set : esc_html( self::orders( $est['organic_orders'] ) ),
			),
			array( __( 'Estimated incremental orders', 'almostout' ), null === $rate ? '—' : esc_html( self::orders( $est['incremental_orders'] ) ) ),
			array( __( 'Average customer acquisition cost', 'almostout' ), null === $cac ? $not_set : self::money( $cac ) ),
			array( __( 'Estimated acquisition cost avoided', 'almostout' ), null === $est['ad_value'] ? '—' : self::money( $est['ad_value'] ) ),
			array( __( 'Redeemed coupon discounts', 'almostout' ), self::money( 0 - $est['discounts'] ) ),
			array( __( 'Messaging costs', 'almostout' ), null === $est['message_costs'] ? esc_html__( 'Unavailable', 'almostout' ) : self::money( 0 - $est['message_costs'] ) ),
		);
		?>
		<table class="almostout-table almostout-breakdown">
			<caption class="screen-reader-text"><?php esc_html_e( 'How the estimate is calculated', 'almostout' ); ?></caption>
			<tbody>
				<?php foreach ( $rows as $row ) : ?>
					<tr><th scope="row"><?php echo esc_html( $row[0] ); ?></th><td><?php echo $row[1]; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above. ?></td></tr>
				<?php endforeach; ?>
				<tr class="almostout-total<?php echo esc_attr( $tone ); ?>"><th scope="row"><?php echo esc_html( $label ); ?></th><td><?php echo null === $amount ? '—' : self::money( $amount ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- money() is escaped. ?></td></tr>
			</tbody>
		</table>
		<?php
	}

	/**
	 * "How is this calculated?": the formula, the owner's assumptions and what counts.
	 *
	 * @param array $stats Stats for the period.
	 */
	private function render_method( array $stats ) {
		$labels = SettingsPage::savings_labels();
		$sent   = array(
			'cost_per_email'    => $stats['emails'] + $stats['followups'],
			'cost_per_whatsapp' => $stats['whatsapp'],
		);
		echo '<details class="almostout-method"><summary>' . esc_html__( 'How is this calculated?', 'almostout' ) . '</summary>';
		echo '<p class="almostout-formula">' . esc_html( self::formula() ) . '</p>';
		echo '<p>' . esc_html__( 'It uses the figures you entered:', 'almostout' ) . ' ' . self::savings_link( __( 'Change them', 'almostout' ) ) . '</p><ul>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- savings_link() is escaped.
		foreach ( $labels as $key => $label ) {
			$value = Settings::get( $key );
			if ( null === $value ) {
				$text = esc_html__( 'Not set', 'almostout' );
			} elseif ( 'return_anyway_pct' === $key ) {
				$text = esc_html( self::percent( $value ) );
			} else {
				// Costs per message can be smaller than the currency's smallest unit.
				$text = wp_kses_post( wc_price( $value, array( 'decimals' => max( wc_get_price_decimals(), strlen( rtrim( substr( strrchr( number_format( $value, 6, '.', '' ), '.' ), 1 ), '0' ) ) ) ) ) );
			}
			if ( isset( $sent[ $key ] ) ) {
				/* translators: 1: cost per message, 2: number of messages */
				$format = null === $value ? esc_html__( '%1$s (%2$s sent in this period)', 'almostout' ) : esc_html__( '%1$s × %2$s in this period', 'almostout' );
				$text   = sprintf( $format, $text, esc_html( number_format_i18n( $sent[ $key ] ) ) );
			}
			echo '<li>' . esc_html( $label ) . ': ' . $text . '</li>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
		}
		echo '</ul>';
		echo '<p>' . esc_html__( 'An order counts once, when the customer clicked a reminder link and ordered within 7 days in the same browser, or used a coupon from a reminder. Cancelled, deleted and fully refunded orders are left out. Coupon discounts are the amounts used on those orders, without tax; unused coupons cost nothing. The figures you enter apply to the whole period, including the past.', 'almostout' ) . '</p>';
		echo '</details>';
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
			array( __( 'Revenue from reminder-attributed orders, after refunds', 'almostout' ), self::money( $stats['revenue'] ) ),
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
