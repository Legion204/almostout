/* Product list: put the current refill days in the Quick edit field. The field is disabled, and so never saved, until then. */
( function () {
	if ( ! window.inlineEditPost ) {
		return;
	}
	var edit = window.inlineEditPost.edit;
	window.inlineEditPost.edit = function ( id ) {
		var result = edit.apply( this, arguments );
		var postId = 'object' === typeof id ? this.getId( id ) : id;
		var value = document.querySelector( '#post-' + postId + ' [data-almostout-refill-days]' );
		var field = document.querySelector( '#edit-' + postId + ' input[name="almostout_refill_days"]' );
		if ( value && field ) {
			field.value = value.getAttribute( 'data-almostout-refill-days' );
			field.disabled = false;
		}
		return result;
	};
}() );
