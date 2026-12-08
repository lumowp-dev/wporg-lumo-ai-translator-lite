/**
 * Lumo AI Translator Admin JavaScript
 */
jQuery(document).ready(function($) {
    
    // ========================================
    // Move WordPress admin notices
    // Keep notices from other plugins outside our UI
    // ========================================
    function moveAdminNotices() {
        var $noticesWrapper = $('.lumo-admin-notices-wrapper');
        if ($noticesWrapper.length === 0) return;
        
        // Find all notices that are NOT inside our notices wrapper
        var $strayNotices = $('.lumo-ai-translator-lite-wrap').find('.notice, .updated, .error, .warning, div[class*="notice"]').not('.lumo-admin-notices-wrapper .notice, .lumo-admin-notices-wrapper .updated, .lumo-admin-notices-wrapper .error, .lumo-admin-notices-wrapper .warning, .lumo-admin-notices-wrapper div[class*="notice"]');
        
        // Filter out our own plugin elements that might match
        $strayNotices = $strayNotices.not('.lumo-status-badge, .lumo-alert, .lumo-notice, [class*="lumo-"]');
        
        // Move stray notices to our wrapper
        $strayNotices.each(function() {
            var $notice = $(this);
            // Don't move if it's inside header or main container
            if (!$notice.closest('.lumo-header-banner, .lumo-admin-container, .lumo-nav-rail, .lumo-main-content').length) {
                return; // Already in a good place
            }
            // Move to notices wrapper
            $noticesWrapper.append($notice);
        });
        
        // Also check for notices that WordPress injects directly into .wrap
        $('.lumo-ai-translator-lite-wrap > .notice, .lumo-ai-translator-lite-wrap > .updated, .lumo-ai-translator-lite-wrap > .error').each(function() {
            var $notice = $(this);
            if (!$notice.hasClass('lumo-admin-notices-wrapper')) {
                $noticesWrapper.append($notice);
            }
        });
    }
    
    // Run immediately
    moveAdminNotices();
    
    // Run again after a short delay (for dynamic notices)
    setTimeout(moveAdminNotices, 100);
    setTimeout(moveAdminNotices, 500);
    setTimeout(moveAdminNotices, 1000);
    
    // Watch for new notices - debounced to avoid excessive calls
    var noticeDebounce;
    var observer = new MutationObserver(function(mutations) {
        var shouldMove = false;
        mutations.forEach(function(mutation) {
            if (mutation.addedNodes.length) {
                mutation.addedNodes.forEach(function(node) {
                    if (node.nodeType === 1 && (
                        $(node).hasClass('notice') || 
                        $(node).hasClass('updated') || 
                        $(node).hasClass('error') ||
                        $(node).hasClass('warning')
                    )) {
                        shouldMove = true;
                    }
                });
            }
        });
        if (shouldMove) {
            clearTimeout(noticeDebounce);
            noticeDebounce = setTimeout(moveAdminNotices, 150);
        }
    });
    
    var $wrap = $('.lumo-ai-translator-lite-wrap')[0];
    if ($wrap) {
        observer.observe($wrap, { childList: true, subtree: true });
    }
    
    $(document).on('click', '.lumo-dash-hero__close', function(e) {
        e.preventDefault();
        var $hero = $(this).closest('.lumo-dash-hero');
        $hero.slideUp(180, function() {
            $hero.remove();
        });
        if (typeof lumo_ai_translator_ajax === 'undefined') {
            return;
        }
        $.post(lumo_ai_translator_ajax.ajax_url, {
            action: 'lumo_dismiss_setup_hero',
            nonce: lumo_ai_translator_ajax.nonce
        });
    });

    // Make header "Save Changes" button work
    // This button is outside the form, so we need to handle it via JavaScript
    $('#lumo-save-settings').on('click', function(e) {
        e.preventDefault();
        
        var $form = $('#lumo-settings-form');
        if ($form.length) {
            // Show saving indicator
            var $btn = $(this);
            var originalText = $btn.html();
            $btn.prop('disabled', true).html('<span class="dashicons dashicons-update spinning"></span> Saving...');
            
            // Submit the form
            $form.submit();
        } else {
            alert('Error: Settings form not found. Please try using the "Save All Settings" button at the bottom of the form.');
        }
    });

    // REMOVED: Auto-reload on Settings tab was causing page to spin/refresh every 60s
    // Settings page does not need auto-refresh - user can manually refresh if needed
    
    // ========================================
    // AI Provider + Model cards (2026 catalog)
    // ========================================

    // Provider metadata: brand colors, taglines, initials for the round avatar.
    const providersMeta = {
        openai:    { name: 'OpenAI',        initial: 'O', color: '#10a37f', tagline: 'GPT-5.6 — Sol, Terra, Luna', badge: '', hint: 'OpenAI — GPT-5.6 family. Uses max_completion_tokens; sampling temperature is not sent.' },
    };

    // Current model catalog (official API IDs). Each entry: { id, name, desc, badge }
    // badge classes: 'recommended', 'latest', 'fast', 'cheap', 'reasoning'
    const modelCatalog = {
        openai: [
            { id: 'gpt-5.6-sol',   name: 'GPT-5.6 Sol',   desc: 'Current flagship · 1M context · strongest reasoning.',          badge: 'latest',      badgeLabel: 'Latest' },
            { id: 'gpt-5.6-terra', name: 'GPT-5.6 Terra', desc: 'Balanced intelligence and cost · best general quality.',        badge: '',            badgeLabel: '' },
            { id: 'gpt-5.6-luna',  name: 'GPT-5.6 Luna',  desc: 'Best default for WPML bulk translation (speed + cost).',        badge: 'recommended', badgeLabel: 'Recommended' },
            { id: 'gpt-5.5',       name: 'GPT-5.5',       desc: 'Previous frontier model still available.',                      badge: '',            badgeLabel: '' },
            { id: 'gpt-4o',        name: 'GPT-4o',        desc: 'Legacy model for older integrations.',                          badge: '',            badgeLabel: '' }
        ],
    };

    const providerOrder = ['openai'];
    const allowedProviders = (window.lumo_ai_translator_ajax && Array.isArray(lumo_ai_translator_ajax.allowed_providers) && lumo_ai_translator_ajax.allowed_providers.length)
        ? lumo_ai_translator_ajax.allowed_providers
        : providerOrder;

    const $providerGrid = $('#lumo-provider-grid');
    const $modelGrid    = $('#lumo-model-grid');
    const $providerVal  = $('#ai-provider-value');
    const $modelVal     = $('#ai-model-value');
    const $modelCurHid  = $('#lumo-current-ai-model');

    function escapeHtml(s) {
        return String(s == null ? '' : s)
            .replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;')
            .replace(/"/g,'&quot;').replace(/'/g,'&#39;');
    }

    function syncHiddenModel(modelId) {
        $modelVal.val(modelId || '');
        $modelCurHid.val(modelId || '');
        $('input[name="current_ai_model"]').val(modelId || '');
    }

    function updateProviderHint(providerId) {
        const $hint = $('#lumo-provider-hint');
        const meta  = providersMeta[providerId];
        if ($hint.length && meta && meta.hint) {
            $hint.text(meta.hint);
        }
    }

    function renderProviderCards(activeId) {
        if (!$providerGrid.length) return;
        const parts = [];
        providerOrder.forEach(function(pid) {
            if (allowedProviders.indexOf(pid) === -1) return;
            const m = providersMeta[pid];
            if (!m) return;
            const isActive = (pid === activeId);
            const badgeHtml = m.badge
                ? '<span class="lumo-card-badge lumo-card-badge--accent">' + escapeHtml(m.badge) + '</span>'
                : '';
            parts.push(
                '<button type="button" class="lumo-provider-card' + (isActive ? ' is-selected' : '') + '"' +
                ' role="radio" aria-checked="' + (isActive ? 'true' : 'false') + '"' +
                ' data-provider="' + escapeHtml(pid) + '">' +
                    '<span class="lumo-provider-card__avatar" style="background:' + escapeHtml(m.color) + ';">' + escapeHtml(m.initial) + '</span>' +
                    '<span class="lumo-provider-card__body">' +
                        '<span class="lumo-provider-card__name-row">' +
                            '<span class="lumo-provider-card__name">' + escapeHtml(m.name) + '</span>' +
                            badgeHtml +
                        '</span>' +
                        '<span class="lumo-provider-card__tagline">' + escapeHtml(m.tagline) + '</span>' +
                    '</span>' +
                    '<span class="lumo-provider-card__check dashicons dashicons-yes" aria-hidden="true"></span>' +
                '</button>'
            );
        });
        $providerGrid.html(parts.join(''));
    }

    function renderModelCards(providerId, activeModelId) {
        if (!$modelGrid.length) return;
        const list = modelCatalog[providerId] || [];
        if (!list.length) {
            $modelGrid.html('<p class="lumo-cards-empty">' + escapeHtml('No models available for this provider yet.') + '</p>');
            return;
        }
        const parts = [];
        list.forEach(function(m) {
            const isActive = (m.id === activeModelId);
            const badgeCls = m.badge ? ' lumo-card-badge--' + m.badge : '';
            const badgeHtml = m.badgeLabel
                ? '<span class="lumo-card-badge' + badgeCls + '">' + escapeHtml(m.badgeLabel) + '</span>'
                : '';
            parts.push(
                '<button type="button" class="lumo-model-card' + (isActive ? ' is-selected' : '') + '"' +
                ' role="radio" aria-checked="' + (isActive ? 'true' : 'false') + '"' +
                ' data-model="' + escapeHtml(m.id) + '">' +
                    '<span class="lumo-model-card__head">' +
                        '<span class="lumo-model-card__name">' + escapeHtml(m.name) + '</span>' +
                        badgeHtml +
                    '</span>' +
                    '<span class="lumo-model-card__id"><code>' + escapeHtml(m.id) + '</code></span>' +
                    '<span class="lumo-model-card__desc">' + escapeHtml(m.desc) + '</span>' +
                    '<span class="lumo-model-card__check dashicons dashicons-yes" aria-hidden="true"></span>' +
                '</button>'
            );
        });
        $modelGrid.html(parts.join(''));
    }


    function getDefaultModelForProvider(providerId) {
        const list = modelCatalog[providerId] || [];
        const rec = list.find(function(m) { return m.badge === 'recommended'; });
        if (rec) return rec.id;
        const latest = list.find(function(m) { return m.badge === 'latest'; });
        if (latest) return latest.id;
        return list.length ? list[0].id : '';
    }

    function selectProvider(providerId, opts) {
        opts = opts || {};
        $providerVal.val(providerId);
        renderProviderCards(providerId);
        updateProviderHint(providerId);

        let modelId = $modelVal.val() || '';
        const list = modelCatalog[providerId] || [];
        const has = list.some(function(m) { return m.id === modelId; });
        if (!has || opts.forceDefault) modelId = getDefaultModelForProvider(providerId);
        renderModelCards(providerId, modelId);
        syncHiddenModel(modelId);
    }

    function selectModel(modelId) {
        syncHiddenModel(modelId);
        $modelGrid.find('.lumo-model-card').each(function() {
            const $c = $(this);
            const active = ($c.attr('data-model') === modelId);
            $c.toggleClass('is-selected', active).attr('aria-checked', active ? 'true' : 'false');
        });
    }

    // Wire up card clicks (event delegation handles re-rendered cards)
    $(document).on('click', '.lumo-provider-card', function() {
        const pid = $(this).attr('data-provider');
        if (!pid || pid === $providerVal.val()) return;
        selectProvider(pid, { forceDefault: true });
    });

    $(document).on('click', '.lumo-model-card', function() {
        const mid = $(this).attr('data-model');
        if (!mid) return;
        selectModel(mid);
    });

    // Keyboard support for the card radiogroups
    $(document).on('keydown', '.lumo-provider-card, .lumo-model-card', function(e) {
        if (e.key !== 'Enter' && e.key !== ' ') return;
        e.preventDefault();
        $(this).trigger('click');
    });

    function initializeProviderModelCards() {
        if (!$providerGrid.length) return;
        let providerId = $providerVal.val() || 'openai';
        if (!providersMeta[providerId]) providerId = 'openai';
        if (allowedProviders.indexOf(providerId) === -1) providerId = allowedProviders[0] || 'openai';
        selectProvider(providerId);
    }

    setTimeout(initializeProviderModelCards, 100);
    
    // Tab switching functionality
    $('.nav-tab').on('click', function(e) {
        e.preventDefault();
        
        var tab = $(this).data('tab');
        
        // Remove active class from all tabs and content
        $('.nav-tab').removeClass('nav-tab-active');
        $('.tab-content').removeClass('active');
        
        // Add active class to clicked tab and corresponding content
        $(this).addClass('nav-tab-active');
        $('#' + tab).addClass('active');
        
        // Update URL hash
        window.location.hash = tab;
    });
    
    // Load tab from URL hash
    if (window.location.hash) {
        var hash = window.location.hash.substring(1);
        if ($('#' + hash).length) {
            $('[data-tab="' + hash + '"]').trigger('click');
        }
    }
    
    // AI request log UI removed for sales build

    // Settings tab - Fix Database Issues
    $(document).on('click', '#lumo-fix-database', function() {
        var $btn = $(this);
        var originalHtml = $btn.html();

        $btn.prop('disabled', true).html('<span class="dashicons dashicons-update lumo-spin"></span> ' + ((lumo_ai_translator_ajax.strings && lumo_ai_translator_ajax.strings.fixing) ? lumo_ai_translator_ajax.strings.fixing : 'Fixing...'));

        $.ajax({
            url: lumo_ai_translator_ajax.ajax_url,
            type: 'POST',
            data: {
                action: 'lumo_fix_database',
                nonce: lumo_ai_translator_ajax.nonce
            },
            success: function(response) {
                if (response.success) {
                    var msg = response.data && response.data.message ? response.data.message : 'Done.';
                    alert(msg);
                    window.location.reload();
                } else {
                    alert('Error: ' + (response.data || 'Unknown error'));
                    $btn.prop('disabled', false).html(originalHtml);
                }
            },
            error: function() {
                alert('Network error');
                $btn.prop('disabled', false).html(originalHtml);
            }
        });
    });
    
    // (removed) loadAILogs / clearAILogs / displayAILogs
    
    // Test AI Connection
    $('#test-connection-btn').on('click', function() {
        var $btn = $(this);
        var $result = $('#test-result');
        
        // Disable button and show loading
        $btn.prop('disabled', true).text(lumo_ai_translator_ajax.strings.testing_connection);
        $result.removeClass('success error').hide();
        
        var ajaxUrl = lumo_ai_translator_ajax.ajax_url;
        ajaxUrl += (ajaxUrl.indexOf('?') !== -1 ? '&' : '?') + '_=' + Date.now();

        $.ajax({
            url: ajaxUrl,
            type: 'POST',
            cache: false,
            data: {
                action: 'lumo_test_ai_connection',
                nonce: lumo_ai_translator_ajax.nonce
            },
            success: function(response) {
                if (response.success) {
                    $result.addClass('success').text(lumo_ai_translator_ajax.strings.connection_successful).show();
                } else {
                    $result.addClass('error').text(lumo_ai_translator_ajax.strings.connection_failed + ' ' + response.data).show();
                }
            },
            error: function() {
                $result.addClass('error').text(lumo_ai_translator_ajax.strings.connection_failed).show();
            },
            complete: function() {
                var lbl = (lumo_ai_translator_ajax.strings && lumo_ai_translator_ajax.strings.test_connection) ? lumo_ai_translator_ajax.strings.test_connection : 'Test connection';
                $btn.prop('disabled', false).text(lbl);
            }
        });
    });
    
    // Form validation
    $('form').on('submit', function(e) {
        var $form = $(this);
        var isValid = true;
        
        // Check required fields
        $form.find('input[required], textarea[required], select[required]').each(function() {
            if (!$(this).val()) {
                $(this).css('border-color', '#dc3545');
                isValid = false;
            } else {
                $(this).css('border-color', '');
            }
        });
        
        // Validate URL fields
        $form.find('input[type="url"]').each(function() {
            var url = $(this).val();
            if (url && !isValidUrl(url)) {
                $(this).css('border-color', '#dc3545');
                isValid = false;
            }
        });
        
        if (!isValid) {
            e.preventDefault();
            alert('Please fill in all required fields correctly.');
        }
    });
    
    // URL validation helper
    function isValidUrl(string) {
        try {
            new URL(string);
            return true;
        } catch (_) {
            return false;
        }
    }
    
    
    // Copy to clipboard functionality
    $(document).on('click', '[data-copy]', function() {
        var text = $(this).data('copy');
        if (navigator.clipboard) {
            navigator.clipboard.writeText(text).then(function() {
                alert('Copied to clipboard!');
            });
        } else {
            // Fallback for older browsers
            var textArea = document.createElement('textarea');
            textArea.value = text;
            document.body.appendChild(textArea);
            textArea.select();
            document.execCommand('copy');
            document.body.removeChild(textArea);
            alert('Copied to clipboard!');
        }
    });
    
    // Auto-save settings on change
    var saveTimeout;
    $('.tab-content input, .tab-content select, .tab-content textarea').on('change', function() {
        clearTimeout(saveTimeout);
        saveTimeout = setTimeout(function() {
            var $notice = $('<div class="notice notice-info"><p>Settings auto-saved</p></div>');
            $('.lumo-ai-translator-lite-admin').prepend($notice);
            setTimeout(function() {
                $notice.fadeOut();
            }, 3000);
        }, 1000);
    });

    $(document).on('click', '#lumo-dash-open-tour', function(e) {
        e.preventDefault();
        var btn = document.getElementById('lumo-open-tour');
        if (btn) {
            btn.click();
        }
    });

    $(document).on('click', '.lumo-copy-to-clipboard', function() {
        var id = this.getAttribute('data-copy-target');
        var input = document.getElementById(id);
        var button = this;
        if (!input) {
            return;
        }
        var originalHtml = button.innerHTML;
        var markDone = function() {
            button.innerHTML = '<span class="dashicons dashicons-yes"></span>';
            button.classList.add('lumo-btn-success');
            setTimeout(function() {
                button.innerHTML = originalHtml;
                button.classList.remove('lumo-btn-success');
            }, 2000);
        };
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(input.value).then(markDone);
        } else {
            input.select();
            document.execCommand('copy');
            markDone();
        }
    });

    $(document).on('click', '.lumo-error-message', function() {
        var msg = this.getAttribute('data-error-message');
        if (msg) {
            window.alert(msg);
        }
    });
}); 
