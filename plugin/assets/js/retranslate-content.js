/**
 * Lumo AI Translator - Re-translate Content Modal
 */
jQuery(document).ready(function($) {
    if (typeof lumoRetranslateContent === 'undefined') {
        return;
    }

    var currentPostId = 0;
    var currentPostType = '';
    var selectedLanguages = [];

    function escapeHtml(str) {
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    function openModal() {
        $('#lumo-retranslate-modal').addClass('is-open');
    }

    function closeModal() {
        var $modal = $('#lumo-retranslate-modal');
        $modal.removeClass('is-open');

        // Reset UI
        $modal.find('.lumo-modal-body').removeClass('lumo-is-hidden');
        $modal.find('.lumo-modal-footer').removeClass('lumo-is-hidden');
        $modal.find('.lumo-modal-progress').removeClass('is-visible');
        $modal.find('.lumo-progress-fill').css('width', '0%');
        $modal.find('.lumo-progress-text').text('');
        $('#lumo-select-all-langs').prop('checked', false);
    }

    // Open modal
    $(document).on('click', '.lumo-retranslate-content', function(e) {
        e.preventDefault();

        currentPostId = $(this).data('post-id');
        currentPostType = $(this).data('post-type') || '';
        var title = $(this).data('title') || '';

        $('.lumo-modal-post-title').html(
            '<strong>' + escapeHtml(lumoRetranslateContent.strings.post_label) + '</strong> ' +
            escapeHtml(title) + ' <small>(ID: ' + escapeHtml(currentPostId) + ')</small>'
        );

        loadLanguages();
        openModal();
    });

    // Close modal
    $(document).on('click', '.lumo-modal-close, .lumo-modal-cancel, .lumo-modal-overlay', function() {
        closeModal();
    });

    // Select all languages
    $(document).on('change', '#lumo-select-all-langs', function() {
        $('.lumo-lang-checkbox').prop('checked', $(this).is(':checked'));
    });

    // Load available languages
    function loadLanguages() {
        $('#lumo-language-list').html('<p class="loading">' + escapeHtml(lumoRetranslateContent.strings.loading) + '</p>');

        $.ajax({
            url: lumoRetranslateContent.ajax_url,
            type: 'POST',
            data: {
                action: 'lumo_get_available_languages',
                post_id: currentPostId,
                nonce: lumoRetranslateContent.nonce
            },
            success: function(response) {
                if (response && response.success && response.data && response.data.languages) {
                    var html = '';
                    $.each(response.data.languages, function(code, lang) {
                        var status = lang.has_translation
                            ? ' <span class="lumo-lang-status translated">' + escapeHtml(lumoRetranslateContent.strings.translated) + '</span>'
                            : '';

                        html += '<label class="lumo-lang-item">';
                        html += '<input type="checkbox" class="lumo-lang-checkbox" value="' + escapeHtml(code) + '" />';
                        html += '<span class="lumo-lang-name">' + escapeHtml(lang.display_name) + status + '</span>';
                        html += '</label>';
                    });
                    $('#lumo-language-list').html(html);
                } else {
                    $('#lumo-language-list').html('<p class="error">' + escapeHtml((response && response.data) ? response.data : 'Error') + '</p>');
                }
            },
            error: function() {
                $('#lumo-language-list').html('<p class="error">Error</p>');
            }
        });
    }

    // Start re-translation
    $(document).on('click', '#lumo-start-retranslate', function() {
        selectedLanguages = [];
        $('.lumo-lang-checkbox:checked').each(function() {
            selectedLanguages.push($(this).val());
        });

        if (selectedLanguages.length === 0) {
            alert(lumoRetranslateContent.strings.select_language_required);
            return;
        }

        var resetExisting = $('#lumo-reset-existing').is(':checked');

        // Show progress
        $('.lumo-modal-body, .lumo-modal-footer').addClass('lumo-is-hidden');
        $('.lumo-modal-progress').addClass('is-visible');

        processLanguages(0, resetExisting);
    });

    // Process languages one by one
    function processLanguages(index, resetExisting) {
        if (index >= selectedLanguages.length) {
            $('.lumo-progress-text').text(lumoRetranslateContent.strings.redirecting);
            setTimeout(function() {
                window.location.href = lumoRetranslateContent.redirect_url;
            }, 1500);
            return;
        }

        var lang = selectedLanguages[index];
        var progress = ((index + 1) / selectedLanguages.length) * 100;

        $('.lumo-progress-fill').css('width', progress + '%');
        $('.lumo-progress-text').text(
            lumoRetranslateContent.strings.creating_job_for +
            ' ' + lang + '... (' + (index + 1) + '/' + selectedLanguages.length + ')'
        );

        $.ajax({
            url: lumoRetranslateContent.ajax_url,
            type: 'POST',
            data: {
                action: 'lumo_create_retranslate_job',
                post_id: currentPostId,
                post_type: currentPostType,
                target_lang: lang,
                reset_existing: resetExisting ? 1 : 0,
                nonce: lumoRetranslateContent.nonce
            },
            complete: function() {
                // Continue with next language even on error
                processLanguages(index + 1, resetExisting);
            }
        });
    }
});

