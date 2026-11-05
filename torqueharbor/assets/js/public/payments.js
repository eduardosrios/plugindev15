/* global wp: false, Promise: false */
( function ( window, document ) {
	'use strict';
	var tqhSquareSDK;
	function tqhEscape( value ) { var span = document.createElement( 'span' ); span.textContent = String( value ); return span.innerHTML.replace( /"/g, '&quot;' ); }
	function tqhDecimal( minor, exponent ) { var digits = String( minor ).padStart( exponent + 1, '0' ); return exponent ? digits.slice( 0, -exponent ) + '.' + digits.slice( -exponent ) : digits; }
	function tqhMinor( text, exponent ) {
		var pattern = new RegExp( '^([0-9]+)' + ( exponent ? '(?:\\.([0-9]{1,' + exponent + '}))?' : '' ) + '$' ), match = pattern.exec( text.trim() ), amount;
		if ( ! match ) { throw new Error( wp.i18n.__( 'Enter a valid amount in this currency.', 'torqueharbor' ) ); }
		amount = Number( match[ 1 ] + ( match[ 2 ] || '' ).padEnd( exponent, '0' ) );
		if ( ! Number.isSafeInteger( amount ) || amount < 1 ) { throw new Error( wp.i18n.__( 'Enter a positive supported amount.', 'torqueharbor' ) ); }
		return amount;
	}
	function tqhSDK( environment ) {
		if ( window.Square ) { return Promise.resolve(); }
		if ( ! tqhSquareSDK ) { tqhSquareSDK = new Promise( function ( resolve, reject ) { var script = document.createElement( 'script' ); script.src = environment === 'sandbox' ? 'https://sandbox.web.squarecdn.com/v1/square.js' : 'https://web.squarecdn.com/v1/square.js'; script.onload = resolve; script.onerror = function () { reject( new Error( wp.i18n.__( 'Secure card entry could not load. Choose another payment method.', 'torqueharbor' ) ) ); }; document.head.appendChild( script ); } ).catch( function ( error ) { tqhSquareSDK = null; throw error; } ); }
		return tqhSquareSDK;
	}
	function tqhMount( root ) {
		if ( root.getAttribute( 'data-tqh-payment-mounted' ) ) { return; }
		var host = root.closest( '[data-tqh-config],.tqh-portal[data-tqh-portal]' ), config, endpoint, csrf = '', nonce, model, card, busy = false, prepared = null, intents = {}, attempted = false;
		if ( ! host ) { return; }
		try { config = JSON.parse( host.getAttribute( 'data-tqh-config' ) || host.getAttribute( 'data-tqh-portal' ) ); } catch ( error ) { return; }
		root.setAttribute( 'data-tqh-payment-mounted', 'true' ); root.classList.add( 'tqh-public-payments' );
		endpoint = config.endpoint + ( host.hasAttribute( 'data-tqh-portal' ) ? 'public/' : '' ); nonce = config.rest_nonce || '';
		root.innerHTML = '<p role="status" data-tqh-payment-status></p><div data-tqh-payment-content></div>';
		var status = root.querySelector( '[data-tqh-payment-status]' ), content = root.querySelector( '[data-tqh-payment-content]' );
		function tqhRequest( action, payload, key ) {
			var headers = { 'Content-Type': 'application/json', 'X-TQH-Session': '1' };
			if ( csrf ) { headers[ 'X-TQH-CSRF' ] = csrf; } if ( nonce ) { headers[ 'X-WP-Nonce' ] = nonce; } if ( key ) { headers[ 'X-TQH-Key' ] = key; }
			return window.fetch( endpoint + action, { method: 'POST', credentials: 'same-origin', headers: headers, body: JSON.stringify( payload ), signal: window.AbortSignal.timeout( 30000 ) } ).then( function ( response ) { return response.json().then( function ( value ) { if ( ! response.ok ) { var error = new Error( value.message || wp.i18n.__( 'This payment action could not finish. Review its current operation before retrying.', 'torqueharbor' ) ); error.retrySafe = !! ( value.data && value.data.retry_safe === true ); throw error; } return value; } ); } );
		}
		function tqhKey( action, payload ) { var identity = action + JSON.stringify( payload ); if ( ! intents[ identity ] ) { intents[ identity ] = window.crypto.randomUUID(); } return intents[ identity ]; }
		function tqhBusy( work ) { if ( busy ) { return; } busy = true; host.tqhPaymentPending = ( host.tqhPaymentPending || 0 ) + 1; status.textContent = ''; content.querySelectorAll( 'button' ).forEach( function ( button ) { button.disabled = true; } ); Promise.resolve().then( work ).catch( function ( error ) { status.textContent = error.message; } ).finally( function () { busy = false; host.tqhPaymentPending = Math.max( 0, ( host.tqhPaymentPending || 1 ) - 1 ); content.querySelectorAll( 'button' ).forEach( function ( button ) { button.disabled = attempted && ! button.hasAttribute( 'data-tqh-woo-reconcile' ); } ); } ); }
		function tqhDestroyCard() { if ( card ) { card.destroy(); card = null; } }
		root.tqhPaymentDestroy = tqhDestroyCard;
		function tqhWoo( action, payload ) {
			attempted = true;
			return tqhRequest( action, payload, tqhKey( action, payload ) ).then( function ( result ) {
				if ( result.pay_url ) { var url = new URL( result.pay_url ); if ( url.origin !== window.location.origin || url.username || url.password ) { throw new Error( wp.i18n.__( 'The checkout destination is invalid. Review the original order.', 'torqueharbor' ) ); } window.location.assign( url.href ); return; }
				attempted = false; status.textContent = wp.i18n.__( 'The original order was reviewed. Check its current status and balance before another payment.', 'torqueharbor' ); return tqhRead();
			} ).catch( function ( error ) {
				if ( error.retrySafe ) { attempted = false; }
				return tqhRead().then( function () { throw error; } );
			} );
		}
		function tqhRead() {
			return tqhRequest( 'payments/read', { account_id: Number( root.getAttribute( 'data-tqh-account-payment' ) ) } ).then( function ( value ) {
				tqhDestroyCard(); model = value; root.setAttribute( 'data-tqh-account-revision', String( model.revision ) );
				var html = '<h4>' + tqhEscape( wp.i18n.__( 'Payment options', 'torqueharbor' ) ) + '</h4>', currency = model.balance.currency, exponent = model.balance.exponent;
				if ( model.invoice_due_at ) { html += '<p>' + tqhEscape( wp.i18n.__( 'Invoice due date (UTC)', 'torqueharbor' ) + ': ' + model.invoice_due_at ) + '</p>'; }
				( model.woocommerce || [] ).forEach( function ( order ) { html += '<p>' + tqhEscape( wp.i18n.__( 'WooCommerce order', 'torqueharbor' ) + ' ' + ( order.order_id || order.id ) + ': ' + order.status ) + '</p><button type="button" data-tqh-woo-reconcile="' + order.id + '">' + tqhEscape( wp.i18n.__( 'Review existing checkout', 'torqueharbor' ) ) + '</button>'; } );
				model.operations.forEach( function ( operation ) { html += '<p>' + tqhEscape( operation.provider + ': ' + operation.status + ' (' + currency + ' ' + tqhDecimal( operation.amount_minor, exponent ) + ')' ) + '</p>'; if ( operation.status === 'prepared' ) { html += '<button type="button" data-tqh-payment-cancel="' + operation.id + '">' + tqhEscape( wp.i18n.__( 'Cancel this unstarted payment', 'torqueharbor' ) ) + '</button>'; } else { html += '<p>' + tqhEscape( wp.i18n.__( 'Reconcile this existing payment with the business before starting another attempt. A timeout does not prove that no money moved.', 'torqueharbor' ) ) + '</p>'; } } );
				if ( ! model.online ) { content.innerHTML = html + '<p>' + tqhEscape( wp.i18n.__( 'This account uses the business offline payment instructions.', 'torqueharbor' ) ) + '</p>'; return; }
				if ( ! model.providers.length ) { content.innerHTML = html + '<p>' + tqhEscape( wp.i18n.__( 'Online payment is not configured. Contact the business to arrange payment.', 'torqueharbor' ) ) + '</p>'; return; }
				if ( ! model.payment_available_minor && ! model.security_available_minor ) { content.innerHTML = html + '<p>' + tqhEscape( wp.i18n.__( 'No unreserved payment or security amount is currently available.', 'torqueharbor' ) ) + '</p>'; return; }
				html += '<form data-tqh-payment-form><label>' + tqhEscape( wp.i18n.__( 'Payment method', 'torqueharbor' ) ) + '<select name="provider">' + model.providers.map( function ( provider ) { return '<option value="' + tqhEscape( provider.id ) + '">' + tqhEscape( provider.label ) + '</option>'; } ).join( '' ) + '</select></label><label>' + tqhEscape( wp.i18n.__( 'Purpose', 'torqueharbor' ) ) + '<select name="purpose">';
				if ( model.payment_available_minor ) { html += '<option value="payment">' + tqhEscape( wp.i18n.__( 'Service balance', 'torqueharbor' ) ) + '</option>'; }
				if ( model.security_available_minor ) { html += '<option value="security">' + tqhEscape( wp.i18n.__( 'Refundable security', 'torqueharbor' ) ) + '</option>'; }
				html += '</select></label><label>' + tqhEscape( wp.i18n.__( 'Amount', 'torqueharbor' ) ) + ' (' + tqhEscape( currency ) + ')<input name="amount" type="text" inputmode="decimal" required value="' + tqhDecimal( model.payment_available_minor || model.security_available_minor, exponent ) + '"></label><div data-tqh-payment-card></div><button type="submit">' + tqhEscape( wp.i18n.__( 'Continue to secure payment', 'torqueharbor' ) ) + '</button><p>' + tqhEscape( wp.i18n.__( 'Approval, reserved capacity and payment remain separate. Returning from checkout does not confirm payment.', 'torqueharbor' ) ) + '</p></form>';
				content.innerHTML = html;
			} );
		}
		content.addEventListener( 'click', function ( event ) { var button = event.target.closest( '[data-tqh-woo-reconcile]' ); if ( button ) { tqhBusy( function () { return tqhWoo( 'payments/woocommerce-reconcile', { binding_id: Number( button.getAttribute( 'data-tqh-woo-reconcile' ) ) } ); } ); } } );
		content.addEventListener( 'change', function ( event ) { if ( event.target.name === 'provider' || event.target.name === 'amount' || event.target.name === 'purpose' ) { tqhDestroyCard(); prepared = null; var provider = content.querySelector( '[name="provider"]' ), purpose = content.querySelector( '[name="purpose"]' ); if ( provider && provider.value === 'woocommerce' ) { purpose.value = 'payment'; } if ( event.target.name === 'purpose' || ( event.target.name === 'provider' && provider.value === 'woocommerce' ) ) { content.querySelector( '[name="amount"]' ).value = tqhDecimal( model[ purpose.value + '_available_minor' ], model.balance.exponent ); } } } );
		content.addEventListener( 'click', function ( event ) { var button = event.target.closest( '[data-tqh-payment-cancel]' ); if ( button ) { tqhBusy( function () { var payload = { operation_id: Number( button.getAttribute( 'data-tqh-payment-cancel' ) ) }; return tqhRequest( 'payments/cancel', payload, tqhKey( 'cancel', payload ) ).then( tqhRead ); } ); } } );
		content.addEventListener( 'submit', function ( event ) {
			event.preventDefault(); if ( busy || attempted || ! event.target.reportValidity() ) { return; }
			tqhBusy( function () {
				var form = event.target, provider = model.providers.find( function ( item ) { return item.id === form.elements.provider.value; } ), amount = tqhMinor( form.elements.amount.value, model.balance.exponent ), purpose = form.elements.purpose.value;
				if ( amount > model[ purpose + '_available_minor' ] ) { throw new Error( wp.i18n.__( 'This amount exceeds the current unreserved balance.', 'torqueharbor' ) ); }
				if ( provider.id === 'woocommerce' ) { if ( purpose !== 'payment' ) { throw new Error( wp.i18n.__( 'WooCommerce checkout collects the service balance. Choose a direct payment method for refundable security.', 'torqueharbor' ) ); } return tqhWoo( 'payments/woocommerce', { account_id: model.id, revision: model.revision, amount_minor: amount } ); }
				if ( provider.id === 'square' && ! card ) {
					var cardBox = content.querySelector( '[data-tqh-payment-card]' );
					if ( ! cardBox.querySelector( '[data-tqh-square-entry]' ) ) { cardBox.innerHTML = '<fieldset><legend>' + tqhEscape( wp.i18n.__( 'Billing contact for secure card verification', 'torqueharbor' ) ) + '</legend><p>' + tqhEscape( wp.i18n.__( 'Provide your current billing details where available. These details go to the card provider for this payment.', 'torqueharbor' ) ) + '</p>' + [ [ 'givenName', wp.i18n.__( 'Given name', 'torqueharbor' ), 'text', 'given-name' ], [ 'familyName', wp.i18n.__( 'Family name', 'torqueharbor' ), 'text', 'family-name' ], [ 'email', wp.i18n.__( 'Billing email', 'torqueharbor' ), 'email', 'email' ], [ 'phone', wp.i18n.__( 'Billing phone', 'torqueharbor' ), 'tel', 'tel' ], [ 'postalCode', wp.i18n.__( 'Postal code', 'torqueharbor' ), 'text', 'postal-code' ], [ 'countryCode', wp.i18n.__( 'Two-letter billing country code', 'torqueharbor' ), 'text', 'country' ] ].map( function ( field ) { return '<label>' + tqhEscape( field[ 1 ] ) + '<input name="tqh_billing_' + field[ 0 ] + '" type="' + field[ 2 ] + '" autocomplete="' + field[ 3 ] + '" maxlength="' + ( field[ 0 ] === 'countryCode' ? '2' : '254' ) + '"' + ( field[ 0 ] === 'countryCode' ? ' pattern="[A-Za-z]{2}"' : '' ) + '></label>'; } ).join( '' ) + '<div data-tqh-square-entry></div></fieldset>'; }
					return tqhSDK( provider.card.environment ).then( function () { return window.tqhPaymentsSquare.mount( cardBox.querySelector( '[data-tqh-square-entry]' ), Object.assign( {}, provider.card, { amount: tqhDecimal( amount, model.balance.exponent ), currencyCode: model.balance.currency } ) ); } ).then( function ( ready ) { card = ready; status.textContent = wp.i18n.__( 'Enter your card details, then continue to submit this payment.', 'torqueharbor' ); } );
				}
				var billing = {}; form.querySelectorAll( '[name^="tqh_billing_"]' ).forEach( function ( field ) { var value = field.value.trim(), key = field.name.slice( 12 ); if ( value ) { billing[ key ] = key === 'countryCode' ? value.toUpperCase() : value; } } );
				return ( provider.id === 'square' ? card.tokenize( billing ) : Promise.resolve( '' ) ).then( function ( token ) {
					var payload = { account_id: model.id, revision: model.revision, provider: provider.id, purpose: purpose, amount_minor: amount, intent: 'collect' };
					return ( prepared ? Promise.resolve( prepared ) : tqhRequest( 'payments/prepare', payload, tqhKey( 'prepare', payload ) ) ).then( function ( operation ) {
						prepared = operation; attempted = true;
						var run = { operation_id: operation.operation_id, return_url: window.location.href }; if ( token ) { run.source_token = token; }
						return tqhRequest( 'payments/run', run );
					} );
				} ).then( function ( result ) {
					var payment = result.payment, url, allowed;
					if ( payment.redirect_url ) { url = new URL( payment.redirect_url ); allowed = payment.provider === 'stripe' ? [ 'checkout.stripe.com' ] : [ 'www.paypal.com', 'www.sandbox.paypal.com' ]; if ( url.protocol !== 'https:' || allowed.indexOf( url.hostname ) === -1 || url.username || url.password ) { throw new Error( wp.i18n.__( 'The secure payment destination is invalid. Reconcile the existing operation.', 'torqueharbor' ) ); } window.location.assign( url.href ); return; }
					if ( payment.form_action ) { allowed = [ 'https://test.authorize.net/payment/payment', 'https://accept.authorize.net/payment/payment' ]; if ( allowed.indexOf( payment.form_action ) === -1 || typeof payment.form_fields.token !== 'string' ) { throw new Error( wp.i18n.__( 'The secure payment form is invalid. Reconcile the existing operation.', 'torqueharbor' ) ); } var hosted = document.createElement( 'form' ), field = document.createElement( 'input' ); hosted.method = 'POST'; hosted.action = payment.form_action; field.type = 'hidden'; field.name = 'token'; field.value = payment.form_fields.token; hosted.appendChild( field ); document.body.appendChild( hosted ); hosted.submit(); return; }
					attempted = false; prepared = null; status.textContent = wp.i18n.__( 'The provider response was recorded. Review the current balance; approval and capacity remain separate.', 'torqueharbor' ); return tqhRead();
				} ).catch( function ( error ) { if ( attempted ) { status.textContent = wp.i18n.__( 'This attempt may have reached the provider. Keep its existing operation and ask the business to reconcile it before another attempt.', 'torqueharbor' ); return tqhRead().then( function () { throw new Error( wp.i18n.__( 'This attempt may have reached the provider. Reconcile its existing operation before retrying.', 'torqueharbor' ) + ' ' + error.message ); } ); } throw error; } );
			} );
		} );
		tqhBusy( function () { return window.tqhPublicSession.tqh_start( endpoint + 'session', function () { return tqhRequest( 'session', {} ); } ).then( function ( session ) { csrf = session.csrf; nonce = session.rest_nonce || ''; return tqhRead(); } ); } );
	}
	function tqhScan( scope ) { if ( scope.matches && scope.matches( '[data-tqh-account-payment]' ) ) { tqhMount( scope ); } scope.querySelectorAll( '[data-tqh-account-payment]' ).forEach( tqhMount ); }
	if ( document.readyState === 'loading' ) { document.addEventListener( 'DOMContentLoaded', function () { tqhScan( document ); } ); } else { tqhScan( document ); }
	document.addEventListener( 'tqh:embed-rendered', function ( event ) { if ( event.detail && event.detail.root ) { tqhScan( event.detail.root ); } } );
}( window, document ) );
