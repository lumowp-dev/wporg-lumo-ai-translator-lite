<?php
/**
 * Queue Status Tab for Lumo AI Translator
 * Modern queue management interface with live progress tracking
 * 
 * @package Lumo_AITR_Lite
 * @version 3.0.0
 */

if (!defined('ABSPATH')) {
    exit;
}

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This template is included from a class method, so its variables are function scoped.

// Ensure required classes are loaded
if (!class_exists('Lumo_AITR_Lite_Queue_Manager')) {
    require_once LUMO_AITR_LITE_PATH . 'includes/class-queue-manager.php';
}
if (!class_exists('Lumo_AITR_Lite_Job_Logger')) {
    require_once LUMO_AITR_LITE_PATH . 'includes/class-job-logger.php';
}

// Get queue statistics
$queue_manager = new Lumo_AITR_Lite_Queue_Manager('lumo_ai_translator_queue');
$stats = $queue_manager->get_queue_stats();

// Pagination logic
$items_per_page = 20;
$current_page = isset($_GET['paged']) ? max(1, intval($_GET['paged'])) : 1;
$current_status = isset($_GET['status']) && $_GET['status'] !== 'all' ? sanitize_text_field(wp_unslash($_GET['status'])) : null;

// Get filtered stats/items
if ($current_status) {
    // If filtering, we need total for THIS status, not global total
    $total_items = isset($stats[$current_status]) ? $stats[$current_status] : 0;
} else {
    $total_items = $stats['total'];
}

$total_pages = ceil($total_items / $items_per_page);
$offset = ($current_page - 1) * $items_per_page;

$queue_items = $queue_manager->get_queue_items($current_status, $items_per_page, $offset);

// Check cron status
$next_cron = wp_next_scheduled('lumo_process_translation_queue');
$wp_cron_disabled = defined('DISABLE_WP_CRON') && DISABLE_WP_CRON;
$cron_is_stale = $next_cron && $next_cron < time();

// Check for stuck jobs
global $wpdb;
$queue_table = $wpdb->prefix . 'lumo_ai_translator_queue';
$stuck_jobs = $wpdb->get_var("
    SELECT COUNT(*) 
    FROM $queue_table 
    WHERE status = 'processing' 
    AND updated_at < DATE_SUB(NOW(), INTERVAL 10 MINUTE)
");

// Determine cron status type
$cron_status = 'inactive';
if ($next_cron && !$cron_is_stale) {
    $cron_status = 'active';
} elseif ($cron_is_stale) {
    $cron_status = 'stale';
}
?>

<div class="lumo-page-header">
    <div>
        <h2 class="lumo-page-title">
        <span class="dashicons dashicons-list-view"></span>
            <?php esc_html_e('Queue Status', 'lumo-ai-translator-lite'); ?>
        </h2>
        <p class="lumo-page-description">
            <?php esc_html_e('Monitor and manage translation jobs with real-time progress tracking', 'lumo-ai-translator-lite'); ?>
        </p>
    </div>
    <!-- Auto-processing is active, manual buttons removed -->
</div>

<div class="lumo-tab-content">
        
    <!-- Queue Statistics / Tabs -->
    <div class="lumo-stats-grid">
        <a href="<?php echo esc_url(add_query_arg('status', 'all')); ?>" class="lumo-stat-card <?php echo empty($current_status) ? 'is-active' : ''; ?>" style="text-decoration: none; cursor: pointer;">
            <div class="lumo-stat-number" id="lumo-stat-total"><?php echo esc_html($stats['total']); ?></div>
            <div class="lumo-stat-label"><?php esc_html_e('Total Jobs', 'lumo-ai-translator-lite'); ?></div>
        </a>
        <a href="<?php echo esc_url(add_query_arg('status', 'pending')); ?>" class="lumo-stat-card <?php echo $current_status === 'pending' ? 'is-active' : ''; ?>" style="text-decoration: none; cursor: pointer;">
            <div class="lumo-stat-number lumo-text-warning" id="lumo-stat-pending"><?php echo esc_html($stats['pending']); ?></div>
            <div class="lumo-stat-label"><?php esc_html_e('Pending', 'lumo-ai-translator-lite'); ?></div>
        </a>
        <a href="<?php echo esc_url(add_query_arg('status', 'processing')); ?>" class="lumo-stat-card <?php echo $current_status === 'processing' ? 'is-active' : ''; ?>" style="text-decoration: none; cursor: pointer;">
            <div class="lumo-stat-number lumo-text-info" id="lumo-stat-processing"><?php echo esc_html($stats['processing']); ?></div>
            <div class="lumo-stat-label"><?php esc_html_e('Processing', 'lumo-ai-translator-lite'); ?></div>
        </a>
        <a href="<?php echo esc_url(add_query_arg('status', 'completed')); ?>" class="lumo-stat-card <?php echo $current_status === 'completed' ? 'is-active' : ''; ?>" style="text-decoration: none; cursor: pointer;">
            <div class="lumo-stat-number lumo-text-success" id="lumo-stat-completed"><?php echo esc_html($stats['completed']); ?></div>
            <div class="lumo-stat-label"><?php esc_html_e('Completed', 'lumo-ai-translator-lite'); ?></div>
        </a>
        <a href="<?php echo esc_url(add_query_arg('status', 'failed')); ?>" class="lumo-stat-card <?php echo $current_status === 'failed' ? 'is-active' : ''; ?>" style="text-decoration: none; cursor: pointer;">
            <div class="lumo-stat-number lumo-text-danger" id="lumo-stat-failed"><?php echo esc_html($stats['failed']); ?></div>
            <div class="lumo-stat-label"><?php esc_html_e('Failed', 'lumo-ai-translator-lite'); ?></div>
        </a>
    </div>
        

    <!-- Auto-refresh indicator (disabled) -->
    <div id="lumo-auto-refresh" class="lumo-auto-refresh" style="display: none;"></div>
    
    <?php if ($stats['pending'] > 0): ?>
    <!-- Auto-processing indicator -->
    <div class="lumo-auto-refresh" style="background: #D1FAE5; border-color: #6EE7B7; color: #065F46;">
        <span class="dashicons dashicons-controls-play"></span>
        <span><?php
            /* translators: %d is the number of pending jobs in the queue. */
            printf(esc_html__('Auto-Processing Active - %d pending jobs will be processed automatically', 'lumo-ai-translator-lite'), (int) $stats['pending']);
        ?></span>
    </div>
    <?php endif; ?>
    
    <!-- Pilot Controls Section (Collapsible) -->
    <?php 
    $last_runs = get_option('lumo_cron_last_runs', array());
    $last_run = !empty($last_runs) ? end($last_runs) : null;
    ?>
    <div class="lumo-card" style="margin-top: 16px; border: 1px dashed #D1D5DB;">
        <div class="lumo-card-header" id="lumo-pilot-controls-toggle" style="padding: 12px 16px; cursor: pointer; background: #F9FAFB;">
            <div style="display: flex; align-items: center; justify-content: space-between; width: 100%;">
                <div style="display: flex; align-items: center; gap: 8px;">
                    <span class="dashicons dashicons-airplane" style="color: #ec4899;"></span>
                    <span style="font-weight: 600; color: #374151;">Pilot Controls</span>
                    <span style="font-size: 12px; color: #9CA3AF; font-style: italic;">- You usually don't need these, but sometimes you do!</span>
                </div>
                <span class="dashicons dashicons-arrow-down-alt2" style="color: #9CA3AF;"></span>
            </div>
        </div>
        <div id="lumo-pilot-controls" style="display: none; padding: 16px; background: #FAFAFA;">
            <div style="display: flex; gap: 12px; flex-wrap: wrap; align-items: center;">
                <?php if ($last_run): ?>
                    <span style="font-size: 12px; color: #6B7280;">
                        <?php
                        /* translators: %s is a human readable time difference, for example "5 mins". */
                        printf(esc_html__('Last run: %s ago', 'lumo-ai-translator-lite'), esc_html(human_time_diff($last_run['timestamp'], time())));
                        ?>
                    </span>
                <?php endif; ?>
                <button type="button" id="lumo-force-cron" class="lumo-btn lumo-btn-small" style="background: #3B82F6; color: white;">
                    <span class="dashicons dashicons-controls-play"></span>
                    <?php esc_html_e('Process Now', 'lumo-ai-translator-lite'); ?>
                </button>
                <button type="button" id="lumo-direct-process" class="lumo-btn lumo-btn-small" style="background: #10B981; color: white;" title="Process one job directly (bypasses WP Cron)">
                    <span class="dashicons dashicons-superhero"></span>
                    <?php esc_html_e('Direct Process', 'lumo-ai-translator-lite'); ?>
                </button>
                <button type="button" id="lumo-fix-cron" class="lumo-btn lumo-btn-small" style="background: #F59E0B; color: white;">
                    <span class="dashicons dashicons-admin-tools"></span>
                    <?php esc_html_e('Fix Cron', 'lumo-ai-translator-lite'); ?>
                </button>
                <button type="button" id="lumo-clear-locks" class="lumo-btn lumo-btn-small" style="background: #be185d; color: white;" title="Clear all locks and reset stuck jobs">
                    <span class="dashicons dashicons-unlock"></span>
                    <?php esc_html_e('Clear Locks', 'lumo-ai-translator-lite'); ?>
                </button>
                <button type="button" id="lumo-show-diagnostic" class="lumo-btn lumo-btn-small" style="background: #6B7280; color: white;" title="Show Cron Diagnostic">
                    <span class="dashicons dashicons-info"></span>
                    <?php esc_html_e('Diagnostic', 'lumo-ai-translator-lite'); ?>
                </button>
            </div>
            
            <!-- Diagnostic Panel (hidden by default) -->
            <div id="lumo-diagnostic-panel" style="display: none; margin-top: 16px; padding: 16px; background: #F3F4F6; border-radius: 8px; font-family: monospace; font-size: 12px;">
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 12px;">
                    <strong>Cron Diagnostic</strong>
                    <button type="button" id="lumo-refresh-diagnostic" class="lumo-btn lumo-btn-small" style="background: #374151; color: white; padding: 4px 8px;">
                        <span class="dashicons dashicons-update"></span>
                    </button>
                </div>
                <div id="lumo-diagnostic-content">Loading...</div>
            </div>
        </div>
    </div>


    <!-- Queue Actions Bar -->
    <div class="lumo-card">
        <div class="lumo-card-header">
            <div class="lumo-flex lumo-justify-between lumo-items-center lumo-w-full">
                <h3 class="lumo-card-title lumo-mb-0">
                    <span class="dashicons dashicons-editor-table"></span>
                    <?php esc_html_e('Translation Jobs', 'lumo-ai-translator-lite'); ?>
                    <span class="lumo-badge"><?php echo count($queue_items); ?></span>
                </h3>
                <div class="lumo-flex lumo-gap-8">
                    <button type="button" id="lumo-stop-reset-all" class="lumo-btn lumo-btn-small lumo-btn-danger" title="<?php esc_attr_e('Stop all current jobs, clear plugin state, and start fresh', 'lumo-ai-translator-lite'); ?>">
                        <span class="dashicons dashicons-no-alt" style="color:white"></span>
                        <?php esc_html_e('Stop All & Reset', 'lumo-ai-translator-lite'); ?>
                    </button>
                    <button type="button" id="lumo-clear-completed" class="lumo-btn lumo-btn-small lumo-btn-secondary" title="<?php esc_attr_e('Clear only completed jobs', 'lumo-ai-translator-lite'); ?>">
                        <span class="dashicons dashicons-yes"></span>
                        <?php esc_html_e('Clear Completed', 'lumo-ai-translator-lite'); ?>
                    </button>
                    <button type="button" id="lumo-cancel-wpml-jobs" class="lumo-btn lumo-btn-small lumo-btn-danger" title="<?php esc_attr_e('Cancel WPML jobs and clear queue', 'lumo-ai-translator-lite'); ?>">
                        <span class="dashicons dashicons-dismiss"></span>
                        <?php esc_html_e('Cancel & Clear', 'lumo-ai-translator-lite'); ?>
                    </button>
                </div>
            </div>
        </div>
        
        <div class="lumo-card-body lumo-p-0">
            <?php if (!empty($queue_items)): ?>
                <div class="lumo-job-list" id="lumo-job-list">
                    <?php foreach ($queue_items as $item): 
                        // Get title - try multiple methods
                        $title = lumoaitr_lite_get_queue_item_title($item);
                        $progress = Lumo_AITR_Lite_Job_Logger::get_progress($item->id);
                        $logs_count = Lumo_AITR_Lite_Job_Logger::get_logs_count($item->id);
                        $status_class = 'is-' . $item->status;
                    ?>
                    <div class="lumo-job-item <?php echo esc_attr($status_class); ?> <?php echo $item->status === 'pending' ? 'is-pending' : ''; ?>" 
                         data-id="<?php echo esc_attr($item->id); ?>" 
                         data-queue-id="<?php echo esc_attr($item->id); ?>"
                         data-job-id="<?php echo esc_attr($item->job_id); ?>"
                         data-status="<?php echo esc_attr($item->status); ?>">
                        
                        <!-- Job Header (Always Visible) -->
                        <div class="lumo-job-header">
                            <span class="lumo-job-id">#<?php echo esc_html($item->id); ?></span>
                            
                            <div class="lumo-job-info">
                                <div class="lumo-job-title"><?php echo esc_html($title ?: 'Job #' . $item->job_id); ?></div>
                                <div class="lumo-job-meta">
                                    <span class="lumo-job-lang">
                                <?php echo esc_html($item->source_language); ?> → <?php echo esc_html($item->target_language); ?>
                                </span>
                                    <span>Job ID: <?php echo esc_html($item->job_id); ?></span>
                                    <span><?php 
                                        // Get WordPress timezone
                                        $wp_timezone = wp_timezone();
                                        $updated_dt = new DateTime($item->updated_at, $wp_timezone);
                                        $now_dt = new DateTime('now', $wp_timezone);
                                        $diff_seconds = $now_dt->getTimestamp() - $updated_dt->getTimestamp();
                                        
                                        if ($diff_seconds < 60) {
                                            echo 'just now';
                                        } elseif ($diff_seconds < 3600) {
                                            echo esc_html(floor($diff_seconds / 60) . ' mins ago');
                                        } elseif ($diff_seconds < 86400) {
                                            echo esc_html(floor($diff_seconds / 3600) . ' hours ago');
                                        } else {
                                            echo esc_html(floor($diff_seconds / 86400) . ' days ago');
                                        }
                                    ?></span>
                            </div>
                            </div>
                            
                            <!-- Mini Progress -->
                            <div class="lumo-job-progress-mini">
                                <div class="lumo-job-progress-bar">
                                    <div class="lumo-job-progress-fill" style="width: <?php echo esc_attr($progress['percent']); ?>%;"></div>
                                </div>
                                <span class="lumo-job-progress-text"><?php echo esc_html($progress['percent']); ?>%</span>
                            </div>
                            
                            <!-- Status Badge -->
                            <span class="lumo-job-status status-<?php echo esc_attr($item->status); ?>">
                                <?php if ($item->status === 'processing'): ?>
                                    <span class="dashicons dashicons-update lumo-spin"></span>
                            <?php endif; ?>
                                <?php echo esc_html($item->status); ?>
                            </span>
                            
                            <!-- Actions -->
                            <div class="lumo-job-actions">
                                <?php if ($item->status === 'completed'): ?>
                                <button type="button" class="lumo-btn lumo-btn-small lumo-btn-success lumo-view-translation" data-job-id="<?php echo esc_attr($item->job_id); ?>" title="View Translation">
                                    <span class="dashicons dashicons-visibility"></span>
                                </button>
                                <?php endif; ?>
                                <?php if ($item->status === 'failed'): ?>
                                <button type="button" class="lumo-btn lumo-btn-small lumo-btn-warning lumo-retry-job" data-id="<?php echo esc_attr($item->id); ?>" data-job-id="<?php echo esc_attr($item->job_id); ?>" title="Retry">
                                    <span class="dashicons dashicons-image-rotate"></span>
                                </button>
                                <?php endif; ?>
                                <button type="button" class="lumo-btn lumo-btn-small lumo-btn-danger lumo-delete-job" data-id="<?php echo esc_attr($item->id); ?>" data-job-id="<?php echo esc_attr($item->job_id); ?>" title="Delete">
                                        <span class="dashicons dashicons-trash"></span>
                                    </button>
                                </div>
                            
                            <!-- Expand Arrow -->
                            <div class="lumo-job-expand">
                                <span class="dashicons dashicons-arrow-down-alt2"></span>
                                </div>
                            </div>
                        
                        <!-- Job Details (Accordion - Hidden by default) -->
                        <div class="lumo-job-details">
                            <!-- Progress Bar -->
                            <div class="lumo-job-progress-detail">
                                <div class="lumo-progress-header">
                                    <span class="lumo-progress-label"><?php echo esc_html($progress['message']); ?></span>
                                    <span class="lumo-progress-percent"><?php echo esc_html($progress['percent']); ?>%</span>
                                </div>
                                <div class="lumo-progress-track">
                                    <div class="lumo-progress-bar-fill <?php echo $item->status === 'processing' ? 'animated' : ''; ?>" 
                                         style="width: <?php echo esc_attr($progress['percent']); ?>%;"></div>
                                </div>
                                <?php if ($progress['duration'] > 0): ?>
                                <div class="lumo-progress-status">
                                    <?php
                                    /* translators: %s is a formatted duration, for example "1m 20s". */
                                    printf(esc_html__('Duration: %s', 'lumo-ai-translator-lite'), esc_html(Lumo_AITR_Lite_Job_Logger::format_duration($progress['duration'])));
                                    ?>
                                </div>
                                <?php endif; ?>
                            </div>
                            
                            <!-- Activity Logs -->
                            <div class="lumo-job-logs" data-queue-id="<?php echo esc_attr($item->id); ?>">
                                <?php if ($logs_count > 0): ?>
                                    <div class="lumo-logs-loading">
                                        <span class="dashicons dashicons-update lumo-spin"></span>
                                        <?php esc_html_e('Loading logs...', 'lumo-ai-translator-lite'); ?>
                                    </div>
                                <?php else: ?>
                                    <div class="lumo-job-logs-empty">
                                        <span class="dashicons dashicons-info-outline"></span>
                                        <p><?php esc_html_e('No activity logs yet. Logs will appear when the job starts processing.', 'lumo-ai-translator-lite'); ?></p>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                        <?php endforeach; ?>
                </div>
                
                <!-- Pagination -->
                <?php if ($total_pages > 1): ?>
                <div class="lumo-pagination" style="display: flex; justify-content: center; align-items: center; gap: 10px; margin-top: 20px; padding: 15px; background: #fff; border-top: 1px solid #eee;">
                    <?php 
                    $page_url = add_query_arg('paged', '%#%');
                    $prev_page = $current_page - 1;
                    $next_page = $current_page + 1;
                    ?>
                    
                    <?php if ($current_page > 1): ?>
                        <a href="<?php echo esc_url(add_query_arg('paged', $prev_page)); ?>" class="lumo-btn lumo-btn-small lumo-btn-secondary">
                            <span class="dashicons dashicons-arrow-left-alt2" style="line-height: 1.5;"></span> <?php esc_html_e('Previous', 'lumo-ai-translator-lite'); ?>
                        </a>
                    <?php else: ?>
                        <button class="lumo-btn lumo-btn-small lumo-btn-disabled" disabled>
                            <span class="dashicons dashicons-arrow-left-alt2" style="line-height: 1.5;"></span> <?php esc_html_e('Previous', 'lumo-ai-translator-lite'); ?>
                        </button>
                    <?php endif; ?>
                    
                    <span class="lumo-pagination-info" style="color: #666; font-weight: 500;">
                        <?php
                        /* translators: 1: current page number, 2: total number of pages. */
                        printf(esc_html__('Page %1$d of %2$d', 'lumo-ai-translator-lite'), (int) $current_page, (int) $total_pages);
                        ?>
                    </span>
                    
                    <?php if ($current_page < $total_pages): ?>
                        <a href="<?php echo esc_url(add_query_arg('paged', $next_page)); ?>" class="lumo-btn lumo-btn-small lumo-btn-secondary">
                            <?php esc_html_e('Next', 'lumo-ai-translator-lite'); ?> <span class="dashicons dashicons-arrow-right-alt2" style="line-height: 1.5;"></span>
                        </a>
                    <?php else: ?>
                        <button class="lumo-btn lumo-btn-small lumo-btn-disabled" disabled>
                            <?php esc_html_e('Next', 'lumo-ai-translator-lite'); ?> <span class="dashicons dashicons-arrow-right-alt2" style="line-height: 1.5;"></span>
                        </button>
                    <?php endif; ?>
                </div>
                <?php endif; ?>
            <?php else: ?>
                <div class="lumo-empty-state">
                    <span class="dashicons dashicons-admin-post"></span>
                    <h3><?php esc_html_e('No jobs in queue', 'lumo-ai-translator-lite'); ?></h3>
                    <p><?php esc_html_e('Translation jobs will appear here when they are added to the queue.', 'lumo-ai-translator-lite'); ?></p>
        </div>
            <?php endif; ?>
        </div>
    </div>
</div>

