/* global jQuery: false, tqhProfileFields: false */
/* jshint strict: true, undef: true, unused: true, browser: true */
(function ($) {
    'use strict';
    $(function () {
        $('.tqh-profile-form').on('submit.tqhProfileFields', function (event) {
            var form = $(this), component = form.find('.tqh-field-form'), values, applicable;
            if (typeof window.tqhFieldValues !== 'function' || component.length !== 1 || form.data('tqh-upload-pending')) {
                event.preventDefault(); form.find('.tqh-profile-status').text(tqhProfileFields.unavailable); return;
            }
            values = $.extend({}, form.data('tqh-draft') || {}, window.tqhFieldValues(component));
            applicable = component.data('tqh-applicable') || {};
            $.each(values, function (key) { if (!applicable[key]) { delete values[key]; } });
            form.find('[name="tqh_answers_json"]').val(JSON.stringify(values));
        });
    });
}(jQuery));