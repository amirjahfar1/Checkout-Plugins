( function () {
	'use strict';

	var registry = window.wc.wcBlocksRegistry;
	var wcSettings = window.wc.wcSettings;
	var decode = window.wp.htmlEntities.decodeEntities;
	var el = window.wp.element.createElement;

	// Newer WooCommerce exposes getPaymentMethodData(); older versions use the "<name>_data" setting.
	var settings;
	if ( typeof wcSettings.getPaymentMethodData === 'function' ) {
		settings = wcSettings.getPaymentMethodData( 'wcdc_gateway', {} );
	} else {
		settings = ( wcSettings.getSetting( 'paymentMethodData', {} ) || {} ).wcdc_gateway || wcSettings.getSetting( 'wcdc_gateway_data', {} );
	}
	settings = settings || {};

	var title = decode( settings.title || 'Online Payment' );

	function Content() {
		return el( 'div', null, decode( settings.description || '' ) );
	}

	registry.registerPaymentMethod( {
		name: 'wcdc_gateway',
		label: el( 'span', null, title ),
		ariaLabel: title,
		content: el( Content, null ),
		edit: el( Content, null ),
		canMakePayment: function () {
			return true;
		},
		supports: {
			features: settings.supports || [ 'products' ]
		}
	} );
}() );
