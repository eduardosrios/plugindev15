/* global jQuery, tqhAdmin, tqhSimpleBar */
(function ($) {
    'use strict';

    $(function () {
        var root = $('.tqh-admin'), tabs = root.find('.tqh-tab'), modal = root.find('.tqh-modal'), pendingForm = null, returnFocus = null, modalTimer = null, modalCycle = 0, modalClosing = false;

        function tqhActivateTab(tab, focus) {
            tabs.attr({ 'aria-selected': 'false', tabindex: '-1' });
            tab.attr({ 'aria-selected': 'true', tabindex: '0' });
            root.find('.tqh-category[role="tabpanel"]').prop('hidden', true);
            root.find('#' + tab.attr('aria-controls')).prop('hidden', false);
            if (focus) {
                tab.trigger('focus');
            }
        }

        function tqhRevealSettings(target) {
            var panel = target.closest('.tqh-category[role="tabpanel"]');
            if (panel.length) {
                tqhActivateTab(tabs.filter('[aria-controls="' + panel.attr('id') + '"]'), false);
            }
            target.parents('details').add(target.filter('details')).prop('open', true);
            target.find('> .tqh-service-details').prop('open', true);
        }

        function tqhRevealHash() {
            var id, target;
            try {
                id = decodeURIComponent(window.location.hash.slice(1));
            } catch (error) {
                return;
            }
            target = $(document.getElementById(id));
            if (target.length && target.closest(root).length) {
                tqhRevealSettings(target);
            }
        }

        function tqhCountStatuses() {
            root.find('[data-tqh-count-state]').each(function () {
                var state = $(this).attr('data-tqh-count-state');
                $(this).text(root.find('.tqh-service-state [data-tqh-state="' + state + '"]').length);
            });
        }

        function tqhOpenModal() {
            window.clearTimeout(modalTimer);
            modalTimer = null;
            modalClosing = false;
            modalCycle += 1;
            modal.removeClass('tqh-modal-visible').prop('hidden', false);
            modal[0].getBoundingClientRect();
            modal.addClass('tqh-modal-visible');
        }

        function tqhCloseModal() {
            var closeCycle = modalCycle + 1, restoreFocus = returnFocus;
            if (modal.prop('hidden') || modalClosing) {
                return;
            }
            modalCycle = closeCycle;
            modalClosing = true;
            pendingForm = null;
            modal.removeClass('tqh-modal-visible');

            function tqhFinishClose() {
                if (closeCycle !== modalCycle) {
                    return;
                }
                modal.prop('hidden', true);
                modalClosing = false;
                modalTimer = null;
                if (restoreFocus) {
                    $(restoreFocus).trigger('focus');
                }
            }

            if (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
                tqhFinishClose();
            } else {
                modalTimer = window.setTimeout(tqhFinishClose, 180);
            }
        }

        function tqhMarkBusy(form) {
            $(form).attr('aria-busy', 'true').find('button[type="submit"]').prop('disabled', true);
        }

        function tqhLookup(picker, page, term) {
            var select = picker.find('select'), selected = select.find('option:selected').clone(), status = picker.find('.tqh-lookup-status');
            if (picker.data('busy')) {
                return;
            }
            picker.data('busy', true).attr('aria-busy', 'true').find('button').prop('disabled', true);
            $.get(tqhAdmin.ajaxUrl, { action: 'tqh_admin_identity_lookup', nonce: tqhAdmin.lookupNonce, kind: picker.attr('data-tqh-kind'), search: term, lookup_page: page }).done(function (response) {
                var data, none;
                if (!response || response.success !== true || !response.data || !$.isArray(response.data.items)) {
                    status.text(tqhAdmin.lookupError);
                    return;
                }
                data = response.data;
                none = select.find('option').first().clone();
                select.empty().append(none);
                if (selected.val() !== none.val()) {
                    select.append(selected);
                }
                $.each(data.items, function (index, item) {
                    var option;
                    if (String(item.id) !== selected.val() && String(item.id) !== none.val()) {
                        option = $('<option>').val(String(item.id)).text(item.label);
                        select.append(option);
                    }
                });
                select.val(selected.val());
                picker.data({ page: data.page, term: term, hasMore: data.has_more === true });
                status.text(data.items.length ? tqhAdmin.lookupReady : tqhAdmin.lookupEmpty);
            }).fail(function () {
                status.text(tqhAdmin.lookupError);
            }).always(function () {
                picker.data('busy', false).removeAttr('aria-busy');
                picker.find('.tqh-lookup-run').prop('disabled', false);
                picker.find('.tqh-lookup-previous').prop('disabled', (picker.data('page') || 1) <= 1);
                picker.find('.tqh-lookup-next').prop('disabled', picker.data('hasMore') !== true);
            });
        }

        root.on('click.tqhAdmin', '.tqh-lookup-run', function () {
            var picker = $(this).closest('.tqh-lookup');
            tqhLookup(picker, 1, picker.find('.tqh-lookup-search').val());
        }).on('click.tqhAdmin', '.tqh-lookup-previous, .tqh-lookup-next', function () {
            var picker = $(this).closest('.tqh-lookup'), page = picker.data('page') || 1;
            tqhLookup(picker, page + ($(this).hasClass('tqh-lookup-next') ? 1 : -1), picker.data('term') || '');
        }).on('keydown.tqhAdmin', '.tqh-lookup-search', function (event) {
            if (event.key === 'Enter') {
                event.preventDefault();
                $(this).closest('.tqh-lookup').find('.tqh-lookup-run').trigger('click');
            }
        });

        $('#toplevel_page_torqueharbor a').filter(function () {
            return this.href.indexOf('page=torqueharbor-support') !== -1;
        }).attr({ href: tqhAdmin.supportUrl, target: '_blank', rel: 'noopener noreferrer' });

        if (tabs.length) {
            tqhActivateTab(tabs.filter('[data-tqh-active="true"]').first().length ? tabs.filter('[data-tqh-active="true"]').first() : tabs.first(), false);
            tabs.on('click.tqhAdmin', function () {
                tqhActivateTab($(this), false);
            }).on('keydown.tqhAdmin', function (event) {
                var index = tabs.index(this);
                if (event.key === 'ArrowRight') {
                    index = (index + 1) % tabs.length;
                } else if (event.key === 'ArrowLeft') {
                    index = (index + tabs.length - 1) % tabs.length;
                } else if (event.key === 'Home') {
                    index = 0;
                } else if (event.key === 'End') {
                    index = tabs.length - 1;
                } else {
                    return;
                }
                event.preventDefault();
                tqhActivateTab(tabs.eq(index), true);
            });
            root.find('input, select, textarea').each(function () {
                this.addEventListener('invalid', function () {
                    tqhRevealSettings($(this));
                });
            });
        }

        root.find('.tqh-service-toggle').add(root.find('#tqh-integration-toggle-help')).prop('hidden', false);
        root.find('.tqh-service-form-enabled').prop('hidden', true);
        if (!tabs.filter('[data-tqh-active="true"]').length) {
            tqhRevealHash();
        }
        $(window).on('hashchange.tqhAdmin', tqhRevealHash);

        root.on('click.tqhAdmin', '.tqh-service-toggle', function () {
            var toggle = $(this), service = toggle.closest('.tqh-service'), form = service.find('form'), feedback = service.find('.tqh-toggle-feedback'), id = service.attr('data-tqh-service'), enabled = toggle.attr('aria-checked') !== 'true', uncertain = false;
            if (toggle.data('tqhBusy') || form.attr('aria-busy') === 'true' || toggle.prop('disabled')) {
                return;
            }
            function tqhToggleFailure(message, needsReload) {
                uncertain = needsReload;
                feedback.addClass('tqh-field-error').text(message);
                service.find('.tqh-service-details').prop('open', true);
            }
            toggle.data('tqhBusy', true).prop('disabled', true);
            form.attr('aria-busy', 'true').find('button[type="submit"]:enabled').attr('data-tqh-toggle-disabled', 'true').prop('disabled', true);
            feedback.removeClass('tqh-field-error').text(tqhAdmin.toggleSaving);
            $.post(tqhAdmin.ajaxUrl, { action: 'tqh_toggle_service', nonce: form.find('[name="tqh_nonce"]').val(), id: id, enabled: enabled ? '1' : '0', revision: form.find('[name="tqh_revision"]').val() }).done(function (response) {
                var data = response && response.data;
                if (!response || response.success !== true || !data || data.id !== id || typeof data.enabled !== 'boolean' || typeof data.revision !== 'number' || data.revision < 0 || Math.floor(data.revision) !== data.revision || $.inArray(data.state, ['disabled', 'unconfigured', 'configured_unverified', 'verified', 'failed']) === -1 || typeof data.label !== 'string') {
                    tqhToggleFailure(tqhAdmin.toggleError, true);
                    return;
                }
                toggle.attr('aria-checked', data.enabled ? 'true' : 'false').find('.tqh-switch-label').text(data.enabled ? tqhAdmin.toggleOn : tqhAdmin.toggleOff);
                form.find('[name="tqh_revision"]').val(String(data.revision));
                form.find('[name="tqh_values[enabled]"]').prop('checked', data.enabled);
                root.find('[data-tqh-status-id="' + id + '"]').attr('data-tqh-state', data.state).text(data.label);
                tqhCountStatuses();
                feedback.text(tqhAdmin.toggleSaved);
            }).fail(function (xhr) {
                var response = xhr.responseJSON, message = response && response.success === false && response.data && typeof response.data.message === 'string' ? response.data.message : tqhAdmin.toggleError;
                tqhToggleFailure(message, xhr.status !== 422 && xhr.status !== 400);
            }).always(function () {
                toggle.data('tqhBusy', false).prop('disabled', uncertain);
                form.removeAttr('aria-busy').find('[data-tqh-toggle-disabled]').removeAttr('data-tqh-toggle-disabled').prop('disabled', false);
            });
        });

        root.on('submit.tqhAdmin', 'form', function (event) {
            var form = this, text = $(form).attr('data-tqh-confirm'), body, submitter = event.originalEvent && event.originalEvent.submitter;
            if (event.isDefaultPrevented()) {
                return;
            }
            if ($(form).attr('aria-busy') === 'true') {
                event.preventDefault();
                return;
            }
            $(form).find('input[data-tqh-submitter]').remove();
            if (submitter && submitter.name && !submitter.disabled) {
                $('<input type="hidden" data-tqh-submitter="true">').attr('name', submitter.name).val(submitter.value).appendTo(form);
            }
            if (!text) {
                if (form.method.toLowerCase() !== 'get' && $(form).attr('data-tqh-read-only') !== 'true') {
                    tqhMarkBusy(form);
                }
                return;
            }
            event.preventDefault();
            pendingForm = form;
            if (!modal[0].contains(document.activeElement)) {
                returnFocus = document.activeElement;
            } else if (submitter) {
                returnFocus = submitter;
            }
            modal.find('#tqh-confirm-description').text(text);
            tqhOpenModal();
            body = modal.find('.tqh-modal-body')[0];
            if (body && body.scrollHeight > body.clientHeight && typeof tqhSimpleBar === 'function' && !body.tqhScrollbar) {
                body.tqhScrollbar = new tqhSimpleBar(body);
            }
            modal.find('.tqh-modal-cancel').trigger('focus');
        });
        modal.on('click.tqhAdmin', '.tqh-modal-close, .tqh-modal-cancel', tqhCloseModal);
        modal.on('click.tqhAdmin', '.tqh-modal-confirm', function () {
            var form = pendingForm;
            if (!form) {
                return;
            }
            pendingForm = null;
            tqhMarkBusy(form);
            $(this).prop('disabled', true);
            HTMLFormElement.prototype.submit.call(form);
        });
        modal.on('keydown.tqhAdmin', function (event) {
            var buttons = modal.find('button:enabled'), first = buttons.first()[0], last = buttons.last()[0];
            if (event.key === 'Escape') {
                event.preventDefault();
                tqhCloseModal();
            } else if (event.key === 'Tab' && event.shiftKey && document.activeElement === first) {
                event.preventDefault();
                $(last).trigger('focus');
            } else if (event.key === 'Tab' && !event.shiftKey && document.activeElement === last) {
                event.preventDefault();
                $(first).trigger('focus');
            }
        });

        $(document).on('click.tqhAdmin', '.tqh-service-notice .notice-dismiss', function () {
            var notice = $(this).closest('.tqh-service-notice'), parent = notice.parent();
            $.post(tqhAdmin.ajaxUrl, { action: 'tqh_dismiss_service_notice', nonce: tqhAdmin.noticeNonce, fingerprint: notice.attr('data-tqh-fingerprint') }).done(function (response) {
                if (!response || response.success !== true) {
                    $('<div class="notice notice-error tqh-service-notice-error" role="status"><p></p></div>').find('p').text(tqhAdmin.dismissError).end().appendTo(parent);
                }
            }).fail(function () {
                $('<div class="notice notice-error tqh-service-notice-error" role="status"><p></p></div>').find('p').text(tqhAdmin.dismissError).end().appendTo(parent);
            });
        });
    });
}(jQuery));
