/**
 * A planned reminder that lost its Action Scheduler job: warned about on the dashboard,
 * found on the Due page, and scheduled again with one click, once.
 */
import { test, expect } from '../helpers/fixtures';
import { createProduct, pendingJobs, php, seedCompletedOrder, setRefillDaysDirect, stateFor, uniqueEmail } from '../helpers/sandbox';

test( 'a missing job is reported, identified and recovered from the dashboard', async ( { admin, shot } ) => {
	const productId = createProduct( `QA Health Rice ${ Date.now() }`, '80' );
	setRefillDaysDirect( productId, 30 );
	const email = uniqueEmail( 'health' );
	seedCompletedOrder( { email, first: 'Lostjob', productId } );
	const id = Number( stateFor( email ).reminders[ 0 ].id );
	php( `
		\\AlmostOut\\Scheduler::instance()->recover_jobs(); // Leftovers of other scenarios.
		as_unschedule_all_actions( 'almostout_send_reminder', array( ${ id } ), 'almostout' );
		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'almostout_reminders', array( 'updated_at' => gmdate( 'Y-m-d H:i:s', time() - 600 ) ), array( 'id' => ${ id } ) );
		echo wp_json_encode( 1 );` );
	expect( pendingJobs( id ) ).toBe( 0 );

	await admin.goto( '/wp-admin/admin.php?page=almostout' );
	const warning = admin.locator( '.almostout-health.is-warning' ).filter( { hasText: 'no background job' } );
	await expect( warning ).toContainText( '1 reminder is scheduled but has no background job' );
	await shot( admin, 'warning' );

	await warning.getByRole( 'link', { name: 'See which ones' } ).click();
	await expect( admin.locator( '#the-list' ) ).toContainText( 'Lostjob' );
	await expect( admin.locator( '.almostout-filters a[aria-current]' ) ).toContainText( 'Missing job' );
	await shot( admin, 'due-page' );

	await admin.goto( '/wp-admin/admin.php?page=almostout' );
	await warning.getByRole( 'button', { name: 'Schedule again' } ).click();
	await expect( admin.locator( '.notice-success' ).filter( { hasText: '1 email is scheduled again.' } ) ).toBeVisible();
	await expect( warning ).toHaveCount( 0 );
	expect( pendingJobs( id ) ).toBe( 1 );
	await shot( admin, 'recovered' );
} );
