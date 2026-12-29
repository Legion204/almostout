<?php
/**
 * Setup checklist on the dashboard.
 *
 * @package AlmostOut
 */

namespace AlmostOut\Admin;

use AlmostOut\Product\RefillFields;
use AlmostOut\Scan;
use AlmostOut\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Steps a store needs before reminders work, each checked from real state.
 */
final class Checklist {

	const HIDDEN_OPTION = 'almostout_checklist_hidden';
	const ACTION        = 'almostout_checklist_toggle';

	/**
	 * Register hooks.
	 */
	public function register() {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle_toggle' ) );
	}

	/**
	 * Whether at least one published product or variation has refill days.
	 *
	 * @return bool
	 */
	public static function has_refill_products() {
		$ids = get_posts(
			array(
				'post_type'        => array( 'product', 'product_variation' ),
				'post_status'      => 'publish',
				'fields'           => 'ids',
				'numberposts'      => 1,
				'suppress_filters' => false,
				'meta_query'       => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- One row, admin only.
					array(
						'key'     => RefillFields::META_KEY,
						'value'   => 0,
						'compare' => '>',
						'type'    => 'NUMERIC',
					),
				),
			)
		);
		return ! empty( $ids );
	}

	/**
	 * Whether the reminder email is enabled in WooCommerce.
	 *
	 * @return bool
	 */
	public static function reminder_email_enabled() {
		if ( ! function_exists( 'WC' ) ) {
			return false;
		}
		$emails = WC()->mailer()->get_emails();
		return isset( $emails['AlmostOut_Reminder_Email'] ) && $emails['AlmostOut_Reminder_Email']->is_enabled();
	}

	/**
	 * The steps.
	 *
	 * @return array<int,array{key:string,done:bool,optional:bool,label:string,help:string,url:string,link:string}>
	 */
	public static function items() {
		$settings = admin_url( 'admin.php?page=' . SettingsPage::SLUG );
		return array(
			array(
				'key'      => 'refill_days',
				'done'     => self::has_refill_products(),
				'optional' => false,
				'label'    => __( 'Set refill days on products', 'almostout' ),
				'help'     => __( 'Products without refill days never get reminders. To set many at once, tick them in the product list and choose Bulk actions → Edit.', 'almostout' ),
				'url'      => admin_url( 'edit.php?post_type=product' ),
				'link'     => __( 'Go to products', 'almostout' ),
			),
			array(
				'key'      => 'email_enabled',
				'done'     => self::reminder_email_enabled(),
				'optional' => false,
				'label'    => __( 'Enable reminder email', 'almostout' ),
				'help'     => __( 'Turn on the AlmostOut email in WooCommerce.', 'almostout' ),
				'url'      => admin_url( 'admin.php?page=wc-settings&tab=email&section=almostout_reminder_email' ),
				'link'     => __( 'Open email settings', 'almostout' ),
			),
			array(
				'key'      => 'test_email',
				'done'     => (bool) get_option( TestEmail::SENT_OPT ),
				'optional' => false,
				'label'    => __( 'Send a test email', 'almostout' ),
				'help'     => __( 'Make sure emails are working.', 'almostout' ),
				'url'      => $settings . '#almostout-test-email',
				'link'     => __( 'Send a test', 'almostout' ),
			),
			array(
				'key'      => 'ad_cost',
				'done'     => Settings::savings_ready(),
				'optional' => true,
				'label'    => __( 'Set your acquisition cost and organic reorder rate', 'almostout' ),
				'help'     => __( 'Needed for the savings estimate.', 'almostout' ),
				'url'      => $settings . '#almostout-savings',
				'link'     => __( 'Open settings', 'almostout' ),
			),
			array(
				'key'      => 'scan',
				'done'     => 'done' === Scan::state()['status'],
				'optional' => true,
				'label'    => __( 'Scan past orders', 'almostout' ),
				'help'     => __( 'Finds customers who are due now. They are never emailed automatically.', 'almostout' ),
				'url'      => admin_url( 'admin.php?page=' . DuePage::SLUG ),
				'link'     => __( 'Open Due for refill', 'almostout' ),
			),
		);
	}

	/**
	 * Whether all required steps are done.
	 *
	 * @param array|null $items Items.
	 * @return bool
	 */
	public static function required_done( $items = null ) {
		foreach ( null === $items ? self::items() : $items as $item ) {
			if ( ! $item['optional'] && ! $item['done'] ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether every step is done, the optional ones too.
	 *
	 * @param array $items Items.
	 * @return bool
	 */
	private static function all_done( array $items ) {
		return count( $items ) === count( array_filter( wp_list_pluck( $items, 'done' ) ) );
	}

	/**
	 * The card with the steps, while there is something left to do.
	 */
	public static function render() {
		$items = self::items();
		if ( get_option( self::HIDDEN_OPTION ) || self::all_done( $items ) ) {
			return; // See render_summary().
		}
		?>
		<section class="almostout-box ao-steps-card">
			<div class="almostout-box-head">
				<div>
					<h2><?php esc_html_e( 'Finish setting up AlmostOut', 'almostout' ); ?></h2>
					<p class="almostout-muted"><?php echo esc_html( self::required_done( $items ) ? __( 'Reminders are ready to go out.', 'almostout' ) : __( 'Just a few steps to get started.', 'almostout' ) ); ?></p>
				</div>
				<div class="ao-steps-progress">
					<?php
					self::render_progress( $items );
					echo self::toggle_form( true, __( 'Hide checklist', 'almostout' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in toggle_form().
					?>
				</div>
			</div>
			<?php self::render_steps( $items ); ?>
		</section>
		<?php
	}

	/**
	 * One line for the Quick actions card: the finished checklist folded up, or the button that brings a hidden one back.
	 */
	public static function render_summary() {
		$items = self::items();
		if ( get_option( self::HIDDEN_OPTION ) ) {
			echo '<div class="ao-fact">' . self::toggle_form( false, __( 'Show the setup checklist', 'almostout' ) ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in toggle_form().
			return;
		}
		if ( ! self::all_done( $items ) ) {
			return;
		}
		?>
		<div class="ao-fact">
			<?php echo Ui::icon( 'check' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in icon(). ?>
			<details>
				<summary><?php esc_html_e( 'AlmostOut is set up', 'almostout' ); ?> <?php self::render_progress( $items ); ?></summary>
				<ul>
					<?php foreach ( $items as $item ) : ?>
						<li><?php echo esc_html( $item['label'] ); ?></li>
					<?php endforeach; ?>
				</ul>
				<?php echo self::toggle_form( true, __( 'Hide checklist', 'almostout' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in toggle_form(). ?>
			</details>
		</div>
		<?php
	}

	/**
	 * "2 of 5".
	 *
	 * @param array $items Items.
	 */
	private static function render_progress( array $items ) {
		?>
		<span class="ao-progress">
			<?php
			/* translators: 1: steps done, 2: total steps */
			echo esc_html( sprintf( __( '%1$d of %2$d', 'almostout' ), count( array_filter( wp_list_pluck( $items, 'done' ) ) ), count( $items ) ) );
			?>
			<span class="screen-reader-text"><?php esc_html_e( 'steps done', 'almostout' ); ?></span>
		</span>
		<?php
	}

	/**
	 * The steps. The first open one has the stronger button.
	 *
	 * @param array $items Items.
	 */
	private static function render_steps( array $items ) {
		$next = true;
		?>
		<ol class="ao-steps">
			<?php foreach ( array_values( $items ) as $i => $item ) : ?>
				<li>
					<span class="ao-step-mark<?php echo $item['done'] ? ' is-done' : ''; ?>" aria-hidden="true"><?php echo $item['done'] ? Ui::icon( 'check' ) : (int) ( $i + 1 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in icon(). ?></span>
					<div>
						<h3><?php echo esc_html( $item['label'] ); ?> <span class="screen-reader-text"><?php echo esc_html( $item['done'] ? __( '(done)', 'almostout' ) : __( '(not done)', 'almostout' ) ); ?></span></h3>
						<p class="almostout-muted">
							<?php
							echo esc_html( $item['help'] );
							echo $item['optional'] ? ' ' . esc_html__( '(optional)', 'almostout' ) : '';
							?>
						</p>
					</div>
					<?php
					if ( ! $item['done'] ) {
						$classes = 'button button-small' . ( $next ? ' almostout-button-accent' : '' );
						$next    = false;
						echo 'test_email' === $item['key']
							? TestEmail::button( $classes ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in post_button().
							: '<a class="' . esc_attr( $classes ) . '" href="' . esc_url( $item['url'] ) . '">' . esc_html( $item['link'] ) . '</a>';
					}
					?>
				</li>
			<?php endforeach; ?>
		</ol>
		<?php
	}

	/**
	 * Hide / show form.
	 *
	 * @param bool   $hide  Hide (true) or show.
	 * @param string $label Button label.
	 * @return string
	 */
	private static function toggle_form( $hide, $label ) {
		return sprintf(
			'<form method="post" action="%1$s" class="almostout-inline-form"><input type="hidden" name="action" value="%2$s"><input type="hidden" name="hide" value="%3$d">%4$s<button type="submit" class="button-link">%5$s</button></form>',
			esc_url( admin_url( 'admin-post.php' ) ),
			esc_attr( self::ACTION ),
			$hide ? 1 : 0,
			wp_nonce_field( self::ACTION, '_wpnonce', false, false ),
			esc_html( $label )
		);
	}

	/**
	 * Hide or show.
	 */
	public function handle_toggle() {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'almostout' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION );
		update_option( self::HIDDEN_OPTION, empty( $_POST['hide'] ) ? 0 : 1, false );
		wp_safe_redirect( admin_url( 'admin.php?page=' . Menu::SLUG ) );
		exit;
	}
}
