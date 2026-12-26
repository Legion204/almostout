/**
 * Before any browser test: prove the sandbox is up and isolated, then log in the sandbox admin.
 */
import { chromium, expect } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';
import { ADMIN, ARTIFACTS, BASE, SANDBOX_DB, SHOTS, asMigrationStatus, completeAsMigration, php } from './sandbox';

export const ADMIN_STATE = path.join( ARTIFACTS, 'admin-state.json' );

export default async function globalSetup() {
	fs.mkdirSync( SHOTS, { recursive: true } );

	// 1. WP-CLI side: sandbox DB, sandbox URL, HPOS on, plugin active.
	const env = php<any>( `
		global $wpdb;
		echo wp_json_encode( array(
			'db'     => $wpdb->get_var( 'SELECT DATABASE()' ),
			'home'   => home_url(),
			'hpos'   => \\Automattic\\WooCommerce\\Utilities\\OrderUtil::custom_orders_table_usage_is_enabled(),
			'active' => is_plugin_active( 'almostout/almostout.php' ),
			'wc'     => WC()->version,
		) );
	` );
	if ( env.db !== SANDBOX_DB || env.home !== BASE ) {
		throw new Error( `Refusing to run: WP-CLI is not on the sandbox (${ JSON.stringify( env ) }).` );
	}
	if ( ! env.active ) {
		throw new Error( 'AlmostOut is not active in the sandbox.' );
	}
	// A plugin deactivated in an earlier run leaves Action Scheduler's migration flag unset.
	if ( asMigrationStatus() !== 'complete' ) {
		completeAsMigration();
	}

	// 2. Web side: every page must say it was served by the sandbox DB.
	const res = await fetch( `${ BASE }/wp-login.php` );
	if ( res.headers.get( 'x-almostout-sandbox' ) !== SANDBOX_DB ) {
		throw new Error( 'Refusing to run: the web server on 127.0.0.1:8890 is not the sandbox. Run bin/sandbox.sh start.' );
	}

	// 3. Admin session.
	const browser = await chromium.launch( { channel: 'chrome' } );
	const page = await browser.newPage();
	await page.goto( `${ BASE }/wp-login.php` );
	await page.fill( '#user_login', ADMIN.user );
	await page.fill( '#user_pass', ADMIN.pass );
	await page.click( '#wp-submit' );
	await page.waitForURL( /wp-admin/ );
	await expect( page.locator( '#wpadminbar' ) ).toBeVisible();
	await page.context().storageState( { path: ADMIN_STATE } );
	await browser.close();

	fs.writeFileSync( path.join( ARTIFACTS, 'environment.json' ), JSON.stringify( env, null, 2 ) );
}
