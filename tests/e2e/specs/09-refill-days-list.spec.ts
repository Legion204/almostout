/**
 * Product list: refill days column, Bulk edit and Quick edit, in the real WooCommerce forms.
 */
import { test, expect } from '../helpers/fixtures';
import { createProduct } from '../helpers/sandbox';

test( 'refill days: set many with Bulk edit, one with Quick edit, and other edits leave them alone', async ( { admin, shot } ) => {
	const tag = `Bulk ${ Date.now() }`;
	const ids = [ 1, 2, 3 ].map( ( n ) => createProduct( `${ tag } no${ n }` ) );
	const list = `/wp-admin/edit.php?post_type=product&s=${ encodeURIComponent( tag ) }`;
	const cell = ( id: number ) => admin.locator( `#post-${ id } .column-almostout_refill_days` );

	const bulk = async ( products: number[], choice: string, days?: string ) => {
		await admin.goto( list );
		for ( const id of products ) {
			await admin.locator( `#cb-select-${ id }` ).check();
		}
		await admin.locator( '#bulk-action-selector-top' ).selectOption( 'edit' );
		await admin.locator( '#doaction' ).click();
		const form = admin.locator( '#bulk-edit' );
		const number = form.locator( 'input[name="almostout_refill_days"]' );
		await expect( number ).toBeHidden();
		await form.locator( 'select[name="change_almostout_refill_days"]' ).selectOption( choice );
		if ( undefined !== days ) {
			await number.fill( days );
			await number.scrollIntoViewIfNeeded();
			await shot( admin, 'bulk-edit' );
		}
		await Promise.all( [ admin.waitForNavigation(), form.locator( '#bulk_edit' ).click() ] );
		await admin.goto( list );
	};
	const quick = async ( id: number ) => {
		await admin.locator( `#post-${ id }` ).hover();
		await admin.locator( `#post-${ id } .editinline` ).click();
		return admin.locator( `#edit-${ id }` );
	};
	const save = async ( id: number ) => {
		await admin.locator( `#edit-${ id } .save` ).click();
		await expect( admin.locator( `#edit-${ id }` ) ).toHaveCount( 0 );
	};

	await test.step( 'bulk edit sets two products and leaves the third', async () => {
		await admin.goto( list );
		await expect( cell( ids[ 0 ] ) ).toHaveText( 'Off' );
		await bulk( [ ids[ 0 ], ids[ 1 ] ], '1', '45' );
		await expect( cell( ids[ 0 ] ) ).toHaveText( '45 days' );
		await expect( cell( ids[ 1 ] ) ).toHaveText( '45 days' );
		await expect( cell( ids[ 2 ] ) ).toHaveText( 'Off' );
		await shot( admin, 'column' );
	} );

	await test.step( 'a bulk edit of something else changes nothing', async () => {
		await bulk( ids, '' );
		await expect( cell( ids[ 0 ] ) ).toHaveText( '45 days' );
		await expect( cell( ids[ 2 ] ) ).toHaveText( 'Off' );
	} );

	await test.step( 'quick edit opens with the current value, each time for the right product', async () => {
		let form = await quick( ids[ 0 ] );
		const field = 'input[name="almostout_refill_days"]';
		await expect( form.locator( field ) ).toHaveValue( '45' );
		await form.locator( field ).scrollIntoViewIfNeeded();
		await shot( admin, 'quick-edit' );
		await form.locator( field ).fill( '60' );
		await save( ids[ 0 ] );
		await expect( cell( ids[ 0 ] ) ).toHaveText( '60 days' );
		form = await quick( ids[ 2 ] );
		await expect( form.locator( field ) ).toHaveValue( '' );
		await form.locator( 'input[name="post_title"]' ).fill( `${ tag } renamed` );
		await save( ids[ 2 ] );
		await expect( cell( ids[ 2 ] ) ).toHaveText( 'Off' );
		form = await quick( ids[ 0 ] );
		await expect( form.locator( field ) ).toHaveValue( '60' );
		await form.locator( 'input[name="post_title"]' ).fill( `${ tag } renamed too` );
		await save( ids[ 0 ] );
		await admin.goto( list );
		await expect( cell( ids[ 0 ] ) ).toHaveText( '60 days' );
	} );

	await test.step( 'bulk edit turns reminders off', async () => {
		await bulk( ids, 'off' );
		for ( const id of ids ) {
			await expect( cell( id ) ).toHaveText( 'Off' );
		}
		await admin.setViewportSize( { width: 390, height: 844 } );
		await admin.goto( list );
		await admin.locator( `#post-${ ids[ 0 ] } .toggle-row` ).click();
		await expect( cell( ids[ 0 ] ) ).toBeVisible();
		await shot( admin, 'column-phone' );
	} );
} );
