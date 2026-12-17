<?php
/**
 * Development-only sample data for testing AlmostOut on a local store.
 * Not loaded by the plugin and excluded from release builds.
 *
 * Usage (from the WordPress root):
 *   wp eval-file wp-content/plugins/almostout/bin/sample-data.php create
 *   wp eval-file wp-content/plugins/almostout/bin/sample-data.php process     # what happens when orders complete
 *   wp eval-file wp-content/plugins/almostout/bin/sample-data.php reminders   # list reminders for sample orders
 *   wp eval-file wp-content/plugins/almostout/bin/sample-data.php send-now [id|all]
 *   wp eval-file wp-content/plugins/almostout/bin/sample-data.php status
 *   wp eval-file wp-content/plugins/almostout/bin/sample-data.php remove
 *
 * Everything created is tagged with the meta key _almostout_sample_data = 1,
 * product names start with "[Sample]" and customer emails end in @example.com.
 * "remove" deletes ONLY tagged products and orders (and AlmostOut rows linked to them).
 * No customer emails are sent while creating data.
 *
 * @package AlmostOut
 */

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.DB.DirectDatabaseQuery, WordPress.NamingConventions.PrefixAllGlobals

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( 1 );
}

const ALMOSTOUT_SAMPLE_META = '_almostout_sample_data';

/**
 * Sample products. refill = refill days per unit ('' = not set / off).
 *
 * @return array
 */
function almostout_sample_product_defs() {
	return array(
		'ghee'   => array(
			'name'   => '[Sample] Pure Cow Ghee 500g',
			'price'  => '950',
			'refill' => 30,
		),
		'honey'  => array(
			'name'   => '[Sample] Sundarbans Honey 250g',
			'price'  => '480',
			'refill' => 20,
		),
		'coffee' => array(
			'name'   => '[Sample] Coffee Beans 250g',
			'price'  => '750',
			'refill' => 14,
		),
		'decaf'  => array(
			'name'   => '[Sample] Decaf Coffee 250g (out of stock)',
			'price'  => '820',
			'refill' => 14,
			'stock'  => 'outofstock',
		),
		'serum'  => array(
			'name'   => '[Sample] Vitamin C Face Serum 30ml',
			'price'  => '1200',
			'refill' => 45,
		),
		'rice'   => array(
			'name'   => '[Sample] Chinigura Rice 5kg (reminders off)',
			'price'  => '650',
			'refill' => '',
		),
		// Variable: parent 25 days; 1kg overrides to 12; 5kg blank inherits 25; Trial pack 0 = off.
		'pet'    => array(
			'name'       => '[Sample] Dry Cat Food',
			'refill'     => 25,
			'variations' => array(
				'1kg'   => array(
					'price'  => '700',
					'refill' => 12,
				),
				'5kg'   => array(
					'price'  => '3100',
					'refill' => '',
				),
				'Trial' => array(
					'price'  => '150',
					'refill' => 0,
				),
			),
		),
	);
}

/**
 * Sample orders. Dates are relative to now:
 *  - 'due'      => days from now when the FIRST item runs out (completed date is derived from it), or
 *  - 'ago'      => days ago the order was completed.
 *  - items      => [ product key or "pet:1kg", qty ].
 *  - consent    => ticked the consent box at checkout (stored for Stage B to read).
 *  - status     => completed (default) | processing | cancelled | refunded | partial-refund.
 *
 * @return array
 */
function almostout_sample_order_defs() {
	return array(
		// Due soon: first reminder should go out within days.
		array(
			'who'     => 'rahim',
			'items'   => array( array( 'ghee', 1 ) ),
			'due'     => 2,
			'consent' => true,
			'note'    => 'Due in 2 days',
		),
		array(
			'who'     => 'karim',
			'items'   => array( array( 'honey', 1 ) ),
			'due'     => 4,
			'consent' => true,
			'note'    => 'Due in 4 days',
		),
		array(
			'who'     => 'nusrat',
			'items'   => array( array( 'serum', 1 ) ),
			'due'     => 6,
			'consent' => true,
			'note'    => 'Due in 6 days',
		),
		array(
			'who'     => 'tania',
			'items'   => array( array( 'coffee', 1 ) ),
			'due'     => 3,
			'consent' => false,
			'note'    => 'Due in 3 days, NO consent',
		),
		array(
			'who'     => 'jamal',
			'items'   => array( array( 'ghee', 2 ) ),
			'due'     => 5,
			'consent' => true,
			'note'    => 'Qty 2 (60 days)',
		),
		array(
			'who'     => 'sadia',
			'items'   => array( array( 'decaf', 1 ) ),
			'due'     => 4,
			'consent' => true,
			'note'    => 'Product now out of stock',
		),
		// One order, items due close together (honey 20d, coffee qty1 14d -> 6 days apart): combine.
		array(
			'who'     => 'farhan',
			'items'   => array( array( 'honey', 1 ), array( 'coffee', 1 ) ),
			'due'     => 8,
			'consent' => true,
			'note'    => 'Honey due in 8 days, coffee in 2 -> one email',
		),
		// One order, items due far apart (coffee 14d vs serum 45d): separate reminders.
		array(
			'who'     => 'mitu',
			'items'   => array( array( 'coffee', 1 ), array( 'serum', 1 ) ),
			'due'     => 5,
			'consent' => true,
			'note'    => 'Items due 31 days apart -> separate',
		),
		// Same customer, two orders, items due 2 days apart: combine across orders.
		array(
			'who'     => 'arif',
			'items'   => array( array( 'ghee', 1 ) ),
			'due'     => 6,
			'consent' => true,
			'note'    => 'Cross-order group (1/2)',
		),
		array(
			'who'     => 'arif',
			'items'   => array( array( 'honey', 1 ) ),
			'due'     => 8,
			'consent' => true,
			'note'    => 'Cross-order group (2/2)',
		),
		// Overdue: should appear on "Due for refill", never auto-emailed late.
		array(
			'who'     => 'shila',
			'items'   => array( array( 'ghee', 1 ) ),
			'due'     => -2,
			'consent' => true,
			'note'    => 'Overdue 2 days',
		),
		array(
			'who'     => 'babul',
			'items'   => array( array( 'honey', 1 ) ),
			'due'     => -6,
			'consent' => true,
			'note'    => 'Overdue 6 days (follow-up window)',
		),
		array(
			'who'     => 'ruma',
			'items'   => array( array( 'serum', 1 ) ),
			'due'     => -15,
			'consent' => false,
			'note'    => 'Overdue 15 days, no consent',
		),
		array(
			'who'     => 'kamal',
			'items'   => array( array( 'coffee', 2 ) ),
			'due'     => -30,
			'consent' => false,
			'note'    => 'Overdue 30 days, no consent',
		),
		// Far future.
		array(
			'who'     => 'lina',
			'items'   => array( array( 'serum', 2 ) ),
			'due'     => 40,
			'consent' => true,
			'note'    => 'Due in 40 days',
		),
		array(
			'who'     => 'sabbir',
			'items'   => array( array( 'ghee', 3 ) ),
			'due'     => 70,
			'consent' => true,
			'note'    => 'Qty 3 (90 days), due in 70 days',
		),
		array(
			'who'     => 'mou',
			'items'   => array( array( 'honey', 2 ) ),
			'due'     => 25,
			'consent' => false,
			'note'    => 'Due in 25 days, no consent',
		),
		// No email: phone only (different phone formats, same customer for the first two).
		array(
			'who'     => 'phone1',
			'items'   => array( array( 'ghee', 1 ) ),
			'due'     => 1,
			'consent' => true,
			'note'    => 'No email, phone 01711-000111',
		),
		array(
			'who'     => 'phone1b',
			'items'   => array( array( 'honey', 1 ) ),
			'due'     => -3,
			'consent' => true,
			'note'    => 'No email, same phone as +880 1711 000111',
		),
		array(
			'who'     => 'phone2',
			'items'   => array( array( 'coffee', 1 ) ),
			'due'     => 2,
			'consent' => false,
			'note'    => 'No email, no consent',
		),
		// Excluded / cancel cases.
		array(
			'who'     => 'refund',
			'items'   => array( array( 'ghee', 1 ) ),
			'due'     => 3,
			'consent' => true,
			'status'  => 'refunded',
			'note'    => 'Fully refunded -> no reminder',
		),
		array(
			'who'     => 'cancel',
			'items'   => array( array( 'honey', 1 ) ),
			'due'     => 3,
			'consent' => true,
			'status'  => 'cancelled',
			'note'    => 'Cancelled -> no reminder',
		),
		array(
			'who'     => 'partial',
			'items'   => array( array( 'ghee', 1 ), array( 'honey', 1 ) ),
			'due'     => 4,
			'consent' => true,
			'status'  => 'partial-refund',
			'note'    => 'Honey refunded, ghee kept',
		),
		array(
			'who'     => 'pending',
			'items'   => array( array( 'coffee', 1 ) ),
			'ago'     => 10,
			'consent' => true,
			'status'  => 'processing',
			'note'    => 'Still processing -> not counted',
		),
		// Bought again: ghee due in 12 days and honey in 2, but the customer already reordered ghee 2 days ago.
		array(
			'who'     => 'again',
			'items'   => array( array( 'ghee', 1 ), array( 'honey', 1 ) ),
			'due'     => 12,
			'consent' => true,
			'note'    => 'Ghee bought again later; honey not',
		),
		array(
			'who'     => 'again',
			'items'   => array( array( 'ghee', 1 ) ),
			'ago'     => 2,
			'consent' => true,
			'note'    => 'The repeat ghee purchase',
		),
		// Variations.
		array(
			'who'     => 'cat1',
			'items'   => array( array( 'pet:1kg', 1 ) ),
			'due'     => 2,
			'consent' => true,
			'note'    => 'Variation override 12 days',
		),
		array(
			'who'     => 'cat2',
			'items'   => array( array( 'pet:5kg', 1 ) ),
			'due'     => 5,
			'consent' => true,
			'note'    => 'Variation inherits parent 25 days',
		),
		array(
			'who'     => 'cat3',
			'items'   => array( array( 'pet:Trial', 1 ) ),
			'ago'     => 5,
			'consent' => true,
			'note'    => 'Variation set to 0 -> no reminder',
		),
		// Not tracked / out of range.
		array(
			'who'     => 'rice',
			'items'   => array( array( 'rice', 2 ) ),
			'ago'     => 20,
			'consent' => true,
			'note'    => 'Refill off -> no reminder',
		),
		array(
			'who'     => 'old',
			'items'   => array( array( 'ghee', 1 ) ),
			'ago'     => 200,
			'consent' => false,
			'note'    => 'Completed 200 days ago -> outside 180-day scan',
		),
		// Shared phone, different emails -> must stay two contacts.
		array(
			'who'     => 'share1',
			'items'   => array( array( 'serum', 1 ) ),
			'due'     => 7,
			'consent' => true,
			'note'    => 'Shares phone with share2',
		),
		array(
			'who'     => 'share2',
			'items'   => array( array( 'coffee', 1 ) ),
			'due'     => 9,
			'consent' => true,
			'note'    => 'Shares phone with share1',
		),
	);
}

/**
 * Customer details by key. Emails are @example.com; phone-only customers have no email.
 *
 * @param string $who Key.
 * @return array
 */
function almostout_sample_customer( $who ) {
	$people = array(
		'phone1'  => array( 'Hasan', 'Ali', '', '01711-000111' ),
		'phone1b' => array( 'Hasan', 'Ali', '', '+880 1711 000111' ),
		'phone2'  => array( 'Jui', 'Akter', '', '01822 000222' ),
		'share1'  => array( 'Asha', 'Roy', 'asha.sample@example.com', '01933000333' ),
		'share2'  => array( 'Bina', 'Roy', 'bina.sample@example.com', '01933-000333' ),
	);
	if ( isset( $people[ $who ] ) ) {
		list( $first, $last, $email, $phone ) = $people[ $who ];
	} else {
		$first = ucfirst( $who );
		$last  = 'Sample';
		$email = $who . '.sample@example.com';
		$phone = '017' . str_pad( (string) ( abs( crc32( $who ) ) % 100000000 ), 8, '0', STR_PAD_LEFT );
	}
	return array(
		'first_name' => $first,
		'last_name'  => $last,
		'email'      => $email,
		'phone'      => $phone,
		'address_1'  => 'House 12, Road 5',
		'city'       => 'Dhaka',
		'state'      => 'BD-13',
		'postcode'   => '1207',
		'country'    => 'BD',
	);
}

/**
 * IDs of tagged products (parents and variations) and orders.
 *
 * @return array{products:int[], orders:int[]}
 */
function almostout_sample_find() {
	$products = get_posts(
		array(
			'post_type'      => array( 'product', 'product_variation' ),
			'post_status'    => 'any',
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'meta_key'       => ALMOSTOUT_SAMPLE_META, // phpcs:ignore WordPress.DB.SlowDBQuery
			'meta_value'     => '1', // phpcs:ignore WordPress.DB.SlowDBQuery
		)
	);
	$orders   = wc_get_orders(
		array(
			'limit'      => -1,
			'return'     => 'ids',
			'type'       => 'shop_order',
			'status'     => array_keys( wc_get_order_statuses() ),
			'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery
				array(
					'key'   => ALMOSTOUT_SAMPLE_META,
					'value' => '1',
				),
			),
		)
	);
	return array(
		'products' => array_map( 'intval', $products ),
		'orders'   => array_map( 'intval', $orders ),
	);
}

/**
 * Create sample products. Returns map key => product ID (variations as "pet:1kg").
 *
 * @return array<string,int>
 */
function almostout_sample_create_products() {
	$map = array();
	foreach ( almostout_sample_product_defs() as $key => $def ) {
		if ( empty( $def['variations'] ) ) {
			$p = new WC_Product_Simple();
			$p->set_name( $def['name'] );
			$p->set_regular_price( $def['price'] );
			$p->set_status( 'publish' );
			$p->set_manage_stock( false );
			$p->set_stock_status( isset( $def['stock'] ) ? $def['stock'] : 'instock' );
			if ( '' !== $def['refill'] ) {
				$p->update_meta_data( '_almostout_refill_days', $def['refill'] );
			}
			$p->update_meta_data( ALMOSTOUT_SAMPLE_META, '1' );
			$p->save();
			$map[ $key ] = $p->get_id();
			continue;
		}

		$attr = new WC_Product_Attribute();
		$attr->set_name( 'Size' );
		$attr->set_options( array_keys( $def['variations'] ) );
		$attr->set_visible( true );
		$attr->set_variation( true );

		$parent = new WC_Product_Variable();
		$parent->set_name( $def['name'] );
		$parent->set_status( 'publish' );
		$parent->set_attributes( array( $attr ) );
		$parent->update_meta_data( '_almostout_refill_days', $def['refill'] );
		$parent->update_meta_data( ALMOSTOUT_SAMPLE_META, '1' );
		$parent->save();
		$map[ $key ] = $parent->get_id();

		foreach ( $def['variations'] as $size => $vdef ) {
			$v = new WC_Product_Variation();
			$v->set_parent_id( $parent->get_id() );
			$v->set_attributes( array( 'size' => $size ) );
			$v->set_regular_price( $vdef['price'] );
			$v->set_status( 'publish' );
			$v->set_stock_status( 'instock' );
			if ( '' !== $vdef['refill'] ) {
				$v->update_meta_data( '_almostout_refill_days', $vdef['refill'] );
			}
			$v->update_meta_data( ALMOSTOUT_SAMPLE_META, '1' );
			$v->save();
			$map[ $key . ':' . $size ] = $v->get_id();
		}
		WC_Product_Variable::sync( $parent->get_id() );
	}
	return $map;
}

/**
 * Create one order.
 *
 * @param array $def Order definition.
 * @param array $map Product map.
 * @return WC_Order
 */
function almostout_sample_create_order( array $def, array $map ) {
	$utc = new DateTimeZone( 'UTC' );
	$now = new DateTimeImmutable( 'now', $utc );

	if ( isset( $def['due'] ) ) {
		list( $key, $qty ) = $def['items'][0];
		$product           = wc_get_product( $map[ $key ] );
		$days              = \AlmostOut\Product\RefillFields::for_product( $product ) * $qty;
		$completed         = $now->modify( sprintf( '%+d days', (int) $def['due'] - $days ) );
	} else {
		$completed = $now->modify( '-' . (int) $def['ago'] . ' days' );
	}
	// Orders are placed ~2 days before completion, at a fixed time of day.
	$completed = $completed->setTime( 11, 30 );
	$created   = $completed->modify( '-2 days' )->setTime( 9, 15 );

	$customer = almostout_sample_customer( $def['who'] );
	$order    = new WC_Order();
	$order->set_created_via( 'almostout-sample' );
	$order->set_currency( get_woocommerce_currency() );
	$order->set_payment_method( 'cod' );
	$order->set_payment_method_title( 'Cash on delivery' );
	$order->set_address( $customer, 'billing' );
	$order->set_address( $customer, 'shipping' );

	foreach ( $def['items'] as $item ) {
		list( $key, $qty ) = $item;
		$order->add_product( wc_get_product( $map[ $key ] ), $qty );
	}
	$order->calculate_totals( false );

	$order->update_meta_data( ALMOSTOUT_SAMPLE_META, '1' );
	if ( ! empty( $def['consent'] ) ) {
		$order->update_meta_data( '_almostout_consent', 'yes' );
		$order->update_meta_data( '_almostout_consent_text', \AlmostOut\Settings::get( 'consent_text' ) );
		$order->update_meta_data( '_almostout_consent_date', $created->format( 'Y-m-d H:i:s' ) );
	}
	$order->set_date_created( $created->getTimestamp() );
	$order->save();

	$status = isset( $def['status'] ) ? $def['status'] : 'completed';
	if ( 'processing' === $status ) {
		$order->set_status( 'processing' );
		$order->set_date_paid( $created->getTimestamp() );
	} elseif ( 'cancelled' === $status ) {
		$order->set_status( 'cancelled' );
	} else {
		$order->set_status( 'completed' );
		$order->set_date_paid( $created->getTimestamp() );
		$order->set_date_completed( $completed->getTimestamp() );
	}
	$order->save();
	// Status transitions stamp "now"; put the historical completed date back.
	if ( 'completed' === $order->get_status() ) {
		$order->set_date_completed( $completed->getTimestamp() );
		$order->save();
	}

	if ( 'refunded' === $status ) {
		wc_create_refund(
			array(
				'order_id' => $order->get_id(),
				'amount'   => $order->get_total(),
				'reason'   => 'AlmostOut sample: full refund',
			)
		);
	} elseif ( 'partial-refund' === $status ) {
		$items = array_values( $order->get_items() );
		$last  = end( $items );
		wc_create_refund(
			array(
				'order_id'   => $order->get_id(),
				'amount'     => $last->get_total(),
				'reason'     => 'AlmostOut sample: one item refunded',
				'line_items' => array(
					$last->get_id() => array(
						'qty'          => $last->get_quantity(),
						'refund_total' => $last->get_total(),
					),
				),
			)
		);
	}

	$order->add_order_note( 'AlmostOut sample data: ' . $def['note'] );
	return wc_get_order( $order->get_id() );
}

/**
 * Create everything.
 */
function almostout_sample_create() {
	$existing = almostout_sample_find();
	if ( $existing['products'] || $existing['orders'] ) {
		WP_CLI::error( 'Sample data already exists. Run "remove" first.' );
	}
	if ( ! class_exists( '\AlmostOut\Product\RefillFields' ) ) {
		WP_CLI::error( 'Activate AlmostOut first.' );
	}

	// Never send emails (order confirmations etc.) while creating sample data.
	add_filter( 'pre_wp_mail', '__return_false', 999 );
	// Sample orders are history from before AlmostOut was set up: do not process them now.
	// Use "process" (or the past-order scan) to pick them up.
	remove_action( 'woocommerce_order_status_completed', array( \AlmostOut\Scheduler::instance(), 'enqueue_order' ) );
	remove_action( 'woocommerce_order_status_processing', array( \AlmostOut\Scheduler::instance(), 'enqueue_order' ) );

	$map = almostout_sample_create_products();
	WP_CLI::log( sprintf( 'Created %d sample products/variations.', count( $map ) ) );

	$rows = array();
	foreach ( almostout_sample_order_defs() as $def ) {
		$order  = almostout_sample_create_order( $def, $map );
		$due    = '';
		$c_date = $order->get_date_completed();
		if ( $c_date && isset( $def['due'] ) ) {
			$due = gmdate( 'Y-m-d', time() + (int) $def['due'] * DAY_IN_SECONDS );
		}
		$rows[] = array(
			'order'     => '#' . $order->get_id(),
			'status'    => $order->get_status(),
			'customer'  => $order->get_billing_email() ? $order->get_billing_email() : '(no email) ' . $order->get_billing_phone(),
			'completed' => $c_date ? $c_date->date( 'Y-m-d' ) : '-',
			'due'       => $due,
			'consent'   => empty( $def['consent'] ) ? 'no' : 'yes',
			'scenario'  => $def['note'],
		);
	}
	WP_CLI\Utils\format_items( 'table', $rows, array( 'order', 'status', 'customer', 'completed', 'due', 'consent', 'scenario' ) );
	WP_CLI::success( sprintf( 'Created %d sample orders. Remove with: wp eval-file wp-content/plugins/almostout/bin/sample-data.php remove', count( $rows ) ) );
}

/**
 * Delete tagged orders/products and AlmostOut rows linked to them.
 */
function almostout_sample_remove() {
	global $wpdb;
	$found = almostout_sample_find();

	// AlmostOut rows linked to the sample orders (tables may still be empty before Stage B).
	if ( $found['orders'] && class_exists( '\AlmostOut\Install' ) ) {
		$t   = static function ( $s ) {
			return \AlmostOut\Install::table( $s );
		};
		$ids = implode( ',', array_map( 'intval', $found['orders'] ) );

		$reminder_ids = $wpdb->get_col( "SELECT DISTINCT reminder_id FROM {$t('reminder_items')} WHERE order_id IN ($ids)" ); // phpcs:ignore WordPress.DB.PreparedSQL
		$contact_ids  = $wpdb->get_col( "SELECT DISTINCT contact_id FROM {$t('reminder_items')} WHERE order_id IN ($ids)" ); // phpcs:ignore WordPress.DB.PreparedSQL
		$contact_ids  = array_merge( $contact_ids, $wpdb->get_col( "SELECT DISTINCT contact_id FROM {$t('order_results')} WHERE order_id IN ($ids) AND contact_id IS NOT NULL" ) ); // phpcs:ignore WordPress.DB.PreparedSQL

		$wpdb->query( "DELETE FROM {$t('reminder_items')} WHERE order_id IN ($ids)" ); // phpcs:ignore WordPress.DB.PreparedSQL
		$wpdb->query( "DELETE FROM {$t('order_results')} WHERE order_id IN ($ids)" ); // phpcs:ignore WordPress.DB.PreparedSQL

		if ( $reminder_ids ) {
			$r = implode( ',', array_map( 'intval', $reminder_ids ) );
			// Only reminders that no longer have any items.
			$empty = $wpdb->get_col( "SELECT id FROM {$t('reminders')} r WHERE r.id IN ($r) AND NOT EXISTS (SELECT 1 FROM {$t('reminder_items')} i WHERE i.reminder_id = r.id)" ); // phpcs:ignore WordPress.DB.PreparedSQL
			if ( $empty ) {
				// Follow-up coupons created for these sample reminders.
				$coupon_ids = get_posts(
					array(
						'post_type'   => 'shop_coupon',
						'post_status' => 'any',
						'fields'      => 'ids',
						'numberposts' => -1,
						'meta_query'  => array( // phpcs:ignore WordPress.DB.SlowDBQuery
							array(
								'key'     => '_almostout_reminder_id',
								'value'   => array_map( 'intval', $empty ),
								'compare' => 'IN',
							),
						),
					)
				);
				foreach ( $coupon_ids as $coupon_id ) {
					wp_delete_post( $coupon_id, true );
				}
				$e = implode( ',', array_map( 'intval', $empty ) );
				foreach ( array( 'links', 'events' ) as $table ) {
					$wpdb->query( "DELETE FROM {$t($table)} WHERE reminder_id IN ($e)" ); // phpcs:ignore WordPress.DB.PreparedSQL
				}
				$wpdb->query( "DELETE FROM {$t('reminders')} WHERE id IN ($e)" ); // phpcs:ignore WordPress.DB.PreparedSQL
				if ( function_exists( 'as_unschedule_all_actions' ) ) {
					foreach ( $empty as $rid ) {
						as_unschedule_all_actions( '', array( (int) $rid ), 'almostout' );
					}
				}
			}
		}
		// Contacts created for sample orders that had nothing to remind about are found by email / phone.
		foreach ( $found['orders'] as $order_id ) {
			$order = wc_get_order( $order_id );
			if ( ! $order ) {
				continue;
			}
			$contact = $order->get_billing_email()
				? ( new \AlmostOut\Repository\Contacts() )->find_by_email( $order->get_billing_email() )
				: ( new \AlmostOut\Repository\Contacts() )->find_phone_only( (string) \AlmostOut\Domain\Phone::normalize( $order->get_billing_phone(), \AlmostOut\Repository\Contacts::calling_code( $order->get_billing_country() ) ) );
			if ( $contact ) {
				$contact_ids[] = (int) $contact->id;
			}
		}
		// Only sample contacts that no longer have any reminder items or results.
		$contact_ids = array_filter( array_unique( array_map( 'intval', $contact_ids ) ) );
		if ( $contact_ids ) {
			$c       = implode( ',', $contact_ids );
			$orphans = $wpdb->get_col( "SELECT id FROM {$t('contacts')} c WHERE c.id IN ($c) AND NOT EXISTS (SELECT 1 FROM {$t('reminder_items')} i WHERE i.contact_id = c.id) AND NOT EXISTS (SELECT 1 FROM {$t('reminders')} r WHERE r.contact_id = c.id)" ); // phpcs:ignore WordPress.DB.PreparedSQL
			if ( $orphans ) {
				$o = implode( ',', array_map( 'intval', $orphans ) );
				$wpdb->query( "DELETE FROM {$t('unsubscribe_tokens')} WHERE contact_id IN ($o)" ); // phpcs:ignore WordPress.DB.PreparedSQL
				$wpdb->query( "DELETE FROM {$t('events')} WHERE contact_id IN ($o)" ); // phpcs:ignore WordPress.DB.PreparedSQL
				$wpdb->query( "DELETE FROM {$t('contacts')} WHERE id IN ($o)" ); // phpcs:ignore WordPress.DB.PreparedSQL
			}
		}
	}

	foreach ( $found['orders'] as $id ) {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( 'almostout_process_order', array( (int) $id ), 'almostout' );
		}
		$order = wc_get_order( $id );
		if ( ! $order ) {
			continue;
		}
		foreach ( $order->get_refunds() as $refund ) {
			// HPOS does not delete a refund's line items with the refund.
			$refund->remove_order_items();
			$refund->save();
			$refund->delete( true );
		}
		$order->delete( true );
	}

	// Variations first, then parents.
	usort(
		$found['products'],
		static function ( $a, $b ) {
			return ( 'product_variation' === get_post_type( $a ) ? 0 : 1 ) - ( 'product_variation' === get_post_type( $b ) ? 0 : 1 );
		}
	);
	foreach ( $found['products'] as $id ) {
		$product = wc_get_product( $id );
		if ( $product ) {
			$product->delete( true );
		}
	}
	wc_delete_product_transients();

	WP_CLI::success( sprintf( 'Removed %d sample orders and %d sample products/variations.', count( $found['orders'] ), count( $found['products'] ) ) );
}

/**
 * Run the order processor on all sample orders, oldest first (what happens live when an order
 * is marked processing/completed). Safe to run more than once.
 */
function almostout_sample_process() {
	$found = almostout_sample_find();
	$ids   = $found['orders'];
	usort(
		$ids,
		static function ( $a, $b ) {
			return wc_get_order( $a )->get_date_created()->getTimestamp() - wc_get_order( $b )->get_date_created()->getTimestamp();
		}
	);
	foreach ( $ids as $id ) {
		\AlmostOut\Scheduler::instance()->process_order( $id );
		as_unschedule_all_actions( 'almostout_process_order', array( (int) $id ), 'almostout' );
	}
	WP_CLI::success( sprintf( 'Processed %d sample orders.', count( $ids ) ) );
	almostout_sample_reminders();
}

/**
 * Reminder rows for sample orders.
 *
 * @return object[]
 */
function almostout_sample_reminder_rows() {
	global $wpdb;
	$found = almostout_sample_find();
	if ( ! $found['orders'] ) {
		return array();
	}
	$t   = static function ( $s ) {
		return \AlmostOut\Install::table( $s );
	};
	$ids = implode( ',', array_map( 'intval', $found['orders'] ) );
	return $wpdb->get_results( "SELECT r.*, c.email, c.phone_normalized, c.consent_status, c.consent_at, c.unsubscribed_at FROM {$t('reminders')} r JOIN {$t('contacts')} c ON c.id = r.contact_id WHERE r.id IN (SELECT reminder_id FROM {$t('reminder_items')} WHERE order_id IN ($ids)) ORDER BY r.due_at" ); // phpcs:ignore WordPress.DB.PreparedSQL
}

/**
 * Print sample reminders.
 */
function almostout_sample_reminders() {
	$repo = new \AlmostOut\Repository\Reminders();
	$rows = array();
	foreach ( almostout_sample_reminder_rows() as $r ) {
		$items = array();
		foreach ( $repo->items( $r->id ) as $item ) {
			$product = wc_get_product( $item->variation_id ? $item->variation_id : $item->product_id );
			$name    = $product ? preg_replace( '/^\[Sample\] /', '', $product->get_name() ) : '#' . $item->product_id;
			$items[] = substr( $name, 0, 18 ) . ' (#' . $item->order_id . ( 'open' === $item->status ? '' : ', ' . $item->status ) . ')';
		}
		$next   = as_next_scheduled_action( \AlmostOut\Scheduler::HOOK_SEND, array( (int) $r->id ), 'almostout' );
		$rows[] = array(
			'id'       => $r->id,
			'customer' => $r->email ? $r->email : '(no email) ' . $r->phone_normalized,
			'consent'  => \AlmostOut\Domain\ContactStatus::consent_label( $r ),
			'due'      => wp_date( 'Y-m-d', strtotime( $r->due_at . ' UTC' ) ),
			'status'   => $r->status . ( $r->close_reason ? ' (' . $r->close_reason . ')' : '' ),
			'email'    => $r->reminder_state,
			'send_at'  => $next ? wp_date( 'Y-m-d H:i', (int) $next ) : '-',
			'items'    => implode( ', ', $items ),
		);
	}
	WP_CLI\Utils\format_items( 'table', $rows, array( 'id', 'customer', 'consent', 'due', 'status', 'email', 'send_at', 'items' ) );
}

/**
 * Send scheduled sample reminders now instead of waiting (runs all pre-send checks).
 *
 * @param string $which Reminder ID or "all".
 */
function almostout_sample_send_now( $which ) {
	$sender = new \AlmostOut\Sender();
	$count  = 0;
	foreach ( almostout_sample_reminder_rows() as $r ) {
		if ( 'scheduled' !== $r->reminder_state || ( 'all' !== $which && (int) $which !== (int) $r->id ) ) {
			continue;
		}
		\AlmostOut\Scheduler::instance()->unschedule( (int) $r->id, \AlmostOut\Scheduler::HOOK_SEND );
		$outcome = $sender->send_reminder( (int) $r->id );
		WP_CLI::log( sprintf( 'Reminder %d (%s): %s', $r->id, $r->email, $outcome ) );
		++$count;
	}
	if ( ! $count ) {
		WP_CLI::warning( 'No scheduled sample reminders matched.' );
	}
}

$almostout_action = isset( $args[0] ) ? $args[0] : 'status';
switch ( $almostout_action ) {
	case 'create':
		almostout_sample_create();
		break;
	case 'remove':
		almostout_sample_remove();
		break;
	case 'process':
		almostout_sample_process();
		break;
	case 'reminders':
		almostout_sample_reminders();
		break;
	case 'send-now':
		almostout_sample_send_now( isset( $args[1] ) ? $args[1] : 'all' );
		break;
	case 'status':
		$found = almostout_sample_find();
		WP_CLI::log( sprintf( 'Sample orders: %d, sample products/variations: %d', count( $found['orders'] ), count( $found['products'] ) ) );
		break;
	default:
		WP_CLI::error( 'Unknown action. Use create, process, reminders, send-now [id|all], status or remove.' );
}
