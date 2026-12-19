<?php
/**
 * Stage E: dashboard figures, checklist, needs-review resolution.
 *
 * @package AlmostOut\Tests
 */

namespace AlmostOut\Tests\Integration;

use AlmostOut\Admin\Checklist;
use AlmostOut\Admin\Dashboard;
use AlmostOut\Admin\Review;
use AlmostOut\Admin\TestEmail;
use AlmostOut\Install;
use AlmostOut\Repository\Events;
use AlmostOut\Repository\OrderResults;
use AlmostOut\Repository\Reminders;
use AlmostOut\Repository\Stats;
use AlmostOut\Scan;
use AlmostOut\Scheduler;
use AlmostOut\Settings;
use AlmostOut\Tests\TestCase;

/**
 * Dashboard tests.
 */
class DashboardTest extends TestCase {

	public function set_up() {
		parent::set_up();
		update_option( 'woocommerce_currency', 'BDT' );
		delete_option( TestEmail::SENT_OPT );
		delete_option( Scan::OPTION );
		delete_option( Checklist::HIDDEN_OPTION );
	}

	public function tear_down() {
		update_option( 'timezone_string', '' );
		parent::tear_down();
	}

	/**
	 * Days ago as UTC datetime.
	 *
	 * @param int $days Days.
	 * @return string
	 */
	private function ago( $days ) {
		return gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
	}

	/**
	 * Seed results and events.
	 */
	private function seed() {
		$results = new OrderResults();
		$base    = array(
			'attribution'  => 'link',
			'order_status' => 'completed',
			'currency'     => 'BDT',
			'discount'     => 0,
			'refunded'     => 0,
		);
		$results->upsert( 9001, array_merge( $base, array( 'revenue' => 1000, 'order_created_at' => $this->ago( 2 ) ) ) );
		// Coupon, partially refunded: counted, revenue net of the refund.
		$results->upsert( 9002, array_merge( $base, array( 'attribution' => 'coupon', 'order_status' => 'processing', 'revenue' => 900, 'discount' => 100, 'refunded' => 200, 'order_created_at' => $this->ago( 5 ) ) ) );
		// Fully refunded, cancelled, other currency, too old: not counted.
		$results->upsert( 9003, array_merge( $base, array( 'revenue' => 500, 'refunded' => 500, 'order_status' => 'refunded', 'order_created_at' => $this->ago( 3 ) ) ) );
		$results->upsert( 9004, array_merge( $base, array( 'revenue' => 500, 'refunded' => 500, 'order_created_at' => $this->ago( 3 ) ) ) );
		$results->upsert( 9005, array_merge( $base, array( 'revenue' => 700, 'order_status' => 'cancelled', 'order_created_at' => $this->ago( 3 ) ) ) );
		$results->upsert( 9006, array_merge( $base, array( 'revenue' => 50, 'currency' => 'USD', 'order_created_at' => $this->ago( 3 ) ) ) );
		$results->upsert( 9007, array_merge( $base, array( 'revenue' => 800, 'order_created_at' => $this->ago( 60 ) ) ) );

		for ( $i = 0; $i < 4; $i++ ) {
			Events::log( Events::EMAIL_SENT );
		}
		Events::log( Events::FOLLOWUP_SENT );
		Events::log( Events::WHATSAPP_OPENED );
		Events::log( Events::CLICK );
		Events::log( Events::CLICK );
		global $wpdb;
		$wpdb->insert(
			Install::table( 'events' ),
			array(
				'type'       => Events::EMAIL_SENT,
				'created_at' => $this->ago( 60 ),
			)
		);
	}

	public function test_stats_count_paid_attributed_orders_only() {
		$this->seed();
		list( $from, $to ) = Dashboard::bounds( '30' );
		$stats             = ( new Stats() )->period( $from, $to, 'BDT' );

		$this->assertSame( 2, $stats['orders'] );
		$this->assertSame( 1700.0, $stats['revenue'] );
		$this->assertSame( 100.0, $stats['discounts'] );
		$this->assertSame( 1, $stats['other_currency_orders'] );
		$this->assertSame( 4, $stats['emails'] );
		$this->assertSame( 1, $stats['followups'] );
		$this->assertSame( 1, $stats['whatsapp'] );
		$this->assertSame( 2, $stats['clicks'] );

		list( $from, $to ) = Dashboard::bounds( 'all' );
		$all               = ( new Stats() )->period( $from, $to, 'BDT' );
		$this->assertSame( 3, $all['orders'] );
		$this->assertSame( 5, $all['emails'] );
	}

	public function test_bounds_use_store_calendar_days() {
		update_option( 'timezone_string', 'Asia/Dhaka' );
		$now = new \DateTimeImmutable( '2026-12-19 03:00:00', new \DateTimeZone( 'UTC' ) ); // 09:00 in Dhaka.
		$this->assertSame( array( '2026-11-19 18:00:00', '2026-12-19 18:00:00' ), Dashboard::bounds( '30', $now ) );
		$this->assertSame( array( null, '2026-12-19 18:00:00' ), Dashboard::bounds( 'all', $now ) );
		$this->assertSame( '2026-11-19 18:00:00', Dashboard::bounds( 'bogus', $now )[0] );
	}

	public function test_dashboard_estimate_and_rendering() {
		$this->seed();
		Settings::update(
			array(
				'ad_cost'           => '',
				'return_anyway_pct' => 50,
				'cost_per_email'    => 2,
				'cost_per_whatsapp' => 1,
			)
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$data = Dashboard::data( '30' );
		$this->assertFalse( $data['savings']['has_estimate'] );
		ob_start();
		( new Dashboard() )->render();
		$html = ob_get_clean();
		$this->assertStringContainsString( 'never guesses this number', $html );
		$this->assertStringContainsString( 'Setup checklist', $html );

		// 2 orders × 50% × 300 = 300; − 100 discounts − (5 emails × 2 + 1 WhatsApp × 1) = 189.
		Settings::update( array( 'ad_cost' => 300 ) );
		$data = Dashboard::data( '30' );
		$this->assertSame( 189.0, $data['savings']['savings'] );
		ob_start();
		( new Dashboard() )->render();
		$html = ob_get_clean();
		$this->assertStringContainsString( 'Estimated', $html );
		$this->assertStringContainsString( '189', $html );
		$this->assertStringNotContainsString( 'This is negative', $html );

		// A low ad cost makes it negative, and it is shown as negative.
		Settings::update( array( 'ad_cost' => 10 ) );
		$this->assertSame( -101.0, Dashboard::data( '30' )['savings']['savings'] );
		ob_start();
		( new Dashboard() )->render();
		$html = ob_get_clean();
		$this->assertStringContainsString( 'This is negative', $html );
		$this->assertStringContainsString( 'is-negative', $html );
	}

	/**
	 * WooCommerce keeps email settings in memory; reload them after changing the option.
	 */
	private function reload_emails() {
		foreach ( WC()->mailer()->get_emails() as $email ) {
			$email->settings = array();
			$email->init_settings();
			$email->enabled = $email->get_option( 'enabled' );
		}
	}

	public function test_checklist_reflects_real_state() {
		update_option( 'woocommerce_almostout_reminder_settings', array( 'enabled' => 'no' ) );
		Settings::update( array( 'consent_enabled' => false, 'ad_cost' => '' ) );
		$this->reload_emails();
		$done = wp_list_pluck( Checklist::items(), 'done', 'key' );
		$this->assertSame(
			array(
				'refill_days'   => false,
				'consent'       => false,
				'email_enabled' => false,
				'test_email'    => false,
				'ad_cost'       => false,
				'scan'          => false,
			),
			$done
		);
		$this->assertFalse( Checklist::required_done() );

		$this->make_product( array( 'refill_days' => 30 ) );
		Settings::update( array( 'consent_enabled' => true ) );
		update_option( 'woocommerce_almostout_reminder_settings', array( 'enabled' => 'yes' ) );
		$this->reload_emails();
		update_option( TestEmail::SENT_OPT, time() );

		$done = wp_list_pluck( Checklist::items(), 'done', 'key' );
		$this->assertTrue( $done['refill_days'] );
		$this->assertTrue( $done['consent'] );
		$this->assertTrue( $done['email_enabled'] );
		$this->assertTrue( $done['test_email'] );
		$this->assertFalse( $done['ad_cost'] );
		$this->assertTrue( Checklist::required_done() );
	}

	/**
	 * A reminder that was interrupted while sending.
	 *
	 * @return object Reminder.
	 */
	private function interrupted_reminder() {
		$product = $this->make_product( array( 'refill_days' => 30 ) );
		$this->process( $this->make_order( array( 'items' => array( array( $product, 1 ) ), 'completed_days' => 25 ) ) );
		$reminder = $this->reminders_for( 'rahim@example.com' )[0];
		global $wpdb;
		$wpdb->update(
			Install::table( 'reminders' ),
			array(
				'reminder_state'      => Reminders::STATE_NEEDS_REVIEW,
				'reminder_claimed_at' => $this->ago( 1 ),
			),
			array( 'id' => $reminder->id )
		);
		Scheduler::instance()->unschedule( (int) $reminder->id, Scheduler::HOOK_SEND );
		return $reminder;
	}

	public function test_review_marked_sent_records_it_and_plans_followup() {
		Settings::update( array( 'followup_enabled' => true ) );
		$reminder = $this->interrupted_reminder();
		reset_phpmailer_instance();

		$this->assertTrue( Review::resolve( $reminder->id, 'reminder', 'sent' ) );
		$row = ( new Reminders() )->find( $reminder->id );
		$this->assertSame( Reminders::STATE_SENT, $row->reminder_state );
		$this->assertSame( $row->reminder_claimed_at, $row->reminder_sent_at );
		$this->assertSame( Reminders::STATE_SCHEDULED, $row->followup_state );
		$this->assertSame( 1, Events::count( Events::EMAIL_SENT, $reminder->id ) );
		$this->assertFalse( $this->next_send( $reminder->id ) );
		$this->assertCount( 0, $this->sent_mails() );

		// Already resolved: a second click changes nothing.
		$this->assertFalse( Review::resolve( $reminder->id, 'reminder', 'not_sent' ) );
		$this->assertSame( 1, Events::count( Events::EMAIL_SENT, $reminder->id ) );
	}

	public function test_review_marked_not_sent_never_resends() {
		$reminder = $this->interrupted_reminder();
		reset_phpmailer_instance();

		$this->assertTrue( Review::resolve( $reminder->id, 'reminder', 'not_sent' ) );
		$row = ( new Reminders() )->find( $reminder->id );
		$this->assertSame( Reminders::STATE_CANCELLED, $row->reminder_state );
		$this->assertSame( 'open', $row->status );
		$this->assertSame( 0, Events::count( Events::EMAIL_SENT, $reminder->id ) );
		$this->assertFalse( $this->next_send( $reminder->id ) );
		$this->assertFalse( Scheduler::instance()->maybe_schedule( (int) $reminder->id ) );
		$this->assertCount( 0, $this->sent_mails() );
	}
}
