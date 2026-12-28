/* Settings: show one section at a time, dim the coupon fields while the coupon is off, and warn before unsaved changes are lost. */
( function () {
	var form = document.getElementById( 'almostout-settings-form' );
	if ( ! form ) {
		return;
	}
	var KEY = 'almostout-settings-section';
	var links = Array.prototype.slice.call( document.querySelectorAll( '.almostout-wrap .ao-set-nav a' ) );
	var sections = Array.prototype.slice.call( form.querySelectorAll( '.ao-set-sec' ) );

	// Show one section. Without this script they are all visible, one under another.
	function show( id ) {
		if ( ! sections.some( function ( section ) {
			return section.id === id;
		} ) ) {
			return false;
		}
		sections.forEach( function ( section ) {
			section.hidden = section.id !== id;
		} );
		links.forEach( function ( link ) {
			if ( '#' + id === link.hash ) {
				link.setAttribute( 'aria-current', 'true' );
			} else {
				link.removeAttribute( 'aria-current' );
			}
		} );
		return true;
	}
	links.forEach( function ( link ) {
		link.addEventListener( 'click', function ( event ) {
			event.preventDefault();
			show( link.hash.slice( 1 ) );
			try {
				window.history.replaceState( null, '', link.hash );
			} catch ( e ) {} // Only the address is not updated.
		} );
	} );
	window.addEventListener( 'hashchange', function () {
		show( window.location.hash.slice( 1 ) );
	} );

	// First a section with a refused figure, then the one a link asks for, then the one in use before saving.
	var before = '';
	try {
		before = window.sessionStorage.getItem( KEY ) || '';
		window.sessionStorage.removeItem( KEY );
	} catch ( e ) {} // Storage is blocked: start at the first section.
	if ( ! show( form.getAttribute( 'data-almostout-show' ) ) && ! show( window.location.hash.slice( 1 ) ) && ! show( before ) ) {
		show( sections[ 0 ].id );
	}

	// The browser cannot show its message on a hidden field, and would refuse to save without a word. Show the first one.
	var shown = false;
	form.addEventListener( 'invalid', function ( event ) {
		var section = event.target.closest( '.ao-set-sec' );
		if ( section && ! shown ) {
			shown = true;
			show( section.id );
			window.setTimeout( function () {
				shown = false;
			} );
		}
	}, true );

	// Browsers may leave a focused text area behind the save bar.
	form.addEventListener( 'focusin', function ( event ) {
		if ( 'TEXTAREA' === event.target.tagName ) {
			event.target.scrollIntoView( { block: 'nearest' } );
		}
	} );

	var toggle = form.querySelector( '[name="almostout_settings[followup_enabled]"]' );
	var fields = document.getElementById( 'almostout-coupon-fields' );
	if ( toggle && fields ) {
		toggle.addEventListener( 'change', function () {
			fields.classList.toggle( 'is-off', ! toggle.checked );
		} );
	}

	function values() {
		return new URLSearchParams( new FormData( form ) ).toString();
	}
	var saved = values();
	var saving = false;
	form.addEventListener( 'submit', function () {
		saving = true;
		try {
			window.sessionStorage.setItem( KEY, sections.filter( function ( section ) {
				return ! section.hidden;
			} )[ 0 ].id );
		} catch ( e ) {} // Storage is blocked: nothing to remember.
	} );
	window.addEventListener( 'beforeunload', function ( event ) {
		if ( ! saving && values() !== saved ) {
			event.preventDefault();
			event.returnValue = '';
		}
	} );
}() );
