/**
 * Lumo AI Translator - Queue Tab JavaScript
 * NASA-GRADE: Live updates without page refresh
 */
jQuery(document).ready(function($) {
    if (typeof lumo_ai_translator_ajax === 'undefined' || typeof lumoQueueTab === 'undefined') {
        return;
    }

    var autoRefreshInterval = 60000;
    var isRefreshing = false;
    var consecutiveFailures = 0;
    var currentStatus = lumoQueueTab.current_status || 'all';
    var currentPage = parseInt(lumoQueueTab.current_page, 10) || 1;
    
    // NASA-GRADE: Track expanded jobs and their last log count
    var expandedJobs = {};  // { queueId: { lastLogCount: N, polling: bool } }
    var liveUpdateInterval = null;
    var systemStatusInterval = null;
    var LIVE_UPDATE_DELAY = 3000; // Poll every 3 seconds for live updates
    var SYSTEM_STATUS_DELAY = 5000; // Poll system status every 5 seconds (was 1s - too fast!)

    function escapeHtml(text) {
        var div = document.createElement('div');
        div.textContent = text == null ? '' : String(text);
        return div.innerHTML;
    }

    function showNotification(message, type) {
        var safeType = type || 'info';
        var $notification = $('<div class="lumo-notification lumo-notification-' + safeType + '">' + escapeHtml(message) + '</div>')
            .appendTo('body');

        setTimeout(function() {
            $notification.addClass('is-visible');
        }, 10);

        setTimeout(function() {
            $notification.removeClass('is-visible');
            setTimeout(function() {
                $notification.remove();
            }, 300);
        }, 5000);
    }
    
    // NASA-GRADE: Build log entry HTML (Enhanced v2)
    function buildLogEntryHtml(log) {
        var html = '<div class="lumo-log-entry type-' + escapeHtml(log.type) + '" data-log-id="' + escapeHtml(log.id || '') + '" data-log-type="' + escapeHtml(log.type) + '" data-log-step="' + escapeHtml(log.step || '') + '">';
        html += '<span class="lumo-log-icon">' + escapeHtml(log.icon) + '</span>';
        html += '<div class="lumo-log-content">';
        html += '<div class="lumo-log-message">' + escapeHtml(log.message) + '</div>';
        html += '<div class="lumo-log-meta">';
        html += '<span class="lumo-log-step">' + escapeHtml(log.step_label) + '</span>';
        if (log.progress > 0) {
            html += '<span class="lumo-log-progress">' + escapeHtml(log.progress) + '%</span>';
        }
        html += '<span class="lumo-log-duration">' + escapeHtml(log.duration_formatted) + '</span>';
        html += '<span class="lumo-log-time" title="' + escapeHtml(log.time || '') + '">' + escapeHtml(log.time_ago) + (lumoQueueTab.strings && lumoQueueTab.strings.time_ago_suffix ? ' ' + escapeHtml(lumoQueueTab.strings.time_ago_suffix) : '') + '</span>';
        html += '</div></div></div>';
        return html;
    }
    
    // Build log toolbar HTML
    function buildLogToolbarHtml(queueId) {
        var html = '<div class="lumo-log-toolbar" data-queue-id="' + escapeHtml(queueId) + '">';
        html += '<div class="lumo-log-toolbar-left">';
        html += '<select class="lumo-log-filter" title="Filter logs">';
        html += '<option value="all">All Logs</option>';
        html += '<option value="info">Info</option>';
        html += '<option value="success">Success</option>';
        html += '<option value="warning">Warning</option>';
        html += '<option value="error">Error</option>';
        html += '<option value="progress">Progress</option>';
        html += '</select>';
        html += '<span class="lumo-log-count">0 logs</span>';
        html += '</div>';
        html += '<div class="lumo-log-toolbar-right">';
        html += '<button type="button" class="lumo-log-btn lumo-log-copy" title="Copy to clipboard"><span class="dashicons dashicons-clipboard"></span></button>';
        html += '<button type="button" class="lumo-log-btn lumo-log-export" title="Export as text"><span class="dashicons dashicons-download"></span></button>';
        html += '<button type="button" class="lumo-log-btn lumo-log-clear" title="Clear logs"><span class="dashicons dashicons-trash"></span></button>';
        html += '<button type="button" class="lumo-log-btn lumo-log-refresh" title="Refresh logs"><span class="dashicons dashicons-update"></span></button>';
        html += '</div>';
        html += '</div>';
        return html;
    }
    
    // Format logs for export (plain text)
    function formatLogsForExport(logs) {
        var lines = [];
        lines.push('='.repeat(60));
        lines.push('Lumo AI TRANSLATOR - JOB LOGS');
        lines.push('Exported: ' + new Date().toISOString());
        lines.push('='.repeat(60));
        lines.push('');
        
        logs.forEach(function(log) {
            var line = '[' + (log.time || '') + '] ';
            line += log.icon + ' ';
            line += '[' + log.step_label + '] ';
            line += log.message;
            if (log.progress > 0) {
                line += ' (' + log.progress + '%)';
            }
            line += ' - ' + log.duration_formatted;
            lines.push(line);
        });
        
        lines.push('');
        lines.push('='.repeat(60));
        lines.push('Total: ' + logs.length + ' log entries');
        lines.push('='.repeat(60));
        
        return lines.join('\n');
    }
    
    // Copy logs to clipboard
    function copyLogsToClipboard(logs) {
        var text = formatLogsForExport(logs);
        
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text).then(function() {
                showNotification('Logs copied to clipboard!', 'success');
            }).catch(function() {
                fallbackCopy(text);
            });
        } else {
            fallbackCopy(text);
        }
    }
    
    function fallbackCopy(text) {
        var textarea = document.createElement('textarea');
        textarea.value = text;
        textarea.style.position = 'fixed';
        textarea.style.left = '-9999px';
        document.body.appendChild(textarea);
        textarea.select();
        try {
            document.execCommand('copy');
            showNotification('Logs copied to clipboard!', 'success');
        } catch (e) {
            showNotification('Failed to copy', 'error');
        }
        document.body.removeChild(textarea);
    }
    
    // Export logs as downloadable file
    function exportLogsAsFile(logs, queueId) {
        var text = formatLogsForExport(logs);
        var blob = new Blob([text], { type: 'text/plain' });
        var url = URL.createObjectURL(blob);
        var a = document.createElement('a');
        a.href = url;
        a.download = 'lumo-job-' + queueId + '-logs-' + new Date().toISOString().slice(0, 10) + '.txt';
        document.body.appendChild(a);
        a.click();
        document.body.removeChild(a);
        URL.revokeObjectURL(url);
        showNotification('Logs exported!', 'success');
    }
    
    // Store logs data for each queue
    var logsCache = {};
    
    // NASA-GRADE: Update progress bar for a job
    function updateJobProgress(queueId, progress) {
        var $item = $('.lumo-job-item[data-queue-id="' + queueId + '"]');
        if (!$item.length) return;
        
        // Update progress bar in header
        var $headerProgress = $item.find('.lumo-job-progress .lumo-progress-bar-fill');
        if ($headerProgress.length && progress.percent !== undefined) {
            $headerProgress.css('width', progress.percent + '%');
        }
        
        // Update detailed progress if expanded
        if ($item.hasClass('is-expanded')) {
            var $detailProgress = $item.find('.lumo-job-progress-detail');
            if ($detailProgress.length) {
                $detailProgress.find('.lumo-progress-percent').text(progress.percent + '%');
                $detailProgress.find('.lumo-progress-bar-fill').css('width', progress.percent + '%');
                if (progress.message) {
                    $detailProgress.find('.lumo-progress-label').text(progress.message);
                }
                if (progress.duration) {
                    $detailProgress.find('.lumo-progress-status').html('Duration: ' + progress.duration);
                }
            }
        }
        
        // Update status badge if changed
        if (progress.status) {
            var $badge = $item.find('.lumo-status-badge');
            $badge.removeClass('status-pending status-processing status-completed status-failed')
                  .addClass('status-' + progress.status)
                  .text(progress.status.charAt(0).toUpperCase() + progress.status.slice(1));
            
            // Update item class
            $item.removeClass('is-pending is-processing is-completed is-failed')
                 .addClass('is-' + progress.status);
            
            // Update action buttons based on new status
            updateJobActionButtons($item, progress.status);
        }
    }
    
    // Update action buttons when status changes
    function updateJobActionButtons($item, status) {
        var $actions = $item.find('.lumo-job-actions');
        if (!$actions.length) return;
        
        var queueId = $item.data('queue-id');
        var jobId = $item.find('.lumo-retry-job, .lumo-delete-job, .lumo-view-translation').first().data('job-id');
        
        // Remove old action buttons (except delete)
        $actions.find('.lumo-view-translation, .lumo-retry-job').remove();
        
        // Add new buttons based on status
        var $deleteBtn = $actions.find('.lumo-delete-job');
        
        if (status === 'completed') {
            var viewBtn = '<button type="button" class="lumo-btn lumo-btn-small lumo-btn-success lumo-view-translation" data-job-id="' + jobId + '" title="View Translation"><span class="dashicons dashicons-visibility"></span></button>';
            $deleteBtn.before(viewBtn);
        } else if (status === 'failed') {
            var retryBtn = '<button type="button" class="lumo-btn lumo-btn-small lumo-btn-warning lumo-retry-job" data-id="' + queueId + '" data-job-id="' + jobId + '" title="Retry"><span class="dashicons dashicons-image-rotate"></span></button>';
            $deleteBtn.before(retryBtn);
        }
    }
    
    // NASA-GRADE: Append new logs to container (not replace)
    function appendNewLogs($container, newLogs, existingCount) {
        if (!newLogs || newLogs.length <= existingCount) return 0;
        
        var $entries = $container.find('.lumo-log-entries');
        if (!$entries.length) {
            $entries = $container;
        }
        
        var addedCount = 0;
        for (var i = existingCount; i < newLogs.length; i++) {
            var logHtml = buildLogEntryHtml(newLogs[i]);
            $entries.append(logHtml);
            addedCount++;
            
            // Highlight new entry briefly
            $entries.find('.lumo-log-entry:last').addClass('lumo-log-new');
        }
        
        // Remove highlight after animation
        setTimeout(function() {
            $entries.find('.lumo-log-new').removeClass('lumo-log-new');
        }, 1500);
        
        // Auto-scroll to bottom
        if (addedCount > 0) {
            $entries.scrollTop($entries[0].scrollHeight);
            
            // Update log count
            var queueId = $container.data('queue-id');
            $container.find('.lumo-log-count').text(newLogs.length + ' logs');
            
            // Update cache
            if (queueId) {
                logsCache[queueId] = newLogs;
            }
        }
        
        return addedCount;
    }
    
    // NASA-GRADE: Live update for a single expanded job
    function liveUpdateJob(queueId) {
        if (!expandedJobs[queueId]) return;
        
        $.ajax({
            url: lumo_ai_translator_ajax.ajax_url,
            type: 'POST',
            data: {
                action: 'lumo_get_job_activity_logs',
                nonce: lumo_ai_translator_ajax.nonce,
                queue_id: queueId
            },
            success: function(response) {
                if (response && response.success && response.data) {
                    var $item = $('.lumo-job-item[data-queue-id="' + queueId + '"]');
                    var $logs = $item.find('.lumo-job-logs');
                    
                    // Update progress
                    if (response.data.progress) {
                        updateJobProgress(queueId, response.data.progress);
                    }
                    
                    // Append new logs
                    if (response.data.logs && response.data.logs.length > 0) {
                        var lastCount = expandedJobs[queueId].lastLogCount || 0;
                        var added = appendNewLogs($logs, response.data.logs, lastCount);
                        expandedJobs[queueId].lastLogCount = response.data.logs.length;
                    }
                }
            }
        });
    }
    
    // NASA-GRADE: Poll all expanded jobs for updates
    function pollExpandedJobs() {
        var expandedIds = Object.keys(expandedJobs);
        if (expandedIds.length === 0) return;
        
        expandedIds.forEach(function(queueId) {
            liveUpdateJob(queueId);
        });
    }
    
    // Start live update polling
    function startLiveUpdates() {
        if (liveUpdateInterval) return;
        liveUpdateInterval = setInterval(pollExpandedJobs, LIVE_UPDATE_DELAY);
    }
    
    // Stop live update polling
    function stopLiveUpdates() {
        if (liveUpdateInterval) {
            clearInterval(liveUpdateInterval);
            liveUpdateInterval = null;
        }
    }
    
    // =====================================================
    // NASA-GRADE: REAL-TIME SYSTEM STATUS MONITOR
    // Shows EXACTLY what the system is doing right now
    // =====================================================
    
    function createSystemStatusBar() {
        // Check if already exists
        if ($('#lumo-system-status-bar').length) return;
        
        var html = '<div id="lumo-system-status-bar" class="lumo-system-status">' +
            '<div class="lumo-status-indicator">' +
                '<span class="lumo-status-dot"></span>' +
                '<span class="lumo-status-text">Connecting...</span>' +
            '</div>' +
            '<div class="lumo-status-activity"></div>' +
            '<div class="lumo-status-meta">' +
                '<span class="lumo-status-pending"></span>' +
                '<span class="lumo-status-time"></span>' +
            '</div>' +
        '</div>';
        
        // Add after queue header or at top of job list
        var $header = $('.lumo-queue-header');
        if ($header.length) {
            $header.after(html);
        } else {
            $('.lumo-job-list').before(html);
        }
    }
    
    function updateSystemStatus(data) {
        var $bar = $('#lumo-system-status-bar');
        if (!$bar.length) return;
        
        var $dot = $bar.find('.lumo-status-dot');
        var $text = $bar.find('.lumo-status-text');
        var $activity = $bar.find('.lumo-status-activity');
        var $pending = $bar.find('.lumo-status-pending');
        var $time = $bar.find('.lumo-status-time');
        
        // Update status dot color
        $dot.removeClass('status-idle status-pending status-processing status-locked');
        
        if (data.status === 'processing') {
            $dot.addClass('status-processing');
            $text.text('Processing');
        } else if (data.status === 'pending') {
            $dot.addClass('status-pending');
            $text.text(data.lock_held ? 'Locked - Waiting' : 'Pending');
        } else {
            $dot.addClass('status-idle');
            $text.text('Idle');
        }
        
        // Update current activity
        $activity.text(data.current_activity || '');
        
        // Update pending count
        if (data.pending_count > 0) {
            $pending.text(data.pending_count + ' pending');
        } else {
            $pending.text('');
        }
        
        // Update time
        $time.text(data.server_time || '');
        
        // Show recent activity as tooltip or secondary line
        if (data.recent_activity && data.recent_activity.length > 0) {
            var recent = data.recent_activity[0];
            if (recent.seconds_ago < 10) {
                $activity.text(recent.message + ' (' + recent.time_ago + ')');
            }
        }
    }
    
    function pollSystemStatus() {
        $.ajax({
            url: lumo_ai_translator_ajax.ajax_url,
            type: 'POST',
            data: {
                action: 'lumo_get_system_status',
                nonce: lumo_ai_translator_ajax.nonce
            },
            success: function(response) {
                if (response && response.success && response.data) {
                    updateSystemStatus(response.data);
                }
            },
            error: function() {
                var $bar = $('#lumo-system-status-bar');
                $bar.find('.lumo-status-text').text('Connection error');
                $bar.find('.lumo-status-dot').removeClass('status-idle status-pending status-processing').addClass('status-error');
            }
        });
    }
    
    function startSystemStatusPolling() {
        if (systemStatusInterval) return;
        
        createSystemStatusBar();
        pollSystemStatus(); // Immediate first poll
        systemStatusInterval = setInterval(pollSystemStatus, SYSTEM_STATUS_DELAY);
    }
    
    function stopSystemStatusPolling() {
        if (systemStatusInterval) {
            clearInterval(systemStatusInterval);
            systemStatusInterval = null;
        }
    }
    
    // PERFORMANCE FIX: Only start system status polling if there are active jobs
    // Don't poll unnecessarily when queue is empty
    if (lumoQueueTab.has_pending_jobs || lumoQueueTab.has_processing_jobs) {
        startSystemStatusPolling();
    }

    // Toggle job accordion - NASA-GRADE: Track expanded state
    $(document).on('click', '.lumo-job-header', function(e) {
        if ($(e.target).closest('.lumo-job-actions, .lumo-btn, button, a').length) {
            return;
        }

        var $item = $(this).closest('.lumo-job-item');
        var wasExpanded = $item.hasClass('is-expanded');
        var queueId = $item.data('queue-id') || $item.find('.lumo-job-logs').data('queue-id');
        
        $item.toggleClass('is-expanded');

        if (!wasExpanded) {
            // Expanding - track and load logs
            expandedJobs[queueId] = { lastLogCount: 0, polling: true };
            
            var $logs = $item.find('.lumo-job-logs');
            loadJobLogs(queueId, $logs);
            
            // Start polling if not already running
            startLiveUpdates();
        } else {
            // Collapsing - stop tracking
            delete expandedJobs[queueId];
            
            // Stop polling if no more expanded jobs
            if (Object.keys(expandedJobs).length === 0) {
                stopLiveUpdates();
            }
        }
    });

    function loadJobLogs(queueId, $container) {
        // Show loading state
        $container.html('<div class="lumo-logs-loading"><span class="dashicons dashicons-update lumo-spin"></span> Loading logs...</div>');
        
        $.ajax({
            url: lumo_ai_translator_ajax.ajax_url,
            type: 'POST',
            data: {
                action: 'lumo_get_job_activity_logs',
                nonce: lumo_ai_translator_ajax.nonce,
                queue_id: queueId,
                limit: 500 // Get more logs
            },
            success: function(response) {
                if (response && response.success && response.data && response.data.logs && response.data.logs.length > 0) {
                    // Store logs in cache
                    logsCache[queueId] = response.data.logs;
                    
                    // Build HTML with toolbar
                    var html = buildLogToolbarHtml(queueId);
                    html += '<div class="lumo-log-entries">';
                    response.data.logs.forEach(function(log) {
                        html += buildLogEntryHtml(log);
                    });
                    html += '</div>';
                    
                    $container.html(html);
                    
                    // Update log count
                    $container.find('.lumo-log-count').text(response.data.logs.length + ' logs');
                    
                    // NASA-GRADE: Track log count for live updates
                    if (expandedJobs[queueId]) {
                        expandedJobs[queueId].lastLogCount = response.data.logs.length;
                    }
                    
                    // Update progress if available
                    if (response.data.progress) {
                        updateJobProgress(queueId, response.data.progress);
                    }
                    
                    // Auto-scroll to bottom
                    var $entries = $container.find('.lumo-log-entries');
                    if ($entries.length) {
                        $entries.scrollTop($entries[0].scrollHeight);
                    }
                } else {
                    logsCache[queueId] = [];
                    var emptyText = (lumoQueueTab.strings && lumoQueueTab.strings.no_activity_logs) ? lumoQueueTab.strings.no_activity_logs : 'No activity logs yet.';
                    $container.html('<div class="lumo-job-logs-empty"><span class="dashicons dashicons-info-outline"></span><p>' + escapeHtml(emptyText) + '</p></div>');
                    
                    if (expandedJobs[queueId]) {
                        expandedJobs[queueId].lastLogCount = 0;
                    }
                }
            },
            error: function() {
                var errorText = (lumoQueueTab.strings && lumoQueueTab.strings.failed_to_load_logs) ? lumoQueueTab.strings.failed_to_load_logs : 'Failed to load logs.';
                $container.html('<div class="lumo-job-logs-empty"><span class="dashicons dashicons-warning"></span><p>' + escapeHtml(errorText) + '</p></div>');
            }
        });
    }
    
    // Log toolbar event handlers
    $(document).on('change', '.lumo-log-filter', function() {
        var filterValue = $(this).val();
        var $container = $(this).closest('.lumo-job-logs');
        var $entries = $container.find('.lumo-log-entry');
        
        if (filterValue === 'all') {
            $entries.show();
        } else {
            $entries.hide();
            $entries.filter('[data-log-type="' + filterValue + '"]').show();
        }
        
        // Update visible count
        var visibleCount = $entries.filter(':visible').length;
        $container.find('.lumo-log-count').text(visibleCount + ' logs');
    });
    
    $(document).on('click', '.lumo-log-copy', function(e) {
        e.stopPropagation();
        var queueId = $(this).closest('.lumo-log-toolbar').data('queue-id');
        var logs = logsCache[queueId] || [];
        if (logs.length > 0) {
            copyLogsToClipboard(logs);
        } else {
            showNotification('No logs to copy', 'warning');
        }
    });
    
    $(document).on('click', '.lumo-log-export', function(e) {
        e.stopPropagation();
        var queueId = $(this).closest('.lumo-log-toolbar').data('queue-id');
        var logs = logsCache[queueId] || [];
        if (logs.length > 0) {
            exportLogsAsFile(logs, queueId);
        } else {
            showNotification('No logs to export', 'warning');
        }
    });
    
    $(document).on('click', '.lumo-log-refresh', function(e) {
        e.stopPropagation();
        var queueId = $(this).closest('.lumo-log-toolbar').data('queue-id');
        var $container = $(this).closest('.lumo-job-logs');
        loadJobLogs(queueId, $container);
    });
    
    $(document).on('click', '.lumo-log-clear', function(e) {
        e.stopPropagation();
        if (!confirm('Clear all logs for this job?')) return;
        
        var $btn = $(this);
        var queueId = $btn.closest('.lumo-log-toolbar').data('queue-id');
        var $container = $btn.closest('.lumo-job-logs');
        
        $.ajax({
            url: lumo_ai_translator_ajax.ajax_url,
            type: 'POST',
            data: {
                action: 'lumo_clear_job_logs',
                nonce: lumo_ai_translator_ajax.nonce,
                queue_id: queueId
            },
            success: function(response) {
                if (response.success) {
                    logsCache[queueId] = [];
                    $container.find('.lumo-log-entries').html('');
                    $container.find('.lumo-log-count').text('0 logs');
                    showNotification('Logs cleared', 'success');
                } else {
                    showNotification('Failed to clear logs', 'error');
                }
            }
        });
    });

    function updateQueueUI(data) {
        if (!data) return;

        // Update stats cards
        if (data.stats) {
            $('.lumo-stat-card').each(function() {
                var href = $(this).attr('href') || '';
                var stat = 'total';
                if (href.indexOf('status=pending') > -1) stat = 'pending';
                else if (href.indexOf('status=processing') > -1) stat = 'processing';
                else if (href.indexOf('status=completed') > -1) stat = 'completed';
                else if (href.indexOf('status=failed') > -1) stat = 'failed';

                var $num = $(this).find('.lumo-stat-number');
                var newVal = data.stats[stat];
                if (typeof newVal !== 'undefined' && $num.length) {
                    $num.text(newVal);
                }
            });
        }

        // Update last run time (best-effort)
        if (data.last_run_ago) {
            var $lastRun = $('[data-lumo-last-run]');
            if ($lastRun.length) {
                $lastRun.text(data.last_run_ago);
            }
        }

        // Update jobs
        if (Array.isArray(data.jobs)) {
            data.jobs.forEach(function(job) {
                var $item = $('.lumo-job-item[data-id="' + job.id + '"]');
                if (!$item.length) return;

                // Status
                if (job.status) {
                    $item.removeClass('is-pending is-processing is-completed is-failed')
                        .addClass('is-' + job.status);
                    $item.data('status', job.status);

                    var $badge = $item.find('.lumo-job-status');
                    if ($badge.length) {
                        $badge.removeClass('status-pending status-processing status-completed status-failed')
                            .addClass('status-' + job.status);

                        if (job.status === 'processing') {
                            $badge.html('<span class="dashicons dashicons-update lumo-spin"></span> ' + escapeHtml(job.status));
                        } else {
                            $badge.text(job.status);
                        }
                    }
                    
                    // Update action buttons
                    updateJobActionButtons($item, job.status);
                }

                // Progress
                if (job.progress && typeof job.progress.percent !== 'undefined') {
                    var percent = parseInt(job.progress.percent, 10) || 0;
                    $item.find('.lumo-job-progress-fill').css('width', percent + '%');
                    $item.find('.lumo-job-progress-text').text(percent + '%');
                    $item.find('.lumo-progress-percent').text(percent + '%');
                    $item.find('.lumo-progress-bar-fill').css('width', percent + '%');
                }
                if (job.progress && job.progress.message) {
                    $item.find('.lumo-progress-label').text(job.progress.message);
                }

                // Time ago
                if (job.time_ago) {
                    $item.find('.lumo-job-meta span:last').text(job.time_ago);
                }
            });
        }
    }

    function refreshQueueData() {
        if (isRefreshing) return;
        if (document.hidden) return;

        isRefreshing = true;
        $.ajax({
            url: lumo_ai_translator_ajax.ajax_url,
            type: 'POST',
            data: {
                action: 'lumo_refresh_queue_data',
                nonce: lumo_ai_translator_ajax.nonce,
                status: currentStatus,
                page: currentPage
            },
            success: function(response) {
                if (response && response.success && response.data) {
                    consecutiveFailures = 0;
                    updateQueueUI(response.data);
                } else {
                    consecutiveFailures++;
                }
            },
            error: function() {
                consecutiveFailures++;
            },
            complete: function() {
                isRefreshing = false;
                // If repeated failures, stop refreshing to avoid loops
                if (consecutiveFailures >= 3) {
                    // Last resort: do nothing further (silent for production)
                }
            }
        });
    }

    function ajaxButton($btn, options) {
        var originalHtml = $btn.html();
        $btn.prop('disabled', true);
        if (options && options.loadingHtml) {
            $btn.html(options.loadingHtml);
        }

        $.ajax({
            url: lumo_ai_translator_ajax.ajax_url,
            type: 'POST',
            timeout: options && options.timeout ? options.timeout : 0,
            data: options && options.data ? options.data : {},
            success: function(response) {
                if (options && options.onSuccess) {
                    options.onSuccess(response);
                }
            },
            error: function(xhr, status, error) {
                if (options && options.onError) {
                    options.onError(xhr, status, error);
                }
            },
            complete: function() {
                $btn.prop('disabled', false).html(originalHtml);
                if (options && options.onComplete) {
                    options.onComplete();
                }
            }
        });
    }

    // Process Queue
    $(document).on('click', '#lumo-process-queue', function() {
        ajaxButton($(this), {
            loadingHtml: '<span class="dashicons dashicons-update lumo-spin"></span> ' + (lumo_ai_translator_ajax.strings && lumo_ai_translator_ajax.strings.processing ? lumo_ai_translator_ajax.strings.processing : 'Processing...'),
            data: { action: 'lumo_manual_process_queue', nonce: lumo_ai_translator_ajax.nonce },
            onSuccess: function(response) {
                if (response.success) {
                    showNotification(response.data && response.data.message ? response.data.message : 'OK', 'success');
                } else {
                    showNotification('Error: ' + (response.data || 'Unknown error'), 'error');
                }
            },
            onError: function() {
                showNotification('Network error', 'error');
            }
        });
    });

    // Force process (cron)
    $(document).on('click', '#lumo-force-cron, #lumo-force-process', function() {
        ajaxButton($(this), {
            loadingHtml: '<span class="dashicons dashicons-update lumo-spin"></span> ' + (lumoQueueTab.strings && lumoQueueTab.strings.running ? lumoQueueTab.strings.running : 'Running...'),
            timeout: 60000,
            data: { action: 'lumo_force_process_queue', nonce: lumo_ai_translator_ajax.nonce },
            onSuccess: function(response) {
                if (response.success) {
                    showNotification(response.data && response.data.message ? response.data.message : 'OK', 'success');
                    setTimeout(function() { window.location.reload(); }, 3000);
                } else {
                    showNotification('Error: ' + (response.data || 'Unknown error'), 'error');
                }
            },
            onError: function() {
                showNotification('Network error or timeout', 'error');
            }
        });
    });

    // Fix cron
    $(document).on('click', '#lumo-fix-cron', function() {
        ajaxButton($(this), {
            loadingHtml: '<span class="dashicons dashicons-update lumo-spin"></span> ' + (lumo_ai_translator_ajax.strings && lumo_ai_translator_ajax.strings.fixing ? lumo_ai_translator_ajax.strings.fixing : 'Fixing...'),
            data: { action: 'lumo_fix_cron', nonce: lumo_ai_translator_ajax.nonce },
            onSuccess: function(response) {
                if (response.success) {
                    showNotification(response.data && response.data.message ? response.data.message : 'OK', 'success');
                    setTimeout(function() { window.location.reload(); }, 2000);
                } else {
                    showNotification('Error: ' + (response.data || 'Unknown error'), 'error');
                }
            },
            onError: function() {
                showNotification('Network error', 'error');
            }
        });
    });

    // Clear all locks
    $(document).on('click', '#lumo-clear-locks', function() {
        ajaxButton($(this), {
            loadingHtml: '<span class="dashicons dashicons-update lumo-spin"></span> Clearing...',
            data: { action: 'lumo_clear_locks', nonce: lumo_ai_translator_ajax.nonce },
            onSuccess: function(response) {
                if (response.success) {
                    showNotification(response.data && response.data.message ? response.data.message : 'Locks cleared!', 'success');
                    setTimeout(function() { window.location.reload(); }, 2000);
                } else {
                    showNotification('Error: ' + (response.data || 'Unknown error'), 'error');
                }
            },
            onError: function() {
                showNotification('Network error', 'error');
            }
        });
    });

    // Reset stale jobs
    $(document).on('click', '#lumo-reset-stale-jobs', function() {
        var confirmText = (lumoQueueTab.strings && lumoQueueTab.strings.confirm_reset_stuck) ? lumoQueueTab.strings.confirm_reset_stuck : 'This will reset all stuck jobs. Continue?';
        if (!confirm(confirmText)) return;

        ajaxButton($(this), {
            loadingHtml: '<span class="dashicons dashicons-update lumo-spin"></span>',
            data: { action: 'lumo_reset_stale_jobs', nonce: lumo_ai_translator_ajax.nonce },
            onSuccess: function(response) {
                if (response.success) {
                    showNotification(response.data && response.data.message ? response.data.message : 'OK', 'success');
                    setTimeout(function() { window.location.reload(); }, 2000);
                } else {
                    showNotification('Error: ' + (response.data || 'Unknown error'), 'error');
                }
            }
        });
    });

    // Delete job
    $(document).on('click', '.lumo-delete-job', function(e) {
        e.stopPropagation();
        var confirmText = (lumoQueueTab.strings && lumoQueueTab.strings.confirm_delete_job) ? lumoQueueTab.strings.confirm_delete_job : 'Delete this job?';
        if (!confirm(confirmText)) return;

        var $btn = $(this);
        var queueId = $btn.data('id');
        var jobId = $btn.data('job-id');
        var $item = $btn.closest('.lumo-job-item');

        $.ajax({
            url: lumo_ai_translator_ajax.ajax_url,
            type: 'POST',
            data: {
                action: 'lumo_delete_queue_item',
                nonce: lumo_ai_translator_ajax.nonce,
                queue_id: queueId,
                job_id: jobId,
                id: queueId
            },
            success: function(response) {
                if (response.success) {
                    $item.slideUp(300, function() { $(this).remove(); });
                    showNotification('Job deleted', 'success');
                } else {
                    showNotification('Error: ' + (response.data || 'Unknown error'), 'error');
                }
            },
            error: function(xhr, status, error) {
                showNotification('AJAX error: ' + error, 'error');
            }
        });
    });

    // View translation
    $(document).on('click', '.lumo-view-translation', function(e) {
        e.stopPropagation();
        var $btn = $(this);
        var jobId = $btn.data('job-id');
        $btn.prop('disabled', true);

        if (!jobId) {
            showNotification('Missing job ID', 'error');
            $btn.prop('disabled', false);
            return;
        }

        // Popup-blocker safe: open the tab/window synchronously on click,
        // then redirect it once we have the translated URL.
        var popup = null;
        try {
            popup = window.open('about:blank', '_blank');
        } catch (err) {
            popup = null;
        }

        $.ajax({
            url: lumo_ai_translator_ajax.ajax_url,
            type: 'POST',
            data: { action: 'lumo_get_translated_post', nonce: lumo_ai_translator_ajax.nonce, job_id: jobId },
            success: function(response) {
                if (response.success && response.data && response.data.url) {
                    if (popup && !popup.closed) {
                        popup.location.href = response.data.url;
                        popup.focus();
                    } else {
                        window.location.href = response.data.url;
                    }
                } else {
                    showNotification('Post not found', 'error');
                    if (popup && !popup.closed) {
                        popup.close();
                    }
                }
            },
            error: function() {
                showNotification('Network error', 'error');
                if (popup && !popup.closed) {
                    popup.close();
                }
            },
            complete: function() {
                $btn.prop('disabled', false);
            }
        });
    });

    // Retry single job
    $(document).on('click', '.lumo-retry-job', function(e) {
        e.stopPropagation();
        var $btn = $(this);
        var queueId = $btn.data('id');

        $btn.prop('disabled', true).html('<span class="dashicons dashicons-update lumo-spin"></span>');
        $.ajax({
            url: lumo_ai_translator_ajax.ajax_url,
            type: 'POST',
            data: { action: 'lumo_reset_job', nonce: lumo_ai_translator_ajax.nonce, queue_id: queueId },
            success: function(response) {
                if (response.success) {
                    window.location.reload();
                } else {
                    showNotification('Error: ' + (response.data || 'Unknown error'), 'error');
                    $btn.prop('disabled', false).html('<span class="dashicons dashicons-image-rotate"></span>');
                }
            },
            error: function() {
                $btn.prop('disabled', false).html('<span class="dashicons dashicons-image-rotate"></span>');
            }
        });
    });
    
    // Clear completed - handled by inline script in admin-tab-queue.php as primary handler

    // Retry failed
    $(document).on('click', '#lumo-retry-failed', function(e) {
        e.preventDefault();
        e.stopPropagation();
        var confirmText = (lumoQueueTab.strings && lumoQueueTab.strings.confirm_retry_failed) ? lumoQueueTab.strings.confirm_retry_failed : 'Retry all failed jobs?';
        if (!confirm(confirmText)) return;

        ajaxButton($(this), {
            loadingHtml: '<span class="dashicons dashicons-update lumo-spin"></span> Retrying...',
            data: { action: 'lumo_retry_failed_jobs', nonce: lumo_ai_translator_ajax.nonce },
            onSuccess: function(response) {
                if (response.success) {
                    showNotification(response.data && response.data.message ? response.data.message : 'OK', 'success');
                    setTimeout(function() { window.location.reload(); }, 1500);
                } else {
                    showNotification('Error: ' + (response.data || 'Unknown error'), 'error');
                }
            },
            onError: function(xhr, status, error) {
                showNotification('AJAX error: ' + (error || status || 'Unknown error'), 'error');
            }
        });
    });

    // Cancel WPML jobs, Stop & Reset, Clear all - handled by inline script in admin-tab-queue.php

    // NASA-GRADE AUTO-PROCESSOR: Continuous processing while page is open
    var autoProcessorRunning = false;
    var autoProcessorEnabled = true;
    var processedCount = 0;
    
    function runAutoProcessor() {
        if (!autoProcessorEnabled || autoProcessorRunning) return;
        
        autoProcessorRunning = true;
        
        $.ajax({
            url: lumo_ai_translator_ajax.ajax_url,
            type: 'POST',
            timeout: 300000, // 5 minutes for large chunks
            data: { action: 'lumo_auto_process_next', nonce: lumo_ai_translator_ajax.nonce },
            success: function(response) {
                if (response.success && response.data) {
                    var data = response.data;
                    var status = data.status || 'unknown';
                    
                    // Update UI based on status
                    if (status === 'completed') {
                        processedCount++;
                        showNotification(data.message, 'success');
                        // Refresh queue display
                        refreshQueueData();
                    } else if (status === 'partial') {
                        showNotification(data.message, 'info');
                        // Continue immediately for partial progress
                        setTimeout(runAutoProcessor, 500);
                        return;
                    } else if (status === 'retry') {
                        showNotification(data.message, 'warning');
                    } else if (status === 'empty') {
                        // No more jobs
                        if (processedCount > 0) {
                            showNotification('All jobs processed! (' + processedCount + ' completed)', 'success');
                        }
                        autoProcessorEnabled = false;
                        return;
                    } else if (status === 'locked') {
                        // Another process running, wait and retry
                        setTimeout(runAutoProcessor, 2000);
                        return;
                    }
                    
                    // Continue processing if there are more pending jobs
                    if (data.pending > 0) {
                        setTimeout(runAutoProcessor, 1000); // 1 second delay
                    } else {
                        autoProcessorEnabled = false;
                        showNotification('Queue empty!', 'success');
                        refreshQueueData();
                    }
                }
            },
            error: function(xhr, status, error) {
                console.error('Auto-processor error:', error);
                // Retry after error
                setTimeout(runAutoProcessor, 5000);
            },
            complete: function() {
                autoProcessorRunning = false;
            }
        });
    }
    
    // Start auto-processor if there are pending jobs
    if (lumoQueueTab.has_pending_jobs) {
        showNotification('Auto-processor starting...', 'info');
        setTimeout(runAutoProcessor, 1000);
    }

    // Safe auto refresh every 60 seconds (AJAX, no full reload)
    setInterval(refreshQueueData, autoRefreshInterval);

});

