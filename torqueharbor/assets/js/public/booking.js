/* global wp: false, jQuery: false, Promise: false */
( function () {
	'use strict';
	function tqhEscape( value ) {
		var element = document.createElement( 'span' );
		element.textContent = String( value === undefined || value === null ? '' : value );
		return element.innerHTML.replace( /"/g, '&quot;' ).replace( /'/g, '&#39;' );
	}
	function tqhMoney( amount, pricing ) {
		var digits = String( amount ).padStart( pricing.exponent + 1, '0' ), split = digits.length - pricing.exponent;
		return pricing.currency + ' ' + ( pricing.exponent ? digits.slice( 0, split ) + '.' + digits.slice( split ) : digits );
	}
	function tqhPopup( root ) {
		var dialog = root.querySelector( 'dialog' ), open = root.querySelector( '[data-tqh-open]' ), close = root.querySelector( '[data-tqh-close]' ), timer = 0, generation = 0, closing = false;
		if ( ! dialog || ! open || ! close ) { return; }
		function tqhReset() {
			generation += 1; window.clearTimeout( timer ); timer = 0; closing = false;
			dialog.classList.remove( 'tqh-public-leaving', 'tqh-public-visible' );
		}
		function tqhFinish( serial ) {
			if ( serial !== generation || ! closing ) { return; }
			timer = 0; closing = false; dialog.classList.remove( 'tqh-public-leaving' );
			if ( dialog.open ) { dialog.close(); }
		}
		function tqhClose() {
			if ( ! dialog.open || closing ) { return; }
			closing = true;
			var serial = ++generation;
			if ( window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches ) { tqhFinish( serial ); return; }
			dialog.classList.add( 'tqh-public-leaving' ); dialog.classList.remove( 'tqh-public-visible' );
			timer = window.setTimeout( function () { tqhFinish( serial ); }, 160 );
		}
		open.addEventListener( 'click', function () { tqhReset(); if ( ! dialog.open ) { dialog.showModal(); dialog.getBoundingClientRect(); } dialog.classList.add( 'tqh-public-visible' ); } );
		close.addEventListener( 'click', tqhClose );
		dialog.addEventListener( 'cancel', function ( event ) { event.preventDefault(); tqhClose(); } );
		dialog.addEventListener( 'close', function () { if ( ! dialog.open ) { tqhReset(); open.focus(); } } );
	}
	function tqhMount( root ) {
		var content, feedback, summary, config, state, intents = {}, proofs = {}, active = false, sessionExpired = false, fieldSequence = 0, slotSequence = 0, mapsHandle = null, mapsSequence = 0, preparedMobile = {}, visits = null;
		if ( root.getAttribute( 'data-tqh-mounted' ) ) { return; }
		try { config = JSON.parse( root.getAttribute( 'data-tqh-config' ) ); } catch ( failure ) { return; }
		root.setAttribute( 'data-tqh-mounted', 'true' );
		content = root.querySelector( '[data-tqh-content]' ); feedback = root.querySelector( '[data-tqh-feedback]' ); summary = root.querySelector( '[data-tqh-summary]' );
		state = { catalog: config.attributes.view === 'catalog', catalogFilters: { search: '', category: 0, location: config.attributes.location_id || 0 }, catalogLimit: 12, step: 0, model: null, service: null, intake: null, quote: null, result: null, selection: {}, values: {}, bookingAnswers: {}, profileAnswers: {}, driverAnswers: {}, csrf: '', slot: null, slots: [], nextCursor: null };
		if ( ! document.querySelector( 'link[data-tqh-public-style]' ) && ! document.getElementById( 'tqh-public-css' ) ) {
			var style = document.createElement( 'link' ); style.rel = 'stylesheet'; style.href = config.css_url; style.setAttribute( 'data-tqh-public-style', 'true' ); document.head.appendChild( style );
		}
		function tqhDestroyMaps() {
			mapsSequence += 1;
			if ( mapsHandle && mapsHandle.destroy ) { mapsHandle.destroy(); }
			mapsHandle = null;
		}
		function tqhMountMaps() {
			var box = content.querySelector( '[data-tqh-booking-maps]' ), serial = ++mapsSequence;
			if ( ! box || ! state.model.maps || ! state.model.maps.enabled || ! window.tqhMaps ) { return; }
			window.tqhMaps.mount( box, state.model.maps ).then( function ( handle ) {
				if ( serial !== mapsSequence || ! box.isConnected ) { if ( handle.destroy ) { handle.destroy(); } return; }
				mapsHandle = handle;
			} );
		}
		function tqhPrepareMobile( action, payload ) {
			var signature = action + ':' + JSON.stringify( payload );
			if ( preparedMobile[ signature ] ) { return Promise.resolve( preparedMobile[ signature ] ); }
			return tqhRequest( 'maps-prepare', { action: action, payload: payload } ).then( function ( result ) { preparedMobile[ signature ] = result.payload; return result.payload; } );
		}
		function tqhAddressField() {
			var html = '<div class="tqh-maps" data-tqh-booking-maps>' + tqhField( 'manual_address', wp.i18n.__( 'Mobile service address', 'torqueharbor' ), 'text', false, ' maxlength="2000" data-tqh-manual-address autocomplete="street-address"' );
			if ( state.model.maps && state.model.maps.enabled ) {
				html += '<button type="button" data-tqh-maps-load>' + tqhEscape( wp.i18n.__( 'Find address with Google Maps', 'torqueharbor' ) ) + '</button><p>' + tqhEscape( wp.i18n.__( 'Address suggestions send your search to Google. Reviewing a configured mobile service also sends the entered address to Google to check the service area and travel charge. You can always type or edit the address manually.', 'torqueharbor' ) ) + ' <a href="' + tqhEscape( state.model.maps.termsUrl ) + '">' + tqhEscape( wp.i18n.__( 'Terms of Use', 'torqueharbor' ) ) + '</a> · <a href="' + tqhEscape( state.model.maps.privacyUrl ) + '">' + tqhEscape( wp.i18n.__( 'Privacy Policy', 'torqueharbor' ) ) + '</a></p>';
			} else {
				html += '<p>' + tqhEscape( wp.i18n.__( 'Enter the mobile service address manually. Map suggestions and automatic route checks are unavailable for this installation.', 'torqueharbor' ) ) + '</p>';
			}
			return html + '<p data-tqh-maps-status role="status" aria-live="polite"></p><div data-tqh-maps-search></div><div class="tqh-maps__canvas" data-tqh-maps-canvas hidden></div></div>';
		}
		function tqhMessage( message ) { feedback.textContent = message || ''; }
		function tqhKey( action, payload ) {
			var signature = action + ':' + JSON.stringify( payload );
			if ( ! intents[ signature ] ) {
				if ( ! window.crypto || ! window.crypto.randomUUID ) { throw new Error( wp.i18n.__( 'A secure browser session is required. Reload this page using HTTPS.', 'torqueharbor' ) ); }
				intents[ signature ] = window.crypto.randomUUID();
			}
			return intents[ signature ];
		}
		function tqhRequest( action, payload, key, multipart ) {
			var headers = { 'X-TQH-Session': '1' }, controller = new window.AbortController(), timer, body;
			if ( state.csrf ) { headers[ 'X-TQH-CSRF' ] = state.csrf; }
			if ( config.rest_nonce ) { headers[ 'X-WP-Nonce' ] = config.rest_nonce; }
			if ( key ) { headers[ multipart ? 'X-TQH-Idempotency-Key' : 'X-TQH-Key' ] = key; }
			if ( multipart ) { body = payload; } else { headers[ 'Content-Type' ] = 'application/json'; body = JSON.stringify( payload ); }
			timer = window.setTimeout( function () { controller.abort(); }, 30000 );
			return window.fetch( config.endpoint + action, { method: 'POST', credentials: 'same-origin', headers: headers, body: body, signal: controller.signal } )
				.then( function ( response ) { return response.json().then( function ( value ) { if ( ! response.ok ) { var error = new Error( value.message || wp.i18n.__( 'This action could not finish. Keep your details and retry.', 'torqueharbor' ) ); error.code = value.code; throw error; } return value; } ); } )
				.catch( function ( error ) { if ( error.name === 'AbortError' ) { throw new Error( wp.i18n.__( 'The response timed out. The result may already be saved. Retry without changing the form to keep the same operation reference.', 'torqueharbor' ) ); } throw error; } )
				.finally( function () { window.clearTimeout( timer ); } );
		}
		function tqhDownload( id, label ) {
			var headers = { 'Content-Type': 'application/json', 'X-TQH-Session': '1', 'X-TQH-CSRF': state.csrf };
			if ( config.rest_nonce ) { headers[ 'X-WP-Nonce' ] = config.rest_nonce; }
			return window.fetch( config.endpoint + 'private-file-download', { method: 'POST', credentials: 'same-origin', headers: headers, body: JSON.stringify( { id: id } ), signal: window.AbortSignal.timeout( 30000 ) } ).then( function ( response ) {
				if ( ! response.ok ) { return response.json().then( function ( error ) { throw new Error( error.message || wp.i18n.__( 'The private file is unavailable.', 'torqueharbor' ) ); } ); }
				return response.blob().then( function ( blob ) {
					var url = window.URL.createObjectURL( blob ), link = document.createElement( 'a' );
					link.href = url; link.download = label; document.body.appendChild( link ); link.click(); link.remove();
					window.setTimeout( function () { window.URL.revokeObjectURL( url ); }, 10000 );
				} );
			} );
		}
		function tqhMutate( action, payload ) {
			var key = tqhKey( action, payload ), token = root.querySelector( '[name="tqh_antispam_token"]' );
			if ( action === 'quote' || action === 'rental-quote' ) { return tqhRequest( action, payload, key ).then( function ( result ) { delete intents[ action + ':' + JSON.stringify( payload ) ]; return result; } ); }
			if ( action !== 'intake' && action !== 'booking' && action !== 'rental' && action !== 'visits-mutate' ) { return tqhRequest( action, payload, key ).then( function ( result ) { if ( action === 'verification-issue' || ( action === 'visits-verification' && payload.action === 'issue' ) ) { delete intents[ action + ':' + JSON.stringify( payload ) ]; } return result; } ); }
			var prepared = proofs[ key ] && proofs[ key ].expires_at > Math.floor( Date.now() / 1000 ) ? Promise.resolve( proofs[ key ] ) : tqhRequest( 'challenge', { action: action, payload: payload, key: key, token: token ? token.value : '' } );
			return prepared.then( function ( proof ) { proofs[ key ] = proof; return tqhRequest( action, Object.assign( {}, payload, { challenge_proof: proof.proof } ), key ); } )
				.finally( function () { if ( window.tqhAntiSpam ) { window.tqhAntiSpam.reset( root ); } } );
		}
		function tqhExpiredSession( message ) {
			var button = document.createElement( 'button' );
			tqhMessage( message || wp.i18n.__( 'Your booking session expired. Refresh your session to keep the details on this page, then continue.', 'torqueharbor' ) );
			button.type = 'button'; button.setAttribute( 'data-tqh-refresh-session', 'true' );
			button.textContent = wp.i18n.__( 'Refresh booking session', 'torqueharbor' );
			feedback.appendChild( document.createTextNode( ' ' ) ); feedback.appendChild( button );
		}
		function tqhRefreshSession() {
			var changed = false, previousService = state.service;
			function tqhPermitChoice( name, items ) {
				var selected = Number( state.values[ name ] || 0 );
				if ( selected && ! items.some( function ( item ) { return item.id === selected; } ) ) { state.values[ name ] = '0'; changed = true; }
			}
			tqhKeep();
			return window.tqhPublicSession.tqh_refresh( config.endpoint + 'session', function () { return tqhRequest( 'session', {} ); } ).then( function ( session ) {
				state.csrf = session.csrf; if ( session.rest_nonce ) { config.rest_nonce = session.rest_nonce; }
				return tqhRequest( 'model', { attributes: config.attributes } );
			} ).then( function ( model ) {
				state.model = model;
				state.service = model.services.find( function ( service ) { return service.id === Number( state.values.service_id || config.attributes.service_id ); } ) || null;
				tqhPermitChoice( 'customer_id', model.customers );
				if ( ! state.service ) { state.values.service_id = '0'; changed = true; }
				if ( state.service ) {
					if ( previousService && previousService.revision !== state.service.revision ) { changed = true; }
					var locations = model.locations.filter( function ( item ) { return ( ! config.attributes.location_id || config.attributes.location_id === item.id ) && ( ! state.service.data.location_restricted || state.service.data.location_ids.indexOf( item.id ) !== -1 ); } );
					var categories = model.vehicle_categories.filter( function ( item ) { return ( ! config.attributes.vehicle_category_id || config.attributes.vehicle_category_id === item.id ) && ( ! state.service.data.vehicle_category_ids.length || state.service.data.vehicle_category_ids.indexOf( item.id ) !== -1 ); } );
					tqhPermitChoice( 'location_id', locations ); tqhPermitChoice( 'category_id', categories );
					if ( state.service.data.mode === 'rental' ) {
						tqhPermitChoice( 'vehicle_id', model.rental_vehicles.filter( function ( item ) { return ( ! config.attributes.rental_vehicle_id || config.attributes.rental_vehicle_id === item.id ) && categories.some( function ( category ) { return category.id === item.category_id; } ) && item.service_ids.indexOf( state.service.id ) !== -1 && ( ! Number( state.values.location_id || config.attributes.location_id ) || item.location_id === Number( state.values.location_id || config.attributes.location_id ) ); } ) );
					} else {
						tqhPermitChoice( 'staff_id', model.staff.filter( function ( item ) { return ( ! config.attributes.staff_id || config.attributes.staff_id === item.id ) && ( ! item.service_ids.length || item.service_ids.indexOf( state.service.id ) !== -1 ) && ( ! item.location_id || item.location_id === Number( state.values.location_id ) ); } ) );
						tqhPermitChoice( 'vehicle_id', model.vehicles.filter( function ( item ) { return item.customer_id === Number( state.values.customer_id || 0 ) && categories.some( function ( category ) { return category.id === item.category_id; } ); } ) );
					}
					if ( state.values.fulfillment && state.service.data.fulfillment.indexOf( state.values.fulfillment ) === -1 ) { delete state.values.fulfillment; changed = true; }
				}
				state.intake = null; state.quote = null; state.selection = {}; state.slot = null; state.slots = []; state.nextCursor = null;
				proofs = {}; preparedMobile = {}; state.values.verification_code = ''; state.values.agreement_accepted = false; ++slotSequence; ++fieldSequence;
				state.step = 0; state.catalog = false; sessionExpired = false;
				return tqhRender();
			} ).then( function () { tqhMessage( changed ? wp.i18n.__( 'Your booking session is refreshed. Available choices have changed. Your entered details are kept; review the current choices before continuing.', 'torqueharbor' ) : wp.i18n.__( 'Your booking session is refreshed. Review your details and continue.', 'torqueharbor' ) ); } );
		}
		function tqhRun( work ) {
			if ( active ) { return; }
			if ( sessionExpired && work !== tqhRefreshSession ) { tqhExpiredSession(); return; }
			active = true; tqhMessage( '' ); content.setAttribute( 'aria-busy', 'true' );
			content.querySelectorAll( 'button' ).forEach( function ( button ) { button.disabled = true; } );
			return Promise.resolve().then( work ).catch( function ( error ) { if ( error.code === 'tqh_session_expired' ) { sessionExpired = true; } if ( sessionExpired ) { tqhExpiredSession( error.code === 'tqh_session_expired' ? '' : error.message ); } else { tqhMessage( error.message ); } } ).finally( function () {
				active = false; content.setAttribute( 'aria-busy', 'false' );
				content.querySelectorAll( 'button' ).forEach( function ( button ) { button.disabled = false; } );
			} );
		}
		function tqhField( name, label, type, required, extra ) {
			var id = root.querySelector( 'h2' ).id + '-' + name, value = state.values[ name ] || '';
			return '<div class="tqh-public-field"><label for="' + tqhEscape( id ) + '">' + tqhEscape( label ) + ( required ? ' *' : '' ) + '</label><input id="' + tqhEscape( id ) + '" name="' + tqhEscape( name ) + '" type="' + type + '" value="' + tqhEscape( value ) + '"' + ( required ? ' required' : '' ) + ( extra || '' ) + '></div>';
		}
		function tqhSelect( name, label, items, selected, optional ) {
			var id = root.querySelector( 'h2' ).id + '-' + name, html = '<div class="tqh-public-field"' + ( items.length === 1 && ! optional ? ' hidden' : '' ) + '><label for="' + tqhEscape( id ) + '">' + tqhEscape( label ) + '</label><select id="' + tqhEscape( id ) + '" name="' + name + '"' + ( optional ? '' : ' required' ) + '>';
			if ( optional || items.length !== 1 ) { html += '<option value="0">' + tqhEscape( optional || wp.i18n.__( 'Choose an option', 'torqueharbor' ) ) + '</option>'; }
			items.forEach( function ( item ) { html += '<option value="' + item.id + '"' + ( String( selected ) === String( item.id ) || ( items.length === 1 && ! optional ) ? ' selected' : '' ) + '>' + tqhEscape( item.label ) + '</option>'; } );
			return html + '</select></div>';
		}
		function tqhKeep() {
			content.querySelectorAll( 'input[name],select[name],textarea[name]' ).forEach( function ( input ) { if ( input.type !== 'file' && input.name.indexOf( '[' ) === -1 ) { state.values[ input.name ] = input.type === 'checkbox' ? input.checked : input.value; } } );
			content.querySelectorAll( '[data-tqh-scope]' ).forEach( function ( box ) { var form = box.querySelector( '.tqh-field-form' ); if ( form && window.tqhFieldValues ) { state[ box.getAttribute( 'data-tqh-scope' ) + 'Answers' ] = window.tqhFieldValues( form ); } } );
		}
		function tqhActions( back, next ) { return '<div class="tqh-public-actions">' + ( back ? '<button type="button" data-tqh-back>' + tqhEscape( wp.i18n.__( 'Back', 'torqueharbor' ) ) + '</button>' : '<span></span>' ) + ( next ? '<button class="tqh-public-primary" type="submit">' + tqhEscape( next ) + '</button>' : '' ) + '</div>'; }
		function tqhSummary() {
			var html = '<h3>' + tqhEscape( wp.i18n.__( 'Your selection', 'torqueharbor' ) ) + '</h3>', location;
			if ( state.service ) { html += '<p><strong>' + tqhEscape( state.service.label ) + '</strong></p>'; }
			if ( state.model ) { location = state.model.locations.find( function ( item ) { return item.id === state.selection.location_id; } ); if ( location ) { html += '<p>' + tqhEscape( location.label ) + '<br>' + tqhEscape( location.timezone ) + '</p>'; } }
			if ( state.slot ) { html += '<p>' + tqhEscape( state.slot.display_start ) + '<br>' + tqhEscape( state.slot.display_end ) + '</p>'; }
			if ( state.quote ) { html += '<p><strong>' + tqhEscape( tqhMoney( state.quote.pricing.known_charges.gross_minor, state.quote.pricing ) ) + '</strong></p>'; }
			if ( ! state.service ) { html += '<p>' + tqhEscape( wp.i18n.__( 'Choose a service to see its current options.', 'torqueharbor' ) ) + '</p>'; }
			summary.innerHTML = html; if ( visits ) { visits.update(); }
		}
		function tqhCatalog() {
			var filters = state.catalogFilters, html = '<h3 tabindex="-1">' + tqhEscape( wp.i18n.__( 'Find your service', 'torqueharbor' ) ) + '</h3>', matches;
			if ( config.attributes.show_filters ) {
				html += '<form data-tqh-form="catalog"><div class="tqh-public-grid">' + tqhField( 'catalog_search', wp.i18n.__( 'Search services', 'torqueharbor' ), 'search', false, ' maxlength="200"' );
				html += tqhSelect( 'catalog_category', wp.i18n.__( 'Service category', 'torqueharbor' ), state.model.categories, filters.category, wp.i18n.__( 'All categories', 'torqueharbor' ) );
				html += tqhSelect( 'catalog_location', wp.i18n.__( 'Location', 'torqueharbor' ), state.model.locations.filter( function ( item ) { return ! config.attributes.location_id || config.attributes.location_id === item.id; } ), filters.location, wp.i18n.__( 'All locations', 'torqueharbor' ) );
				html += '</div><button type="submit">' + tqhEscape( wp.i18n.__( 'Apply filters', 'torqueharbor' ) ) + '</button></form>';
			}
			matches = state.model.services.filter( function ( service ) {
				return ( ! filters.search || ( service.label + ' ' + service.data.description ).toLocaleLowerCase().indexOf( filters.search ) !== -1 ) &&
					( ! filters.category || service.category_id === filters.category ) &&
					( ! filters.location || ! service.data.location_restricted || service.data.location_ids.indexOf( filters.location ) !== -1 );
			} );
			html += '<p role="status">' + tqhEscape( String( matches.length ) + ' ' + wp.i18n.__( 'matching services', 'torqueharbor' ) ) + '</p><div class="tqh-public-catalog">';
			matches.slice( 0, state.catalogLimit ).forEach( function ( service ) {
				var category = state.model.categories.find( function ( item ) { return item.id === service.category_id; } ), pricing = { currency: service.data.currency, exponent: service.currency_exponent };
				html += '<article class="tqh-public-card"><h4>' + tqhEscape( service.label ) + '</h4>';
				if ( category ) { html += '<p class="tqh-public-help">' + tqhEscape( category.label ) + '</p>'; }
				html += '<p>' + tqhEscape( service.data.description ) + '</p>';
				if ( service.data.mode !== 'rental' && pricing.exponent !== null ) {
					html += '<p><strong>' + tqhEscape( ( service.data.mode === 'request' ? wp.i18n.__( 'Assessment base price', 'torqueharbor' ) : wp.i18n.__( 'Base price', 'torqueharbor' ) ) ) + ': ' + tqhEscape( tqhMoney( service.data.mode === 'request' ? service.data.assessment_minor : service.data.base_minor, pricing ) ) + '</strong><br><span class="tqh-public-help">' + tqhEscape( wp.i18n.__( 'Your quote confirms the current total.', 'torqueharbor' ) ) + '</span></p>';
				}
				if ( service.data.duration_seconds && service.data.mode !== 'rental' ) { html += '<p>' + tqhEscape( String( service.data.duration_seconds / 60 ) + ' ' + wp.i18n.__( 'minutes', 'torqueharbor' ) ) + '</p>'; }
				if ( service.tags.length ) { html += '<ul class="tqh-public-tags">' + service.tags.map( function ( tag ) { return '<li>' + tqhEscape( tag.label ) + '</li>'; } ).join( '' ) + '</ul>'; }
				html += '<button type="button" class="tqh-public-primary" data-tqh-service="' + service.id + '">' + tqhEscape( wp.i18n.__( 'Choose service', 'torqueharbor' ) ) + '<span class="tqh-public-screen-reader">: ' + tqhEscape( service.label ) + '</span></button></article>';
			} );
			html += '</div>';
			if ( ! matches.length ) { html += '<p>' + tqhEscape( wp.i18n.__( 'No services match these filters. Try a different search or location.', 'torqueharbor' ) ) + '</p>'; }
			if ( matches.length > state.catalogLimit ) { html += '<button type="button" data-tqh-catalog-more>' + tqhEscape( wp.i18n.__( 'Show more services', 'torqueharbor' ) ) + '</button>'; }
			content.innerHTML = html;
		}
		function tqhServiceForm() {
			var service = state.service, model = state.model, attributes = config.attributes, html, locations, categories, staff, vehicles, chosenCustomer = Number( state.values.customer_id || ( state.intake && state.intake.customer_id ) || 0 );
			html = ( config.attributes.view === 'catalog' ? '<button type="button" data-tqh-catalog-back>' + tqhEscape( wp.i18n.__( 'Back to services', 'torqueharbor' ) ) + '</button>' : '' ) + '<form data-tqh-form="selection"><h3>' + tqhEscape( wp.i18n.__( 'Service & vehicle', 'torqueharbor' ) ) + '</h3>';
			html += tqhSelect( 'service_id', wp.i18n.__( 'Service', 'torqueharbor' ), model.services, service ? service.id : attributes.service_id, false );
			if ( service ) {
				html += '<p>' + tqhEscape( service.data.description ) + '</p>';
				locations = model.locations.filter( function ( item ) { return ( ! attributes.location_id || attributes.location_id === item.id ) && ( ! service.data.location_restricted || service.data.location_ids.indexOf( item.id ) !== -1 ); } );
				categories = model.vehicle_categories.filter( function ( item ) { return ( ! attributes.vehicle_category_id || attributes.vehicle_category_id === item.id ) && ( ! service.data.vehicle_category_ids.length || service.data.vehicle_category_ids.indexOf( item.id ) !== -1 ); } );
				staff = model.staff.filter( function ( item ) { return ( ! attributes.staff_id || attributes.staff_id === item.id ) && ( ! item.service_ids.length || item.service_ids.indexOf( service.id ) !== -1 ) && ( ! item.location_id || ! Number( state.values.location_id ) || item.location_id === Number( state.values.location_id ) ); } );
				html += tqhSelect( 'location_id', wp.i18n.__( 'Location', 'torqueharbor' ), locations, state.values.location_id || attributes.location_id, false );
				if ( service.data.mode !== 'rental' ) { html += tqhSelect( 'staff_id', wp.i18n.__( 'Staff member', 'torqueharbor' ), staff, state.values.staff_id || attributes.staff_id, attributes.staff_id ? false : wp.i18n.__( 'Assign an available staff member', 'torqueharbor' ) ); }
				if ( model.customers.length ) { html += tqhSelect( 'customer_id', wp.i18n.__( 'Customer profile', 'torqueharbor' ), model.customers, chosenCustomer, wp.i18n.__( 'Enter a new profile', 'torqueharbor' ) ); }
				if ( ! chosenCustomer ) {
					html += '<div class="tqh-public-grid">' + tqhField( 'name', wp.i18n.__( 'Full name', 'torqueharbor' ), 'text', true, ' maxlength="200" autocomplete="name"' ) + tqhField( 'email', wp.i18n.__( 'Email', 'torqueharbor' ), 'email', true, ' maxlength="254" autocomplete="email"' ) + tqhField( 'phone', wp.i18n.__( 'Phone', 'torqueharbor' ), 'tel', false, ' maxlength="64" autocomplete="tel"' ) + '</div>';
				}
				if ( service.data.mode === 'rental' ) {
					vehicles = model.rental_vehicles.filter( function ( item ) { return ( ! attributes.rental_vehicle_id || item.id === attributes.rental_vehicle_id ) && ( ! service.data.vehicle_category_ids.length || service.data.vehicle_category_ids.indexOf( item.category_id ) !== -1 ) && item.service_ids.indexOf( service.id ) !== -1 && ( ! Number( state.values.location_id || attributes.location_id ) || item.location_id === Number( state.values.location_id || attributes.location_id ) ); } );
					html += tqhSelect( 'vehicle_id', wp.i18n.__( 'Rental vehicle', 'torqueharbor' ), vehicles, state.values.vehicle_id || attributes.rental_vehicle_id, false );
				} else {
					vehicles = model.vehicles.filter( function ( item ) { return item.customer_id === chosenCustomer && categories.some( function ( category ) { return category.id === item.category_id; } ); } );
					if ( vehicles.length ) { html += tqhSelect( 'vehicle_id', wp.i18n.__( 'Vehicle', 'torqueharbor' ), vehicles, state.values.vehicle_id || ( state.intake && state.intake.vehicle_id ), wp.i18n.__( 'Add another vehicle', 'torqueharbor' ) ); }
					if ( ! vehicles.some( function ( item ) { return item.id === Number( state.values.vehicle_id || ( state.intake && state.intake.vehicle_id ) || 0 ); } ) ) {
						html += tqhSelect( 'category_id', wp.i18n.__( 'Vehicle category', 'torqueharbor' ), categories, state.values.category_id || attributes.vehicle_category_id, false );
						html += '<div class="tqh-public-grid">' + tqhField( 'plate', wp.i18n.__( 'Registration plate', 'torqueharbor' ), 'text', false, ' maxlength="64"' ) + tqhField( 'vin', wp.i18n.__( 'VIN', 'torqueharbor' ), 'text', false, ' maxlength="64"' ) + tqhField( 'make', wp.i18n.__( 'Make', 'torqueharbor' ), 'text', false, ' maxlength="100"' ) + tqhField( 'model', wp.i18n.__( 'Model', 'torqueharbor' ), 'text', false, ' maxlength="100"' ) + '</div><p class="tqh-public-help">' + tqhEscape( wp.i18n.__( 'Enter a registration plate or VIN to identify this individual vehicle.', 'torqueharbor' ) ) + '</p>';
					}
				}
				if ( service.data.fulfillment.length > 1 || service.data.fulfillment[0] === 'mobile' ) { html += tqhSelect( 'fulfillment', wp.i18n.__( 'Service delivery', 'torqueharbor' ), service.data.fulfillment.map( function ( item ) { return { id: item, label: item === 'shop' ? wp.i18n.__( 'At the shop', 'torqueharbor' ) : wp.i18n.__( 'Mobile service', 'torqueharbor' ) }; } ), state.values.fulfillment || service.data.fulfillment[0], false ); html += tqhAddressField(); }
				if ( service.data.mode === 'session' ) { html += tqhField( 'participant_count', wp.i18n.__( 'Participants', 'torqueharbor' ), 'number', true, ' min="1" max="100000" step="1"' ); }
				if ( service.data.duration_choices_seconds.length ) { html += tqhSelect( 'duration_seconds', wp.i18n.__( 'Service duration', 'torqueharbor' ), service.data.duration_choices_seconds.map( function ( duration ) { return { id: duration, label: String( duration / 60 ) + ' ' + wp.i18n.__( 'minutes', 'torqueharbor' ) }; } ), state.values.duration_seconds, false ); }
				service.extras.forEach( function ( extra ) { html += tqhField( 'extra_' + extra.id, extra.label, 'number', false, ' min="' + extra.rule.minimum + '" max="' + extra.rule.maximum + '" step="1"' ); } );
				if ( attributes.show_faq ) { ( service.data.faq || [] ).forEach( function ( item ) { html += '<details><summary>' + tqhEscape( item.question ) + '</summary><p>' + tqhEscape( item.answer ) + '</p></details>'; } ); }
			}
			content.innerHTML = html + tqhActions( false, service ? wp.i18n.__( 'Continue', 'torqueharbor' ) : '' ) + '</form>'; tqhMountMaps();
		}
		function tqhSelection() {
			var values = state.values, service = state.service;
			state.selection = Object.assign( {}, state.selection, {
				service_id: service.id, location_id: Number( values.location_id ), customer_id: state.intake.customer_id, vehicle_id: state.intake.vehicle_id, vehicle_category_id: state.intake.vehicle_category_id,
				maps_proof: '', coupon_code: values.coupon_code || '', staff_id: Number( values.staff_id || config.attributes.staff_id || 0 ), fulfillment: values.fulfillment || service.data.fulfillment[0], manual_address: values.manual_address || '',
				duration_seconds: Number( values.duration_seconds || service.data.duration_seconds ), participant_count: Number( values.participant_count || 1 ),
				extras: service.extras.map( function ( extra ) { return { extra_id: extra.id, quantity: Number( values[ 'extra_' + extra.id ] || Math.max( extra.rule.minimum, extra.rule.included_quantity, extra.rule.required ? 1 : 0 ) ) }; } ),
				agreement_accepted: !! values.agreement_accepted, agreement_revision: values.agreement_accepted ? service.revision : 0
			} );
			if ( service.data.mode === 'rental' ) { state.selection.driver_age = Number( values.driver_age || 0 ); state.selection.insurance = service.data.rental.insurance_required || !! values.insurance; state.selection.return_location_id = Number( values.return_location_id || values.location_id ); }
			if ( service.data.mode === 'request' ) { state.selection.start_at = ''; state.selection.end_at = ''; state.selection.duration_seconds = 0; }
			return state.selection;
		}
		function tqhTimeForm() {
			var html = '<form data-tqh-form="time"><h3>' + tqhEscape( wp.i18n.__( 'Date & time', 'torqueharbor' ) ) + '</h3>';
			if ( state.service.data.mode === 'request' ) { html += '<p>' + tqhEscape( wp.i18n.__( 'This is a diagnostic request. The business will review the symptoms and arrange the next step. No appointment time is reserved.', 'torqueharbor' ) ) + '</p>'; }
			else if ( state.service.data.mode === 'rental' ) {
				var location = state.model.locations.find( function ( item ) { return item.id === state.selection.location_id; } ), returns = state.model.locations.filter( function ( item ) { return item.id === location.id || ( state.service.data.rental.one_way_allowed && ( ! location.return_location_ids.length || location.return_location_ids.indexOf( item.id ) !== -1 ) && ( ! state.service.data.location_restricted || state.service.data.location_ids.indexOf( item.id ) !== -1 ) ); } );
				html += '<p>' + tqhEscape( wp.i18n.__( 'Pickup times use the pickup location time zone. Return times use the return location time zone.', 'torqueharbor' ) ) + '</p><p>' + tqhEscape( location.label + ': ' + location.timezone ) + '</p>';
				html += tqhField( 'pickup_local', wp.i18n.__( 'Pickup date and time', 'torqueharbor' ), 'datetime-local', true, ' step="60"' ) + tqhSelect( 'return_location_id', wp.i18n.__( 'Return location', 'torqueharbor' ), returns.map( function ( item ) { return { id: item.id, label: item.label + ' (' + item.timezone + ')' }; } ), state.values.return_location_id || location.id, false ) + tqhField( 'return_local', wp.i18n.__( 'Return date and time', 'torqueharbor' ), 'datetime-local', true, ' step="60"' );
				html += tqhField( 'driver_age', wp.i18n.__( 'Driver age at pickup', 'torqueharbor' ), 'number', true, ' min="' + state.service.data.rental.minimum_driver_age + '" max="' + ( state.service.data.rental.maximum_driver_age || 120 ) + '" step="1"' );
				html += state.service.data.rental.insurance_required ? '<p>' + tqhEscape( wp.i18n.__( 'Required insurance is included in your quote.', 'torqueharbor' ) ) + '</p>' : '<label><input type="checkbox" name="insurance"' + ( state.values.insurance ? ' checked' : '' ) + '>' + tqhEscape( wp.i18n.__( 'Include optional insurance', 'torqueharbor' ) ) + '</label>';
				var occurrences = [ { id: 'earlier', label: wp.i18n.__( 'First occurrence', 'torqueharbor' ) }, { id: 'later', label: wp.i18n.__( 'Second occurrence', 'torqueharbor' ) } ];
				html += '<details><summary>' + tqhEscape( wp.i18n.__( 'Repeated daylight saving time', 'torqueharbor' ) ) + '</summary><p>' + tqhEscape( wp.i18n.__( 'When clocks move back, a local time can occur twice. Choose the occurrence for each location. This choice has no effect at other times.', 'torqueharbor' ) ) + '</p>' + tqhSelect( 'pickup_occurrence', wp.i18n.__( 'Pickup occurrence', 'torqueharbor' ), occurrences, state.values.pickup_occurrence || 'earlier', false ) + tqhSelect( 'return_occurrence', wp.i18n.__( 'Return occurrence', 'torqueharbor' ), occurrences, state.values.return_occurrence || 'earlier', false ) + '</details>';
			}
			else { html += tqhField( 'date', wp.i18n.__( 'Appointment date', 'torqueharbor' ), 'date', true, '' ) + '<button type="button" data-tqh-find-slots>' + tqhEscape( wp.i18n.__( 'Find available times', 'torqueharbor' ) ) + '</button><div class="tqh-public-slots" data-tqh-slots></div><button type="button" data-tqh-more-slots hidden>' + tqhEscape( wp.i18n.__( 'More times', 'torqueharbor' ) ) + '</button>'; }
			content.innerHTML = html + tqhActions( true, wp.i18n.__( 'Continue', 'torqueharbor' ) ) + '</form>';
			tqhDrawSlots();
		}
		function tqhDrawSlots() {
			var box = content.querySelector( '[data-tqh-slots]' ), more = content.querySelector( '[data-tqh-more-slots]' );
			if ( ! box ) { return; }
			box.innerHTML = state.slots.map( function ( slot, index ) { return '<button type="button" data-tqh-slot="' + index + '" aria-pressed="' + ( state.slot && state.slot.start_at === slot.start_at && state.slot.staff_id === slot.staff_id ? 'true' : 'false' ) + '">' + tqhEscape( slot.display_time_start ) + '<br>' + tqhEscape( slot.pricing ? tqhMoney( slot.pricing.known_charges.gross_minor, slot.pricing ) : wp.i18n.__( 'Travel calculated at review', 'torqueharbor' ) ) + '</button>'; } ).join( '' );
			more.hidden = ! state.nextCursor;
		}
		function tqhFindSlots( more ) {
			var date = content.querySelector( '[name="date"]' ), serial = ++slotSequence;
			if ( ! date || ! date.reportValidity() ) { return Promise.resolve(); }
			tqhKeep(); if ( ! more ) { state.slots = []; state.slot = null; state.nextCursor = null; }
			return tqhRequest( 'slots', { selection: tqhSelection(), date: date.value, cursor: more ? state.nextCursor || '' : '' } ).then( function ( result ) {
				if ( serial !== slotSequence || state.step !== 1 ) { return; }
				state.slots = state.slots.concat( result.slots ); state.nextCursor = result.next_cursor; tqhDrawSlots();
				tqhMessage( result.slots.length ? '' : wp.i18n.__( 'No available times in this page. Try another date or continue checking more times.', 'torqueharbor' ) );
			} );
		}
		function tqhContext() { return { customer_id: state.intake.customer_id, vehicle_id: state.intake.vehicle_id, service_id: state.service.id }; }
		function tqhRestoreFields( box, answers ) {
			var form = box.querySelector( '.tqh-field-form' );
			if ( ! form ) { return; }
			Object.keys( answers ).forEach( function ( key ) {
				var row = Array.from( form.querySelectorAll( '[data-tqh-field]' ) ).find( function ( item ) { return item.getAttribute( 'data-tqh-field' ) === key; } );
				if ( ! row ) { return; }
				row.querySelectorAll( 'input,select,textarea' ).forEach( function ( input ) { if ( input.type === 'checkbox' || input.type === 'radio' ) { input.checked = Array.isArray( answers[ key ] ) ? answers[ key ].indexOf( input.value ) !== -1 : answers[ key ] === input.value; } else if ( input.type !== 'file' ) { input.value = answers[ key ] === null ? '' : String( answers[ key ] ); } } );
				jQuery( row ).data( 'tqh-dirty', true );
			} );
			if ( window.tqhFieldMount ) { window.tqhFieldMount( box ); }
		}
		function tqhDetailsForm() {
			var serial = ++fieldSequence, html = '<form data-tqh-form="details"><h3>' + tqhEscape( wp.i18n.__( 'Your details', 'torqueharbor' ) ) + '</h3><div data-tqh-scope="profile"></div><div data-tqh-scope="booking"></div>' + ( state.service.data.mode === 'rental' ? '<div data-tqh-scope="driver"></div>' : '' );
			if ( state.service.data.mode !== 'rental' ) { html += '<div class="tqh-public-field"><label for="' + tqhEscape( root.querySelector( 'h2' ).id + '-symptoms' ) + '">' + tqhEscape( wp.i18n.__( 'Symptoms or service notes', 'torqueharbor' ) ) + '</label><textarea id="' + tqhEscape( root.querySelector( 'h2' ).id + '-symptoms' ) + '" name="symptoms" rows="4" maxlength="2000">' + tqhEscape( state.values.symptoms || '' ) + '</textarea></div>'; }
			html += tqhField( 'coupon_code', wp.i18n.__( 'Coupon code', 'torqueharbor' ), 'text', false, ' maxlength="64" pattern="[A-Za-z0-9][A-Za-z0-9_-]{0,63}" autocomplete="off"' );
			if ( state.service.data.agreement ) { html += '<div class="tqh-public-terms" tabindex="0">' + tqhEscape( state.service.data.agreement ) + '</div><label><input type="checkbox" name="agreement_accepted"' + ( state.values.agreement_accepted ? ' checked' : '' ) + ( state.service.data.agreement_required ? ' required' : '' ) + '>' + tqhEscape( wp.i18n.__( 'I have reviewed and accept these service terms.', 'torqueharbor' ) ) + '</label>'; }
			content.innerHTML = html + tqhActions( true, wp.i18n.__( 'Review booking', 'torqueharbor' ) ) + '</form>';
			return Promise.all( ( state.service.data.mode === 'rental' ? [ 'profile', 'booking', 'driver' ] : [ 'profile', 'booking' ] ).map( function ( scope ) { return tqhRequest( 'fields', Object.assign( { scope: scope }, tqhContext() ) ).then( function ( result ) { if ( serial !== fieldSequence || state.step !== 2 ) { return; } var box = content.querySelector( '[data-tqh-scope="' + scope + '"]' ); box.innerHTML = result.html; state.intake.customer_revision = result.customer_revision; if ( window.tqhFieldMount ) { window.tqhFieldMount( box ); } tqhRestoreFields( box, state[ scope + 'Answers' ] ); } ); } ) );
		}
		function tqhVerificationForm() {
			content.innerHTML = '<form data-tqh-form="verification"><h3>' + tqhEscape( wp.i18n.__( 'Verify your email', 'torqueharbor' ) ) + '</h3><p>' + tqhEscape( wp.i18n.__( 'Confirm your current contact details before booking. The code expires after ten minutes.', 'torqueharbor' ) ) + '</p><button type="button" data-tqh-send-code>' + tqhEscape( wp.i18n.__( 'Send verification code', 'torqueharbor' ) ) + '</button>' + tqhField( 'verification_code', wp.i18n.__( 'Six-digit code', 'torqueharbor' ), 'text', true, ' pattern="[0-9]{6}" maxlength="6" inputmode="numeric" autocomplete="one-time-code"' ) + tqhActions( true, wp.i18n.__( 'Verify and review', 'torqueharbor' ) ) + '</form>';
		}
		function tqhPricing( quote ) {
			var pricing = quote.pricing, totals = pricing.known_charges, html = '<dl>';
			totals.lines.forEach( function ( line ) { html += '<div><dt>' + tqhEscape( line.label ) + '</dt><dd>' + tqhEscape( tqhMoney( line.gross_minor, pricing ) ) + '</dd></div>'; } );
			html += '<div><dt>' + tqhEscape( wp.i18n.__( 'Discount', 'torqueharbor' ) ) + '</dt><dd>' + tqhEscape( tqhMoney( totals.discount_minor, pricing ) ) + '</dd></div><div><dt>' + tqhEscape( wp.i18n.__( 'Tax', 'torqueharbor' ) ) + '</dt><dd>' + tqhEscape( tqhMoney( totals.tax_minor, pricing ) ) + '</dd></div><div class="tqh-public-total"><dt>' + tqhEscape( wp.i18n.__( 'Total', 'torqueharbor' ) ) + '</dt><dd>' + tqhEscape( tqhMoney( totals.gross_minor, pricing ) ) + '</dd></div>';
			if ( quote.checkout ) { html += '<div><dt>' + tqhEscape( wp.i18n.__( 'Required prepayment', 'torqueharbor' ) ) + '</dt><dd>' + tqhEscape( tqhMoney( quote.checkout.prepayment_minor, pricing ) ) + '</dd></div>'; }
			if ( pricing.security_minor ) { html += '<div><dt>' + tqhEscape( wp.i18n.__( 'Separate refundable security', 'torqueharbor' ) ) + '</dt><dd>' + tqhEscape( tqhMoney( pricing.security_minor, pricing ) ) + '</dd></div>'; }
			return html + '</dl>';
		}
		function tqhTipMinor() {
			var value = String( state.values.tip_amount || '' ).trim(), exponent = state.quote.pricing.exponent, parts, amount;
			if ( ! state.quote.checkout || ! state.quote.checkout.allow_tips || value === '' ) { return 0; }
			if ( ! new RegExp( '^\\d+' + ( exponent ? '(?:\\.\\d{1,' + exponent + '})?' : '' ) + '$' ).test( value ) ) { throw new Error( wp.i18n.__( 'Enter a nonnegative tip using the displayed currency precision.', 'torqueharbor' ) ); }
			parts = value.split( '.' ); amount = Number( parts[0] + String( parts[1] || '' ).padEnd( exponent, '0' ) );
			if ( ! Number.isSafeInteger( amount ) || amount < 0 ) { throw new Error( wp.i18n.__( 'Enter a valid tip amount.', 'torqueharbor' ) ); }
			return amount;
		}
		function tqhBookingPayload() {
			var payload = { quote_id: state.quote.id, quote_revision: state.quote.revision, booking_answers: state.bookingAnswers, tip_minor: tqhTipMinor() };
			if ( state.service.data.mode === 'rental' ) { payload.driver_answers = state.driverAnswers; } else { payload.symptoms = state.values.symptoms || ''; }
			return payload;
		}
		function tqhTipForm( quote ) {
			if ( ! quote.checkout || ! quote.checkout.allow_tips ) { return ''; }
			return '<fieldset class="tqh-public-tip"><legend>' + tqhEscape( wp.i18n.__( 'Optional tip', 'torqueharbor' ) ) + '</legend>' + tqhField( 'tip_amount', wp.i18n.__( 'Tip amount', 'torqueharbor' ) + ' (' + quote.pricing.currency + ')', 'text', false, ' inputmode="decimal" maxlength="20"' ) + '<p>' + tqhEscape( wp.i18n.__( 'Leave blank for no tip. The tip is separate from service charges, taxes and refundable security.', 'torqueharbor' ) ) + '</p><p data-tqh-tip-total></p></fieldset>';
		}
		function tqhEditVisit( item ) {
			var selection = item.selection;
			state.service = state.model.services.find( function ( service ) { return service.id === selection.service_id; } );
			if ( ! state.service ) { throw new Error( wp.i18n.__( 'This service is no longer available. Remove the visit or contact the business.', 'torqueharbor' ) ); }
			state.values = Object.assign( {}, selection, { service_id: selection.service_id, category_id: selection.vehicle_category_id, symptoms: item.booking.symptoms || '', tip_amount: '' } );
			if ( item.booking.tip_minor ) { var pricing = item.pricing; state.values.tip_amount = tqhMoney( item.booking.tip_minor, pricing ).slice( pricing.currency.length + 1 ); }
			( selection.extras || [] ).forEach( function ( extra ) { state.values[ 'extra_' + extra.extra_id ] = extra.quantity; } );
			state.bookingAnswers = item.booking.booking_answers || {}; state.selection = Object.assign( {}, selection ); state.quote = null; state.slot = null; state.slots = []; state.nextCursor = null; state.catalog = false; state.step = 0;
			state.intake = { customer_id: selection.customer_id, vehicle_id: selection.vehicle_id, vehicle_category_id: selection.vehicle_category_id };
			return tqhRequest( 'model', { attributes: config.attributes } ).then( function ( model ) { state.model = model; state.service = model.services.find( function ( service ) { return service.id === selection.service_id; } ); if ( ! state.service ) { throw new Error( wp.i18n.__( 'This service is no longer available. Remove the visit or contact the business.', 'torqueharbor' ) ); } return tqhRender(); } );
		}

		function tqhReview() {
			tqhDestroyMaps(); state.step = 3; tqhProgress();
			var rental = state.service.data.mode === 'rental', payload = rental ? { selection: tqhSelection(), pickup_local: state.values.pickup_local || '', return_local: state.values.return_local || '', pickup_occurrence: state.values.pickup_occurrence || 'earlier', return_occurrence: state.values.return_occurrence || 'earlier' } : { selection: tqhSelection() };
			var action = rental ? 'rental-quote' : 'quote', prepared = payload.selection.fulfillment === 'mobile' ? tqhPrepareMobile( action, payload ) : Promise.resolve( payload );
			return prepared.then( function ( commandPayload ) { return tqhMutate( action, commandPayload ); } ).then( function ( quote ) {
				state.selection = quote.selection;
				delete preparedMobile[ action + ':' + JSON.stringify( payload ) ]; state.quote = quote;
				content.innerHTML = '<form data-tqh-form="booking"><h3>' + tqhEscape( wp.i18n.__( 'Review & payment', 'torqueharbor' ) ) + '</h3>' + tqhPricing( quote ) + tqhTipForm( quote ) + '<p class="tqh-public-help">' + tqhEscape( quote.checkout && quote.checkout.payment_mode === 'online' ? wp.i18n.__( 'Online payment follows the saved booking. Approval, funds and reservation status are shown separately.', 'torqueharbor' ) : wp.i18n.__( 'Pay the business using its offline payment instructions. No payment is recorded by submitting this form.', 'torqueharbor' ) ) + '</p>' + ( quote.pricing.state === 'estimate_required' ? '<p>' + tqhEscape( wp.i18n.__( 'This is the assessment fee. Repair work requires a separate estimate and approval.', 'torqueharbor' ) ) + '</p>' : '' ) + tqhActions( true, wp.i18n.__( 'Submit booking', 'torqueharbor' ) ) + '</form>'; tqhSummary();
			} ).catch( function ( error ) {
				if ( [ 'tqh_maps_invalid', 'tqh_maps_proof_required', 'tqh_quote_expired', 'tqh_quote_changed' ].indexOf( error.code ) !== -1 ) {
					var signature = action + ':' + JSON.stringify( payload ), prior = preparedMobile[ signature ];
					if ( prior ) { delete intents[ action + ':' + JSON.stringify( prior ) ]; }
					delete preparedMobile[ signature ];
				}
				throw error;
			} );
		}
		function tqhResult() {
			var result = state.result, balance = result.balance, pricing = { currency: balance.currency, exponent: balance.exponent };
			content.innerHTML = '<h3 tabindex="-1">' + tqhEscape( wp.i18n.__( 'Your request is saved', 'torqueharbor' ) ) + '</h3><p>' + tqhEscape( wp.i18n.__( 'Reference', 'torqueharbor' ) ) + ': <strong>' + result.id + '</strong></p><dl><div><dt>' + tqhEscape( wp.i18n.__( 'Status', 'torqueharbor' ) ) + '</dt><dd>' + tqhEscape( result.status ) + '</dd></div><div><dt>' + tqhEscape( wp.i18n.__( 'Approval', 'torqueharbor' ) ) + '</dt><dd>' + tqhEscape( result.approval ) + '</dd></div><div><dt>' + tqhEscape( wp.i18n.__( 'Reservation', 'torqueharbor' ) ) + '</dt><dd>' + tqhEscape( result.occupancy ) + '</dd></div><div><dt>' + tqhEscape( wp.i18n.__( 'Paid', 'torqueharbor' ) ) + '</dt><dd>' + tqhEscape( tqhMoney( balance.paid_minor, pricing ) ) + '</dd></div><div><dt>' + tqhEscape( wp.i18n.__( 'Balance due', 'torqueharbor' ) ) + '</dt><dd>' + tqhEscape( tqhMoney( balance.due_minor, pricing ) ) + '</dd></div></dl>' + ( result.hold_expires_at ? '<p>' + tqhEscape( wp.i18n.__( 'Temporary reservation expires at', 'torqueharbor' ) ) + ' ' + tqhEscape( result.display_hold_expires_at ) + ' UTC</p>' : '' );
			var payment = document.createElement( 'div' ); payment.setAttribute( 'data-tqh-account-payment', String( result.financial_account_id ) ); content.appendChild( payment ); document.dispatchEvent( new CustomEvent( 'tqh:embed-rendered', { detail: { root: payment } } ) );
			content.querySelector( 'h3' ).focus(); if ( window.tqhAnalytics ) { window.tqhAnalytics.event( 'booking_complete' ); }
		}
		function tqhProgress() { root.querySelectorAll( '[data-tqh-step]' ).forEach( function ( item ) { if ( Number( item.getAttribute( 'data-tqh-step' ) ) === state.step ) { item.setAttribute( 'aria-current', 'step' ); } else { item.removeAttribute( 'aria-current' ); } } ); }
		function tqhRender() { tqhDestroyMaps(); var progress = root.querySelector( '[data-tqh-steps]' ); progress.hidden = state.catalog; summary.hidden = state.catalog; if ( state.catalog ) { tqhCatalog(); return Promise.resolve(); } tqhProgress(); tqhSummary(); if ( state.step === 0 ) { tqhServiceForm(); } else if ( state.step === 1 ) { tqhTimeForm(); } else if ( state.step === 2 ) { return tqhDetailsForm(); } else if ( state.step === 4 ) { tqhResult(); } return Promise.resolve(); }
		content.addEventListener( 'input', function ( event ) {
			if ( event.target.name === 'tip_amount' ) { state.values.tip_amount = event.target.value; var tipTotal = content.querySelector( '[data-tqh-tip-total]' ); try { tipTotal.textContent = wp.i18n.__( 'Total including optional tip:', 'torqueharbor' ) + ' ' + tqhMoney( state.quote.pricing.known_charges.gross_minor + tqhTipMinor(), state.quote.pricing ); } catch ( failure ) { tipTotal.textContent = failure.message; } }
			if ( event.target.name === 'manual_address' ) { state.values.manual_address = event.target.value; state.selection.maps_proof = ''; state.quote = null; }
		} );
		content.addEventListener( 'change', function ( event ) {
			var name = event.target.name;
			if ( state.step === 0 && [ 'service_id', 'customer_id', 'vehicle_id', 'location_id' ].indexOf( name ) !== -1 ) {
				tqhKeep(); state.quote = null; state.slot = null; state.slots = [];
				state.service = state.model.services.find( function ( service ) { return service.id === Number( state.values.service_id ); } ) || null;
				if ( name === 'customer_id' ) { state.values.vehicle_id = '0'; state.intake = null; }
				tqhRender();
			}
			if ( name === 'date' ) { state.slot = null; state.slots = []; state.nextCursor = null; ++slotSequence; tqhDrawSlots(); tqhSummary(); }
		} );
		root.addEventListener( 'click', function ( event ) {
			var button = event.target.closest( 'button' ), data, scope, input, key, file;
			if ( ! button || active ) { return; }
			if ( button.hasAttribute( 'data-tqh-refresh-session' ) ) { tqhRun( tqhRefreshSession ); return; }
			if ( button.hasAttribute( 'data-tqh-service' ) ) { state.service = state.model.services.find( function ( service ) { return service.id === Number( button.getAttribute( 'data-tqh-service' ) ); } ); if ( ! state.service ) { return; } state.values.service_id = String( state.service.id ); if ( state.catalogFilters.location ) { state.values.location_id = String( state.catalogFilters.location ); } state.catalog = false; state.step = 0; state.quote = null; state.slot = null; state.slots = []; state.selection = {}; tqhRun( tqhRender ); }
			if ( button.hasAttribute( 'data-tqh-catalog-back' ) ) { tqhKeep(); state.catalog = true; tqhRun( tqhRender ); }
			if ( button.hasAttribute( 'data-tqh-catalog-more' ) ) { state.catalogLimit += 12; tqhRun( tqhRender ); }
			if ( button.hasAttribute( 'data-tqh-back' ) ) { if ( active ) { return; } tqhKeep(); state.step = Math.max( 0, state.step - 1 ); if ( state.step === 3 ) { state.step = 2; } tqhRun( tqhRender ); }
			if ( button.hasAttribute( 'data-tqh-find-slots' ) || button.hasAttribute( 'data-tqh-more-slots' ) ) { tqhRun( function () { return tqhFindSlots( button.hasAttribute( 'data-tqh-more-slots' ) ); } ); }
			if ( button.hasAttribute( 'data-tqh-slot' ) ) { state.slot = state.slots[ Number( button.getAttribute( 'data-tqh-slot' ) ) ]; state.selection.start_at = state.slot.start_at; state.selection.end_at = ''; tqhDrawSlots(); tqhSummary(); }
			if ( button.hasAttribute( 'data-tqh-send-code' ) ) { tqhRun( function () { return tqhMutate( 'verification-issue', tqhContext() ).then( function ( result ) { tqhMessage( result.status === 'queued' ? wp.i18n.__( 'The verification email is queued. Check your inbox shortly.', 'torqueharbor' ) : wp.i18n.__( 'Your current details are already verified.', 'torqueharbor' ) ); } ); } ); }
			if ( button.hasAttribute( 'data-tqh-private-download' ) ) { tqhRun( function () { return tqhDownload( Number( button.getAttribute( 'data-tqh-private-download' ) ), button.textContent ); } ); }
			if ( button.classList.contains( 'tqh-private-upload-send' ) ) {
				event.preventDefault(); scope = button.closest( '.tqh-private-upload' ); input = scope.querySelector( 'input[type="file"]' );
				file = input.files[0];
				if ( ! file || file.size < 1 || file.size > 4194304 ) { tqhMessage( wp.i18n.__( 'Choose one private evidence file no larger than 4 MiB.', 'torqueharbor' ) ); return; }
				if ( ! window.crypto || ! window.crypto.subtle ) { tqhMessage( wp.i18n.__( 'A secure browser connection is required for private evidence files.', 'torqueharbor' ) ); return; }
				data = new window.FormData(); data.append( 'file', file ); data.append( 'purpose', 'custom_field' ); data.append( 'customer_id', scope.getAttribute( 'data-tqh-customer' ) ); data.append( 'field_scope', scope.getAttribute( 'data-tqh-field-scope' ) || 'profile' );
				if ( scope.getAttribute( 'data-tqh-vehicle' ) !== '0' ) { data.append( 'vehicle_id', scope.getAttribute( 'data-tqh-vehicle' ) ); }
				tqhRun( function () { return file.arrayBuffer().then( function ( bytes ) { return window.crypto.subtle.digest( 'SHA-256', bytes ); } ).then( function ( digest ) {
					var sha256 = Array.from( new Uint8Array( digest ) ).map( function ( byte ) { return byte.toString( 16 ).padStart( 2, '0' ); } ).join( '' );
					key = tqhKey( 'private-file', { field: scope.closest( '[data-tqh-field]' ).getAttribute( 'data-tqh-field' ), customer: Number( data.get( 'customer_id' ) ), vehicle: data.get( 'vehicle_id' ) || 0, scope: data.get( 'field_scope' ), name: file.name, type: file.type, bytes: sha256 } );
					return tqhRequest( 'private-files', data, key, true );
				} ).then( function ( result ) { var hidden = scope.querySelector( '[data-tqh-private-file-id]' ), download = document.createElement( 'button' ); hidden.value = String( result.id ); jQuery( hidden ).trigger( 'change' ); download.type = 'button'; download.setAttribute( 'data-tqh-private-download', String( result.id ) ); download.textContent = result.label; scope.querySelector( '.tqh-private-upload-current' ).replaceChildren( download ); scope.querySelector( '.tqh-private-upload-status' ).textContent = wp.i18n.__( 'Private file saved.', 'torqueharbor' ); } ); } );
			}
		} );
		content.addEventListener( 'submit', function ( event ) {
			event.preventDefault(); if ( active || ! event.target.reportValidity() ) { return; } tqhKeep();
			tqhRun( function () {
				var form = event.target.getAttribute( 'data-tqh-form' ), customer, vehicle, selectedId;
				if ( form === 'catalog' ) { state.catalogFilters = { search: String( state.values.catalog_search || '' ).trim().toLocaleLowerCase(), category: Number( state.values.catalog_category || 0 ), location: Number( state.values.catalog_location || config.attributes.location_id || 0 ) }; state.catalogLimit = 12; return tqhRender(); }
				if ( form === 'selection' ) {
					if ( ! state.service || ! Number( state.values.location_id ) ) { throw new Error( wp.i18n.__( 'Choose a service and location.', 'torqueharbor' ) ); }
					selectedId = Number( state.values.customer_id || ( state.intake && state.intake.customer_id ) || 0 );
					customer = selectedId ? { customer_id: selectedId } : { profile: { name: state.values.name || '', email: state.values.email || '', phone: state.values.phone || '' } };
					selectedId = Number( state.values.vehicle_id || 0 );
					vehicle = selectedId ? { vehicle_id: selectedId } : { category_id: Number( state.values.category_id ), plate: state.values.plate || '', vin: state.values.vin || '', make: state.values.make || '', model: state.values.model || '' };
					if ( ! selectedId && ! vehicle.plate && ! vehicle.vin ) { throw new Error( wp.i18n.__( 'Enter a registration plate or VIN.', 'torqueharbor' ) ); }
					return tqhMutate( 'intake', { service_id: state.service.id, customer: customer, vehicle: vehicle } ).then( function ( result ) { state.intake = result; state.values.customer_id = String( result.customer_id ); state.values.vehicle_id = String( result.vehicle_id ); tqhSelection(); state.step = 1; if ( window.tqhAnalytics ) { window.tqhAnalytics.event( 'booking_start' ); } return tqhRender(); } );
				}
				if ( form === 'time' ) { if ( state.service.data.mode !== 'request' && state.service.data.mode !== 'rental' && ! state.slot ) { throw new Error( wp.i18n.__( 'Choose an available appointment time.', 'torqueharbor' ) ); } state.step = 2; return tqhRender(); }
				if ( form === 'details' ) {
					return tqhMutate( 'profile', { customer_id: state.intake.customer_id, revision: state.intake.customer_revision, service_id: state.service.id, answers: state.profileAnswers } ).then( function ( profile ) { state.intake.customer_revision = profile.revision; return tqhRequest( 'verification-status', tqhContext() ); } ).then( function ( status ) { if ( status.required ) { tqhVerificationForm(); } else { return tqhReview(); } } );
				}
				if ( form === 'verification' ) { return tqhMutate( 'verification-check', Object.assign( {}, tqhContext(), { code: state.values.verification_code } ) ).then( tqhReview ); }
				if ( form === 'booking' ) { var bookingPayload = tqhBookingPayload(); return tqhMutate( state.service.data.mode === 'rental' ? 'rental' : 'booking', bookingPayload ).then( function ( result ) { state.result = result; state.step = 4; return tqhRender(); } ); }
			} );
		} );
		tqhPopup( root );
		if ( window.tqhPublicVisits ) { visits = window.tqhPublicVisits.mount( { root: root, attributes: config.attributes, state: state, request: tqhRequest, mutate: tqhMutate, run: tqhRun, busy: function () { return active; }, keep: tqhKeep, payload: tqhBookingPayload, edit: tqhEditVisit, pricing: tqhPricing, restore: function ( box, values ) { if ( window.tqhFieldRestore ) { window.tqhFieldRestore( box, values ); } }, message: tqhMessage, escape: tqhEscape, money: tqhMoney } ); }
		tqhRun( function () {
			return window.tqhPublicSession.tqh_start( config.endpoint + 'session', function () { return tqhRequest( 'session', {} ); } ).then( function ( session ) { state.csrf = session.csrf; if ( session.rest_nonce ) { config.rest_nonce = session.rest_nonce; } return tqhRequest( 'model', { attributes: config.attributes } ); } ).then( function ( model ) {
				state.model = model; state.service = model.services.find( function ( service ) { return service.id === config.attributes.service_id; } ) || ( model.services.length === 1 ? model.services[0] : null );
				if ( config.attributes.view === 'portal' ) { content.innerHTML = '<p>' + tqhEscape( wp.i18n.__( 'Customer account controls are temporarily unavailable.', 'torqueharbor' ) ) + '</p>'; return; }
				if ( ! model.services.length ) { content.innerHTML = '<p>' + tqhEscape( wp.i18n.__( 'No services are currently available for these selections.', 'torqueharbor' ) ) + '</p>'; return; }
				if ( window.tqhAnalytics ) { window.tqhAnalytics.event( 'booking_view' ); } return tqhRender();
			} );
		} );
	}
	function tqhPortalPopup( root ) {
		if ( root.getAttribute( 'data-tqh-popup-mounted' ) ) { return; }
		root.setAttribute( 'data-tqh-popup-mounted', 'true' );
		tqhPopup( root );
	}
	function tqhScan( scope ) {
		if ( scope.matches && scope.matches( '[data-tqh-portal-popup]' ) ) { tqhPortalPopup( scope ); }
		scope.querySelectorAll( '[data-tqh-portal-popup]' ).forEach( tqhPortalPopup );
		if ( scope.matches && scope.matches( '[data-tqh-public-root]' ) ) { tqhMount( scope ); }
		scope.querySelectorAll( '[data-tqh-public-root]' ).forEach( tqhMount );
	}
	if ( document.readyState === 'loading' ) { document.addEventListener( 'DOMContentLoaded', function () { tqhScan( document ); } ); } else { tqhScan( document ); }
	document.addEventListener( 'tqh:embed-rendered', function ( event ) { if ( event.detail && event.detail.root ) { tqhScan( event.detail.root ); } } );
}() );
