<?php
/**
 * Savings formula.
 *
 * @package AlmostOut\Tests
 */

namespace AlmostOut\Tests\Unit;

use AlmostOut\Domain\Savings;
use PHPUnit\Framework\TestCase;

/**
 * Savings tests.
 */
class SavingsTest extends TestCase {

	/**
	 * Calculate with everything known; override what a test is about.
	 *
	 * @param array $in Overrides.
	 * @return array
	 */
	private function calculate( array $in = array() ) {
		return Savings::calculate(
			array_merge(
				array(
					'orders'            => 10,
					'return_anyway_pct' => 40,
					'ad_cost'           => 200,
					'discounts'         => 300,
					'emails'            => 100,
					'cost_per_email'    => 1,
					'whatsapp'          => 5,
					'cost_per_whatsapp' => 2,
				),
				$in
			)
		);
	}

	public function test_positive_savings_and_every_part() {
		$this->assertSame(
			array(
				'status'             => Savings::STATUS_COMPLETE,
				'missing'            => array(),
				'orders'             => 10,
				'organic_orders'     => 4.0,
				'incremental_orders' => 6.0,
				'ad_value'           => 1200.0,
				'discounts'          => 300.0,
				'message_costs'      => 110.0,
				'before_messages'    => 900.0,
				'savings'            => 790.0,
			),
			$this->calculate()
		);
	}

	public function test_organic_rate_of_0_and_100_percent() {
		$none = $this->calculate( array( 'return_anyway_pct' => 0 ) );
		$this->assertSame( 0.0, $none['organic_orders'] );
		$this->assertSame( 10.0, $none['incremental_orders'] );
		$this->assertSame( 1590.0, $none['savings'] );

		$all = $this->calculate( array( 'return_anyway_pct' => 100 ) );
		$this->assertSame( 0.0, $all['incremental_orders'] );
		$this->assertSame( 0.0, $all['ad_value'] );
		$this->assertSame( -410.0, $all['savings'], 'only the costs are left' );
	}

	public function test_missing_acquisition_cost_or_organic_rate_means_no_figure() {
		foreach ( array( null, '', 'abc' ) as $missing ) {
			$r = $this->calculate( array( 'ad_cost' => $missing ) );
			$this->assertSame( Savings::STATUS_SETUP, $r['status'] );
			$this->assertSame( array( 'ad_cost' ), $r['missing'] );
			$this->assertNull( $r['ad_value'] );
			$this->assertNull( $r['before_messages'] );
			$this->assertNull( $r['savings'] );
			$this->assertSame( 6.0, $r['incremental_orders'], 'what is known is still reported' );
			$this->assertSame( 300.0, $r['discounts'] );
		}
		$r = $this->calculate( array( 'return_anyway_pct' => null ) );
		$this->assertSame( Savings::STATUS_SETUP, $r['status'] );
		$this->assertSame( array( 'return_anyway_pct' ), $r['missing'] );
		$this->assertNull( $r['organic_orders'] );
		$this->assertNull( $r['savings'] );
	}

	public function test_zero_acquisition_cost_is_a_real_value() {
		foreach ( array( 0, 0.0, '0' ) as $zero ) {
			$r = $this->calculate( array( 'ad_cost' => $zero ) );
			$this->assertSame( Savings::STATUS_COMPLETE, $r['status'] );
			$this->assertSame( 0.0, $r['ad_value'] );
			$this->assertSame( -410.0, $r['savings'] );
		}
	}

	public function test_missing_message_costs_are_unavailable_not_zero() {
		$r = $this->calculate( array( 'cost_per_email' => null ) );
		$this->assertSame( Savings::STATUS_PARTIAL, $r['status'] );
		$this->assertSame( array( 'cost_per_email' ), $r['missing'] );
		$this->assertNull( $r['message_costs'], 'the WhatsApp part alone is not the messaging cost' );
		$this->assertNull( $r['savings'] );
		$this->assertSame( 900.0, $r['before_messages'] );

		$r = $this->calculate( array( 'cost_per_whatsapp' => null ) );
		$this->assertNull( $r['message_costs'] );

		// A channel that was not used needs no cost, and an entered 0 is free.
		$r = $this->calculate( array( 'whatsapp' => 0, 'cost_per_whatsapp' => null, 'cost_per_email' => 0 ) );
		$this->assertSame( Savings::STATUS_COMPLETE, $r['status'] );
		$this->assertSame( 0.0, $r['message_costs'] );
		$this->assertSame( 900.0, $r['savings'] );
	}

	public function test_no_orders_is_an_empty_state_without_a_figure() {
		$r = $this->calculate( array( 'orders' => 0, 'discounts' => 0 ) );
		$this->assertSame( Savings::STATUS_EMPTY, $r['status'] );
		$this->assertNull( $r['savings'] );
		$this->assertNull( $r['before_messages'] );
		$this->assertSame( 110.0, $r['message_costs'] );
	}

	public function test_small_amounts_are_not_lost() {
		$r = $this->calculate( array( 'emails' => 3, 'cost_per_email' => 0.0004, 'whatsapp' => 0 ) );
		$this->assertSame( 0.0012, $r['message_costs'] );
		$this->assertSame( 899.9988, $r['savings'] );
	}
}
