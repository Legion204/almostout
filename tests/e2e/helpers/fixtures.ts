/**
 * Test fixtures: every browser context may only reach the sandbox, and every page it
 * loads must have been served by the sandbox database.
 */
import { test as base, expect, Browser, BrowserContext, Page } from '@playwright/test';
import path from 'node:path';
import { ARTIFACTS, BASE, SANDBOX_DB, SHOTS } from './sandbox';

const ADMIN_STATE = path.join( ARTIFACTS, 'admin-state.json' );

/** Block every request that is not for the sandbox (no dev site, no outside services). */
async function lockToSandbox( context: BrowserContext, violations: string[] ) {
	await context.route(
		( url ) => ! url.href.startsWith( BASE + '/' ) && url.protocol !== 'data:' && url.protocol !== 'blob:' && url.href !== 'about:blank',
		( route ) => route.abort()
	);
	context.on( 'response', ( r ) => {
		if ( r.request().resourceType() === 'document' && r.status() < 300 && r.url().startsWith( BASE ) && r.headers()[ 'x-almostout-sandbox' ] !== SANDBOX_DB ) {
			violations.push( r.url() );
		}
	} );
}

type Fixtures = {
	violations: string[];
	admin: Page;
	newGuest: () => Promise<Page>;
	shot: ( page: Page, name: string ) => Promise<void>;
};

export const test = base.extend<Fixtures>( {
	violations: async ( {}, use ) => {
		const list: string[] = [];
		await use( list );
		expect( list, 'pages that were not served by the sandbox database' ).toEqual( [] );
	},

	admin: async ( { browser, violations }, use ) => {
		const context = await browser.newContext( { storageState: ADMIN_STATE } );
		await lockToSandbox( context, violations );
		const page = await context.newPage();
		await use( page );
		await context.close();
	},

	newGuest: async ( { browser, violations }, use ) => {
		const contexts: BrowserContext[] = [];
		await use( async () => {
			const context = await ( browser as Browser ).newContext();
			await lockToSandbox( context, violations );
			contexts.push( context );
			return context.newPage();
		} );
		for ( const c of contexts ) {
			await c.close();
		}
	},

	shot: async ( {}, use, testInfo ) => {
		await use( async ( page, name ) => {
			const file = path.join( SHOTS, `${ testInfo.title.replace( /\W+/g, '-' ).toLowerCase() }--${ name }.png` );
			await page.screenshot( { path: file, fullPage: true } );
			await testInfo.attach( name, { path: file, contentType: 'image/png' } );
		} );
	},
} );

export { expect };
