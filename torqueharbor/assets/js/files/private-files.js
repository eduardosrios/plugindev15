/* global jQuery: false, tqhPrivateFiles: false */
/* jshint strict: true, undef: true, unused: true, browser: true */
(function ($) {
    'use strict';
    $(function () {
        $('.tqh-private-upload').each(function () {
            var root = $(this), input = root.find('input[type="file"]'), button = root.find('.tqh-private-upload-send'), status = root.find('.tqh-private-upload-status'), key = null, pending = false;
            input.on('change.tqhPrivateFile', function () { key = null; status.text(''); });
            button.on('click.tqhPrivateFile', function () {
                var file = input[0].files[0], data, form = root.closest('form');
                if (pending) { return; }
                if (!file || file.size < 1 || file.size > 4194304 || !/\.(pdf|jpe?g|png|webp)$/i.test(file.name)) { status.text(tqhPrivateFiles.choose); return; }
                if (!key) {
                    if (!window.crypto || typeof window.crypto.randomUUID !== 'function') { status.text(tqhPrivateFiles.unavailable); return; }
                    key = window.crypto.randomUUID();
                }
                data = new window.FormData();
                data.append('file', file); data.append('purpose', 'custom_field'); data.append('customer_id', root.attr('data-tqh-customer')); data.append('field_scope', root.attr('data-tqh-field-scope') || 'profile');
                if (root.attr('data-tqh-vehicle') !== '0') { data.append('vehicle_id', root.attr('data-tqh-vehicle')); }
                pending = true; input.prop('disabled', true); button.prop('disabled', true); status.text(tqhPrivateFiles.sending);
                form.data('tqh-upload-pending', (form.data('tqh-upload-pending') || 0) + 1);
                $.ajax({url: tqhPrivateFiles.url, method: 'POST', data: data, processData: false, contentType: false, headers: {'X-WP-Nonce': tqhPrivateFiles.nonce, 'X-TQH-Idempotency-Key': key}, timeout: 30000})
                    .done(function (result) {
                        if (!result || !Number.isSafeInteger(result.id) || result.id < 1 || typeof result.download_url !== 'string') { status.text(tqhPrivateFiles.failed); return; }
                        root.find('[data-tqh-private-file-id]').val(String(result.id)).trigger('change');
                        root.find('.tqh-private-upload-current').empty().append($('<a>').attr('href', result.download_url).text(result.label));
                        status.text(tqhPrivateFiles.saved);
                    })
                    .fail(function (response) { status.text(response.responseJSON && response.responseJSON.message ? response.responseJSON.message : tqhPrivateFiles.failed); })
                    .always(function () {
                        pending = false; input.prop('disabled', false); button.prop('disabled', false);
                        form.data('tqh-upload-pending', Math.max(0, (form.data('tqh-upload-pending') || 1) - 1));
                    });
            });
        });
    });
}(jQuery));