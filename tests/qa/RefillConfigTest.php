<?php
/**
 * QA: product and variation refill-day configuration, through the admin save hooks.
 *
 * @package AlmostOut\Tests
 */

namespace AlmostOut\Tests\QA;

use AlmostOut\Product\RefillFields;

/**
 * Refill days.
 */
class RefillConfigTest extends QaTestCase {

	/**
	 * Save a product the way the product edit screen does.
	 *
	 * @param \WC_Product $product Product.
	 * @param mixed       $value   Posted value (null = field absent).
	 * @return \WC_Product
	 */
	private function admin_save( $product, $value ) {
		unset( $_POST['almostout_refill_days'] );
		if ( null !== $value ) {
			$_POST['almostout_refill_days'] = $value;
		}
		( new RefillFields() )->save_product( $product );
		$product->save();
		unset( $_POST['almostout_refill_days'] );
		return wc_get_product( $product->get_id() );
	}

	/**
	 * A variable product with two variations.
	 *
	 * @param mixed $parent_days Parent refill days.
	 * @return array [ parent, small, large ]
	 */
	private function variable( $parent_days ) {
		$attr = new \WC_Product_Attribute();
		$attr->set_name( 'Size' );
		$attr->set_options( array( '500g', '1kg' ) );
		$attr->set_visible( true );
		$attr->set_variation( true );
		$parent = new \WC_Product_Variable();
		$parent->set_name( 'Ghee' );
		$parent->set_attributes( array( $attr ) );
		$parent->set_status( 'publish' );
		if ( null !== $parent_days ) {
			$parent->update_meta_data( RefillFields::META_KEY, $parent_days );
		}
		$parent->save();
		$out = array( $parent );
		foreach ( array( '500g', '1kg' ) as $size ) {
			$v = new \WC_Product_Variation();
			$v->set_parent_id( $parent->get_id() );
			$v->set_attributes( array( 'size' => $size ) );
			$v->set_regular_price( '10' );
			$v->set_status( 'publish' );
			$v->save();
			$out[] = $v;
		}
		return $out;
	}

	public function test_admin_saves_clean_whole_days_and_clears_blank_or_zero() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
		$product = $this->make_product();
		$cases   = array(
			array( '30', '30' ),
			array( ' 45 ', '45' ),
			array( '12.9', '12' ),
			array( '99999', '3650' ),
			array( '-5', '' ),
			array( '0', '' ),
			array( '', '' ),
			array( '<script>alert(1)</script>', '' ),
			array( '30 days', '30' ),
		);
		foreach ( $cases as $case ) {
			list( $posted, $stored ) = $case;
			$product = $this->admin_save( $product, $posted );
			$this->assertSame( $stored, (string) $product->get_meta( RefillFields::META_KEY, true ), 'posted ' . var_export( $posted, true ) );
		}
		$product = $this->admin_save( $product, '30' );
		$product = $this->admin_save( $product, null );
		$this->assertSame( '', (string) $product->get_meta( RefillFields::META_KEY, true ), 'field absent from the form = off' );
	}

	public function test_users_who_cannot_edit_the_product_cannot_change_refill_days() {
		$product = $this->make_product( array( 'refill_days' => 30 ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$product = $this->admin_save( $product, '1' );
		$this->assertSame( '30', (string) $product->get_meta( RefillFields::META_KEY, true ) );
	}

	public function test_variation_field_saves_per_row_and_zero_turns_one_variation_off() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
		list( $parent, $small, $large ) = $this->variable( 30 );
		$_POST['almostout_refill_days'] = array( 0 => '15', 1 => '0' );
		( new RefillFields() )->save_variation( $small, 0 );
		( new RefillFields() )->save_variation( $large, 1 );
		$small->save();
		$large->save();
		unset( $_POST['almostout_refill_days'] );

		$this->assertSame( 15, RefillFields::for_product( $small->get_id() ) );
		$this->assertSame( 0, RefillFields::for_product( $large->get_id() ), '0 on a variation = off even when the parent has days' );
		$this->assertSame( 30, RefillFields::for_product( $parent->get_id() ) );

		$_POST['almostout_refill_days'] = array( 0 => '' );
		( new RefillFields() )->save_variation( $small, 0 );
		$small->save();
		unset( $_POST['almostout_refill_days'] );
		$this->assertSame( 30, RefillFields::for_product( $small->get_id() ), 'blank = same as parent' );
	}

	public function test_variations_in_one_order_get_their_own_run_out_dates() {
		list( $parent, $small, $large ) = $this->variable( 60 );
		$small->update_meta_data( RefillFields::META_KEY, 15 );
		$small->save();
		$order = $this->make_order( array( 'items' => array( array( $small, 1 ), array( $large, 1 ) ) ) );
		$this->process( $order );

		$items = array();
		foreach ( $this->reminders_for( 'rahim@example.com' ) as $r ) {
			foreach ( $this->items( (int) $r->id ) as $i ) {
				$items[ (int) $i->variation_id ] = $i;
			}
		}
		$this->assertCount( 2, $this->reminders_for( 'rahim@example.com' ), '15 and 60 days are too far apart to combine' );
		$completed = wc_get_order( $order->get_id() )->get_date_completed()->getTimestamp();
		$this->assertEqualsWithDelta( 15, ( strtotime( $items[ $small->get_id() ]->due_at . ' UTC' ) - $completed ) / DAY_IN_SECONDS, 0.01 );
		$this->assertEqualsWithDelta( 60, ( strtotime( $items[ $large->get_id() ]->due_at . ' UTC' ) - $completed ) / DAY_IN_SECONDS, 0.01 );
		$this->assertSame( (string) $parent->get_id(), (string) $items[ $small->get_id() ]->product_id );
	}

	public function test_variation_turned_off_is_not_tracked() {
		list( , $small, $large ) = $this->variable( 30 );
		$large->update_meta_data( RefillFields::META_KEY, 0 );
		$large->save();
		$this->process( $this->make_order( array( 'items' => array( array( $large, 1 ) ) ) ) );
		$this->assertSame( array(), $this->reminders_for( 'rahim@example.com' ) );
		unset( $small );
	}

	public function test_buying_any_variation_of_the_product_counts_as_bought_again() {
		list( , $small, $large ) = $this->variable( 30 );
		$this->process( $this->make_order( array( 'items' => array( array( $small, 1 ) ), 'completed_days' => 10 ) ) );
		$first = $this->reminder();
		$this->process( $this->make_order( array( 'items' => array( array( $large, 1 ) ) ) ) );
		$this->assertSame( 'closed', $this->fresh( (int) $first->id )->status, 'documented: matched on the parent product' );
	}

	public function test_changing_refill_days_later_does_not_move_existing_reminders() {
		$product = $this->make_product( array( 'refill_days' => 30 ) );
		$this->completed( $product );
		$due = $this->reminder()->due_at;
		$product->update_meta_data( RefillFields::META_KEY, 90 );
		$product->save();
		$this->assertSame( $due, $this->reminder()->due_at );
	}
}
