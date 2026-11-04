/**
 * Native repair repeaters and protected job-evidence uploads.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

(function () {
	'use strict';

	document.addEventListener(
		'click',
		function (event) {
			var button = event.target.closest( '[data-tqh-workorder-add]' );
			if ( ! button) {
				return;
			}
			var container = button.closest( '[data-tqh-workorder-repeater]' ),
			rows          = container.querySelector( '[data-tqh-workorder-rows]' ),
			existing      = Array.prototype.filter.call(
				rows.children,
				function (row) {
					return row.matches( '[data-tqh-workorder-row]' ); }
			),
			clone         = existing[existing.length - 1].cloneNode( true ),
			index         = existing.length,
			level         = Number( container.dataset.tqhWorkorderLevel || 0 );
			Array.prototype.forEach.call(
				clone.querySelectorAll( 'input,textarea,select' ),
				function (control) {
					var depth    = 0;
					control.name = control.name.replace(
						/\[(\d+)\]/g,
						function (match) {
							return depth++ === level ? '[' + index + ']' : match; }
					);
					if (control.type === 'checkbox') {
						control.checked = false;
					} else if (/\[id\]$/.test( control.name )) {
						control.value = (control.value.indexOf( 'check-' ) === 0 ? 'check-' : 'line-') + window.crypto.randomUUID();
					} else if (control.tagName !== 'SELECT') {
						control.value = '';
					}
				}
			);
			rows.appendChild( clone );
			var focus = clone.querySelector( 'input:not([type="hidden"]),textarea,select' );
			if (focus) {
				focus.focus();
			}
		}
	);

	document.addEventListener(
		'change',
		function (event) {
			var input = event.target;
			if ( ! input.matches( '[data-tqh-workorder-upload]' ) || ! input.files.length) {
				return;
			}
			var root                     = input.closest( '[data-tqh-workorder-upload-root]' ),
			status                       = root.querySelector( '[role="status"]' ),
			file                         = input.files[0],
			data                         = new FormData(),
			fingerprint                  = JSON.stringify( [file.name, file.size, file.lastModified, root.querySelector( '[data-tqh-workorder-purpose]' ).value] ),
			key                          = input.dataset.tqhFingerprint === fingerprint && input.dataset.tqhRetryKey ? input.dataset.tqhRetryKey : window.crypto.randomUUID();
			input.dataset.tqhFingerprint = fingerprint;
			if (file.size > 4194304 || ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'].indexOf( file.type ) < 0) {
				status.textContent = root.dataset.tqhUploadError;
				return;
			}
			input.dataset.tqhRetryKey = key;
			data.append( 'file', file );
			data.append( 'customer_id', root.dataset.tqhCustomer );
			data.append( 'vehicle_id', root.dataset.tqhVehicle );
			data.append( 'work_order_id', root.dataset.tqhJob );
			data.append( 'purpose', root.querySelector( '[data-tqh-workorder-purpose]' ).value );
			input.disabled = true;
			window.fetch(
				root.dataset.tqhUploadUrl,
				{
					method: 'POST', credentials: 'same-origin',
					headers: {'X-WP-Nonce': root.dataset.tqhNonce, 'X-TQH-Idempotency-Key': key},
					body: data
				}
			).then(
				function (response) {
					return response.json().then(
						function (result) {
							if ( ! response.ok) {
								throw new Error( result.message || root.dataset.tqhUploadError );
							}
							status.textContent        = root.dataset.tqhUploaded;
							input.dataset.tqhRetryKey = '';
							window.location.reload();
						}
					);
				}
			).catch(
				function (error) {
					status.textContent = error.message || root.dataset.tqhUploadError;
				}
			).finally(
				function () {
					input.disabled = false;
				}
			);
		}
	);
}());
