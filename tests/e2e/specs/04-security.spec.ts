/**
 * Permissions, nonces, invalid tokens and output escaping, in the real browser.
 */
import { test, expect } from '../helpers/fixtures';
import { createProduct, almostoutMailsTo as mailsTo, php, seedCompletedOrder, setRefillDaysDirect, stateFor, uniqueEmail, wp } from '../helpers/sandbox';
import { login } from '../helpers/store';

test( 'admin screens and actions need manage_woocommerce and a valid nonce', async ( { admin, newGuest } ) => {
	const productId = createProduct( `QA Sec Oil ${ Date.now() }`, '120' );
	setRefillDaysDirect( productId, 15 );
	const email = uniqueEmail( 'sec' );
	seedCompletedOrder( { email, first: 'Sec', productId } );
	const reminderId = Number( stateFor( email ).reminders[ 0 ].id );

	// An editor (no manage_woocommerce) can log in to wp-admin but not see AlmostOut.
	const editor = `qa-editor-${ Date.now() }`;
	wp( 'user', 'create', editor, `${ editor }@example.test`, '--role=editor', '--user_pass=Qa-editor-pass-2026!' );
	const page = await newGuest();
	await login( page, editor, 'Qa-editor-pass-2026!' );
	for ( const slug of [ 'almostout', 'almostout-due', 'almostout-settings' ] ) {
		const res = await page.goto( `/wp-admin/admin.php?page=${ slug }` );
		expect( res!.status(), slug ).toBe( 403 );
		await expect( page.locator( 'body' ) ).toContainText( /not allowed|permission/i );
	}

	// Forged POSTs to every AlmostOut admin-post action.
	const actions = [ 'almostout_send_email', 'almostout_whatsapp', 'almostout_review', 'almostout_manual_consent', 'almostout_customer_coupon', 'almostout_send_test_email', 'almostout_checklist_toggle', 'almostout_start_scan', 'almostout_recover_jobs' ];
	for ( const action of actions ) {
		const asEditor = await page.request.post( '/wp-admin/admin-post.php', { form: { action, reminder: String( reminderId ), contact: '1', _wpnonce: 'forged' }, maxRedirects: 0 } );
		expect( asEditor.status(), `${ action } as editor` ).toBe( 403 );
		const asAdminNoNonce = await admin.request.post( '/wp-admin/admin-post.php', { form: { action, reminder: String( reminderId ), contact: '1' }, maxRedirects: 0 } );
		expect( asAdminNoNonce.status(), `${ action } as admin without nonce` ).toBe( 403 );
	}
	expect( mailsTo( email ), 'no forged request sent anything' ).toHaveLength( 0 );
	expect( stateFor( email ).reminders[ 0 ].reminder_state ).toBe( 'scheduled' );
} );

test( 'invalid reorder and unsubscribe tokens do nothing', async ( { newGuest } ) => {
	const page = await newGuest();
	for ( const token of [ 'x', 'A'.repeat( 43 ), "' OR 1=1 --", '<script>alert(1)</script>' ] ) {
		await page.goto( `/?almostout_reorder=${ encodeURIComponent( token ) }` );
		await expect( page ).toHaveURL( /\/shop\/?/ );
		await expect( page.locator( 'body' ) ).toContainText( 'This reorder link has expired or is not valid' );
		const res = await page.goto( `/?almostout_unsubscribe=${ encodeURIComponent( token ) }` );
		expect( res!.status() ).toBe( 404 );
		await expect( page.getByRole( 'heading', { name: 'This link is not valid' } ) ).toBeVisible();
	}
	const post = await page.request.post( '/?almostout_unsubscribe=1', { form: { token: 'A'.repeat( 43 ), 'List-Unsubscribe': 'One-Click' } } );
	expect( post.status() ).toBe( 400 );
} );

test( 'customer names with HTML are shown as text, never run', async ( { admin, shot } ) => {
	const productId = createProduct( `QA XSS Tea ${ Date.now() }`, '75' );
	setRefillDaysDirect( productId, 15 );
	const email = uniqueEmail( 'xss' );
	const evil = `<img src=x onerror="window.__xss=1">Mallory`;
	seedCompletedOrder( { email, first: evil, last: '<script>window.__xss=2</script>', productId } );

	let dialogs = 0;
	admin.on( 'dialog', ( d ) => { dialogs++; d.dismiss(); } );
	await admin.goto( `/wp-admin/admin.php?page=almostout-due&s=${ encodeURIComponent( email ) }` );
	await expect( admin.locator( '.almostout-due' ) ).toContainText( 'Mallory' );
	expect( await admin.evaluate( () => ( window as any ).__xss ) ).toBeUndefined();
	await expect( admin.locator( '.almostout-due img[src="x"]' ) ).toHaveCount( 0 );

	const contactId = stateFor( email ).contact.id;
	await admin.goto( `/wp-admin/admin.php?page=almostout-due&action=customer&contact=${ contactId }` );
	await expect( admin.locator( '.wrap' ) ).toContainText( 'Mallory' );
	expect( await admin.evaluate( () => ( window as any ).__xss ) ).toBeUndefined();
	await admin.goto( '/wp-admin/admin.php?page=almostout' );
	expect( await admin.evaluate( () => ( window as any ).__xss ) ).toBeUndefined();
	await shot( admin, 'escaped-name' );
	expect( dialogs ).toBe( 0 );
	expect( php( `echo wp_json_encode( true );` ) ).toBe( true );
} );
