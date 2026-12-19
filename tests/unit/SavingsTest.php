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

	public function test_formula() {
		$r = Savings::calculate(
			array(
				'orders'            => 10,
				'return_anyway_pct' => 50,
				'ad_cost'           => 200,
				'discounts'         => 300,
				'emails'            => 100,
				'cost_per_email'    => 1,
				'whatsapp'          => 5,
				'cost_per_whatsapp' => 2,
			)
		);
		$this->assertTrue( $r['has_estimate'] );
		$this->assertSame( 5.0, $r['incremental_orders'] );
		$this->assertSame( 1000.0, $r['ad_value'] );
		$this->assertSame( 300.0, $r['discounts'] );
		$this->assertSame( 110.0, $r['message_costs'] );
		$this->assertSame( 590.0, $r['savings'] );
	}

	public function test_negative_result_is_not_clamped() {
		$r = Savings::calculate(
			array(
				'orders'            => 1,
				'return_anyway_pct' => 50,
				'ad_cost'           => 100,
				'discounts'         => 180,
				'emails'            => 40,
				'cost_per_email'    => 0.5,
			)
		);
		$this->assertSame( -150.0, $r['savings'] );
	}

	public function test_no_ad_cost_means_no_estimate() {
		foreach ( array( null, '', 'abc' ) as $missing ) {
			$r = Savings::calculate(
				array(
					'orders'    => 10,
					'ad_cost'   => $missing,
					'discounts' => 50,
				)
			);
			$this->assertFalse( $r['has_estimate'] );
			$this->assertNull( $r['ad_value'] );
			$this->assertNull( $r['savings'] );
			$this->assertSame( 50.0, $r['discounts'] );
		}
		// Zero is a real answer, not a missing one.
		$r = Savings::calculate(
			array(
				'orders'    => 10,
				'ad_cost'   => 0,
				'discounts' => 50,
			)
		);
		$this->assertTrue( $r['has_estimate'] );
		$this->assertSame( -50.0, $r['savings'] );
	}

	public function test_return_anyway_share_is_clamped() {
		$this->assertSame( 0.0, Savings::calculate( array( 'orders' => 4, 'return_anyway_pct' => 150, 'ad_cost' => 10 ) )['savings'] );
		$this->assertSame( 40.0, Savings::calculate( array( 'orders' => 4, 'return_anyway_pct' => -5, 'ad_cost' => 10 ) )['savings'] );
		$this->assertSame( 0.0, Savings::calculate( array( 'orders' => 0, 'ad_cost' => 10 ) )['savings'] );
	}
}
