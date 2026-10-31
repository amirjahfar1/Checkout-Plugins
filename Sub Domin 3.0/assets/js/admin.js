( function ( $ ) {
	'use strict';

	var i18n = window.wcpdcAdmin || { copied: 'Copied!', copy: 'Copy', toast: 'Copied to clipboard', manual: 'Selected. Press Ctrl+C to copy.' };
	var toastTimer = null;

	function toast( text ) {
		var $t = $( '.wcpdc-toast' );
		if ( ! $t.length ) {
			$t = $( '<div class="wcpdc-toast" role="status"></div>' ).appendTo( document.body );
		}
		$t.text( text ).addClass( 'is-visible' );
		window.clearTimeout( toastTimer );
		toastTimer = window.setTimeout( function () {
			$t.removeClass( 'is-visible' );
		}, 1800 );
	}

	// Copy buttons: copy the value next to the button, flash the button and show a toast.
	$( document ).on( 'click', '.wcpdc-copy-btn', function () {
		var $btn = $( this );
		var field = $btn.closest( '.wcpdc-copy__row' ).find( 'input, textarea' ).get( 0 );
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
			// The value is selected, so Ctrl+C / Cmd+C finishes the job.
			toast( i18n.manual );
		};

		field.focus();
		field.select();
		if ( navigator.clipboard && window.isSecureContext ) {
			navigator.clipboard.writeText( field.value ).then( done, function () {
				if ( legacy() ) {
					done();
				} else {
					manual();
				}
			} );
		} else if ( legacy() ) {
			done();
		} else {
			manual();
		}
	} );

	// Select the whole value when a read-only box is clicked.
	$( document ).on( 'focus click', '.wcpdc-copy input, .wcpdc-copy textarea', function () {
		this.select();
	} );

	// Confirm destructive actions.
	$( document ).on( 'submit', 'form[data-confirm]', function ( event ) {
		if ( ! window.confirm( $( this ).data( 'confirm' ) ) ) {
			event.preventDefault();
		}
	} );
}( jQuery ) );
