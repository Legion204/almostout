<?php
/**
 * Estimated ad savings.
 *
 * @package AlmostOut
 */

namespace AlmostOut\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Estimated savings = (orders via reminders × (1 − share who would have returned anyway) × ad cost per order)
 *                     − AlmostOut discounts − message costs.
 *
 * Always an estimate. The result may be negative and is never clamped. Without an ad cost
 * entered by the store owner there is no estimate: no default is ever assumed.
 */
final class Savings {

	/**
	 * Calculate.
	 *
	 * @param array $in {
	 *     Inputs.
	 *
	 *     @type int        $orders            Orders placed via a reminder link or AlmostOut coupon.
	 *     @type float      $return_anyway_pct Percent of those customers who would have come back anyway (0–100).
	 *     @type float|null $ad_cost           Ad cost to win back one order; null when not entered.
	 *     @type float      $discounts         AlmostOut coupon discounts on those orders.
	 *     @type int        $emails            Reminder and follow-up emails sent.
	 *     @type float      $cost_per_email    Cost per email.
	 *     @type int        $whatsapp          WhatsApp messages opened.
	 *     @type float      $cost_per_whatsapp Cost per WhatsApp message.
	 * }
	 * @return array{has_estimate:bool,incremental_orders:float,ad_value:float|null,discounts:float,message_costs:float,savings:float|null}
	 */
	public static function calculate( array $in ) {
		$in = array_merge(
			array(
				'orders'            => 0,
				'return_anyway_pct' => 50,
				'ad_cost'           => null,
				'discounts'         => 0,
				'emails'            => 0,
				'cost_per_email'    => 0,
				'whatsapp'          => 0,
				'cost_per_whatsapp' => 0,
			),
			$in
		);

		$share       = 1 - min( 100, max( 0, (float) $in['return_anyway_pct'] ) ) / 100;
		$incremental = max( 0, (int) $in['orders'] ) * $share;
		$discounts   = max( 0, (float) $in['discounts'] );
		$messages    = max( 0, (int) $in['emails'] ) * max( 0, (float) $in['cost_per_email'] )
			+ max( 0, (int) $in['whatsapp'] ) * max( 0, (float) $in['cost_per_whatsapp'] );

		$has      = null !== $in['ad_cost'] && '' !== $in['ad_cost'] && is_numeric( $in['ad_cost'] );
		$ad_value = $has ? $incremental * max( 0, (float) $in['ad_cost'] ) : null;

		return array(
			'has_estimate'       => $has,
			'incremental_orders' => round( $incremental, 2 ),
			'ad_value'           => null === $ad_value ? null : round( $ad_value, 2 ),
			'discounts'          => round( $discounts, 2 ),
			'message_costs'      => round( $messages, 2 ),
			'savings'            => null === $ad_value ? null : round( $ad_value - $discounts - $messages, 2 ),
		);
	}
}
