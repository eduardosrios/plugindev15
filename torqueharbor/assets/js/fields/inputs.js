/* global jQuery: false, tqhFieldForms: false */
/* jshint strict: true, undef: true, unused: true, browser: true */
(function ($) {
    'use strict';
    function value(root, key, definition) {
        var row = root.find('[data-tqh-field]').filter(function () { return $(this).attr('data-tqh-field') === key; }), controls = row.find(':input[name]'), selected;
        if (!row.length || definition.reuse || (definition.saved && !row.data('tqh-dirty'))) {
            return definition.value;
        }
        if (definition.type === 'checkboxes') {
            selected = [];
            controls.filter(':checked').each(function () { selected.push(this.value); });
            return selected;
        }
        if (definition.type === 'radio') {
            return controls.filter(':checked').val() || '';
        }
        if (definition.type === 'file') {
            if (!controls.filter('[data-tqh-private-file-id]').length) {
                return definition.value;
            }
            selected = controls.filter('[data-tqh-private-file-id]').val();
            return /^[1-9][0-9]*$/.test(selected || '') ? Number(selected) : null;
        }
        selected = controls.first().val();
        return selected === null && definition.saved ? definition.value : (selected || '');
    }
    function update(root) {
        var model = root.data('tqh-model') || {}, applicable = {};
        $.each(model, function (key, definition) {
            var shown = true, row = root.find('[data-tqh-field]').filter(function () { return $(this).attr('data-tqh-field') === key; });
            $.each(definition.conditions, function (index, rule) {
                var source, selections, matches = false;
                if (!applicable[rule.field] || !Object.prototype.hasOwnProperty.call(model, rule.field)) {
                    shown = false;
                    return;
                }
                source = value(root, rule.field, model[rule.field]);
                selections = Array.isArray(source) ? source : [source];
                $.each(rule.values, function (position, choice) { if ($.inArray(choice, selections) !== -1) { matches = true; } });
                if ((rule.operator === 'in' && !matches) || (rule.operator === 'not_in' && matches)) {
                    shown = false;
                }
            });
            applicable[key] = shown;
            row.prop('hidden', !shown).prop('disabled', !shown);
            row.find('input, textarea, select').prop('required', shown && definition.required && definition.type !== 'checkboxes' && definition.type !== 'file');
            row.find('input[type="checkbox"]').each(function () {
                this.setCustomValidity(shown && definition.required && !row.find('input:checked').length ? tqhFieldForms.required : '');
            });
        });
        root.data('tqh-applicable', applicable);
    }
    window.tqhFieldValues = function (component) {
        var root = $(component), model = root.data('tqh-model') || {}, applicable, result = {};
        update(root);
        applicable = root.data('tqh-applicable');
        $.each(model, function (key, definition) {
            var answer;
            if (!applicable[key] || definition.reuse || definition.type === 'content') {
                return;
            }
            answer = value(root, key, definition);
            if (!definition.saved || JSON.stringify(answer) !== JSON.stringify(definition.value)) {
                result[key] = answer;
            }
        });
        return result;
    };
    window.tqhFieldMount = function (component) {
        $(component).find('.tqh-field-form').addBack('.tqh-field-form').each(function () {
            var root = $(this);
            root.off('.tqhFields').on('input.tqhFields change.tqhFields', ':input', function () {
                $(this).closest('[data-tqh-field]').data('tqh-dirty', true);
                update(root);
            });
            update(root);
        });
    };
    $(function () { window.tqhFieldMount(document); });
    document.addEventListener('tqh:embed-rendered', function (event) {
        if (event.detail && event.detail.root) { window.tqhFieldMount(event.detail.root); }
    });
}(jQuery));
