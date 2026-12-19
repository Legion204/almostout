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
				'label'    => __( 'Set refill days on your products', 'almostout' ),
				'help'     => __( 'In each product, under General, enter how many days one unit usually lasts. Products without refill days never get reminders.', 'almostout' ),
				'url'      => admin_url( 'edit.php?post_type=product' ),
				'link'     => __( 'Go to products', 'almostout' ),
			),
			array(
				'key'      => 'consent',
				'done'     => (bool) Settings::get( 'consent_enabled' ),
				'optional' => false,
				'label'    => __( 'Show the reminder checkbox at checkout', 'almostout' ),
				'help'     => __( 'Customers must tick it before they get reminder emails.', 'almostout' ),
				'url'      => $settings,
				'link'     => __( 'Open settings', 'almostout' ),
			),
			array(
				'key'      => 'email_enabled',
				'done'     => self::reminder_email_enabled(),
				'optional' => false,
				'label'    => __( 'Turn on the reminder email', 'almostout' ),
				'help'     => __( 'It is in WooCommerce → Settings → Emails, where you can also edit its wording.', 'almostout' ),
				'url'      => admin_url( 'admin.php?page=wc-settings&tab=email&section=almostout_reminder_email' ),
				'link'     => __( 'Open email settings', 'almostout' ),
			),
			array(
				'key'      => 'test_email',
				'done'     => (bool) get_option( TestEmail::SENT_OPT ),
				'optional' => false,
				'label'    => __( 'Send yourself a test email', 'almostout' ),
				'help'     => __( 'Check that it arrives and looks right. If it does not arrive, your site cannot send email yet.', 'almostout' ),
				'url'      => $settings . '#almostout-test-email',
				'link'     => __( 'Send a test', 'almostout' ),
			),
			array(
				'key'      => 'ad_cost',
				'done'     => Settings::has_ad_cost(),
				'optional' => true,
				'label'    => __( 'Enter what an ad costs you per order', 'almostout' ),
				'help'     => __( 'Needed for the savings estimate. Without it, the dashboard shows activity only.', 'almostout' ),
				'url'      => $settings,
				'link'     => __( 'Open settings', 'almostout' ),
			),
			array(
				'key'      => 'scan',
				'done'     => 'done' === Scan::state()['status'],
				'optional' => true,
				'label'    => __( 'Find customers from your past orders', 'almostout' ),
				'help'     => __( 'Lists customers from the last 180 days who are due for a refill. They are never emailed automatically.', 'almostout' ),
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
	 * Render.
	 */
	public static function render() {
		$items  = self::items();
		$hidden = (bool) get_option( self::HIDDEN_OPTION );
		$done   = count( array_filter( wp_list_pluck( $items, 'done' ) ) );

		if ( $hidden ) {
			echo '<p>' . self::toggle_form( false, __( 'Show the setup checklist', 'almostout' ) ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in toggle_form().
			return;
		}

		echo '<div class="almostout-box almostout-checklist"><h2>' . esc_html__( 'Setup checklist', 'almostout' ) . '</h2>';
		/* translators: 1: steps done, 2: total steps */
		echo '<p class="almostout-muted">' . esc_html( sprintf( __( '%1$d of %2$d done.', 'almostout' ), $done, count( $items ) ) ) . '</p><ul>';
		foreach ( $items as $item ) {
			printf(
				'<li class="%1$s"><span class="dashicons %2$s" aria-hidden="true"></span> <strong>%3$s</strong>%4$s<span class="screen-reader-text"> (%5$s)</span><br><span class="almostout-muted">%6$s</span>%7$s</li>',
				esc_attr( $item['done'] ? 'is-done' : 'is-todo' ),
				esc_attr( $item['done'] ? 'dashicons-yes-alt' : 'dashicons-marker' ),
				esc_html( $item['label'] ),
				$item['optional'] ? ' <span class="almostout-muted">' . esc_html__( '(optional)', 'almostout' ) . '</span>' : '',
				esc_html( $item['done'] ? __( 'done', 'almostout' ) : __( 'not done', 'almostout' ) ),
				esc_html( $item['help'] ),
				$item['done'] ? '' : ' <a href="' . esc_url( $item['url'] ) . '">' . esc_html( $item['link'] ) . '</a>'
			);
		}
		echo '</ul>';
		echo self::toggle_form( true, __( 'Hide checklist', 'almostout' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in toggle_form().
		echo '</div>';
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
