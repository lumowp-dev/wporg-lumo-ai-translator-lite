/**
 * Lumo AI Translator Queue Status JavaScript
 * Separate file for Queue Status functionality
 */
jQuery(document).ready(function($) {
    
    // Queue Management Variables
    var queueAutoRefresh = null;
    var queueRefreshInterval = 5000; // 5 seconds
    
    // Load Queue Content via Ajax
    function loadQueueContent() {
        var $container = $('#queue-content-container');
        var $loading = $('#queue-initial-loading');
        
        $loading.show();
        
        $.ajax({
            url: lumo_ai_translator_ajax.ajax_url,
            type: 'POST',
            data: {
                action: 'lumo_load_queue_content',
                nonce: lumo_ai_translator_ajax.nonce
            },
            success: function(response) {
                if (response.success) {
                    $container.html(response.data.content);
                    initQueueEvents();
                    startAutoRefresh();
                } else {
                    $container.html('<p>Error loading queue content: ' + response.data + '</p>');
                }
            },
            error: function() {
                $container.html('<p>Error loading queue content</p>');
            },
            complete: function() {
                $loading.hide();
            }
        });
    }
    
    // Initialize Queue Events
    function initQueueEvents() {
        // Refresh Queue Button
        $(document).off('click', '#refresh-queue-btn').on('click', '#refresh-queue-btn', function() {
            loadQueueContent();
        });
        
        // Process Now Button (for individual jobs)
        $(document).off('click', '.process-now').on('click', '.process-now', function() {
            var $btn = $(this);
            var jobId = $btn.data('job-id');
            var $row = $btn.closest('tr');
            
            if (!jobId) {
                alert('Invalid job ID');
                return;
            }
            
            $btn.prop('disabled', true).text('Processing...');
            
            // Update row status visually
            $row.find('.status').removeClass('pending failed completed').addClass('processing').text('Processing');
            
            $.ajax({
                url: lumo_ai_translator_ajax.ajax_url,
                type: 'POST',
                data: {
                    action: 'lumo_process_single_job',
                    nonce: lumo_ai_translator_ajax.nonce,
                    job_id: jobId
                },
                success: function(response) {
                    if (response.success) {
                        // Update status to completed
                        $row.find('.status').removeClass('processing failed pending').addClass('completed').text('Completed');
                        
                        // Show success message
                        showNotification('Job #' + jobId + ' processed successfully.', 'success');
                        
                        // Refresh the row actions
                        loadQueueContent();
                    } else {
                        // Update status to failed
                        $row.find('.status').removeClass('processing pending completed').addClass('failed').text('Failed');
                        
                        // Show error message
                        showNotification('Job #' + jobId + ' failed: ' + response.data.message, 'error');
                    }
                },
                error: function() {
                    // Update status back to original
                    $row.find('.status').removeClass('processing').addClass('failed').text('Failed');
                    showNotification('Network error processing job #' + jobId, 'error');
                },
                complete: function() {
                    $btn.prop('disabled', false).text('Process Now');
                }
            });
        });
        
        // Auto Refresh Checkbox
        $(document).off('change', '#auto-refresh-queue').on('change', '#auto-refresh-queue', function() {
            if ($(this).is(':checked')) {
                startAutoRefresh();
            } else {
                stopAutoRefresh();
            }
        });
        
        // Priority Update
        $(document).off('click', '.priority-update').on('click', '.priority-update', function() {
            var $btn = $(this);
            var jobId = $btn.data('job-id');
            var $select = $btn.closest('tr').find('.priority-select');
            var priority = $select.val();
            
            $.ajax({
                url: lumo_ai_translator_ajax.ajax_url,
                type: 'POST',
                data: {
                    action: 'lumo_update_priority',
                    nonce: lumo_ai_translator_ajax.nonce,
                    job_id: jobId,
                    priority: priority
                },
                success: function(response) {
                    if (response.success) {
                        showNotification('Priority updated for job #' + jobId + '.', 'success');
                    } else {
                        showNotification('Failed to update priority: ' + response.data, 'error');
                    }
                },
                error: function() {
                    showNotification('Network error updating priority', 'error');
                }
            });
        });
        
        // Other existing queue events...
        $(document).off('click', '#retry-failed-btn').on('click', '#retry-failed-btn', retryFailedItems);
        $(document).off('click', '#clean-completed-btn').on('click', '#clean-completed-btn', cleanCompletedItems);
        $(document).off('click', '#process-queue-btn').on('click', '#process-queue-btn', processQueue);
        $(document).off('click', '#export-queue-btn').on('click', '#export-queue-btn', exportQueue);
        
        // Queue search functionality
        $(document).off('keyup', '#queue-search').on('keyup', '#queue-search', function() {
            var value = $(this).val().toLowerCase();
            $('#queue-table tbody tr').filter(function() {
                $(this).toggle($(this).text().toLowerCase().indexOf(value) > -1);
            });
        });
        
        // Reset Single Job
        $(document).off('click', '.reset-single').on('click', '.reset-single', function() {
            var $btn = $(this);
            var jobId = $btn.data('job-id');
            
            if (!confirm('Are you sure you want to reset this job? This will clear all errors and attempts.')) {
                return;
            }
            
            var originalText = $btn.text();
            $btn.text('Resetting...').prop('disabled', true);
            
            $.ajax({
                url: lumo_ai_translator_ajax.ajax_url,
                type: 'POST',
                data: {
                    action: 'lumo_reset_job',
                    job_id: jobId,
                    nonce: lumo_ai_translator_ajax.nonce
                },
                success: function(response) {
                    if (response.success) {
                        showNotification('Job reset successfully.', 'success');
                        loadQueueContent();
                    } else {
                        showNotification('Error: ' + response.data, 'error');
                    }
                },
                error: function() {
                    showNotification('Request failed', 'error');
                },
                complete: function() {
                    $btn.text(originalText).prop('disabled', false);
                }
            });
        });
    }
    
    // Auto Refresh Functions
    function startAutoRefresh() {
        stopAutoRefresh(); // Clear any existing interval
        queueAutoRefresh = setInterval(function() {
            if ($('#auto-refresh-queue').is(':checked') && $('#queue').hasClass('active')) {
                loadQueueContent();
            }
        }, queueRefreshInterval);
    }
    
    function stopAutoRefresh() {
        if (queueAutoRefresh) {
            clearInterval(queueAutoRefresh);
            queueAutoRefresh = null;
        }
    }
    
    // Show notification function
    function showNotification(message, type) {
        // Remove any existing notifications
        $('.lumo-notification').remove();

        var safeType = type || 'info';
        var $notification = $('<div class="lumo-notification lumo-notification-' + safeType + '"></div>');
        $notification.text(message);

        // Add to body so fixed positioning behaves consistently
        $('body').append($notification);

        setTimeout(function() {
            $notification.addClass('is-visible');
        }, 10);
        
        // Auto-hide after 5 seconds
        setTimeout(function() {
            $notification.removeClass('is-visible');
            setTimeout(function() {
                $notification.remove();
            }, 300);
        }, 5000);
    }
    
    // Process Queue Function
    function processQueue() {
        var $btn = $('#process-queue-btn');
        $btn.prop('disabled', true).text('Processing...');
        
        $.ajax({
            url: lumo_ai_translator_ajax.ajax_url,
            type: 'POST',
            data: {
                action: 'lumo_process_translation',
                nonce: lumo_ai_translator_ajax.nonce
            },
            success: function(response) {
                if (response.success) {
                    showNotification('Queue processing started successfully.', 'success');
                    loadQueueContent();
                } else {
                    showNotification('Failed to start queue processing: ' + response.data, 'error');
                }
            },
            error: function() {
                showNotification('Error starting queue processing', 'error');
            },
            complete: function() {
                $btn.prop('disabled', false).text('Process Queue Now');
            }
        });
    }
    
    // Retry Failed Items Function
    function retryFailedItems() {
        if (!confirm('Are you sure you want to retry all failed items?')) {
            return;
        }
        
        var $btn = $('#retry-failed-btn');
        $btn.prop('disabled', true).text('Processing...');
        
        $.ajax({
            url: lumo_ai_translator_ajax.ajax_url,
            type: 'POST',
            data: {
                action: 'lumo_retry_failed_items',
                nonce: lumo_ai_translator_ajax.nonce
            },
            success: function(response) {
                if (response.success) {
                    showNotification('Failed items retried successfully.', 'success');
                    loadQueueContent();
                } else {
                    showNotification('Error retrying failed items: ' + response.data, 'error');
                }
            },
            error: function() {
                showNotification('Network error retrying failed items', 'error');
            },
            complete: function() {
                $btn.prop('disabled', false).text('Retry Failed Items');
            }
        });
    }
    
    // Clean Completed Items Function
    function cleanCompletedItems() {
        if (!confirm('Are you sure you want to clean all completed items?')) {
            return;
        }
        
        var $btn = $('#clean-completed-btn');
        $btn.prop('disabled', true).text('Processing...');
        
        $.ajax({
            url: lumo_ai_translator_ajax.ajax_url,
            type: 'POST',
            data: {
                action: 'lumo_clean_completed_items',
                nonce: lumo_ai_translator_ajax.nonce
            },
            success: function(response) {
                if (response.success) {
                    showNotification('Completed items cleaned successfully.', 'success');
                    loadQueueContent();
                } else {
                    showNotification('Error cleaning completed items: ' + response.data, 'error');
                }
            },
            error: function() {
                showNotification('Network error cleaning completed items', 'error');
            },
            complete: function() {
                $btn.prop('disabled', false).text('Clean Completed Items');
            }
        });
    }
    
    // Refresh queue status
    function refreshQueueStatus() {
        return $.ajax({
            url: lumo_ai_translator_ajax.ajax_url,
            type: 'POST',
            data: {
                action: 'lumo_get_queue_status',
                nonce: lumo_ai_translator_ajax.nonce
            },
            success: function(response) {
                if (response.success) {
                    $('#queue-table tbody').html(response.data.html);
                    updateQueueStats(response.data.stats);
                }
            }
        });
    }
    
    // Refresh queue table
    function refreshQueueTable() {
        return $.ajax({
            url: lumo_ai_translator_ajax.ajax_url,
            type: 'POST',
            data: {
                action: 'lumo_refresh_queue',
                nonce: lumo_ai_translator_ajax.nonce
            },
            success: function(response) {
                if (response.success) {
                    loadQueueContent(); // Reload the queue content instead of full page reload
                } else {
                    showNotification('Error refreshing queue: ' + response.data, 'error');
                }
            },
            error: function() {
                showNotification('Failed to refresh queue', 'error');
            }
        });
    }
    
    // Update queue statistics
    function updateQueueStats(stats) {
        $('.lumo-stats-mini-grid .lumo-stat-mini-card').each(function() {
            var status = $(this).find('h4').text().toLowerCase();
            if (stats[status]) {
                $(this).find('.stat-mini-number').text(stats[status]);
            }
        });
    }
    
    // Reset stuck jobs function
    $(document).on('click', '#lumo-reset-stale-jobs', function() {
        if (!confirm('This will reset all stuck jobs in Processing status back to Pending.\n\nAre you sure?')) {
            return;
        }
        
        var $btn = $(this);
        var originalText = $btn.html();
        
        $btn.prop('disabled', true).html('<span class="dashicons dashicons-update"></span> Resetting...');
        
        $.ajax({
            url: lumo_ai_translator_ajax.ajax_url,
            type: 'POST',
            data: {
                action: 'lumo_reset_stale_jobs',
                nonce: lumo_ai_translator_ajax.nonce
            },
            success: function(response) {
                if (response.success) {
                    showNotification(response.data.message, 'success');
                    
                    // Show details
                    if (response.data.reset_count > 0) {
                        showNotification(response.data.reset_count + ' job(s) have been reset and queued.', 'success');
                    }
                    
                    // Reload page after 2 seconds
                    setTimeout(function() {
                        window.location.reload();
                    }, 2000);
                } else {
                    showNotification('Error: ' + response.data, 'error');
                }
            },
            error: function() {
                showNotification('Network error while resetting jobs', 'error');
            },
            complete: function() {
                $btn.prop('disabled', false).html(originalText);
            }
        });
    });
    
    // Export queue functionality
    function exportQueue() {
        var csv = [];
        var rows = $('#queue-table tr');
        
        for (var i = 0; i < rows.length; i++) {
            var row = [], cols = rows[i].querySelectorAll('td, th');
            
            for (var j = 0; j < cols.length - 1; j++) { // Exclude actions column
                row.push('"' + cols[j].innerText.replace(/"/g, '""') + '"');
            }
            
            csv.push(row.join(','));
        }
        
        // Download CSV
        var csvFile = new Blob([csv.join('\n')], {type: 'text/csv'});
        var downloadLink = document.createElement('a');
        downloadLink.download = 'lumo-ai-translator-lite-queue.csv';
        downloadLink.href = window.URL.createObjectURL(csvFile);
        downloadLink.style.display = 'none';
        document.body.appendChild(downloadLink);
        downloadLink.click();
        document.body.removeChild(downloadLink);
    }
    
    // Initialize queue on page load if queue tab is active
    if (window.location.hash === '#queue' || (!window.location.hash && $('.nav-tab-active').data('tab') === 'queue')) {
        loadQueueContent();
    }
    
    // Load queue content when queue tab is clicked
    $(document).on('click', '[data-tab="queue"]', function() {
        loadQueueContent();
    });
    
    // Auto-refresh queue status every 10 seconds (as backup)
    if ($('#queue').length) {
        setInterval(function() {
            if ($('#queue').hasClass('active') && !$('#auto-refresh-queue').is(':checked')) {
                refreshQueueStatus();
            }
        }, 10000);
    }
    
    // Stop auto-refresh when page is hidden
    $(document).on('visibilitychange', function() {
        if (document.hidden) {
            stopAutoRefresh();
        } else if ($('#auto-refresh-queue').is(':checked') && $('#queue').hasClass('active')) {
            startAutoRefresh();
        }
    });
    
    // Tooltip functionality for long error messages
    $(document).on('mouseenter', '.error-message', function() {
        var $this = $(this);
        if (!$this.attr('title')) {
            $this.attr('title', $this.text());
        }
    });
    
    // Direct Process Button - bypasses WP Cron
    $(document).on('click', '#lumo-direct-process', function() {
        var $btn = $(this);
        $btn.prop('disabled', true).find('.dashicons').addClass('spin');
        
        $.ajax({
            url: lumo_ai_translator_ajax.ajax_url,
            type: 'POST',
            data: {
                action: 'lumo_direct_process',
                nonce: lumo_ai_translator_ajax.nonce
            },
            success: function(response) {
                if (response.success) {
                    showNotification(response.data.message, 'success');
                    loadQueueContent();
                } else {
                    showNotification(response.data.message || response.data, 'error');
                }
            },
            error: function() {
                showNotification('Network error', 'error');
            },
            complete: function() {
                $btn.prop('disabled', false).find('.dashicons').removeClass('spin');
            }
        });
    });
    
    // Clear Locks Button
    $(document).on('click', '#lumo-clear-locks', function() {
        var $btn = $(this);
        $btn.prop('disabled', true).find('.dashicons').addClass('spin');
        
        $.ajax({
            url: lumo_ai_translator_ajax.ajax_url,
            type: 'POST',
            data: {
                action: 'lumo_clear_locks',
                nonce: lumo_ai_translator_ajax.nonce
            },
            success: function(response) {
                if (response.success) {
                    showNotification(response.data.message, 'success');
                    loadQueueContent();
                } else {
                    showNotification(response.data || 'Error clearing locks', 'error');
                }
            },
            error: function() {
                showNotification('Network error', 'error');
            },
            complete: function() {
                $btn.prop('disabled', false).find('.dashicons').removeClass('spin');
            }
        });
    });
    
    // Show/Hide Diagnostic Panel
    $(document).on('click', '#lumo-show-diagnostic', function() {
        var $panel = $('#lumo-diagnostic-panel');
        if ($panel.is(':visible')) {
            $panel.slideUp();
        } else {
            $panel.slideDown();
            loadDiagnostic();
        }
    });
    
    // Refresh Diagnostic
    $(document).on('click', '#lumo-refresh-diagnostic', function() {
        loadDiagnostic();
    });
    
    // Fix Corrupted Jobs Button
    $(document).on('click', '#lumo-fix-corrupted', function() {
        if (!confirm('This will reload content from WPML for all corrupted jobs. Continue?')) {
            return;
        }
        
        var $btn = $(this);
        $btn.prop('disabled', true).find('.dashicons').addClass('spin');
        
        $.ajax({
            url: lumo_ai_translator_ajax.ajax_url,
            type: 'POST',
            data: {
                action: 'lumo_fix_corrupted_jobs',
                nonce: lumo_ai_translator_ajax.nonce
            },
            success: function(response) {
                if (response.success) {
                    showNotification(response.data.message, 'success');
                    if (response.data.errors && response.data.errors.length > 0) {
                        // Intentionally silent in production
                    }
                    loadQueueContent();
                } else {
                    showNotification(response.data || 'Error fixing jobs', 'error');
                }
            },
            error: function() {
                showNotification('Network error', 'error');
            },
            complete: function() {
                $btn.prop('disabled', false).find('.dashicons').removeClass('spin');
            }
        });
    });
    
    // Load Diagnostic Data
    function loadDiagnostic() {
        var $content = $('#lumo-diagnostic-content');
        $content.html('<span style="color: #6B7280;">Loading diagnostic data...</span>');
        
        $.ajax({
            url: lumo_ai_translator_ajax.ajax_url,
            type: 'POST',
            data: {
                action: 'lumo_cron_diagnostic'
            },
            success: function(response) {
                if (response.success) {
                    var d = response.data;
                    var html = '<table style="width: 100%; border-collapse: collapse;">';
                    
                    // Cron Status
                    var cronStatusColor = d.cron_status === 'OK - Scheduled' ? '#10B981' : '#EF4444';
                    html += '<tr><td style="padding: 4px 8px; border-bottom: 1px solid #E5E7EB;">Cron Status</td><td style="padding: 4px 8px; border-bottom: 1px solid #E5E7EB; color: ' + cronStatusColor + '; font-weight: bold;">' + d.cron_status + '</td></tr>';
                    
                    // Next Run
                    html += '<tr><td style="padding: 4px 8px; border-bottom: 1px solid #E5E7EB;">Next Scheduled</td><td style="padding: 4px 8px; border-bottom: 1px solid #E5E7EB;">' + d.next_scheduled_human + (d.seconds_until_next ? ' (' + d.seconds_until_next + 's)' : '') + '</td></tr>';
                    
                    // WP Cron Status
                    html += '<tr><td style="padding: 4px 8px; border-bottom: 1px solid #E5E7EB;">DISABLE_WP_CRON</td><td style="padding: 4px 8px; border-bottom: 1px solid #E5E7EB;">' + (d.wp_cron_disabled ? '<span style="color: #F59E0B;">YES (using server cron)</span>' : '<span style="color: #10B981;">NO (visitor cron active)</span>') + '</td></tr>';
                    
                    // Loopback Test
                    if (d.loopback_test) {
                        var loopbackColor = d.loopback_test.success ? '#10B981' : '#EF4444';
                        html += '<tr><td style="padding: 4px 8px; border-bottom: 1px solid #E5E7EB;">Loopback Test</td><td style="padding: 4px 8px; border-bottom: 1px solid #E5E7EB; color: ' + loopbackColor + ';">' + (d.loopback_test.success ? 'OK (HTTP ' + d.loopback_test.http_code + ')' : 'FAILED: ' + (d.loopback_test.error || 'HTTP ' + d.loopback_test.http_code)) + '</td></tr>';
                    }
                    
                    // Locks
                    html += '<tr><td style="padding: 4px 8px; border-bottom: 1px solid #E5E7EB;">Processing Lock</td><td style="padding: 4px 8px; border-bottom: 1px solid #E5E7EB;">' + (d.processing_lock ? '<span style="color: #F59E0B;">LOCKED (set ' + (Date.now()/1000 - d.processing_lock).toFixed(0) + 's ago)</span>' : '<span style="color: #10B981;">Not locked</span>') + '</td></tr>';
                    html += '<tr><td style="padding: 4px 8px; border-bottom: 1px solid #E5E7EB;">AJAX Lock</td><td style="padding: 4px 8px; border-bottom: 1px solid #E5E7EB;">' + (d.ajax_lock ? '<span style="color: #F59E0B;">LOCKED</span>' : '<span style="color: #10B981;">Not locked</span>') + '</td></tr>';
                    
                    // Queue Stats
                    html += '<tr><td style="padding: 4px 8px; border-bottom: 1px solid #E5E7EB;">Queue</td><td style="padding: 4px 8px; border-bottom: 1px solid #E5E7EB;">Pending: ' + d.queue_stats.pending + ', Processing: ' + d.queue_stats.processing + ', Completed: ' + d.queue_stats.completed + ', Failed: ' + d.queue_stats.failed + '</td></tr>';
                    
                    // Server Info
                    html += '<tr><td style="padding: 4px 8px; border-bottom: 1px solid #E5E7EB;">PHP SAPI</td><td style="padding: 4px 8px; border-bottom: 1px solid #E5E7EB;">' + d.php_sapi + '</td></tr>';
                    html += '<tr><td style="padding: 4px 8px; border-bottom: 1px solid #E5E7EB;">Max Execution Time</td><td style="padding: 4px 8px; border-bottom: 1px solid #E5E7EB;">' + d.max_execution_time + 's</td></tr>';
                    
                    // Last Runs
                    if (d.last_runs && d.last_runs.length > 0) {
                        var lastRuns = d.last_runs.slice(-3).reverse();
                        html += '<tr><td style="padding: 4px 8px; border-bottom: 1px solid #E5E7EB;">Last 3 Runs</td><td style="padding: 4px 8px; border-bottom: 1px solid #E5E7EB;">';
                        lastRuns.forEach(function(run) {
                            var ago = Math.round((Date.now()/1000) - run.timestamp);
                            html += run.time + ' (' + ago + 's ago, ' + run.source + ')<br>';
                        });
                        html += '</td></tr>';
                    }
                    
                    html += '</table>';
                    $content.html(html);
                } else {
                    $content.html('<span style="color: #EF4444;">Error loading diagnostic</span>');
                }
            },
            error: function() {
                $content.html('<span style="color: #EF4444;">Network error loading diagnostic</span>');
            }
        });
    }
    
}); 