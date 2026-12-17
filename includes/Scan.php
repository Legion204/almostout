<?php
/**
 * One-time scan of past orders, run in background batches.
 *
 * @package AlmostOut
 */

namespace AlmostOut;

defined( 'ABSPATH' ) || exit;

/**
 * Finds customers from the last 180 days who are due for a refill.
 *
 * Scanned reminders are shown on the "Due for refill" page only: they are never
 * emailed automatically, and consent is never taken from an old order.
 */
final class Scan {

	const OPTION     = 'almostout_scan';
	const HOOK_BATCH = 'almostout_scan_batch';
	const HOOK_ORDER = 'almostout_scan_order';
	const DAYS       = 180;
	const BATCH_SIZE = 25;

	/**
	 * Register hooks.
	 */
	public function register() {
		add_action( self::HOOK_BATCH, array( __CLASS__, 'run_batch' ) );
		add_action( self::HOOK_ORDER, array( __CLASS__, 'retry_order' ) );
	}

	/**
	 * Current scan state.
	 *
	 * @return array{status:string,started_at:string,finished_at:string,cutoff:int,page:int,orders:int,items:int}
	 */
	public static function state() {
		$state = get_option( self::OPTION, array() );
		return wp_parse_args(
			is_array( $state ) ? $state : array(),
			array(
				'status'      => 'idle',
				'started_at'  => '',
				'finished_at' => '',
				'cutoff'      => 0,
				'page'        => 1,
				'orders'      => 0,
				'items'       => 0,
			)
		);
	}

	/**
	 * Save state.
	 *
	 * @param array $state State.
	 */
	private static function save( array $state ) {
		update_option( self::OPTION, $state, false );
	}

	/**
	 * Whether a scan is running.
	 *
	 * @return bool
	 */
	public static function is_running() {
		return 'running' === self::state()['status'];
	}

	/**
	 * Start a scan. Safe to run again later: orders already tracked are skipped.
	 *
	 * @return bool False if one is already running or Action Scheduler is missing.
	 */
	public static function start() {
		if ( self::is_running() || ! function_exists( 'as_enqueue_async_action' ) ) {
			return false;
		}
		self::save(
			array(
				'status'      => 'running',
				'started_at'  => current_time( 'mysql', true ),
				'finished_at' => '',
				'cutoff'      => time() - self::DAYS * DAY_IN_SECONDS,
				'page'        => 1,
				'orders'      => 0,
				'items'       => 0,
			)
		);
		as_enqueue_async_action( self::HOOK_BATCH, array(), Scheduler::GROUP );
		return true;
	}

	/**
	 * Batch size.
	 *
	 * @return int
	 */
	private static function batch_size() {
		/**
		 * Filters how many orders one scan batch processes.
		 *
		 * @param int $size Orders per batch.
		 */
		return max( 1, (int) apply_filters( 'almostout_scan_batch_size', self::BATCH_SIZE ) );
	}

	/**
	 * Process one batch, oldest orders first so later orders close earlier items, then queue the next.
	 */
	public static function run_batch() {
		$state = self::state();
		if ( 'running' !== $state['status'] ) {
			return;
		}
		$size = self::batch_size();
		$ids  = wc_get_orders(
			array(
				'type'         => 'shop_order',
				'status'       => array( 'wc-completed', 'wc-processing' ),
				'date_created' => '>=' . (int) $state['cutoff'],
				'orderby'      => 'date',
				'order'        => 'ASC',
				'limit'        => $size,
				'paged'        => (int) $state['page'],
				'return'       => 'ids',
			)
		);

		foreach ( $ids as $order_id ) {
			$created = Scheduler::instance()->scan_order( wc_get_order( $order_id ) );
			if ( false === $created ) {
				as_schedule_single_action( time() + MINUTE_IN_SECONDS, self::HOOK_ORDER, array( (int) $order_id ), Scheduler::GROUP );
				$created = 0;
			}
			++$state['orders'];
			$state['items'] += (int) $created;
		}

		if ( count( $ids ) < $size ) {
			$state['status']      = 'done';
			$state['finished_at'] = current_time( 'mysql', true );
			self::save( $state );
			return;
		}
		++$state['page'];
		self::save( $state );
		as_enqueue_async_action( self::HOOK_BATCH, array(), Scheduler::GROUP );
	}

	/**
	 * Retry one order whose contact was busy.
	 *
	 * @param int $order_id Order ID.
	 */
	public static function retry_order( $order_id ) {
		$created = Scheduler::instance()->scan_order( wc_get_order( $order_id ) );
		if ( $created ) {
			$state           = self::state();
			$state['items'] += (int) $created;
			self::save( $state );
		}
	}
}
