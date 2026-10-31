( function ( $ ) {
	'use strict';

	// If checkout rejects the prefilled details, show the form so the customer can fix them.
	$( document.body ).on( 'checkout_error', function () {
		$( document.body ).removeClass( 'wcpdc-hide-fields' );
	} );
}( jQuery ) );
