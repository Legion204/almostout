<?php
/**
 * Item 1: links table, multiple valid links, expiry rule. Item 2: unsubscribe tokens.
 *
 * @package AlmostOut\Tests
 */

namespace AlmostOut\Tests\Integration;

use AlmostOut\Domain\Token;
use AlmostOut\Install;
use AlmostOut\Repository\Links;
use AlmostOut\Repository\UnsubscribeTokens;
use AlmostOut\Tests\TestCase;

/**
 * Links tests.
 */
class LinksTest extends TestCase {

	public function test_only_hash_is_stored() {
		global $wpdb;
		$links = new Links();
		$link  = $links->create( 1, Links::CHANNEL_REMINDER, $this->utc( '+10 days' ) );
		$row   = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', Install::table( 'links' ), $link['id'] ) );
		$this->assertSame( Token::hash( $link['token'] ), $row->token_hash );
		$this->assertStringNotContainsString( $link['token'], wp_json_encode( $row ) );
		$this->assertSame( 'reminder', $row->channel );
	}

	public function test_new_links_do_not_break_earlier_ones() {
		$links = new Links();
		$due   = $this->utc( '+10 days' );
		$a     = $links->create( 7, Links::CHANNEL_REMINDER, $due );
		$b     = $links->create( 7, Links::CHANNEL_FOLLOWUP, $due );
		$c     = $links->create( 7, Links::CHANNEL_WHATSAPP, $due );
		$this->assertNotNull( $links->find_valid( $a['token'] ) );
		$this->assertNotNull( $links->find_valid( $b['token'] ) );
		$this->assertNotNull( $links->find_valid( $c['token'] ) );
		$this->assertSame( '7', $links->find_valid( $a['token'] )->reminder_id );
	}

	public function test_expiry_is_30_days_after_due_when_due_is_later() {
		$due     = $this->utc( '2026-06-01 10:00:00' );
		$created = $this->utc( '2026-05-01 10:00:00' );
		$this->assertSame( '2026-07-01 10:00:00', Links::expiry( $due, $created )->format( 'Y-m-d H:i:s' ) );
	}

	public function test_expiry_is_30_days_after_creation_when_creation_is_later() {
		$due     = $this->utc( '2026-01-01 10:00:00' );
		$created = $this->utc( '2026-03-01 10:00:00' );
		$this->assertSame( '2026-03-31 10:00:00', Links::expiry( $due, $created )->format( 'Y-m-d H:i:s' ) );
	}

	public function test_expired_links_are_rejected() {
		$links   = new Links();
		$created = $this->utc( '2026-01-01 00:00:00' );
		$link    = $links->create( 1, Links::CHANNEL_REMINDER, $this->utc( '2026-01-10 00:00:00' ), $created );
		$this->assertNotNull( $links->find_valid( $link['token'], $this->utc( '2026-02-08 23:59:59' ) ) );
		$this->assertNull( $links->find_valid( $link['token'], $this->utc( '2026-02-09 00:00:00' ) ) );
	}

	public function test_unknown_and_malformed_tokens_rejected() {
		$links = new Links();
		$this->assertNull( $links->find_valid( Token::generate() ) );
		$this->assertNull( $links->find_valid( "x' OR 1=1 --" ) );
		$this->assertNull( $links->find_valid( null ) );
	}

	public function test_unknown_channel_rejected() {
		$this->assertNull( ( new Links() )->create( 1, 'sms', $this->utc( 'now' ) ) );
	}

	public function test_unsubscribe_tokens_are_per_contact_and_do_not_expire() {
		$repo = new UnsubscribeTokens();
		$t1   = $repo->create( 42 );
		$t2   = $repo->create( 42 );
		$this->assertNotSame( $t1, $t2 );
		$this->assertSame( 42, $repo->find_contact_id( $t1 ) );
		$this->assertSame( 42, $repo->find_contact_id( $t2 ) );
		$this->assertNull( $repo->find_contact_id( Token::generate() ) );
		$this->assertNull( $repo->find_contact_id( 'bad' ) );

		// A reorder link for the same token value never resolves as an unsubscribe token and vice versa.
		$this->assertNull( ( new Links() )->find_valid( $t1 ) );
	}
}
