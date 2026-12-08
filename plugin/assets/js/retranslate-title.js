/**
 * Retranslate Title JavaScript
 * Handles AJAX retranslation of post/product titles
 */

jQuery(document).ready(function($) {
    
    /**
     * Show toast notification
     */
    function showToast(type, title, message, details) {
        // Remove existing toasts
        $('.lumo-toast').remove();
        
        // Create toast
        var $toast = $('<div class="lumo-toast ' + type + '"></div>');
        
        var icon = type === 'success'
            ? '<span class="dashicons dashicons-yes" aria-hidden="true"></span>'
            : '<span class="dashicons dashicons-warning" aria-hidden="true"></span>';
        
        var html = '<div class="lumo-toast-title">' + icon + ' ' + title + '</div>';
        html += '<div class="lumo-toast-message">' + message + '</div>';
        
        if (details) {
            html += '<div class="lumo-toast-details">' + details + '</div>';
        }
        
        $toast.html(html);
        
        // Add to page
        $('body').append($toast);
        
        // Auto-hide after 5 seconds
        setTimeout(function() {
            $toast.addClass('hiding');
            setTimeout(function() {
                $toast.remove();
            }, 300);
        }, 5000);
        
        // Click to dismiss
        $toast.on('click', function() {
            $(this).addClass('hiding');
            setTimeout(function() {
                $toast.remove();
            }, 300);
        });
    }
    
    /**
     * Handle retranslate button click
     */
    $(document).on('click', '.lumo-retranslate-title', function(e) {
        e.preventDefault();
        
        var $button = $(this);
        var postId = $button.data('post-id');
        var originalId = $button.data('original-id');
        var sourceLang = $button.data('source-lang');
        var targetLang = $button.data('target-lang');
        var nonce = $button.data('nonce');
        
        // Confirm action
        if (!confirm(lumoRetranslate.strings.confirm)) {
            return;
        }
        
        // Disable button and show loading state
        $button.addClass('processing');
        var originalHtml = $button.html();
        $button.html('<span class="dashicons dashicons-translation"></span> ' + lumoRetranslate.strings.processing);
        
        // Make AJAX request
        $.ajax({
            url: lumoRetranslate.ajax_url,
            type: 'POST',
            data: {
                action: 'lumo_retranslate_title',
                post_id: postId,
                original_id: originalId,
                source_lang: sourceLang,
                target_lang: targetLang,
                nonce: nonce
            },
            success: function(response) {
                if (response.success) {
                    // Show success toast
                    var details = 'Original: ' + response.data.original_title + '<br>' +
                                'Translated: ' + response.data.translated_title;
                    
                    showToast(
                        'success',
                        lumoRetranslate.strings.success,
                        response.data.message,
                        details
                    );
                    
                    // Update title in the list (if visible)
                    var $titleElement = $button.closest('tr').find('.row-title');
                    if ($titleElement.length) {
                        // Add animation
                        $titleElement.css({
                            'transition': 'all 0.3s ease',
                            'background-color': '#FFFBCC'
                        });
                        
                        // Update text
                        $titleElement.text(response.data.translated_title);
                        
                        // Remove highlight after animation
                        setTimeout(function() {
                            $titleElement.css('background-color', '');
                        }, 1000);
                    }
                    
                } else {
                    // Show error toast
                    showToast(
                        'error',
                        lumoRetranslate.strings.error,
                        response.data.message || 'Unknown error'
                    );
                }
            },
            error: function(xhr, status, error) {
                // Show error toast
                showToast(
                    'error',
                    lumoRetranslate.strings.error,
                    'AJAX Error: ' + error
                );
            },
            complete: function() {
                // Re-enable button
                $button.removeClass('processing');
                $button.html(originalHtml);
            }
        });
    });
    
    /**
     * Add tooltip to retranslate buttons
     */
    $(document).on('mouseenter', '.lumo-retranslate-title', function() {
        var $button = $(this);
        
        if (!$button.data('tooltip-added')) {
            $button.attr('title', 'Click to retranslate this title from the original language using AI');
            $button.data('tooltip-added', true);
        }
    });
    
    /**
     * Keyboard shortcut (Ctrl+Alt+R on row)
     */
    $(document).on('keydown', function(e) {
        // Check if Ctrl+Alt+R is pressed
        if (e.ctrlKey && e.altKey && e.keyCode === 82) {
            // Find focused row
            var $focusedRow = $('tr:focus, tr:hover').first();
            
            if ($focusedRow.length) {
                var $button = $focusedRow.find('.lumo-retranslate-title');
                
                if ($button.length) {
                    e.preventDefault();
                    $button.trigger('click');
                }
            }
        }
    });
    
    // Module loaded
});

