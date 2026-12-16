<?php
/**
 * Phone normalisation.
 *
 * @package AlmostOut\Tests
 */

namespace AlmostOut\Tests\Unit;

use AlmostOut\Domain\Phone;
use PHPUnit\Framework\TestCase;

/**
 * Phone tests.
 */
class PhoneTest extends TestCase {

	/**
	 * Cases.
	 *
	 * @return array
	 */
	public function provider() {
		return array(
			'bd national'          => array( '01712-345678', '880', '8801712345678' ),
			'bd with plus'         => array( '+880 1712 345678', '880', '8801712345678' ),
			'bd without plus'      => array( '8801712345678', '880', '8801712345678' ),
			'bd 00 prefix'         => array( '00880 1712345678', '880', '8801712345678' ),
			'uk national'          => array( '07700 900123', '+44', '447700900123' ),
			'us national'          => array( '(202) 555-0123', '1', '12025550123' ),
			'foreign number in bd' => array( '+44 7700 900123', '880', '447700900123' ),
			'india starts with 91' => array( '9123456789', '91', '919123456789' ),
			'empty'                => array( '', '880', null ),
			'letters only'         => array( 'n/a', '880', null ),
			'too short'            => array( '12345', '880', null ),
			'no country code'      => array( '01712345678', '', null ),
		);
	}

	/**
	 * @dataProvider provider
	 *
	 * @param string      $raw      Raw.
	 * @param string      $code     Calling code.
	 * @param string|null $expected Expected.
	 */
	public function test_normalize( $raw, $code, $expected ) {
		$this->assertSame( $expected, Phone::normalize( $raw, $code ) );
	}
}
