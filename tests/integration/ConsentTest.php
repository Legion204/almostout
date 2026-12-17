<?php
/**
 * Checkout consent: classic + block, wording and date saved, never withdrawn by an unticked box.
 *
 * @package AlmostOut\Tests
 */

namespace AlmostOut\Tests\Integration;

use AlmostOut\Checkout\Consent;
use AlmostOut\Domain\ContactStatus;
use AlmostOut\Repository\Contacts;
use AlmostOut\Settings;
use AlmostOut\Tests\TestCase;

/**
 * Consent tests.
 */
class ConsentTest extends TestCase {

	/**
	 * New unsaved order with billing email.
	 *
	 * @param string $email Email.
	 * @return \WC_Order
	 */
	private function order( $email = 'nusrat@example.com' ) {
		$order = new \WC_Order();
		$order->set_billing_email( $email );
		$order->set_billing_first_name( 'Nusrat' );
		return $order;
	}

	public function test_classic_ticked_saves_consent_wording_and_date() {
		Settings::update( array( 'consent_text' => 'Remind me before I run out.' ) );
		$order                     = $this->order();
		$_POST['almostout_consent'] = '1';
		( new Consent() )->save_classic( $order, array() );
		unset( $_POST['almostout_consent'] );
		$order->save();

		$order = wc_get_order( $order->get_id() );
		$this->assertTrue( Consent::order_has_consent( $order ) );
		$this->assertSame( 'Remind me before I run out.', $order->get_meta( Consent::META_TEXT ) );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $order->get_meta( Consent::META_DATE ) );
		$this->assertLessThan( 5, abs( time() - strtotime( $order->get_meta( Consent::META_DATE ) . ' UTC' ) ) );

		$contact_id = ( new Consent() )->record_on_contact( $order );
		$contact    = ( new Contacts() )->find( $contact_id );
		$this->assertSame( 'checkout', $contact->consent_status );
		$this->assertSame( 'Remind me before I run out.', $contact->consent_text );
		$this->assertSame( (string) $order->get_id(), $contact->consent_order_id );
		$this->assertTrue( ContactStatus::can_email( $contact ) );
	}

	public function test_classic_unticked_saves_nothing() {
		$order = $this->order();
		( new Consent() )->save_classic( $order, array() );
		$order->save();
		$this->assertFalse( Consent::order_has_consent( wc_get_order( $order->get_id() ) ) );
		$contact = ( new Contacts() )->find( ( new Consent() )->record_on_contact( $order ) );
		$this->assertSame( 'none', $contact->consent_status );
	}

	public function test_block_checkout_value_is_read_from_additional_field_meta() {
		$order = $this->order();
		$order->update_meta_data( Consent::BLOCK_META_KEY, '1' );
		( new Consent() )->save_block( $order );
		$this->assertTrue( Consent::order_has_consent( $order ) );

		$order = $this->order();
		$order->update_meta_data( Consent::BLOCK_META_KEY, '0' );
		( new Consent() )->save_block( $order );
		$this->assertFalse( Consent::order_has_consent( $order ) );
	}

	public function test_block_field_is_registered_as_optional_unticked_checkbox() {
		$controller = \Automattic\WooCommerce\Blocks\Package::container()->get( \Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields::class );
		if ( ! $controller->is_field( Consent::FIELD_ID ) ) {
			( new Consent() )->register_block_field();
		}
		$this->assertTrue( $controller->is_field( Consent::FIELD_ID ) );
		$this->assertSame( 'order', $controller->get_field_location( Consent::FIELD_ID ) );
		$this->assertFalse( $controller->is_customer_field( Consent::FIELD_ID ), 'Not copied to the customer profile, so it never comes back pre-ticked' );
		$field = $controller->get_additional_fields()[ Consent::FIELD_ID ];
		$this->assertSame( 'checkbox', $field['type'] );
		$this->assertFalse( $field['required'] );
	}

	public function test_classic_checkbox_renders_unticked() {
		ob_start();
		( new Consent() )->render_classic_field();
		$html = ob_get_clean();
		$this->assertStringContainsString( 'name="almostout_consent"', $html );
		$this->assertStringNotContainsString( 'checked', $html );
	}

	public function test_unticked_later_order_does_not_withdraw_consent() {
		$first                      = $this->order();
		$_POST['almostout_consent'] = '1';
		( new Consent() )->save_classic( $first, array() );
		unset( $_POST['almostout_consent'] );
		$first->save();
		$id = ( new Consent() )->record_on_contact( $first );

		$second = $this->order();
		( new Consent() )->save_classic( $second, array() );
		$second->save();
		$this->assertSame( $id, ( new Consent() )->record_on_contact( $second ) );

		$this->assertTrue( ContactStatus::can_email( ( new Contacts() )->find( $id ) ) );
	}

	public function test_new_consent_after_unsubscribe_reenables() {
		$contacts = new Contacts();
		$id       = $contacts->resolve( array( 'email' => 'nusrat@example.com' ) );
		$contacts->record_consent( $id, 'checkout', 'x', gmdate( 'Y-m-d H:i:s', time() - 100 ) );
		global $wpdb;
		$wpdb->update( \AlmostOut\Install::table( 'contacts' ), array( 'unsubscribed_at' => gmdate( 'Y-m-d H:i:s', time() - 50 ) ), array( 'id' => $id ) );
		$this->assertFalse( ContactStatus::can_email( $contacts->find( $id ) ) );

		$order = $this->order();
		$order->update_meta_data( Consent::META_CONSENT, 'yes' );
		$order->update_meta_data( Consent::META_DATE, current_time( 'mysql', true ) );
		$order->save();
		$this->assertTrue( Consent::sync_from_order( $order, $id ) );
		$this->assertTrue( ContactStatus::can_email( $contacts->find( $id ) ) );
	}
}
