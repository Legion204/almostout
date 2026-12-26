/**
 * Regression for BUG-1, through the real Plugins screen: deactivating and reactivating
 * AlmostOut must not lose the planned reminder.
 */
import { test, expect } from '../helpers/fixtures';
import { completeAsMigration, createProduct, pendingJobs, seedCompletedOrder, setRefillDaysDirect, stateFor, uniqueEmail } from '../helpers/sandbox';

test( 'deactivate + activate on the Plugins screen keeps the planned reminder job', async ( { admin, shot } ) => {
	const productId = createProduct( `QA Reactivate Dal ${ Date.now() }`, '60' );
	setRefillDaysDirect( productId, 30 );
	const email = uniqueEmail( 'reactivate' );
	seedCompletedOrder( { email, first: 'Rina', productId } );
	const before = stateFor( email );
	const pendingBefore = before.actions.filter( ( a ) => a.hook === 'almostout_send_reminder' && a.status === 'pending' );
	expect( pendingBefore ).toHaveLength( 1 );

	const row = admin.locator( 'tr[data-plugin="almostout/almostout.php"]' );
	await admin.goto( '/wp-admin/plugins.php' );
	await row.getByRole( 'link', { name: /^Deactivate/ } ).click();
	await expect( admin.locator( '#message, .notice' ).filter( { hasText: /deactivated/i } ).first() ).toBeVisible();
	expect( pendingJobs( Number( before.reminders[ 0 ].id ) ), 'deactivation stops the jobs' ).toBe( 0 );

	await row.getByRole( 'link', { name: /^Activate/ } ).click();
	await expect( admin.locator( '#message, .notice' ).filter( { hasText: /activated/i } ).first() ).toBeVisible();
	await admin.goto( '/wp-admin/admin.php?page=almostout' ); // The next request restores the jobs.
	await shot( admin, 'dashboard-after-reactivation' );

	const after = stateFor( email );
	expect( after.reminders[ 0 ].reminder_state ).toBe( 'scheduled' );
	const pendingAfter = after.actions.filter( ( a ) => a.hook === 'almostout_send_reminder' && a.status === 'pending' );
	expect( pendingAfter, 'the reminder job is back' ).toHaveLength( 1 );
	expect( pendingAfter[ 0 ].scheduled_date_gmt ).toBe( pendingBefore[ 0 ].scheduled_date_gmt );

	// Deactivating any plugin makes Action Scheduler re-check its migration: run that job.
	completeAsMigration();
} );
