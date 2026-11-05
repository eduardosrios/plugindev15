( function ( window, document ) {
	'use strict';
	var tqhRoot = document.querySelector( '[data-tqh-feedback]' );
	if ( ! tqhRoot ) { return; }
	var tqhForm = tqhRoot.querySelector( 'form' );
	var tqhStatus = tqhRoot.querySelector( '[data-tqh-feedback-status]' );
	var tqhSession;
	var tqhOperation = null;
	var tqhBusy = false;
	function tqhMessage( text, failed ) {
		tqhStatus.setAttribute( 'role', failed ? 'alert' : 'status' );
		tqhStatus.textContent = text;
	}
	function tqhLock( locked ) {
		tqhForm.querySelectorAll( 'input, select, textarea' ).forEach( function ( control ) { control.disabled = locked; } );
	}
	function tqhSaved( data ) {
		tqhForm.hidden = true;
		var saved = tqhRoot.querySelector( '[data-tqh-feedback-saved]' );
		saved.textContent = '';
		var rating = document.createElement( 'p' );
		rating.textContent = window.wp.i18n.__( 'Your recorded rating:', 'torqueharbor' ) + ' ' + data.rating + ' / 5';
		saved.appendChild( rating );
		if ( data.comment ) {
			var comment = document.createElement( 'p' );
			comment.textContent = data.comment;
			saved.appendChild( comment );
		}
		tqhMessage( window.wp.i18n.__( 'Thank you. Your actual feedback is recorded.', 'torqueharbor' ), false );
	}
	function tqhSend( action, payload ) {
		var headers = { 'Content-Type': 'application/json', 'X-TQH-CSRF': tqhSession.csrf };
		if ( tqhSession.rest_nonce ) { headers[ 'X-WP-Nonce' ] = tqhSession.rest_nonce; }
		return window.fetch( tqhRoot.dataset.api + action, { method: 'POST', credentials: 'same-origin', cache: 'no-store', headers: headers, body: JSON.stringify( payload ) } ).then( function ( response ) {
			return response.json().then( function ( body ) {
				if ( ! response.ok || body.error ) {
					var error = new Error( body.error ? body.error.message : window.wp.i18n.__( 'The request failed.', 'torqueharbor' ) );
					error.tqhRetry = !!( body.error && ( body.error.retry_same_key || body.error.committed === 'unknown' ) );
					error.tqhDefinite = true;
					throw error;
				}
				return body.data;
			} );
		} );
	}
	tqhForm.addEventListener( 'submit', function ( event ) {
		event.preventDefault();
		if ( tqhBusy || ! tqhSession ) { return; }
		if ( ! tqhOperation ) {
			if ( ! tqhForm.reportValidity() ) { return; }
			var bytes = new TextEncoder().encode( tqhForm.elements.comment.value ).length;
			if ( bytes > 2000 ) { tqhMessage( window.wp.i18n.__( 'Shorten the comment to 2,000 UTF-8 bytes.', 'torqueharbor' ), true ); return; }
			var random = new Uint8Array( 16 );
			window.crypto.getRandomValues( random );
			tqhOperation = { id: Number( tqhRoot.dataset.id ), token: tqhRoot.dataset.token, rating: Number( tqhForm.elements.rating.value ), comment: tqhForm.elements.comment.value, key: Array.from( random, function ( part ) { return part.toString( 16 ).padStart( 2, '0' ); } ).join( '' ) };
		}
		tqhBusy = true;
		tqhLock( true );
		tqhForm.querySelector( 'button' ).disabled = true;
		tqhSend( 'submit', tqhOperation ).then( tqhSaved ).catch( function ( error ) {
			var retry = ! error.tqhDefinite || error.tqhRetry;
			if ( ! retry ) { tqhOperation = null; tqhLock( false ); }
			tqhMessage( error.message + ( retry ? ' ' + window.wp.i18n.__( 'Retry this same submission before changing your answers.', 'torqueharbor' ) : '' ), true );
		} ).finally( function () { tqhBusy = false; tqhForm.querySelector( 'button' ).disabled = false; } );
	} );
	window.fetch( tqhRoot.dataset.session, { method: 'POST', credentials: 'same-origin', cache: 'no-store', headers: { 'X-TQH-Session': '1' } } ).then( function ( response ) {
		return response.json().then( function ( data ) {
			if ( ! response.ok || ! data.csrf ) { throw new Error( data.message || window.wp.i18n.__( 'The private session could not start. Reload this page.', 'torqueharbor' ) ); }
			tqhSession = data;
			return tqhSend( 'read', { id: Number( tqhRoot.dataset.id ), token: tqhRoot.dataset.token } );
		} );
	} ).then( function ( data ) {
		if ( data.status === 'submitted' ) { tqhSaved( data ); return; }
		tqhForm.hidden = false;
		tqhMessage( data.label + ' — ' + window.wp.i18n.__( 'Choose your rating and submit once.', 'torqueharbor' ), false );
	} ).catch( function ( error ) { tqhMessage( error.message, true ); } );
}( window, document ) );
