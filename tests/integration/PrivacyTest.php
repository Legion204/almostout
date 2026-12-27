<?php
/**
 * Stage F: personal data exporter and eraser.
 *
 * @package AlmostOut\Tests
 */

namespace AlmostOut\Tests\Integration;

use AlmostOut\Coupons;
use AlmostOut\Install;
use AlmostOut\Privacy;
use AlmostOut\Repository\Contacts;
use AlmostOut\Repository\Events;
use AlmostOut\Repository\Links;
use AlmostOut\Repository\OrderResults;
use AlmostOut\Repository\Reminders;
use AlmostOut\Repository\UnsubscribeTokens;
use AlmostOut\Tests\TestCase;

/**
 * Privacy tests.
 */
class PrivacyTest extends TestCase {

	/**
	 * Create a customer with a reminder, link, token, event, coupon and order result.
	 *
	 * @param string $email Email.
	 * @param string $phone Phone.
	 * @return array{contact:object,reminder:object,coupon:int}
	 */
	private function customer( $email, $phone ) {
		$product = $this->make_product( array( 'name' => 'Pure Ghee', 'refill_days' => 30 ) );
		$order   = $this->make_order( array( 'email' => $email, 'phone' => $phone, 'items' => array( array( $product, 1 ) ), 'completed_days' => 25 ) );
		$this->process( $order );
		$contact  = ( new Contacts() )->find_by_email( $email );
		$reminder = $this->reminders_for( $email )[0];

		$link = ( new Links() )->create( (int) $reminder->id, Links::CHANNEL_REMINDER, $this->utc( $reminder->due_at ) );
		( new UnsubscribeTokens() )->create( (int) $contact->id );
		Events::log(
			Events::CLICK,
			array(
				'reminder_id' => $reminder->id,
				'contact_id'  => $contact->id,
				'link_id'     => $link['id'],
			)
		);
		$coupon = Coupons::for_reminder( $reminder, $contact );
		( new OrderResults() )->upsert(
			$order->get_id() + 100000,
			array(
				'reminder_id'  => $reminder->id,
				'contact_id'   => $contact->id,
				'order_status' => 'completed',
				'currency'     => 'BDT',
				'revenue'      => 950,
			)
		);
		return array(
			'contact'  => $contact,
			'reminder' => $reminder,
			'coupon'   => $coupon instanceof \WC_Coupon ? $coupon->get_id() : (int) $coupon,
			'result'   => $order->get_id() + 100000,
		);
	}

	/**
	 * Rows in a table for a contact.
	 *
	 * @param string $table      Table suffix.
	 * @param int    $contact_id Contact ID.
	 * @return int
	 */
	private function rows( $table, $contact_id ) {
		global $wpdb;
		$column = 'contacts' === $table ? 'id' : 'contact_id';
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE %i = %d', Install::table( $table ), $column, $contact_id ) );
	}

	public function test_registered_with_wordpress() {
		$this->assertArrayHasKey( 'almostout', apply_filters( 'wp_privacy_personal_data_exporters', array() ) );
		$this->assertArrayHasKey( 'almostout', apply_filters( 'wp_privacy_personal_data_erasers', array() ) );
	}

	public function test_export() {
		$this->customer( 'rahim@example.com', '01712345678' );
		$export = Privacy::export( 'Rahim@Example.com', 1 );
		$this->assertTrue( $export['done'] );
		$this->assertCount( 2, $export['data'] );

		$contact = wp_list_pluck( $export['data'][0]['data'], 'value', 'name' );
		$this->assertSame( 'rahim@example.com', $contact['Email'] );
		$this->assertSame( '01712345678', $contact['Phone'] );
		$this->assertSame( 'Agreed to refill reminders', $contact['Reminder status'] );
		$this->assertSame( 'Checkbox at checkout', $contact['How you agreed'] );

		$item = wp_list_pluck( $export['data'][1]['data'], 'value', 'name' );
		$this->assertSame( 'Pure Ghee', $item['Product'] );
		$this->assertSame( 'Waiting', $item['Status'] );

		$this->assertSame(
			array(
				'data' => array(),
				'done' => true,
			),
			Privacy::export( 'nobody@example.com', 1 )
		);
	}

	public function test_erase_removes_everything_for_that_person_only() {
		$rahim = $this->customer( 'rahim@example.com', '01712345678' );
		$nila  = $this->customer( 'nila@example.com', '01811111111' );
		$this->assertNotFalse( $this->next_send( $rahim['reminder']->id ) );

		$result = Privacy::erase( 'rahim@example.com', 1 );
		$this->assertTrue( $result['items_removed'] );
		$this->assertTrue( $result['done'] );

		$id = (int) $rahim['contact']->id;
		foreach ( array( 'contacts', 'reminders', 'reminder_items', 'unsubscribe_tokens', 'events' ) as $table ) {
			$this->assertSame( 0, $this->rows( $table, $id ), $table );
		}
		global $wpdb;
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE reminder_id = %d', Install::table( 'links' ), $rahim['reminder']->id ) ) );
		$this->assertFalse( $this->next_send( $rahim['reminder']->id ) );
		$this->assertNull( get_post( $rahim['coupon'] ) );

		// The anonymous counts stay, so past messaging costs do not shrink.
		$this->assertSame( 2, Events::count( Events::CLICK ) );
		$this->assertSame( 0, Events::count( Events::CLICK, (int) $rahim['reminder']->id ) );

		// The anonymous amounts stay for the dashboard.
		$result_row = ( new OrderResults() )->get( $rahim['result'] );
		$this->assertNull( $result_row->contact_id );
		$this->assertNull( $result_row->reminder_id );
		$this->assertSame( 950.0, (float) $result_row->revenue );

		// Someone else is untouched.
		$other = (int) $nila['contact']->id;
		$this->assertSame( 1, $this->rows( 'contacts', $other ) );
		$this->assertSame( 1, $this->rows( 'reminders', $other ) );
		$this->assertNotNull( get_post( $nila['coupon'] ) );
		$this->assertNotFalse( $this->next_send( $nila['reminder']->id ) );

		$this->assertFalse( Privacy::erase( 'rahim@example.com', 1 )['items_removed'] );
	}

	public function test_used_coupon_is_kept_without_the_email() {
		$rahim  = $this->customer( 'rahim@example.com', '01712345678' );
		$coupon = new \WC_Coupon( $rahim['coupon'] );
		$coupon->set_usage_count( 1 );
		$coupon->set_used_by( array( 'rahim@example.com' ) );
		$coupon->save();

		Privacy::erase( 'rahim@example.com', 1 );
		$coupon = new \WC_Coupon( $rahim['coupon'] );
		$this->assertSame( $rahim['coupon'], $coupon->get_id() );
		$this->assertSame( array(), $coupon->get_email_restrictions() );
		$this->assertSame( array(), $coupon->get_used_by() );
		$this->assertSame( '', $coupon->get_meta( Coupons::META_CONTACT ) );
	}
}
