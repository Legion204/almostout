<?php
/**
 * Base for the QA suite (tests/qa): helpers on top of the integration TestCase.
 *
 * @package AlmostOut\Tests
 */

namespace AlmostOut\Tests\QA;

use AlmostOut\Install;
use AlmostOut\Repository\Reminders;
use AlmostOut\Scheduler;
use AlmostOut\Tests\TestCase;

/**
 * QA test base.
 */
abstract class QaTestCase extends TestCase {

	/**
	 * Every test starts with an empty mailbox.
	 */
	public function set_up() {
		parent::set_up();
		reset_phpmailer_instance();
	}

	/**
	 * First reminder row of a customer (fails the test if there is none).
	 *
	 * @param string $email Email.
	 * @return object
	 */
	protected function reminder( $email = 'rahim@example.com' ) {
		$rows = $this->reminders_for( $email );
		$this->assertNotEmpty( $rows, 'expected a reminder for ' . $email );
		return $rows[0];
	}

	/**
	 * Fresh reminder row.
	 *
	 * @param int $id Reminder ID.
	 * @return object|null
	 */
	protected function fresh( $id ) {
		return ( new Reminders() )->find( (int) $id );
	}

	/**
	 * Items of a reminder.
	 *
	 * @param int $id Reminder ID.
	 * @return object[]
	 */
	protected function items( $id ) {
		return ( new Reminders() )->items( (int) $id );
	}

	/**
	 * Action Scheduler actions of a hook for a reminder, by status.
	 *
	 * @param string $hook        Hook.
	 * @param int    $reminder_id Reminder ID.
	 * @param string $status      pending|complete|failed|canceled|'' (any).
	 * @return int[]
	 */
	protected function actions( $hook, $reminder_id, $status = 'pending' ) {
		$query = array(
			'hook'     => $hook,
			'args'     => array( (int) $reminder_id ),
			'group'    => Scheduler::GROUP,
			'per_page' => 50,
		);
		if ( '' !== $status ) {
			$query['status'] = $status;
		}
		return array_map( 'intval', as_get_scheduled_actions( $query, 'ids' ) );
	}

	/**
	 * Events of a type for a reminder.
	 *
	 * @param int $reminder_id Reminder ID.
	 * @return string[] Event types in order.
	 */
	protected function events( $reminder_id ) {
		global $wpdb;
		return $wpdb->get_col( $wpdb->prepare( 'SELECT type FROM %i WHERE reminder_id = %d ORDER BY id', Install::table( 'events' ), $reminder_id ) );
	}

	/**
	 * A completed, processed order with one product line.
	 *
	 * @param \WC_Product $product Product.
	 * @param int         $qty     Quantity.
	 * @param array       $args    make_order() overrides.
	 * @return \WC_Order
	 */
	protected function completed( $product, $qty = 1, array $args = array() ) {
		$order = $this->make_order( array_merge( array( 'items' => array( array( $product, $qty ) ) ), $args ) );
		$this->process( $order );
		return $order;
	}

	/**
	 * AlmostOut emails (reminder / follow-up) sent to an address; WooCommerce's own order
	 * emails are left out.
	 *
	 * @param string $to Recipient.
	 * @return array
	 */
	protected function mails_to( $to ) {
		return array_values(
			array_filter(
				tests_retrieve_phpmailer_instance()->mock_sent,
				static function ( $m ) use ( $to ) {
					if ( false === strpos( $m['body'], 'almostout_reorder=' ) ) {
						return false;
					}
					foreach ( (array) $m['to'] as $r ) {
						if ( false !== stripos( is_array( $r ) ? $r[0] : $r, $to ) ) {
							return true;
						}
					}
					return false;
				}
			)
		);
	}

	/**
	 * Make the reminder due to be sent now (run-out date in 2 days).
	 *
	 * @param int $id Reminder ID.
	 */
	protected function make_due_now( $id ) {
		( new Reminders() )->update( (int) $id, array( 'due_at' => gmdate( 'Y-m-d H:i:s', time() + 2 * DAY_IN_SECONDS ) ) );
	}
}
