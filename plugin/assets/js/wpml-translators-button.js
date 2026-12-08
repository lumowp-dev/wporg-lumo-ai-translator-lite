(function ($) {
    'use strict';

    if (typeof lumoWpmlTranslators === 'undefined') {
        return;
    }

    var config = lumoWpmlTranslators;
    var attempts = 0;
    var maxAttempts = 40;

    function findAddTranslatorButton() {
        var $buttons = $('button.wpml-antd-button-quaternary, button.ant-btn-quaternary');

        var $match = $buttons.filter(function () {
            var text = $(this).text().replace(/\s+/g, ' ').trim().toLowerCase();
            return text.indexOf('add a translator') !== -1;
        }).first();

        if ($match.length) {
            return $match;
        }

        return $('button:contains("Add a Translator")').first();
    }

    function showNotice(type, message) {
        var $notice = $('#lumo-wpml-translator-notice');

        if (!$notice.length) {
            $notice = $('<div id="lumo-wpml-translator-notice" class="notice" style="margin:12px 0 0;"></div>');
            $('body').append($notice);
        }

        $notice
            .removeClass('notice-success notice-error notice-info')
            .addClass('notice-' + type)
            .html('<p>' + message + '</p>')
            .show();
    }

    function setButtonState($button, state) {
        var label = config.strings.button_add;

        if (state === 'working') {
            label = config.strings.button_working;
        } else if (state === 'registered') {
            label = config.strings.button_refresh;
        }

        $button.prop('disabled', state === 'working');
        $button.find('span').text(label);
    }

    function registerTranslator($button) {
        setButtonState($button, 'working');

        $.ajax({
            url: config.ajax_url,
            type: 'POST',
            dataType: 'json',
            data: {
                action: 'lumo_register_wpml_translator',
                nonce: config.nonce
            }
        })
            .done(function (response) {
                if (response && response.success) {
                    var message = (response.data && response.data.message) ? response.data.message : config.strings.success;
                    showNotice('success', message);
                    window.setTimeout(function () {
                        window.location.reload();
                    }, 600);
                    return;
                }

                var errorMessage = (response && response.data) ? response.data : config.strings.error;
                showNotice('error', errorMessage);
                setButtonState($button, config.is_registered ? 'registered' : 'idle');
            })
            .fail(function () {
                showNotice('error', config.strings.error);
                setButtonState($button, config.is_registered ? 'registered' : 'idle');
            });
    }

    function injectButton() {
        if ($('#lumo-register-ai-translator').length) {
            return true;
        }

        var $target = findAddTranslatorButton();
        if (!$target.length) {
            return false;
        }

        var initialState = config.is_registered ? 'registered' : 'idle';
        var $button = $('<button/>', {
            type: 'button',
            id: 'lumo-register-ai-translator',
            class: 'ant-btn ant-btn-quaternary wpml-antd-button wpml-antd-button-quaternary',
            css: { marginLeft: '8px' }
        }).append($('<span/>'));

        setButtonState($button, initialState);
        $button.on('click', function () {
            registerTranslator($button);
        });

        $target.after($button);
        return true;
    }

    function tryInject() {
        attempts += 1;

        if (injectButton() || attempts >= maxAttempts) {
            return;
        }

        window.setTimeout(tryInject, 500);
    }

    $(document).ready(tryInject);
})(jQuery);
