( function ( $ ) {
	'use strict';

	var params = window.wcdcCheckout || {};
	var overlayId = 'wcdc-loader';
	var timer = null;

	function show() {
		if ( document.getElementById( overlayId ) ) {
			return;
		}

		var $overlay = $( '<div/>', {
			id: overlayId,
			'class': 'wcdc-loader',
			role: 'status',
			'aria-live': 'polite'
		} );
		$overlay.append( $( '<div/>', { 'class': 'wcdc-loader__spinner' } ) );
		$overlay.append( $( '<p/>', { 'class': 'wcdc-loader__message', text: params.message || '' } ) );
		$( 'body' ).append( $overlay );

		// Never trap the customer if the redirect does not happen.
		window.clearTimeout( timer );
		timer = window.setTimeout( hide, 20000 );
	}

	function hide() {
		window.clearTimeout( timer );
		$( '#' + overlayId ).remove();
	}

	// Classic checkout.
	$( document.body )
		.on( 'submit', 'form.checkout', show )
		.on( 'checkout_error', hide );

	// Block checkout: follow the checkout store, and only for our payment method.
	if ( window.wp && window.wp.data && window.wp.data.subscribe ) {
		var wasBusy = false;

		window.wp.data.subscribe( function () {
			var checkout = window.wp.data.select( 'wc/store/checkout' );
			var payment = window.wp.data.select( 'wc/store/payment' );
			if ( ! checkout || ! payment ) {
				return;
			}

			var busy = checkout.isProcessing && checkout.isProcessing();
			var failed = checkout.hasError && checkout.hasError();
			var ours = payment.getActivePaymentMethod && 'wcdc_gateway' === payment.getActivePaymentMethod();

			if ( busy && ! failed && ours ) {
				wasBusy = true;
				show();
			} else if ( wasBusy && ( failed || ! busy ) && ! ( checkout.isComplete && checkout.isComplete() ) ) {
				// The order failed or was edited: let the customer fix it.
				wasBusy = false;
				hide();
			}
		} );
	}
}( jQuery ) );
