<?php
/**
 * Plugin Name:       Auto AI Translator For WPML - Use Your Own API For Better Translation
 * Plugin URI:        https://lumowp.com/lumo-ai-translator/
 * Description:       Machine translation for WPML jobs. Sends your content to OpenAI, translates it in a background queue with chunking, retry and resume, then writes the result back into WPML. Requires the WPML plugin.
 * Version:           3.21.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            LumoWP
 * Author URI:        https://lumowp.com/
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       lumo-ai-translator-lite
 * Domain Path:       /languages
 *
 * @package LumoAITranslatorLite
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Both editions share the same options, database tables and WPML translator, so
 * only one of them may run at a time.
 *
 * @return bool
 */
function lumoaitr_lite_full_edition_active() {
    if (defined('LUMO_AI_TRANSLATOR_LICENSE_PRODUCT_ID') || class_exists('Lumo_AI_Translator')) {
        return true;
    }

    $plugins = (array) get_option('active_plugins', array());
    if (is_multisite()) {
        $plugins = array_merge($plugins, array_keys((array) get_site_option('active_sitewide_plugins', array())));
    }

    foreach ($plugins as $plugin) {
        if (strpos((string) $plugin, 'lumo-ai-translator/') === 0) {
            return true;
        }
    }

    return false;
}

if ( lumoaitr_lite_full_edition_active() ) {
	require_once __DIR__ . '/includes/lumoaitr-core-v1.php';
	return;
}

// Do not send queued work to a different provider when the companion is disabled.
if ( get_option( 'lumoaitr_provider_hold', false ) ) {
	add_action( 'admin_notices', static function () {
		if ( current_user_can( 'activate_plugins' ) ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'Automatic processing is paused to protect the previous provider settings. Restore the companion plugin before resuming.', 'lumo-ai-translator-lite' ) . '</p></div>';
		}
	} );
	return;
}

define('LUMO_AITR_LITE', '3.21.0');
define('LUMO_AITR_LITE_VERSION', '3.21.0');
define('LUMO_AITR_LITE_FILE', __FILE__);
define('LUMO_AITR_LITE_PATH', plugin_dir_path(__FILE__));
define('LUMO_AITR_LITE_URL', plugin_dir_url(__FILE__));
define('LUMO_AITR_LITE_BASENAME', plugin_basename(__FILE__));
define('LUMO_AITR_LITE_SLUG', 'lumo-ai-translator-lite');
define('LUMO_AITR_LITE_UPGRADE_URL', 'https://lumowp.com/product/ai-translation-addon-for-wpml-openai-mistral-claude-grok/');

require_once LUMO_AITR_LITE_PATH . 'includes/class-features.php';
require_once LUMO_AITR_LITE_PATH . 'includes/lumo-wp-menu.php';

add_action('plugins_loaded', array('Lumo_AITR_Lite_Features', 'boot'), 5);

if (!function_exists('lumo_wt')) {
    function lumo_wt($s, $m, $c = array()) {}
}

if ( ! function_exists( 'lumoaitr_lite_log' ) ) {
    /**
     * Write to the PHP error log only while WP_DEBUG is on.
     *
     * @param string $message Message to record.
     * @return void
     */
    function lumoaitr_lite_log( $message ) {
        if ( ! defined( 'WP_DEBUG' ) || ! WP_DEBUG ) {
            return;
        }
        error_log( (string) $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
    }
}

class Lumo_AITR_Lite {
    
    private $queue_table = 'lumo_ai_translator_queue';
    private $settings_table = 'lumo_ai_translator_settings';
    private $plugin_name = 'Auto AI Translator For WPML';
    private $ai_translator_id;
    private $wpml_integration;

    public function __construct() {
        register_activation_hook(__FILE__, array($this, 'activate'));
        register_deactivation_hook(__FILE__, array($this, 'deactivate'));
        
        add_action('plugins_loaded', array($this, 'init'));
        
        add_action('admin_menu', array($this, 'add_admin_menu'));
        add_filter('plugin_action_links_' . LUMO_AITR_LITE_BASENAME, array($this, 'add_plugin_action_links'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue_admin_global_assets'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue_admin_scripts'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue_wpml_translators_scripts'));
        add_action('wp_ajax_lumo_register_wpml_translator', array($this, 'ajax_register_wpml_translator'));
        add_filter('admin_body_class', array($this, 'add_admin_body_class'));
        add_action('in_admin_header', array($this, 'suppress_admin_notices'), 999);
        add_action('admin_init', array($this, 'register_settings'));
        add_action('admin_init', array($this, 'maybe_redirect_to_welcome'));

        // Ensure Elementor theme templates are translated (backup for WPML integration)
        if (Lumo_AITR_Lite_Features::enabled('elementor_runtime')) {
            add_filter('elementor/theme/get_location_templates/template_id', array($this, 'ensure_elementor_template_translated'), 20);
        }
        add_action('wp_ajax_lumo_process_translation', array($this, 'ajax_process_translation'));
        add_action('wp_ajax_lumo_test_ai_connection', array($this, 'ajax_test_ai_connection'));
        add_action('wp_ajax_lumo_retry_failed_items', array($this, 'ajax_retry_failed_items'));
        add_action('wp_ajax_lumo_clean_completed_items', array($this, 'ajax_clean_completed_items'));
        add_action('wp_ajax_lumo_update_priority', array($this, 'ajax_update_priority'));
        add_action('wp_ajax_lumo_refresh_queue', array($this, 'ajax_refresh_queue'));
        add_action('wp_ajax_lumo_get_queue_data', array($this, 'ajax_get_queue_data'));
        add_action('wp_ajax_lumo_get_queue_stats', array($this, 'ajax_get_queue_stats'));
        add_action('wp_ajax_lumo_reset_job', array($this, 'ajax_reset_job'));
        // AI request logs removed for sales build
        add_action('wp_ajax_lumo_load_queue_content', array($this, 'ajax_load_queue_content'));
        add_action('wp_ajax_lumo_clear_wpml_caches', array($this, 'ajax_clear_wpml_caches'));
        add_action('wp_ajax_lumo_force_refresh_translators', array($this, 'ajax_force_refresh_translators'));
        add_action('wp_ajax_lumo_process_single_job', array($this, 'ajax_process_single_job'));
        add_action('wp_ajax_lumo_manual_process_queue', array($this, 'ajax_manual_process_queue'));
        add_action('wp_ajax_nopriv_lumo_background_process_queue', array($this, 'ajax_background_process_queue'));
        add_action('wp_ajax_lumo_background_process_queue', array($this, 'ajax_background_process_queue'));
        add_action('wp_ajax_lumo_loopback_test', array($this, 'ajax_loopback_test'));
        add_action('wp_ajax_nopriv_lumo_loopback_test', array($this, 'ajax_loopback_test'));
        add_action('wp_ajax_lumo_direct_process', array($this, 'ajax_direct_process'));
        add_action('wp_ajax_lumo_clear_locks', array($this, 'ajax_clear_locks'));
        add_action('wp_ajax_lumo_fix_corrupted_jobs', array($this, 'ajax_fix_corrupted_jobs'));
        add_action('wp_ajax_lumo_reload_all_jobs', array($this, 'ajax_reload_all_jobs'));
        add_action('wp_ajax_lumo_restore_from_wpml', array($this, 'ajax_restore_from_wpml'));
        add_action('wp_ajax_lumo_get_translated_post', array($this, 'ajax_get_translated_post'));
        add_action('wp_ajax_lumo_delete_queue_item', array($this, 'ajax_delete_queue_item'));
        add_action('wp_ajax_lumo_clean_orphan_jobs', array($this, 'ajax_clean_orphan_jobs'));
        add_action('wp_ajax_lumo_reset_everything', array($this, 'ajax_reset_everything'));
        // AI request logs removed for sales build
        add_action('wp_ajax_lumo_reset_stale_jobs', array($this, 'ajax_reset_stale_jobs'));
        
        // New AJAX handlers for modern admin
        add_action('wp_ajax_lumo_test_connection', array($this, 'ajax_test_connection'));
        add_action('wp_ajax_lumo_get_job_details', array($this, 'ajax_get_job_details'));
        
        // Bulk action handlers
        add_action('wp_ajax_lumo_clear_completed_jobs', array($this, 'ajax_clear_completed_jobs'));
        add_action('wp_ajax_lumo_retry_failed_jobs', array($this, 'ajax_retry_failed_jobs'));
        add_action('wp_ajax_lumo_clear_all_queue', array($this, 'ajax_clear_all_queue'));
        add_action('wp_ajax_lumo_cancel_wpml_jobs', array($this, 'ajax_cancel_wpml_jobs'));
        add_action('wp_ajax_lumo_reset_wpml_jobs', array($this, 'ajax_reset_wpml_jobs'));
        
        // Force process handlers
        add_action('wp_ajax_lumo_force_process_queue', array($this, 'ajax_force_process_queue'));
        add_action('wp_ajax_lumo_clear_processing_lock', array($this, 'ajax_clear_processing_lock'));
        add_action('wp_ajax_lumo_fix_cron', array($this, 'ajax_fix_cron'));
        
        // Real-time job activity logs
        add_action('wp_ajax_lumo_get_job_activity_logs', array($this, 'ajax_get_job_activity_logs'));
        add_action('wp_ajax_lumo_get_live_progress', array($this, 'ajax_get_live_progress'));
        add_action('wp_ajax_lumo_refresh_queue_data', array($this, 'ajax_refresh_queue_data'));
        add_action('wp_ajax_lumo_get_system_status', array($this, 'ajax_get_system_status'));
        add_action('wp_ajax_lumo_clear_job_logs', array($this, 'ajax_clear_job_logs'));
        
        // Auto-processing (when admin is viewing the page)
        add_action('wp_ajax_lumo_auto_process_next', array($this, 'ajax_auto_process_next'));
        add_action('wp_ajax_lumo_dismiss_setup_hero', array($this, 'ajax_dismiss_setup_hero'));
        
        // Database fix
        add_action('wp_ajax_lumo_fix_database', array($this, 'ajax_fix_database'));
        
        // Reload job content from WPML
        add_action('wp_ajax_lumo_reload_job_content', array($this, 'ajax_reload_job_content'));
        
        // Force reload and process job
        add_action('wp_ajax_lumo_force_reload_job', array($this, 'ajax_force_reload_job'));
        add_action('wp_ajax_lumo_force_unstick_job', array($this, 'ajax_force_unstick_job'));
        
        // Background processing
        add_action('lumo_process_translation_queue', array($this, 'process_background_queue'));
        
        // Scheduled event handler for new jobs
        add_action('lumo_process_new_job', array($this, 'process_scheduled_job'));
        
        // REST API endpoint for external cron trigger (100% reliable)
        add_action('rest_api_init', array($this, 'register_cron_endpoint'));
        
        // Diagnostic endpoint
        add_action('wp_ajax_lumo_cron_diagnostic', array($this, 'ajax_cron_diagnostic'));
        add_action('wp_ajax_nopriv_lumo_cron_diagnostic', array($this, 'ajax_cron_diagnostic'));
        
        // Deep translation debug endpoint (admin-only)
        add_action('wp_ajax_lumo_debug_translation', array($this, 'ajax_debug_translation'));
        add_action('wp_ajax_lumo_flush_wpml_caches', array($this, 'ajax_flush_wpml_caches'));
        add_action('wp_ajax_lumo_recompile_content', array($this, 'ajax_recompile_content'));
        
        // Daily cleanup of old logs (keep 7 days)
        add_action('lumo_daily_cleanup', array($this, 'daily_cleanup'));
        
        // NASA-GRADE WATCHDOG: Check for stuck jobs on EVERY admin page load
        add_action('admin_init', array($this, 'watchdog_check_and_trigger'), 1);
        
        // Also check on frontend for reliability (low priority, won't slow down)
        add_action('wp_footer', array($this, 'watchdog_frontend_trigger'), 9999);
    }
    
    /**
     * NASA-GRADE WATCHDOG v2: DIRECT PROCESSING - no reliance on WP Cron
     * On localhost/Laragon, WP Cron HTTP loopback often fails
     * This watchdog processes DIRECTLY on admin page loads
     * PERFORMANCE FIX: Increased throttle and optimized queries
     */
    public function watchdog_check_and_trigger() {
        // Only run once per request
        static $already_ran = false;
        if ($already_ran) return;
        $already_ran = true;
        
        // PERFORMANCE FIX: Only run on our plugin pages, not ALL admin pages!
        $current_screen_page = isset($_GET['page']) ? sanitize_text_field(wp_unslash($_GET['page'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if (strpos($current_screen_page, 'lumo-ai-translator-lite') === false) {
            return;
        }
        
        // Throttle - max once per 30 seconds when user has plugin page open
        $throttle_key = 'lumo_watchdog_' . get_current_user_id();
        if (get_transient($throttle_key)) {
            return; // Already ran recently
        }
        set_transient($throttle_key, 1, 30); // 30 seconds - process more often when user is watching
        
        global $wpdb;
        $queue_table = $wpdb->prefix . 'lumo_ai_translator_queue';
        $chunks_table = $wpdb->prefix . 'lumo_ai_translator_chunks';
        
        // Quick check first - avoid heavy queries if nothing to do
        $has_work = $wpdb->get_var(
            "SELECT 1 FROM $queue_table WHERE status IN ('pending', 'processing') LIMIT 1"
        );
        
        if (!$has_work) {
            return; // Nothing to do - fast exit
        }
        
        // Auto-heal stuck CHUNKS (5 minute timeout)
        // Preserve attempts so chunk retry cap is still enforced
        $wpdb->query(
            "UPDATE $chunks_table 
             SET status = 'pending', error_message = 'Auto-healed'
             WHERE status = 'processing' 
             AND updated_at < DATE_SUB(NOW(), INTERVAL 5 MINUTE)"
        );
        
        // Auto-heal stuck JOBS - SMART timeout based on progress
        // Preserve attempts so max_attempts cap is still enforced
        $wpdb->query(
            "UPDATE $queue_table 
             SET status = 'pending', updated_at = NOW() 
             WHERE status = 'processing' 
             AND (
                 (progress_percent <= 10 AND updated_at < DATE_SUB(NOW(), INTERVAL 5 MINUTE))
                 OR
                 (progress_percent > 10 AND updated_at < DATE_SUB(NOW(), INTERVAL 15 MINUTE))
             )"
        );
        
        // Check if there's pending work - use EXISTS for better performance
        $has_pending = $wpdb->get_var("SELECT 1 FROM $queue_table WHERE status = 'pending' LIMIT 1");
        if ($has_pending) {
            wp_schedule_single_event(time(), 'lumo_process_translation_queue');
            $this->trigger_async_processing_safe();
        }
    }
    
    /**
     * Direct processing from watchdog - processes jobs synchronously
     * Limited to 10 seconds to not slow down admin pages too much
     */
    private function watchdog_direct_process() {
        $start = time();
        $max_time = 10; // Maximum 10 seconds per page load
        
        global $wpdb;
        $queue_table = $wpdb->prefix . 'lumo_ai_translator_queue';
        $lock_name = 'lumo_ai_queue_' . substr(md5(ABSPATH), 0, 8);
        
        // Try to get MySQL lock (non-blocking)
        $got_lock = $wpdb->get_var($wpdb->prepare("SELECT GET_LOCK(%s, 0)", $lock_name));
        
        if ($got_lock != 1) {
            // Another process has the lock - that's fine, skip
            return;
        }
        
        try {
            // Get ONE pending job
            $job = $wpdb->get_row(
                "SELECT * FROM $queue_table 
                 WHERE status = 'pending' 
                 ORDER BY priority ASC, created_at ASC 
                 LIMIT 1"
            );
            
            if (!$job) {
                return;
            }
            
            // Mark as processing
            $wpdb->update(
                $queue_table,
                array('status' => 'processing', 'updated_at' => current_time('mysql')),
                array('id' => $job->id)
            );
            
            // Load processor
            if (!class_exists('Lumo_AITR_Lite_Processor')) {
                require_once LUMO_AITR_LITE_PATH . 'includes/class-ai-processor.php';
            }
            
            $processor = new Lumo_AITR_Lite_Processor();
            $result = $processor->process_job($job->job_id, $job->id);
            
            if ($result['success']) {
                $wpdb->update(
                    $queue_table,
                    array('status' => 'completed', 'updated_at' => current_time('mysql')),
                    array('id' => $job->id)
                );
            } else {
                // Check if partial progress
                if (isset($result['partial']) && $result['partial']) {
                    $wpdb->update(
                        $queue_table,
                        array('status' => 'pending', 'updated_at' => current_time('mysql')),
                        array('id' => $job->id)
                    );
                } else {
                    // Error but will retry
                    $wpdb->update(
                        $queue_table,
                        array(
                            'status' => 'pending', 
                            'error_message' => isset($result['message']) ? $result['message'] : 'Unknown error',
                            'updated_at' => current_time('mysql')
                        ),
                        array('id' => $job->id)
                    );
                }
            }
            
        } catch (Exception $e) {
            // Exception handled silently
        } catch (Error $e) {
            // Error handled silently
        } finally {
            // Always release lock
            $wpdb->query($wpdb->prepare("SELECT RELEASE_LOCK(%s)", $lock_name));
        }
        
        // If we finished quickly and there are more jobs, schedule continuation
        $remaining = $wpdb->get_var("SELECT COUNT(*) FROM $queue_table WHERE status = 'pending'");
        if ($remaining > 0) {
            wp_schedule_single_event(time(), 'lumo_process_translation_queue');
            // Also try HTTP trigger as backup
            wp_remote_get(site_url('wp-cron.php?doing_wp_cron=' . time()), array(
                'timeout' => 0.01,
                'blocking' => false,
                'sslverify' => false
            ));
        }
    }
    
    /**
     * Lightweight "wake cron" on any page load when there is pending work.
     * WP Cron only runs when someone visits the site. So at night with zero traffic,
     * the queue never runs. This runs one cheap check (throttled): if there is pending
     * work and cron is not due soon, we schedule and spawn cron so the first visitor
     * (any page, front or admin) wakes the queue. Does nothing when DISABLE_WP_CRON
     * is true (server cron is used).
     */
    public function watchdog_frontend_trigger() {
        // Throttle: at most once per 2 minutes site-wide (avoid DB on every hit)
        if (get_transient('lumo_wake_cron_trigger')) {
            return;
        }
        // When server cron is used, no need to wake from frontend
        if (defined('DISABLE_WP_CRON') && DISABLE_WP_CRON) {
            return;
        }
        global $wpdb;
        $queue_table = $wpdb->prefix . $this->queue_table;
        $has_work = $wpdb->get_var(
            "SELECT 1 FROM $queue_table WHERE status IN ('pending', 'processing') LIMIT 1"
        );
        if (!$has_work) {
            return;
        }
        $next_run = wp_next_scheduled('lumo_process_translation_queue');
        // If cron is already due within 2 minutes, let it run normally
        if ($next_run && $next_run <= time() + 120) {
            return;
        }
        set_transient('lumo_wake_cron_trigger', 1, 120);
        wp_schedule_single_event(time(), 'lumo_process_translation_queue');
        if (function_exists('spawn_cron')) {
            spawn_cron();
        }
    }
    
    public function init() {
        // Check if WPML is active
        if (!defined('ICL_SITEPRESS_VERSION')) {
            add_action('admin_notices', array($this, 'wpml_not_active_notice'));
            do_action('lumoaitr_wpml_missing', $this);
            return;
        }
        
        // Check and create missing tables (auto-migration)
        $this->check_and_create_tables();
        
        $this->migrate_retired_ai_models();
        
        // Set AI translator ID
        $user = get_user_by('login', 'lumo_ai_translator');
        if ($user) {
            $this->ai_translator_id = $user->ID;
        }
        
        // Initialize main functionality
        $this->init_logger();
        $this->init_wpml_integration();
        $this->init_ai_processor();
        $this->init_queue_system();
        $this->init_retranslate_title();

        // Deferred to init: both tasks touch translated strings, which must not run before the textdomain is ready.
        add_action('init', array($this, 'maybe_register_wpml_translator_on_boot'), 1);
        add_action('init', array($this, 'maybe_enable_wpml_classic_editor_on_boot'), 1);
        $this->ensure_keep_original_slug_default();
        
        // Ensure cron is always active (Heartbeat on every page load)
        // This is lightweight and ensures scheduling even if admin never logs in
        add_action('init', array($this, 'ensure_cron_job_active'));

        do_action('lumoaitr_booted', $this);
    }
    
    /**
     * Ensure cron job is always active and working + Auto-heal stuck processes
     * PERFORMANCE FIX: Increased throttle time and reduced DB queries
     */
    public function ensure_cron_job_active() {
        // PERFORMANCE FIX: Check less frequently - 2 minutes instead of 30 seconds
        // This drastically reduces DB calls on high-traffic sites
        if (get_transient('lumo_cron_check_valid')) {
            return;
        }
        
        $cron_hook = 'lumo_process_translation_queue';
        
        // Check if cron is scheduled
        $next_run = wp_next_scheduled($cron_hook);
        
        if (!$next_run) {
            // Schedule new cron
            wp_schedule_event(time(), 'every_two_minutes', $cron_hook);
            lumoaitr_lite_log('[Lumo AI Translator] Cron job scheduled (every 2 minutes)');
        } else {
            // Check if next_run is in the past (stale cron) - only if more than 5 minutes stale
            if ($next_run < (time() - 300)) {
                // Cron is stale! Reschedule it
                wp_clear_scheduled_hook($cron_hook);
                wp_schedule_event(time() + 10, 'every_two_minutes', $cron_hook);
                lumoaitr_lite_log('[Lumo AI Translator] Stale cron detected and rescheduled');
            }
        }
        
        // PERFORMANCE FIX: Only run auto-heal on admin pages with our plugin
        // This prevents unnecessary DB queries on frontend
        $current_screen_page = isset($_GET['page']) ? sanitize_text_field(wp_unslash($_GET['page'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if (is_admin() && strpos($current_screen_page, 'lumo-ai-translator-lite') !== false) {
            $this->auto_heal_stuck_queue();
        }
        
        // PERFORMANCE FIX: Set transient to skip check for 2 MINUTES instead of 30 seconds
        set_transient('lumo_cron_check_valid', true, 120);
    }
    
    /**
     * Auto-heal stuck queue - restart processing if stuck
     * IMPORTANT: Must be conservative - API calls can take 60-120 seconds each
     * PERFORMANCE FIX: Added throttling and optimized queries
     */
    private function auto_heal_stuck_queue() {
        // PERFORMANCE FIX: Throttle auto-heal to run max once per 2 minutes
        $throttle_key = 'lumo_auto_heal_throttle';
        if (get_transient($throttle_key)) {
            return;
        }
        set_transient($throttle_key, 1, 120); // 2 minutes
        
        global $wpdb;
        $queue_table = $wpdb->prefix . $this->queue_table;
        
        // PERFORMANCE FIX: Use EXISTS check instead of COUNT for better performance
        $has_pending = $wpdb->get_var("SELECT 1 FROM $queue_table WHERE status = 'pending' LIMIT 1");
        
        if (!$has_pending) {
            return; // Nothing to do
        }
        
        // Check if there's an active lock and heartbeat
        $lock = get_transient('lumo_ai_translation_processing');
        $heartbeat = get_transient('lumo_ai_translation_heartbeat');
        $heartbeat_age = $heartbeat ? (time() - $heartbeat) : 999;
        
        // Be conservative: only heal when there's NO active lock, OR lock exists but heartbeat is clearly dead.
        $should_heal = false;
        $reason = '';
        
        if (!$lock && !$heartbeat) {
            // No lock and no heartbeat - definitely dead
            $should_heal = true;
            $reason = 'no lock or heartbeat';
        } elseif (!$lock && $heartbeat_age > 300) {
            // No lock but stale heartbeat (5+ minutes - increased from 3)
            $should_heal = true;
            $reason = 'no lock, stale heartbeat (' . $heartbeat_age . 's)';
        } elseif ($lock && $heartbeat_age > 1200) {
            // Lock exists but heartbeat is very stale (20+ minutes) - process is truly dead
            $should_heal = true;
            $reason = 'lock exists but heartbeat dead (' . $heartbeat_age . 's)';
        }
        
        if ($should_heal) {
            // Clear stale locks
            delete_transient('lumo_ai_translation_processing');
            delete_transient('lumo_ai_translation_heartbeat');
            delete_transient('lumo_ajax_bg_process_lock');
            
            // Reset any stuck processing jobs (10 minutes - increased from 7)
            $wpdb->query(
                "UPDATE $queue_table 
                 SET status = 'pending' 
                 WHERE status = 'processing' 
                 AND updated_at < DATE_SUB(NOW(), INTERVAL 10 MINUTE)"
            );
            
            // Trigger processing
            wp_schedule_single_event(time() + 3, 'lumo_process_translation_queue');
            
            lumoaitr_lite_log('[Lumo AI Translator] Auto-heal (' . $reason . ')');
        }
    }
    
    public function activate() {
        $this->create_database_tables();
        $this->set_default_settings();
        
        // Schedule cron job for processing
        wp_schedule_event(time(), 'every_two_minutes', 'lumo_process_translation_queue');
        
        // Schedule daily cleanup (logs + old completed jobs)
        if (!wp_next_scheduled('lumo_daily_cleanup')) {
            wp_schedule_event(time(), 'daily', 'lumo_daily_cleanup');
        }

        update_option('lumo_ai_translator_pending_wpml_registration', 1, false);
        // WPML may not be loaded during activate — apply Classic editor on next boot.
        update_option('lumo_ai_translator_pending_classic_editor', 1, false);
        
        lumoaitr_lite_log('[Lumo AI Translator] Plugin activated and cron jobs scheduled');
    }
    
    public function deactivate() {
        wp_clear_scheduled_hook('lumo_process_translation_queue');
        wp_clear_scheduled_hook('lumo_daily_cleanup');
    }
    
    /**
     * Daily cleanup of old logs
     */
    public function daily_cleanup() {
        // Clean logs older than 7 days
        if (class_exists('Lumo_AITR_Lite_Job_Logger')) {
            $deleted = Lumo_AITR_Lite_Job_Logger::cleanup_old_logs(7);
            lumoaitr_lite_log('[Lumo AI Translator] Daily cleanup: ' . $deleted . ' old log entries removed');
        }
        
        // Also clean completed jobs older than 30 days from queue
        global $wpdb;
        $queue_table = $wpdb->prefix . 'lumo_ai_translator_queue';
        $deleted_jobs = $wpdb->query(
            "DELETE FROM $queue_table 
             WHERE status = 'completed' 
             AND updated_at < DATE_SUB(NOW(), INTERVAL 30 DAY)"
        );
        if ($deleted_jobs > 0) {
            lumoaitr_lite_log('[Lumo AI Translator] Daily cleanup: ' . $deleted_jobs . ' old completed jobs removed');
        }
    }
    
    /**
     * Auto-migrate retired AI model identifiers to their current replacements.
     * Runs once per version; skips silently when nothing needs changing.
     */
    private function migrate_retired_ai_models() {
        $flag = 'lumo_ai_models_migrated_' . LUMO_AITR_LITE_VERSION;
        if (get_option($flag)) {
            return;
        }

        global $wpdb;
        $table = $wpdb->prefix . 'lumo_ai_translator_settings';

        if ($wpdb->get_var("SHOW TABLES LIKE '$table'") !== $table) {
            return;
        }

        $current_model = $wpdb->get_var(
            $wpdb->prepare("SELECT setting_value FROM $table WHERE setting_key = %s", 'ai_model')
        );

        $retired_map = array(
            'gpt-4'                      => 'gpt-5.6-luna',
            'gpt-4o'                     => 'gpt-5.6-luna',
            'gpt-4o-mini'                => 'gpt-5.6-luna',
            'gpt-4.1'                    => 'gpt-5.6-terra',
            'gpt-4.1-mini'               => 'gpt-5.6-luna',
            'gpt-5'                      => 'gpt-5.6-terra',
            'gpt-5-mini'                 => 'gpt-5.6-luna',
            'gpt-5-nano'                 => 'gpt-5.6-luna',
            'gpt-5.3-chat'               => 'gpt-5.6-luna',
            'gpt-5.4'                    => 'gpt-5.6-terra',
            'gpt-5.4-mini'               => 'gpt-5.6-luna',
            'gpt-5.4-nano'               => 'gpt-5.6-luna',
            'gpt-5.4-pro'                => 'gpt-5.6-sol',
            'gpt-5.5'                    => 'gpt-5.6-sol',
            'lumo-ai'                    => 'gpt-5.6-luna',
            'nexu-ai'                    => 'gpt-5.6-luna',
        );

        if ($current_model && isset($retired_map[$current_model])) {
            $wpdb->update(
                $table,
                array('setting_value' => $retired_map[$current_model]),
                array('setting_key' => 'ai_model')
            );
        }

        $current_provider = $wpdb->get_var(
            $wpdb->prepare("SELECT setting_value FROM $table WHERE setting_key = %s", 'ai_provider')
        );
        if (in_array((string) $current_provider, array('lumo', 'nexu'), true)) {
            $wpdb->update(
                $table,
                array('setting_value' => 'openai'),
                array('setting_key' => 'ai_provider')
            );
        }

        update_option($flag, 1);
    }

    /**
     * Check if all required tables exist, create if missing (auto-migration)
     */
    private function check_and_create_tables() {
        global $wpdb;
        
        $tables_to_check = array(
            $wpdb->prefix . 'lumo_ai_translator_chunks',
            $wpdb->prefix . 'lumo_ai_translator_job_logs'
        );
        
        $needs_creation = false;
        
        foreach ($tables_to_check as $table) {
            $table_exists = $wpdb->get_var("SHOW TABLES LIKE '$table'");
            if ($table_exists != $table) {
                lumoaitr_lite_log('[Lumo AI Translator] Table missing: ' . $table);
                $needs_creation = true;
                break;
            }
        }
        
        if ($needs_creation) {
            lumoaitr_lite_log('[Lumo AI Translator] Creating missing tables...');
            $this->create_database_tables();
            lumoaitr_lite_log('[Lumo AI Translator] All tables created successfully');
        }
        
        // Check if progress_percent column exists in queue table
        $queue_table = $wpdb->prefix . 'lumo_ai_translator_queue';
        $column_exists = $wpdb->get_var("SHOW COLUMNS FROM $queue_table LIKE 'progress_percent'");
        
        if (!$column_exists) {
            $wpdb->query("ALTER TABLE $queue_table ADD COLUMN progress_percent int(3) DEFAULT 0 AFTER max_attempts");
            lumoaitr_lite_log('[Lumo AI Translator] Added progress_percent column to queue table');
        }
    }
    
    private function create_database_tables() {
        global $wpdb;
        
        $charset_collate = $wpdb->get_charset_collate();
        
        // Queue table
        $queue_table = $wpdb->prefix . $this->queue_table;
        $sql = "CREATE TABLE IF NOT EXISTS $queue_table (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            job_id bigint(20) NOT NULL,
            translator_id varchar(100) NOT NULL,
            source_content longtext NOT NULL,
            translated_content longtext DEFAULT NULL,
            source_language varchar(10) NOT NULL,
            target_language varchar(10) NOT NULL,
            status varchar(20) DEFAULT 'pending',
            priority int(11) DEFAULT 5,
            attempts int(11) DEFAULT 0,
            max_attempts int(11) DEFAULT 3,
            progress_percent int(3) DEFAULT 0,
            error_message text DEFAULT NULL,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY unique_job_id (job_id),
            KEY status (status),
            KEY priority (priority)
        ) $charset_collate;";
        
        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        dbDelta($sql);
        
        // Settings table
        $settings_table = $wpdb->prefix . $this->settings_table;
        $sql = "CREATE TABLE IF NOT EXISTS $settings_table (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            setting_key varchar(100) NOT NULL,
            setting_value longtext NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY setting_key (setting_key)
        ) $charset_collate;";
        
        dbDelta($sql);
        
        // Chunk Progress table - NEW for Resume System
        $chunks_table = $wpdb->prefix . 'lumo_ai_translator_chunks';
        $sql = "CREATE TABLE IF NOT EXISTS $chunks_table (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            queue_id bigint(20) NOT NULL,
            job_id bigint(20) NOT NULL,
            field_type varchar(100) NOT NULL,
            chunk_number int(11) NOT NULL,
            total_chunks int(11) NOT NULL,
            chunk_content longtext NOT NULL,
            translated_content longtext DEFAULT NULL,
            status varchar(20) DEFAULT 'pending',
            attempts int(11) DEFAULT 0,
            error_message text DEFAULT NULL,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY unique_chunk (queue_id, field_type, chunk_number),
            KEY job_id (job_id),
            KEY status (status),
            KEY queue_id (queue_id)
        ) $charset_collate;";
        
        dbDelta($sql);
        
        // Job Activity Logs table - NEW for real-time progress tracking
        $job_logs_table = $wpdb->prefix . 'lumo_ai_translator_job_logs';
        $sql = "CREATE TABLE IF NOT EXISTS $job_logs_table (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            queue_id bigint(20) NOT NULL,
            job_id bigint(20) NOT NULL,
            log_type varchar(30) NOT NULL DEFAULT 'info',
            step varchar(100) NOT NULL,
            message text NOT NULL,
            details longtext DEFAULT NULL,
            progress_percent int(3) DEFAULT 0,
            duration_ms int(11) DEFAULT 0,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY queue_id (queue_id),
            KEY job_id (job_id),
            KEY log_type (log_type),
            KEY created_at (created_at)
        ) $charset_collate;";
        
        dbDelta($sql);
    }
    
    private function set_default_settings() {
        $default_settings = array(
            'ai_service_url' => 'https://api.openai.com/v1/chat/completions',
            'ai_api_key' => '',
            'ai_provider' => 'openai',
            'ai_model' => 'gpt-5.6-luna',
            'max_content_length' => 4000,
            'translation_prompt' => 'Translate from {source_lang} to {target_lang}. Return ONLY the translated text with ABSOLUTELY NO additional content.

CONTEXT: The content is about WordPress plugins and will be published directly to a live WordPress site or plugin. Use WordPress terminology consistently (shortcode, widget, hook, theme compatibility, plugin, admin, settings, etc.).

CRITICAL RULES — FOLLOW EXACTLY:
1) Preserve EVERY character, punctuation mark, and markup unless you are explicitly translating natural-language text. Do NOT add, remove, change, normalize, or re-order characters such as asterisks (*), underscores (_), backticks (`), tildes (~), carets (^), plus signs (+), brackets, parentheses, slashes, punctuation, or any other symbol.
2) DO NOT ADD any markup (bold, italic, asterisks, underscores) that was not present in the source text.
3) Preserve all whitespace and newlines exactly (do not trim or collapse spaces; keep leading/trailing spaces). Do not insert or remove zero-width characters or BOM.
4) Preserve all HTML/XML tags, attributes, attribute order, and exact casing. Do NOT change tag names, attribute names, or attribute values.
5) DO NOT translate, alter, transliterate, or normalize:
   - Code and code-like tokens (inline code, fenced code blocks, function names, class names, variable names, filenames, CSS selectors, regexes).
   - Shortcodes, hooks, admin keys, option names, database fields, URLs, slugs, or any token that contains non-letter characters (dots, underscores, dashes, parentheses, angle brackets, @, #, etc.).
6) For brand names, product names, company names, and proper nouns appearing in natural text:
   - If the target language uses a different script (Arabic, Persian, Cyrillic, etc.), transliterate them phonetically to that script
   - Keep as plain text without adding bold/italic/markup (unless source had markup)
   - Do NOT transliterate if they appear in technical contexts (code, URLs, file names, class names)
7) If a contiguous segment looks technical or you are UNCERTAIN whether to translate it, LEAVE THAT SEGMENT EXACTLY AS IN THE SOURCE.
8) DO NOT add ANY of the following:
   - Notes, explanations, comments, or annotations
   - "Note to reviewer" or similar meta-commentary
   - Translation notes or justifications
   - Headers, footers, banners, or disclaimers
   - Markdown code fences or extra tags
   - Metadata, JSON, or structured output
   - NOTHING except the pure translated text
9) Maintain the original tone and register (UI label, button text, help text, developer note) as in the source.
10) Your output must be EXACTLY what would replace the source text — nothing more, nothing less.

FORBIDDEN: Do NOT include phrases like "Note to reviewer", "Translation notes", "The translation above", or any meta-commentary. Your output will be used DIRECTLY in production.

WARNING: This translation will be published directly to a live WordPress plugin/site. Return ONLY the translated text with zero additional content.',
            'queue_batch_size' => 5,
            'processing_timeout' => 120,
            'enable_background_processing' => 'yes',
            'enable_chunking' => 'yes',
            'keep_original_slug' => 'yes',
            'chunk_delay' => 5,
            'chunks_per_batch' => 5,
        );
        
        foreach ($default_settings as $key => $value) {
            // Only set if not already exists (to preserve existing settings)
            if ($this->get_setting($key) === '') {
                $this->update_setting($key, $value);
            }
        }
    }
    
    private function init_wpml_integration() {
        require_once LUMO_AITR_LITE_PATH . 'includes/class-wpml-integration.php';
        $this->wpml_integration = new Lumo_AITR_Lite_WPML_Integration('lumo_ai_translator', $this->plugin_name);
    }

    /**
     * Register AI translator after activation or when explicitly requested.
     */
    public function maybe_register_wpml_translator_on_boot() {
        global $sitepress;
        if (is_object($sitepress) && is_callable(array($sitepress, 'is_setup_complete')) && !$sitepress->is_setup_complete()) {
            return;
        }
        if (!get_option('lumo_ai_translator_pending_wpml_registration')) {
            return;
        }

        if (!is_admin() || !current_user_can('manage_options')) {
            return;
        }

        if (!$this->wpml_integration instanceof Lumo_AITR_Lite_WPML_Integration) {
            return;
        }

        $result = $this->wpml_integration->register_as_wpml_translator(true);
        if (!empty($result['success'])) {
            delete_option('lumo_ai_translator_pending_wpml_registration');
        }
    }

    /**
     * After activation, switch WPML to Classic Translation Editor once WPML is ready.
     * Keeps the pending flag if WPML is not active yet (e.g. installed later).
     */
    public function maybe_enable_wpml_classic_editor_on_boot() {
        if (!get_option('lumo_ai_translator_pending_classic_editor')) {
            return;
        }

        if (!$this->wpml_integration instanceof Lumo_AITR_Lite_WPML_Integration) {
            return;
        }

        if ($this->wpml_integration->enable_classic_translation_editor()) {
            delete_option('lumo_ai_translator_pending_classic_editor');
        }
    }

    /**
     * Ensure "Keep original URL slug" is ON by default (WPML Automated Translation behavior).
     * One-time force on 3.20.19+ so installs that never saw the checkbox still get correct slugs.
     * After that, the Settings checkbox remains the source of truth.
     */
    private function ensure_keep_original_slug_default() {
        $flag = 'lumo_ai_keep_original_slug_forced_yes_3_20_19';
        if (get_option($flag)) {
            return;
        }

        $this->update_setting('keep_original_slug', 'yes');
        update_option($flag, 1, false);
    }

    /**
     * Whether the current admin screen is WPML > Translators.
     *
     * @return bool
     */
    private function is_wpml_translators_admin_screen() {
        if (!is_admin()) {
            return false;
        }

        $page = isset($_GET['page']) ? sanitize_text_field(wp_unslash($_GET['page'])) : '';
        $sm = isset($_GET['sm']) ? sanitize_text_field(wp_unslash($_GET['sm'])) : '';

        return ($page === 'tm/menu/main.php' && $sm === 'translators');
    }

    /**
     * Enqueue button script on WPML Translators screen.
     *
     * @param string $hook Admin hook suffix.
     */
    public function enqueue_wpml_translators_scripts($hook) {
        if (!$this->is_wpml_translators_admin_screen()) {
            return;
        }

        if (!defined('ICL_SITEPRESS_VERSION') || !$this->wpml_integration instanceof Lumo_AITR_Lite_WPML_Integration) {
            return;
        }

        wp_enqueue_script(
            'lumo-ai-translator-lite-wpml-translators',
            LUMO_AITR_LITE_URL . 'assets/js/wpml-translators-button.js',
            array('jquery'),
            LUMO_AITR_LITE_VERSION,
            true
        );

        wp_localize_script(
            'lumo-ai-translator-lite-wpml-translators',
            'lumoWpmlTranslators',
            array(
                'ajax_url' => admin_url('admin-ajax.php'),
                'nonce' => wp_create_nonce('lumo_ai_translator_nonce'),
                'is_registered' => $this->wpml_integration->is_registered_as_wpml_translator(),
                'strings' => array(
                    'button_add' => __('Add Auto AI Translator', 'lumo-ai-translator-lite'),
                    'button_refresh' => __('Refresh Auto AI Translator', 'lumo-ai-translator-lite'),
                    'button_working' => __('Adding…', 'lumo-ai-translator-lite'),
                    'success' => __('Auto AI Translator For WPML is now available in WPML.', 'lumo-ai-translator-lite'),
                    'error' => __('Could not add Auto AI Translator For WPML. Please try again.', 'lumo-ai-translator-lite'),
                ),
            )
        );
    }

    /**
     * AJAX: Register Lumo AI Translator in WPML.
     */
    public function ajax_register_wpml_translator() {
        check_ajax_referer('lumo_ai_translator_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Unauthorized access', 'lumo-ai-translator-lite'));
        }

        if (!defined('ICL_SITEPRESS_VERSION')) {
            wp_send_json_error(__('WPML is not active.', 'lumo-ai-translator-lite'));
        }

        if (!$this->wpml_integration instanceof Lumo_AITR_Lite_WPML_Integration) {
            $this->init_wpml_integration();
        }

        if (!$this->wpml_integration instanceof Lumo_AITR_Lite_WPML_Integration) {
            wp_send_json_error(__('WPML integration is not available.', 'lumo-ai-translator-lite'));
        }

        $result = $this->wpml_integration->register_as_wpml_translator(true);

        if (empty($result['success'])) {
            wp_send_json_error(isset($result['message']) ? $result['message'] : __('Registration failed.', 'lumo-ai-translator-lite'));
        }

        wp_send_json_success(array(
            'message' => $result['message'],
            'already_registered' => !empty($result['already_registered']),
            'user_id' => isset($result['user_id']) ? (int) $result['user_id'] : 0,
        ));
    }
    
    private function init_ai_processor() {
        require_once LUMO_AITR_LITE_PATH . 'includes/class-chunk-manager.php';
        require_once LUMO_AITR_LITE_PATH . 'includes/class-ai-processor.php';
        new Lumo_AITR_Lite_Processor();
    }
    
    private function init_queue_system() {
        require_once LUMO_AITR_LITE_PATH . 'includes/class-queue-manager.php';
        $this->ensure_queue_schema_integrity();
        new Lumo_AITR_Lite_Queue_Manager($this->queue_table);
    }

    /**
     * Repair queue integrity issues on existing installs.
     */
    private function ensure_queue_schema_integrity() {
        global $wpdb;

        $queue_table = $wpdb->prefix . $this->queue_table;
        if ($wpdb->get_var("SHOW TABLES LIKE '$queue_table'") != $queue_table) {
            return;
        }

        $integrity_version = get_option('lumo_queue_schema_integrity_version', '');
        if ($integrity_version === LUMO_AITR_LITE_VERSION) {
            return;
        }

        $this->deduplicate_queue_rows();

        $unique_exists = $wpdb->get_var("SHOW INDEX FROM $queue_table WHERE Key_name = 'unique_job_id'");
        if (!$unique_exists) {
            $wpdb->query("ALTER TABLE $queue_table ADD UNIQUE KEY unique_job_id (job_id)");
            if (!empty($wpdb->last_error)) {
                lumoaitr_lite_log('[Lumo AI Translator] Failed to add unique queue index: ' . $wpdb->last_error);
            }
        }

        // One-time recovery (3.11.7): reset wrongly-failed jobs back to pending.
        // Previous version aggressively marked retry-exhausted pending jobs as 'failed'
        // and WPML-only failures consumed max_attempts too quickly.
        $recovered = $wpdb->query(
            "UPDATE $queue_table
             SET status = 'pending',
                 attempts = 0,
                 error_message = CONCAT(COALESCE(error_message, ''), ' [Recovered by v3.11.7]'),
                 updated_at = NOW()
             WHERE status = 'failed'
             AND (
                 error_message LIKE '%WPML%'
                 OR error_message LIKE '%Auto-stopped%'
                 OR error_message LIKE '%retry limit%'
             )"
        );
        if ($recovered > 0) {
            lumoaitr_lite_log('[Lumo AI Translator] v3.11.7 recovery: reset ' . $recovered . ' wrongly-failed jobs to pending');
            // Trigger processing for recovered jobs
            wp_schedule_single_event(time() + 5, 'lumo_process_translation_queue');
        }

        // Increase max_attempts for existing jobs that had the old default (5)
        $wpdb->query(
            "UPDATE $queue_table SET max_attempts = 10 WHERE max_attempts <= 5 AND status != 'completed'"
        );

        // Ensure recurring cron is healthy
        if (!wp_next_scheduled('lumo_process_translation_queue')) {
            wp_schedule_event(time() + 10, 'every_two_minutes', 'lumo_process_translation_queue');
        }

        update_option('lumo_queue_schema_integrity_version', LUMO_AITR_LITE_VERSION, false);
    }

    /**
     * Keep a single queue row per WPML job to prevent resume state from splitting.
     */
    private function deduplicate_queue_rows() {
        global $wpdb;

        $queue_table = $wpdb->prefix . $this->queue_table;
        $chunks_table = $wpdb->prefix . 'lumo_ai_translator_chunks';
        $logs_table = $wpdb->prefix . 'lumo_ai_translator_job_logs';

        $duplicate_job_ids = $wpdb->get_col(
            "SELECT job_id
             FROM $queue_table
             GROUP BY job_id
             HAVING COUNT(*) > 1
             LIMIT 100"
        );

        if (empty($duplicate_job_ids)) {
            return 0;
        }

        $fixed = 0;

        foreach ($duplicate_job_ids as $job_id) {
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT *
                 FROM $queue_table
                 WHERE job_id = %d
                 ORDER BY progress_percent DESC,
                          FIELD(status, 'processing', 'pending', 'completed', 'failed'),
                          updated_at DESC,
                          id DESC",
                $job_id
            ));

            if (count($rows) <= 1) {
                continue;
            }

            $keep = array_shift($rows);

            foreach ($rows as $duplicate) {
                $wpdb->query($wpdb->prepare("DELETE FROM $chunks_table WHERE queue_id = %d", $duplicate->id));
                $wpdb->update($logs_table, array('queue_id' => $keep->id), array('queue_id' => $duplicate->id), array('%d'), array('%d'));
                $wpdb->delete($queue_table, array('id' => $duplicate->id), array('%d'));
                $fixed++;
            }
        }

        if ($fixed > 0) {
            lumoaitr_lite_log('[Lumo AI Translator] Removed duplicate queue rows: ' . $fixed);
        }

        return $fixed;
    }
    
    private function init_logger() {
        require_once LUMO_AITR_LITE_PATH . 'includes/class-logger.php';
        require_once LUMO_AITR_LITE_PATH . 'includes/class-job-logger.php';
        new Lumo_AITR_Lite_Logger();
        // Ensure job logs table exists
        Lumo_AITR_Lite_Job_Logger::ensure_table_exists();
    }
    
    private function init_retranslate_title() {
        require_once LUMO_AITR_LITE_PATH . 'includes/class-retranslate-title.php';
        new Lumo_AITR_Lite_Retranslate_Title();
        
        // Also init full content re-translation
        require_once LUMO_AITR_LITE_PATH . 'includes/class-retranslate-content.php';
    }
    
    public function add_admin_menu() {
        \Lumo_WP_Menu::add_submenu(
            array(
                'page_title' => __('Auto AI Translator For WPML', 'lumo-ai-translator-lite'),
                'menu_title' => __('Auto AI Translator', 'lumo-ai-translator-lite'),
                'capability' => 'manage_options',
                'menu_slug'  => 'lumo-ai-translator-lite',
                'callback'   => array($this, 'admin_page'),
            )
        );

        // Register Queue under Lumo WP after the shared menu is built (priority 99).
        add_action('admin_menu', array($this, 'register_queue_submenu'), 100);
        
        // Hidden welcome page (no menu item)
        add_submenu_page(
            '',
            __('Welcome to Auto AI Translator For WPML', 'lumo-ai-translator-lite'),
            __('Welcome', 'lumo-ai-translator-lite'),
            'manage_options',
            'lumo-ai-translator-lite-welcome',
            array($this, 'render_welcome_page')
        );
    }

    /**
     * Settings and full edition links on the plugins screen.
     *
     * @param array $links Existing action links.
     * @return array
     */
    public function add_plugin_action_links($links) {
        $own = array(
            '<a href="' . esc_url(admin_url('admin.php?page=lumo-ai-translator-lite&tab=settings')) . '">' . esc_html__('Settings', 'lumo-ai-translator-lite') . '</a>',
            '<a href="' . esc_url(LUMO_AITR_LITE_UPGRADE_URL) . '" target="_blank" rel="noopener noreferrer">' . esc_html__('Full edition', 'lumo-ai-translator-lite') . '</a>',
        );

        return array_merge($own, (array) $links);
    }

    /**
     * Add Translation Queue as a nested (level-3) item under Lumo AI Translator.
     */
    public function register_queue_submenu() {
        if (!Lumo_AITR_Lite_Features::enabled('queue')) {
            return;
        }

        if (!class_exists('Lumo_WP_Menu')) {
            return;
        }

        $menu_title = '<span class="lumo-at-menu-child">'
            . '<span class="lumo-at-menu-branch" aria-hidden="true"></span>'
            . '<span class="lumo-at-menu-child-label">' . esc_html__('Queue', 'lumo-ai-translator-lite') . '</span>'
            . '</span>';

        add_submenu_page(
            \Lumo_WP_Menu::PARENT_SLUG,
            __('Queue', 'lumo-ai-translator-lite'),
            $menu_title,
            'manage_options',
            'lumo-ai-translator-lite-queue',
            array($this, 'admin_page_queue')
        );

        $this->place_queue_submenu_after_plugin();
    }

    /**
     * Move the Queue submenu item to sit right under Lumo AI Translator.
     */
    private function place_queue_submenu_after_plugin() {
        global $submenu;

        $parent = class_exists('Lumo_WP_Menu') ? \Lumo_WP_Menu::PARENT_SLUG : 'lumo-wp';
        if (empty($submenu[ $parent ]) || !is_array($submenu[ $parent ])) {
            return;
        }

        $queue_item = null;
        foreach ($submenu[ $parent ] as $index => $item) {
            if (isset($item[2]) && $item[2] === 'lumo-ai-translator-lite-queue') {
                $queue_item = $item;
                unset($submenu[ $parent ][ $index ]);
                break;
            }
        }

        if (!$queue_item) {
            return;
        }

        $rebuilt = array();
        $placed = false;
        foreach ($submenu[ $parent ] as $item) {
            $rebuilt[] = $item;
            if (isset($item[2]) && $item[2] === 'lumo-ai-translator-lite') {
                $rebuilt[] = $queue_item;
                $placed = true;
            }
        }

        if (!$placed) {
            array_unshift($rebuilt, $queue_item);
        }

        $submenu[ $parent ] = array_values($rebuilt);
    }

    /**
     * Nested Queue item under the plugin submenu.
     *
     * @param string $hook Current admin hook suffix.
     */
    public function enqueue_admin_global_assets($hook) {
        unset($hook);
        if (!current_user_can('manage_options')) {
            return;
        }

        wp_enqueue_style(
            'lumo-ai-translator-lite-nested-menu',
            LUMO_AITR_LITE_URL . 'assets/css/admin-nested-menu.css',
            array(),
            LUMO_AITR_LITE_VERSION
        );
    }

    /**
     * Resolve the active admin tab from page slug / query arg.
     *
     * @return string
     */
    private function get_current_admin_tab() {
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        if ($page === 'lumo-ai-translator-lite-queue') {
            return Lumo_AITR_Lite_Features::resolve_tab('queue');
        }

        $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : 'dashboard';

        return Lumo_AITR_Lite_Features::resolve_tab($tab);
    }

    /**
     * Admin page entry for the Translation Queue submenu.
     */
    public function admin_page_queue() {
        $_GET['tab'] = 'queue';
        $this->admin_page();
    }
    
    public function suppress_admin_notices() {
        $screen = get_current_screen();
        if ($screen && false !== strpos($screen->id, 'lumo-ai-translator-lite')) {
            remove_all_actions('admin_notices');
            remove_all_actions('all_admin_notices');
        }
    }

    /**
     * Redirect to welcome page on first activation
     */
    public function maybe_redirect_to_welcome() {
        // Only redirect on our plugin page
        if (!isset($_GET['page']) || 'lumo-ai-translator-lite' !== sanitize_text_field(wp_unslash($_GET['page']))) {
            return;
        }
        
        // Check if should show welcome page (first time)
        if (!get_option('lumo_ai_translator_welcome_shown')) {
            update_option('lumo_ai_translator_welcome_shown', true);
            $welcome = add_query_arg('page', 'lumo-ai-translator-lite-welcome', 'admin.php');
            wp_safe_redirect(admin_url($welcome));
            exit;
        }
    }
    
    /**
     * Render welcome page
     */
    public function render_welcome_page() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have sufficient permissions to access this page.', 'lumo-ai-translator-lite'));
        }
        
        // Include welcome view
        $view_file = LUMO_AITR_LITE_PATH . 'includes/welcome-page.php';
        if (file_exists($view_file)) {
            include $view_file;
        }
    }
    
    public function register_settings() {
        register_setting('lumo_ai_translator_settings', 'lumo_ai_translator_options', array(
            'sanitize_callback' => array($this, 'sanitize_settings_option'),
        ));
    }

    /**
     * Sanitize the registered options array.
     *
     * @param mixed $value Raw option value.
     * @return array
     */
    public function sanitize_settings_option($value) {
        if (!is_array($value)) {
            return array();
        }

        $clean = array();
        foreach ($value as $key => $item) {
            $key = sanitize_key($key);
            if (is_array($item)) {
                $clean[$key] = $this->sanitize_settings_option($item);
            } elseif (is_bool($item) || is_int($item) || is_float($item)) {
                $clean[$key] = $item;
            } else {
                $clean[$key] = sanitize_textarea_field((string) $item);
            }
        }

        return $clean;
    }
    
    public function admin_page() {
        // Auto-check for stuck processing on queue tab view
        $tab = $this->get_current_admin_tab();
        if ($tab === 'queue') {
            $this->auto_kickstart_stuck_processing();
        }
        
        require_once LUMO_AITR_LITE_PATH . 'includes/admin-page-modern.php';
    }
    
    /**
     * Automatically kickstart processing if jobs are stuck
     * NASA-GRADE: Uses queue table status as the source of truth, not transients
     */
    private function auto_kickstart_stuck_processing() {
        global $wpdb;
        $queue_table = $wpdb->prefix . $this->queue_table;
        $chunks_table = $wpdb->prefix . 'lumo_ai_translator_chunks';
        
        // Auto-heal stuck CHUNKS (3 minute timeout, preserve attempts)
        $stuck_chunks = $wpdb->query(
            "UPDATE $chunks_table 
             SET status = 'pending', error_message = 'Auto-healed by kickstart'
             WHERE status = 'processing' 
             AND updated_at < DATE_SUB(NOW(), INTERVAL 3 MINUTE)"
        );
        
        // Check if there are pending jobs
        $pending_count = $wpdb->get_var("SELECT COUNT(*) FROM $queue_table WHERE status = 'pending'");
        if ($pending_count == 0) {
            return; // Nothing to process
        }
        
        // Check if there's an ACTIVE chunk processing (updated within last 3 minutes)
        $active_chunks = $wpdb->get_var(
            "SELECT COUNT(*) FROM $chunks_table 
             WHERE status = 'processing' 
             AND updated_at > DATE_SUB(NOW(), INTERVAL 3 MINUTE)"
        );
        
        if ($active_chunks > 0) {
            return; // Chunk processing happening, don't interfere
        }
        
        // Auto-heal: Reset any stuck processing JOBS (older than 3 MINUTES)
        $stuck_jobs = $wpdb->query(
            "UPDATE $queue_table 
             SET status = 'pending', 
                 error_message = CONCAT(COALESCE(error_message, ''), ' [Auto-healed]'),
                 updated_at = NOW() 
             WHERE status = 'processing' 
             AND updated_at < DATE_SUB(NOW(), INTERVAL 3 MINUTE)"
        );
        
        // Clean up legacy transients (just in case)
        delete_transient('lumo_ai_translation_processing');
        delete_transient('lumo_ai_translation_heartbeat');
        delete_transient('lumo_ajax_bg_process_lock');
        
        // Trigger processing
        wp_schedule_single_event(time() + 1, 'lumo_process_translation_queue');
        $this->trigger_async_processing_safe();
    }
    
    public function enqueue_admin_scripts($hook) {
        // Only load on our admin pages
        if (strpos($hook, 'lumo-ai-translator-lite') === false) {
            return;
        }
        
        // Load welcome page CSS for welcome page
        if ($hook === 'admin_page_lumo-ai-translator-lite-welcome') {
            wp_enqueue_style('lumo-ai-translator-lite-welcome', LUMO_AITR_LITE_URL . 'assets/css/welcome.css', array(), LUMO_AITR_LITE_VERSION);
            return; // Don't load other assets on welcome page
        }
        
        wp_enqueue_script('lumo-ai-translator-lite-admin', LUMO_AITR_LITE_URL . 'assets/js/admin.js', array('jquery'), LUMO_AITR_LITE_VERSION, true);
        wp_enqueue_script('lumo-ai-translator-lite-queue', LUMO_AITR_LITE_URL . 'assets/js/queue-status.js', array('jquery'), LUMO_AITR_LITE_VERSION, true);

        // Queue tab helpers (no inline JS in PHP)
        $tab = $this->get_current_admin_tab();
        if ($tab === 'queue') {
            wp_enqueue_script('lumo-ai-translator-lite-queue-tab', LUMO_AITR_LITE_URL . 'assets/js/queue-tab.js', array('jquery', 'lumo-ai-translator-lite-admin'), LUMO_AITR_LITE_VERSION, true);
            
            // PERFORMANCE FIX: Use lightweight EXISTS queries instead of COUNT
            global $wpdb;
            $queue_table = $wpdb->prefix . 'lumo_ai_translator_queue';
            
            wp_localize_script('lumo-ai-translator-lite-queue-tab', 'lumoQueueTab', array(
                'current_status' => isset($_GET['status']) ? sanitize_text_field(wp_unslash($_GET['status'])) : 'all', // phpcs:ignore WordPress.Security.NonceVerification.Recommended
                'current_page' => isset($_GET['paged']) ? max(1, (int) $_GET['paged']) : 1,
                'has_pending_jobs' => (bool) $wpdb->get_var("SELECT 1 FROM $queue_table WHERE status = 'pending' LIMIT 1"),
                'has_processing_jobs' => (bool) $wpdb->get_var("SELECT 1 FROM $queue_table WHERE status = 'processing' LIMIT 1"),
                'strings' => array(
                    'no_activity_logs' => __('No activity logs yet.', 'lumo-ai-translator-lite'),
                    'failed_to_load_logs' => __('Failed to load logs.', 'lumo-ai-translator-lite'),
                    'time_ago_suffix' => __('ago', 'lumo-ai-translator-lite'),
                    'running' => __('Running...', 'lumo-ai-translator-lite'),
                    'confirm_reset_stuck' => __('This will reset all stuck jobs. Continue?', 'lumo-ai-translator-lite'),
                    'confirm_delete_job' => __('Delete this job?', 'lumo-ai-translator-lite'),
                    'confirm_clear_completed' => __('Clear all completed jobs?', 'lumo-ai-translator-lite'),
                    'confirm_retry_failed' => __('Retry all failed jobs?', 'lumo-ai-translator-lite'),
                    'confirm_clear_all' => __('WARNING: Delete ALL jobs?', 'lumo-ai-translator-lite'),
                    'confirm_cancel_wpml' => __('This will cancel ALL pending WPML jobs assigned to Auto AI Translator For WPML. Continue?', 'lumo-ai-translator-lite'),
                    'confirm_stop_reset_all' => __('This will reset all stuck jobs back to pending and clear all locks so they can start fresh. Nothing will be deleted. Continue?', 'lumo-ai-translator-lite'),
                ),
            ));

            wp_enqueue_script('lumo-ai-translator-lite-queue-actions', LUMO_AITR_LITE_URL . 'assets/js/queue-actions.js', array('jquery', 'lumo-ai-translator-lite-queue-tab'), LUMO_AITR_LITE_VERSION, true);
        }
        
        // Load modern CSS
        wp_enqueue_style('lumo-ai-translator-lite-admin', LUMO_AITR_LITE_URL . 'assets/css/admin-modern.css', array(), LUMO_AITR_LITE_VERSION);
        wp_enqueue_style('lumo-ai-translator-lite-fixes', LUMO_AITR_LITE_URL . 'assets/css/admin-modern-fix.css', array('lumo-ai-translator-lite-admin'), LUMO_AITR_LITE_VERSION);
        wp_enqueue_style('lumo-ai-translator-lite-tour', LUMO_AITR_LITE_URL . 'assets/css/tour-guide.css', array(), LUMO_AITR_LITE_VERSION);
        
        // Load Tour Guide JS
        wp_enqueue_script('lumo-ai-translator-lite-tour', LUMO_AITR_LITE_URL . 'assets/js/tour-guide.js', array(), LUMO_AITR_LITE_VERSION, true);
        
        // Localize script for AJAX
        wp_localize_script('lumo-ai-translator-lite-admin', 'lumo_ai_translator_ajax', array(
            'ajax_url' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('lumo_ai_translator_nonce'),
            'current_tab' => $this->get_current_admin_tab(),
            'auto_reload_interval_ms' => 60000,
            'features' => Lumo_AITR_Lite_Features::enabled_map(),
            'allowed_providers' => Lumo_AITR_Lite_Features::allowed_providers(),
            'strings' => array(
                'testing_connection' => __('Testing connection...', 'lumo-ai-translator-lite'),
                'test_connection' => __('Test connection', 'lumo-ai-translator-lite'),
                'connection_successful' => __('Connection successful!', 'lumo-ai-translator-lite'),
                'connection_failed' => __('Connection failed!', 'lumo-ai-translator-lite'),
                'processing' => __('Processing...', 'lumo-ai-translator-lite'),
                'fixing' => __('Fixing...', 'lumo-ai-translator-lite'),
                'confirm_retry' => __('Are you sure you want to retry all failed items?', 'lumo-ai-translator-lite'),
                'confirm_clean' => __('Are you sure you want to clean all completed items?', 'lumo-ai-translator-lite'),
            )
        ));

        if ($tab === 'dashboard') {
            wp_enqueue_style('lumo-ai-translator-lite-dashboard', LUMO_AITR_LITE_URL . 'assets/css/admin-dashboard.css', array('lumo-ai-translator-lite-admin'), LUMO_AITR_LITE_VERSION);
        }

        if ($tab === 'cron-setup') {
            $cron_secret = get_option('lumo_cron_secret_key');
            if (empty($cron_secret)) {
                $cron_secret = wp_generate_password(32, false);
                update_option('lumo_cron_secret_key', $cron_secret, false);
            }
            wp_enqueue_style('lumo-ai-translator-lite-cron', LUMO_AITR_LITE_URL . 'assets/css/admin-cron.css', array('lumo-ai-translator-lite-admin'), LUMO_AITR_LITE_VERSION);
            wp_enqueue_script('lumo-ai-translator-lite-cron', LUMO_AITR_LITE_URL . 'assets/js/admin-cron.js', array('jquery'), LUMO_AITR_LITE_VERSION, true);
            wp_localize_script('lumo-ai-translator-lite-cron', 'lumoCronSetup', array(
                'cronUrl' => rest_url('lumo-ai-translator-lite/v1/process') . '?key=' . rawurlencode((string) $cron_secret),
                'strings' => array(
                    'ok' => __('OK!', 'lumo-ai-translator-lite'),
                    'error' => __('Error', 'lumo-ai-translator-lite'),
                ),
            ));
        }

        if (current_user_can('manage_options')) {
            wp_enqueue_script('lumo-ai-translator-lite-debug', LUMO_AITR_LITE_URL . 'assets/js/debug-console.js', array(), LUMO_AITR_LITE_VERSION, true);
            wp_localize_script('lumo-ai-translator-lite-debug', 'lumoDebugConsole', array(
                'ajaxUrl' => admin_url('admin-ajax.php'),
                'nonce' => wp_create_nonce('lumo_debug_nonce'),
            ));
        }

        do_action('lumoaitr/admin/enqueue_assets', $hook, $tab);
    }
    
    public function ajax_process_translation() {
        check_ajax_referer('lumo_ai_translator_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Unauthorized access', 'lumo-ai-translator-lite'));
        }
        
        $job_id = intval($_POST['job_id'] ?? 0);
        
        if (!$job_id) {
            wp_send_json_error(__('Invalid job ID', 'lumo-ai-translator-lite'));
        }
        
        $processor = new Lumo_AITR_Lite_Processor();
        $result = $processor->process_job($job_id);
        
        if ($result['success']) {
            wp_send_json_success($result['data']);
        } else {
            wp_send_json_error($result['message']);
        }
    }
    
    public function ajax_test_ai_connection() {
        check_ajax_referer('lumo_ai_translator_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Unauthorized access', 'lumo-ai-translator-lite'));
        }
        
        $processor = new Lumo_AITR_Lite_Processor();
        $result = $processor->test_connection();
        
        if ($result['success']) {
            wp_send_json_success($result['message']);
        } else {
            wp_send_json_error($result['message']);
        }
    }
    
    public function ajax_retry_failed_items() {
        check_ajax_referer('lumo_ai_translator_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Unauthorized access', 'lumo-ai-translator-lite'));
        }
        
        $queue_manager = new Lumo_AITR_Lite_Queue_Manager($this->queue_table);
        $retried = $queue_manager->retry_failed_items();
        
        if ($retried > 0) {
            /* translators: %d is the number of failed queue items that were retried. */
            wp_send_json_success(sprintf(__('%d failed items retried successfully', 'lumo-ai-translator-lite'), $retried));
        } else {
            wp_send_json_error(__('No failed items to retry', 'lumo-ai-translator-lite'));
        }
    }
    
    public function ajax_clean_completed_items() {
        check_ajax_referer('lumo_ai_translator_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Unauthorized access', 'lumo-ai-translator-lite'));
        }
        
        $queue_manager = new Lumo_AITR_Lite_Queue_Manager($this->queue_table);
        $cleaned = $queue_manager->clean_all_completed_items(); // Use the new method that cleans ALL completed items
        
        if ($cleaned > 0) {
            /* translators: %d is the number of completed queue items that were removed. */
            wp_send_json_success(sprintf(__('%d completed items cleaned successfully', 'lumo-ai-translator-lite'), $cleaned));
        } else {
            wp_send_json_success(__('No completed items to clean', 'lumo-ai-translator-lite'));
        }
    }
    
    public function ajax_update_priority() {
        check_ajax_referer('lumo_ai_translator_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Unauthorized access', 'lumo-ai-translator-lite'));
        }
        
        $job_id = intval($_POST['job_id'] ?? 0);
        $priority = intval($_POST['priority'] ?? 0);
        
        if (!$job_id || !$priority) {
            wp_send_json_error(__('Invalid job ID or priority', 'lumo-ai-translator-lite'));
        }
        
        $queue_manager = new Lumo_AITR_Lite_Queue_Manager($this->queue_table);
        $updated = $queue_manager->update_job_priority($job_id, $priority);
        
        if ($updated) {
            wp_send_json_success(__('Priority updated successfully', 'lumo-ai-translator-lite'));
        } else {
            wp_send_json_error(__('Failed to update priority', 'lumo-ai-translator-lite'));
        }
    }
    
    public function ajax_refresh_queue() {
        check_ajax_referer('lumo_ai_translator_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Unauthorized access', 'lumo-ai-translator-lite'));
        }
        
        // Just return success - the page will reload
        wp_send_json_success(__('Queue refreshed successfully', 'lumo-ai-translator-lite'));
    }

    public function ajax_dismiss_setup_hero() {
        check_ajax_referer('lumo_ai_translator_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Unauthorized access', 'lumo-ai-translator-lite'));
        }

        update_user_meta(get_current_user_id(), 'lumoaitr_dismiss_setup_hero', '1');
        wp_send_json_success();
    }

    public function ajax_get_queue_data() {
        try {
            check_ajax_referer('lumo_ai_translator_nonce', 'nonce');
            
            if (!current_user_can('manage_options')) {
                wp_send_json_error(__('Unauthorized access', 'lumo-ai-translator-lite'));
                return;
            }
            
            // Get queue data
            $queue_manager = new Lumo_AITR_Lite_Queue_Manager('lumo_ai_translator_queue');
            
            if (!$queue_manager) {
                wp_send_json_error(__('Queue manager initialization failed', 'lumo-ai-translator-lite'));
                return;
            }
            
            $queue_items = $queue_manager->get_queue_items();
            $stats = $queue_manager->get_queue_stats();
            
            // Ensure we have arrays
            if (!is_array($queue_items)) {
                $queue_items = array();
            }
            
            if (!is_array($stats)) {
                $stats = array(
                    'total' => 0,
                    'pending' => 0,
                    'processing' => 0,
                    'completed' => 0,
                    'failed' => 0
                );
            }
            
            // Get content names and links for each job
            foreach ($queue_items as $item) {
                try {
                    $post_data = lumoaitr_lite_get_post_data_by_job_id($item->job_id);
                    $item->content_name = $post_data['title'];
                    $item->content_link = $post_data['edit_link'];
                    $item->post_id = $post_data['post_id'];
                    $item->content_type = isset($post_data['content_type']) ? $post_data['content_type'] : 'unknown';
                } catch (Exception $e) {
                    $item->content_name = 'Unknown Content';
                    $item->content_link = '';
                    $item->post_id = null;
                    $item->content_type = 'unknown';
                }
            }
            
            wp_send_json_success(array(
                'queue_items' => $queue_items,
                'stats' => $stats
            ));
            
        } catch (Exception $e) {
            lumoaitr_lite_log('Lumo AI Translator - ajax_get_queue_data error: ' . $e->getMessage());
            wp_send_json_error(array(
                'message' => __('Error loading queue data', 'lumo-ai-translator-lite'),
                'error' => $e->getMessage()
            ));
        }
    }

    public function ajax_get_queue_stats() {
        check_ajax_referer('lumo_ai_translator_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Unauthorized');
            return;
        }
        $queue_manager = new Lumo_AITR_Lite_Queue_Manager('lumo_ai_translator_queue');
        $stats = $queue_manager->get_queue_stats();
        wp_send_json_success(array('stats' => $stats));
    }

    /**
     * Get content name by job ID
     */
    private function get_content_name_by_job_id($job_id) {
        global $wpdb;
        
        // Get the original post information from WPML tables
        $job_data = $wpdb->get_row($wpdb->prepare("
            SELECT tj.job_id, tj.rid, ts.translation_id, ts.translation_package,
                   tr.element_id, tr.element_type, tr.language_code, tr.source_language_code
            FROM {$wpdb->prefix}icl_translate_job tj
            LEFT JOIN {$wpdb->prefix}icl_translation_status ts ON tj.rid = ts.rid
            LEFT JOIN {$wpdb->prefix}icl_translations tr ON ts.translation_id = tr.translation_id
            WHERE tj.job_id = %d
        ", $job_id));
        
        if (!$job_data || !$job_data->element_id) {
            return __('Unknown Content', 'lumo-ai-translator-lite');
        }
        
        // Get the original post using direct database query
        if (strpos($job_data->element_type, 'post_') === 0) {
            $post = $wpdb->get_row($wpdb->prepare("
                SELECT post_title FROM {$wpdb->posts} WHERE ID = %d
            ", $job_data->element_id));
            if ($post) {
                return $post->post_title ?: __('(No Title)', 'lumo-ai-translator-lite');
            }
        }
        
        // Fallback: try to get from translation package
        if (!empty($job_data->translation_package)) {
            $package_data = maybe_unserialize($job_data->translation_package);
            if (isset($package_data['contents']) && is_array($package_data['contents'])) {
                foreach ($package_data['contents'] as $content) {
                    if (isset($content['field_type']) && $content['field_type'] === 'title') {
                        return $content['field_data'] ?: __('(No Title)', 'lumo-ai-translator-lite');
                    }
                }
            }
        }
        
        return __('Unknown Content', 'lumo-ai-translator-lite');
    }
    
    public function ajax_reset_job() {
        check_ajax_referer('lumo_ai_translator_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Unauthorized access', 'lumo-ai-translator-lite'));
        }
        
        // Support both queue_id and job_id
        $queue_id = isset($_POST['queue_id']) ? intval($_POST['queue_id'] ?? 0) : 0;
        $job_id = isset($_POST['job_id']) ? intval($_POST['job_id'] ?? 0) : 0;
        
        if (!$queue_id && !$job_id) {
            wp_send_json_error(__('Invalid job ID', 'lumo-ai-translator-lite'));
        }
        
        global $wpdb;
        $queue_table = $wpdb->prefix . $this->queue_table;
        $chunks_table = $wpdb->prefix . 'lumo_ai_translator_chunks';
        
        // Use queue_id if provided, otherwise job_id
        $where = $queue_id ? array('id' => $queue_id) : array('job_id' => $job_id);
        $where_format = $queue_id ? array('%d') : array('%d');

        // If only queue_id is given, fetch job_id for chunk cleanup
        if ($queue_id && !$job_id) {
            $job_id = (int) $wpdb->get_var($wpdb->prepare("SELECT job_id FROM $queue_table WHERE id = %d", $queue_id));
        }
        
        $updated = $wpdb->update(
            $queue_table,
            array(
                'status' => 'pending',
                'attempts' => 0,
                'error_message' => null,
                'progress_percent' => 0,
                // Clear cached content so fresh data is loaded from WPML on retry
                'source_content' => null,
                'translated_content' => null,
                'updated_at' => current_time('mysql')
            ),
            $where,
            array('%s', '%d', '%s', '%d', '%s', '%s', '%s'),
            $where_format
        );
        
        // Also clear job logs for fresh start
        if ($queue_id && class_exists('Lumo_AITR_Lite_Job_Logger')) {
            Lumo_AITR_Lite_Job_Logger::clear_logs($queue_id);
        }

        // Clear existing chunks to prevent stale partial content reuse
        if ($job_id) {
            $wpdb->query($wpdb->prepare("DELETE FROM $chunks_table WHERE job_id = %d", $job_id));
        }
        
        if ($updated) {
            wp_send_json_success(__('Job reset successfully', 'lumo-ai-translator-lite'));
        } else {
            wp_send_json_error(__('Failed to reset job', 'lumo-ai-translator-lite'));
        }
    }
    
    public function ajax_delete_queue_item() {
        check_ajax_referer('lumo_ai_translator_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Unauthorized access', 'lumo-ai-translator-lite'));
        }
        
        global $wpdb;
        
        // Accept both queue_id and job_id for backward compatibility
        $queue_id = isset($_POST['queue_id']) ? intval($_POST['queue_id'] ?? 0) : 0;
        $job_id = isset($_POST['job_id']) ? intval($_POST['job_id'] ?? 0) : 0;
        
        // Also accept 'id' parameter
        if (!$queue_id && isset($_POST['id'])) {
            $queue_id = intval($_POST['id'] ?? 0);
        }
        
        if (!$queue_id && !$job_id) {
            wp_send_json_error(__('Invalid ID - no queue_id or job_id provided', 'lumo-ai-translator-lite'));
        }
        
        $queue_table = $wpdb->prefix . 'lumo_ai_translator_queue';
        $logs_table = $wpdb->prefix . 'lumo_ai_translator_job_logs';
        $chunks_table = $wpdb->prefix . 'lumo_ai_translator_chunks';
        
        $deleted = false;
        
        // Delete by queue_id (preferred) or job_id
        if ($queue_id) {
            // First get job_id if we need to delete chunks
            $job_info = $wpdb->get_row($wpdb->prepare("SELECT job_id FROM $queue_table WHERE id = %d", $queue_id));
            
            // Delete from queue
            $deleted = $wpdb->query($wpdb->prepare("DELETE FROM $queue_table WHERE id = %d", $queue_id));
            
            // Delete logs
            $wpdb->query($wpdb->prepare("DELETE FROM $logs_table WHERE queue_id = %d", $queue_id));
            
            // Delete chunks if we have job_id
            if ($job_info && $job_info->job_id) {
                $wpdb->query($wpdb->prepare("DELETE FROM $chunks_table WHERE job_id = %d", $job_info->job_id));
            }
        } else if ($job_id) {
            // Get queue_id first
            $queue_info = $wpdb->get_row($wpdb->prepare("SELECT id FROM $queue_table WHERE job_id = %d", $job_id));
            
            // Delete from queue by job_id
            $deleted = $wpdb->query($wpdb->prepare("DELETE FROM $queue_table WHERE job_id = %d", $job_id));
            
            // Delete logs if we have queue_id
            if ($queue_info && $queue_info->id) {
                $wpdb->query($wpdb->prepare("DELETE FROM $logs_table WHERE queue_id = %d", $queue_info->id));
            }
            
            // Delete chunks
            $wpdb->query($wpdb->prepare("DELETE FROM $chunks_table WHERE job_id = %d", $job_id));
        }
        
        if ($deleted) {
            wp_send_json_success(__('Queue item deleted successfully', 'lumo-ai-translator-lite'));
        } else {
            wp_send_json_error(__('Failed to delete queue item or item not found', 'lumo-ai-translator-lite'));
        }
    }
    
    /**
     * AJAX handler for cleaning orphan jobs (jobs that don't exist in WPML anymore)
     */
    public function ajax_clean_orphan_jobs() {
        check_ajax_referer('lumo_ai_translator_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Unauthorized access', 'lumo-ai-translator-lite'));
        }
        
        global $wpdb;
        
        // Get all queue items
        $queue_manager = new Lumo_AITR_Lite_Queue_Manager($this->queue_table);
        $table_name = $wpdb->prefix . $this->queue_table;
        $queue_items = $wpdb->get_results("
            SELECT id, job_id 
            FROM {$table_name}
            ORDER BY id DESC
        ");
        
        $deleted_count = 0;
        $checked_count = 0;
        
        foreach ($queue_items as $item) {
            $checked_count++;
            
            // Check if job exists in WPML
            $wpml_job = $wpdb->get_var($wpdb->prepare("
                SELECT job_id 
                FROM {$wpdb->prefix}icl_translate_job 
                WHERE job_id = %d
            ", $item->job_id));
            
            // If not found in WPML, delete from queue
            if (!$wpml_job) {
                $deleted = $wpdb->delete(
                    $table_name,
                    array('id' => $item->id),
                    array('%d')
                );
                
                if ($deleted) {
                    $deleted_count++;
                }
            }
        }
        
        if ($deleted_count > 0) {
            wp_send_json_success(sprintf(
                /* translators: 1: number of jobs checked, 2: number of orphan jobs removed. */
                __('Checked %1$d jobs, cleaned %2$d orphan jobs successfully', 'lumo-ai-translator-lite'),
                $checked_count,
                $deleted_count
            ));
        } else {
            wp_send_json_success(sprintf(
                /* translators: %d is the number of jobs that were checked. */
                __('Checked %d jobs, no orphan jobs found', 'lumo-ai-translator-lite'),
                $checked_count
            ));
        }
    }
    
    /**
     * AJAX handler for FULL RESET - Delete ALL queue items and ALL WPML jobs
     */
    public function ajax_reset_everything() {
        check_ajax_referer('lumo_ai_translator_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Unauthorized access', 'lumo-ai-translator-lite'));
        }
        
        global $wpdb;
        
        $queue_table = $wpdb->prefix . $this->queue_table;

        // 1. Release all locks and transients so nothing blocks processing
        $lock_name = 'lumo_ai_queue_' . substr(md5(ABSPATH), 0, 8);
        $wpdb->query($wpdb->prepare("SELECT RELEASE_LOCK(%s)", $lock_name));

        delete_transient('lumo_ai_translation_processing');
        delete_transient('lumo_ai_translation_heartbeat');
        delete_transient('lumo_ajax_bg_process_lock');
        delete_transient('lumo_cron_check_valid');
        delete_transient('lumo_queue_trigger_throttle');
        delete_transient('lumo_ai_processing_lock');
        delete_transient('lumo_ai_auto_process_lock');

        $chunks_table = $wpdb->prefix . 'lumo_ai_translator_chunks';

        // 2. Reset stuck "processing" jobs back to pending (full clean slate)
        $processing_reset = (int) $wpdb->query(
            "UPDATE `{$queue_table}` 
             SET status = 'pending', attempts = 0, error_message = NULL,
                 progress_percent = 0, translated_content = NULL, updated_at = NOW() 
             WHERE status = 'processing'"
        );

        // 3. Reset "failed" jobs back to pending (full clean slate)
        $failed_reset = (int) $wpdb->query(
            "UPDATE `{$queue_table}` 
             SET status = 'pending', attempts = 0, error_message = NULL,
                 progress_percent = 0, translated_content = NULL, updated_at = NOW() 
             WHERE status = 'failed'"
        );

        // 4. Reset stuck "pending" jobs that hit the retry cap
        $retry_blocked_reset = (int) $wpdb->query(
            "UPDATE `{$queue_table}` 
             SET attempts = 0, error_message = NULL,
                 progress_percent = 0, translated_content = NULL, updated_at = NOW() 
             WHERE status = 'pending' AND attempts >= max_attempts"
        );

        // 5. Full clean slate for ALL pending jobs (clear stale progress/partial data)
        $pending_cleaned = (int) $wpdb->query(
            "UPDATE `{$queue_table}` 
             SET attempts = 0, error_message = NULL,
                 progress_percent = 0, translated_content = NULL, updated_at = NOW() 
             WHERE status = 'pending' AND (progress_percent > 0 OR translated_content IS NOT NULL OR attempts > 0)"
        );

        // 6. Clear ALL chunk progress AND job logs so jobs start completely fresh
        $logs_table = $wpdb->prefix . 'lumo_ai_translator_job_logs';
        $reset_ids = $wpdb->get_col(
            "SELECT id FROM `{$queue_table}` WHERE status = 'pending'"
        );
        if (!empty($reset_ids)) {
            $ids_in = implode(',', array_map('intval', $reset_ids));
            $wpdb->query("DELETE FROM `{$chunks_table}` WHERE queue_id IN ({$ids_in})");
            $wpdb->query("DELETE FROM `{$logs_table}` WHERE queue_id IN ({$ids_in})");
        }

        // 7. Clear WPML caches
        delete_transient('icl_translators_cached');
        wp_cache_delete('blog_translators', 'wpml');

        // 7. Make sure cron is healthy and trigger processing immediately
        wp_clear_scheduled_hook('lumo_process_translation_queue');
        wp_schedule_event(time(), 'every_two_minutes', 'lumo_process_translation_queue');
        wp_schedule_single_event(time(), 'lumo_process_translation_queue');

        $total_reset = $processing_reset + $failed_reset + $retry_blocked_reset + $pending_cleaned;

        // 9. Trigger async processing BEFORE sending response (wp_send_json_success calls die())
        $this->trigger_async_processing_safe();

        wp_send_json_success(array(
            'message' => sprintf(
                /* translators: 1: total jobs reset, 2: jobs that were processing, 3: jobs that had failed, 4: jobs blocked by the retry limit, 5: pending jobs cleaned. */
                __('Reset done! %1$d jobs fully reset and processing started (%2$d processing, %3$d failed, %4$d retry-blocked, %5$d pending cleaned). All locks and progress cleared.', 'lumo-ai-translator-lite'),
                $total_reset,
                $processing_reset,
                $failed_reset,
                $retry_blocked_reset,
                $pending_cleaned
            ),
        ));
    }
    
    public function ajax_load_queue_content() {
        check_ajax_referer('lumo_ai_translator_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Unauthorized access', 'lumo-ai-translator-lite'));
        }
        
        ob_start();
        include LUMO_AITR_LITE_PATH . 'includes/queue-status-content.php';
        $content = ob_get_clean();
        
        wp_send_json_success(array(
            'content' => $content
        ));
    }
    
    public function ajax_process_single_job() {
        check_ajax_referer('lumo_ai_translator_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Unauthorized access', 'lumo-ai-translator-lite'));
        }
        
        $job_id = intval($_POST['job_id'] ?? 0);
        
        if (!$job_id) {
            wp_send_json_error(__('Invalid job ID', 'lumo-ai-translator-lite'));
        }
        
        // Get job details first
        global $wpdb;
        $queue_table = $wpdb->prefix . 'lumo_ai_translator_queue';
        $job = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM $queue_table WHERE job_id = %d",
            $job_id
        ));
        
        if (!$job) {
            wp_send_json_error(__('Job not found', 'lumo-ai-translator-lite'));
        }
        
        // Update status to processing
        $wpdb->update(
            $queue_table,
            array('status' => 'processing', 'updated_at' => current_time('mysql')),
            array('job_id' => $job_id),
            array('%s', '%s'),
            array('%d')
        );
        
        // Process the job
        $processor = new Lumo_AITR_Lite_Processor();
        $result = $processor->process_job($job_id, $job->id);
        
        if ($result['success']) {
            wp_send_json_success(array(
                'message' => __('Job processed successfully!', 'lumo-ai-translator-lite'),
                'job_id' => $job_id,
                'status' => 'completed'
            ));
        } else {
            // Update back to failed
            $wpdb->update(
                $queue_table,
                array('status' => 'failed', 'error_message' => $result['message'], 'updated_at' => current_time('mysql')),
                array('job_id' => $job_id),
                array('%s', '%s', '%s'),
                array('%d')
            );
            
            wp_send_json_error(array(
                'message' => $result['message'],
                'job_id' => $job_id,
                'status' => 'failed'
            ));
        }
    }
    
    /**
     * 🚀 IMPROVED: Async Manual Process Queue
     * This method only triggers background processing and returns response immediately
     * Actual processing happens in background
     */
    public function ajax_manual_process_queue() {
        check_ajax_referer('lumo_ai_translator_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Unauthorized access', 'lumo-ai-translator-lite'));
        }
        
        try {
            // Step 1: Get count of pending jobs only (fast)
            global $wpdb;
            $queue_table = $wpdb->prefix . $this->queue_table;
            $pending_count = $wpdb->get_var("SELECT COUNT(*) FROM $queue_table WHERE status = 'pending'");
            
            if ($pending_count == 0) {
                wp_send_json_success(array(
                    'message' => __('✓ No pending items in queue', 'lumo-ai-translator-lite'),
                    'pending' => 0,
                    'triggered' => false
                ));
                return;
            }
            
            // Step 2: Trigger background processing (immediate & async)
            $this->trigger_background_processing();
            
            // Step 3: Return response immediately (no waiting!)
            wp_send_json_success(array(
                'message' => sprintf(
                    /* translators: %d is the number of jobs waiting in the queue. */
                    __('🚀 Background processing started! %d jobs in queue will be processed automatically.', 'lumo-ai-translator-lite'),
                    $pending_count
                ),
                'pending' => $pending_count,
                'triggered' => true,
                'info' => __('Processing will continue in background. Refresh this page in a few moments to see progress.', 'lumo-ai-translator-lite')
            ));
            
        } catch (Exception $e) {
            wp_send_json_error(__('Processing failed: ', 'lumo-ai-translator-lite') . $e->getMessage());
        }
    }
    
    /**
     * Trigger background processing immediately
     * This method triggers cron execution immediately without waiting
     */
    private function trigger_background_processing() {
        lumoaitr_lite_log('[Lumo AI Translator] 🚀 Triggering background processing...');
        
        // Method 1: Fire direct loopback triggers immediately.
        $this->trigger_async_processing_safe();
        
        // Method 2: Schedule a single event for right now (fallback for future runs)
        wp_schedule_single_event(time() + 5, 'lumo_process_translation_queue');
        
        lumoaitr_lite_log('[Lumo AI Translator] 🚀 Background processing triggered');
    }
    
    /**
     * Trigger async processing via HTTP request (non-blocking)
     * This spawns a new PHP process to handle background work
     */
    private function trigger_async_processing() {
        $this->trigger_async_processing_safe();
    }
    
    /**
     * Background processing handler (runs in background without blocking)
     * NASA-GRADE: No separate lock needed - process_background_queue() uses MySQL GET_LOCK
     */
    public function ajax_background_process_queue() {
        // Close connection immediately so HTTP request returns fast
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        } else {
            // For non-FastCGI servers
            @ob_end_clean();
            header("Connection: close");
            ignore_user_abort(true);
            ob_start();
            echo ' ';
            $size = ob_get_length();
            header("Content-Length: $size");
            ob_end_flush();
            flush();
        }
        
        // Process in background - MySQL lock handles concurrency
        try {
            $this->process_background_queue();
            $this->chain_next_processing();
        } catch (Exception $e) {
            lumoaitr_lite_log('[Lumo AI Translator] AJAX background error: ' . $e->getMessage());
        } catch (Error $e) {
            lumoaitr_lite_log('[Lumo AI Translator] AJAX background fatal: ' . $e->getMessage());
        }
        
        exit;
    }
    
    /**
     * Record cron execution timestamps (optional, only in WP_DEBUG)
     */
    public function log_cron_execution() {
        if (!defined('WP_DEBUG') || !WP_DEBUG) {
            return;
        }

        // Record execution time to database option (persistent)
        $last_runs = get_option('lumo_cron_last_runs', array());
        $last_runs[] = array(
            'time' => current_time('mysql'),
            'timestamp' => time(),
            'source' => defined('DOING_CRON') ? 'wp-cron' : (defined('DOING_AJAX') ? 'ajax' : 'unknown')
        );
        
        // Keep only last 20 runs
        if (count($last_runs) > 20) {
            $last_runs = array_slice($last_runs, -20);
        }
        update_option('lumo_cron_last_runs', $last_runs);
    }
    
    /**
     * Diagnostic endpoint for checking cron health (Enhanced)
     */
    public function ajax_cron_diagnostic() {
        global $wpdb;
        
        $queue_table = $wpdb->prefix . $this->queue_table;
        
        // Gather diagnostic info
        $diagnostic = array(
            'current_time' => current_time('mysql'),
            'server_time' => gmdate('Y-m-d H:i:s'),
            'timezone' => wp_timezone_string(),
            'wp_cron_disabled' => defined('DISABLE_WP_CRON') && (bool) constant('DISABLE_WP_CRON'),
            'alternate_wp_cron' => defined('ALTERNATE_WP_CRON') && (bool) constant('ALTERNATE_WP_CRON'),
            'doing_cron' => defined('DOING_CRON') && DOING_CRON,
            'php_sapi' => php_sapi_name(),
            'next_scheduled' => wp_next_scheduled('lumo_process_translation_queue'),
            'next_scheduled_human' => wp_next_scheduled('lumo_process_translation_queue') 
                ? gmdate('Y-m-d H:i:s', wp_next_scheduled('lumo_process_translation_queue')) 
                : 'NOT SCHEDULED',
            'last_runs' => get_option('lumo_cron_last_runs', array()),
            'processing_lock' => get_transient('lumo_ai_translation_processing'),
            'heartbeat' => get_transient('lumo_ai_translation_heartbeat'),
            'heartbeat_age' => get_transient('lumo_ai_translation_heartbeat') ? (time() - get_transient('lumo_ai_translation_heartbeat')) . 's' : 'none',
            'ajax_lock' => get_transient('lumo_ajax_bg_process_lock'),
            'queue_stats' => array(
                'pending' => $wpdb->get_var("SELECT COUNT(*) FROM $queue_table WHERE status = 'pending'"),
                'actionable_pending' => $wpdb->get_var("SELECT COUNT(*) FROM $queue_table WHERE status = 'pending' AND attempts < max_attempts"),
                'retry_blocked_pending' => $wpdb->get_var("SELECT COUNT(*) FROM $queue_table WHERE status = 'pending' AND attempts >= max_attempts"),
                'processing' => $wpdb->get_var("SELECT COUNT(*) FROM $queue_table WHERE status = 'processing'"),
                'completed' => $wpdb->get_var("SELECT COUNT(*) FROM $queue_table WHERE status = 'completed'"),
                'failed' => $wpdb->get_var("SELECT COUNT(*) FROM $queue_table WHERE status = 'failed'"),
            ),
            'max_execution_time' => ini_get('max_execution_time'),
            'memory_limit' => ini_get('memory_limit'),
        );
        
        // Check if cron is stale (scheduled but in the past)
        if ($diagnostic['next_scheduled'] && $diagnostic['next_scheduled'] < time()) {
            $diagnostic['cron_status'] = 'STALE - Cron scheduled but not running!';
            $diagnostic['stale_seconds'] = time() - $diagnostic['next_scheduled'];
        } elseif (!$diagnostic['next_scheduled']) {
            $diagnostic['cron_status'] = 'NOT SCHEDULED';
        } else {
            $diagnostic['cron_status'] = 'OK - Scheduled';
            $diagnostic['seconds_until_next'] = $diagnostic['next_scheduled'] - time();
        }
        
        // Loopback test
        $diagnostic['loopback_test'] = $this->test_loopback();
        
        // Check all scheduled cron events
        $crons = _get_cron_array();
        $lumo_crons = array();
        if (is_array($crons)) {
            foreach ($crons as $timestamp => $cronhooks) {
                foreach ($cronhooks as $hook => $args) {
                    if (strpos($hook, 'lumo_') === 0) {
                        $lumo_crons[] = array(
                            'hook' => $hook,
                            'time' => gmdate('Y-m-d H:i:s', $timestamp),
                            'timestamp' => $timestamp
                        );
                    }
                }
            }
        }
        $diagnostic['lumo_cron_events'] = $lumo_crons;
        
        wp_send_json_success($diagnostic);
    }
    
    /**
     * Test if loopback requests work
     */
    private function test_loopback() {
        $test_url = admin_url('admin-ajax.php');
        
        $response = wp_remote_post($test_url, array(
            'timeout' => 10,
            'blocking' => true,
            'sslverify' => false,
            'body' => array(
                'action' => 'lumo_loopback_test'
            )
        ));
        
        if (is_wp_error($response)) {
            return array(
                'success' => false,
                'error' => $response->get_error_message()
            );
        }
        
        $code = wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);
        
        return array(
            'success' => $code === 200,
            'http_code' => $code,
            'body_preview' => substr($body, 0, 100)
        );
    }
    
    /**
     * Loopback test responder
     */
    public function ajax_loopback_test() {
        wp_send_json_success(array('loopback' => 'ok', 'time' => time()));
    }
    
    /**
     * Direct processing trigger - bypasses WP Cron entirely
     * Use this if WP Cron is not working properly
     */
    public function ajax_direct_process() {
        check_ajax_referer('lumo_ai_translator_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Unauthorized');
        }
        
        // Clear any locks first
        delete_transient('lumo_ai_translation_processing');
        delete_transient('lumo_ajax_bg_process_lock');
        
        // Check pending count
        global $wpdb;
        $queue_table = $wpdb->prefix . $this->queue_table;
        $pending_count = $wpdb->get_var("SELECT COUNT(*) FROM $queue_table WHERE status = 'pending'");
        
        if ($pending_count == 0) {
            wp_send_json_success(array(
                'message' => 'No pending jobs in queue',
                'processed' => 0
            ));
        }
        
        // Process directly (synchronously) - limited to 1 job for safety
        try {
            if (!class_exists('Lumo_AITR_Lite_Queue_Manager')) {
                require_once LUMO_AITR_LITE_PATH . 'includes/class-queue-manager.php';
            }
            if (!class_exists('Lumo_AITR_Lite_Processor')) {
                require_once LUMO_AITR_LITE_PATH . 'includes/class-ai-processor.php';
            }
            
            $queue_manager = new Lumo_AITR_Lite_Queue_Manager($this->queue_table);
            
            // Get only ONE pending job
            $queue_item = $wpdb->get_row(
                "SELECT * FROM $queue_table WHERE status = 'pending' ORDER BY priority ASC, created_at ASC LIMIT 1"
            );
            
            if (!$queue_item) {
                wp_send_json_success(array('message' => 'No pending jobs', 'processed' => 0));
            }
            
            // Mark as processing
            $wpdb->update(
                $queue_table,
                array('status' => 'processing', 'updated_at' => current_time('mysql')),
                array('id' => $queue_item->id),
                array('%s', '%s'),
                array('%d')
            );
            
            // Process the job
            $ai_processor = new Lumo_AITR_Lite_Processor();
            $result = $ai_processor->process_job($queue_item->job_id, $queue_item->id);
            
            if ($result['success']) {
                wp_send_json_success(array(
                    'message' => 'Job #' . $queue_item->job_id . ' completed!',
                    'processed' => 1,
                    'status' => 'completed',
                    'remaining' => max(0, $pending_count - 1)
                ));
            } else if (isset($result['partial']) && $result['partial']) {
                // Partial progress is SUCCESS - job will continue
                $wpdb->update(
                    $queue_table,
                    array('status' => 'pending', 'updated_at' => current_time('mysql')),
                    array('id' => $queue_item->id)
                );
                wp_send_json_success(array(
                    'message' => 'Job #' . $queue_item->job_id . ' in progress...',
                    'processed' => 0,
                    'status' => 'partial',
                    'progress' => isset($result['progress']) ? $result['progress'] : null,
                    'remaining' => $pending_count
                ));
            } else {
                // Error but will retry
                $wpdb->update(
                    $queue_table,
                    array('status' => 'pending', 'updated_at' => current_time('mysql')),
                    array('id' => $queue_item->id)
                );
                wp_send_json_success(array(
                    'message' => 'Job #' . $queue_item->job_id . ' error, retrying: ' . ($result['message'] ?? 'unknown'),
                    'processed' => 0,
                    'status' => 'retry',
                    'remaining' => $pending_count
                ));
            }
            
        } catch (Exception $e) {
            wp_send_json_error('Processing error: ' . $e->getMessage());
        }
    }
    
    /**
     * Clear all locks - useful when system gets stuck
     */
    public function ajax_clear_locks() {
        check_ajax_referer('lumo_ai_translator_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Unauthorized');
        }
        
        $cleared = array();
        
        // Clear processing lock
        if (get_transient('lumo_ai_translation_processing')) {
            delete_transient('lumo_ai_translation_processing');
            $cleared[] = 'processing_lock';
        }
        
        global $wpdb;
        $queue_table = $wpdb->prefix . $this->queue_table;
        
        // NASA-GRADE: Release MySQL advisory lock if held by this connection
        $lock_name = 'lumo_ai_queue_' . substr(md5(ABSPATH), 0, 8);
        $wpdb->query($wpdb->prepare("SELECT RELEASE_LOCK(%s)", $lock_name));
        $cleared[] = 'mysql_lock_released';
        
        // Clear legacy transient locks (cleanup old system)
        delete_transient('lumo_ai_translation_processing');
        delete_transient('lumo_ai_translation_heartbeat');
        delete_transient('lumo_ajax_bg_process_lock');
        delete_transient('lumo_cron_check_valid');
        $cleared[] = 'legacy_transients_cleared';
        $reset_count = $wpdb->query(
            "UPDATE $queue_table
             SET status = 'pending', attempts = 0
             WHERE status = 'processing'"
        );
        
        if ($reset_count > 0) {
            $cleared[] = $reset_count . ' stuck jobs reset';
        }

        $retry_recovered = $wpdb->query(
            "UPDATE $queue_table
             SET attempts = 0,
                 error_message = CONCAT(
                     COALESCE(error_message, ''),
                     CASE
                         WHEN COALESCE(error_message, '') = '' THEN ''
                         ELSE ' | '
                     END,
                     'Manual recovery: retry cap cleared'
                 ),
                 updated_at = NOW()
             WHERE status = 'pending'
             AND attempts >= max_attempts"
        );

        if ($retry_recovered > 0) {
            $cleared[] = $retry_recovered . ' retry-blocked pending jobs recovered';
        }
        
        // Reschedule cron if needed
        $cron_hook = 'lumo_process_translation_queue';
        if (!wp_next_scheduled($cron_hook)) {
            wp_schedule_event(time() + 30, 'every_two_minutes', $cron_hook);
            $cleared[] = 'cron rescheduled';
        }
        
        // Also trigger processing immediately if there are pending jobs
        $pending_count = $wpdb->get_var("SELECT COUNT(*) FROM $queue_table WHERE status = 'pending'");
        if ($pending_count > 0) {
            // Schedule immediate run
            wp_schedule_single_event(time() + 2, $cron_hook);
            // Also try async trigger
            $this->trigger_async_processing_safe();
            $cleared[] = 'processing triggered (' . $pending_count . ' pending)';
        }
        
        wp_send_json_success(array(
            'message' => empty($cleared) ? 'No locks to clear' : 'Cleared: ' . implode(', ', $cleared),
            'cleared' => $cleared
        ));
    }
    
    /**
     * Fix corrupted jobs - reload content from WPML with proper ZLIB decompression
     */
    public function ajax_fix_corrupted_jobs() {
        check_ajax_referer('lumo_ai_translator_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Unauthorized');
        }
        
        global $wpdb;
        $queue_table = $wpdb->prefix . $this->queue_table;
        
        // Get all pending/failed jobs
        $jobs = $wpdb->get_results(
            "SELECT id, job_id, source_content FROM $queue_table WHERE status IN ('pending', 'failed')"
        );
        
        if (empty($jobs)) {
            wp_send_json_success(array('message' => 'No jobs to fix', 'fixed' => 0));
        }
        
        $fixed = 0;
        $errors = array();
        
        foreach ($jobs as $job) {
            // Check if content looks corrupted (contains binary/unreadable characters)
            $content = $job->source_content;
            $decoded = json_decode($content, true);
            
            $is_corrupted = false;
            if ($decoded && is_array($decoded)) {
                foreach ($decoded as $item) {
                    if (isset($item['content'])) {
                        // Check for binary/corrupted content (non-UTF8 or control characters)
                        if (!mb_check_encoding($item['content'], 'UTF-8') || 
                            preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $item['content'])) {
                            $is_corrupted = true;
                            break;
                        }
                    }
                }
            }
            
            if (!$is_corrupted) {
                continue; // Skip non-corrupted jobs
            }
            
            // Reload from WPML
            $job_elements = $wpdb->get_results($wpdb->prepare("
                SELECT tid, field_type, field_data
                FROM {$wpdb->prefix}icl_translate
                WHERE job_id = %d AND field_data IS NOT NULL AND field_data != ''
            ", $job->job_id));
            
            if (empty($job_elements)) {
                $errors[] = "Job #{$job->job_id}: No WPML data found";
                continue;
            }
            
            $new_content = array();
            foreach ($job_elements as $element) {
                // Use proper ZLIB decoding
                $field_data = $this->decode_wpml_content($element->field_data);
                
                if (!empty($field_data)) {
                    $new_content[] = array(
                        'type' => $element->field_type,
                        'content' => $field_data,
                        'tid' => $element->tid
                    );
                }
            }
            
            if (empty($new_content)) {
                $errors[] = "Job #{$job->job_id}: All fields empty after decode";
                continue;
            }
            
            // Update queue
            $json_content = wp_json_encode($new_content, JSON_UNESCAPED_UNICODE);
            $update_result = $wpdb->update(
                $queue_table,
                array(
                    'source_content' => $json_content,
                    'status' => 'pending',
                    'error_message' => null,
                    'attempts' => 0
                ),
                array('id' => $job->id),
                array('%s', '%s', '%s', '%d'),
                array('%d')
            );
            
            if ($update_result !== false) {
                $fixed++;
            }
        }
        
        wp_send_json_success(array(
            'message' => sprintf('Fixed %d corrupted jobs', $fixed),
            'fixed' => $fixed,
            'errors' => $errors
        ));
    }
    
    /**
     * Reload ALL pending/failed jobs from WPML (force refresh content)
     */
    public function ajax_reload_all_jobs() {
        check_ajax_referer('lumo_ai_translator_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Unauthorized');
        }
        
        global $wpdb;
        $queue_table = $wpdb->prefix . $this->queue_table;
        
        // Get all pending/failed jobs
        $jobs = $wpdb->get_results(
            "SELECT id, job_id FROM $queue_table WHERE status IN ('pending', 'failed') LIMIT 100"
        );
        
        if (empty($jobs)) {
            wp_send_json_success(array('message' => 'No jobs to reload', 'reloaded' => 0));
        }
        
        $reloaded = 0;
        $errors = array();
        
        foreach ($jobs as $job) {
            // Get fresh content from WPML
            $job_elements = $wpdb->get_results($wpdb->prepare("
                SELECT tid, field_type, field_data
                FROM {$wpdb->prefix}icl_translate
                WHERE job_id = %d AND field_data IS NOT NULL AND field_data != ''
            ", $job->job_id));
            
            if (empty($job_elements)) {
                $errors[] = "Job #{$job->job_id}: No WPML data";
                continue;
            }
            
            $new_content = array();
            foreach ($job_elements as $element) {
                // Use proper ZLIB decoding
                $field_data = $this->decode_wpml_content($element->field_data);
                
                if (!empty($field_data)) {
                    $new_content[] = array(
                        'type' => $element->field_type,
                        'content' => $field_data,
                        'tid' => $element->tid
                    );
                }
            }
            
            if (empty($new_content)) {
                $errors[] = "Job #{$job->job_id}: All fields empty";
                continue;
            }
            
            // Update queue
            $json_content = wp_json_encode($new_content, JSON_UNESCAPED_UNICODE);
            $wpdb->update(
                $queue_table,
                array(
                    'source_content' => $json_content,
                    'status' => 'pending',
                    'error_message' => null,
                    'attempts' => 0
                ),
                array('id' => $job->id),
                array('%s', '%s', '%s', '%d'),
                array('%d')
            );
            
            $reloaded++;
        }
        
        wp_send_json_success(array(
            'message' => sprintf('Reloaded %d jobs from WPML', $reloaded),
            'reloaded' => $reloaded,
            'errors' => $errors
        ));
    }
    
    /**
     * Restore jobs from WPML using CORRECT decoding (base64 + zlib)
     */
    public function ajax_restore_from_wpml() {
        check_ajax_referer('lumo_ai_translator_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Unauthorized');
        }
        
        global $wpdb;
        $queue_table = $wpdb->prefix . $this->queue_table;
        
        // Get ALL jobs (including completed)
        $jobs = $wpdb->get_results(
            "SELECT id, job_id, status FROM $queue_table LIMIT 200"
        );
        
        if (empty($jobs)) {
            wp_send_json_success(array('message' => 'No jobs to restore', 'restored' => 0));
        }
        
        $restored = 0;
        $errors = array();
        
        foreach ($jobs as $job) {
            // Get fresh content from WPML
            $job_elements = $wpdb->get_results($wpdb->prepare("
                SELECT tid, field_type, field_data
                FROM {$wpdb->prefix}icl_translate
                WHERE job_id = %d AND field_data IS NOT NULL AND field_data != ''
            ", $job->job_id));
            
            if (empty($job_elements)) {
                $errors[] = "Job #{$job->job_id}: No WPML data";
                continue;
            }
            
            $new_content = array();
            foreach ($job_elements as $element) {
                $field_data = $this->decode_wpml_field_data($element->field_data);
                
                if (!empty($field_data)) {
                    $new_content[] = array(
                        'type' => $element->field_type,
                        'content' => $field_data,
                        'tid' => $element->tid
                    );
                }
            }
            
            if (empty($new_content)) {
                $errors[] = "Job #{$job->job_id}: All fields empty";
                continue;
            }
            
            // Update queue - keep original status for completed jobs
            $json_content = wp_json_encode($new_content, JSON_UNESCAPED_UNICODE);
            $new_status = ($job->status === 'completed') ? 'completed' : 'pending';
            
            $wpdb->update(
                $queue_table,
                array(
                    'source_content' => $json_content,
                    'status' => $new_status,
                    'error_message' => null
                ),
                array('id' => $job->id),
                array('%s', '%s', '%s'),
                array('%d')
            );
            
            $restored++;
        }
        
        wp_send_json_success(array(
            'message' => sprintf('Restored %d jobs from WPML', $restored),
            'restored' => $restored,
            'errors' => $errors
        ));
    }
    
    /**
     * Decode WPML field_data (base64 + zlib) - CORRECT METHOD
     */
    private function decode_wpml_field_data($raw) {
        if (empty($raw)) {
            return $raw;
        }
        
        // Check if base64
        $is_base64 = (base64_encode(base64_decode($raw, true)) === $raw);
        
        if (!$is_base64) {
            return $raw; // Plain text, return as-is
        }
        
        $decoded_raw = base64_decode($raw, true);
        if ($decoded_raw === false) {
            return $raw;
        }
        
        // Check for ZLIB header (0x78)
        if (strlen($decoded_raw) >= 2 && ord($decoded_raw[0]) === 0x78) {
            $decompressed = @gzuncompress($decoded_raw);
            if ($decompressed !== false) {
                return $decompressed;
            }
            
            // Try gzinflate as fallback
            $decompressed = @gzinflate(substr($decoded_raw, 2, -4));
            if ($decompressed !== false) {
                return $decompressed;
            }
        }
        
        // Not ZLIB, check if decoded is valid text
        if (mb_check_encoding($decoded_raw, 'UTF-8') && !preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $decoded_raw)) {
            return $decoded_raw;
        }
        
        // Return original if nothing worked
        return $raw;
    }
    
    /**
     * AJAX: Get translated post info for a completed job
     */
    public function ajax_get_translated_post() {
        check_ajax_referer('lumo_ai_translator_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Unauthorized');
        }
        
        $job_id = isset($_POST['job_id']) ? intval($_POST['job_id'] ?? 0) : 0;
        if (!$job_id) {
            wp_send_json_error('No job_id provided');
        }
        
        $result = $this->get_translated_post_from_job($job_id);
        
        if (!$result) {
            wp_send_json_error('Translated post not found. The job may not be completed yet.');
        }
        
        wp_send_json_success($result);
    }
    
    /**
     * Chain processing: If there are more pending jobs, trigger another background request
     * NASA-GRADE: No transient locks to clear - MySQL handles everything
     */
    private function chain_next_processing() {
        global $wpdb;
        $queue_table = $wpdb->prefix . $this->queue_table;
        
        // Check if there are more pending jobs
        $pending_count = $wpdb->get_var("SELECT COUNT(*) FROM $queue_table WHERE status = 'pending'");
        
        if ($pending_count > 0) {
            // Small delay to allow MySQL lock to fully release
            usleep(100000); // 0.1 second
            
            // Trigger next batch
            wp_schedule_single_event(time() + 1, 'lumo_process_translation_queue');
            $this->trigger_async_processing_safe();
            
        } else {
            lumoaitr_lite_log('[Lumo AI Translator] All jobs processed, chain complete');
        }
    }
    
    public function process_background_queue() {
        // ═══════════════════════════════════════════════════════════════════
        // NASA-GRADE LOCK SYSTEM v2.0
        // ═══════════════════════════════════════════════════════════════════
        // Uses MySQL GET_LOCK() for atomic, self-releasing locks
        // If PHP crashes or connection drops, lock is automatically released
        // No stale locks possible - guaranteed by database engine
        // ═══════════════════════════════════════════════════════════════════
        
        global $wpdb;
        $queue_table = $wpdb->prefix . $this->queue_table;
        
        // Step 1: Try to acquire MySQL advisory lock (atomic, auto-releases on disconnect)
        $lock_name = 'lumo_ai_queue_' . substr(md5(ABSPATH), 0, 8);
        $lock_timeout = 1; // Try for 1 second only - don't block
        
        $got_lock = $wpdb->get_var($wpdb->prepare(
            "SELECT GET_LOCK(%s, %d)",
            $lock_name,
            $lock_timeout
        ));
        
        if ($got_lock != 1) {
            // Another process has the lock - this is FINE, just skip
            lumoaitr_lite_log('[Lumo AI Translator] Another process is running (MySQL lock held), skipping...');
            return;
        }
        
        // Step 2: Auto-heal any stuck jobs BEFORE processing
        // Jobs in "processing" for more than 5 minutes are considered stuck
        $stuck_timeout = 5; // minutes - aggressive but safe
        $stuck_jobs = $wpdb->query($wpdb->prepare(
            "UPDATE $queue_table 
             SET status = 'pending', 
                 error_message = CONCAT(COALESCE(error_message, ''), ' [Auto-healed from stuck state]'),
                 updated_at = NOW()
             WHERE status = 'processing' 
             AND updated_at < DATE_SUB(NOW(), INTERVAL %d MINUTE)",
            $stuck_timeout
        ));
        
        // Legacy transient cleanup (remove old system)
        delete_transient('lumo_ai_translation_processing');
        delete_transient('lumo_ai_translation_heartbeat');
        delete_transient('lumo_ajax_bg_process_lock');
        
        try {
            // Initialize required classes
            if (!class_exists('Lumo_AITR_Lite_Queue_Manager')) {
                require_once LUMO_AITR_LITE_PATH . 'includes/class-queue-manager.php';
            }
            if (!class_exists('Lumo_AITR_Lite_Processor')) {
                require_once LUMO_AITR_LITE_PATH . 'includes/class-ai-processor.php';
            }
            
            $queue_manager = new Lumo_AITR_Lite_Queue_Manager($this->queue_table);
            $result = $queue_manager->process_queue();
            
            if ($result === 'partial' || $result === 'completed' || $result === 'has_more') {
                // Release lock BEFORE trigger so REST request can acquire it (fixes chain break on shared hosting)
                $wpdb->query($wpdb->prepare("SELECT RELEASE_LOCK(%s)", $lock_name));
                $this->schedule_immediate_continuation();
            }
            
        } catch (Exception $e) {
            lumoaitr_lite_log('[Lumo AI Translator] Background processing error: ' . $e->getMessage());
        } catch (Error $e) {
            lumoaitr_lite_log('[Lumo AI Translator] Background processing fatal: ' . $e->getMessage());
        } finally {
            // Release MySQL advisory lock (auto-releases anyway on disconnect, but be explicit)
            $wpdb->query($wpdb->prepare("SELECT RELEASE_LOCK(%s)", $lock_name));
        }
    }
    
    /**
     * Register REST API endpoint for external cron trigger
     * This allows server cron to directly trigger processing without relying on WP-Cron
     */
    public function register_cron_endpoint() {
        register_rest_route('lumo-ai-translator-lite/v1', '/process', array(
            'methods'  => 'GET',
            'callback' => array($this, 'rest_process_queue'),
            'permission_callback' => array($this, 'verify_cron_secret'),
        ));
    }
    
    /**
     * Verify cron secret key for REST endpoint security
     */
    public function verify_cron_secret($request) {
        $provided_key = $request->get_param('key');
        $stored_key = $this->get_cron_secret_key();
        
        // Allow if key matches OR if called from same server (loopback)
        if (is_string($provided_key) && '' !== $provided_key && hash_equals((string) $stored_key, $provided_key)) {
            return true;
        }
        
        // Also allow localhost/same-server requests for flexibility
        $server_ip = isset($_SERVER['SERVER_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['SERVER_ADDR'])) : '';
        $remote_ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';
        
        if ($remote_ip === '127.0.0.1' || $remote_ip === '::1' || $remote_ip === $server_ip) {
            return true;
        }
        
        return false;
    }
    
    /**
     * Get or generate cron secret key
     */
    private function get_cron_secret_key() {
        $key = get_option('lumo_cron_secret_key');
        
        if (empty($key)) {
            $key = wp_generate_password(32, false);
            update_option('lumo_cron_secret_key', $key, false);
        }
        
        return $key;
    }
    
    /**
     * REST API callback - directly process the queue
     * This is 100% safe because it uses the same process_background_queue method
     */
    public function rest_process_queue($request) {
        // Set unlimited execution time for this request
        @set_time_limit(0);
        @ini_set('max_execution_time', '0');
        
        // Check if there are pending jobs first
        global $wpdb;
        $queue_table = $wpdb->prefix . $this->queue_table;
        $pending = $wpdb->get_var("SELECT COUNT(*) FROM $queue_table WHERE status = 'pending'");
        $processing = $wpdb->get_var("SELECT COUNT(*) FROM $queue_table WHERE status = 'processing'");
        
        if ($pending == 0 && $processing == 0) {
            return new WP_REST_Response(array(
                'success' => true,
                'message' => 'No pending jobs',
                'pending' => 0,
                'processing' => 0,
            ), 200);
        }
        
        // Use the exact same method that works when you're on the page
        $this->process_background_queue();
        
        // Get updated counts
        $new_pending = $wpdb->get_var("SELECT COUNT(*) FROM $queue_table WHERE status = 'pending'");
        $completed = $wpdb->get_var("SELECT COUNT(*) FROM $queue_table WHERE status = 'completed'");
        
        return new WP_REST_Response(array(
            'success' => true,
            'message' => 'Queue processed',
            'pending_before' => (int) $pending,
            'pending_after' => (int) $new_pending,
            'completed' => (int) $completed,
            'processed' => (int) $pending - (int) $new_pending,
        ), 200);
    }
    
    /**
     * Schedule immediate continuation of processing
     */
    private function schedule_immediate_continuation() {
        global $wpdb;
        $queue_table = $wpdb->prefix . $this->queue_table;
        
        // Check if there are pending jobs
        $pending = $wpdb->get_var("SELECT COUNT(*) FROM $queue_table WHERE status = 'pending'");
        
        if ($pending > 0) {
            wp_schedule_single_event(time() + 5, 'lumo_process_translation_queue');
            $this->trigger_async_processing_safe();
            lumoaitr_lite_log('[Lumo AI Translator] Scheduled continuation for ' . $pending . ' pending jobs');
        }
    }
    
    /**
     * Safe async trigger - multiple fallbacks for shared hosting
     * CRITICAL: REST endpoint first - wp-cron.php often BLOCKED on shared hosts!
     * Timeout 5s (was 0.01) - 0.01s fails before connection establishes
     */
    private function trigger_async_processing_safe() {
        $cron_key = get_option('lumo_cron_secret_key', '');
        if (empty($cron_key)) {
            $cron_key = wp_generate_password(32, false);
            update_option('lumo_cron_secret_key', $cron_key, false);
        }
        // blocking=true + short timeout: ensures request reaches server (blocking=false often fails on shared hosts)
        $trigger_args = array(
            'timeout'   => 3,
            'blocking'  => true,
            'sslverify' => false,
            'headers'   => array('Cache-Control' => 'no-cache', 'Connection' => 'close'),
        );

        // 1. REST endpoint - most reliable on shared hosting (wp-cron often blocked)
        $rest_url = rest_url('lumo-ai-translator-lite/v1/process') . '?key=' . urlencode($cron_key);
        $result = wp_remote_get($rest_url, $trigger_args);
        if (!is_wp_error($result)) {
            lumoaitr_lite_log('[Lumo AI Translator] Async trigger dispatched via REST');
            return;
        }
        if (is_wp_error($result) && (strpos($result->get_error_message(), 'timeout') !== false || strpos($result->get_error_message(), 'cURL error 28') !== false)) {
            lumoaitr_lite_log('[Lumo AI Translator] REST trigger sent (timeout ok - server processing in background)');
            return;
        }
        lumoaitr_lite_log('[Lumo AI Translator] REST trigger failed: ' . $result->get_error_message());

        $result = wp_remote_get(site_url('wp-cron.php?doing_wp_cron=' . time()), $trigger_args);
        if (!is_wp_error($result)) {
            lumoaitr_lite_log('[Lumo AI Translator] Async trigger dispatched via wp-cron');
            return;
        }
        lumoaitr_lite_log('[Lumo AI Translator] wp-cron trigger failed: ' . $result->get_error_message());

        $result = wp_remote_post(admin_url('admin-ajax.php'), array_merge($trigger_args, array(
            'body' => array('action' => 'lumo_background_process_queue'),
        )));
        if (!is_wp_error($result)) {
            lumoaitr_lite_log('[Lumo AI Translator] Async trigger dispatched via admin-ajax');
            return;
        }
        lumoaitr_lite_log('[Lumo AI Translator] All triggers failed - scheduling cron fallback');
        wp_schedule_single_event(time(), 'lumo_process_translation_queue');
    }
    
    /**
     * Trigger next cron run immediately for resume
     */
    private function trigger_next_cron_immediately() {
        // Clear all locks first
        delete_transient('lumo_ai_translation_processing');
        delete_transient('lumo_ai_translation_heartbeat');
        delete_transient('lumo_ajax_bg_process_lock');
        
        // Schedule to run in 3 seconds (was 10)
        wp_schedule_single_event(time() + 3, 'lumo_process_translation_queue');
        
        // Also trigger async as backup
        $this->trigger_async_processing_safe();
        
        lumoaitr_lite_log('[Lumo AI Translator] Next cron scheduled in 3 seconds for resume');
    }
    
    public function process_scheduled_job($job_id) {
        if (!$job_id) {
            return;
        }

        // Prefer the shared WPML integration instance (also registered on lumo_process_new_job).
        if (!$this->wpml_integration instanceof Lumo_AITR_Lite_WPML_Integration) {
            $this->init_wpml_integration();
        }

        if ($this->wpml_integration instanceof Lumo_AITR_Lite_WPML_Integration) {
            $this->wpml_integration->queue_ai_job_from_wpml((int) $job_id, false);
        }
    }
    
    /**
     * 🔧 AJAX handler for resetting stuck jobs in processing status
     */
    public function ajax_reset_stale_jobs() {
        check_ajax_referer('lumo_ai_translator_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Unauthorized access', 'lumo-ai-translator-lite'));
        }
        
        $queue_manager = new Lumo_AITR_Lite_Queue_Manager($this->queue_table);
        
        // Get count before reset
        $stale_count = $queue_manager->get_stale_jobs_count();
        
        // Reset all stale jobs
        $reset_count = $queue_manager->reset_all_stale_jobs();
        
        if ($reset_count > 0) {
            wp_send_json_success(array(
                'message' => sprintf(
                    /* translators: %d is the number of stuck jobs that were reset. */
                    __('✅ Successfully reset %d stuck jobs! They will be processed in the next queue run.', 'lumo-ai-translator-lite'),
                    $reset_count
                ),
                'reset_count' => $reset_count,
                'stale_count' => $stale_count
            ));
        } else {
            wp_send_json_success(array(
                'message' => __('✓ No stuck jobs found. Queue is running smoothly!', 'lumo-ai-translator-lite'),
                'reset_count' => 0,
                'stale_count' => 0
            ));
        }
    }
    
    public function wpml_not_active_notice() {
        ?>
        <div class="notice notice-error">
            <p><?php esc_html_e('Auto AI Translator For WPML requires WPML to be active.', 'lumo-ai-translator-lite'); ?></p>
        </div>
        <?php
    }
    
    
    /**
     * Ensure Elementor theme templates are translated to current language
     * This acts as a backup for WPML's native integration
     */
    public function ensure_elementor_template_translated($template_id) {
        if (!$template_id || !function_exists('icl_object_id')) {
            return $template_id;
        }
        
        // Get current language
        $current_lang = apply_filters('wpml_current_language', null);
        if (!$current_lang) {
            return $template_id;
        }
        
        // Get default language
        global $sitepress;
        $default_lang = $sitepress ? $sitepress->get_default_language() : 'en';
        
        // If we're already on default language, no need to translate
        if ($current_lang === $default_lang) {
            return $template_id;
        }
        
        // Try to get translated template
        $translated_id = apply_filters('wpml_object_id', $template_id, 'elementor_library', false, $current_lang);
        
        // If translation exists, use it
        if ($translated_id && $translated_id != $template_id) {
            return $translated_id;
        }
        
        // Fallback: check our custom _icl_lang_duplicate_of meta
        global $wpdb;
        $translated_id = $wpdb->get_var($wpdb->prepare(
            "SELECT pm.post_id 
             FROM {$wpdb->postmeta} pm
             JOIN {$wpdb->prefix}icl_translations t ON t.element_id = pm.post_id AND t.element_type = 'post_elementor_library'
             WHERE pm.meta_key = '_icl_lang_duplicate_of' 
             AND pm.meta_value = %d
             AND t.language_code = %s
             LIMIT 1",
            $template_id, $current_lang
        ));
        
        if ($translated_id) {
            return (int) $translated_id;
        }
        
        return $template_id;
    }
    
    /**
     * Get translated post info from WPML job_id
     * Returns array with post_id, url, edit_url, title, status
     */
    public function get_translated_post_from_job($job_id) {
        global $wpdb;
        
        // Step 1: Get job info including target language
        $job_info = $wpdb->get_row($wpdb->prepare("
            SELECT j.job_id, j.rid, ts.translation_id,
                   tr.trid, tr.language_code as target_language, tr.element_id, tr.element_type
            FROM {$wpdb->prefix}icl_translate_job j
            LEFT JOIN {$wpdb->prefix}icl_translation_status ts ON j.rid = ts.rid
            LEFT JOIN {$wpdb->prefix}icl_translations tr ON ts.translation_id = tr.translation_id
            WHERE j.job_id = %d
        ", $job_id));
        
        if (!$job_info) {
            return null;
        }
        
        // Step 2: Find the translated post by trid and target language
        // This ensures we get the correct language version
        $translation = $wpdb->get_row($wpdb->prepare("
            SELECT element_id, element_type, language_code, trid
            FROM {$wpdb->prefix}icl_translations
            WHERE trid = %d AND language_code = %s AND element_id IS NOT NULL AND element_id > 0
        ", $job_info->trid, $job_info->target_language));
        
        if (!$translation || !$translation->element_id) {
            // Fallback: try using element_id from job_info directly
            if ($job_info->element_id) {
                $translation = (object) array(
                    'element_id' => $job_info->element_id,
                    'language_code' => $job_info->target_language
                );
            } else {
                return null;
            }
        }
        
        $post_id = $translation->element_id;
        $post = get_post($post_id);
        
        if (!$post) {
            return null;
        }
        
        $target_lang = $translation->language_code;
        
        // Get URL with correct language using WPML
        $url = get_permalink($post_id);
        
        // Method 1: Use WPML's language switcher to get correct URL
        if (function_exists('icl_get_languages')) {
            global $sitepress;
            if ($sitepress && method_exists($sitepress, 'convert_url')) {
                $url = $sitepress->convert_url($url, $target_lang);
            }
        }
        
        // Method 2: Add lang parameter if URL doesn't contain language
        if (strpos($url, '/' . $target_lang . '/') === false && 
            strpos($url, '?lang=' . $target_lang) === false) {
            // Check if using directory structure or parameter
            $url_parts = wp_parse_url($url);
            $site_url = home_url();
            
            // Try adding ?lang= parameter as fallback
            $url = add_query_arg('lang', $target_lang, $url);
        }
        
        return array(
            'post_id' => $post_id,
            'url' => $url,
            'edit_url' => admin_url('post.php?post=' . $post_id . '&action=edit'),
            'title' => $post->post_title,
            'status' => $post->post_status,
            'language' => $target_lang,
            'post_type' => $post->post_type
        );
    }
    
    // Helper methods for settings
    public function get_setting($key, $default = '') {
        global $wpdb;
        $table = $wpdb->prefix . $this->settings_table;
        $value = $wpdb->get_var($wpdb->prepare("SELECT setting_value FROM $table WHERE setting_key = %s", $key));
        return $value !== null ? $value : $default;
    }
    
    public function update_setting($key, $value) {
        global $wpdb;
        $table = $wpdb->prefix . $this->settings_table;
        $wpdb->replace($table, array('setting_key' => $key, 'setting_value' => $value));
    }
    
    /**
     * Decode WPML content (handles base64 + ZLIB compression)
     * Uses the same proven method as decode_wpml_field_data
     */
    public function decode_wpml_content($content) {
        return $this->decode_wpml_field_data($content);
    }
    
    public function get_ai_translator_id() {
        return 'lumo_ai_translator';
    }
    
    public function get_plugin_name() {
        return $this->plugin_name;
    }
    
    /**
     * AJAX handler for clearing WPML caches
     */
    public function ajax_clear_wpml_caches() {
        check_ajax_referer('lumo_ai_translator_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Unauthorized access', 'lumo-ai-translator-lite'));
        }
        
        // Clear WPML caches
        delete_transient('icl_translators_cached');
        wp_cache_delete('blog_translators', 'wpml');
        
        // Clear other WPML caches if available
        if (function_exists('wpml_tm_load_blog_translators')) {
            global $wpml_cache_factory;
            if ($wpml_cache_factory) {
                // Translation Management defines this cache only after setup.
                $cache = null;
                try {
                    $cache = $wpml_cache_factory->get('WPML_TM_Blog_Translators::get_raw_blog_translators');
                } catch ( \InvalidArgumentException $exception ) {
                    // There is no registered cache to invalidate during onboarding.
                }
                if ($cache) {
                    $cache->flush_group_cache();
                }
            }
        }
        
        wp_send_json_success(__('WPML caches cleared successfully', 'lumo-ai-translator-lite'));
    }
    
    /**
     * AJAX handler for forcing translator refresh
     */
    public function ajax_force_refresh_translators() {
        check_ajax_referer('lumo_ai_translator_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Unauthorized access', 'lumo-ai-translator-lite'));
        }

        if (!$this->wpml_integration instanceof Lumo_AITR_Lite_WPML_Integration) {
            $this->init_wpml_integration();
        }

        if (!$this->wpml_integration instanceof Lumo_AITR_Lite_WPML_Integration) {
            wp_send_json_error(__('WPML integration not available', 'lumo-ai-translator-lite'));
        }

        $result = $this->wpml_integration->register_as_wpml_translator(true);

        if (empty($result['success'])) {
            wp_send_json_error(isset($result['message']) ? $result['message'] : __('Registration failed.', 'lumo-ai-translator-lite'));
        }

        wp_send_json_success($result['message']);
    }
    
    /**
     * AJAX: Test API connection
     */
    public function ajax_test_connection() {
        check_ajax_referer('lumo_ai_translator_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Unauthorized access', 'lumo-ai-translator-lite'));
        }
        
        try {
            require_once LUMO_AITR_LITE_PATH . 'includes/class-ai-processor.php';
            $processor = new Lumo_AITR_Lite_Processor();
            
            // Test with a simple translation
            $test_text = "Hello, this is a connection test.";
            $result = $processor->translate_text($test_text, 'en', 'de', 0, 0);
            
            if ($result['success']) {
                wp_send_json_success(array(
                    'message' => __('API connection is working correctly. Translation test passed.', 'lumo-ai-translator-lite'),
                    'test_result' => $result['translation']
                ));
            } else {
                $fail = isset($result['message']) ? (string) $result['message'] : __('Unknown error', 'lumo-ai-translator-lite');
                wp_send_json_error(__('Connection test failed: ', 'lumo-ai-translator-lite') . $fail);
            }
        } catch (Exception $e) {
            wp_send_json_error(__('Error: ', 'lumo-ai-translator-lite') . $e->getMessage());
        }
    }

    /**
     * AJAX: Get job details for view modal
     */
    public function ajax_get_job_details() {
        check_ajax_referer('lumo_ai_translator_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Unauthorized access', 'lumo-ai-translator-lite'));
        }
        
        $queue_id = isset($_POST['queue_id']) ? absint($_POST['queue_id']) : 0;
        $job_id = isset($_POST['job_id']) ? absint($_POST['job_id']) : 0;
        
        if (!$queue_id) {
            wp_send_json_error(__('Invalid queue ID', 'lumo-ai-translator-lite'));
        }
        
        try {
            global $wpdb;
            $queue_table = $wpdb->prefix . 'lumo_ai_translator_queue';
            
            // Get queue item details
            $item = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM $queue_table WHERE id = %d",
                $queue_id
            ));
            
            if (!$item) {
                wp_send_json_error(__('Job not found', 'lumo-ai-translator-lite'));
            }
            
            // Get post title if available
            $post_title = '';
            if (!empty($item->post_id)) {
                $post = $wpdb->get_row($wpdb->prepare("
                    SELECT post_title FROM {$wpdb->posts} WHERE ID = %d
                ", $item->post_id));
                if ($post) {
                    $post_title = $post->post_title;
                }
            }
            
            // Format dates
            $created_at = gmdate('F j, Y \a\t H:i:s', strtotime($item->created_at));
            $updated_at = gmdate('F j, Y \a\t H:i:s', strtotime($item->updated_at));
            
            $data = array(
                'queue_id' => $item->id,
                'job_id' => $item->job_id,
                'post_id' => $item->post_id ?? 0,
                'post_title' => $post_title,
                'source_language' => strtoupper($item->source_language),
                'target_language' => strtoupper($item->target_language),
                'status' => $item->status,
                'total_chunks' => intval($item->total_chunks ?? 0),
                'completed_chunks' => intval($item->completed_chunks ?? 0),
                'attempts' => intval($item->attempts ?? 0),
                'error_message' => $item->error_message ?? '',
                'created_at' => $created_at,
                'updated_at' => $updated_at
            );
            
            wp_send_json_success($data);
            
        } catch (Exception $e) {
            wp_send_json_error(__('Error: ', 'lumo-ai-translator-lite') . $e->getMessage());
        }
    }
    
    /**
     * AJAX: Clear all completed jobs
     */
    public function ajax_clear_completed_jobs() {
        check_ajax_referer('lumo_ai_translator_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Unauthorized access', 'lumo-ai-translator-lite'));
        }
        
        try {
            global $wpdb;
            $queue_table = $wpdb->prefix . 'lumo_ai_translator_queue';
            $chunks_table = $wpdb->prefix . 'lumo_ai_translator_chunks';
            $logs_table = $wpdb->prefix . 'lumo_ai_translator_job_logs';
            
            // Get completed queue IDs and job IDs
            $completed_items = $wpdb->get_results(
                "SELECT id, job_id FROM $queue_table WHERE status = 'completed'"
            );
            
            if (empty($completed_items)) {
                wp_send_json_success(array('message' => __('No completed jobs to clear', 'lumo-ai-translator-lite')));
                return;
            }
            
            $queue_ids = array_column($completed_items, 'id');
            $job_ids = array_column($completed_items, 'job_id');
            
            // Delete logs for completed jobs
            if (!empty($queue_ids)) {
                $queue_ids_placeholder = implode(',', array_map('intval', $queue_ids));
                $wpdb->query("DELETE FROM $logs_table WHERE queue_id IN ($queue_ids_placeholder)");
            }
            
            // Delete chunks for completed jobs
            if (!empty($job_ids)) {
                $job_ids_placeholder = implode(',', array_map('intval', $job_ids));
                $wpdb->query("DELETE FROM $chunks_table WHERE job_id IN ($job_ids_placeholder)");
            }
            
            // Delete completed jobs
            $deleted = $wpdb->query("DELETE FROM $queue_table WHERE status = 'completed'");
            
            wp_send_json_success(array(
                /* translators: %d is the number of completed jobs that were deleted. */
                'message' => sprintf(__('Successfully deleted %d completed jobs', 'lumo-ai-translator-lite'), $deleted)
            ));
            
        } catch (Exception $e) {
            wp_send_json_error(__('Error: ', 'lumo-ai-translator-lite') . $e->getMessage());
        }
    }
    
    /**
     * AJAX: Retry all failed jobs
     */
    public function ajax_retry_failed_jobs() {
        check_ajax_referer('lumo_ai_translator_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Unauthorized access', 'lumo-ai-translator-lite'));
        }
        
        try {
            global $wpdb;
            $queue_table = $wpdb->prefix . 'lumo_ai_translator_queue';
            $chunks_table = $wpdb->prefix . 'lumo_ai_translator_chunks';
            
            // Get failed job IDs
            $failed_jobs = $wpdb->get_col(
                "SELECT job_id FROM $queue_table WHERE status = 'failed'"
            );
            
            if (empty($failed_jobs)) {
                wp_send_json_success(array('message' => __('No failed jobs to retry', 'lumo-ai-translator-lite')));
                return;
            }
            
            // Reset chunks for failed jobs
            if (!empty($failed_jobs)) {
                $job_ids_placeholder = implode(',', array_fill(0, count($failed_jobs), '%d'));
                // phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Placeholders are built from the job list above.
                $wpdb->query($wpdb->prepare(
                    "UPDATE $chunks_table 
                     SET status = 'pending', attempts = 0 
                     WHERE job_id IN ($job_ids_placeholder) 
                     AND status = 'failed'",
                    ...$failed_jobs
                ));
                // phpcs:enable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
            }
            
            // Reset failed jobs to pending
            $updated = $wpdb->update(
                $queue_table,
                array(
                    'status' => 'pending',
                    'attempts' => 0,
                    'error_message' => null,
                    'updated_at' => current_time('mysql')
                ),
                array('status' => 'failed'),
                array('%s', '%d', '%s', '%s'),
                array('%s')
            );
            
            wp_send_json_success(array(
                /* translators: %d is the number of failed jobs set back to pending. */
                'message' => sprintf(__('Successfully reset %d failed jobs to pending', 'lumo-ai-translator-lite'), $updated)
            ));
            
        } catch (Exception $e) {
            wp_send_json_error(__('Error: ', 'lumo-ai-translator-lite') . $e->getMessage());
        }
    }
    
    /**
     * AJAX: Clear all queue jobs
     */
    public function ajax_clear_all_queue() {
        check_ajax_referer('lumo_ai_translator_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Unauthorized access', 'lumo-ai-translator-lite'));
        }
        
        try {
            global $wpdb;
            $queue_table = $wpdb->prefix . 'lumo_ai_translator_queue';
            $chunks_table = $wpdb->prefix . 'lumo_ai_translator_chunks';
            $logs_table = $wpdb->prefix . 'lumo_ai_translator_job_logs';
            
            // Count before
            $count_before = $wpdb->get_var("SELECT COUNT(*) FROM $queue_table");
            
            // Disable foreign key checks to ensure TRUNCATE works
            $wpdb->query("SET FOREIGN_KEY_CHECKS = 0");
            
            // TRUNCATE all tables (faster and resets auto-increment)
            $wpdb->query("TRUNCATE TABLE $queue_table");
            $wpdb->query("TRUNCATE TABLE $chunks_table");
            $wpdb->query("TRUNCATE TABLE $logs_table");
            
            // Re-enable foreign key checks
            $wpdb->query("SET FOREIGN_KEY_CHECKS = 1");
            
            // Clear any transient locks
            delete_transient('lumo_ai_processing_lock');
            delete_transient('lumo_ai_auto_process_lock');
            
            wp_send_json_success(array(
                /* translators: %d is the number of jobs removed from the queue. */
                'message' => sprintf(__('Successfully cleared all %d jobs from the queue', 'lumo-ai-translator-lite'), $count_before)
            ));
            
        } catch (Exception $e) {
            wp_send_json_error(__('Error: ', 'lumo-ai-translator-lite') . $e->getMessage());
        }
    }
    
    /**
     * Cancel all pending WPML jobs assigned to AI translator
     * This prevents them from being auto-added back to our queue
     */
    public function ajax_cancel_wpml_jobs() {
        check_ajax_referer('lumo_ai_translator_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Unauthorized access', 'lumo-ai-translator-lite'));
        }
        
        try {
            global $wpdb;
            
            // Get AI translator user ID
            $ai_user = get_user_by('login', 'lumo_ai_translator');
            if (!$ai_user) {
                wp_send_json_error(__('AI Translator user not found', 'lumo-ai-translator-lite'));
                return;
            }
            
            // Find all pending jobs assigned to AI translator
            $pending_jobs = $wpdb->get_results($wpdb->prepare("
                SELECT j.job_id, j.rid
                FROM {$wpdb->prefix}icl_translate_job j
                WHERE j.translator_id = %d
                AND j.translated = 0
            ", $ai_user->ID));
            
            $cancelled = 0;

            // Important: Even if WPML has no pending jobs, the plugin queue might still contain pending items
            // (e.g. previously completed queue rows that got reset). "Cancel & Clear" must always clear the queue.
            if (!empty($pending_jobs)) {
                foreach ($pending_jobs as $job) {
                    // Unassign the translator (set to 0 = unassigned)
                    $wpdb->update(
                        $wpdb->prefix . 'icl_translate_job',
                        array('translator_id' => 0),
                        array('job_id' => $job->job_id),
                        array('%d'),
                        array('%d')
                    );

                    // Update translation status back to "waiting for translator"
                    $wpdb->update(
                        $wpdb->prefix . 'icl_translation_status',
                        array('status' => 1), // 1 = waiting for translator
                        array('rid' => $job->rid),
                        array('%d'),
                        array('%d')
                    );

                    $cancelled++;
                }
            }
            
            // Also clear our queue
            $queue_table = $wpdb->prefix . 'lumo_ai_translator_queue';
            $logs_table = $wpdb->prefix . 'lumo_ai_translator_job_logs';
            $chunks_table = $wpdb->prefix . 'lumo_ai_translator_chunks';
            
            $wpdb->query("SET FOREIGN_KEY_CHECKS = 0");
            $wpdb->query("TRUNCATE TABLE $queue_table");
            $wpdb->query("TRUNCATE TABLE $logs_table");
            $wpdb->query("TRUNCATE TABLE $chunks_table");
            $wpdb->query("SET FOREIGN_KEY_CHECKS = 1");
            
            delete_transient('lumo_ai_processing_lock');
            delete_transient('lumo_ai_auto_process_lock');
            
            $message = $cancelled > 0
                /* translators: %d is the number of WPML jobs that were cancelled. */
                ? sprintf(__('Cancelled %d WPML jobs and cleared queue', 'lumo-ai-translator-lite'), $cancelled)
                : __('No pending WPML jobs found, but the queue was cleared', 'lumo-ai-translator-lite');

            wp_send_json_success(array('message' => $message));
            
        } catch (Exception $e) {
            wp_send_json_error(__('Error: ', 'lumo-ai-translator-lite') . $e->getMessage());
        }
    }
    
    /**
     * Reset completed WPML jobs for re-translation
     * This allows jobs that were already translated to be translated again
     */
    public function ajax_reset_wpml_jobs() {
        check_ajax_referer('lumo_ai_translator_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Unauthorized access', 'lumo-ai-translator-lite'));
        }
        
        try {
            global $wpdb;
            
            // Get AI translator user ID
            $ai_user = get_user_by('login', 'lumo_ai_translator');
            if (!$ai_user) {
                wp_send_json_error(__('AI Translator user not found', 'lumo-ai-translator-lite'));
                return;
            }
            
            // Find ALL jobs assigned to AI translator (including completed ones)
            $all_jobs = $wpdb->get_results($wpdb->prepare("
                SELECT j.job_id, j.rid, j.translated
                FROM {$wpdb->prefix}icl_translate_job j
                WHERE j.translator_id = %d
            ", $ai_user->ID));
            
            if (empty($all_jobs)) {
                wp_send_json_success(array('message' => __('No WPML jobs found for AI Translator', 'lumo-ai-translator-lite')));
                return;
            }
            
            $reset_count = 0;
            
            foreach ($all_jobs as $job) {
                // Reset job to not translated
                $wpdb->update(
                    $wpdb->prefix . 'icl_translate_job',
                    array('translated' => 0),
                    array('job_id' => $job->job_id),
                    array('%d'),
                    array('%d')
                );
                
                // Reset translation status to "in progress" (status = 2)
                $wpdb->update(
                    $wpdb->prefix . 'icl_translation_status',
                    array('status' => 2), // 2 = in progress
                    array('rid' => $job->rid),
                    array('%d'),
                    array('%d')
                );
                
                // Reset field_finished in icl_translate to allow re-translation
                $wpdb->update(
                    $wpdb->prefix . 'icl_translate',
                    array('field_finished' => 0),
                    array('job_id' => $job->job_id),
                    array('%d'),
                    array('%d')
                );
                
                $reset_count++;
            }
            
            // Clear our queue so jobs can be re-added
            $queue_table = $wpdb->prefix . 'lumo_ai_translator_queue';
            $logs_table = $wpdb->prefix . 'lumo_ai_translator_job_logs';
            $chunks_table = $wpdb->prefix . 'lumo_ai_translator_chunks';
            
            $wpdb->query("SET FOREIGN_KEY_CHECKS = 0");
            $wpdb->query("TRUNCATE TABLE $queue_table");
            $wpdb->query("TRUNCATE TABLE $logs_table");
            $wpdb->query("TRUNCATE TABLE $chunks_table");
            $wpdb->query("SET FOREIGN_KEY_CHECKS = 1");
            
            delete_transient('lumo_ai_processing_lock');
            delete_transient('lumo_ai_auto_process_lock');
            
            wp_send_json_success(array(
                /* translators: %d is the number of WPML jobs queued again for translation. */
                'message' => sprintf(__('Reset %d WPML jobs for re-translation. They will be added to queue on next page load.', 'lumo-ai-translator-lite'), $reset_count)
            ));
            
        } catch (Exception $e) {
            wp_send_json_error(__('Error: ', 'lumo-ai-translator-lite') . $e->getMessage());
        }
    }
    
    /**
     * Add body class for better CSS targeting
     */
    public function add_admin_body_class($classes) {
        $screen = get_current_screen();
        if ($screen && (strpos($screen->id, 'lumo-ai-translator-lite') !== false || strpos($screen->base, 'lumo-ai-translator-lite') !== false)) {
            $classes .= ' lumo-ai-translator-lite-admin toplevel_page_lumo-ai-translator-lite';
        }
        return $classes;
    }
    
    /**
     * AJAX: Force process queue - clears lock and processes directly
     */
    public function ajax_force_process_queue() {
        check_ajax_referer('lumo_ai_translator_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Unauthorized', 'lumo-ai-translator-lite'));
        }
        
        try {
            // Step 1: Clear ALL existing locks (critical for stuck processing)
            delete_transient('lumo_ai_translation_processing');
            delete_transient('lumo_ai_translation_heartbeat');
            delete_transient('lumo_ajax_bg_process_lock');
            lumoaitr_lite_log('[Lumo AI Translator] All processing locks cleared');
            
            // Step 2: Fix cron if needed
            $cron_hook = 'lumo_process_translation_queue';
            $next_run = wp_next_scheduled($cron_hook);
            if (!$next_run || $next_run < time()) {
                wp_clear_scheduled_hook($cron_hook);
                wp_schedule_event(time() + 30, 'every_two_minutes', $cron_hook);
                lumoaitr_lite_log('[Lumo AI Translator] 🔧 Cron rescheduled');
            }
            
            // Step 3: Get pending count
            global $wpdb;
            $queue_table = $wpdb->prefix . $this->queue_table;
            $pending_count = $wpdb->get_var("SELECT COUNT(*) FROM $queue_table WHERE status = 'pending'");
            $processing_count = $wpdb->get_var("SELECT COUNT(*) FROM $queue_table WHERE status = 'processing'");
            
            if ($pending_count == 0 && $processing_count == 0) {
                wp_send_json_success(array(
                    'message' => __('✓ No jobs to process', 'lumo-ai-translator-lite'),
                    'processed' => 0,
                    'pending' => 0
                ));
                return;
            }
            
            // Step 4: Reset stuck processing jobs to pending
            if ($processing_count > 0) {
                $wpdb->query("UPDATE $queue_table SET status = 'pending', updated_at = NOW() WHERE status = 'processing'");
                lumoaitr_lite_log('[Lumo AI Translator] Reset ' . $processing_count . ' stuck jobs to pending');
            }
            
            // Step 5: Process ONE job directly (synchronous)
            $job = $wpdb->get_row("SELECT * FROM $queue_table WHERE status = 'pending' ORDER BY priority ASC, created_at ASC LIMIT 1");
            
            if ($job) {
                // Mark as processing
                $wpdb->update($queue_table, array('status' => 'processing', 'updated_at' => current_time('mysql')), array('id' => $job->id));
                
                // Process job
                require_once LUMO_AITR_LITE_PATH . 'includes/class-ai-processor.php';
                $processor = new Lumo_AITR_Lite_Processor();
                
                lumoaitr_lite_log('[Lumo AI Translator] 🚀 Force processing job ID: ' . $job->job_id);
                $result = $processor->process_job($job->job_id, $job->id);
                
                if ($result['success']) {
                    $wpdb->update($queue_table, array('status' => 'completed', 'updated_at' => current_time('mysql')), array('id' => $job->id));
                    lumoaitr_lite_log('[Lumo AI Translator] Job completed successfully');
                    
                    // Trigger background continuation for remaining jobs
                    $this->schedule_immediate_continuation();
                    
                    wp_send_json_success(array(
                        /* translators: %d is the job ID. */
                        'message' => sprintf(__('✓ Job %d processed successfully! Refresh to see results.', 'lumo-ai-translator-lite'), $job->job_id),
                        'processed' => 1,
                        'pending' => $pending_count - 1
                    ));
                } else {
                    $error_msg = isset($result['message']) ? $result['message'] : 'Unknown error';
                    // Check if partial progress - keep as pending for resume
                    if (isset($result['partial']) && $result['partial'] === true) {
                        $wpdb->update($queue_table, array('status' => 'pending', 'error_message' => $error_msg, 'updated_at' => current_time('mysql')), array('id' => $job->id));
                        lumoaitr_lite_log('[Lumo AI Translator] Job partial progress: ' . $error_msg);
                        
                        // Trigger background continuation
                        $this->schedule_immediate_continuation();
                        
                        wp_send_json_success(array(
                            /* translators: %d is the job ID. */
                            'message' => sprintf(__('Job %d in progress (partial). Will continue automatically.', 'lumo-ai-translator-lite'), $job->job_id),
                            'processed' => 0,
                            'pending' => $pending_count,
                            'partial' => true
                        ));
                    } else {
                        $wpdb->update($queue_table, array('status' => 'pending', 'error_message' => 'Will retry: ' . $error_msg, 'updated_at' => current_time('mysql')), array('id' => $job->id));
                        lumoaitr_lite_log('[Lumo AI Translator] Job error, will retry: ' . $error_msg);
                        
                        // Trigger background continuation for remaining jobs
                        $this->schedule_immediate_continuation();
                        
                        wp_send_json_success(array(
                            /* translators: 1: job ID, 2: error message returned by the provider. */
                            'message' => sprintf(__('Job %1$d encountered error, will retry: %2$s', 'lumo-ai-translator-lite'), $job->job_id, $error_msg),
                            'processed' => 0,
                            'pending' => $pending_count
                        ));
                    }
                }
            } else {
                wp_send_json_success(array(
                    'message' => __('✓ No pending jobs found', 'lumo-ai-translator-lite'),
                    'processed' => 0,
                    'pending' => 0
                ));
            }
            
        } catch (Exception $e) {
            lumoaitr_lite_log('[Lumo AI Translator] Force process error: ' . $e->getMessage());
            wp_send_json_error(__('Error: ', 'lumo-ai-translator-lite') . $e->getMessage());
        } catch (Error $e) {
            lumoaitr_lite_log('[Lumo AI Translator] Force process fatal error: ' . $e->getMessage());
            wp_send_json_error(__('Fatal error: ', 'lumo-ai-translator-lite') . $e->getMessage());
        }
    }
    
    /**
     * 🔓 AJAX: Clear processing lock
     */
    public function ajax_clear_processing_lock() {
        check_ajax_referer('lumo_ai_translator_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Unauthorized', 'lumo-ai-translator-lite'));
        }
        
        $lock_key = 'lumo_ai_translation_processing';
        delete_transient($lock_key);
        
        lumoaitr_lite_log('[Lumo AI Translator] 🔓 Processing lock cleared manually');
        
        wp_send_json_success(array('message' => __('✓ Processing lock cleared', 'lumo-ai-translator-lite')));
    }
    
    /**
     * 🔧 AJAX: Fix cron scheduling
     */
    public function ajax_fix_cron() {
        check_ajax_referer('lumo_ai_translator_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Unauthorized', 'lumo-ai-translator-lite'));
        }
        
        $cron_hook = 'lumo_process_translation_queue';
        
        // Clear all existing schedules
        wp_clear_scheduled_hook($cron_hook);
        
        // Schedule new one
        $scheduled = wp_schedule_event(time() + 30, 'every_two_minutes', $cron_hook);
        
        if ($scheduled !== false) {
            $next_run = wp_next_scheduled($cron_hook);
            lumoaitr_lite_log('[Lumo AI Translator] 🔧 Cron fixed and rescheduled to: ' . gmdate('Y-m-d H:i:s', $next_run));
            
            wp_send_json_success(array(
                /* translators: %s is the time of the next scheduled cron run. */
                'message' => sprintf(__('✓ Cron fixed! Next run: %s', 'lumo-ai-translator-lite'), gmdate('H:i:s', $next_run)),
                'next_run' => $next_run
            ));
        } else {
            wp_send_json_error(__('Failed to schedule cron', 'lumo-ai-translator-lite'));
        }
    }
    
    /**
     * AJAX: Get job activity logs for real-time progress tracking
     */
    public function ajax_get_job_activity_logs() {
        check_ajax_referer('lumo_ai_translator_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Unauthorized', 'lumo-ai-translator-lite'));
        }
        
        $queue_id = isset($_POST['queue_id']) ? intval($_POST['queue_id'] ?? 0) : 0;
        
        if (!$queue_id) {
            wp_send_json_error(__('Invalid queue ID', 'lumo-ai-translator-lite'));
        }
        
        // Ensure job logger class is loaded
        if (!class_exists('Lumo_AITR_Lite_Job_Logger')) {
            require_once LUMO_AITR_LITE_PATH . 'includes/class-job-logger.php';
        }
        
        $limit = isset($_POST['limit']) ? intval($_POST['limit'] ?? 0) : 100;
        $limit = min($limit, 500); // Max 500 logs
        
        $logs = Lumo_AITR_Lite_Job_Logger::get_formatted_logs($queue_id, $limit);
        $progress = Lumo_AITR_Lite_Job_Logger::get_progress($queue_id);
        
        wp_send_json_success(array(
            'logs' => $logs,
            'progress' => $progress,
            'total_logs' => count($logs)
        ));
    }
    
    /**
     * AJAX: Clear job logs
     */
    public function ajax_clear_job_logs() {
        check_ajax_referer('lumo_ai_translator_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Unauthorized', 'lumo-ai-translator-lite'));
        }
        
        $queue_id = isset($_POST['queue_id']) ? intval($_POST['queue_id'] ?? 0) : 0;
        
        if (!$queue_id) {
            wp_send_json_error(__('Invalid queue ID', 'lumo-ai-translator-lite'));
        }
        
        // Ensure job logger class is loaded
        if (!class_exists('Lumo_AITR_Lite_Job_Logger')) {
            require_once LUMO_AITR_LITE_PATH . 'includes/class-job-logger.php';
        }
        
        $result = Lumo_AITR_Lite_Job_Logger::clear_logs($queue_id);
        
        if ($result !== false) {
            wp_send_json_success(array(
                'message' => __('Logs cleared successfully', 'lumo-ai-translator-lite'),
                'deleted' => $result
            ));
        } else {
            wp_send_json_error(__('Failed to clear logs', 'lumo-ai-translator-lite'));
        }
    }
    
    /**
     * AJAX: Get live progress for multiple jobs (for auto-refresh)
     */
    public function ajax_get_live_progress() {
        check_ajax_referer('lumo_ai_translator_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Unauthorized', 'lumo-ai-translator-lite'));
        }
        
        global $wpdb;
        
        // Ensure job logger class is loaded
        if (!class_exists('Lumo_AITR_Lite_Job_Logger')) {
            require_once LUMO_AITR_LITE_PATH . 'includes/class-job-logger.php';
        }
        
        // Get all pending/processing jobs
        $queue_table = $wpdb->prefix . 'lumo_ai_translator_queue';
        $active_jobs = $wpdb->get_results("
            SELECT id, job_id, status, updated_at 
            FROM $queue_table 
            WHERE status IN ('pending', 'processing')
            ORDER BY id DESC
            LIMIT 50
        ");
        
        $jobs_progress = array();
        foreach ($active_jobs as $job) {
            $progress = Lumo_AITR_Lite_Job_Logger::get_progress($job->id);
            $latest_log = Lumo_AITR_Lite_Job_Logger::get_latest_log($job->id);
            
            $jobs_progress[$job->id] = array(
                'queue_id' => $job->id,
                'job_id' => $job->job_id,
                'status' => $job->status,
                'progress' => $progress,
                'latest_message' => $latest_log ? $latest_log->message : null,
                'latest_step' => $latest_log ? $latest_log->step : null,
                'updated_at' => $job->updated_at
            );
        }
        
        // Also get queue stats
        $stats = array(
            'total' => $wpdb->get_var("SELECT COUNT(*) FROM $queue_table"),
            'pending' => $wpdb->get_var("SELECT COUNT(*) FROM $queue_table WHERE status = 'pending'"),
            'processing' => $wpdb->get_var("SELECT COUNT(*) FROM $queue_table WHERE status = 'processing'"),
            'completed' => $wpdb->get_var("SELECT COUNT(*) FROM $queue_table WHERE status = 'completed'"),
            'failed' => $wpdb->get_var("SELECT COUNT(*) FROM $queue_table WHERE status = 'failed'")
        );
        
        wp_send_json_success(array(
            'jobs' => $jobs_progress,
            'stats' => $stats,
            'timestamp' => current_time('mysql')
        ));
    }
    
    /**
     * AJAX: Refresh queue data without page reload
     * Returns stats and all visible job items
     */
    public function ajax_refresh_queue_data() {
        check_ajax_referer('lumo_ai_translator_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Unauthorized', 'lumo-ai-translator-lite'));
        }
        
        global $wpdb;
        
        // Ensure required classes are loaded
        if (!class_exists('Lumo_AITR_Lite_Job_Logger')) {
            require_once LUMO_AITR_LITE_PATH . 'includes/class-job-logger.php';
        }
        if (!class_exists('Lumo_AITR_Lite_Queue_Manager')) {
            require_once LUMO_AITR_LITE_PATH . 'includes/class-queue-manager.php';
        }
        
        $queue_table = $wpdb->prefix . 'lumo_ai_translator_queue';
        
        // Get current filter from request
        $current_status = isset($_POST['status']) && $_POST['status'] !== 'all' ? sanitize_text_field(wp_unslash($_POST['status'])) : null;
        $current_page = isset($_POST['page']) ? max(1, intval($_POST['page'] ?? 0)) : 1;
        $items_per_page = 20;
        $offset = ($current_page - 1) * $items_per_page;
        
        // Get stats
        $stats = array(
            'total' => (int)$wpdb->get_var("SELECT COUNT(*) FROM $queue_table"),
            'pending' => (int)$wpdb->get_var("SELECT COUNT(*) FROM $queue_table WHERE status = 'pending'"),
            'processing' => (int)$wpdb->get_var("SELECT COUNT(*) FROM $queue_table WHERE status = 'processing'"),
            'completed' => (int)$wpdb->get_var("SELECT COUNT(*) FROM $queue_table WHERE status = 'completed'"),
            'failed' => (int)$wpdb->get_var("SELECT COUNT(*) FROM $queue_table WHERE status = 'failed'")
        );
        
        // Get queue items
        $queue_manager = new Lumo_AITR_Lite_Queue_Manager('lumo_ai_translator_queue');
        $queue_items = $queue_manager->get_queue_items($current_status, $items_per_page, $offset);
        
        // Build jobs data
        $jobs = array();
        foreach ($queue_items as $item) {
            $progress = Lumo_AITR_Lite_Job_Logger::get_progress($item->id);
            $title = $this->get_queue_item_title_for_ajax($item);
            
            // Calculate time ago
            $wp_timezone = wp_timezone();
            $updated_dt = new DateTime($item->updated_at, $wp_timezone);
            $now_dt = new DateTime('now', $wp_timezone);
            $diff_seconds = $now_dt->getTimestamp() - $updated_dt->getTimestamp();
            
            if ($diff_seconds < 60) {
                $time_ago = 'just now';
            } elseif ($diff_seconds < 3600) {
                $time_ago = floor($diff_seconds / 60) . ' mins ago';
            } elseif ($diff_seconds < 86400) {
                $time_ago = floor($diff_seconds / 3600) . ' hours ago';
            } else {
                $time_ago = floor($diff_seconds / 86400) . ' days ago';
            }
            
            $jobs[] = array(
                'id' => (int)$item->id,
                'job_id' => (int)$item->job_id,
                'status' => $item->status,
                'title' => $title,
                'source_language' => $item->source_language,
                'target_language' => $item->target_language,
                'progress' => $progress,
                'time_ago' => $time_ago,
                'error_message' => $item->error_message
            );
        }
        
        // Get last cron run
        $last_runs = get_option('lumo_cron_last_runs', array());
        $last_run = !empty($last_runs) ? end($last_runs) : null;
        $last_run_ago = $last_run ? human_time_diff($last_run['timestamp'], time()) : 'never';
        
        wp_send_json_success(array(
            'stats' => $stats,
            'jobs' => $jobs,
            'last_run_ago' => $last_run_ago,
            'timestamp' => current_time('mysql')
        ));
    }
    
    /**
     * LITE version: Get system status for real-time monitoring
     * PERFORMANCE OPTIMIZED - minimal queries
     */
    public function ajax_get_system_status() {
        check_ajax_referer('lumo_ai_translator_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Unauthorized', 'lumo-ai-translator-lite'));
        }
        
        global $wpdb;
        $queue_table = $wpdb->prefix . 'lumo_ai_translator_queue';
        
        // SINGLE optimized query for counts
        $stats = $wpdb->get_row(
            "SELECT 
                SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) as pending,
                SUM(CASE WHEN status = 'processing' THEN 1 ELSE 0 END) as processing
             FROM $queue_table"
        );
        
        $pending = $stats ? (int) $stats->pending : 0;
        $processing = $stats ? (int) $stats->processing : 0;
        
        $current_activity = 'Idle';
        
        if ($processing > 0) {
            $current_activity = 'Processing...';
        } elseif ($pending > 0) {
            $current_activity = $pending . ' job(s) waiting';
        } else {
            $current_activity = 'No jobs in queue';
        }
        
        wp_send_json_success(array(
            'status' => $processing > 0 ? 'processing' : ($pending > 0 ? 'pending' : 'idle'),
            'pending_count' => $pending,
            'processing_count' => $processing,
            'current_activity' => $current_activity,
            'server_time' => current_time('mysql')
        ));
    }
    
    /**
     * Get title for queue item (AJAX version)
     */
    private function get_queue_item_title_for_ajax($item) {
        global $wpdb;
        
        // Try to get from source_content (check both 'type' and 'field_type')
        $source_content = json_decode($item->source_content, true);
        if (!empty($source_content) && is_array($source_content)) {
            foreach ($source_content as $field) {
                $type = isset($field['type']) ? $field['type'] : (isset($field['field_type']) ? $field['field_type'] : '');
                if (in_array(strtolower($type), array('title', 'post_title', 'name')) && !empty($field['content'])) {
                    return wp_trim_words(wp_strip_all_tags($field['content']), 10);
                }
            }
        }
        
        // Try to get from WPML
        $raw_title = $wpdb->get_var($wpdb->prepare(
            "SELECT field_data FROM {$wpdb->prefix}icl_translate 
             WHERE job_id = %d AND field_type = 'title' 
             LIMIT 1",
            $item->job_id
        ));
        
        if ($raw_title) {
            // Use the global decode function
            $decoded = lumoaitr_lite_decode_wpml_field($raw_title);
            if (!empty($decoded)) {
                return wp_trim_words(wp_strip_all_tags($decoded), 10);
            }
        }
        
        return 'Job #' . $item->job_id;
    }
    
    /**
     * AJAX: Auto-process next pending job (called when admin is viewing the page)
     * This ensures jobs are processed even if server cron is not working
     */
    public function ajax_auto_process_next() {
        check_ajax_referer('lumo_ai_translator_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Unauthorized', 'lumo-ai-translator-lite'));
        }
        
        global $wpdb;
        $queue_table = $wpdb->prefix . 'lumo_ai_translator_queue';
        $chunks_table = $wpdb->prefix . 'lumo_ai_translator_chunks';
        
        // Auto-heal stuck CHUNKS (3 minute timeout, preserve attempts)
        $healed_chunks = $wpdb->query(
            "UPDATE $chunks_table 
             SET status = 'pending', error_message = 'Auto-healed'
             WHERE status = 'processing' 
             AND updated_at < DATE_SUB(NOW(), INTERVAL 3 MINUTE)"
        );
        
        // Auto-heal stuck JOBS - SMART timeout based on progress
        // Jobs with progress > 10% get 10 minute timeout (actively translating)
        // Jobs with progress <= 10% get 3 minute timeout (might be stuck)
        $healed_jobs = $wpdb->query(
            "UPDATE $queue_table 
             SET status = 'pending', updated_at = NOW() 
             WHERE status = 'processing' 
             AND (
                 (progress_percent <= 10 AND updated_at < DATE_SUB(NOW(), INTERVAL 3 MINUTE))
                 OR
                 (progress_percent > 10 AND updated_at < DATE_SUB(NOW(), INTERVAL 10 MINUTE))
             )"
        );
        
        // Healed stuck items if any
        
        $pending = (int) $wpdb->get_var("SELECT COUNT(*) FROM $queue_table WHERE status = 'pending'");

        if ($pending <= 0) {
            wp_send_json_success(array(
                'message' => 'No pending jobs',
                'pending' => 0,
                'status' => 'empty'
            ));
            return;
        }
        
        // NASA-GRADE: Process DIRECTLY - don't just schedule!
        $lock_name = 'lumo_ai_queue_' . substr(md5(ABSPATH), 0, 8);
        $got_lock = $wpdb->get_var($wpdb->prepare("SELECT GET_LOCK(%s, 0)", $lock_name));
        
        if ($got_lock != 1) {
            wp_send_json_success(array(
                'message' => 'Another process running',
                'pending' => $pending,
                'status' => 'locked'
            ));
            return;
        }
        
        try {
            // Get ONE pending job
            $job = $wpdb->get_row(
                "SELECT * FROM $queue_table 
                 WHERE status = 'pending' 
                 ORDER BY priority ASC, created_at ASC 
                 LIMIT 1"
            );
            
            if (!$job) {
                $wpdb->query($wpdb->prepare("SELECT RELEASE_LOCK(%s)", $lock_name));
                wp_send_json_success(array('message' => 'No jobs', 'pending' => 0, 'status' => 'empty'));
                return;
            }
            
            // Mark as processing
            $wpdb->update(
                $queue_table,
                array('status' => 'processing', 'updated_at' => current_time('mysql')),
                array('id' => $job->id)
            );
            
            // Load processor
            if (!class_exists('Lumo_AITR_Lite_Processor')) {
                require_once LUMO_AITR_LITE_PATH . 'includes/class-ai-processor.php';
            }
            
            $processor = new Lumo_AITR_Lite_Processor();
            $result = $processor->process_job($job->job_id, $job->id);
            
            // Update remaining count
            $remaining = (int) $wpdb->get_var("SELECT COUNT(*) FROM $queue_table WHERE status = 'pending'");
            
            if ($result['success']) {
                wp_send_json_success(array(
                    'message' => "Job #{$job->job_id} completed!",
                    'pending' => $remaining,
                    'status' => 'completed'
                ));
            } else if (isset($result['partial']) && $result['partial']) {
                $wpdb->update($queue_table, array('status' => 'pending', 'updated_at' => current_time('mysql')), array('id' => $job->id));
                $progress = isset($result['progress']) ? $result['progress'] : array();
                wp_send_json_success(array(
                    'message' => "Job #{$job->job_id} in progress: " . (isset($progress['percentage']) ? $progress['percentage'] . '%' : ''),
                    'pending' => $remaining + 1,
                    'status' => 'partial',
                    'progress' => $progress
                ));
            } else {
                $wpdb->update($queue_table, array('status' => 'pending', 'updated_at' => current_time('mysql')), array('id' => $job->id));
                wp_send_json_success(array(
                    'message' => "Job #{$job->job_id} will retry",
                    'pending' => $remaining + 1,
                    'status' => 'retry'
                ));
            }
            
        } catch (Exception $e) {
            wp_send_json_error('Error: ' . $e->getMessage());
        } finally {
            $wpdb->query($wpdb->prepare("SELECT RELEASE_LOCK(%s)", $lock_name));
        }
    }
    
    /**
     * AJAX: Fix database tables and columns
     */
    public function ajax_fix_database() {
        check_ajax_referer('lumo_ai_translator_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Unauthorized', 'lumo-ai-translator-lite'));
        }
        
        global $wpdb;
        $charset_collate = $wpdb->get_charset_collate();
        $fixed = array();
        
        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        
        // 1. Queue table
        $queue_table = $wpdb->prefix . 'lumo_ai_translator_queue';
        if ($wpdb->get_var("SHOW TABLES LIKE '$queue_table'") != $queue_table) {
            $sql = "CREATE TABLE IF NOT EXISTS $queue_table (
                id bigint(20) NOT NULL AUTO_INCREMENT,
                job_id bigint(20) NOT NULL,
                translator_id varchar(100) NOT NULL,
                source_content longtext NOT NULL,
                translated_content longtext DEFAULT NULL,
                source_language varchar(10) NOT NULL,
                target_language varchar(10) NOT NULL,
                status varchar(20) DEFAULT 'pending',
                priority int(11) DEFAULT 5,
                attempts int(11) DEFAULT 0,
                max_attempts int(11) DEFAULT 3,
                progress_percent int(3) DEFAULT 0,
                error_message text DEFAULT NULL,
                created_at datetime DEFAULT CURRENT_TIMESTAMP,
                updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY unique_job_id (job_id),
                KEY status (status),
                KEY priority (priority)
            ) $charset_collate;";
            dbDelta($sql);
            $fixed[] = 'Queue Table';
        }
        
        // 2. progress_percent column
        $col_exists = $wpdb->get_var("SHOW COLUMNS FROM $queue_table LIKE 'progress_percent'");
        if (!$col_exists) {
            $wpdb->query("ALTER TABLE $queue_table ADD COLUMN progress_percent int(3) DEFAULT 0 AFTER max_attempts");
            $fixed[] = 'Progress Column';
        }

        // 2.5. Remove duplicate queue rows before enforcing unique job IDs
        $deduped = $this->deduplicate_queue_rows();
        if ($deduped > 0) {
            $fixed[] = 'Duplicate Queue Rows';
        }

        $unique_exists = $wpdb->get_var("SHOW INDEX FROM $queue_table WHERE Key_name = 'unique_job_id'");
        if (!$unique_exists) {
            $wpdb->query("ALTER TABLE $queue_table ADD UNIQUE KEY unique_job_id (job_id)");
            if (empty($wpdb->last_error)) {
                $fixed[] = 'Unique Queue Job Index';
            }
        }
        
        // 3. Settings table
        $settings_table = $wpdb->prefix . 'lumo_ai_translator_settings';
        if ($wpdb->get_var("SHOW TABLES LIKE '$settings_table'") != $settings_table) {
            $sql = "CREATE TABLE IF NOT EXISTS $settings_table (
                id bigint(20) NOT NULL AUTO_INCREMENT,
                setting_key varchar(100) NOT NULL,
                setting_value longtext NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY setting_key (setting_key)
            ) $charset_collate;";
            dbDelta($sql);
            $fixed[] = 'Settings Table';
        }
        
        // 4. Chunks table
        $chunks_table = $wpdb->prefix . 'lumo_ai_translator_chunks';
        if ($wpdb->get_var("SHOW TABLES LIKE '$chunks_table'") != $chunks_table) {
            $sql = "CREATE TABLE IF NOT EXISTS $chunks_table (
                id bigint(20) NOT NULL AUTO_INCREMENT,
                queue_id bigint(20) NOT NULL,
                job_id bigint(20) NOT NULL,
                field_type varchar(100) NOT NULL,
                chunk_number int(11) NOT NULL,
                total_chunks int(11) NOT NULL,
                chunk_content longtext NOT NULL,
                translated_content longtext DEFAULT NULL,
                status varchar(20) DEFAULT 'pending',
                attempts int(11) DEFAULT 0,
                error_message text DEFAULT NULL,
                created_at datetime DEFAULT CURRENT_TIMESTAMP,
                updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY unique_chunk (queue_id, field_type, chunk_number),
                KEY job_id (job_id),
                KEY status (status),
                KEY queue_id (queue_id)
            ) $charset_collate;";
            dbDelta($sql);
            $fixed[] = 'Chunks Table';
        }
        
        // 6. Job Activity Logs table (NEW)
        $job_logs_table = $wpdb->prefix . 'lumo_ai_translator_job_logs';
        if ($wpdb->get_var("SHOW TABLES LIKE '$job_logs_table'") != $job_logs_table) {
            $sql = "CREATE TABLE IF NOT EXISTS $job_logs_table (
                id bigint(20) NOT NULL AUTO_INCREMENT,
                queue_id bigint(20) NOT NULL,
                job_id bigint(20) NOT NULL,
                log_type varchar(30) NOT NULL DEFAULT 'info',
                step varchar(100) NOT NULL,
                message text NOT NULL,
                details longtext DEFAULT NULL,
                progress_percent int(3) DEFAULT 0,
                duration_ms int(11) DEFAULT 0,
                created_at datetime DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                KEY queue_id (queue_id),
                KEY job_id (job_id),
                KEY log_type (log_type),
                KEY created_at (created_at)
            ) $charset_collate;";
            dbDelta($sql);
            $fixed[] = 'Job Activity Logs Table';
        }
        
        if (empty($fixed)) {
            wp_send_json_success(array(
                'message' => __('All tables were already correct!', 'lumo-ai-translator-lite'),
                'fixed' => array()
            ));
        } else {
            wp_send_json_success(array(
                /* translators: 1: number of issues repaired, 2: comma separated list of the repairs. */
                'message' => sprintf(__('Fixed %1$d issue(s): %2$s', 'lumo-ai-translator-lite'), count($fixed), implode(', ', $fixed)),
                'fixed' => $fixed
            ));
        }
    }
    
    /**
     * AJAX: Force reload job content from WPML and retry
     */
    public function ajax_force_reload_job() {
        check_ajax_referer('lumo_ai_translator_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Unauthorized', 'lumo-ai-translator-lite'));
        }
        
        global $wpdb;
        
        $queue_id = isset($_POST['queue_id']) ? intval($_POST['queue_id'] ?? 0) : 0;
        
        if (!$queue_id) {
            wp_send_json_error('Invalid queue ID');
        }
        
        // Get queue item
        $queue_table = $wpdb->prefix . 'lumo_ai_translator_queue';
        $queue_item = $wpdb->get_row($wpdb->prepare("SELECT * FROM $queue_table WHERE id = %d", $queue_id));
        
        if (!$queue_item) {
            wp_send_json_error('Job not found in queue');
        }
        
        $job_id = $queue_item->job_id;
        
        // Get ALL fields from WPML icl_translate (including finished ones)
        $job_elements = $wpdb->get_results($wpdb->prepare("
            SELECT tid, field_type, field_data, field_data_translated, field_finished
            FROM {$wpdb->prefix}icl_translate
            WHERE job_id = %d
        ", $job_id));
        
        if (!$job_elements || count($job_elements) === 0) {
            // Try to get original post content directly from original post
            // Get job info to find original post
            $job_info = $wpdb->get_row($wpdb->prepare("
                SELECT tj.*, ts.translation_id, tr.element_id, tr.trid
                FROM {$wpdb->prefix}icl_translate_job tj
                LEFT JOIN {$wpdb->prefix}icl_translation_status ts ON tj.rid = ts.rid
                LEFT JOIN {$wpdb->prefix}icl_translations tr ON ts.translation_id = tr.translation_id
                WHERE tj.job_id = %d
            ", $job_id));
            
            if ($job_info && $job_info->trid) {
                // Get original post from trid
                $original = $wpdb->get_row($wpdb->prepare("
                    SELECT element_id FROM {$wpdb->prefix}icl_translations 
                    WHERE trid = %d AND source_language_code IS NULL
                ", $job_info->trid));
                
                if ($original && $original->element_id) {
                    $post = get_post($original->element_id);
                    if ($post) {
                        $content = array();
                        if (!empty($post->post_title)) {
                            $content[] = array(
                                'type' => 'title',
                                'content' => $post->post_title,
                                'tid' => 0
                            );
                        }
                        if (!empty($post->post_content)) {
                            $content[] = array(
                                'type' => 'body',
                                'content' => $post->post_content,
                                'tid' => 0
                            );
                        }
                        
                        if (!empty($content)) {
                            // CRITICAL: Clear ALL old chunks first
                            $chunks_table = $wpdb->prefix . 'lumo_ai_translator_chunks';
                            $deleted_chunks = $wpdb->delete($chunks_table, array('queue_id' => $queue_id), array('%d'));
                            
                            // Update queue
                            $json_content = wp_json_encode($content, JSON_UNESCAPED_UNICODE);
                            
                            $wpdb->update(
                                $queue_table,
                                array(
                                    'source_content' => $json_content,
                                    'status' => 'pending',
                                    'error_message' => null,
                                    'attempts' => 0,
                                    'progress_percent' => 0
                                ),
                                array('id' => $queue_id),
                                array('%s', '%s', '%s', '%d', '%d'),
                                array('%d')
                            );
                            
                            if (class_exists('Lumo_AITR_Lite_Job_Logger')) {
                                Lumo_AITR_Lite_Job_Logger::clear_logs($queue_id);
                            }
                            
                            wp_send_json_success(array(
                                'message' => sprintf('Loaded %d fields directly from original post #%d (cleared old chunks)', count($content), $post->ID),
                                'fields_count' => count($content),
                                'source' => 'original_post'
                            ));
                            return;
                        }
                    }
                }
            }
            
            wp_send_json_error('No fields found in WPML icl_translate for job #' . $job_id . '. This job may not have any translatable content.');
        }
        
        $content = array();
        $reset_count = 0;
        $skipped_empty = 0;
        
        foreach ($job_elements as $element) {
            if (empty($element->field_data)) {
                $skipped_empty++;
                continue;
            }
            
            // Decode base64 AND ZLIB if needed (WPML compresses content!)
            $field_data = $this->decode_wpml_content($element->field_data);
            
            // Reset field_finished to allow re-translation
            if ($element->field_finished) {
                $wpdb->update(
                    $wpdb->prefix . 'icl_translate',
                    array('field_finished' => 0, 'field_data_translated' => ''),
                    array('tid' => $element->tid),
                    array('%d', '%s'),
                    array('%d')
                );
                $reset_count++;
            }
            
            $content[] = array(
                'type' => $element->field_type,
                'content' => $field_data,
                'tid' => $element->tid
            );
        }
        
        if (empty($content)) {
            wp_send_json_error('All ' . count($job_elements) . ' fields have empty field_data (skipped: ' . $skipped_empty . ')');
        }
        
        // Encode to JSON
        $json_content = wp_json_encode($content, JSON_UNESCAPED_UNICODE);
        
        lumoaitr_lite_log("[Lumo Force Reload] Final content: " . count($content) . " fields, JSON length: " . strlen($json_content));
        
        // CRITICAL: Clear ALL old chunks before updating content
        // This prevents stale/mixed content when re-translating
        $chunks_table = $wpdb->prefix . 'lumo_ai_translator_chunks';
        $deleted_chunks = $wpdb->delete($chunks_table, array('queue_id' => $queue_id), array('%d'));
        lumoaitr_lite_log("[Lumo Force Reload] Cleared $deleted_chunks old chunks for queue_id=$queue_id");
        
        // Update queue item with new content
        $update_result = $wpdb->update(
            $queue_table,
            array(
                'source_content' => $json_content,
                'status' => 'pending',
                'error_message' => null,
                'attempts' => 0,
                'progress_percent' => 0
            ),
            array('id' => $queue_id),
            array('%s', '%s', '%s', '%d', '%d'),
            array('%d')
        );
        
        if ($update_result === false) {
            wp_send_json_error('Failed to update queue: ' . $wpdb->last_error);
        }
        
        // Verify update
        $verify = $wpdb->get_var($wpdb->prepare("SELECT LENGTH(source_content) FROM $queue_table WHERE id = %d", $queue_id));
        lumoaitr_lite_log("[Lumo Force Reload] Verified source_content length in DB: " . $verify);
        
        // Clear old logs
        if (class_exists('Lumo_AITR_Lite_Job_Logger')) {
            Lumo_AITR_Lite_Job_Logger::clear_logs($queue_id);
        }
        
        wp_send_json_success(array(
            'message' => sprintf(
                'Reloaded %d fields from WPML (reset %d finished, skipped %d empty). Job is now pending.',
                count($content),
                $reset_count,
                $skipped_empty
            ),
            'fields_count' => count($content),
            'reset_count' => $reset_count,
            'json_length' => strlen($json_content),
            'db_verified_length' => (int)$verify
        ));
    }
    
    /**
     * NASA-GRADE: Force unstick a job - resets ALL stuck chunks and the job itself
     * Use this when a job is stuck and nothing else works
     */
    public function ajax_force_unstick_job() {
        check_ajax_referer('lumo_ai_translator_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Unauthorized', 'lumo-ai-translator-lite'));
        }
        
        global $wpdb;
        
        $queue_id = isset($_POST['queue_id']) ? intval($_POST['queue_id'] ?? 0) : 0;
        
        if (!$queue_id) {
            wp_send_json_error('Invalid queue ID');
        }
        
        $queue_table = $wpdb->prefix . 'lumo_ai_translator_queue';
        $chunks_table = $wpdb->prefix . 'lumo_ai_translator_chunks';
        $logs_table = $wpdb->prefix . 'lumo_ai_translator_job_logs';
        
        // Get queue item
        $queue_item = $wpdb->get_row($wpdb->prepare("SELECT * FROM $queue_table WHERE id = %d", $queue_id));
        
        if (!$queue_item) {
            wp_send_json_error('Job not found');
        }
        
        lumoaitr_lite_log("[Lumo FORCE UNSTICK] Starting for queue_id=$queue_id, job_id={$queue_item->job_id}");
        
        // Step 1: Reset ALL chunks for this job to PENDING with 0 attempts
        $chunks_reset = $wpdb->query($wpdb->prepare(
            "UPDATE $chunks_table 
             SET status = 'pending', attempts = 0, error_message = NULL, updated_at = NOW()
             WHERE queue_id = %d AND status != 'completed'",
            $queue_id
        ));
        
        lumoaitr_lite_log("[Lumo FORCE UNSTICK] Reset $chunks_reset chunks to pending");
        
        // Step 2: Reset the main job to PENDING
        $wpdb->update(
            $queue_table,
            array(
                'status' => 'pending',
                'error_message' => 'Force unstuck at ' . current_time('mysql'),
                'updated_at' => current_time('mysql')
            ),
            array('id' => $queue_id),
            array('%s', '%s', '%s'),
            array('%d')
        );
        
        lumoaitr_lite_log("[Lumo FORCE UNSTICK] Reset job to pending");
        
        // Step 3: Release any MySQL locks for this site
        $lock_name = 'lumo_ai_queue_' . substr(md5(ABSPATH), 0, 8);
        $wpdb->query($wpdb->prepare("SELECT RELEASE_LOCK(%s)", $lock_name));
        
        // Step 4: Clear legacy transients
        delete_transient('lumo_ai_translation_processing');
        delete_transient('lumo_ai_translation_heartbeat');
        delete_transient('lumo_ajax_bg_process_lock');
        
        // Step 5: Add a log entry
        if (class_exists('Lumo_AITR_Lite_Job_Logger')) {
            $logger = new Lumo_AITR_Lite_Job_Logger($queue_id, $queue_item->job_id);
            $logger->info('FORCE_UNSTICK', 'Job force-unstuck by admin. All chunks reset to pending.', null, 0);
        }
        
        // Step 6: Get current chunk stats
        $chunk_stats = $wpdb->get_row($wpdb->prepare(
            "SELECT 
                COUNT(*) as total,
                SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) as completed,
                SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) as pending,
                SUM(CASE WHEN status = 'processing' THEN 1 ELSE 0 END) as processing,
                SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) as failed
             FROM $chunks_table WHERE queue_id = %d",
            $queue_id
        ));
        
        // Step 7: Trigger processing immediately
        wp_schedule_single_event(time(), 'lumo_process_translation_queue');
        $this->trigger_async_processing_safe();
        
        wp_send_json_success(array(
            'message' => sprintf(
                'Job force-unstuck! Reset %d chunks. Chunks: %d completed, %d pending. Processing triggered.',
                $chunks_reset,
                $chunk_stats ? (int)$chunk_stats->completed : 0,
                $chunk_stats ? (int)$chunk_stats->pending : 0
            ),
            'chunks_reset' => $chunks_reset,
            'chunk_stats' => $chunk_stats
        ));
    }

    /**
     * Deep translation diagnostic — called from browser console via lumoDebug().
     * Returns comprehensive WPML + Lumo state for a given post + target language.
     */
    public function ajax_debug_translation() {
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Unauthorized');
        }
        check_ajax_referer('lumo_debug_nonce', 'nonce');

        global $wpdb;

        $post_id     = intval($_REQUEST['post_id'] ?? 0);
        $target_lang = sanitize_text_field(wp_unslash($_REQUEST['target_lang'] ?? ''));

        if (!$post_id || !$target_lang) {
            wp_send_json_error('post_id and target_lang are required');
        }

        $result = array();

        // 1. Original post
        $post = get_post($post_id);
        if (!$post) {
            wp_send_json_error('Post not found: ' . $post_id);
        }
        $result['original_post'] = array(
            'ID'             => $post->ID,
            'title'          => $post->post_title,
            'type'           => $post->post_type,
            'status'         => $post->post_status,
            'content_length' => strlen($post->post_content),
        );

        // 2. WPML translation chain
        $element_type = 'post_' . $post->post_type;
        $trid = $wpdb->get_var($wpdb->prepare(
            "SELECT trid FROM {$wpdb->prefix}icl_translations
             WHERE element_id = %d AND element_type = %s",
            $post_id, $element_type
        ));
        $result['wpml'] = array('trid' => $trid ? (int) $trid : null);

        if (!$trid) {
            wp_send_json_success($result);
            return;
        }

        $target_tr = $wpdb->get_row($wpdb->prepare(
            "SELECT translation_id, element_id, language_code, source_language_code
             FROM {$wpdb->prefix}icl_translations
             WHERE trid = %d AND language_code = %s",
            $trid, $target_lang
        ));
        $result['wpml']['target_translation'] = $target_tr ? (array) $target_tr : null;

        if (!$target_tr || !$target_tr->translation_id) {
            $result['wpml']['note'] = 'No translation record for ' . $target_lang;
            wp_send_json_success($result);
            return;
        }

        // Translation status
        $ts = $wpdb->get_row($wpdb->prepare(
            "SELECT rid, status, needs_update, translator_id, translation_service
             FROM {$wpdb->prefix}icl_translation_status
             WHERE translation_id = %d",
            $target_tr->translation_id
        ));
        $result['wpml']['translation_status'] = $ts ? (array) $ts : null;

        // Job(s)
        $jobs = array();
        if ($ts && $ts->rid) {
            $jobs = $wpdb->get_results($wpdb->prepare(
                "SELECT job_id, rid, translator_id, translated, completed_date, editor
                 FROM {$wpdb->prefix}icl_translate_job
                 WHERE rid = %d ORDER BY job_id DESC",
                $ts->rid
            ));
        }
        $result['wpml']['jobs'] = array_map(function($j) { return (array) $j; }, $jobs);

        // icl_translate fields for latest job
        if (!empty($jobs)) {
            $job_id = (int) $jobs[0]->job_id;
            $fields = $wpdb->get_results($wpdb->prepare(
                "SELECT tid, field_type, field_format, field_translate, field_finished,
                        field_data, field_data_translated
                 FROM {$wpdb->prefix}icl_translate WHERE job_id = %d
                 ORDER BY tid ASC",
                $job_id
            ));

            $field_report = array();
            foreach ($fields as $f) {
                $orig_decoded = $this->debug_decode_field($f->field_data, true);
                $trans_decoded = '';
                if (!empty($f->field_data_translated)) {
                    $trans_decoded = $this->debug_decode_field($f->field_data_translated, false);
                }

                $entry = array(
                    'tid'            => (int) $f->tid,
                    'field_type'     => $f->field_type,
                    'format'         => $f->field_format,
                    'translate'      => (int) $f->field_translate,
                    'finished'       => (int) $f->field_finished,
                    'orig_len'       => strlen($orig_decoded),
                    'orig_preview'   => mb_substr($orig_decoded, 0, 120),
                    'trans_len'      => strlen($trans_decoded),
                    'trans_preview'  => mb_substr($trans_decoded, 0, 120),
                );

                if (strpos($f->field_type, 'package-string-') === 0) {
                    $entry['_pkg'] = $this->debug_check_string_translation(
                        $f->field_type, $target_lang
                    );
                }

                $field_report[] = $entry;
            }
            $result['wpml']['fields']    = $field_report;
            $result['wpml']['field_count'] = count($field_report);

            // Lumo queue
            $queue = $wpdb->get_row($wpdb->prepare(
                "SELECT id, status, source_lang, target_lang, error_message,
                        created_at, updated_at
                 FROM {$wpdb->prefix}lumo_ai_translator_queue
                 WHERE job_id = %d ORDER BY id DESC LIMIT 1",
                $job_id
            ));
            $result['lumo_queue'] = $queue ? (array) $queue : null;
        }

        // 3. Translated post + content comparison with original
        if (!empty($target_tr->element_id)) {
            $tp = get_post($target_tr->element_id);
            if ($tp) {
                $orig_content = get_post_field('post_content', $post_id);
                $content_match = ($orig_content === $tp->post_content);
                $result['translated_post'] = array(
                    'ID'             => $tp->ID,
                    'title'          => $tp->post_title,
                    'status'         => $tp->post_status,
                    'content_length' => strlen($tp->post_content),
                    'content_preview' => mb_substr(wp_strip_all_tags($tp->post_content), 0, 300),
                    'content_vs_original' => $content_match ? 'IDENTICAL' : 'DIFFERENT',
                    'original_content_length' => strlen($orig_content),
                );
            }
        }

        // 4. WPML live API test — pick a package string whose translation
        //    is actually DIFFERENT from the original (skip shortcodes, images, etc.)
        $api_tests = array();
        if (!empty($jobs)) {
            $job_id_for_test = (int) $jobs[0]->job_id;

            // phpcs:disable WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- 'package-string-%' is a fixed WPML field_type prefix, not user input.
            $candidates = $wpdb->get_results($wpdb->prepare(
                "SELECT t.field_type, t.field_data, t.field_data_translated, t.field_format
                 FROM {$wpdb->prefix}icl_translate t
                 WHERE t.job_id = %d
                   AND t.field_type LIKE 'package-string-%%'
                   AND t.field_finished = 1
                   AND t.field_data_translated != ''
                   AND t.field_data_translated != t.field_data
                 ORDER BY t.tid ASC LIMIT 5",
                $job_id_for_test
            ));
            // phpcs:enable WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery

            foreach ($candidates as $cand) {
                if (!preg_match('/(\d+)$/', $cand->field_type, $m)) continue;
                $sid = (int) $m[1];
                $str_row = $wpdb->get_row($wpdb->prepare(
                    "SELECT id, value, context, name FROM {$wpdb->prefix}icl_strings WHERE id = %d",
                    $sid
                ));
                if (!$str_row) continue;
                if (strlen(trim($str_row->value)) < 5) continue;
                if (preg_match('/^\[/', trim($str_row->value))) continue;
                if (preg_match('/^<img\s/i', trim($str_row->value))) continue;

                global $sitepress;
                $prev_lang = null;
                if ($sitepress && method_exists($sitepress, 'get_current_language')) {
                    $prev_lang = $sitepress->get_current_language();
                    $sitepress->switch_lang($target_lang);
                }

                $wpml_result = apply_filters(
                    'wpml_translate_single_string',
                    $str_row->value,
                    $str_row->context,
                    $str_row->name,
                    $target_lang
                );

                if ($prev_lang && $sitepress) {
                    $sitepress->switch_lang($prev_lang);
                }

                $db_trans = $wpdb->get_var($wpdb->prepare(
                    "SELECT value FROM {$wpdb->prefix}icl_string_translations
                     WHERE string_id = %d AND language = %s",
                    $sid, $target_lang
                ));

                $api_tests['sample_string_id'] = $sid;
                $api_tests['field_type']  = $cand->field_type;
                $api_tests['original']    = mb_substr($str_row->value, 0, 100);
                $api_tests['db_has_translation'] = !empty($db_trans);
                $api_tests['db_value']    = $db_trans ? mb_substr($db_trans, 0, 100) : null;
                $api_tests['wpml_returns'] = mb_substr($wpml_result, 0, 100);
                $api_tests['is_translated'] = ($wpml_result !== $str_row->value);
                $api_tests['context']     = $str_row->context;
                $api_tests['name']        = $str_row->name;
                break;
            }
        }
        $result['wpml_api_test'] = $api_tests;

        wp_send_json_success($result);
    }

    private function debug_decode_field($raw, $try_gzip) {
        if (empty($raw)) return '';
        $decoded = @base64_decode($raw, true);
        if ($decoded === false) return $raw;
        if ($try_gzip && strlen($decoded) >= 2 && ord($decoded[0]) === 0x78) {
            $unz = @gzuncompress($decoded);
            if ($unz !== false) return $unz;
        }
        if (ctype_print($decoded) || mb_detect_encoding($decoded, 'UTF-8', true)) {
            return $decoded;
        }
        return $raw;
    }

    private function debug_check_string_translation($field_type, $lang) {
        global $wpdb;
        if (!preg_match('/(\d+)$/', $field_type, $m)) {
            return array('error' => 'Cannot parse string_id from ' . $field_type);
        }
        $string_id = (int) $m[1];
        $str = $wpdb->get_row($wpdb->prepare(
            "SELECT id, value, context FROM {$wpdb->prefix}icl_strings WHERE id = %d",
            $string_id
        ));
        if (!$str) {
            return array('error' => 'String #' . $string_id . ' not found in icl_strings');
        }
        $trans = $wpdb->get_row($wpdb->prepare(
            "SELECT id, status, value, translator_id
             FROM {$wpdb->prefix}icl_string_translations
             WHERE string_id = %d AND language = %s",
            $string_id, $lang
        ));
        return array(
            'string_id'       => $string_id,
            'original_value'  => mb_substr($str->value, 0, 120),
            'context'         => $str->context,
            'has_translation'  => $trans ? true : false,
            'trans_status'    => $trans ? (int) $trans->status : null,
            'trans_value'     => $trans ? mb_substr($trans->value, 0, 120) : null,
        );
    }

    /**
     * Flush all WPML string translation caches.
     */
    public function ajax_flush_wpml_caches() {
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Unauthorized');
        }
        check_ajax_referer('lumo_debug_nonce', 'nonce');

        global $wpdb;

        $cleared = array();

        if (function_exists('icl_cache_clear')) {
            icl_cache_clear();
            $cleared[] = 'icl_cache';
        }

        $del = $wpdb->query(
            "DELETE FROM {$wpdb->options}
             WHERE option_name LIKE '_transient_wpml_st%'
                OR option_name LIKE '_transient_timeout_wpml_st%'
                OR option_name LIKE '_transient_wpml_string%'
                OR option_name LIKE '_transient_timeout_wpml_string%'"
        );
        $cleared[] = 'wpml_transients(' . $del . ')';

        wp_cache_flush();
        $cleared[] = 'object_cache';

        do_action('wpml_cache_clear');
        $cleared[] = 'wpml_cache_clear_action';

        $post_id = intval($_REQUEST['post_id'] ?? 0);
        if ($post_id) {
            clean_post_cache($post_id);
            $cleared[] = 'post_cache(' . $post_id . ')';

            $element_type = 'post_' . get_post_type($post_id);
            $trid = $wpdb->get_var($wpdb->prepare(
                "SELECT trid FROM {$wpdb->prefix}icl_translations
                 WHERE element_id = %d AND element_type = %s",
                $post_id, $element_type
            ));
            if ($trid) {
                $translated_ids = $wpdb->get_col($wpdb->prepare(
                    "SELECT element_id FROM {$wpdb->prefix}icl_translations
                     WHERE trid = %d AND element_id IS NOT NULL AND element_id != %d",
                    $trid, $post_id
                ));
                foreach ($translated_ids as $tid) {
                    clean_post_cache((int) $tid);
                }
                $cleared[] = 'translated_post_caches(' . count($translated_ids) . ')';
            }
        }

        wp_send_json_success(array(
            'message' => 'All WPML caches flushed',
            'cleared' => $cleared,
        ));
    }

    /**
     * Recompile a translated post's content from original + package string translations.
     * Called via console: lumoCompile(postId, 'lang')
     */
    public function ajax_recompile_content() {
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Unauthorized');
        }
        check_ajax_referer('lumo_debug_nonce', 'nonce');

        global $wpdb;

        $post_id     = intval($_REQUEST['post_id'] ?? 0);
        $target_lang = sanitize_text_field(wp_unslash($_REQUEST['target_lang'] ?? 'fr'));

        if (!$post_id) {
            wp_send_json_error('post_id required');
        }

        $element_type = 'post_' . get_post_type($post_id);

        // Find trid and target translation
        $trid = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT trid FROM {$wpdb->prefix}icl_translations
             WHERE element_id = %d AND element_type = %s",
            $post_id, $element_type
        ));
        if (!$trid) {
            wp_send_json_error('No WPML trid found for post #' . $post_id);
        }

        $target_tr = $wpdb->get_row($wpdb->prepare(
            "SELECT element_id, translation_id FROM {$wpdb->prefix}icl_translations
             WHERE trid = %d AND language_code = %s",
            $trid, $target_lang
        ));
        if (!$target_tr || !$target_tr->element_id) {
            wp_send_json_error('No translated post for ' . $target_lang);
        }

        $translated_post_id = (int) $target_tr->element_id;

        // Find the latest job
        $rid = $wpdb->get_var($wpdb->prepare(
            "SELECT rid FROM {$wpdb->prefix}icl_translation_status
             WHERE translation_id = %d",
            $target_tr->translation_id
        ));
        if (!$rid) {
            wp_send_json_error('No translation_status rid');
        }

        $job_id = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT job_id FROM {$wpdb->prefix}icl_translate_job
             WHERE rid = %d ORDER BY job_id DESC LIMIT 1",
            $rid
        ));
        if (!$job_id) {
            wp_send_json_error('No job found');
        }

        // Use the AI processor's compile function
        if (!class_exists('Lumo_AITR_Lite_Processor')) {
            require_once LUMO_AITR_LITE_PATH . 'includes/class-ai-processor.php';
        }
        $processor = new Lumo_AITR_Lite_Processor();
        $compiled  = $processor->compile_page_builder_content_public($job_id, $post_id, $target_lang);

        // Normalize helper — compile function also normalizes to \n
        $norm = function ($s) {
            return str_replace(array("\r\n", "\r"), "\n", $s);
        };

        // Diagnostic: check ALL package strings — which ones fail to match
        $orig_content     = get_post_field('post_content', $post_id);
        $orig_content_n   = $norm($orig_content);
        $failed_strings   = array();
        // phpcs:disable WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- 'package-string-%' is a fixed WPML field_type prefix, not user input.
        $all_pkg_fields   = $wpdb->get_results($wpdb->prepare(
            "SELECT field_type FROM {$wpdb->prefix}icl_translate
             WHERE job_id = %d AND field_type LIKE 'package-string-%%' AND field_finished = 1",
            $job_id
        ));
        // phpcs:enable WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery
        $pkg_total        = count($all_pkg_fields);
        $match_count      = 0;
        $no_match_count   = 0;

        foreach ($all_pkg_fields as $sf) {
            if (!preg_match('/(\d+)$/', $sf->field_type, $m)) continue;
            $sid = (int) $m[1];
            $sv = $wpdb->get_var($wpdb->prepare(
                "SELECT value FROM {$wpdb->prefix}icl_strings WHERE id = %d", $sid
            ));
            $tv = $wpdb->get_var($wpdb->prepare(
                "SELECT value FROM {$wpdb->prefix}icl_string_translations
                 WHERE string_id = %d AND language = %s AND status = 10",
                $sid, $target_lang
            ));

            $sv_n  = ($sv !== null) ? $norm($sv) : null;
            $found = ($sv_n !== null && strpos($orig_content_n, $sv_n) !== false);

            // Also check inside vc_raw_html base64 blocks
            $found_in_raw = false;
            if (!$found && $sv_n !== null && preg_match_all(
                '/\[vc_raw_html[^\]]*\]([\s\S]*?)\[\/vc_raw_html\]/s',
                $orig_content_n, $raw_m
            )) {
                foreach ($raw_m[1] as $b64) {
                    $raw_bytes = base64_decode(trim($b64), true);
                    if ($raw_bytes === false) continue;
                    $url_test = rawurldecode($raw_bytes);
                    $decoded  = ($url_test !== $raw_bytes && mb_detect_encoding($url_test, 'UTF-8', true))
                        ? $url_test : $raw_bytes;
                    $decoded  = $norm($decoded);
                    if (strpos($decoded, $sv_n) !== false) {
                        $found_in_raw = true;
                        $found = true;
                        break;
                    }
                }
            }

            $same = ($sv_n !== null && $tv !== null && $norm($sv) === $norm($tv));

            if ($found && !$same) {
                $match_count++;
            } else if (!$found && !$same && !empty($tv)) {
                $no_match_count++;
                $trimmed_n = ($sv_n !== null) ? trim($sv_n) : '';
                $failed_strings[] = array(
                    'sid'            => $sid,
                    'type'           => $sf->field_type,
                    'str_len'        => $sv !== null ? strlen($sv) : 0,
                    'first_80'       => $sv !== null ? mb_substr($sv, 0, 80) : 'NULL',
                    'last_40'        => $sv !== null ? mb_substr($sv, -40) : 'NULL',
                    'has_trans'      => true,
                    'in_content'     => false,
                    'trimmed_match'  => (!empty($trimmed_n) && strpos($orig_content_n, $trimmed_n) !== false),
                );
            }
        }

        if ($compiled === null) {
            wp_send_json_error(array(
                'error'          => 'compile returned null',
                'pkg_fields'     => $pkg_total,
                'failed_strings' => $failed_strings,
            ));
        }

        $translated_content = get_post_field('post_content', $translated_post_id);
        $content_changed    = ($compiled !== $norm($translated_content));

        if ($content_changed) {
            $wpdb->update(
                $wpdb->posts,
                array(
                    'post_content'      => $compiled,
                    'post_modified'     => current_time('mysql'),
                    'post_modified_gmt' => current_time('mysql', true),
                ),
                array('ID' => $translated_post_id)
            );
            clean_post_cache($translated_post_id);
            if (function_exists('icl_cache_clear')) icl_cache_clear();
            wp_cache_flush();
        }

        wp_send_json_success(array(
            'message'          => $content_changed
                ? 'Recompiled: ' . $match_count . ' replaced, ' . $no_match_count . ' failed'
                : 'NO CHANGES — already up to date',
            'job_id'           => $job_id,
            'compiled_length'  => strlen($compiled),
            'original_length'  => strlen($orig_content),
            'matched'          => $match_count,
            'failed'           => $no_match_count,
            'failed_strings'   => $failed_strings,
        ));
    }

}

// Initialize the plugin
new Lumo_AITR_Lite();

// Add custom cron schedule
add_filter('cron_schedules', 'lumoaitr_lite_cron_schedules');
function lumoaitr_lite_cron_schedules($schedules) {
    $schedules['every_minute'] = array(
        'interval' => 60,
        'display' => __('Every Minute', 'lumo-ai-translator-lite')
    );
    $schedules['every_two_minutes'] = array(
        'interval' => 120,
        'display' => __('Every Two Minutes', 'lumo-ai-translator-lite')
    );
    return $schedules;
}

/**
 * Decode WPML field data (base64 + ZLIB compressed)
 * WPML uses zlib compression + base64 encoding for all field data
 */
function lumoaitr_lite_decode_wpml_field($raw) {
    if (empty($raw)) {
        return $raw;
    }
    
    // Try base64 decode first
    $decoded = @base64_decode($raw, true);
    if ($decoded === false) {
        return $raw; // Not base64, return as-is
    }
    
    // Check if it's ZLIB compressed (starts with 0x78)
    if (strlen($decoded) >= 2) {
        $first_byte = ord($decoded[0]);
        if ($first_byte === 0x78) {
            // Try gzuncompress (zlib format)
            $decompressed = @gzuncompress($decoded);
            if ($decompressed !== false) {
                return $decompressed;
            }
            // Try gzinflate as fallback
            $decompressed = @gzinflate(substr($decoded, 2, -4));
            if ($decompressed !== false) {
                return $decompressed;
            }
        }
    }
    
    // Not compressed, return decoded
    return $decoded;
}

/**
 * Get title from queue item directly - FASTEST and MOST RELIABLE
 * This reads from source_content JSON stored in our queue table
 */
function lumoaitr_lite_get_queue_item_title($item) {
    global $wpdb;
    
    $title = '';

    // METHOD 1: Always prefer current WP post title (fresh, reflects edits)
    if (!empty($item->job_id)) {
        $post_data = $wpdb->get_row($wpdb->prepare("
            SELECT p.post_title, p.ID
            FROM {$wpdb->prefix}icl_translate_job tj
            JOIN {$wpdb->prefix}icl_translation_status ts ON tj.rid = ts.rid
            JOIN {$wpdb->prefix}icl_translations tr ON ts.translation_id = tr.translation_id
            JOIN {$wpdb->prefix}icl_translations tr_src ON tr.trid = tr_src.trid AND tr_src.source_language_code IS NULL
            JOIN {$wpdb->posts} p ON tr_src.element_id = p.ID
            WHERE tj.job_id = %d
        ", $item->job_id));
        
        if ($post_data && !empty($post_data->post_title)) {
            $title = trim($post_data->post_title);
            if (mb_strlen($title) > 80) {
                $title = mb_substr($title, 0, 77) . '...';
            }
            return $title;
        }
    }

    // METHOD 2: Get from source_content JSON (our stored snapshot)
    if (!empty($item->source_content)) {
        $content_array = json_decode($item->source_content, true);
        if (is_array($content_array)) {
            foreach ($content_array as $field) {
                // Check for title-like fields
                $type = isset($field['type']) ? strtolower($field['type']) : '';
                if (in_array($type, array('title', 'post_title', 'name', 'product_title'))) {
                    if (!empty($field['content'])) {
                        $title = trim(wp_strip_all_tags($field['content']));
                        if (!empty($title)) {
                            // Truncate long titles
                            if (mb_strlen($title) > 80) {
                                $title = mb_substr($title, 0, 77) . '...';
                            }
                            return $title;
                        }
                    }
                }
            }
            // If no title field found, use first non-empty text field
            foreach ($content_array as $field) {
                if (!empty($field['content']) && is_string($field['content'])) {
                    $text = trim(wp_strip_all_tags($field['content']));
                    if (!empty($text) && mb_strlen($text) > 3) {
                        if (mb_strlen($text) > 60) {
                            $text = mb_substr($text, 0, 57) . '...';
                        }
                        return $text;
                    }
                }
            }
        }
    }
    
    // METHOD 3: Get from WPML icl_translate table (stored package)
    if (!empty($item->job_id)) {
        $translate_data = $wpdb->get_row($wpdb->prepare("
            SELECT field_data
            FROM {$wpdb->prefix}icl_translate
            WHERE job_id = %d
            AND field_type = 'title'
            LIMIT 1
        ", $item->job_id));
    
        if ($translate_data && !empty($translate_data->field_data)) {
            // WPML stores as base64 + ZLIB compressed!
            $decoded = lumoaitr_lite_decode_wpml_field($translate_data->field_data);
            if (!empty($decoded)) {
                $title = trim(wp_strip_all_tags($decoded));
                if (mb_strlen($title) > 80) {
                    $title = mb_substr($title, 0, 77) . '...';
                }
                return $title;
            }
        }
    }
    
    // FINAL FALLBACK
    return 'Job #' . ($item->job_id ?: $item->id);
}

/**
 * Global function to get content name by job ID
 * DEEP WPML ANALYSIS - Multiple fallback methods
 */
function lumoaitr_lite_get_content_name_by_job_id($job_id, $as_link = false) {
    global $wpdb;
    
    // Validate job_id
    if (empty($job_id) || !is_numeric($job_id)) {
        return 'Unknown Job';
    }
    
    $job_id = intval($job_id);
    $post_title = '';
    $post_id = null;
    
    // ═══════════════════════════════════════════════════════════════
    // METHOD 0 (FASTEST): Get from OUR queue table source_content
    // We store title in source_content JSON when job is added
    // ═══════════════════════════════════════════════════════════════
    $queue_content = $wpdb->get_var($wpdb->prepare("
        SELECT source_content 
        FROM {$wpdb->prefix}lumo_ai_translator_queue 
        WHERE job_id = %d 
        LIMIT 1
    ", $job_id));
    
    if (!empty($queue_content)) {
        $content_array = json_decode($queue_content, true);
        if (is_array($content_array)) {
            foreach ($content_array as $item) {
                // Look for title field
                if (isset($item['type']) && in_array($item['type'], array('title', 'post_title', 'name'))) {
                    if (!empty($item['content'])) {
                        $post_title = trim(wp_strip_all_tags($item['content']));
                        if (!empty($post_title)) {
                            break;
                        }
                    }
                }
            }
        }
    }
    
    // ═══════════════════════════════════════════════════════════════
    // METHOD 1: Get title from icl_translate table (WPML internal)
    // WPML stores the original title here as base64 encoded
    // ═══════════════════════════════════════════════════════════════
    if (empty($post_title)) {
        $translate_data = $wpdb->get_row($wpdb->prepare("
            SELECT field_data, field_data_translated
            FROM {$wpdb->prefix}icl_translate
            WHERE job_id = %d
            AND field_type = 'title'
            LIMIT 1
        ", $job_id));
        
        if ($translate_data) {
            // Try original field_data first (base64 encoded)
            if (!empty($translate_data->field_data)) {
                $decoded = base64_decode($translate_data->field_data, true);
                if ($decoded !== false && !empty(trim($decoded))) {
                    $post_title = trim($decoded);
                } elseif (!empty(trim($translate_data->field_data))) {
                    $post_title = trim($translate_data->field_data);
                }
            }
            // If still empty, try translated field
            if (empty($post_title) && !empty($translate_data->field_data_translated)) {
                $decoded = base64_decode($translate_data->field_data_translated, true);
                if ($decoded !== false && !empty(trim($decoded))) {
                    $post_title = trim($decoded);
                }
            }
        }
    }
    
    // ═══════════════════════════════════════════════════════════════
    // METHOD 2: Get from translation_package in icl_translation_status
    // ═══════════════════════════════════════════════════════════════
    if (empty($post_title)) {
        $package_data = $wpdb->get_var($wpdb->prepare("
            SELECT ts.translation_package
            FROM {$wpdb->prefix}icl_translate_job tj
            JOIN {$wpdb->prefix}icl_translation_status ts ON tj.rid = ts.rid
            WHERE tj.job_id = %d
        ", $job_id));
        
        if (!empty($package_data)) {
            $package = maybe_unserialize($package_data);
            if (is_array($package)) {
            // Look for title in contents
                if (isset($package['contents']) && is_array($package['contents'])) {
                    foreach ($package['contents'] as $content) {
                        if (isset($content['field_type']) && $content['field_type'] === 'title') {
                            if (!empty($content['field_data'])) {
                                $post_title = trim($content['field_data']);
                        break;
                            }
                        }
                    }
                }
                // Try package name
                if (empty($post_title) && !empty($package['name'])) {
                    $post_title = trim($package['name']);
                }
            }
        }
    }
    
    // ═══════════════════════════════════════════════════════════════
    // METHOD 3: Get from actual WordPress post via trid
    // ═══════════════════════════════════════════════════════════════
    if (empty($post_title)) {
        // First get trid from job
        $trid_data = $wpdb->get_row($wpdb->prepare("
            SELECT tr.trid, tr.element_id, tr.element_type
            FROM {$wpdb->prefix}icl_translate_job tj
            JOIN {$wpdb->prefix}icl_translation_status ts ON tj.rid = ts.rid
            JOIN {$wpdb->prefix}icl_translations tr ON ts.translation_id = tr.translation_id
            WHERE tj.job_id = %d
        ", $job_id));
        
        if ($trid_data && !empty($trid_data->trid)) {
            // Get the SOURCE post (where source_language_code is NULL)
            // phpcs:disable WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- 'post_%' is a fixed WPML element_type prefix, not user input.
            $source_post = $wpdb->get_row($wpdb->prepare("
                SELECT tr.element_id, p.post_title
                FROM {$wpdb->prefix}icl_translations tr
                JOIN {$wpdb->posts} p ON tr.element_id = p.ID
                WHERE tr.trid = %d
                AND tr.source_language_code IS NULL
                AND tr.element_type LIKE 'post_%%'
            ", $trid_data->trid));
            
            if ($source_post && !empty($source_post->post_title)) {
                $post_title = trim($source_post->post_title);
                $post_id = $source_post->element_id;
            }
            
            // If still empty, try any post from this trid
            if (empty($post_title)) {
                $any_post = $wpdb->get_row($wpdb->prepare("
                    SELECT tr.element_id, p.post_title
                    FROM {$wpdb->prefix}icl_translations tr
                    JOIN {$wpdb->posts} p ON tr.element_id = p.ID
                    WHERE tr.trid = %d
                    AND p.post_title != ''
                    AND tr.element_type LIKE 'post_%%'
                    LIMIT 1
                ", $trid_data->trid));
                // phpcs:enable WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery

                if ($any_post && !empty($any_post->post_title)) {
                    $post_title = trim($any_post->post_title);
                    $post_id = $any_post->element_id;
                }
            }
        }
    }
    
    // ═══════════════════════════════════════════════════════════════
    // METHOD 4: Direct element_id lookup
    // ═══════════════════════════════════════════════════════════════
    if (empty($post_title)) {
        $direct_post = $wpdb->get_row($wpdb->prepare("
            SELECT p.ID, p.post_title
            FROM {$wpdb->prefix}icl_translate_job tj
            JOIN {$wpdb->prefix}icl_translation_status ts ON tj.rid = ts.rid
            JOIN {$wpdb->prefix}icl_translations tr ON ts.translation_id = tr.translation_id
            JOIN {$wpdb->posts} p ON tr.element_id = p.ID
            WHERE tj.job_id = %d
        ", $job_id));
        
        if ($direct_post && !empty($direct_post->post_title)) {
            $post_title = trim($direct_post->post_title);
            $post_id = $direct_post->ID;
        }
    }
    
    // ═══════════════════════════════════════════════════════════════
    // FINAL FALLBACK
    // ═══════════════════════════════════════════════════════════════
    if (empty($post_title)) {
        $post_title = 'Job #' . $job_id;
    }
    
    // Return with or without link
    if ($as_link && $post_id) {
        $edit_link = get_edit_post_link($post_id);
        if ($edit_link) {
            return '<a href="' . esc_url($edit_link) . '" target="_blank">' . esc_html($post_title) . '</a>';
        }
    }
    
    return $post_title;
}


/**
 * Get post data for job ID (for AJAX)
 */
function lumoaitr_lite_get_post_data_by_job_id($job_id) {
    global $wpdb;
    
    $job_data = $wpdb->get_row($wpdb->prepare("
        SELECT tj.job_id, tj.rid, ts.translation_id, ts.translation_package,
               tr.element_id, tr.element_type, tr.language_code, tr.source_language_code,
               tr_source.element_id as source_post_id
        FROM {$wpdb->prefix}icl_translate_job tj
        LEFT JOIN {$wpdb->prefix}icl_translation_status ts ON tj.rid = ts.rid
        LEFT JOIN {$wpdb->prefix}icl_translations tr ON ts.translation_id = tr.translation_id
        LEFT JOIN {$wpdb->prefix}icl_translations tr_source ON tr.trid = tr_source.trid 
            AND tr_source.source_language_code IS NULL
        WHERE tj.job_id = %d
    ", $job_id));
    
    if (!$job_data) {
        return array(
            'title' => __('Unknown Content', 'lumo-ai-translator-lite'),
            'edit_link' => '',
            'post_id' => null,
            'content_type' => 'unknown'
        );
    }
    
    // Try to get the ORIGINAL (source) post first
    $source_post_id = $job_data->source_post_id ?: $job_data->element_id;
    
    if ($source_post_id && strpos($job_data->element_type, 'post_') === 0) {
        $post_type = str_replace('post_', '', $job_data->element_type);
        $post = $wpdb->get_row($wpdb->prepare("
            SELECT ID, post_title FROM {$wpdb->posts} WHERE ID = %d
        ", $source_post_id));
        if ($post) {
            return array(
                'title' => $post->post_title ?: __('(No Title)', 'lumo-ai-translator-lite'),
                'edit_link' => admin_url('post.php?post=' . $post->ID . '&action=edit'),
                'post_id' => $post->ID,
                'content_type' => $post_type
            );
        }
    }
    
    // Fallback: try translation package
    if (!empty($job_data->translation_package)) {
        $package_data = maybe_unserialize($job_data->translation_package);
        if (isset($package_data['contents']) && is_array($package_data['contents'])) {
            foreach ($package_data['contents'] as $content) {
                if (isset($content['field_type']) && $content['field_type'] === 'title' && !empty($content['field_data'])) {
                    return array(
                        'title' => $content['field_data'],
                        'edit_link' => '',
                        'post_id' => null,
                        'content_type' => 'package'
                    );
                }
            }
        }
    }
    
    return array(
        'title' => __('Unknown Content', 'lumo-ai-translator-lite'),
        'edit_link' => '',
        'post_id' => null,
        'content_type' => 'unknown'
    );
} 
