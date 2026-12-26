/**
 * The complete refill journey, through the real admin and storefront:
 *   1. configure a product with refill days   5. verify the generated email
 *   2. create a customer and place an order    6. click the reorder link
 *   3. verify a reminder is scheduled          7. place another order
 *   4. trigger the reminder                    8. verify the original reminder is cancelled
 */
import { test, expect } from '../helpers/fixtures';
import { createProduct, mailsTo, runJobs, stateFor, uniqueEmail, php, Mail } from '../helpers/sandbox';
import { addToCartFromProductPage, createCustomer, login, placeOrder, runScheduledActionFromAdmin, setOrderStatus, setRefillDays } from '../helpers/store';

test.describe.configure( { mode: 'serial' } );

test( 'refill journey: reminder, email, reorder link, second order cancels the reminder', async ( { admin, newGuest, shot } ) => {
	const productName = `QA Refill Ghee ${ Date.now() }`;
	const productId = createProduct( productName, '250' );
	const email = uniqueEmail( 'journey' );
	const login_ = email.split( '@' )[ 0 ];
	const customer = { login: login_, email, first: 'Rahima', last: 'Tester', pass: 'Qa-cust-pass-2026!' };
	let firstOrder = 0;
	let reminderId = 0;
	let reminderMail: Mail;

	await test.step( '1. configure the product with 30 refill days (product edit screen)', async () => {
		await setRefillDays( admin, productId, 30 );
		await shot( admin, '1-product-refill-days' );
		expect( php( `echo wp_json_encode( wc_get_product( ${ productId } )->get_meta( '_almostout_refill_days' ) );` ) ).toBe( '30' );
	} );

	await test.step( '2. create a customer (Users → Add New) and place an order (block checkout, COD)', async () => {
		await createCustomer( admin, customer );
		const shopper = await newGuest();
		await login( shopper, customer.login, customer.pass );
		await addToCartFromProductPage( shopper, productId );
		firstOrder = await placeOrder( shopper, { first: customer.first, last: customer.last, phone: '01712345678' } );
		await shot( shopper, '2-order-received' );

		// The order is processing (COD); the store owner marks it completed in the admin.
		await setOrderStatus( admin, firstOrder, 'completed' );
		await shot( admin, '2-order-completed' );
	} );

	await test.step( '3. a reminder is scheduled 3 days before the run-out date', async () => {
		runJobs( 'almostout_process_order' ); // The async job WooCommerce queued when the order changed status.
		const s = stateFor( email );
		expect( s.contact, 'contact created from the order' ).toBeTruthy();
		expect( s.contact.customer_id ).not.toBe( '0' );
		expect( s.items ).toHaveLength( 1 );
		expect( s.items[ 0 ] ).toMatchObject( { order_id: String( firstOrder ), product_id: String( productId ), quantity: '1', status: 'open' } );
		expect( s.reminders ).toHaveLength( 1 );
		const r = s.reminders[ 0 ];
		reminderId = Number( r.id );
		expect( r ).toMatchObject( { status: 'open', source: 'live', reminder_state: 'scheduled' } );

		const completed = php<number>( `echo wp_json_encode( wc_get_order( ${ firstOrder } )->get_date_completed()->getTimestamp() );` );
		const due = Date.parse( r.due_at + 'Z' ) / 1000;
		const remindAt = Date.parse( r.remind_at + 'Z' ) / 1000;
		expect( Math.round( ( due - completed ) / 86400 ) ).toBe( 30 );
		expect( Math.round( ( due - remindAt ) / 86400 ) ).toBe( 3 );

		const pending = s.actions.filter( ( a ) => a.hook === 'almostout_send_reminder' && a.status === 'pending' );
		expect( pending ).toHaveLength( 1 );

		// The admin sees it: Due for refill page and Scheduled Actions.
		await admin.goto( '/wp-admin/admin.php?page=almostout-due&s=' + encodeURIComponent( email ) );
		await expect( admin.locator( '.almostout-due' ) ).toContainText( productName );
		await shot( admin, '3-due-for-refill' );
		await admin.goto( '/wp-admin/admin.php?page=wc-status&tab=action-scheduler&status=pending&s=' + pending[ 0 ].action_id ); // The list search matches the action ID.
		await expect( admin.locator( `a[href*="row_id=${ pending[ 0 ].action_id }"]` ).first() ).toBeAttached();
		await expect( admin.locator( '#the-list' ) ).toContainText( 'almostout_send_reminder' );
		await shot( admin, '3-scheduled-action' );
	} );

	await test.step( '4. trigger the reminder (Scheduled Actions → Run)', async () => {
		const action = stateFor( email ).actions.find( ( a ) => a.hook === 'almostout_send_reminder' && a.status === 'pending' )!;
		await runScheduledActionFromAdmin( admin, 'almostout_send_reminder', action.action_id );
		await shot( admin, '4-action-run' );
		const s = stateFor( email );
		expect( s.reminders[ 0 ].reminder_state ).toBe( 'sent' );
		expect( s.actions.find( ( a ) => a.action_id === action.action_id )!.status ).toBe( 'complete' );
		// Follow-up coupons are on in the sandbox: a follow-up is now planned.
		expect( s.reminders[ 0 ].followup_state ).toBe( 'scheduled' );
		expect( s.actions.filter( ( a ) => a.hook === 'almostout_send_followup' && a.status === 'pending' ) ).toHaveLength( 1 );
	} );

	await test.step( '5. verify the generated email', async () => {
		const mails = mailsTo( email ).filter( ( m ) => m.message.includes( 'almostout_reorder=' ) );
		expect( mails, 'exactly one reminder email' ).toHaveLength( 1 );
		reminderMail = mails[ 0 ];
		expect( reminderMail.subject ).toBe( `Rahima, running low on ${ productName }?` );
		expect( reminderMail.headers.join( '\n' ) ).toMatch( /Content-Type: text\/html/i );
		expect( reminderMail.headers.join( '\n' ) ).toMatch( /List-Unsubscribe: <http:\/\/127\.0\.0\.1:8890\/\?almostout_unsubscribe=[A-Za-z0-9_-]{43}>/ );
		expect( reminderMail.headers.join( '\n' ) ).toMatch( /List-Unsubscribe-Post: List-Unsubscribe=One-Click/ );

		const mailPage = await newGuest();
		await mailPage.setContent( reminderMail.message );
		await expect( mailPage.locator( 'body' ) ).toContainText( 'Almost out? Reorder in one tap' );
		await expect( mailPage.locator( 'table[border="1"]' ).filter( { hasText: 'Quantity you bought' } ) ).toContainText( productName );
		const reorder = mailPage.getByRole( 'link', { name: 'Reorder in one tap' } );
		await expect( reorder ).toHaveAttribute( 'href', /^http:\/\/127\.0\.0\.1:8890\/\?almostout_reorder=[A-Za-z0-9_-]{43}$/ );
		await expect( mailPage.getByRole( 'link', { name: 'Unsubscribe from reminders' } ) ).toHaveAttribute( 'href', /almostout_unsubscribe=/ );
		await expect( mailPage.locator( 'body' ) ).toContainText( 'You are getting this because you ordered these products from us.' );
		await expect( mailPage.locator( 'body' ) ).not.toContainText( /\{first_name\}|\{products\}/ );
		await shot( mailPage, '5-reminder-email' );
		await mailPage.close();
	} );

	await test.step( '6–7. click the reorder link (new browser, not logged in) and place another order', async () => {
		const reader = await newGuest();
		await reader.setContent( reminderMail.message );
		await Promise.all( [ reader.waitForURL( /\/checkout\/?$/ ), reader.getByRole( 'link', { name: 'Reorder in one tap' } ).click() ] );
		await expect( reader.locator( '#wpadminbar' ) ).toHaveCount( 0 ); // The link never logs anyone in.
		await expect( reader.locator( '.wc-block-checkout, .wc-block-components-order-summary' ).first() ).toContainText( productName );
		await expect( reader.locator( 'body' ) ).not.toContainText( customer.last ); // No personal details shown.
		await shot( reader, '6-reorder-link-checkout' );

		const secondOrder = await placeOrder( reader, { email, first: customer.first, last: customer.last } );
		await shot( reader, '7-second-order-received' );
		expect( secondOrder ).toBeGreaterThan( firstOrder );
		expect( php( `echo wp_json_encode( wc_get_order( ${ secondOrder } )->get_meta( '_almostout_reminder_id' ) );` ) ).toBe( String( reminderId ) );

		runJobs( 'almostout_process_order' );

		await test.step( '8. the original reminder is cancelled (closed, follow-up unscheduled)', async () => {
			const s = stateFor( email );
			const original = s.reminders.find( ( r ) => Number( r.id ) === reminderId )!;
			expect( original ).toMatchObject( { status: 'closed', close_reason: 'bought_again', reminder_state: 'sent', followup_state: 'cancelled' } );
			const item = s.items.find( ( i ) => i.order_id === String( firstOrder ) )!;
			expect( item ).toMatchObject( { status: 'reordered', close_reason: 'bought_again', reorder_order_id: String( secondOrder ) } );
			const followups = s.actions.filter( ( a ) => a.hook === 'almostout_send_followup' );
			expect( followups.map( ( a ) => a.status ) ).toEqual( [ 'canceled' ] );
			expect( s.order_results.map( ( o ) => [ o.order_id, o.attribution ] ) ).toEqual( [ [ String( secondOrder ), 'link' ] ] );

			// The second order is processing, so it has no reminder of its own yet; the Due page no longer lists the old one.
			await admin.goto( '/wp-admin/admin.php?page=almostout-due&s=' + encodeURIComponent( email ) );
			await expect( admin.locator( '.almostout-due' ) ).not.toContainText( productName );
			await shot( admin, '8-due-page-after-reorder' );
			await admin.goto( '/wp-admin/admin.php?page=wc-status&tab=action-scheduler&status=canceled&s=almostout_send_followup' );
			await expect( admin.locator( '#the-list' ) ).toContainText( 'almostout_send_followup' );
			await shot( admin, '8-followup-cancelled' );
		} );
	} );
} );
