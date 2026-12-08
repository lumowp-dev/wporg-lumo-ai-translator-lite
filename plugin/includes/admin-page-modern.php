<?php
/**
 * Modern Admin Page Template
 * Beautiful admin interface for Lumo AI Translator
 * 
 * @package Lumo_AITR_Lite
 * @version 2.1.0
 */

if (!defined('ABSPATH')) {
    exit;
}

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This template is included from a class method, so its variables are function scoped.

// Get current tab (WP submenu "Translation Queue" forces queue).
$page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
if ($page === 'lumo-ai-translator-lite-queue') {
    $current_tab = Lumo_AITR_Lite_Features::resolve_tab('queue');
} else {
    $requested_tab = isset($_GET['tab']) ? sanitize_key($_GET['tab']) : 'dashboard';
    $current_tab = Lumo_AITR_Lite_Features::resolve_tab($requested_tab);
}

// Get settings helper function (define if not exists)
if (!function_exists('lumo_get_setting')) {
    function lumo_get_setting($key, $default = '') {
        global $wpdb;
        $table = $wpdb->prefix . 'lumo_ai_translator_settings';
        $value = $wpdb->get_var($wpdb->prepare("SELECT setting_value FROM $table WHERE setting_key = %s", $key));
        return $value !== null ? $value : $default;
    }
}

// Get plugin status
$is_enabled = true;
$api_key = lumo_get_setting('ai_api_key');
$has_api_key = !empty($api_key);
$ai_provider = lumo_get_setting('ai_provider', 'openai');

// Get statistics - PERFORMANCE FIX: Single query instead of 5 separate queries
global $wpdb;
$queue_table = $wpdb->prefix . 'lumo_ai_translator_queue';

// Use single GROUP BY query for all counts
$status_counts = $wpdb->get_results(
    "SELECT status, COUNT(*) as count FROM $queue_table GROUP BY status",
    OBJECT_K
);

$total_jobs = 0;
$pending_jobs = 0;
$processing_jobs = 0;
$completed_jobs = 0;
$failed_jobs = 0;

foreach ($status_counts as $status => $data) {
    $count = (int) $data->count;
    $total_jobs += $count;
    switch ($status) {
        case 'pending': $pending_jobs = $count; break;
        case 'processing': $processing_jobs = $count; break;
        case 'completed': $completed_jobs = $count; break;
        case 'failed': $failed_jobs = $count; break;
    }
}

// Determine overall status
$status_class = 'status-enabled';
$status_text = 'ACTIVE';
if ($processing_jobs > 0) {
    $status_class = 'status-processing';
    $status_text = 'PROCESSING';
} elseif (!$has_api_key) {
    $status_class = 'status-error';
    $status_text = 'SETUP NEEDED';
} elseif ($failed_jobs > 0) {
    $status_class = 'status-warning';
    $status_text = 'NEEDS ATTENTION';
}
?>

<div class="wrap lumo-ai-translator-lite-wrap">
    <!-- WordPress Admin Notices Container - Keep notices outside our UI -->
    <div class="lumo-admin-notices-wrapper">
        <h1 style="display:none;"><?php esc_html_e('Auto AI Translator For WPML', 'lumo-ai-translator-lite'); ?></h1>
        <?php 
        // This hidden H1 triggers WordPress to output notices here
        // We'll move them with JS if needed
        ?>
    </div>
    
    <!-- Beautiful Header Banner -->
    <div class="lumo-header-banner">
        <div class="lumo-header-content">
            <div class="lumo-header-left">
                <div class="lumo-plugin-mascot" aria-hidden="true">
                    <img class="lumo-plugin-mascot-img" src="<?php echo esc_url(LUMO_AITR_LITE_URL . 'assets/image/mascot.png?ver=' . rawurlencode(LUMO_AITR_LITE_VERSION)); ?>" alt="" decoding="async" />
                </div>
                <div class="lumo-header-info">
                    <h1 class="lumo-plugin-title"><?php esc_html_e('Auto AI Translator For WPML', 'lumo-ai-translator-lite'); ?></h1>
                    <p class="lumo-plugin-description"><?php esc_html_e('Automatic WPML translation with your own OpenAI key — accurate, resilient, in your brand voice', 'lumo-ai-translator-lite'); ?></p>
                </div>
            </div>
            <div class="lumo-header-right">
                <div class="lumo-status-container">
                    <span class="lumo-status-badge <?php echo esc_attr($status_class); ?>">
                        <span class="lumo-status-dot"></span>
                        <?php echo esc_html($status_text); ?>
                    </span>
                </div>
                <div class="lumo-header-actions">
                    <?php if ($current_tab === 'settings'): ?>
                    <button type="button" id="lumo-save-settings" class="lumo-btn-save">
                        <span class="dashicons dashicons-yes"></span>
                        <?php esc_html_e('Save Changes', 'lumo-ai-translator-lite'); ?>
                    </button>
                    <?php endif; ?>
                    <button type="button" class="lumo-btn-docs" id="lumo-open-tour">
                        <span class="dashicons dashicons-book-alt"></span>
                        <?php esc_html_e('Documentation', 'lumo-ai-translator-lite'); ?>
                    </button>
                </div>
            </div>
        </div>
    </div>

        <!-- Main Container with Navigation Rail -->
    <div class="lumo-admin-container">
        <!-- Navigation Rail -->
        <nav class="lumo-nav-rail">
            <?php if (lumoaitr_lite_feature_enabled('dashboard')) : ?>
            <a href="<?php echo esc_url(admin_url('admin.php?page=lumo-ai-translator-lite&tab=dashboard')); ?>"
               class="lumo-nav-item <?php echo $current_tab === 'dashboard' ? 'active' : ''; ?>"
               title="<?php esc_attr_e('At-a-glance overview of the translation engine', 'lumo-ai-translator-lite'); ?>">
                <span class="dashicons dashicons-dashboard"></span>
                <div class="lumo-nav-label">
                    <?php esc_html_e('Dashboard', 'lumo-ai-translator-lite'); ?>
                    <div class="lumo-nav-meta"><?php esc_html_e('Overview & health', 'lumo-ai-translator-lite'); ?></div>
                </div>
            </a>
            <?php endif; ?>

            <?php if (lumoaitr_lite_feature_enabled('queue')) : ?>
            <a href="<?php echo esc_url(admin_url('admin.php?page=lumo-ai-translator-lite-queue')); ?>" 
               class="lumo-nav-item <?php echo $current_tab === 'queue' ? 'active' : ''; ?>" 
               title="<?php esc_attr_e('Monitor translation queue and job status', 'lumo-ai-translator-lite'); ?>">
                <span class="dashicons dashicons-list-view"></span>
                <div class="lumo-nav-label">
                    <?php esc_html_e('Queue Status', 'lumo-ai-translator-lite'); ?>
                    <div class="lumo-nav-meta">
                        <?php 
                        if ($pending_jobs > 0 || $processing_jobs > 0) {
                            /* translators: %d is the number of queue jobs that are pending or running. */
                            printf(esc_html__('%d jobs active', 'lumo-ai-translator-lite'), (int) ($pending_jobs + $processing_jobs));
                        } else {
                            esc_html_e('No active jobs', 'lumo-ai-translator-lite');
                        }
                        ?>
                    </div>
                </div>
            </a>
            <?php endif; ?>

            <?php if (lumoaitr_lite_feature_enabled('settings')) : ?>
            <a href="<?php echo esc_url(admin_url('admin.php?page=lumo-ai-translator-lite&tab=settings')); ?>" 
               class="lumo-nav-item <?php echo $current_tab === 'settings' ? 'active' : ''; ?>" 
               title="<?php esc_attr_e('Configure API providers and translation settings', 'lumo-ai-translator-lite'); ?>">
                <span class="dashicons dashicons-admin-generic"></span>
                <div class="lumo-nav-label">
                    <?php esc_html_e('Settings', 'lumo-ai-translator-lite'); ?>
                    <div class="lumo-nav-meta"><?php esc_html_e('API & Configuration', 'lumo-ai-translator-lite'); ?></div>
                </div>
            </a>
            <?php endif; ?>

            <?php if (lumoaitr_lite_feature_enabled('statistics')) : ?>
            <a href="<?php echo esc_url(admin_url('admin.php?page=lumo-ai-translator-lite&tab=statistics')); ?>" 
               class="lumo-nav-item <?php echo $current_tab === 'statistics' ? 'active' : ''; ?>" 
               title="<?php esc_attr_e('View translation statistics and analytics', 'lumo-ai-translator-lite'); ?>">
                <span class="dashicons dashicons-chart-area"></span>
                <div class="lumo-nav-label">
                    <?php esc_html_e('Statistics', 'lumo-ai-translator-lite'); ?>
                    <div class="lumo-nav-meta"><?php
                        /* translators: %d is the total number of translation jobs. */
                        printf(esc_html__('%d total jobs', 'lumo-ai-translator-lite'), (int) $total_jobs);
                    ?></div>
                </div>
            </a>
            <?php endif; ?>

            <?php if (lumoaitr_lite_feature_enabled('cron_setup')) : ?>
            <a href="<?php echo esc_url(admin_url('admin.php?page=lumo-ai-translator-lite&tab=cron-setup')); ?>" 
               class="lumo-nav-item <?php echo $current_tab === 'cron-setup' ? 'active' : ''; ?>" 
               title="<?php esc_attr_e('Setup external cron for automatic processing', 'lumo-ai-translator-lite'); ?>">
                <span class="dashicons dashicons-clock"></span>
                <div class="lumo-nav-label">
                    <?php esc_html_e('Cron Setup', 'lumo-ai-translator-lite'); ?>
                    <div class="lumo-nav-meta"><?php esc_html_e('Auto processing', 'lumo-ai-translator-lite'); ?></div>
                </div>
            </a>
            <?php endif; ?>

            <?php if (lumoaitr_lite_feature_enabled('full_edition')) : ?>
            <a href="<?php echo esc_url(admin_url('admin.php?page=lumo-ai-translator-lite&tab=full-edition')); ?>"
               class="lumo-nav-item lumo-nav-item--full <?php echo $current_tab === 'full-edition' ? 'active' : ''; ?>"
               title="<?php esc_attr_e('See what the full edition adds on top of this plugin', 'lumo-ai-translator-lite'); ?>">
                <span class="dashicons dashicons-superhero"></span>
                <div class="lumo-nav-label">
                    <?php esc_html_e('Full edition', 'lumo-ai-translator-lite'); ?>
                    <div class="lumo-nav-meta"><?php esc_html_e('What Pro adds', 'lumo-ai-translator-lite'); ?></div>
                </div>
            </a>
            <?php endif; ?>
        </nav>

        <!-- Main Content Area -->
        <main class="lumo-main-content">
            <?php
            // Load the appropriate tab content
            switch ($current_tab) {
                case 'queue':
                    include_once LUMO_AITR_LITE_PATH . 'includes/admin-tab-queue.php';
                    break;
                case 'statistics':
                    include_once LUMO_AITR_LITE_PATH . 'includes/admin-tab-statistics.php';
                    break;
                case 'cron-setup':
                    include_once LUMO_AITR_LITE_PATH . 'includes/admin-tab-cron-setup.php';
                    break;
                case 'full-edition':
                    include_once LUMO_AITR_LITE_PATH . 'includes/admin-tab-full-edition.php';
                    break;
                case 'settings':
                    include_once LUMO_AITR_LITE_PATH . 'includes/admin-tab-settings.php';
                    break;
                case 'dashboard':
                default:
                    include_once LUMO_AITR_LITE_PATH . 'includes/admin-tab-dashboard.php';
                    break;
            }
            ?>
        </main>
    </div>
</div>

<?php
// Include Tour Guide Modal
include_once LUMO_AITR_LITE_PATH . 'includes/tour-guide-modal.php';
?>
