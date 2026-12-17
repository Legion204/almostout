<?php
/**
 * Follow-up email with a unique coupon (optional, off by default).
 *
 * @package AlmostOut
 */

namespace AlmostOut\Emails;

defined( 'ABSPATH' ) || exit;

/**
 * Sent once, some days after the run-out date, only if the customer has not reordered.
 */
class FollowupEmail extends ReminderEmail {

	/**
	 * ID, title and description.
	 */
	protected function setup() {
		$this->id          = 'almostout_followup';
		$this->title       = __( 'AlmostOut: follow-up with coupon', 'almostout' );
		$this->description = __( 'Optional. Sent once, a few days after a customer was likely to run out, only if they have not reordered. Contains a unique single-use coupon that the reorder link applies automatically. Turn it on in AlmostOut > Settings.', 'almostout' );
	}

	/**
	 * Default subject.
	 *
	 * @return string
	 */
	public function get_default_subject() {
		return __( '{first_name}, {discount} off your {products} refill', 'almostout' );
	}

	/**
	 * Default heading.
	 *
	 * @return string
	 */
	public function get_default_heading() {
		return __( 'Still running low? Here is a little thank-you', 'almostout' );
	}

	/**
	 * Default body.
	 *
	 * @return string
	 */
	public function get_default_body() {
		return __( 'You may have run out of the items below by now. If you would like to restock, here is a discount for your refill.', 'almostout' );
	}
}
