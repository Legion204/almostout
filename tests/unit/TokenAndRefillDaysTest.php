<?php
/**
 * Tokens and refill-day resolution.
 *
 * @package AlmostOut\Tests
 */

namespace AlmostOut\Tests\Unit;

use AlmostOut\Domain\RefillDays;
use AlmostOut\Domain\Token;
use PHPUnit\Framework\TestCase;

/**
 * Token + RefillDays tests.
 */
class TokenAndRefillDaysTest extends TestCase {

	public function test_tokens_are_long_random_and_url_safe() {
		$a = Token::generate();
		$b = Token::generate();
		$this->assertNotSame( $a, $b );
		$this->assertSame( 43, strlen( $a ) );
		$this->assertTrue( Token::is_well_formed( $a ) );
		$this->assertSame( 64, strlen( Token::hash( $a ) ) );
		$this->assertNotSame( $a, Token::hash( $a ) );
	}

	public function test_malformed_tokens_rejected() {
		$this->assertFalse( Token::is_well_formed( 'short' ) );
		$this->assertFalse( Token::is_well_formed( str_repeat( 'a', 42 ) . '!' ) );
		$this->assertFalse( Token::is_well_formed( array() ) );
	}

	public function test_refill_days_resolution() {
		$this->assertSame( 0, RefillDays::resolve( '' ) );
		$this->assertSame( 0, RefillDays::resolve( '0' ) );
		$this->assertSame( 30, RefillDays::resolve( '30' ) );
		$this->assertSame( 30, RefillDays::resolve( '', '30' ), 'Blank variation inherits parent' );
		$this->assertSame( 0, RefillDays::resolve( '0', '30' ), 'Variation 0 turns it off' );
		$this->assertSame( 45, RefillDays::resolve( '45', '30' ), 'Variation overrides parent' );
		$this->assertSame( 0, RefillDays::resolve( '', '' ) );
		$this->assertSame( 0, RefillDays::resolve( '-5' ) );
	}
}
