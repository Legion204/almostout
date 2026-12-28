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
	 * @param string $text    Link text.
	 * @param string $classes Link classes, or empty.
	 * @return string Escaped HTML.
	 */
	private static function savings_link( $text, $classes = '' ) {
		return '<a' . ( '' !== $classes ? ' class="' . esc_attr( $classes ) . '"' : '' ) . ' href="' . esc_url( admin_url( 'admin.php?page=' . SettingsPage::SLUG . '#almostout-savings' ) ) . '">' . esc_html( $text ) . '</a>';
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

		$health = self::health();
		$first  = ! Checklist::has_refill_products() && ! ( new DueList() )->recent( 1 );

		Header::open( '' ); // The heading is in the first card.
		TestEmail::render_notice();
		DuePage::print_flash();
		if ( $first ) {
			self::render_welcome();
			Checklist::render();
			self::render_warnings( $health['warnings'] );
		} else {
			self::render_warnings( $health['warnings'] );
			self::render_hero( $health );
			Checklist::render();
		}
		$this->render_key_figures( $recent );
		echo '<div class="almostout-columns">';
		RecentActivity::render();
		$this->render_quick_actions();
		echo '</div>';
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
		Header::close();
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
				'label' => __( 'Due soon', 'almostout' ),
				'value' => esc_html( number_format_i18n( ( new DueList() )->due_soon_customers( self::DUE_SOON_DAYS ) ) ),
				/* translators: %d: number of days */
				'note'  => esc_html( sprintf( __( 'customers in the next %d days', 'almostout' ), self::DUE_SOON_DAYS ) ),
			),
			array(
				'label' => __( 'Reminders sent', 'almostout' ),
				'value' => esc_html( number_format_i18n( $data['stats']['emails'] ) ),
				'note'  => esc_html( $last_30 ),
			),
			array(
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
	 * First card before anything is set up.
	 */
	private static function render_welcome() {
		?>
		<section class="almostout-box ao-hero">
			<div class="ao-hero-text">
				<h1><?php esc_html_e( 'Set up your first reminder', 'almostout' ); ?></h1>
				<p><?php esc_html_e( 'Tell AlmostOut how long a product lasts. It works out when each customer runs out and emails them before that.', 'almostout' ); ?></p>
				<a class="button button-primary ao-large" href="<?php echo esc_url( admin_url( 'edit.php?post_type=product' ) ); ?>"><?php esc_html_e( 'Set refill days', 'almostout' ); ?></a>
			</div>
			<div class="ao-hero-art"><?php Ui::jars(); ?></div>
		</section>
		<?php
	}

	/**
	 * First card: who runs out soon, and whether reminders are going out.
	 *
	 * @param array{warnings:array[],status:string} $health Result of health().
	 */
	private static function render_hero( array $health ) {
		$count = ( new DueList() )->due_soon_customers( self::DUE_SOON_DAYS );
		$title = $count
			/* translators: 1: number of customers, 2: number of days */
			? sprintf( _n( '%1$s customer is likely to run out in the next %2$d days', '%1$s customers are likely to run out in the next %2$d days', $count, 'almostout' ), number_format_i18n( $count ), self::DUE_SOON_DAYS )
			/* translators: %d: number of days */
			: sprintf( __( 'No customers are likely to run out in the next %d days', 'almostout' ), self::DUE_SOON_DAYS );
		?>
		<section class="almostout-box ao-hero">
			<div class="ao-hero-text">
				<?php echo $health['warnings'] ? Ui::badge( __( 'Reminders need attention', 'almostout' ), 'warning' ) : Ui::badge( __( 'Automatic emails are on', 'almostout' ), 'success' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in badge(). ?>
				<h1><?php echo esc_html( $title ); ?></h1>
				<?php if ( '' !== $health['status'] ) : ?>
					<p><?php echo esc_html( $health['status'] ); ?></p>
				<?php endif; ?>
				<a class="button button-primary ao-large" href="<?php echo esc_url( admin_url( 'admin.php?page=' . DuePage::SLUG ) ); ?>"><?php esc_html_e( 'View customers due for refill', 'almostout' ); ?></a>
			</div>
			<div class="ao-hero-art"><?php Ui::jars(); ?></div>
		</section>
		<?php
	}

	/**
	 * Quick actions, and the facts about the setup.
	 */
	private function render_quick_actions() {
		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- icon(), button(), scan_button() and documentation_link() return escaped markup.
		?>
		<section class="almostout-box">
			<h2><?php esc_html_e( 'Quick actions', 'almostout' ); ?></h2>
			<div class="ao-tiles">
				<a class="ao-tile" href="<?php echo esc_url( admin_url( 'admin.php?page=' . DuePage::SLUG ) ); ?>"><?php echo Ui::icon( 'users' ); ?><?php esc_html_e( 'View customers due for refill', 'almostout' ); ?></a>
				<?php echo TestEmail::button( 'ao-tile', 'mail' ); ?>
				<?php echo DuePage::scan_button( __( 'Scan past orders', 'almostout' ), 'ao-tile', 'sync' ); ?>
				<?php echo Header::documentation_link( 'ao-tile' ); ?>
			</div>
			<?php if ( class_exists( 'WooCommerce' ) ) : ?>
				<div class="ao-fact"><?php echo Ui::icon( 'check' ); ?><span><?php esc_html_e( 'WooCommerce connected', 'almostout' ); ?></span></div>
			<?php endif; ?>
			<?php Checklist::render_summary(); ?>
		</section>
		<?php
		// phpcs:enable
	}

	/**
	 * Whether reminders are going out, and what needs attention.
	 *
	 * @return array{warnings:array<int,array{0:string,1:string,2:string}>,status:string} Warnings (title, escaped detail HTML, escaped button HTML) and, while automatic emails are on, what happens next.
	 */
	private static function health() {
		$list     = new DueList();
		$warnings = array();
		$status   = '';
		$missing  = $list->query(
			array(
				'view'     => 'missing_job',
				'per_page' => 1,
			)
		)['total'];

		if ( ! Scheduler::is_ready() ) {
			$warnings[] = array(
				__( 'Background jobs are not available', 'almostout' ),
				esc_html__( 'Action Scheduler, the part of WooCommerce that sends planned emails, is not running. Planned emails wait until it is.', 'almostout' ),
				'',
			);
		} elseif ( ! Checklist::reminder_email_enabled() ) {
			$warnings[] = array(
				__( 'The reminder email is turned off', 'almostout' ),
				esc_html__( 'No reminders go out while it is off.', 'almostout' ),
				self::link_button( admin_url( 'admin.php?page=wc-settings&tab=email&section=almostout_reminder_email' ), __( 'Open email settings', 'almostout' ) ),
			);
		} elseif ( ! Settings::get( 'auto_send' ) ) {
			$warnings[] = array(
				__( 'Automatic emails are off', 'almostout' ),
				esc_html__( 'Send reminders yourself from the Due for refill page.', 'almostout' ),
				self::link_button( admin_url( 'admin.php?page=' . SettingsPage::SLUG ), __( 'Open settings', 'almostout' ) ),
			);
		} else {
			$next = $list->next_reminder_at();
			$late = $next && strtotime( $next . ' UTC' ) < time() - HOUR_IN_SECONDS;
			if ( $late && ! $missing ) {
				$warnings[] = array(
					__( 'Planned emails are running late', 'almostout' ),
					/* translators: %s: date */
					esc_html( sprintf( __( 'One was planned for %s. WordPress sends them in the background when your site gets visits.', 'almostout' ), Ui::date( $next ) ) ),
					'',
				);
			} elseif ( $late ) {
				$status = __( 'Some planned emails need your attention.', 'almostout' );
			} elseif ( $next ) {
				$status = sprintf(
					/* translators: 1: date, 2: time */
					__( 'Next reminder: %1$s at %2$s', 'almostout' ),
					Ui::date( $next ),
					wp_date( get_option( 'time_format' ), strtotime( $next . ' UTC' ) )
				);
			} else {
				$status = __( 'No reminders are scheduled right now.', 'almostout' );
			}
		}

		if ( $missing ) {
			$warnings[] = array(
				/* translators: %s: number of reminders */
				sprintf( _n( '%s reminder is scheduled but has no background job', '%s reminders are scheduled but have no background job', $missing, 'almostout' ), number_format_i18n( $missing ) ),
				esc_html__( 'The planned emails will not be sent until they are scheduled again.', 'almostout' ) . ' <a href="' . esc_url( admin_url( 'admin.php?page=' . DuePage::SLUG . '&view=missing_job' ) ) . '">' . esc_html__( 'See which ones', 'almostout' ) . '</a>',
				JobRecovery::button(),
			);
		}

		$review = $list->query(
			array(
				'view'     => 'needs_review',
				'per_page' => 1,
			)
		)['total'];
		if ( $review ) {
			$warnings[] = array(
				/* translators: %s: number of reminders */
				sprintf( _n( '%s reminder needs review', '%s reminders need review', $review, 'almostout' ), number_format_i18n( $review ) ),
				esc_html__( 'Sending was interrupted. Say whether the email arrived.', 'almostout' ),
				self::link_button( admin_url( 'admin.php?page=' . DuePage::SLUG . '&view=needs_review' ), __( 'Review now', 'almostout' ) ),
			);
		}

		return array(
			'warnings' => $warnings,
			'status'   => $status,
		);
	}

	/**
	 * A link that looks like a small button.
	 *
	 * @param string $url  URL.
	 * @param string $text Text.
	 * @return string Escaped HTML.
	 */
	private static function link_button( $url, $text ) {
		return '<a class="button button-small almostout-button-accent" href="' . esc_url( $url ) . '">' . esc_html( $text ) . '</a>';
	}

	/**
	 * The card with what needs attention; nothing when all is well.
	 *
	 * @param array[] $warnings Warnings from health().
	 */
	private static function render_warnings( array $warnings ) {
		if ( ! $warnings ) {
			return;
		}
		?>
		<section class="almostout-box ao-steps-card ao-warn">
			<h2><?php echo Ui::icon( 'alert' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in icon(). ?><?php esc_html_e( 'Reminders that need attention', 'almostout' ); ?></h2>
			<ul class="ao-steps">
				<?php foreach ( $warnings as $warning ) : ?>
					<li class="almostout-health is-warning">
						<div>
							<h3><?php echo esc_html( $warning[0] ); ?></h3>
							<p class="almostout-muted"><?php echo $warning[1]; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in health(). ?></p>
						</div>
						<?php echo $warning[2]; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in health(). ?>
					</li>
				<?php endforeach; ?>
			</ul>
		</section>
		<?php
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
			$links[] = '<a href="' . esc_url( admin_url( 'admin.php?page=' . Menu::SLUG . '&period=' . $key . '#almostout-results' ) ) . '"' . ( (string) $key === $period ? ' aria-current="page"' : '' ) . '>' . esc_html( $label ) . '</a>';
		}
		?>
		<section class="almostout-box" id="almostout-results">
			<div class="almostout-toolbar">
				<h2><?php esc_html_e( 'Results and savings estimate', 'almostout' ); ?></h2>
				<nav class="ao-tabs" aria-label="<?php esc_attr_e( 'Period', 'almostout' ); ?>"><?php echo implode( '', $links ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Each link escaped above. ?></nav>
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
		if ( Savings::STATUS_SETUP === $est['status'] ) {
			$text = in_array( 'ad_cost', $est['missing'], true )
				? __( 'To see an estimate, set your average customer acquisition cost and organic reorder rate. AlmostOut never guesses these numbers for you.', 'almostout' )
				: __( 'To see an estimate, set your organic reorder rate. AlmostOut never guesses this number for you.', 'almostout' );
			self::callout( $text );
			echo '<p>' . self::savings_link( __( 'Open settings', 'almostout' ), 'button button-primary' ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- savings_link() is escaped.
		} elseif ( $partial ) {
			self::callout( __( 'Messaging costs are unavailable: messages were sent in this period, but their cost is not set. Enter it, or 0 if sending is free, to see your net savings.', 'almostout' ), self::savings_link( __( 'Open settings', 'almostout' ) ) );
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
		echo '<p class="almostout-muted">' . esc_html__( 'Estimated advertising acquisition costs avoided through AlmostOut reminders, after accounting for estimated organic reorders, coupon discounts, and messaging costs.', 'almostout' ) . ' ' . esc_html__( 'This is an estimate, not guaranteed savings.', 'almostout' ) . '</p>';
		$this->render_method( $data['stats'] );
	}

	/**
	 * A message about the estimate. Not a WordPress notice, because those are moved to the top of the page.
	 *
	 * @param string $text Text.
	 * @param string $link Escaped link HTML, or empty.
	 */
	private static function callout( $text, $link = '' ) {
		echo '<div class="ao-callout">' . Ui::icon( 'info' ) . '<p>' . esc_html( $text ) . ' ' . $link . '</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon() is escaped, $link by the caller.
	}

	/**
	 * The parts of the estimate: the amounts with bars, and the orders behind them folded up.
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
		$orders  = array(
			array( __( 'Reminder-attributed orders', 'almostout' ), esc_html( self::orders( $est['orders'] ) ) ),
			array(
				/* translators: %s: percentage */
				null === $rate ? __( 'Estimated organic reorders', 'almostout' ) : sprintf( __( 'Estimated organic reorders (%s)', 'almostout' ), self::percent( $rate ) ),
				null === $rate ? $not_set : esc_html( self::orders( $est['organic_orders'] ) ),
			),
			array( __( 'Estimated incremental orders', 'almostout' ), null === $rate ? '—' : esc_html( self::orders( $est['incremental_orders'] ) ) ),
			array( __( 'Average customer acquisition cost', 'almostout' ), null === $cac ? $not_set : self::money( $cac ) ),
		);

		// Each bar runs from one running total to the next, so the last one ends where the others leave off.
		$value = (float) $est['ad_value'];
		$after = $value - $est['discounts'];
		$net   = $after - (float) $est['message_costs'];
		$scale = null === $est['ad_value'] ? null : array( min( 0, $net ), max( $value, 0 ) );
		$costs = array(
			array( __( 'Estimated acquisition cost avoided', 'almostout' ), null === $est['ad_value'] ? '—' : self::money( $est['ad_value'] ), self::bar( 0, $value, $scale, 'is-gain' ) ),
			array( __( 'Redeemed coupon discounts', 'almostout' ), self::money( 0 - $est['discounts'] ), self::bar( $after, $value, $scale, 'is-cost' ) ),
			array( __( 'Messaging costs', 'almostout' ), null === $est['message_costs'] ? esc_html__( 'Unavailable', 'almostout' ) : self::money( 0 - $est['message_costs'] ), self::bar( $net, $after, $scale, 'is-cost' ) ),
			array( $label, null === $amount ? '—' : self::money( $amount ), self::bar( 0, $net, $scale, $net < 0 ? 'is-cost' : 'is-net' ), 'almostout-total' . $tone ),
		);
		self::render_figures( __( 'How the estimate is calculated', 'almostout' ), $costs, 'ao-bars' );
		echo '<details class="almostout-method"><summary>' . esc_html__( 'Show the orders behind it', 'almostout' ) . '</summary>';
		self::render_figures( __( 'Reminder-attributed orders', 'almostout' ), $orders );
		echo '</details>';
	}

	/**
	 * A bar between two amounts. The amount is printed beside it, so screen readers skip the bar.
	 *
	 * @param float      $from  Start.
	 * @param float      $to    End.
	 * @param array|null $scale Lowest and highest amount, or null when there is nothing to draw.
	 * @param string     $tone  is-gain|is-cost|is-net.
	 * @return string Escaped HTML.
	 */
	private static function bar( $from, $to, $scale, $tone ) {
		$range = $scale ? $scale[1] - $scale[0] : 0;
		if ( $range <= 0 ) {
			return '';
		}
		$start = 100 * ( min( $from, $to ) - $scale[0] ) / $range;
		$width = 100 * abs( $to - $from ) / $range;
		$fill  = $width > 0 ? sprintf( '<i class="%1$s" style="inset-inline-start:%2$s%%;width:%3$s%%"></i>', esc_attr( $tone ), esc_attr( number_format( $start, 1, '.', '' ) ), esc_attr( number_format( $width, 1, '.', '' ) ) ) : '';
		return '<td class="ao-bar" aria-hidden="true">' . $fill . '</td>';
	}

	/**
	 * Lines with a name and a figure.
	 *
	 * @param string  $caption Caption for screen readers.
	 * @param array[] $rows    Each: name, escaped figure, optional escaped bar cell, optional class.
	 * @param string  $classes Extra table classes.
	 */
	private static function render_figures( $caption, array $rows, $classes = '' ) {
		// The roles keep it a table for screen readers although the rows are laid out as a grid.
		?>
		<table class="<?php echo esc_attr( trim( 'ao-figures ' . $classes ) ); ?>" role="table">
			<caption class="screen-reader-text"><?php echo esc_html( $caption ); ?></caption>
			<tbody role="rowgroup">
				<?php foreach ( $rows as $row ) : ?>
					<tr role="row" class="<?php echo esc_attr( isset( $row[3] ) ? $row[3] : '' ); ?>"><th scope="row" role="rowheader"><?php echo esc_html( $row[0] ); ?></th><td role="cell"><?php echo $row[1]; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by the caller. ?></td><?php echo isset( $row[2] ) ? $row[2] : ''; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in bar(). ?></tr>
				<?php endforeach; ?>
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
		<?php self::render_figures( __( 'Activity', 'almostout' ), $rows ); ?>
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
