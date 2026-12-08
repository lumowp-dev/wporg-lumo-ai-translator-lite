<?php
/**
 * Queue Status Content (Ajax)
 * Separate file for Queue Status tab content
 */

if (!defined('ABSPATH')) {
    exit;
}

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This template is included from a class method, so its variables are function scoped.

// Get queue statistics
$ai_processor = new Lumo_AITR_Lite_Processor();
$queue_stats = $ai_processor->get_translation_stats();

?>

<div class="lumo-queue-info">
    <p><strong><?php esc_html_e('Note:', 'lumo-ai-translator-lite'); ?></strong> <?php esc_html_e('To view completed translations, click the View button or go to WPML.', 'lumo-ai-translator-lite'); ?></p>
    <p><strong><?php esc_html_e('Refresh:', 'lumo-ai-translator-lite'); ?></strong> <?php esc_html_e('The Refresh Queue button updates the queue without reloading the page.', 'lumo-ai-translator-lite'); ?></p>
    <p><strong><?php esc_html_e('Quick process:', 'lumo-ai-translator-lite'); ?></strong> <?php esc_html_e('The Process Now button starts translation immediately.', 'lumo-ai-translator-lite'); ?></p>
</div>

<div class="lumo-queue-actions">
    <button type="button" class="lumo-btn primary" id="process-queue-btn">
        <?php esc_html_e('Process Queue Now', 'lumo-ai-translator-lite'); ?>
    </button>
    <button type="button" class="lumo-btn secondary" id="refresh-queue-btn">
        <?php esc_html_e('Refresh Queue', 'lumo-ai-translator-lite'); ?>
    </button>
    <button type="button" class="lumo-btn secondary" id="retry-failed-btn">
        <?php esc_html_e('Retry Failed Items', 'lumo-ai-translator-lite'); ?>
    </button>
    <button type="button" class="lumo-btn secondary" id="clean-completed-btn">
        <?php esc_html_e('Clean Completed Items', 'lumo-ai-translator-lite'); ?>
    </button>
    <input type="text" id="queue-search" placeholder="<?php esc_attr_e('Search queue...', 'lumo-ai-translator-lite'); ?>" />
    <button type="button" class="lumo-btn secondary" id="export-queue-btn">
        <?php esc_html_e('Export CSV', 'lumo-ai-translator-lite'); ?>
    </button>
    <label>
        <input type="checkbox" id="auto-refresh-queue" checked> 
        <?php esc_html_e('Auto Refresh (5s)', 'lumo-ai-translator-lite'); ?>
    </label>
</div>

<div class="lumo-queue-stats-summary">
    <div class="lumo-stats-mini-grid">
        <?php if ($queue_stats): ?>
            <?php foreach ($queue_stats as $stat): ?>
                <div class="lumo-stat-mini-card">
                    <h4><?php echo esc_html(ucfirst($stat->status)); ?></h4>
                    <span class="stat-mini-number"><?php echo esc_html($stat->count); ?></span>
                </div>
            <?php endforeach; ?>
        <?php else: ?>
            <div class="lumo-stat-mini-card">
                <h4>No Data</h4>
                <span class="stat-mini-number">0</span>
            </div>
        <?php endif; ?>
    </div>
</div>

<div class="lumo-queue-stats" id="queue-table-container">
    <div class="lumo-loading" id="queue-loading" style="display: none;">
        <p><?php esc_html_e('Loading queue...', 'lumo-ai-translator-lite'); ?></p>
    </div>
    
    <?php if ($queue_stats): ?>
        <table class="lumo-queue-table" id="queue-table">
            <thead>
                <tr>
                    <th><?php esc_html_e('ID', 'lumo-ai-translator-lite'); ?></th>
                    <th><?php esc_html_e('Job ID', 'lumo-ai-translator-lite'); ?></th>
                    <th><?php esc_html_e('Status', 'lumo-ai-translator-lite'); ?></th>
                    <th><?php esc_html_e('Priority', 'lumo-ai-translator-lite'); ?></th>
                    <th><?php esc_html_e('Languages', 'lumo-ai-translator-lite'); ?></th>
                    <th><?php esc_html_e('Attempts', 'lumo-ai-translator-lite'); ?></th>
                    <th><?php esc_html_e('Created', 'lumo-ai-translator-lite'); ?></th>
                    <th><?php esc_html_e('Error', 'lumo-ai-translator-lite'); ?></th>
                    <th><?php esc_html_e('Actions', 'lumo-ai-translator-lite'); ?></th>
                </tr>
            </thead>
            <tbody id="queue-table-body">
                <?php 
                if (!class_exists('Lumo_AITR_Lite_Queue_Manager')) {
                    require_once LUMO_AITR_LITE_PATH . 'includes/class-queue-manager.php';
                }
                $queue_manager = new Lumo_AITR_Lite_Queue_Manager('lumo_ai_translator_queue');
                $queue_items = $queue_manager->get_queue_items(null, 100, 0);
                
                if ($queue_items): 
                    foreach ($queue_items as $item): 
                ?>
                    <tr data-job-id="<?php echo esc_attr($item->job_id); ?>" data-status="<?php echo esc_attr($item->status); ?>">
                        <td><?php echo esc_html($item->id); ?></td>
                        <td><?php echo esc_html($item->job_id); ?></td>
                        <td><span class="status <?php echo esc_attr($item->status); ?>"><?php echo esc_html(ucfirst($item->status)); ?></span></td>
                        <td>
                            <select class="priority-select" data-job-id="<?php echo esc_attr($item->job_id); ?>">
                                <option value="1" <?php selected($item->priority, 1); ?>><?php esc_html_e('High (1)', 'lumo-ai-translator-lite'); ?></option>
                                <option value="2" <?php selected($item->priority, 2); ?>><?php esc_html_e('Medium+ (2)', 'lumo-ai-translator-lite'); ?></option>
                                <option value="3" <?php selected($item->priority, 3); ?>><?php esc_html_e('Medium (3)', 'lumo-ai-translator-lite'); ?></option>
                                <option value="4" <?php selected($item->priority, 4); ?>><?php esc_html_e('Low+ (4)', 'lumo-ai-translator-lite'); ?></option>
                                <option value="5" <?php selected($item->priority, 5); ?>><?php esc_html_e('Normal (5)', 'lumo-ai-translator-lite'); ?></option>
                                <option value="6" <?php selected($item->priority, 6); ?>><?php esc_html_e('Low (6)', 'lumo-ai-translator-lite'); ?></option>
                            </select>
                        </td>
                        <td><?php echo esc_html($item->source_language . ' → ' . $item->target_language); ?></td>
                        <td><?php echo esc_html($item->attempts . '/' . $item->max_attempts); ?></td>
                        <td><?php echo esc_html(date_i18n(get_option('date_format') . ' ' . get_option('time_format'), strtotime($item->created_at))); ?></td>
                        <td>
                            <?php if ($item->error_message): ?>
                                <span class="error-message lumo-error-message" data-error-message="<?php echo esc_attr($item->error_message); ?>" style="cursor: pointer; color: #d63384; text-decoration: underline;">
                                    <?php esc_html_e('Error (click)', 'lumo-ai-translator-lite'); ?>
                                </span>
                            <?php else: ?>
                                -
                            <?php endif; ?>
                        </td>
                        <td class="actions-cell">
                            <!-- Process Now Button for ALL jobs -->
                            <button type="button" class="lumo-btn small process-now" data-job-id="<?php echo esc_attr($item->job_id); ?>">
                                <?php esc_html_e('Process Now', 'lumo-ai-translator-lite'); ?>
                            </button>
                            
                            <?php if ($item->status == 'pending'): ?>
                                <button type="button" class="lumo-btn small priority-update" data-job-id="<?php echo esc_attr($item->job_id); ?>">
                                    <?php esc_html_e('Update', 'lumo-ai-translator-lite'); ?>
                                </button>
                            <?php endif; ?>
                            
                            <?php if ($item->status == 'failed'): ?>
                                <button type="button" class="lumo-btn small retry-single" data-job-id="<?php echo esc_attr($item->job_id); ?>">
                                    <?php esc_html_e('Retry', 'lumo-ai-translator-lite'); ?>
                                </button>
                                <button type="button" class="lumo-btn small reset-single" data-job-id="<?php echo esc_attr($item->job_id); ?>">
                                    <?php esc_html_e('Reset', 'lumo-ai-translator-lite'); ?>
                                </button>
                            <?php endif; ?>
                            
                            <?php if ($item->status == 'completed'): ?>
                                <a href="<?php echo esc_url(admin_url('admin.php?page=tm/menu/main.php&sm=jobs&job_id=' . $item->job_id)); ?>" class="lumo-btn small" target="_blank">
                                    <?php esc_html_e('View', 'lumo-ai-translator-lite'); ?>
                                </a>
                            <?php endif; ?>
                            
                            <a href="<?php echo esc_url(admin_url('admin.php?page=tm/menu/main.php&sm=jobs')); ?>" class="lumo-btn small" target="_blank">
                                <?php esc_html_e('WPML', 'lumo-ai-translator-lite'); ?>
                            </a>
                        </td>
                    </tr>
                <?php 
                    endforeach;
                else: 
                ?>
                    <tr>
                        <td colspan="9" style="text-align: center;"><?php esc_html_e('No queue items found.', 'lumo-ai-translator-lite'); ?></td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>
    <?php else: ?>
        <p><?php esc_html_e('No queue items found.', 'lumo-ai-translator-lite'); ?></p>
    <?php endif; ?>
</div> 