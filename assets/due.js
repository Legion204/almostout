/* Due for refill: open the short consent form inside the table. Without this script the link opens the full form. */
( function () {
	document.querySelectorAll( '[data-almostout-drawer]' ).forEach( function ( link ) {
		var drawer = document.getElementById( link.getAttribute( 'data-almostout-drawer' ) );
		if ( ! drawer ) {
			return;
		}
		function toggle( open ) {
			drawer.hidden = ! open;
			link.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
			( open ? drawer.querySelector( 'select' ) : link ).focus();
		}
		link.setAttribute( 'role', 'button' );
		link.setAttribute( 'aria-expanded', 'false' );
		link.setAttribute( 'aria-controls', drawer.id );
		link.addEventListener( 'click', function ( event ) {
			event.preventDefault();
			toggle( drawer.hidden );
		} );
		link.addEventListener( 'keydown', function ( event ) {
			if ( ' ' === event.key ) {
				event.preventDefault();
				toggle( drawer.hidden );
			}
		} );
		drawer.querySelector( '[data-almostout-close]' ).addEventListener( 'click', function () {
			toggle( false );
		} );
	} );
}() );
