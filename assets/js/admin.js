( function () {
	'use strict';

	var guide = document.querySelector( '.qvapay-wc-registration' );
	if ( ! guide ) {
		return;
	}

	var status = guide.querySelector( '.qvapay-wc-registration__status' );

	function announce( message, isError ) {
		status.textContent = message;
		status.classList.toggle( 'is-error', Boolean( isError ) );
	}

	function fallbackCopy( text ) {
		var input = document.createElement( 'textarea' );
		input.value = text;
		input.setAttribute( 'readonly', '' );
		input.style.position = 'fixed';
		input.style.opacity = '0';
		document.body.appendChild( input );
		input.select();

		var copied = document.execCommand( 'copy' );
		document.body.removeChild( input );
		return copied;
	}

	guide.addEventListener( 'click', function ( event ) {
		var button = event.target.closest( '.qvapay-wc-copy' );
		if ( ! button ) {
			return;
		}

		var text = button.getAttribute( 'data-copy-text' ) || '';
		var copied = function () {
			announce( 'Copiado: ' + button.closest( '.qvapay-wc-registration__field' ).querySelector( 'h4' ).textContent, false );
		};
		var failed = function () {
			announce( 'No se pudo copiar automáticamente. Selecciona y copia el valor manualmente.', true );
		};

		if ( navigator.clipboard && window.isSecureContext ) {
			navigator.clipboard.writeText( text ).then( copied ).catch( function () {
				if ( fallbackCopy( text ) ) {
					copied();
				} else {
					failed();
				}
			} );
			return;
		}

		if ( fallbackCopy( text ) ) {
			copied();
		} else {
			failed();
		}
	} );
} )();
