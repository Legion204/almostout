/**
 * Regression for BUG-4, through the real screens: a repeat order closes the earlier cycle as
 * "bought again"; when the shop cancels that repeat order on the order screen, the earlier
 * cycle is open again, back on the Due page, with its email planned at the same time.
 */
import { test, expect } from '../helpers/fixtures';
import { createProduct, pendingJobs, runJobs, seedCompletedOrder, setRefillDaysDirect, stateFor, uniqueEmail } from '../helpers/sandbox';
import { addToCartFromProductPage, placeOrder, setOrderStatus } from '../helpers/store';

test( 'cancelling the repeat order reopens the earlier cycle', async ( { admin, newGuest, shot } ) => {
	const productName = `QA Repeat Mustard Oil ${ Date.now() }`;
	const productId = createProduct( productName, '220' );
	setRefillDaysDirect( productId, 30 );
	const email = uniqueEmail( 'repeat' );
	seedCompletedOrder( { email, first: 'Shila', productId } );

	let s = stateFor( email );
	expect( s.reminders ).toHaveLength( 1 );
	const first = s.reminders[ 0 ];
	expect( first.reminder_state ).toBe( 'scheduled' );
	const planned = s.actions.find( ( a ) => a.hook === 'almostout_send_reminder' && a.status === 'pending' )!;
	expect( planned ).toBeTruthy();

	// The customer buys again through the shop.
	const customer = await newGuest();
	await addToCartFromProductPage( customer, productId );
	const repeat = await placeOrder( customer, { email, first: 'Shila', last: 'Tester' } );
	runJobs( 'almostout_process_order' );
	s = stateFor( email );
	expect( s.reminders.find( ( r ) => r.id === first.id ) ).toMatchObject( { status: 'closed', close_reason: 'bought_again' } );
	expect( pendingJobs( Number( first.id ) ) ).toBe( 0 );

	const due = '/wp-admin/admin.php?page=almostout-due&s=' + encodeURIComponent( email );
	await admin.goto( due );
	await expect( admin.locator( '.almostout-due' ) ).not.toContainText( productName );

	// The shop cancels the repeat order.
	await setOrderStatus( admin, repeat, 'cancelled' );

	s = stateFor( email );
	const reopened = s.reminders.find( ( r ) => r.id === first.id )!;
	expect( reopened ).toMatchObject( { status: 'open', reminder_state: 'scheduled' } );
	expect( reopened.close_reason ).toBeNull();
	const again = s.actions.filter( ( a ) => a.hook === 'almostout_send_reminder' && a.status === 'pending' );
	expect( again, 'the email is planned again' ).toHaveLength( 1 );
	expect( again[ 0 ].scheduled_date_gmt ).toBe( planned.scheduled_date_gmt );

	await admin.goto( due );
	await expect( admin.locator( '.almostout-due' ) ).toContainText( productName );
	await shot( admin, 'due-page-after-repeat-order-cancelled' );
} );
