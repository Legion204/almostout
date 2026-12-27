<?php
/**
 * QA: activation, deactivation, reactivation, missing WooCommerce, HPOS declaration.
 *
 * @package AlmostOut\Tests
 */

namespace AlmostOut\Tests\QA;

use AlmostOut\Install;
use AlmostOut\Plugin;
use AlmostOut\Scheduler;
use AlmostOut\Settings;

/**
 * Activation lifecycle.
 */
class ActivationTest extends QaTestCase {

	/**
	 * Whether a real table exists.
	 *
	 * @param string $suffix Suffix.
	 * @return bool
	 */
	private function table_exists( $suffix ) {
		global $wpdb;
		$name = Install::table( $suffix );
		return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $name ) ) === $name;
	}

	public function test_activation_on_a_clean_site_creates_tables_and_default_settings() {
		global $wpdb;
		// Real DDL on the test database only (the suite normally rewrites it to temporary tables).
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		foreach ( Install::TABLES as $suffix ) {
			$wpdb->query( 'DROP TABLE IF EXISTS ' . Install::table( $suffix ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}
		delete_option( Install::DB_VERSION_OPTION );
		delete_option( Settings::OPTION );

		Install::activate();

		foreach ( Install::TABLES as $suffix ) {
			$this->assertTrue( $this->table_exists( $suffix ), $suffix );
		}
		$this->assertSame( Install::DB_VERSION, get_option( Install::DB_VERSION_OPTION ) );
		$this->assertSame( Settings::defaults(), get_option( Settings::OPTION ) );
		$this->assertTrue( Settings::get( 'auto_send' ) );
		$this->assertSame( 'opt_out', Settings::get( 'consent_mode' ) );
		$this->assertFalse( Settings::get( 'followup_enabled' ) );
	}

	public function test_activation_keeps_existing_settings() {
		Settings::update( array( 'reminder_days_before' => 9 ) );
		Install::activate();
		$this->assertSame( 9, Settings::get( 'reminder_days_before' ) );
	}

	public function test_deactivation_stops_every_job_and_keeps_all_data() {
		$product = $this->make_product( array( 'refill_days' => 30 ) );
		$this->completed( $product );
		$id = (int) $this->reminder()->id;
		$this->assertNotFalse( $this->next_send( $id ) );
		as_schedule_recurring_action( time() + HOUR_IN_SECONDS, HOUR_IN_SECONDS, Scheduler::HOOK_SWEEP, array(), Scheduler::GROUP );
		as_schedule_single_action( time() + 10, 'someone_elses_hook', array(), 'other-group' );

		Install::deactivate();

		$this->assertFalse( $this->next_send( $id ) );
		$this->assertFalse( as_next_scheduled_action( Scheduler::HOOK_SWEEP, array(), Scheduler::GROUP ) );
		$this->assertNotFalse( as_next_scheduled_action( 'someone_elses_hook', array(), 'other-group' ), 'other plugins\' jobs are untouched' );
		$this->assertCount( 1, $this->reminders_for( 'rahim@example.com' ) );
		$this->assertSame( 'scheduled', $this->fresh( $id )->reminder_state, 'data is kept' );
		$this->assertNotFalse( get_option( Settings::OPTION ) );
	}

	/**
	 * Regression for BUG-1: deactivate + reactivate left every planned reminder "scheduled"
	 * with no job behind it, so it was never sent.
	 */
	public function test_reactivation_restores_the_planned_reminder_jobs() {
		Settings::update( array( 'followup_enabled' => true ) );
		$product = $this->make_product( array( 'refill_days' => 30 ) );
		$this->completed( $product );
		$this->completed( $this->make_product( array( 'refill_days' => 30 ) ), 1, array( 'email' => 'second@example.com' ) );
		$id      = (int) $this->reminder()->id;
		$second  = (int) $this->reminder( 'second@example.com' )->id;
		$planned = $this->next_send( $id );

		// The second customer already got the reminder; a follow-up is planned.
		$this->make_due_now( $second );
		\AlmostOut\Scheduler::instance()->maybe_schedule( $second );
		$this->assertSame( 'sent', ( new \AlmostOut\Sender() )->send_reminder( $second ) );
		$this->assertNotFalse( $this->next_send( $second, Scheduler::HOOK_FOLLOWUP ) );

		Install::deactivate();
		Install::activate();
		$this->assertSame( 10, has_action( 'action_scheduler_init', array( Scheduler::instance(), 'maybe_restore_jobs' ) ) );
		Scheduler::instance()->maybe_restore_jobs(); // The next request, once Action Scheduler is ready.
		$this->assertFalse( get_option( Install::RESTORE_JOBS_OPTION ), 'runs once' );

		$this->assertSame( 'scheduled', $this->fresh( $id )->reminder_state );
		$this->assertSame( $planned, $this->next_send( $id ), 'the reminder job is back, at the same time' );
		$this->assertNotFalse( $this->next_send( $second, Scheduler::HOOK_FOLLOWUP ), 'the follow-up job is back' );
	}

	/**
	 * Regression for BUG-1: a reminder whose due date passed while the plugin was off is
	 * not emailed late; it waits on the Due page, like every overdue reminder.
	 */
	public function test_reactivation_does_not_email_reminders_that_became_overdue() {
		$product = $this->make_product( array( 'refill_days' => 30 ) );
		$this->completed( $product );
		$id = (int) $this->reminder()->id;
		Install::deactivate();
		( new \AlmostOut\Repository\Reminders() )->update( $id, array( 'due_at' => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ) );
		Install::activate();
		Scheduler::instance()->maybe_restore_jobs();
		$this->assertFalse( $this->next_send( $id ) );
		$this->assertSame( 'none', $this->fresh( $id )->reminder_state );
		$this->assertSame( 'open', $this->fresh( $id )->status, 'still listed on the Due page' );
	}

	public function test_restoring_jobs_twice_never_duplicates_a_job() {
		$product = $this->make_product( array( 'refill_days' => 30 ) );
		$this->completed( $product );
		$id = (int) $this->reminder()->id;
		$this->assertSame( 0, Scheduler::instance()->recover_jobs()['restored'], 'nothing missing: nothing added' );
		Install::deactivate();
		$this->assertSame( 1, Scheduler::instance()->recover_jobs()['restored'] );
		$this->assertSame( 0, Scheduler::instance()->recover_jobs()['restored'] );
		$this->assertCount( 1, $this->actions( Scheduler::HOOK_SEND, $id ) );
	}

	public function test_without_woocommerce_only_a_notice_is_shown_to_admins() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		ob_start();
		Plugin::missing_woocommerce_notice();
		$this->assertStringContainsString( 'needs WooCommerce', ob_get_clean() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		ob_start();
		Plugin::missing_woocommerce_notice();
		$this->assertSame( '', ob_get_clean() );
	}

	public function test_declares_hpos_and_block_checkout_compatibility() {
		$features = wc_get_container()->get( \Automattic\WooCommerce\Internal\Features\FeaturesController::class );
		foreach ( array( 'custom_order_tables', 'cart_checkout_blocks' ) as $feature ) {
			$plugins = $features->get_compatible_plugins_for_feature( $feature );
			$this->assertContains( 'almostout/almostout.php', $plugins['compatible'], $feature );
		}
	}
}
