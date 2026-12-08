<?php
/**
 * Statistics Tab for Lumo AI Translator
 * Analytics and metrics dashboard
 * 
 * @package Lumo_AITR_Lite
 * @version 2.1.0
 */

if (!defined('ABSPATH')) {
    exit;
}

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This template is included from a class method, so its variables are function scoped.

// Get statistics - PERFORMANCE FIX: Optimized queries
global $wpdb;
$queue_table = $wpdb->prefix . 'lumo_ai_translator_queue';
$chunks_table = $wpdb->prefix . 'lumo_ai_translator_chunks';

// Queue stats - SINGLE query with GROUP BY
$queue_stats = $wpdb->get_results(
    "SELECT status, COUNT(*) as count FROM $queue_table GROUP BY status",
    OBJECT_K
);

$total_jobs = 0;
$completed_jobs = 0;
$failed_jobs = 0;
$pending_jobs = 0;

foreach ($queue_stats as $status => $data) {
    $count = (int) $data->count;
    $total_jobs += $count;
    switch ($status) {
        case 'completed': $completed_jobs = $count; break;
        case 'failed': $failed_jobs = $count; break;
        case 'pending': $pending_jobs = $count; break;
    }
}

// Calculate success rate
$success_rate = ($total_jobs > 0) ? round(($completed_jobs / $total_jobs) * 100, 1) : 0;

// Chunks stats - SINGLE query with GROUP BY
$chunks_stats = $wpdb->get_results(
    "SELECT status, COUNT(*) as count FROM $chunks_table GROUP BY status",
    OBJECT_K
);

$total_chunks = 0;
$completed_chunks = 0;
foreach ($chunks_stats as $status => $data) {
    $count = (int) $data->count;
    $total_chunks += $count;
    if ($status === 'completed') {
        $completed_chunks = $count;
    }
}

// Recent activity (last 30 days)
$recent_jobs = $wpdb->get_var("SELECT COUNT(*) FROM $queue_table WHERE created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)");

// Language pairs statistics
$language_pairs = $wpdb->get_results("
    SELECT 
        CONCAT(source_language, ' → ', target_language) as pair,
        COUNT(*) as count,
        status
    FROM $queue_table
    GROUP BY source_language, target_language, status
    ORDER BY count DESC
    LIMIT 10
");

// Status distribution over time (last 7 days)
$daily_stats = $wpdb->get_results("
    SELECT 
        DATE(created_at) as date,
        status,
        COUNT(*) as count
    FROM $queue_table
    WHERE created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)
    GROUP BY DATE(created_at), status
    ORDER BY date DESC
");

?>

<div class="lumo-page-header">
    <div>
        <h2 class="lumo-page-title">
            <span class="dashicons dashicons-chart-area"></span>
            <?php esc_html_e('Statistics & Analytics', 'lumo-ai-translator-lite'); ?>
        </h2>
        <p class="lumo-page-description"><?php esc_html_e('Translation metrics and performance insights', 'lumo-ai-translator-lite'); ?></p>
    </div>
</div>

<div class="lumo-tab-content">
    
    <!-- Key Metrics -->
    <div class="lumo-stats-grid" style="grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); margin-bottom: 32px;">
        <div class="lumo-stat-card" style="background: linear-gradient(135deg, #fdf2f8 0%, #fce7f3 100%); border-color: #fbcfe8;">
            <div class="lumo-stat-number" style="color: var(--lumo-primary);"><?php echo esc_html($total_jobs); ?></div>
            <div class="lumo-stat-label"><?php esc_html_e('Total Jobs', 'lumo-ai-translator-lite'); ?></div>
        </div>
        <div class="lumo-stat-card" style="background: linear-gradient(135deg, #D1FAE5 0%, #A7F3D0 100%); border-color: #6EE7B7;">
            <div class="lumo-stat-number" style="color: #065F46;"><?php echo esc_html($completed_jobs); ?></div>
            <div class="lumo-stat-label"><?php esc_html_e('Completed', 'lumo-ai-translator-lite'); ?></div>
        </div>
        <div class="lumo-stat-card" style="background: linear-gradient(135deg, #FEF3C7 0%, #FDE68A 100%); border-color: #FCD34D;">
            <div class="lumo-stat-number" style="color: #92400E;"><?php echo esc_html($pending_jobs); ?></div>
            <div class="lumo-stat-label"><?php esc_html_e('Pending', 'lumo-ai-translator-lite'); ?></div>
        </div>
        <div class="lumo-stat-card" style="background: linear-gradient(135deg, #FEE2E2 0%, #FECACA 100%); border-color: #FCA5A5;">
            <div class="lumo-stat-number" style="color: #991B1B;"><?php echo esc_html($failed_jobs); ?></div>
            <div class="lumo-stat-label"><?php esc_html_e('Failed', 'lumo-ai-translator-lite'); ?></div>
        </div>
        <div class="lumo-stat-card" style="background: linear-gradient(135deg, #F3E8FF 0%, #E9D5FF 100%); border-color: #D8B4FE;">
            <div class="lumo-stat-number" style="color: #6B21A8;"><?php echo esc_html($success_rate); ?>%</div>
            <div class="lumo-stat-label"><?php esc_html_e('Success Rate', 'lumo-ai-translator-lite'); ?></div>
        </div>
        <div class="lumo-stat-card" style="background: linear-gradient(135deg, #DBEAFE 0%, #BFDBFE 100%); border-color: #93C5FD;">
            <div class="lumo-stat-number" style="color: #1E40AF;"><?php echo esc_html($total_chunks); ?></div>
            <div class="lumo-stat-label"><?php esc_html_e('Total Chunks', 'lumo-ai-translator-lite'); ?></div>
        </div>
    </div>

    <!-- Recent Activity -->
    <div class="lumo-card lumo-fade-in">
        <div class="lumo-card-header">
            <h3 class="lumo-card-title">
                <span class="dashicons dashicons-calendar"></span>
                <?php esc_html_e('Recent Activity', 'lumo-ai-translator-lite'); ?>
            </h3>
            <p class="lumo-card-description"><?php esc_html_e('Translation jobs from the last 30 days', 'lumo-ai-translator-lite'); ?></p>
        </div>
        <div class="lumo-card-body">
            <div style="text-align: center; padding: 40px 20px;">
                <div style="font-size: 64px; font-weight: 700; color: var(--lumo-primary); margin-bottom: 12px;">
                    <?php echo esc_html($recent_jobs); ?>
                </div>
                <p style="font-size: 18px; color: var(--lumo-text-secondary); margin: 0;">
                    <?php esc_html_e('jobs processed in the last 30 days', 'lumo-ai-translator-lite'); ?>
                </p>
            </div>
        </div>
    </div>

    <!-- Language Pairs -->
    <?php if (!empty($language_pairs)): ?>
    <div class="lumo-card lumo-fade-in">
        <div class="lumo-card-header">
            <h3 class="lumo-card-title">
                <span class="dashicons dashicons-translation"></span>
                <?php esc_html_e('Top Language Pairs', 'lumo-ai-translator-lite'); ?>
            </h3>
            <p class="lumo-card-description"><?php esc_html_e('Most frequently translated language combinations', 'lumo-ai-translator-lite'); ?></p>
        </div>
        <div class="lumo-card-body">
            <table class="lumo-table">
                <thead>
                    <tr>
                        <th><?php esc_html_e('Language Pair', 'lumo-ai-translator-lite'); ?></th>
                        <th style="width: 120px;"><?php esc_html_e('Status', 'lumo-ai-translator-lite'); ?></th>
                        <th style="width: 100px; text-align: right;"><?php esc_html_e('Count', 'lumo-ai-translator-lite'); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($language_pairs as $pair): ?>
                    <tr>
                        <td>
                            <strong><?php echo esc_html($pair->pair); ?></strong>
                        </td>
                        <td>
                            <?php
                            $status_colors = array(
                                'pending' => 'background: #FEF3C7; color: #92400E;',
                                'processing' => 'background: #DBEAFE; color: #1E40AF;',
                                'completed' => 'background: #D1FAE5; color: #065F46;',
                                'failed' => 'background: #FEE2E2; color: #991B1B;'
                            );
                            $style = isset($status_colors[$pair->status]) ? $status_colors[$pair->status] : '';
                            ?>
                            <span style="display: inline-block; padding: 4px 10px; border-radius: 12px; font-size: 11px; font-weight: 700; text-transform: uppercase; <?php echo esc_attr($style); ?>">
                                <?php echo esc_html($pair->status); ?>
                            </span>
                        </td>
                        <td style="text-align: right;">
                            <strong style="font-size: 16px; color: var(--lumo-primary);"><?php echo esc_html($pair->count); ?></strong>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php endif; ?>

    <!-- Daily Activity (Last 7 Days) -->
    <?php if (!empty($daily_stats)): ?>
    <div class="lumo-card lumo-fade-in">
        <div class="lumo-card-header">
            <h3 class="lumo-card-title">
                <span class="dashicons dashicons-chart-line"></span>
                <?php esc_html_e('Daily Activity (Last 7 Days)', 'lumo-ai-translator-lite'); ?>
            </h3>
            <p class="lumo-card-description"><?php esc_html_e('Translation job distribution by day and status', 'lumo-ai-translator-lite'); ?></p>
        </div>
        <div class="lumo-card-body">
            <table class="lumo-table">
                <thead>
                    <tr>
                        <th><?php esc_html_e('Date', 'lumo-ai-translator-lite'); ?></th>
                        <th style="width: 120px;"><?php esc_html_e('Status', 'lumo-ai-translator-lite'); ?></th>
                        <th style="width: 100px; text-align: right;"><?php esc_html_e('Jobs', 'lumo-ai-translator-lite'); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($daily_stats as $stat): ?>
                    <tr>
                        <td>
                            <strong><?php echo esc_html(gmdate('F j, Y', strtotime($stat->date))); ?></strong>
                        </td>
                        <td>
                            <?php
                            $status_colors = array(
                                'pending' => 'background: #FEF3C7; color: #92400E;',
                                'processing' => 'background: #DBEAFE; color: #1E40AF;',
                                'completed' => 'background: #D1FAE5; color: #065F46;',
                                'failed' => 'background: #FEE2E2; color: #991B1B;'
                            );
                            $style = isset($status_colors[$stat->status]) ? $status_colors[$stat->status] : '';
                            ?>
                            <span style="display: inline-block; padding: 4px 10px; border-radius: 12px; font-size: 11px; font-weight: 700; text-transform: uppercase; <?php echo esc_attr($style); ?>">
                                <?php echo esc_html($stat->status); ?>
                            </span>
                        </td>
                        <td style="text-align: right;">
                            <strong style="font-size: 16px; color: var(--lumo-primary);"><?php echo esc_html($stat->count); ?></strong>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php endif; ?>

</div>
