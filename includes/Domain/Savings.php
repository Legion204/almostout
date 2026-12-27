<?php
/**
 * Estimated net acquisition savings.
 *
 * @package AlmostOut
 */

namespace AlmostOut\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Estimated net acquisition savings =
 *     (reminder-attributed orders × (1 − organic reorder rate) × average customer acquisition cost)
 *     − redeemed coupon discounts − messaging costs.
 *
 * Always an estimate. The result may be negative and is never clamped. A value the store owner
 * has not entered is null, never a default: the figures that depend on it are null too.
 */
final class Savings {

	/**
	 * The acquisition cost or the organic reorder rate is not set.
	 */
	const STATUS_SETUP = 'setup';

	/**
	 * No attributed orders in the period.
	 */
	const STATUS_EMPTY = 'empty';

	/**
	 * Messages were sent on a channel without a cost, so only the figure before messaging costs is known.
	 */
	const STATUS_PARTIAL = 'partial';

	/**
	 * Everything is known.
	 */
	const STATUS_COMPLETE = 'complete';

	/**
	 * Calculate.
	 *
	 * @param array $in {
	 *     Inputs.
	 *
	 *     @type int        $orders            Unique orders attributed to reminders.
	 *     @type float|null $return_anyway_pct Organic reorder rate (0–100); null when not entered.
	 *     @type float|null $ad_cost           Average customer acquisition cost; null when not entered.
	 *     @type float      $discounts         AlmostOut coupon discounts redeemed on those orders.
	 *     @type int        $emails            Reminder and follow-up emails sent.
	 *     @type float|null $cost_per_email    Cost per email; null when not entered.
	 *     @type int        $whatsapp          WhatsApp messages opened.
	 *     @type float|null $cost_per_whatsapp Cost per WhatsApp message; null when not entered.
	 * }
	 * @return array{status:string,missing:string[],orders:int,organic_orders:float|null,incremental_orders:float|null,ad_value:float|null,discounts:float,message_costs:float|null,before_messages:float|null,savings:float|null}
	 */
	public static function calculate( array $in ) {
		$in = array_merge(
			array(
				'orders'            => 0,
				'return_anyway_pct' => null,
				'ad_cost'           => null,
				'discounts'         => 0,
				'emails'            => 0,
				'cost_per_email'    => null,
				'whatsapp'          => 0,
				'cost_per_whatsapp' => null,
			),
			$in
		);

		$orders    = max( 0, (int) $in['orders'] );
		$discounts = max( 0, (float) $in['discounts'] );
		$rate      = self::known( $in['return_anyway_pct'] );
		$cac       = self::known( $in['ad_cost'] );
		$missing   = array();

		$organic     = null === $rate ? null : $orders * min( 100, $rate ) / 100;
		$incremental = null === $organic ? null : $orders - $organic;
		$ad_value    = null === $incremental || null === $cac ? null : $incremental * $cac;
		$before      = null === $ad_value ? null : $ad_value - $discounts;

		foreach ( array( 'ad_cost', 'return_anyway_pct' ) as $key ) {
			if ( null === self::known( $in[ $key ] ) ) {
				$missing[] = $key;
			}
		}

		// A channel that sent nothing costs nothing, with or without a cost per message.
		$messages = 0.0;
		foreach ( array(
			'cost_per_email'    => 'emails',
			'cost_per_whatsapp' => 'whatsapp',
		) as $key => $count ) {
			$sent = max( 0, (int) $in[ $count ] );
			$cost = self::known( $in[ $key ] );
			if ( $sent && null === $cost ) {
				$missing[] = $key;
				$messages  = null;
			} elseif ( $sent && null !== $messages ) {
				$messages += $sent * $cost;
			}
		}

		if ( null === $ad_value ) {
			$status = self::STATUS_SETUP;
		} elseif ( ! $orders ) {
			$status = self::STATUS_EMPTY;
		} else {
			$status = null === $messages ? self::STATUS_PARTIAL : self::STATUS_COMPLETE;
		}

		return array(
			'status'             => $status,
			'missing'            => $missing,
			'orders'             => $orders,
			'organic_orders'     => self::round( $organic ),
			'incremental_orders' => self::round( $incremental ),
			'ad_value'           => self::round( $ad_value ),
			'discounts'          => self::round( $discounts ),
			'message_costs'      => self::round( $messages ),
			'before_messages'    => $orders ? self::round( $before ) : null,
			'savings'            => self::STATUS_COMPLETE === $status ? self::round( $before - $messages ) : null,
		);
	}

	/**
	 * A number the owner entered, or null. Zero is a real answer.
	 *
	 * @param mixed $value Value.
	 * @return float|null
	 */
	private static function known( $value ) {
		return is_numeric( $value ) ? max( 0.0, (float) $value ) : null;
	}

	/**
	 * Remove floating-point noise. Four decimals keep small message costs and every currency exact.
	 *
	 * @param float|null $value Value.
	 * @return float|null
	 */
	private static function round( $value ) {
		return null === $value ? null : round( $value, 4 ) + 0.0; // Adding 0.0 turns -0.0 into 0.0.
	}
}
