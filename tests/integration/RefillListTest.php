<?php
/**
 * Refill days in the product list: column, Quick edit, Bulk edit and WooCommerce's CSV files.
 *
 * @package AlmostOut\Tests
 */

namespace AlmostOut\Tests\Integration;

use AlmostOut\Product\RefillFields;
use AlmostOut\Product\RefillList;
use AlmostOut\Tests\TestCase;

/**
 * Product list.
 */
class RefillListTest extends TestCase {

	public function set_up() {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		$_REQUEST = array();
		parent::tear_down();
	}

	/**
	 * Save through one of the two forms and return the stored value.
	 *
	 * @param string $method  save_quick_edit or save_bulk_edit.
	 * @param int    $id      Product ID.
	 * @param array  $request Request.
	 * @return string
	 */
	private function save( $method, $id, array $request ) {
		$_REQUEST = $request;
		( new RefillList() )->$method( wc_get_product( $id ) );
		$_REQUEST = array();
		return (string) wc_get_product( $id )->get_meta( RefillFields::META_KEY );
	}

	private function column( $id ) {
		ob_start();
		( new RefillList() )->render_column( RefillList::COLUMN, $id );
		return ob_get_clean();
	}

	public function test_bulk_edit_changes_only_what_was_clearly_asked_for() {
		$id = $this->make_product( array( 'refill_days' => 30 ) )->get_id();
		foreach ( array( '', '0', '-5', '3651', '12.5', '45 days', 'abc' ) as $wrong ) {
			$this->assertSame( '30', $this->save( 'save_bulk_edit', $id, array( RefillList::CHANGE => '1', RefillList::FIELD => $wrong ) ), $wrong );
		}
		$this->assertSame( '30', $this->save( 'save_bulk_edit', $id, array( RefillList::CHANGE => '', RefillList::FIELD => '45' ) ), 'No change' );
		$this->assertSame( '30', $this->save( 'save_bulk_edit', $id, array() ), 'Field not sent' );
		$this->assertSame( '45', $this->save( 'save_bulk_edit', $id, array( RefillList::CHANGE => '1', RefillList::FIELD => ' 45 ' ) ) );
		$this->assertSame( '', $this->save( 'save_bulk_edit', $id, array( RefillList::CHANGE => 'off', RefillList::FIELD => '' ) ) );
	}

	public function test_quick_edit_saves_the_field_and_ignores_a_form_without_it() {
		$id = $this->make_product( array( 'refill_days' => 30 ) )->get_id();
		$this->assertSame( '30', $this->save( 'save_quick_edit', $id, array() ) );
		$this->assertSame( '60', $this->save( 'save_quick_edit', $id, array( RefillList::FIELD => '60' ) ) );
		$this->assertSame( '', $this->save( 'save_quick_edit', $id, array( RefillList::FIELD => '' ) ) );
	}

	public function test_users_who_cannot_edit_the_product_change_nothing() {
		$id = $this->make_product( array( 'refill_days' => 30 ) )->get_id();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( '30', $this->save( 'save_quick_edit', $id, array( RefillList::FIELD => '60' ) ) );
		$this->assertSame( '30', $this->save( 'save_bulk_edit', $id, array( RefillList::CHANGE => 'off' ) ) );
	}

	public function test_variations_keep_their_own_value_and_the_column_says_so() {
		$parent = new \WC_Product_Variable();
		$parent->set_name( 'Coffee' );
		$parent->save();
		$ids = array();
		foreach ( array( '', 60, 0 ) as $days ) {
			$variation = new \WC_Product_Variation();
			$variation->set_parent_id( $parent->get_id() );
			$variation->set_regular_price( '10' );
			if ( '' !== $days ) {
				$variation->update_meta_data( RefillFields::META_KEY, $days );
			}
			$ids[] = $variation->save();
		}
		$this->save( 'save_bulk_edit', $parent->get_id(), array( RefillList::CHANGE => '1', RefillList::FIELD => '45' ) );
		$this->assertSame( array( 45, 60, 0 ), array_map( array( RefillFields::class, 'for_product' ), $ids ) );

		$html = $this->column( $parent->get_id() );
		$this->assertStringContainsString( 'data-almostout-refill-days="45">45 days<', $html );
		$this->assertStringContainsString( '2 variations have their own value', $html );
		$this->assertStringContainsString( 'data-almostout-refill-days="">Off<', $this->column( $this->make_product()->get_id() ) );
	}

	public function test_the_column_comes_before_the_categories() {
		$list = new RefillList();
		$this->assertSame( array( 'name', RefillList::COLUMN, 'product_cat', 'date' ), array_keys( $list->add_column( array( 'name' => '', 'product_cat' => '', 'date' => '' ) ) ) );
		$this->assertSame( array( 'name', RefillList::COLUMN ), array_keys( $list->add_column( array( 'name' => '' ) ) ) );
	}

	/**
	 * WooCommerce's own export (with "Export custom meta") and import carry the value, so AlmostOut needs no CSV tool.
	 */
	public function test_woocommerce_csv_export_and_import_carry_refill_days() {
		require_once WC_ABSPATH . 'includes/export/class-wc-product-csv-exporter.php';
		require_once WC_ABSPATH . 'includes/import/class-wc-product-csv-importer.php';
		$product  = $this->make_product( array( 'name' => 'Ghee', 'refill_days' => 30 ) );
		$exporter = new \WC_Product_CSV_Exporter();
		$exporter->enable_meta_export( true );
		$exporter->prepare_data_to_export();
		$names = $exporter->get_column_names();
		$this->assertSame( 'Meta: ' . RefillFields::META_KEY, $names[ 'meta:' . RefillFields::META_KEY ] );

		$file = wp_tempnam( 'refill.csv' ) . '.csv';
		file_put_contents( $file, "ID,Meta\n" . $product->get_id() . ",75\n" );
		$importer = new \WC_Product_CSV_Importer(
			$file,
			array(
				'parse'           => true,
				'update_existing' => true,
				'mapping'         => array(
					'from' => array( 'ID', 'Meta' ),
					'to'   => array( 'id', 'meta:' . RefillFields::META_KEY ),
				),
			)
		);
		$result = $importer->import();
		unlink( $file );
		$this->assertCount( 1, $result['updated'], wp_json_encode( $result ) );
		$this->assertSame( 75, RefillFields::for_product( $product->get_id() ) );
	}
}
