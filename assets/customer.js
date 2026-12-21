/* Customer page: copy a coupon code. The buttons stay hidden without this script; the code itself is always shown. */
( function () {
	if ( ! window.ClipboardJS ) {
		return;
	}
	document.querySelectorAll( '[data-clipboard-text]' ).forEach( function ( button ) {
		button.hidden = false;
	} );
	new window.ClipboardJS( '[data-clipboard-text]' ).on( 'success', function ( event ) {
		var button = event.trigger,
			label = button.textContent,
			copied = button.getAttribute( 'data-almostout-copied' );
		if ( label === copied ) {
			return;
		}
		button.textContent = copied;
		window.wp.a11y.speak( copied );
		window.setTimeout( function () {
			button.textContent = label;
		}, 2000 );
	} );
}() );
