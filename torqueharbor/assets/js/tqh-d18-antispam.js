/* global window, document, tqhD18AntiSpam */
( function () {
	'use strict';
	var loaded = {}, waiting = {}, widgets = [];
	function tqhRender( box ) {
		var provider = box.getAttribute( 'data-provider' ), api = provider === 'turnstile' ? window.turnstile : window.grecaptcha,
			token = box.querySelector( 'input' ), status = box.querySelector( '[role="status"]' ), options;
		if ( ! api || box.getAttribute( 'data-ready' ) ) { return; }
		options = {
			sitekey: box.getAttribute( 'data-sitekey' ),
			callback: function ( value ) { token.value = value; status.textContent = ''; },
			'expired-callback': function () { token.value = ''; status.textContent = tqhD18AntiSpam.expired; },
			'error-callback': function () { token.value = ''; status.textContent = tqhD18AntiSpam.unavailable; }
		};
		if ( provider === 'turnstile' ) { options.action = box.getAttribute( 'data-action' ); }
		widgets.push( { box: box, api: api, id: api.render( box.querySelector( '.tqh-antispam-widget' ), options ) } );
		box.setAttribute( 'data-ready', 'true' );
	}
	function tqhLoad( provider ) {
		var script;
		if ( loaded[ provider ] ) { waiting[ provider ].forEach( tqhRender ); return; }
		if ( loaded[ provider ] === false ) { return; }
		loaded[ provider ] = false;
		script = document.createElement( 'script' ); script.async = true; script.defer = true;
		script.src = provider === 'turnstile' ? 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit' : 'https://www.google.com/recaptcha/api.js?render=explicit';
		script.onload = function () {
			var api = provider === 'turnstile' ? window.turnstile : window.grecaptcha;
			if ( ! api ) { return; }
			api.ready( function () { loaded[ provider ] = true; waiting[ provider ].forEach( tqhRender ); } );
		};
		script.onerror = function () { waiting[ provider ].forEach( function ( box ) { box.querySelector( '[role="status"]' ).textContent = tqhD18AntiSpam.load_error; } ); };
		document.head.appendChild( script );
	}
	document.querySelectorAll( '.tqh-antispam' ).forEach( function ( box ) {
		var provider = box.getAttribute( 'data-provider' );
		if ( provider !== 'turnstile' && provider !== 'recaptcha' ) { return; }
		waiting[ provider ] = waiting[ provider ] || []; waiting[ provider ].push( box ); tqhLoad( provider );
	} );
	window.tqhAntiSpam = { reset: function () { widgets.forEach( function ( widget ) { widget.box.querySelector( 'input' ).value = ''; widget.api.reset( widget.id ); } ); } };
}() );
