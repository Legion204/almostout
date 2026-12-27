/**
 * Real-UI steps in WordPress admin and the WooCommerce storefront.
 */
import { expect, Page, Request } from '@playwright/test';
import { php } from './sandbox';

/** Admin: set "Refill days per unit" on the product edit screen and save. */
export async function setRefillDays( admin: Page, productId: number, days: number ) {
	await admin.goto( `/wp-admin/post.php?post=${ productId }&action=edit` );
	const field = admin.locator( '#almostout_refill_days' );
	await expect( field ).toBeVisible();
	await expect( admin.locator( 'label[for="almostout_refill_days"]' ) ).toHaveText( /Refill days per unit/ );
	await field.fill( String( days ) );
	await admin.locator( '#publish' ).click();
	await expect( admin.locator( '#message.updated, .notice-success' ).first() ).toBeVisible();
	await expect( admin.locator( '#almostout_refill_days' ) ).toHaveValue( String( days ) );
}

/** Admin: Users → Add New User, role Customer. */
export async function createCustomer( admin: Page, c: { login: string; email: string; first: string; last: string; pass: string } ) {
	await admin.goto( '/wp-admin/user-new.php' );
	await admin.fill( '#user_login', c.login );
	await admin.fill( '#email', c.email );
	await admin.fill( '#first_name', c.first );
	await admin.fill( '#last_name', c.last );
	const generate = admin.locator( 'button.wp-generate-pw' );
	if ( await generate.isVisible() ) {
		await generate.click();
	}
	await admin.locator( '#pass1' ).fill( c.pass );
	const weak = admin.locator( 'input.pw-checkbox' );
	if ( await weak.isVisible() ) {
		await weak.check();
	}
	const notify = admin.locator( '#send_user_notification' );
	if ( await notify.isChecked() ) {
		await notify.uncheck();
	}
	await admin.selectOption( '#role', 'customer' );
	await admin.click( '#createusersub' );
	await expect( admin.locator( '#message, .notice-success' ).first() ).toContainText( /New user created/i );
}

export async function login( page: Page, user: string, pass: string ) {
	await page.goto( '/wp-login.php' );
	await page.fill( '#user_login', user );
	await page.fill( '#user_pass', pass );
	await page.click( '#wp-submit' );
	await page.waitForLoadState( 'domcontentloaded' );
	await expect( page.locator( '#login_error' ) ).toHaveCount( 0 );
}

/** Storefront: open the product page and click Add to cart. */
export async function addToCartFromProductPage( page: Page, productId: number ) {
	const url = php<string>( `echo wp_json_encode( get_permalink( ${ productId } ) );` );
	await page.goto( url );
	await page.locator( 'button[name="add-to-cart"], button.single_add_to_cart_button' ).first().click();
	await expect( page.locator( '.woocommerce-message, .wc-block-components-notice-banner.is-success' ).first() ).toBeVisible();
}

/**
 * Storefront: fill the block checkout and pay with Cash on delivery.
 * Returns the new order ID.
 */
export async function placeOrder( page: Page, c: { email?: string; first: string; last: string; phone?: string } ) {
	// The checkout saves the address in the background while it is typed. A click on "Place Order"
	// that lands as such a save returns is lost, so the click below waits until they are done.
	let saving = 0;
	let lastSave = Date.now();
	const isSave = ( r: Request ) => /store(\/|%2F)v1(\/|%2F)batch/.test( r.url() );
	const started = ( r: Request ) => {
		if ( isSave( r ) ) {
			saving++;
			lastSave = Date.now();
		}
	};
	const ended = ( r: Request ) => {
		if ( isSave( r ) ) {
			saving--;
			lastSave = Date.now();
		}
	};
	page.on( 'request', started );
	page.on( 'requestfinished', ended );
	page.on( 'requestfailed', ended );

	await page.goto( '/checkout/' );
	await expect( page.getByRole( 'button', { name: 'Place Order' } ) ).toBeVisible();
	const email = page.locator( '#email' );
	if ( c.email && ( await email.isEditable() ) ) {
		await email.fill( c.email );
	}
	const country = page.locator( '#shipping-country' );
	if ( ( await country.count() ) && ( await country.inputValue() ) !== 'BD' ) {
		await country.selectOption( 'BD' );
	}
	await page.locator( '#shipping-first_name' ).fill( c.first );
	await page.locator( '#shipping-last_name' ).fill( c.last );
	await page.locator( '#shipping-address_1' ).fill( '12 Test Road' );
	await page.locator( '#shipping-city' ).fill( 'Dhaka' );
	const state = page.locator( '#shipping-state' );
	if ( await state.count() ) {
		await state.selectOption( { label: 'Dhaka' } );
	}
	if ( c.phone ) {
		await page.locator( '#shipping-phone' ).fill( c.phone );
	}
	// Opt-out mode: the box is "Do not send me refill reminders"; it stays unticked.
	await expect( page.locator( '#order-almostout-consent' ) ).not.toBeChecked();
	const cod = page.locator( '#radio-control-wc-payment-method-options-cod' );
	if ( ( await cod.count() ) && ! ( await cod.isChecked() ) ) {
		await cod.check();
	}
	lastSave = Date.now();
	await expect.poll( () => saving === 0 && Date.now() - lastSave > 1500, { message: 'address saves are done', timeout: 30_000 } ).toBe( true );
	page.off( 'request', started );
	page.off( 'requestfinished', ended );
	page.off( 'requestfailed', ended );
	await page.getByRole( 'button', { name: 'Place Order' } ).click();
	await page.waitForURL( /order-received\/(\d+)/, { timeout: 60_000 } );
	const id = Number( ( page.url().match( /order-received\/(\d+)/ ) as RegExpMatchArray )[ 1 ] );
	await expect( page.locator( 'body' ) ).toContainText( /Thank you|order has been received/i );
	return id;
}

/** Admin: open the HPOS order screen, set the status, click Update. */
export async function setOrderStatus( admin: Page, orderId: number, status: 'completed' | 'processing' | 'cancelled' | 'refunded' ) {
	await admin.goto( `/wp-admin/admin.php?page=wc-orders&action=edit&id=${ orderId }` );
	await expect( admin.locator( '#order_status' ) ).toBeAttached();
	await admin.evaluate( ( s ) => {
		// @ts-ignore jQuery is on every WooCommerce admin screen; #order_status is a select2.
		window.jQuery( '#order_status' ).val( 'wc-' + s ).trigger( 'change' );
	}, status );
	await admin.locator( 'button.save_order' ).click();
	await expect( admin.locator( '#message.updated, .notice-success' ).first() ).toContainText( /Order updated/i );
	await expect( admin.locator( '#order_status' ) ).toHaveValue( 'wc-' + status );
}

/** Admin: WooCommerce → Status → Scheduled Actions, "Run" one action by its ID. */
export async function runScheduledActionFromAdmin( admin: Page, hook: string, actionId: string ) {
	await admin.goto( `/wp-admin/admin.php?page=wc-status&tab=action-scheduler&status=pending&s=${ actionId }` ); // The list search matches the action ID.
	const run = admin.locator( `a[href*="row_action=run"][href*="row_id=${ actionId }"]` );
	await expect( run ).toHaveCount( 1 );
	await expect( run.locator( 'xpath=ancestor::tr' ) ).toContainText( hook );
	await run.locator( 'xpath=ancestor::tr' ).hover();
	await run.click();
	await expect( admin.locator( '.notice, #message' ).filter( { hasText: /Successfully executed action/i } ).first() ).toBeVisible();
}
