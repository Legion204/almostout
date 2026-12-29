/**
 * Estimated net acquisition savings: entering the figures in Settings and reading the
 * dashboard, through every state, in the real browser.
 */
import { test, expect } from '../helpers/fixtures';
import { php } from '../helpers/sandbox';

const RESET = `
	global $wpdb;
	$wpdb->query( "DELETE FROM {$wpdb->prefix}almostout_order_results" );
	$wpdb->query( "DELETE FROM {$wpdb->prefix}almostout_events" );
	\\AlmostOut\\Settings::update( array( 'ad_cost' => null, 'return_anyway_pct' => null, 'cost_per_email' => null, 'cost_per_whatsapp' => null ) );
`;

test( 'the estimate goes from setup to a full breakdown', async ( { admin, shot } ) => {
	php( `${ RESET }
		$r = new \\AlmostOut\\Repository\\OrderResults();
		$base = array( 'order_status' => 'completed', 'currency' => get_woocommerce_currency(), 'revenue' => 1000, 'order_created_at' => gmdate( 'Y-m-d H:i:s' ) );
		foreach ( range( 1, 4 ) as $i ) { $r->upsert( 990000 + $i, $base + array( 'discount' => 1 === $i ? 50 : 0 ) ); }
		foreach ( range( 1, 10 ) as $i ) { \\AlmostOut\\Repository\\Events::log( 'email_sent' ); }
		echo wp_json_encode( 1 );` );
	const results = admin.locator( '#almostout-results' );
	const row = ( name: string | RegExp ) => results.getByRole( 'row', { name } ).getByRole( 'cell' );
	const fill = async ( values: Record<string, string> ) => {
		await admin.goto( '/wp-admin/admin.php?page=almostout-settings#almostout-savings' );
		for ( const [ key, value ] of Object.entries( values ) ) {
			await admin.locator( `#almostout-${ key }` ).fill( value );
		}
		await admin.getByRole( 'button', { name: 'Save changes' } ).first().click();
		await admin.waitForURL( /settings-updated/ );
	};

	// Nothing entered: a setup message, no amount.
	await admin.goto( '/wp-admin/admin.php?page=almostout' );
	await expect( results ).toContainText( 'set your average customer acquisition cost' );
	await expect( results.locator( '.almostout-estimate-value' ) ).toHaveCount( 0 );
	await shot( admin, 'setup' );

	// No cost per message: unavailable, not zero.
	await fill( { ad_cost: '200', return_anyway_pct: '25' } );
	await expect( admin.locator( '#almostout-ad_cost' ) ).toHaveValue( '200' );
	await admin.locator( '#almostout-savings' ).scrollIntoViewIfNeeded();
	await shot( admin, 'settings' );
	await admin.goto( '/wp-admin/admin.php?page=almostout' );
	await expect( results ).toContainText( 'Messaging costs are unavailable' );
	await expect( row( 'Messaging costs' ).first() ).toHaveText( 'Unavailable' );
	await expect( results.locator( '.almostout-estimate-value' ) ).toContainText( '550' );
	await shot( admin, 'messaging-unavailable' );

	// Everything entered: 4 × 75% × 200 − 50 − 10 × 2 = 530.
	await fill( { cost_per_email: '2' } );
	await admin.goto( '/wp-admin/admin.php?page=almostout&period=all' );
	await expect( results.getByRole( 'heading', { level: 3 } ) ).toHaveText( /Estimated net acquisition savings\s+All time/ );
	await expect( results.locator( '.almostout-estimate-value' ) ).toContainText( '530' );
	await results.getByText( 'Show the orders behind it' ).first().click();
	await expect( row( /Estimated organic reorders \(25%\)/ ) ).toHaveText( '1' );
	await expect( row( 'Estimated incremental orders' ) ).toHaveText( '3' );
	await expect( results.locator( '.almostout-formula' ) ).toBeHidden();
	await results.getByText( 'How is this calculated?' ).click();
	await expect( results.locator( '.almostout-formula' ) ).toBeVisible();
	await shot( admin, 'complete' );
	await admin.setViewportSize( { width: 390, height: 900 } );
	expect( await admin.evaluate( () => document.documentElement.scrollWidth <= window.innerWidth ), 'no sideways scrolling on a phone' ).toBe( true );
	await shot( admin, 'phone' );
	await admin.setViewportSize( { width: 1400, height: 1000 } );

	// Negative stays negative.
	await fill( { ad_cost: '5' } );
	await admin.goto( '/wp-admin/admin.php?page=almostout' );
	await expect( results.locator( '.almostout-estimate-value.is-negative' ) ).toContainText( '-' );
	await expect( results ).toContainText( 'This is negative' );
	await shot( admin, 'negative' );

	// No orders: an empty state.
	php( `${ RESET } \\AlmostOut\\Settings::update( array( 'ad_cost' => 200, 'return_anyway_pct' => 25 ) ); echo wp_json_encode( 1 );` );
	await admin.goto( '/wp-admin/admin.php?page=almostout' );
	await expect( results ).toContainText( 'nothing to estimate yet' );
	await expect( results.locator( '.almostout-estimate-value' ) ).toHaveCount( 0 );
	await shot( admin, 'empty' );
} );

test( 'an invalid figure is refused by the server and the saved one is kept', async ( { admin } ) => {
	php( `\\AlmostOut\\Settings::update( array( 'ad_cost' => 200, 'return_anyway_pct' => 25 ) ); echo wp_json_encode( 1 );` );
	await admin.goto( '/wp-admin/admin.php?page=almostout-settings#almostout-savings' );
	await admin.locator( '#almostout-settings-form' ).evaluate( ( f ) => f.setAttribute( 'novalidate', '' ) );
	await admin.locator( '#almostout-return_anyway_pct' ).fill( '150' );
	await admin.getByRole( 'button', { name: 'Save changes' } ).first().click();
	await expect( admin.locator( '.notice-error' ) ).toContainText( 'must be a number from 0 to 100' );
	await expect( admin.locator( '#almostout-return_anyway_pct' ) ).toHaveValue( '25' );
} );

test( 'settings sections: a wrong figure in a hidden one is shown, and saving returns to the section in use', async ( { admin } ) => {
	await admin.goto( '/wp-admin/admin.php?page=almostout-settings#almostout-savings' );
	const savings = admin.locator( '#almostout-savings' );
	const nav = admin.getByRole( 'navigation', { name: 'Settings sections' } );
	await admin.locator( '#almostout-return_anyway_pct' ).fill( '150' );
	await nav.getByRole( 'link', { name: 'Follow-up coupon' } ).click();
	await expect( savings ).toBeHidden();
	await admin.getByRole( 'button', { name: 'Save changes' } ).click();
	await expect( savings ).toBeVisible();
	await expect( admin.locator( '#almostout-return_anyway_pct' ) ).toBeFocused();

	await admin.locator( '#almostout-return_anyway_pct' ).fill( '35' );
	await nav.getByRole( 'link', { name: 'Follow-up coupon' } ).click();
	await admin.getByRole( 'button', { name: 'Save changes' } ).click();
	await expect( admin.locator( '.notice-success' ) ).toContainText( 'Settings saved.' );
	await expect( admin.locator( '#almostout-followup' ) ).toBeVisible();
	await expect( admin.locator( '#almostout-return_anyway_pct' ) ).toHaveValue( '35' );
} );

test( 'the start of coupon codes can be changed, and an unusable one is refused', async ( { admin } ) => {
	const field = admin.getByLabel( 'Coupon code starts with' );
	await admin.goto( '/wp-admin/admin.php?page=almostout-settings#almostout-followup' );
	await field.fill( 'my shop' );
	await field.press( 'Enter' );
	await expect( admin.locator( '.notice-success' ) ).toContainText( 'Settings saved.' );
	await expect( field ).toBeVisible();
	await expect( field ).toHaveValue( 'MY-SHOP' );
	await expect( admin.locator( '#almostout-coupon_prefix-help' ) ).toContainText( 'MY-SHOP-7KQ2M9XP' );

	await field.fill( 'SAVE%' );
	await field.press( 'Enter' );
	await expect( admin.locator( '.notice-error' ) ).toContainText( 'letters A to Z' );
	await expect( field ).toBeVisible();
	await expect( field ).toHaveValue( 'MY-SHOP' );

	await field.fill( '' );
	await field.press( 'Enter' );
	await expect( field ).toHaveValue( 'ALMOSTOUT' );
} );
