<?php
/**
 * Base test case with helpers.
 *
 * @package AlmostOut\Tests
 */

namespace AlmostOut\Tests;

/**
 * Integration test base.
 */
abstract class TestCase extends \WP_UnitTestCase {

	/**
	 * Most tests were written for opt-in mode; OptOutTest covers the default opt-out mode.
	 */
	public function set_up() {
		parent::set_up();
		\AlmostOut\Settings::update( array( 'consent_mode' => 'opt_in' ) );
	}

	/**
	 * Create a simple product.
	 *
	 * @param array $props Extra props: refill_days, price, stock_status.
	 * @return \WC_Product_Simple
	 */
	protected function make_product( array $props = array() ) {
		$product = new \WC_Product_Simple();
		$product->set_name( isset( $props['name'] ) ? $props['name'] : 'Test Ghee 500g' );
		$product->set_regular_price( isset( $props['price'] ) ? $props['price'] : '10' );
		$product->set_status( 'publish' );
		if ( isset( $props['stock_status'] ) ) {
			$product->set_stock_status( $props['stock_status'] );
		}
		if ( isset( $props['refill_days'] ) ) {
			$product->update_meta_data( \AlmostOut\Product\RefillFields::META_KEY, $props['refill_days'] );
		}
		$product->save();
		return $product;
	}

	/**
	 * Create an order.
	 *
	 * @param array $args {
	 *     @type array  $items          [ [ WC_Product, qty ], ... ].
	 *     @type string $email          Billing email ('' for none).
	 *     @type string $phone          Billing phone.
	 *     @type bool   $consent        Consent ticked.
	 *     @type string $consent_date   Consent date (UTC) override.
	 *     @type float  $completed_days Days ago the order was completed (negative = future, not used).
	 *     @type float  $created_days   Days ago the order was created (defaults to completed + 2).
	 *     @type string $status         Final status (default completed).
	 * }
	 * @return \WC_Order
	 */
	protected function make_order( array $args ) {
		$args  = array_merge(
			array(
				'items'          => array(),
				'email'          => 'rahim@example.com',
				'phone'          => '01712345678',
				'first_name'     => 'Rahim',
				'consent'        => true,
				'consent_date'   => null,
				'completed_days' => 0,
				'created_days'   => null,
				'status'         => 'completed',
			),
			$args
		);
		$completed = time() - (int) round( $args['completed_days'] * DAY_IN_SECONDS );
		$created   = null === $args['created_days'] ? $completed - 2 * DAY_IN_SECONDS : time() - (int) round( $args['created_days'] * DAY_IN_SECONDS );

		$order = new \WC_Order();
		$order->set_billing_email( $args['email'] );
		$order->set_billing_phone( $args['phone'] );
		$order->set_billing_first_name( $args['first_name'] );
		$order->set_billing_country( 'BD' );
		foreach ( $args['items'] as $row ) {
			$order->add_product( $row[0], $row[1] );
		}
		$order->calculate_totals( false );
		if ( $args['consent'] ) {
			$order->update_meta_data( \AlmostOut\Checkout\Consent::META_CONSENT, 'yes' );
			$order->update_meta_data( \AlmostOut\Checkout\Consent::META_TEXT, 'Remind me' );
			$order->update_meta_data( \AlmostOut\Checkout\Consent::META_DATE, $args['consent_date'] ? $args['consent_date'] : gmdate( 'Y-m-d H:i:s', $created ) );
		}
		$order->set_date_created( $created );
		$order->save();
		if ( 'pending' !== $args['status'] ) {
			$order->set_status( $args['status'] );
			if ( 'completed' === $args['status'] ) {
				$order->set_date_completed( $completed );
			}
			$order->save();
			if ( 'completed' === $args['status'] ) {
				$order->set_date_completed( $completed );
				$order->save();
			}
		}
		return wc_get_order( $order->get_id() );
	}

	/**
	 * Run the order processor (normally an async Action Scheduler job).
	 *
	 * @param \WC_Order $order Order.
	 */
	protected function process( $order ) {
		\AlmostOut\Scheduler::instance()->process_order( $order->get_id() );
	}

	/**
	 * Reminder rows for a contact email.
	 *
	 * @param string $email Email.
	 * @return object[]
	 */
	protected function reminders_for( $email ) {
		global $wpdb;
		$contact = ( new \AlmostOut\Repository\Contacts() )->find_by_email( $email );
		if ( ! $contact ) {
			return array();
		}
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE contact_id = %d ORDER BY id', \AlmostOut\Install::table( 'reminders' ), $contact->id ) );
	}

	/**
	 * Pending send actions for a reminder.
	 *
	 * @param int    $reminder_id Reminder ID.
	 * @param string $hook        Hook.
	 * @return int|false Next timestamp or false.
	 */
	protected function next_send( $reminder_id, $hook = \AlmostOut\Scheduler::HOOK_SEND ) {
		return as_next_scheduled_action( $hook, array( (int) $reminder_id ), \AlmostOut\Scheduler::GROUP );
	}

	/**
	 * Emails captured by the mock mailer whose subject contains $needle.
	 *
	 * @param string $needle Subject fragment.
	 * @return array
	 */
	protected function sent_mails( $needle = '' ) {
		$mailer = tests_retrieve_phpmailer_instance();
		$out    = array();
		foreach ( $mailer->mock_sent as $mail ) {
			if ( '' === $needle || false !== strpos( $mail['subject'], $needle ) ) {
				$out[] = $mail;
			}
		}
		return $out;
	}

	/**
	 * UTC datetime helper.
	 *
	 * @param string $time Time string.
	 * @return \DateTimeImmutable
	 */
	protected function utc( $time ) {
		return new \DateTimeImmutable( $time, new \DateTimeZone( 'UTC' ) );
	}
}
