<?php
/**
 * Emails read naturally when the customer has no first name.
 *
 * @package AlmostOut\Tests
 */

namespace AlmostOut\Tests\Integration;

use AlmostOut\Admin\TestEmail;
use AlmostOut\Emails\ReminderEmail;
use AlmostOut\Tests\TestCase;

/**
 * First name handling.
 */
class EmailNameTest extends TestCase {

	public function test_drop_first_name() {
		$cases = array(
			'{first_name}, running low on {products}?'        => 'Running low on {products}?',
			'{first_name}, {discount} off your {products} refill' => '{discount} off your {products} refill',
			'Hi {first_name}, you may be almost out.'         => 'Hi, you may be almost out.',
			'Thanks. {first_name}, here is your link'         => 'Thanks. Here is your link',
			'Hello {first_name}!'                             => 'Hello!',
			'No name here'                                    => 'No name here',
			'{first_name}: ölçü'                              => 'Ölçü',
		);
		foreach ( $cases as $in => $out ) {
			$this->assertSame( $out, ReminderEmail::drop_first_name( $in ), $in );
		}
	}

	/**
	 * Send a reminder and return the last subject.
	 *
	 * @param mixed $first_name First name.
	 * @return string
	 */
	private function subject_for( $first_name ) {
		reset_phpmailer_instance();
		$email = WC()->mailer()->get_emails()['AlmostOut_Reminder_Email'];
		$email->enabled = 'yes';
		$this->assertTrue(
			$email->trigger(
				array(
					'recipient'  => 'rahim@example.com',
					'first_name' => $first_name,
					'items'      => array(
						array(
							'name'     => 'Ghee',
							'quantity' => 1,
						),
					),
				)
			)
		);
		return tests_retrieve_phpmailer_instance()->get_sent()->subject;
	}

	public function test_subject_with_and_without_name() {
		$this->assertSame( 'Rahim, running low on Ghee?', $this->subject_for( 'Rahim' ) );
		$this->assertSame( 'Running low on Ghee?', $this->subject_for( '' ) );
		$this->assertSame( 'Running low on Ghee?', $this->subject_for( null ) );
		$this->assertSame( 'Running low on Ghee?', $this->subject_for( '   ' ) );
	}

	public function test_test_email_without_a_logged_in_user() {
		wp_set_current_user( 0 );
		$this->make_product( array( 'name' => 'Sold Out Tea', 'refill_days' => 30, 'stock_status' => 'outofstock' ) );
		$this->make_product( array( 'name' => 'Ghee', 'refill_days' => 30 ) );
		reset_phpmailer_instance();
		$email          = WC()->mailer()->get_emails()['AlmostOut_Reminder_Email'];
		$email->enabled = 'yes';

		$this->assertTrue( TestEmail::send( 'owner@example.com' ) );
		$sent = tests_retrieve_phpmailer_instance()->get_sent();
		$this->assertSame( '[Test] Running low on Ghee?', $sent->subject );
		$this->assertStringNotContainsString( 'Sold Out Tea', $sent->body );
	}

	public function test_the_button_uses_the_shop_colour_with_readable_text() {
		$emails = WC()->mailer()->get_emails();
		foreach ( array( '#2f3a8f' => '#ffffff', '#ffe08a' => '#000000', '#e5e5e5' => '#000000', '#111111' => '#ffffff' ) as $base => $text ) {
			update_option( 'woocommerce_email_base_color', $base );
			$html = $emails['AlmostOut_Reminder_Email']->get_content_html();
			$this->assertStringContainsString( 'background:' . $base, $html );
			$this->assertStringContainsString( 'color:' . $text . '; font-size:17px', $html );
		}
		update_option( 'woocommerce_email_base_color', 'not a colour' );
		$this->assertStringContainsString( 'background:#720eec', $emails['AlmostOut_Reminder_Email']->get_content_html() );
	}
}
