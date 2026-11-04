/* global window, document, tqhD18Analytics, URL */
( function () {
	'use strict';
	var states = {}, settings = tqhD18Analytics.providers,
		events = { booking_view: [ 'ViewContent', 'booking_view' ], booking_start: [ 'InitiateCheckout', 'begin_checkout' ], booking_complete: [ 'Lead', 'generate_lead' ] };
	function tqhSafe( provider ) {
		var configured, current, referrer;
		try {
			configured = new URL( settings[ provider ].page ); current = new URL( window.location.href );
			if ( configured.protocol !== 'https:' || current.href !== configured.href || current.search || current.hash ) { return false; }
			if ( document.referrer ) {
				referrer = new URL( document.referrer );
				if ( referrer.href !== configured.href && referrer.href !== configured.origin + '/' ) { return false; }
			}
			return true;
		} catch ( error ) { return false; }
	}
	function tqhScript( source, done ) {
		var script = document.createElement( 'script' ); script.async = true; script.referrerPolicy = 'no-referrer'; script.src = source;
		script.onload = done; script.onerror = function () {};
		document.head.appendChild( script );
	}
	function tqhGoogle() { window.tqhD18Layer.push( arguments ); }
	function tqhStart( provider ) {
		var state = states[ provider ], config = settings[ provider ], queue;
		if ( ! state.allowed || ! tqhSafe( provider ) ) { return false; }
		if ( state.loaded ) {
			if ( provider === 'meta_pixel' ) { window.fbq( 'consent', 'grant' ); }
			else { window[ 'ga-disable-' + config.id ] = false; }
			return true;
		}
		if ( provider === 'meta_pixel' ) {
			if ( window.fbq ) { return false; }
			queue = function () { if ( queue.callMethod ) { queue.callMethod.apply( queue, arguments ); } else { queue.queue.push( arguments ); } };
			queue.queue = []; queue.push = queue; queue.loaded = true; queue.version = '2.0'; window.fbq = queue;
			if ( ! window._fbq ) { window._fbq = queue; }
			window.fbq( 'consent', 'grant' ); window.fbq( 'set', 'autoConfig', false, config.id ); window.fbq( 'init', config.id );
			tqhScript( 'https://connect.facebook.net/en_US/fbevents.js', function () { state.ready = true; if ( ! state.allowed ) { window.fbq( 'consent', 'revoke' ); } } );
		} else {
			window.tqhD18Layer = window.tqhD18Layer || [];
			window[ 'ga-disable-' + config.id ] = false;
			tqhGoogle( 'consent', 'default', { analytics_storage: 'granted', ad_storage: 'denied', ad_user_data: 'denied', ad_personalization: 'denied' } );
			tqhGoogle( 'js', new Date() );
			tqhGoogle( 'config', config.id, { send_page_view: false, page_location: config.page, page_referrer: '', page_title: 'TorqueHarbor booking', allow_google_signals: false, allow_ad_personalization_signals: false, cookie_prefix: 'tqh_d18' } );
			tqhScript( 'https://www.googletagmanager.com/gtag/js?id=' + encodeURIComponent( config.id ) + '&l=tqhD18Layer', function () { state.ready = true; } );
		}
		state.loaded = true; return true;
	}
	function tqhEvent( name ) {
		if ( arguments.length !== 1 || ! Object.prototype.hasOwnProperty.call( events, name ) ) { return false; }
		Object.keys( settings ).forEach( function ( provider ) {
			var state = states[ provider ], config = settings[ provider ];
			if ( ! state.allowed || ! state.ready || ! tqhSafe( provider ) ) { return; }
			if ( provider === 'meta_pixel' ) { window.fbq( 'trackSingle', config.id, events[ name ][ 0 ] ); }
			else { tqhGoogle( 'event', events[ name ][ 1 ], { send_to: config.id, page_location: config.page, page_referrer: '', page_title: 'TorqueHarbor booking' } ); }
		} );
		return true;
	}
	Object.keys( settings ).forEach( function ( provider ) { states[ provider ] = { allowed: false, loaded: false, ready: false }; } );
	document.querySelectorAll( '[data-tqh-analytics]' ).forEach( function ( checkbox ) {
		checkbox.checked = false;
		checkbox.addEventListener( 'change', function () {
			var provider = checkbox.getAttribute( 'data-tqh-analytics' ), state = states[ provider ], status = checkbox.closest( '.tqh-analytics' ).querySelector( '[role="status"]' );
			if ( ! state ) { return; }
			state.allowed = checkbox.checked;
			if ( checkbox.checked && ! tqhStart( provider ) ) { checkbox.checked = false; state.allowed = false; status.textContent = tqhD18Analytics.unavailable; return; }
			if ( ! state.allowed && state.loaded ) {
				if ( provider === 'meta_pixel' ) { window.fbq( 'consent', 'revoke' ); }
				else { window[ 'ga-disable-' + settings[ provider ].id ] = true; }
			}
			status.textContent = Object.keys( states ).some( function ( key ) { return states[ key ].allowed; } ) ? tqhD18Analytics.active : tqhD18Analytics.inactive;
		} );
	} );
	window.tqhAnalytics = { event: tqhEvent };
}() );
