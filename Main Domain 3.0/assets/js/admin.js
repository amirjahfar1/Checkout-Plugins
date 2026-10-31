( function ( $ ) {
	'use strict';

	var i18n = window.wcdcAdmin || {};
	var toastTimer = null;

	function toast( text ) {
		var $t = $( '.wcdc-toast' );
		if ( ! $t.length ) {
			$t = $( '<div class="wcdc-toast" role="status"></div>' ).appendTo( document.body );
		}
		$t.text( text ).addClass( 'is-visible' );
		window.clearTimeout( toastTimer );
		toastTimer = window.setTimeout( function () {
			$t.removeClass( 'is-visible' );
		}, 1800 );
	}

	// Copy buttons: copy the value next to the button, flash the button and show a toast.
	$( document ).on( 'click', '.wcdc-copy-btn', function () {
		var $btn = $( this );
		var field = $btn.closest( '.wcdc-copy__row' ).find( 'input, textarea' ).get( 0 );
		if ( ! field ) {
			return;
		}

		var done = function () {
			$btn.addClass( 'is-done' ).find( 'span' ).text( i18n.copied );
			toast( i18n.toast );
			window.setTimeout( function () {
				$btn.removeClass( 'is-done' ).find( 'span' ).text( i18n.copy );
			}, 1800 );
		};
		var legacy = function () {
			try {
				return document.execCommand( 'copy' );
			} catch ( e ) {
				return false;
			}
		};
		var manual = function () {
			toast( i18n.manual );
		};

		// A masked secret must be readable to be copied: show it for the copy, then restore.
		var wasPassword = 'password' === field.type;
		if ( wasPassword ) {
			field.type = 'text';
		}
		field.focus();
		field.select();

		var restore = function () {
			if ( wasPassword ) {
				field.type = 'password';
			}
		};

		if ( navigator.clipboard && window.isSecureContext ) {
			navigator.clipboard.writeText( field.value ).then( function () {
				restore();
				done();
			}, function () {
				var ok = legacy();
				restore();
				if ( ok ) {
					done();
				} else {
					manual();
				}
			} );
		} else {
			var ok = legacy();
			restore();
			if ( ok ) {
				done();
			} else {
				manual();
			}
		}
	} );

	// Show / hide a masked secret.
	$( document ).on( 'click', '.wcdc-reveal-btn', function () {
		var $btn = $( this );
		var field = $btn.closest( '.wcdc-copy__row' ).find( 'input' ).get( 0 );
		if ( ! field ) {
			return;
		}
		var show = 'password' === field.type;
		field.type = show ? 'text' : 'password';
		$btn.find( 'span' ).text( show ? i18n.hide : i18n.show );
	} );

	// Select the whole value when a read-only box is clicked.
	$( document ).on( 'focus click', '.wcdc-copy input[type="text"], .wcdc-copy textarea', function () {
		this.select();
	} );

	// Confirm destructive actions.
	$( document ).on( 'submit', 'form[data-confirm]', function ( event ) {
		if ( ! window.confirm( $( this ).data( 'confirm' ) ) ) {
			event.preventDefault();
		}
	} );

	// Inline edit of the saved payment site address.
	$( document ).on( 'click', '.wcdc-edit-toggle', function () {
		$( '.wcdc-edit' ).addClass( 'is-open' ).find( 'input[type="text"]' ).trigger( 'focus' );
	} );
	$( document ).on( 'click', '.wcdc-edit-cancel', function () {
		$( '.wcdc-edit' ).removeClass( 'is-open' );
	} );

	// Smart connection-code field: check the code as it is pasted, before anything is saved.
	function decodeCode( raw ) {
		var code = $.trim( raw );
		if ( 0 !== code.indexOf( 'wcpdc1.' ) ) {
			return null;
		}
		try {
			var b64 = code.slice( 7 ).replace( /-/g, '+' ).replace( /_/g, '/' );
			while ( b64.length % 4 ) {
				b64 += '=';
			}
			var data = JSON.parse( window.atob( b64 ) );
			if ( data && data.u && data.s && String( data.s ).length >= 32 ) {
				return data;
			}
		} catch ( e ) {
			return null;
		}
		return null;
	}

	$( document ).on( 'input paste change', '.wcdc-code-input', function () {
		var $input = $( this );
		var $form = $input.closest( 'form' );
		var $preview = $form.find( '.wcdc-code-preview' );
		var $submit = $form.find( '.wcdc-code-submit' );

		// Let the pasted text land before reading it.
		window.setTimeout( function () {
			var value = $.trim( $input.val() );
			if ( '' === value ) {
				$preview.text( '' ).removeClass( 'is-ok is-bad' );
				$submit.prop( 'disabled', false );
				return;
			}
			var data = decodeCode( value );
			if ( data ) {
				var host = data.u;
				try {
					host = new window.URL( data.u ).host;
				} catch ( e ) {
					host = data.u;
				}
				$preview.text( '✓ ' + i18n.valid + ' ' + host ).removeClass( 'is-bad' ).addClass( 'is-ok' );
				$submit.prop( 'disabled', false );
			} else {
				$preview.text( '✗ ' + i18n.invalid ).removeClass( 'is-ok' ).addClass( 'is-bad' );
				$submit.prop( 'disabled', true );
			}
		}, 0 );
	} );

	$( function () {
		var $accent = $( '.wcdc-color-field' );
		var $previewButton = $( '#wcdc-preview-button' );
		var $previewName = $( '#wcdc-preview-name' );
		var $previewLogo = $( '#wcdc-preview-logo' );

		// Colour picker with a live preview of the pay button.
		if ( $accent.length && $.fn.wpColorPicker ) {
			$accent.wpColorPicker( {
				change: function ( event, ui ) {
					$previewButton.css( 'background', ui.color.toString() );
				},
				clear: function () {
					$previewButton.css( 'background', '#4f46e5' );
				}
			} );
		}

		// Store name preview.
		$( '#wcdc-store-name' ).on( 'input', function () {
			var value = $.trim( $( this ).val() );
			$previewName.text( value || $( this ).attr( 'placeholder' ) );
		} );

		// Logo picker.
		var frame = null;
		var $input = $( '#wcdc-logo_id' );

		$( '#wcdc-logo-select' ).on( 'click', function ( event ) {
			event.preventDefault();

			if ( ! frame ) {
				frame = wp.media( {
					title: $( this ).data( 'title' ),
					library: { type: 'image' },
					multiple: false
				} );
				frame.on( 'select', function () {
					var attachment = frame.state().get( 'selection' ).first().toJSON();
					var url = attachment.sizes && attachment.sizes.medium ? attachment.sizes.medium.url : attachment.url;
					$input.val( attachment.id );
					$previewLogo.attr( 'src', url ).show();
				} );
			}
			frame.open();
		} );

		$( '#wcdc-logo-remove' ).on( 'click', function ( event ) {
			event.preventDefault();
			$input.val( '' );
			$previewLogo.hide().attr( 'src', '' );
		} );
	} );
}( jQuery ) );
