/**
 * Guest checkout, and a reorder BEFORE the reminder goes out: the pending send job is
 * cancelled and nothing is emailed.
 */
import { test, expect } from '../helpers/fixtures';
import { createProduct, mailsTo, runJobs, setRefillDaysDirect, stateFor, uniqueEmail } from '../helpers/sandbox';
import { addToCartFromProductPage, placeOrder, setOrderStatus } from '../helpers/store';

test( 'guest order schedules a reminder; buying again first cancels the pending send', async ( { admin, newGuest, shot } ) => {
	const productId = createProduct( `QA Guest Honey ${ Date.now() }`, '180' );
	setRefillDaysDirect( productId, 20 );
	const email = uniqueEmail( 'guest' );

	const guest = await newGuest();
	await addToCartFromProductPage( guest, productId );
	const firstOrder = await placeOrder( guest, { email, first: 'Karim', last: 'Guest' } );
	await expect( guest.locator( '#wpadminbar' ) ).toHaveCount( 0 );

	// Processing only: nothing to remind about yet.
	runJobs( 'almostout_process_order' );
	let s = stateFor( email );
	expect( s.contact.customer_id, 'guest contact has no account' ).toBe( '0' );
	expect( s.items ).toHaveLength( 0 );

	await setOrderStatus( admin, firstOrder, 'completed' );
	runJobs( 'almostout_process_order' );
	s = stateFor( email );
	expect( s.reminders ).toHaveLength( 1 );
	expect( s.reminders[ 0 ].reminder_state ).toBe( 'scheduled' );
	const send = s.actions.find( ( a ) => a.hook === 'almostout_send_reminder' )!;
	expect( send.status ).toBe( 'pending' );

	// Same guest comes back on their own (no reminder link), with the email typed in capitals.
	const again = await newGuest();
	await addToCartFromProductPage( again, productId );
	const secondOrder = await placeOrder( again, { email: email.toUpperCase(), first: 'Karim', last: 'Guest' } );
	runJobs( 'almostout_process_order' );

	s = stateFor( email );
	const original = s.reminders[ 0 ];
	expect( original ).toMatchObject( { status: 'closed', close_reason: 'bought_again', reminder_state: 'cancelled' } );
	expect( s.items[ 0 ] ).toMatchObject( { status: 'reordered', reorder_order_id: String( secondOrder ) } );
	expect( s.actions.find( ( a ) => a.action_id === send.action_id )!.status ).toBe( 'canceled' );
	expect( mailsTo( email ).filter( ( m ) => m.message.includes( 'almostout_reorder=' ) ) ).toHaveLength( 0 );

	await admin.goto( '/wp-admin/admin.php?page=wc-status&tab=action-scheduler&status=canceled&s=' + send.action_id );
	const cancelledRow = admin.locator( '#the-list tr' ).filter( { hasText: `ID: ${ send.action_id }` } ); // Canceled rows have no row links.
	await expect( cancelledRow ).toHaveCount( 1 );
	await expect( cancelledRow ).toContainText( 'almostout_send_reminder' );
	await expect( cancelledRow ).toContainText( 'Canceled' );
	await shot( admin, 'cancelled-send-job' );
} );
