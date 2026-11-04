/* global jQuery: false, tqhFieldManager: false */
/* jshint strict: true, undef: true, unused: true, browser: true */
(function ($) {
    'use strict';
    $(function () {
        $('.tqh-fields-editor').each(function () {
            var form = $(this), choices = form.data('tqh-rule-choices') || {}, picker = form.find('.tqh-field-services'), page = 1, phrase = '';
            function rowState() {
                form.find('.tqh-option-row, .tqh-rule-row').each(function () {
                    $(this).find(':input').prop('disabled', this.hidden);
                });
                form.find('.tqh-add-option').prop('disabled', !form.find('.tqh-option-row[hidden]').length);
                form.find('.tqh-add-rule').prop('disabled', !form.find('.tqh-rule-row[hidden]').length);
            }
            function typeState() {
                var type = form.find('[name="tqh_field_type"]').last().val(), scope = form.find('[name="tqh_field_scope"]').val();
                rowState();
                form.find('.tqh-field-options').prop('disabled', $.inArray(type, ['select', 'radio', 'checkboxes']) === -1);
                form.find('[name="tqh_field_minimum"], [name="tqh_field_maximum"]').prop('disabled', $.inArray(type, ['number', 'date', 'time']) === -1);
                form.find('[name="tqh_field_link_url"]').prop('disabled', type !== 'content');
                form.find('[name="tqh_field_required"]').prop('disabled', type === 'content');
                form.find('[name="tqh_field_ask_once"]').prop('disabled', scope !== 'profile');
            }
            function lookup() {
                picker.find('.tqh-service-search, .tqh-service-previous, .tqh-service-next').prop('disabled', true);
                $.ajax({url: tqhFieldManager.url, dataType: 'json', data: {action: 'tqh_field_services', nonce: tqhFieldManager.nonce, lookup_page: page, search: phrase}}).done(function (response) {
                    var results = picker.find('.tqh-service-results').empty();
                    if (!response || !response.success || !response.data || !Array.isArray(response.data.items)) {
                        picker.find('.tqh-service-status').text(tqhFieldManager.failure);
                        return;
                    }
                    $.each(response.data.items, function (index, item) {
                        $('<button>', {type: 'button', 'class': 'button tqh-service-add'}).attr('data-tqh-id', String(item.id)).text(item.label).appendTo(results);
                    });
                    picker.find('.tqh-service-status').text(response.data.items.length ? '' : tqhFieldManager.empty);
                    picker.find('.tqh-service-previous').prop('disabled', page <= 1);
                    picker.find('.tqh-service-next').prop('disabled', !response.data.more);
                }).fail(function () {
                    picker.find('.tqh-service-status').text(tqhFieldManager.failure);
                }).always(function () {
                    picker.find('.tqh-service-search').prop('disabled', false);
                });
            }
            form.off('.tqhFields').on('change.tqhFields', '[name="tqh_field_type"]', typeState);
            form.on('click.tqhFields', '.tqh-add-option, .tqh-add-rule', function () {
                var selector = $(this).hasClass('tqh-add-option') ? '.tqh-option-row' : '.tqh-rule-row', row = form.find(selector + '[hidden]').first();
                row.prop('hidden', false);
                typeState();
                row.find(':input:enabled').first().trigger('focus');
            });
            form.on('click.tqhFields', '.tqh-remove-row', function () {
                var row = $(this).closest('.tqh-option-row, .tqh-rule-row');
                row.find('input:not([type="hidden"]), select').val('');
                row.find('select[name^="tqh_rule_operator_"]').val('in');
                row.prop('hidden', true);
                typeState();
            });
            form.on('change.tqhFields', '.tqh-rule-source', function () {
                var source = $(this).val(), target = $(this).closest('.tqh-rule-row').find('.tqh-rule-values');
                target.empty();
                if (Object.prototype.hasOwnProperty.call(choices, source)) {
                    $.each(choices[source].options, function (key, label) {
                        $('<option>').val(key).text(label).appendTo(target);
                    });
                }
            });
            form.on('click.tqhFields', '.tqh-service-search', function () {
                page = 1;
                phrase = picker.find('#tqh-field-service-search').val();
                lookup();
            });
            form.on('click.tqhFields', '.tqh-service-previous, .tqh-service-next', function () {
                page += $(this).hasClass('tqh-service-previous') ? -1 : 1;
                lookup();
            });
            form.on('click.tqhFields', '.tqh-service-add', function () {
                var id = $(this).attr('data-tqh-id'), select = picker.find('#tqh-field-services'), option = select.find('option').filter(function () { return this.value === id; });
                if (!option.length) {
                    option = $('<option>').val(id).text($(this).text()).appendTo(select);
                }
                option.prop('selected', true);
                select.trigger('change');
            });
            typeState();
        });
    });
}(jQuery));
