/* global jQuery: false, tqhRentals: false */
/* jshint strict: true, undef: true, unused: true, browser: true */
(function ($) {
	'use strict';
	$(function () {
		$('.tqh-admin .tqh-rentals .tqh-rental-photos').each(function () {
			var root = $(this), input = root.find('.tqh-rental-photo-file'), button = root.find('.tqh-rental-photo-send'), status = root.find('.tqh-rental-photo-status'), form = root.closest('form'), key = null, pending = false;
			input.on('change.tqhRental', function () { key = null; status.text(''); });
			button.on('click.tqhRental', function () {
				var file = input[0].files[0], data;
				if (pending) { return; }
				if (root.find('.tqh-rental-photo-choices input:checked').length >= 25) { status.text(tqhRentals.limit); return; }
				if (!file || file.size < 1 || file.size > 4194304 || !/\.(jpe?g|png|webp)$/i.test(file.name)) { status.text(tqhRentals.choose); return; }
				if (!key) {
					if (!window.crypto || typeof window.crypto.randomUUID !== 'function') { status.text(tqhRentals.unavailable); return; }
					key = window.crypto.randomUUID();
				}
				data = new window.FormData();
				data.append('file', file);
				data.append('purpose', 'vehicle_photo');
				data.append('customer_id', root.attr('data-tqh-customer'));
				data.append('vehicle_id', root.attr('data-tqh-vehicle'));
				data.append('rental_id', root.attr('data-tqh-rental'));
				pending = true;
				input.prop('disabled', true); button.prop('disabled', true); status.text(tqhRentals.sending);
				form.data('tqh-rental-upload-pending', true);
				$.ajax({url: tqhRentals.url, method: 'POST', data: data, processData: false, contentType: false, timeout: 30000, headers: {'X-WP-Nonce': tqhRentals.nonce, 'X-TQH-Idempotency-Key': key}})
					.done(function (result) {
						var choice, label;
						if (!result || !Number.isSafeInteger(result.id) || result.id < 1 || typeof result.label !== 'string') { status.text(tqhRentals.failed); return; }
						choice = root.find('.tqh-rental-photo-choices input').filter(function () { return this.value === String(result.id); });
						if (choice.length) { choice.prop('checked', true); } else {
							label = $('<label></label>').append($('<input type="checkbox" name="tqh_rental[inspection][photo_ids][]">').val(String(result.id)).prop('checked', true)).append(document.createTextNode(' ' + result.label));
							$('<p></p>').append(label).appendTo(root.find('.tqh-rental-photo-choices'));
						}
						status.text(tqhRentals.saved);
					})
					.fail(function (response) { status.text(response.responseJSON && typeof response.responseJSON.message === 'string' ? response.responseJSON.message : tqhRentals.failed); })
					.always(function () { pending = false; input.prop('disabled', false); button.prop('disabled', false); form.data('tqh-rental-upload-pending', false); });
			});
			form.on('submit.tqhRental', function (event) {
				if (pending || form.data('tqh-upload-pending')) { event.preventDefault(); status.text(tqhRentals.pending); }
			});
		});
	});
}(jQuery));
