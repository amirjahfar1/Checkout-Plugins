( function ( $ ) {
	'use strict';

	function openForm() {
		$( document.body ).removeClass( 'wcpdc-hide-fields' );
	}

	// "Edit" opens the full billing form.
	$( document.body ).on( 'click', '.wcpdc-summary__edit', openForm );

	// If checkout rejects the details or the payment fails, show the form so the customer can fix them.
	$( document.body ).on( 'checkout_error', openForm );
}( jQuery ) );
