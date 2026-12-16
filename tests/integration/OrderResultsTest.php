<?php
/**
 * Item 6 (storage): one record per order with separate revenue/discount/refunded, updated in place.
 *
 * @package AlmostOut\Tests
 */

namespace AlmostOut\Tests\Integration;

use AlmostOut\Repository\OrderResults;
use AlmostOut\Tests\TestCase;

/**
 * OrderResults tests.
 */
class OrderResultsTest extends TestCase {

	public function test_one_record_per_order_updated_in_place() {
		$repo = new OrderResults();
		$repo->upsert(
			100,
			array(
				'reminder_id'      => 5,
				'contact_id'       => 9,
				'attribution'      => 'link',
				'order_status'     => 'processing',
				'currency'         => 'BDT',
				'revenue'          => 1500,
				'discount'         => 150,
				'refunded'         => 0,
				'order_created_at' => '2026-01-01 10:00:00',
			)
		);
		$repo->upsert(
			100,
			array(
				'attribution'  => 'both',
				'order_status' => 'completed',
				'currency'     => 'BDT',
				'revenue'      => 1500,
				'discount'     => 150,
				'refunded'     => 300.5,
			)
		);

		$this->assertSame( 1, $repo->count_for_order( 100 ) );
		$row = $repo->get( 100 );
		$this->assertSame( '5', $row->reminder_id, 'Reminder kept when later update omits it' );
		$this->assertSame( '9', $row->contact_id );
		$this->assertSame( 'both', $row->attribution );
		$this->assertSame( 'completed', $row->order_status );
		$this->assertEquals( 1500, (float) $row->revenue );
		$this->assertEquals( 150, (float) $row->discount );
		$this->assertEquals( 300.5, (float) $row->refunded );
		$this->assertSame( '2026-01-01 10:00:00', $row->order_created_at, 'Order date not overwritten' );
	}
}
