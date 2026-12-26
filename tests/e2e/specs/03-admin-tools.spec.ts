/**
 * Due for refill page: manual "Send email now" (out of stock, then in stock, never twice),
 * the WhatsApp button, and the customer's unsubscribe page.
 */
import { test, expect } from '../helpers/fixtures';
import { createProduct, almostoutMailsTo as mailsTo, seedCompletedOrder, setRefillDaysDirect, setStock, stateFor, uniqueEmail, BASE } from '../helpers/sandbox';

test.describe.configure( { mode: 'serial' } );

test( 'manual send, out of stock handling, WhatsApp message and unsubscribe', async ( { admin, newGuest, shot } ) => {
	const productName = `QA Manual Rice ${ Date.now() }`;
	const productId = createProduct( productName, '90' );
	setRefillDaysDirect( productId, 10 );
	const email = uniqueEmail( 'manual' );
	seedCompletedOrder( { email, first: 'Nadia', phone: '01812345678', productId, qty: 2 } );
	const reminder = stateFor( email ).reminders[ 0 ];
	expect( reminder.reminder_state ).toBe( 'scheduled' );

	admin.on( 'dialog', ( d ) => d.accept() ); // "Send the reminder email to this customer now?"
	const due = `/wp-admin/admin.php?page=almostout-due&s=${ encodeURIComponent( email ) }`;
	const row = () => admin.locator( '.almostout-due tbody tr' ).filter( { hasText: productName } ).first();

	await test.step( 'out of stock: nothing is sent and the owner is told why', async () => {
		setStock( productId, 'outofstock' );
		await admin.goto( due );
		await row().getByRole( 'button', { name: 'Send email now' } ).click();
		await expect( admin.locator( '.notice' ).filter( { hasText: 'out of stock' } ) ).toBeVisible();
		await shot( admin, 'out-of-stock-notice' );
		expect( mailsTo( email ) ).toHaveLength( 0 );
		expect( stateFor( email ).reminders[ 0 ].reminder_state ).toBe( 'none' );
	} );

	await test.step( 'back in stock: sent once, and the button is gone', async () => {
		setStock( productId, 'instock' );
		await admin.goto( due );
		await row().getByRole( 'button', { name: 'Send email now' } ).click();
		await expect( admin.locator( '.notice' ).filter( { hasText: 'Reminder email sent.' } ) ).toBeVisible();
		const mails = mailsTo( email );
		expect( mails ).toHaveLength( 1 );
		expect( mails[ 0 ].message ).toContain( productName );
		expect( mails[ 0 ].message ).toMatch( /<td[^>]*>\s*2\s*<\/td>/ ); // Quantity bought.
		expect( stateFor( email ).reminders[ 0 ].reminder_state ).toBe( 'sent' );
		await admin.goto( due );
		await expect( row().getByRole( 'button', { name: 'Send email now' } ) ).toHaveCount( 0 );
		await shot( admin, 'after-manual-send' );
	} );

	await test.step( 'WhatsApp button opens wa.me with the prefilled message and a reorder link', async () => {
		await admin.goto( due );
		const waRequest = admin.context().waitForEvent( 'request', ( r ) => r.url().startsWith( 'https://wa.me/' ) );
		await row().getByRole( 'button', { name: /WhatsApp/ } ).click();
		const url = new URL( ( await waRequest ).url() );
		expect( url.pathname ).toBe( '/8801812345678' );
		const text = url.searchParams.get( 'text' ) as string;
		expect( text ).toContain( 'Hi Nadia, you may be almost out of ' + productName );
		expect( text ).toMatch( new RegExp( 'reorder in one tap here: ' + BASE.replace( /\./g, '\\.' ) + '/\\?almostout_reorder=[A-Za-z0-9_-]{43}$' ) );
		const s = stateFor( email );
		expect( s.reminders[ 0 ].whatsapp_opened_at ).toBeTruthy();
	} );

	await test.step( 'unsubscribe: the link asks first; the button unsubscribes', async () => {
		const unsub = ( mailsTo( email )[ 0 ].message.match( /href="([^"]*almostout_unsubscribe=[^"]+)"/ ) as RegExpMatchArray )[ 1 ].replace( /&amp;/g, '&' );
		const customer = await newGuest();
		await customer.goto( unsub );
		await expect( customer.getByRole( 'heading', { name: 'Stop refill reminders?' } ) ).toBeVisible();
		expect( stateFor( email ).contact.unsubscribed_at, 'opening the link alone must not unsubscribe' ).toBeNull();
		await shot( customer, 'unsubscribe-confirm' );
		await customer.getByRole( 'button', { name: 'Unsubscribe' } ).click();
		await expect( customer.getByRole( 'heading', { name: 'You are unsubscribed' } ) ).toBeVisible();
		await shot( customer, 'unsubscribe-done' );
		const s = stateFor( email );
		expect( s.contact.unsubscribed_at ).toBeTruthy();
		// Regression for BUG-3: unsubscribing cancels the planned follow-up (no pending job left).
		expect( s.reminders[ 0 ].followup_state ).toBe( 'none' );
		const followups = s.actions.filter( ( a ) => a.hook === 'almostout_send_followup' );
		expect( followups.length, 'a follow-up was planned after the first email' ).toBeGreaterThan( 0 );
		expect( followups.filter( ( a ) => a.status === 'pending' ) ).toHaveLength( 0 );
		expect( followups.every( ( a ) => a.status === 'canceled' ) ).toBe( true );
		await admin.goto( '/wp-admin/admin.php?page=wc-status&tab=action-scheduler&status=pending&s=' + followups[ 0 ].action_id );
		await expect( admin.locator( '#the-list' ) ).not.toContainText( 'almostout_send_followup' );
		expect( mailsTo( email ), 'no follow-up email to an unsubscribed customer' ).toHaveLength( 1 );

		await admin.goto( due );
		await expect( row() ).toContainText( /unsubscribed/i );
		await expect( row().getByRole( 'button', { name: /WhatsApp|Send/ } ) ).toHaveCount( 0 );
		await shot( admin, 'due-row-unsubscribed' );
	} );
} );
