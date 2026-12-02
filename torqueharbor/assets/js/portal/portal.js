/* global jQuery, wp */
(function ($, window, document) {
	'use strict';
	var tqhRowIndex = Date.now();

	function tqhKey() {
		if (!window.crypto || typeof window.crypto.randomUUID !== 'function') {
			throw new Error(wp.i18n.__('Secure request identifiers are unavailable. Reload in a secure browser context.', 'torqueharbor'));
		}
		return 'portal_' + window.crypto.randomUUID().replace(/-/g, '_');
	}

	function tqhError(request) {
		var body = request.responseJSON || {};
		return body.error && body.error.message ? body.error.message : (body.message || wp.i18n.__('The outcome is unconfirmed. Keep this form and retry the same operation.', 'torqueharbor'));
	}

	function tqhRequest(state, route, payload, key, multipart) {
		var headers = {'X-TQH-CSRF': state.csrf};
		if (state.nonce) { headers['X-WP-Nonce'] = state.nonce; }
		if (key) {
			headers['X-TQH-Key'] = key;
			headers['X-TQH-Idempotency-Key'] = key;
		}
		return $.ajax({url: state.config.endpoint + route, method: 'POST', dataType: 'json', contentType: multipart ? false : 'application/json', processData: false, data: multipart ? payload : JSON.stringify(payload), headers: headers, timeout: 30000});
	}

	function tqhMount(component) {
		document.dispatchEvent(new window.CustomEvent('tqh:embed-rendered', {detail: {root: component}}));
	}

	function tqhRead(state, section, offset) {
		var generation = ++state.generation;
		if (state.read) { state.read.abort(); }
		state.section = section;
		state.offset = offset;
		state.root.find('[data-tqh-account-payment]').each(function () { if (typeof this.tqhPaymentDestroy === 'function') { this.tqhPaymentDestroy(); } });
		state.root.find('.tqh-portal-content').empty();
		state.root.find('.tqh-portal-feedback').text(wp.i18n.__('Loading your current account records...', 'torqueharbor'));
		state.root.find('[data-tqh-section]').removeAttr('aria-current').filter(function () { return $(this).attr('data-tqh-section') === section; }).attr('aria-current', 'page');
		state.read = tqhRequest(state, 'portal/read', {section: section, filters: section === 'staff' ? {} : state.filters, limit: 20, offset: offset}).done(function (page) {
			var content;
			if (state.generation !== generation) { return; }
			if (!page || typeof page.html !== 'string') {
				state.root.find('.tqh-portal-feedback').text(wp.i18n.__('The account page could not be confirmed.', 'torqueharbor'));
				return;
			}
			content = state.root.find('.tqh-portal-content').html(page.html);
			state.root.find('.tqh-portal-feedback').text('');
			tqhMount(content[0]);
			content.find('h2').first().trigger('focus');
		}).fail(function (request, status) {
			if (status !== 'abort' && state.generation === generation) { state.root.find('.tqh-portal-feedback').text(tqhError(request)); }
		});
	}

	function tqhAssign(root, parts, value) {
		var target = root, index, name;
		for (index = 0; index < parts.length; index += 1) {
			name = parts[index];
			if (!name || name === '__proto__' || name === 'prototype' || name === 'constructor' || !/^[a-zA-Z0-9_]+$/.test(name)) {
				throw new Error(wp.i18n.__('The form contains an unsupported field.', 'torqueharbor'));
			}
			if (index === parts.length - 1) { target[name] = value; }
			else {
				if (!Object.prototype.hasOwnProperty.call(target, name)) { target[name] = {}; }
				if (typeof target[name] !== 'object' || target[name] === null) { throw new Error(wp.i18n.__('The form field structure is invalid.', 'torqueharbor')); }
				target = target[name];
			}
		}
	}

	function tqhValues(form) {
		var values = {}, action = form.attr('data-tqh-action'), fields;
		form.serializeArray().forEach(function (control) {
			var parts = control.name.replace(/\]/g, '').split('[');
			if (parts[0] !== 'tqh_answers' && parts[0] !== 'tqh_driver_answers') { tqhAssign(values, parts, control.value); }
		});
		if (action === 'profile.save') {
			values = $.extend({}, values.profile || {}, {id: values.id, revision: values.revision});
		}
		fields = form.find('.tqh-field-form').first();
		if (action === 'contact.save') { values.custom_fields = fields.length ? window.tqhFieldValues(fields) : {}; }
		if (action === 'reschedule.confirm') { values.booking_answers = fields.length ? window.tqhFieldValues(fields) : {}; }
		if (action === 'rental.reschedule') {
			values.booking_answers = window.tqhFieldValues(form.find('.tqh-portal-booking-answers .tqh-field-form'));
			values.driver_answers = window.tqhFieldValues(form.find('.tqh-portal-driver-answers .tqh-field-form'));
		}
		return values;
	}

	function tqhHidden(form, name, value) {
		$('<input type="hidden">').attr('name', name).val(String(value)).appendTo(form);
	}

	function tqhSlots(state, form, result, values) {
		var box = form.closest('.tqh-portal-reschedule').find('.tqh-portal-slots'), next;
		if (!values.cursor) { box.empty(); }
		box.find('[data-tqh-slot-next]').remove();
		(result.slots || []).forEach(function (slot) {
			var pick = $('<form class="tqh-portal-form" data-tqh-action="reschedule.quote"></form>');
			tqhHidden(pick, 'id', values.id); tqhHidden(pick, 'revision', values.revision); tqhHidden(pick, 'start_at', slot.start_at);
			$('<button type="submit"></button>').text(slot.display_start + ' – ' + slot.display_end).appendTo(pick);
			$('<p class="tqh-portal-form-status" role="status"></p>').appendTo(pick);
			box.append(pick);
		});
		if (!result.slots || !result.slots.length) { $('<p></p>').text(wp.i18n.__('No available times on this page. Continue if more times remain, or choose another date.', 'torqueharbor')).appendTo(box); }
		if (result.next_cursor) {
			next = $('<button type="button" data-tqh-slot-next></button>').text(wp.i18n.__('Check later times on this date', 'torqueharbor')).appendTo(box);
			next.on('click', function () { tqhAction(state, form, $.extend({}, values, {cursor: result.next_cursor})); });
		}
	}

	function tqhQuoteRequest(state, payload, key, memo) {
		if (payload.action !== 'reschedule.quote' && payload.action !== 'rental.quote') { return tqhRequest(state, 'portal/action', payload, key); }
		function send() { return tqhRequest(state, 'portal/action', {action: payload.action, values: $.extend({}, payload.values, {maps_prepared: memo.prepared})}, key); }
		if (memo.prepared) { return send(); }
		return tqhRequest(state, 'portal/action', {action: payload.action.replace('.quote', '.prepare'), values: payload.values}, key).then(function (result) {
			if (!result || typeof result.prepared !== 'string') { return $.Deferred().reject({status: 502}).promise(); }
			memo.prepared = result.prepared;
			return send();
		});
	}

	function tqhAction(state, form, supplied) {
		var memo = form.data('tqhMemo') || {}, values, payload, serialized, feedback = form.find('.tqh-portal-form-status').first(), buttons = form.find('button[type="submit"]');
		if (memo.pending || state.uploads) { return; }
		try {
			values = supplied || tqhValues(form);
			payload = {action: form.attr('data-tqh-action'), values: values};
			serialized = JSON.stringify(payload);
			if (memo.unknown && memo.serialized !== serialized) { throw new Error(wp.i18n.__('The previous outcome is unknown. Retry the unchanged form before submitting different values.', 'torqueharbor')); }
			if (!memo.key || (!memo.unknown && memo.serialized !== serialized)) { memo.key = tqhKey(); memo.prepared = null; }
			memo.serialized = serialized;
		} catch (failure) { feedback.text(failure.message); return; }
		memo.pending = true;
		form.data('tqhMemo', memo);
		state.pending += 1;
		buttons.prop('disabled', true);
		feedback.text(wp.i18n.__('Checking and saving the current form...', 'torqueharbor'));
		tqhQuoteRequest(state, payload, memo.key, memo).done(function (result) {
			var target;
			memo.unknown = false;
			if (payload.action === 'reschedule.quote' || payload.action === 'rental.quote') { memo.key = null; memo.prepared = null; }
			if (payload.action === 'reschedule.slots') { tqhSlots(state, form, result, values); }
			else if ((payload.action === 'reschedule.quote' || payload.action === 'rental.quote') && typeof result.review_html === 'string') {
				target = form.closest('details').find('.tqh-portal-quote').html(result.review_html);
				tqhMount(target[0]);
			} else if (payload.action === 'rental.detail' && typeof result.review_html === 'string') {
				target = form.closest('article').find('.tqh-portal-rental-detail').html(result.review_html);
				tqhMount(target[0]);
			} else if (result.status === 'committed' || result.status === 'verified') {
				feedback.text(result.message || wp.i18n.__('Your change was saved.', 'torqueharbor'));
				tqhRead(state, state.section, state.offset);
			} else if (result.status === 'invalid') {
				feedback.text(wp.i18n.__('The verification code is invalid or expired. Check the current code or request a new one.', 'torqueharbor'));
			} else {
				feedback.text(wp.i18n.__('The request was recorded. Email delivery depends on the configured mail service.', 'torqueharbor'));
			}
		}).fail(function (request) {
			var error = request.responseJSON && request.responseJSON.error;
			memo.unknown = !request.status || request.status >= 500 || !!(error && (error.retry_same_key || error.uncertain));
			if (!memo.unknown && error && ['tqh_maps_invalid', 'tqh_maps_proof_required', 'tqh_quote_changed', 'tqh_quote_expired'].indexOf(error.code) !== -1) { memo.key = null; memo.prepared = null; }
			feedback.text(tqhError(request));
		}).always(function () { memo.pending = false; state.pending = Math.max(0, state.pending - 1); buttons.prop('disabled', false); });
	}

	function tqhCancellationReducedMotion() {
		return typeof window.matchMedia === 'function' && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
	}

	function tqhCloseCancellation(state, confirmation, proceed) {
		var token = confirmation.generation, active = confirmation.active, target = confirmation.trigger;
		if (!confirmation.dialog[0].open || confirmation.phase === 'closing') { return; }
		confirmation.phase = 'closing';
		confirmation.active = null;
		if (confirmation.frame !== null) { window.cancelAnimationFrame(confirmation.frame); confirmation.frame = null; }
		confirmation.dialog.removeClass('tqh-portal-confirm-visible').find('button').prop('disabled', true);
		function tqhFinishCancellation() {
			if (confirmation.generation !== token || confirmation.phase !== 'closing') { return; }
			if (confirmation.timer !== null) { window.clearTimeout(confirmation.timer); confirmation.timer = null; }
			confirmation.finish = null;
			confirmation.phase = 'closed';
			confirmation.trigger = null;
			if (!confirmation.dialog[0].open) { return; }
			confirmation.dialog[0].close();
			if (target && target.isConnected && !target.disabled) { target.focus(); }
			if (proceed && active && state.root[0].contains(active.form[0]) && active.form.attr('data-tqh-action') === active.action) { tqhAction(state, active.form, active.values); }
		}
		confirmation.finish = tqhFinishCancellation;
		if (tqhCancellationReducedMotion()) { tqhFinishCancellation(); }
		else { confirmation.timer = window.setTimeout(tqhFinishCancellation, 200); }
	}

	function tqhConfirmCancellation(state, form, trigger) {
		var action = form.attr('data-tqh-action'), memo = form.data('tqhMemo') || {}, confirmation = state.confirmation, values, article = form.closest('article'), label, token;
		if (memo.pending || state.uploads || (confirmation && (confirmation.dialog[0].open || confirmation.phase === 'closing'))) { return; }
		try { values = tqhValues(form); }
		catch (failure) { form.find('.tqh-portal-form-status').first().text(failure.message); return; }
		if (!confirmation) {
			tqhRowIndex += 1;
			confirmation = {dialog: $('<dialog class="tqh-portal-confirm"></dialog>'), active: null, trigger: null, generation: 0, phase: 'closed', frame: null, timer: null, finish: null};
			confirmation.title = $('<h2 class="tqh-portal-confirm-title"></h2>').attr('id', 'tqh-portal-confirm-title-' + tqhRowIndex);
			confirmation.description = $('<p></p>').attr('id', 'tqh-portal-confirm-description-' + tqhRowIndex);
			confirmation.record = $('<p class="tqh-portal-confirm-record"></p>');
			confirmation.times = $('<p></p>');
			confirmation.reason = $('<p class="tqh-portal-confirm-reason"></p>');
			confirmation.dialog.attr({'aria-labelledby': confirmation.title.attr('id'), 'aria-describedby': confirmation.description.attr('id')});
			$('<div class="tqh-portal-confirm-header"></div>').append(confirmation.title, $('<button type="button" class="tqh-portal-confirm-close"></button>').text(wp.i18n.__('Close confirmation', 'torqueharbor'))).appendTo(confirmation.dialog);
			$('<div class="tqh-portal-confirm-body"></div>').append(confirmation.description, confirmation.record, confirmation.times, $('<strong></strong>').text(wp.i18n.__('Reason for cancellation', 'torqueharbor')), confirmation.reason).appendTo(confirmation.dialog);
			confirmation.cancel = $('<button type="button" class="tqh-portal-confirm-cancel"></button>').text(wp.i18n.__('Cancel', 'torqueharbor'));
			confirmation.proceed = $('<button type="button" class="tqh-portal-confirm-continue"></button>').text(wp.i18n.__('Continue', 'torqueharbor'));
			$('<div class="tqh-portal-confirm-actions"></div>').append(confirmation.cancel, confirmation.proceed).appendTo(confirmation.dialog);
			confirmation.dialog.on('cancel', function (event) { event.preventDefault(); tqhCloseCancellation(state, confirmation, false); });
			confirmation.dialog.on('transitionend', function (event) {
				if (event.target === confirmation.dialog[0] && event.originalEvent && event.originalEvent.propertyName === 'opacity' && confirmation.phase === 'closing' && confirmation.finish && parseFloat(window.getComputedStyle(confirmation.dialog[0]).opacity) <= 0.01) { confirmation.finish(); }
			});
			confirmation.dialog.on('close', function () {
				var target;
				// A queued close event must not discard a dialog opened again in the same turn.
				if (confirmation.dialog[0].open) { return; }
				target = confirmation.trigger;
				if (confirmation.frame !== null) { window.cancelAnimationFrame(confirmation.frame); confirmation.frame = null; }
				if (confirmation.timer !== null) { window.clearTimeout(confirmation.timer); confirmation.timer = null; }
				confirmation.generation += 1;
				confirmation.active = null; confirmation.trigger = null; confirmation.finish = null; confirmation.phase = 'closed';
				if (target && target.isConnected && !target.disabled) { target.focus(); }
			});
			confirmation.dialog.on('click', '.tqh-portal-confirm-cancel,.tqh-portal-confirm-close', function () { tqhCloseCancellation(state, confirmation, false); });
			confirmation.proceed.on('click', function () { tqhCloseCancellation(state, confirmation, true); });
			confirmation.dialog.appendTo(state.root);
			state.confirmation = confirmation;
		}
		if (typeof confirmation.dialog[0].showModal !== 'function') {
			form.find('.tqh-portal-form-status').first().text(wp.i18n.__('This browser cannot open the confirmation. Use a current browser to cancel this reservation.', 'torqueharbor'));
			return;
		}
		confirmation.generation += 1; token = confirmation.generation;
		confirmation.active = {form: form, action: action, values: values};
		confirmation.trigger = trigger || form.find('button[type="submit"]')[0];
		confirmation.phase = 'opening';
		confirmation.title.text(action === 'rental.cancel' ? wp.i18n.__('Cancel this rental?', 'torqueharbor') : wp.i18n.__('Cancel this appointment or request?', 'torqueharbor'));
		confirmation.description.text(action === 'rental.cancel' ? wp.i18n.__('The selected rental will be canceled if current rules allow it. Review payments or refunds separately.', 'torqueharbor') : wp.i18n.__('The selected appointment or request will be canceled if current rules allow it. Review payments or refunds separately.', 'torqueharbor'));
		label = article.children('h3').first().text() || wp.i18n.__('Selected record', 'torqueharbor');
		confirmation.record.text(label + ' #' + values.id);
		confirmation.times.text(article.children('p').find('time').map(function () { return $(this).text(); }).get().join(' – '));
		confirmation.reason.text(values.reason || wp.i18n.__('No reason entered.', 'torqueharbor'));
		confirmation.dialog.removeClass('tqh-portal-confirm-visible').find('button').prop('disabled', false);
		confirmation.dialog[0].showModal();
		confirmation.dialog[0].getBoundingClientRect();
		if (tqhCancellationReducedMotion()) { confirmation.dialog.addClass('tqh-portal-confirm-visible'); confirmation.phase = 'open'; }
		else {
			confirmation.frame = window.requestAnimationFrame(function () {
				confirmation.frame = null;
				if (confirmation.generation === token && confirmation.dialog[0].open && confirmation.phase === 'opening') { confirmation.dialog.addClass('tqh-portal-confirm-visible'); confirmation.phase = 'open'; }
			});
		}
		confirmation.cancel.trigger('focus');
	}

	function tqhUpload(state, root) {
		var input = root.find('input[type="file"]'), button = root.find('.tqh-private-upload-send'), feedback = root.find('.tqh-private-upload-status'), file = input[0].files[0], memo = root.data('tqhUpload') || {}, signature, data;
		if (memo.pending) { return; }
		if (!file || file.size < 1 || file.size > 4194304 || !/\.(pdf|jpe?g|png|webp)$/i.test(file.name)) { feedback.text(wp.i18n.__('Choose a PDF, JPEG, PNG or WebP no larger than 4 MiB.', 'torqueharbor')); return; }
		signature = file.name + ':' + file.size + ':' + file.lastModified;
		if (memo.unknown && signature !== memo.signature) { feedback.text(wp.i18n.__('Retry the same file before choosing a replacement; the previous upload is unconfirmed.', 'torqueharbor')); return; }
		try { if (!memo.key || signature !== memo.signature) { memo.key = tqhKey(); } }
		catch (failure) { feedback.text(failure.message); return; }
		memo.signature = signature; memo.pending = true; root.data('tqhUpload', memo);
		data = new window.FormData();
		data.append('file', file); data.append('purpose', 'custom_field'); data.append('customer_id', root.attr('data-tqh-customer')); data.append('field_scope', root.attr('data-tqh-field-scope'));
		if (root.attr('data-tqh-vehicle') !== '0') { data.append('vehicle_id', root.attr('data-tqh-vehicle')); }
		state.uploads += 1; input.prop('disabled', true); button.prop('disabled', true);
		feedback.text(wp.i18n.__('Uploading the protected file...', 'torqueharbor'));
		tqhRequest(state, 'public/private-files', data, memo.key, true).done(function (result) {
			if (!result || !Number.isSafeInteger(result.id) || result.id < 1 || typeof result.download_url !== 'string') { memo.unknown = true; feedback.text(wp.i18n.__('The upload outcome is unconfirmed. Retry the same file.', 'torqueharbor')); return; }
			memo.unknown = false;
			root.find('[data-tqh-private-file-id]').val(String(result.id)).trigger('change');
			root.find('.tqh-private-upload-current').empty().append($('<button type="button"></button>').attr('data-tqh-private-download', String(result.id)).text(result.label));
			feedback.text(wp.i18n.__('File uploaded. Save the form to keep this answer.', 'torqueharbor'));
		}).fail(function (request) { var error = request.responseJSON && request.responseJSON.error; memo.unknown = !request.status || request.status >= 500 || !!(error && (error.retry_same_key || error.uncertain)); feedback.text(tqhError(request)); })
			.always(function () { memo.pending = false; state.uploads = Math.max(0, state.uploads - 1); input.prop('disabled', false); button.prop('disabled', false); });
	}

	function tqhStart(root) {
		var config, state;
		try { config = JSON.parse(root.attr('data-tqh-portal')); }
		catch (failure) { return; }
		state = {root: root, config: config, csrf: '', nonce: config.rest_nonce, filters: config.customer_id > 0 ? {customer_id: config.customer_id} : {}, generation: 0, section: config.section, offset: 0, pending: 0, uploads: 0};
		root.on('click', '[data-tqh-section],[data-tqh-page]', function () {
			if (state.pending || state.uploads || root[0].tqhPaymentPending > 0) { root.find('.tqh-portal-feedback').text(wp.i18n.__('Wait for the current operation before changing sections.', 'torqueharbor')); return; }
			tqhRead(state, $(this).attr('data-tqh-section') || state.section, Number($(this).attr('data-tqh-page') || 0));
		});
		root.on('submit', '.tqh-portal-form', function (event) {
			var form = $(this), action = form.attr('data-tqh-action');
			event.preventDefault();
			if (action === 'booking.cancel' || action === 'rental.cancel') { tqhConfirmCancellation(state, form, event.originalEvent && event.originalEvent.submitter); }
			else { tqhAction(state, form); }
		});
		root.on('click', '.tqh-private-upload-send', function () { tqhUpload(state, $(this).closest('.tqh-private-upload')); });
		root.on('click', '[data-tqh-private-download]', function (event) {
			var id = Number($(this).attr('data-tqh-private-download')), feedback = root.find('.tqh-portal-feedback');
			event.preventDefault();
			if (!Number.isSafeInteger(id) || id < 1) { return; }
			window.fetch(config.endpoint + 'portal/file', {method: 'POST', credentials: 'same-origin', headers: {'Content-Type': 'application/json', 'X-WP-Nonce': state.nonce, 'X-TQH-CSRF': state.csrf}, body: JSON.stringify({id: id})})
				.then(function (response) {
					var disposition = response.headers.get('Content-Disposition') || '', match = /filename="?([^";]+)/.exec(disposition);
					if (!response.ok) { return response.json().then(function (error) { throw new Error(error.error ? error.error.message : error.message); }); }
					return response.blob().then(function (blob) {
						var url = window.URL.createObjectURL(blob), link = document.createElement('a');
						link.href = url; link.download = match ? match[1].replace(/[\\/:*?"<>|\r\n]/g, '_') : 'torqueharbor-private-file';
						document.body.appendChild(link); link.click(); link.remove(); window.setTimeout(function () { window.URL.revokeObjectURL(url); }, 1000);
					});
				}).catch(function (failure) { feedback.text(failure.message || wp.i18n.__('This protected file is unavailable.', 'torqueharbor')); });
		});
		root.on('click', '.tqh-catalog-add-row', function () {
			var group = $(this).closest('.tqh-catalog-rows'), list = group.children('.tqh-catalog-row-list'), limit = Number(group.attr('data-tqh-row-limit')), template;
			if (list.children('.tqh-catalog-row').length >= limit) { return; }
			tqhRowIndex += 1;
			template = group.children('.tqh-catalog-row-template').html().replace(/__TQH_ROW__/g, String(tqhRowIndex));
			$(template).appendTo(list).find('input,select,textarea').filter(':visible').first().trigger('focus');
		});
		root.on('click', '.tqh-catalog-remove-row', function () { var group = $(this).closest('.tqh-catalog-rows'); $(this).closest('.tqh-catalog-row').remove(); group.children('.tqh-catalog-add-row').trigger('focus'); });
		window.tqhPublicSession.tqh_start(config.endpoint + 'public/session', function () {
			var headers = {'X-TQH-Session': '1'};
			if (state.nonce) { headers['X-WP-Nonce'] = state.nonce; }
			return $.ajax({url: config.endpoint + 'public/session', method: 'POST', contentType: 'application/json', data: '{}', dataType: 'json', headers: headers, timeout: 30000});
		}).then(function (session) {
				if (!session || typeof session.csrf !== 'string') { root.find('.tqh-portal-feedback').text(wp.i18n.__('Restart the protected account session.', 'torqueharbor')); return; }
				state.csrf = session.csrf; state.nonce = session.rest_nonce || ''; tqhRead(state, state.section, 0);
			}, function (request) { root.find('.tqh-portal-feedback').text(tqhError(request)); });
	}

	function tqhScan(scope) {
		var selector = '.tqh-portal[data-tqh-portal]';
		$(scope || document).find(selector).addBack(selector).each(function () {
			var root = $(this);
			if (root.data('tqhPortalStarted')) { return; }
			root.data('tqhPortalStarted', true);
			tqhStart(root);
		});
	}

	$(function () { tqhScan(document); });
	document.addEventListener('tqh:embed-rendered', function (event) {
		tqhScan(event.detail && event.detail.root);
	});
}(jQuery, window, document));
