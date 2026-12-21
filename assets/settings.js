/* Settings: dim the coupon fields while the coupon is off, and warn before unsaved changes are lost. */
( function () {
	var form = document.getElementById( 'almostout-settings-form' );
	var toggle = form && form.querySelector( '[name="almostout_settings[followup_enabled]"]' );
	var fields = document.getElementById( 'almostout-coupon-fields' );
	if ( ! toggle || ! fields ) {
		return;
	}
	toggle.addEventListener( 'change', function () {
		fields.classList.toggle( 'is-off', ! toggle.checked );
	} );

	function values() {
		return new URLSearchParams( new FormData( form ) ).toString();
	}
	var saved = values();
	var saving = false;
	form.addEventListener( 'submit', function () {
		saving = true;
	} );
	window.addEventListener( 'beforeunload', function ( event ) {
		if ( ! saving && values() !== saved ) {
			event.preventDefault();
			event.returnValue = '';
		}
	} );
}() );
