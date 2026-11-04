/* global jQuery */
(function ($, window) {
	'use strict';
	var config = window.tqhCatalog, rowIndex = Date.now();
	if (!config) {
		return;
	}
	function tqhResults(picker) {
		var root = picker.find('.tqh-catalog-lookup-results'), scroll = root.data('tqhScroll');
		if (!scroll && typeof window.tqhSimpleBar === 'function') {
			try {
				scroll = new window.tqhSimpleBar(root[0]);
				root.data('tqhScroll', scroll);
			} catch (failure) {
				scroll = null;
			}
		}
		return scroll ? $(scroll.getContentElement()) : root;
	}
	function tqhLookup(picker, offset) {
		var previous = picker.data('tqhRequest'), token = (picker.data('tqhToken') || 0) + 1, results = tqhResults(picker);
		picker.data('tqhToken', token);
		if (previous) {
			previous.abort();
		}
		picker.attr('aria-busy', 'true');
		picker.find('.tqh-catalog-previous,.tqh-catalog-next').prop('disabled', true);
		picker.data('tqhRequest', $.ajax({
			url: config.url,
			method: 'POST',
			dataType: 'json',
			data: {action: 'tqh_catalog_lookup', nonce: config.nonce, record_type: picker.attr('data-tqh-record-type'), scope: picker.attr('data-tqh-scope') || 'catalog', search: picker.find('.tqh-catalog-search').val(), offset: offset}
		}).done(function (response) {
			var data;
			if (picker.data('tqhToken') !== token) {
				return;
			}
			results.empty();
			if (!response || !response.success || !response.data || !Array.isArray(response.data.items)) {
				results.text(config.failed);
				return;
			}
			data = response.data;
			picker.data('tqhOffset', data.offset);
			if (!data.items.length) {
				results.text(config.empty);
			}
			$.each(data.items, function (index, item) {
				$('<button type="button" class="button tqh-catalog-choose"></button>').text(item.label).data('tqhItem', item).appendTo(results);
			});
			picker.find('.tqh-catalog-previous').prop('disabled', data.offset === 0);
			picker.find('.tqh-catalog-next').prop('disabled', data.offset + data.limit >= data.total);
		}).fail(function (request, status) {
			if (status !== 'abort' && picker.data('tqhToken') === token) {
				results.text(config.failed);
			}
		}).always(function () {
			if (picker.data('tqhToken') === token) {
				picker.removeAttr('aria-busy');
			}
		}));
	}
	$(function () {
		var root = $('.tqh-admin');
		root.on('click', '.tqh-catalog-find,.tqh-catalog-previous,.tqh-catalog-next', function () {
			var button = $(this), picker = button.closest('.tqh-catalog-picker'), offset = picker.data('tqhOffset') || 0;
			if (button.hasClass('tqh-catalog-previous')) {
				offset = Math.max(0, offset - 20);
			} else if (button.hasClass('tqh-catalog-next')) {
				offset += 20;
			} else {
				offset = 0;
			}
			tqhLookup(picker, offset);
		});
		root.on('keydown', '.tqh-catalog-search', function (event) {
			if (event.key === 'Enter') {
				event.preventDefault();
				tqhLookup($(this).closest('.tqh-catalog-picker'), 0);
			}
		});
		root.on('click', '.tqh-catalog-choose', function () {
			var button = $(this), item = button.data('tqhItem'), select = button.closest('.tqh-catalog-picker').children('select'), option;
			option = select.find('option').filter(function () { return String($(this).val()) === String(item.id); });
			if (!select.prop('multiple')) {
				select.find('option').prop('selected', false);
			}
			if (!option.length) {
				option = $('<option></option>').attr('value', String(item.id)).text(item.label).appendTo(select);
			}
			option.prop('selected', true);
			select.trigger('change');
			button.text(config.selected + ': ' + item.label);
		});
		root.on('click', '.tqh-catalog-add-row', function () {
			var group = $(this).closest('.tqh-catalog-rows'), list = group.children('.tqh-catalog-row-list'), limit = Number(group.attr('data-tqh-row-limit')), template, row;
			if (list.children('.tqh-catalog-row').length >= limit) {
				group.children('.tqh-catalog-row-feedback').remove();
				$('<p class="tqh-catalog-row-feedback" role="status"></p>').text(config.limit).appendTo(group);
				return;
			}
			rowIndex += 1;
			template = group.children('.tqh-catalog-row-template').html().replace(/__TQH_ROW__/g, String(rowIndex));
			row = $(template).appendTo(list);
			row.find('input,select,textarea').filter(':visible').first().trigger('focus');
		});
		root.on('click', '.tqh-catalog-remove-row', function () {
			var row = $(this).closest('.tqh-catalog-row'), group = row.closest('.tqh-catalog-rows');
			row.find('.tqh-catalog-picker').each(function () {
				var request = $(this).data('tqhRequest'), scroll = $(this).find('.tqh-catalog-lookup-results').data('tqhScroll');
				if (request) { request.abort(); }
				if (scroll) { scroll.unMount(); }
			});
			row.remove();
			group.children('.tqh-catalog-add-row').trigger('focus');
		});
	});
}(jQuery, window));
