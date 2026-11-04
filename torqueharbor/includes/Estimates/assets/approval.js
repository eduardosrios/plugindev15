/**
 * Exact-revision customer approval using the actual owned session and proof APIs.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

(function () {
	'use strict';

	function tqhKey() {
		var bytes = new Uint8Array( 24 );
		window.crypto.getRandomValues( bytes );
		return Array.prototype.map.call(
			bytes,
			function (value) {
				return ('0' + value.toString( 16 )).slice( -2 );
			}
		).join( '' );
	}

	function tqhMount(root) {
		if (root.dataset.tqhMounted) {
			return;
		}
		root.dataset.tqhMounted = '1';
		var base                = root.dataset.tqhRest, id = root.dataset.tqhEstimate,
			status              = root.querySelector( '[data-tqh-estimate-status]' ),
			detail              = root.querySelector( '[data-tqh-estimate-detail]' ),
			decision            = root.querySelector( '[data-tqh-estimate-decision]' ),
			proof               = root.querySelector( '[data-tqh-estimate-proof]' ),
			session             = null, proposal = null, pendingKey = null, pendingBody = null;

		function tqhRequest(action, body, key) {
			var headers = {'Content-Type': 'application/json', 'X-TQH-CSRF': session.csrf};
			if (session.rest_nonce) {
				headers['X-WP-Nonce'] = session.rest_nonce;
			}
			if (key) {
				headers['X-TQH-Idempotency-Key'] = key;
			}
			return window.fetch(
				base + 'estimates/' + id + '/' + action,
				{
					method: 'POST', credentials: 'same-origin', headers: headers,
					body: JSON.stringify( body )
				}
			).then(
				function (response) {
					return response.json().then(
						function (data) {
							if ( ! response.ok) {
								throw new Error( data.message || root.dataset.tqhError );
							}
							return data;
						}
					);
				}
			);
		}

		function tqhError(error) {
			status.textContent = error.message || root.dataset.tqhError;
		}

		function tqhMoney(value) {
			return proposal.revision.currency + ' ' + (value / Math.pow( 10, proposal.exponent )).toFixed( proposal.exponent );
		}

		function tqhRead() {
			return tqhRequest( 'read', {}, null ).then(
				function (data) {
					proposal      = data;
					detail.hidden = false;
					root.querySelector( '[data-tqh-estimate-identity]' ).textContent  = data.revision.data.customer_snapshot.name + ' — ' + data.revision.data.vehicle_snapshot.plate;
					root.querySelector( '[data-tqh-estimate-agreement]' ).textContent = data.revision.data.agreement_text;
					var body         = root.querySelector( '[data-tqh-estimate-lines]' );
					body.textContent = '';
					data.revision.data.pricing.lines.forEach(
						function (line) {
							var row = document.createElement( 'tr' );
							[line.label, tqhMoney( line.net_minor ), tqhMoney( line.tax_minor ), tqhMoney( line.gross_minor )].forEach(
								function (value) {
									var cell         = document.createElement( 'td' );
									cell.textContent = value;
									row.appendChild( cell );
								}
							);
							body.appendChild( row );
						}
					);
					root.querySelector( '[data-tqh-estimate-total]' ).textContent = tqhMoney( data.revision.amount_minor );
					status.textContent = data.revision.status;
					proof.hidden       = ! data.verification_required || data.revision.status !== 'issued';
					decision.hidden    = data.revision.status !== 'issued' || data.estimate.data.current_revision_id !== data.revision.id || data.verification_required;
				}
			);
		}

		root.querySelector( '[data-tqh-estimate-issue]' ).addEventListener(
			'click',
			function () {
				tqhRequest( 'issue-code', {}, tqhKey() ).then(
					function () {
						status.textContent = root.dataset.tqhCodeSent;
					}
				).catch( tqhError );
			}
		);
		root.querySelector( '[data-tqh-estimate-verify]' ).addEventListener(
			'click',
			function () {
				tqhRequest( 'verify-code', {code: root.querySelector( '[data-tqh-estimate-code]' ).value}, tqhKey() ).then(
					function () {
						return tqhRead();
					}
				).then(
					function () {
						status.textContent = root.dataset.tqhCodeVerified;
					}
				).catch( tqhError );
			}
		);
		decision.addEventListener(
			'submit',
			function (event) {
				event.preventDefault();
				var choice = event.submitter ? event.submitter.value : '',
				body       = {revision: proposal.revision.revision, decision: choice,
					agreement_revision: proposal.revision.data.agreement_revision,
					accepted: root.querySelector( '[data-tqh-estimate-accepted]' ).checked,
					note: root.querySelector( '[data-tqh-estimate-note]' ).value};
				if (choice !== 'approved' && choice !== 'rejected') {
					return;
				}
				var serialized = JSON.stringify( body );
				if (pendingBody !== serialized) {
					pendingKey  = tqhKey();
					pendingBody = serialized;
				}
				Array.prototype.forEach.call(
					decision.querySelectorAll( 'button' ),
					function (button) {
						button.disabled = true; }
				);
				tqhRequest( 'decide', body, pendingKey ).then(
					function () {
						decision.hidden    = true;
						proof.hidden       = true;
						status.textContent = root.dataset.tqhSaved;
					}
				).catch( tqhError ).finally(
					function () {
						Array.prototype.forEach.call(
							decision.querySelectorAll( 'button' ),
							function (button) {
								button.disabled = false; }
						);
					}
				);
			}
		);
		var sessionHeaders = {'X-TQH-Session': '1'};
		if (root.dataset.tqhRestNonce) {
			sessionHeaders['X-WP-Nonce'] = root.dataset.tqhRestNonce;
		}
		window.fetch( base + 'public/session', {method: 'POST', credentials: 'same-origin', headers: sessionHeaders} ).then(
			function (response) {
				return response.json().then(
					function (data) {
						if ( ! response.ok) {
							throw new Error( data.message || root.dataset.tqhError );
						}
						session = data;
						return tqhRead();
					}
				);
			}
		).catch( tqhError );
	}

	function tqhScan(root) {
		if (root.matches && root.matches( '.tqh-estimate-approval' )) {
			tqhMount( root );
		}
		Array.prototype.forEach.call( root.querySelectorAll( '.tqh-estimate-approval' ), tqhMount );
	}
	if (document.readyState === 'loading') {
		document.addEventListener(
			'DOMContentLoaded',
			function () {
				tqhScan( document ); }
		);
	} else {
		tqhScan( document );
	}
	document.addEventListener(
		'tqh:embed-rendered',
		function (event) {
			if (event.detail && event.detail.root) {
				tqhScan( event.detail.root );
			}
		}
	);
}());
