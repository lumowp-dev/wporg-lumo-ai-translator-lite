<?php
/**
 * WPML Integration Class
 * Handles integration with WPML Translation Management
 */

if (!defined('ABSPATH')) {
    exit;
}

class Lumo_AITR_Lite_WPML_Integration {
    
    private $ai_translator_id;
    private $plugin_name;
    
    public function __construct($ai_translator_login, $plugin_name) {
        unset($ai_translator_login);
        $this->plugin_name = $plugin_name;
        $this->ai_translator_id = 0;

        // Look up an existing translator only. Never create users on construct
        // (front-end visitors must not be able to provision an account).
        $this->resolve_ai_translator_user_id();
        $this->init_hooks();

        // Schedule periodic scan for missing jobs
        if ( ! wp_next_scheduled( 'lumo_scan_missing_wpml_jobs' ) ) {
            wp_schedule_event( time(), 'every_two_minutes', 'lumo_scan_missing_wpml_jobs' );
        }
    }
    
    /**
     * Switch WPML Translation Editor to Classic (Legacy).
     * Mirrors WPML's own Settings save path used by WPML → Settings.
     *
     * @return bool True when Classic is active (already or after update).
     */
    public function enable_classic_translation_editor() {
        if (!defined('ICL_SITEPRESS_VERSION') || !defined('ICL_TM_TMETHOD_EDITOR')) {
            return false;
        }

        global $sitepress;
        if (!isset($sitepress) || !is_object($sitepress) || !method_exists($sitepress, 'get_setting') || !method_exists($sitepress, 'set_setting')) {
            return false;
        }

        $classic = ICL_TM_TMETHOD_EDITOR;
        $tm = $sitepress->get_setting('translation-management', array());
        if (!is_array($tm)) {
            $tm = array();
        }

        $current = isset($tm['doc_translation_method']) ? $tm['doc_translation_method'] : null;
        if ((string) $current === (string) $classic) {
            return true;
        }

        $tm['doc_translation_method'] = $classic;

        // Same dual-write WPML uses in Integrations Requirements when forcing Classic.
        $sitepress->set_setting('translation-management', $tm, true);
        $sitepress->set_setting('doc_translation_method', $classic, true);

        // Keep the loaded Translation Management object in sync for this request.
        global $iclTranslationManagement;
        if (isset($iclTranslationManagement) && is_object($iclTranslationManagement) && isset($iclTranslationManagement->settings) && is_array($iclTranslationManagement->settings)) {
            $iclTranslationManagement->settings['doc_translation_method'] = $classic;
        }

        return true;
    }

    private function init_hooks() {
        // Add hooks after WordPress has fully loaded
        add_action('init', array($this, 'register_filters'), 20);
        
        // Cron hook to scan missing jobs (ONLY via cron, NOT on every page load)
        add_action('lumo_scan_missing_wpml_jobs', array($this, 'check_missing_jobs'));
        
        // Re-assignment path (Jobs UI "assign translator") — NOT fired on first Send.
        add_action('wpml_tm_assign_translation_job', array($this, 'intercept_job_assignment'), 10, 4);

        // Primary path: WPML fires this when a local job is created via Dashboard / Send.
        // send_jobs() stores translator_id on create and never calls assign_translation_job().
        add_action('wpml_added_local_translation_job', array($this, 'handle_local_job_added'), 20, 1);

        // Batch path: fired at the end of send_jobs() with ['local' => [job_ids...]].
        add_action('wpml_added_translation_jobs', array($this, 'handle_added_translation_jobs'), 20, 3);

        // Delayed retry when job fields are not yet readable at create time.
        add_action('lumo_process_new_job', array($this, 'process_delayed_job'), 10, 1);
        
        // Handle job completion
        add_action('wpml_tm_job_completed', array($this, 'handle_job_completed'), 10, 1);
        
        // REMOVED: check_missing_jobs on wp_loaded - was causing resource exhaustion!
        // It now runs ONLY via cron (every 2 minutes) which is sufficient
    }
    
    /**
     * Register filters after WordPress and WPML are fully loaded
     */
    public function register_filters() {
        // Use static flag to prevent multiple registrations
        static $registered = false;
        if ($registered) {
            return;
        }
        $registered = true;
        
        // Add AI translator to dropdown - Use the correct filter
        add_filter('blog_translators', array($this, 'add_ai_translator_to_dropdown'), 5, 2);
        
        // Also try the WPML filter as backup
        add_filter('wpml_tm_translators_list', array($this, 'add_ai_translator_to_dropdown_backup'), 5);
        
        // Add AI translator to AJAX calls
        add_filter('icl_tm_translators_list', array($this, 'add_ai_translator_to_dropdown_backup'), 5);
        
        // Force refresh translators cache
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
        
        // Only log once per day
        $log_key = 'lumo_filters_registered_logged';
        if (!get_transient($log_key)) {
            $this->log_info('Filters registered after init');
            set_transient($log_key, true, DAY_IN_SECONDS);
        }
    }
    
    /**
     * Add AI translator to WPML translator dropdown - for blog_translators filter
     */
    public function add_ai_translator_to_dropdown($translators, $args = array()) {
        
        $this->log_info('blog_translators filter called', array('count' => count($translators), 'args' => $args));
        
        // Check if AI translator is not already in the list
        $ai_exists = false;
        foreach ($translators as $translator) {
            if (isset($translator->ID) && $translator->ID == $this->ai_translator_id) {
                $ai_exists = true;
                break;
            }
        }
        
        if (!$ai_exists && $this->ai_translator_id) {
            $ai_translator = new stdClass();
            $ai_translator->ID = $this->ai_translator_id;
            $ai_translator->display_name = $this->plugin_name;
            $ai_translator->user_login = 'lumo_ai_translator';
            $ai_translator->nickname = 'AI Translator';
            
            // Add to beginning of array for prominence
            array_unshift($translators, $ai_translator);
            
            $this->log_info('AI Translator added via blog_translators', array('total_count' => count($translators), 'ai_id' => $this->ai_translator_id));
        }
        
        return $translators;
    }
    
    /**
     * Backup method for other translator filters
     */
    public function add_ai_translator_to_dropdown_backup($translators) {
        
        $this->log_info('backup filter called', array('count' => count($translators)));
        
        // Check if AI translator is not already in the list
        $ai_exists = false;
        foreach ($translators as $translator) {
            if (isset($translator->ID) && $translator->ID == $this->ai_translator_id) {
                $ai_exists = true;
                break;
            }
        }
        
        if (!$ai_exists && $this->ai_translator_id) {
            $ai_translator = new stdClass();
            $ai_translator->ID = $this->ai_translator_id;
            $ai_translator->display_name = $this->plugin_name;
            $ai_translator->user_login = 'lumo_ai_translator';
            $ai_translator->nickname = 'AI Translator';
            
            // Add to beginning of array for prominence
            array_unshift($translators, $ai_translator);
            
            $this->log_info('AI Translator added via backup filter', array('total_count' => count($translators), 'ai_id' => $this->ai_translator_id));
        }
        
        return $translators;
    }
    
    /**
     * Intercept job assignment and check if AI translator is selected
     * Hook: wpml_tm_assign_translation_job
     */
    public function intercept_job_assignment($job_id, $translator_id, $service, $type) {
        
        // Log all job assignments for debugging
        $this->log_info('Job assignment hook called', array(
            'job_id' => $job_id,
            'translator_id' => $translator_id,
            'service' => $service,
            'type' => $type,
            'ai_translator_id' => $this->ai_translator_id
        ));
        
        // Add to queue for debugging even if not AI translator
        if (!$job_id) {
            $this->log_error('No job ID provided');
            return;
        }
        
        if ($translator_id != $this->ai_translator_id) {
            $this->log_info('Job assigned to different translator', array(
                'assigned_to' => $translator_id,
                'ai_translator' => $this->ai_translator_id
            ));
            return;
        }
        
        $this->log_info('AI job assignment detected', array(
            'job_id' => $job_id,
            'translator_id' => $translator_id,
            'service' => $service,
            'type' => $type
        ));
        
        // Get job details
        $job = $this->get_job_details($job_id);
        
        if (!$job) {
            $this->log_error('Job not found: ' . $job_id);
            return;
        }
        
        // Process AI job
        $this->process_ai_job($job);
    }
    
    /**
     * Handle job completion
     */
    public function handle_job_completed($job_id) {
        
        if (!$job_id) {
            return;
        }
        
        // Log completion
        $this->log_info('Job completed: ' . $job_id);
    }
    
    /**
     * Handle a newly created local WPML translation job.
     * Hook: wpml_added_local_translation_job
     *
     * @param int $job_id WPML job ID.
     */
    public function handle_local_job_added($job_id) {
        $this->log_info('Local translation job added: ' . (int) $job_id);
        $this->queue_ai_job_from_wpml((int) $job_id, true);
    }

    /**
     * Handle the batch of jobs created by WPML send_jobs().
     * Hook: wpml_added_translation_jobs
     *
     * @param array $added_jobs Jobs grouped by translation service.
     * @param mixed $send_from  Send origin flag from WPML.
     * @param mixed $batch      Optional batch object.
     */
    public function handle_added_translation_jobs($added_jobs, $send_from = null, $batch = null) {
        unset($send_from, $batch);

        if (empty($added_jobs) || !is_array($added_jobs)) {
            return;
        }

        $local_jobs = array();
        if (!empty($added_jobs['local']) && is_array($added_jobs['local'])) {
            $local_jobs = $added_jobs['local'];
        }

        if (empty($local_jobs)) {
            return;
        }

        $this->log_info('Batch local jobs received', array('count' => count($local_jobs)));

        foreach ($local_jobs as $job_id) {
            $this->queue_ai_job_from_wpml((int) $job_id, true);
        }
    }

    /**
     * Delayed retry for a job whose fields were not ready at create time.
     * Hook: lumo_process_new_job
     *
     * @param int $job_id WPML job ID.
     */
    public function process_delayed_job($job_id) {
        $this->log_info('Processing delayed job: ' . (int) $job_id);
        $this->queue_ai_job_from_wpml((int) $job_id, false);
    }

    /**
     * Queue a WPML job when it is assigned to the Lumo AI translator.
     *
     * @param int  $job_id          WPML job ID.
     * @param bool $schedule_retry  Schedule a short retry if content is not ready yet.
     * @return bool True when the job was queued (or already being processed).
     */
    public function queue_ai_job_from_wpml($job_id, $schedule_retry = false) {
        $job_id = (int) $job_id;
        if ($job_id <= 0) {
            return false;
        }

        $this->resolve_ai_translator_user_id();
        if (!$this->ai_translator_id) {
            $this->log_error('AI translator user missing; cannot queue job ' . $job_id);
            return false;
        }

        $job = $this->get_job_details($job_id);
        if (!$job) {
            $this->log_error('Job not found while queueing: ' . $job_id);
            if ($schedule_retry) {
                $this->schedule_job_retry($job_id);
            }
            return false;
        }

        if ((int) $job->translator_id !== (int) $this->ai_translator_id) {
            $this->log_info('Skipping non-AI job', array(
                'job_id' => $job_id,
                'translator_id' => (int) $job->translator_id,
                'ai_translator_id' => (int) $this->ai_translator_id,
            ));
            return false;
        }

        if (!Lumo_AITR_Lite_Features::can_queue_job($job_id, $job)) {
            $this->log_info('Job not queued (feature gate)', array(
                'job_id' => $job_id,
            ));
            return false;
        }

        if (isset($job->translated) && (int) $job->translated === 1 && empty($job->needs_update)) {
            $this->log_info('Skipping already-translated job without needs_update', array(
                'job_id' => $job_id,
            ));
            return false;
        }

        $content = $this->get_job_content($job_id);
        if (empty($content)) {
            $this->log_info('No readable content yet for job: ' . $job_id);
            if ($schedule_retry) {
                $this->schedule_job_retry($job_id);
            }
            return false;
        }

        $this->add_to_queue($job, $content);
        $this->update_job_status($job_id, 'in_progress');
        $this->log_info('AI job queued from WPML create/send path: ' . $job_id);

        return true;
    }

    /**
     * Schedule a one-shot retry for a job that was not ready yet.
     *
     * @param int $job_id WPML job ID.
     */
    private function schedule_job_retry($job_id) {
        $job_id = (int) $job_id;
        if ($job_id <= 0) {
            return;
        }

        $args = array($job_id);
        if (!wp_next_scheduled('lumo_process_new_job', $args)) {
            wp_schedule_single_event(time() + 5, 'lumo_process_new_job', $args);
            $this->log_info('Scheduled delayed queue retry for job: ' . $job_id);
        }
    }
    
    /**
     * Check for missing jobs periodically
     * PERFORMANCE: This should ONLY run via cron, not on every page load
     */
    public function check_missing_jobs($force = false) {
        
        // PERFORMANCE FIX: Add transient-based throttle to prevent multiple runs
        // Even when called via cron, prevent running more than once per 60 seconds
        $throttle_key = 'lumo_check_missing_jobs_throttle';
        if (!$force && get_transient($throttle_key)) {
            return; // Already ran recently
        }
        set_transient($throttle_key, 1, 60); // 60 seconds throttle
        
        global $wpdb;
        $queue_table = $wpdb->prefix . 'lumo_ai_translator_queue';
        
        // Get AI translator user ID (cached)
        static $ai_user_id = null;
        if ($ai_user_id === null) {
            $ai_user = get_user_by('login', 'lumo_ai_translator');
            $ai_user_id = $ai_user ? $ai_user->ID : false;
        }
        
        if (!$ai_user_id) {
            return; // AI user not found
        }
        
        // Find jobs assigned to AI translator that need processing:
        // 1. Not in queue at all (new jobs)
        // 2. In queue as completed but WPML says needs_update (re-translation from WPML UI)
        $missing_jobs = $wpdb->get_results($wpdb->prepare("
            SELECT j.job_id
            FROM {$wpdb->prefix}icl_translate_job j
            LEFT JOIN $queue_table q ON j.job_id = q.job_id
            WHERE q.job_id IS NULL
            AND j.translator_id = %d
            AND j.translated = 0
            ORDER BY j.job_id DESC
            LIMIT 30
        ", $ai_user_id));
        
        $needs_retranslate = $wpdb->get_results($wpdb->prepare("
            SELECT j.job_id
            FROM {$wpdb->prefix}icl_translate_job j
            JOIN $queue_table q ON j.job_id = q.job_id
            JOIN {$wpdb->prefix}icl_translation_status ts ON j.rid = ts.rid
            WHERE q.status IN ('completed', 'failed')
            AND j.translator_id = %d
            AND ts.needs_update = 1
            ORDER BY j.job_id DESC
            LIMIT 20
        ", $ai_user_id));
        
        $all_jobs = array_merge(
            $missing_jobs ? $missing_jobs : array(),
            $needs_retranslate ? $needs_retranslate : array()
        );

        if ($all_jobs) {
            $this->log_info('Found jobs needing processing', array(
                'missing' => count($missing_jobs ?: []),
                'retranslate' => count($needs_retranslate ?: []),
            ));
            
            foreach ($all_jobs as $job) {
                $this->auto_add_job_to_queue($job->job_id);
            }
        }
    }
    
    /**
     * Automatically add job to queue
     */
    public function auto_add_job_to_queue($job_id) {
        // Get job details
        $job = $this->get_job_details($job_id);
        
        if (!$job) {
            $this->log_error('Auto-add: Job not found: ' . $job_id);
            return false;
        }
        
        // Get job content
        $content = $this->get_job_content($job_id);
        
        if (empty($content)) {
            $this->log_info('Auto-add: No translatable content for job: ' . $job_id);
            return false;
        }
        
        // Add to queue with default priority
        $this->add_to_queue($job, $content);
        
        $this->log_info('Auto-added job to queue: ' . $job_id);
        return true;
    }
    
    /**
     * Get job details from WPML database
     */
    public function get_job_details($job_id) {
        global $wpdb;
        
        $job = $wpdb->get_row($wpdb->prepare("
            SELECT tj.job_id, tj.translator_id, tj.rid, tj.translated, tj.manager_id,
                   ts.status, ts.translation_id, ts.translation_service, 
                   ts.translation_package, ts.needs_update, ts.md5,
                   tr.language_code as target_language, tr.source_language_code as source_language
            FROM {$wpdb->prefix}icl_translate_job tj
            LEFT JOIN {$wpdb->prefix}icl_translation_status ts ON tj.rid = ts.rid
            LEFT JOIN {$wpdb->prefix}icl_translations tr ON ts.translation_id = tr.translation_id
            WHERE tj.job_id = %d
        ", $job_id));
        
        return $job;
    }
    
    /**
     * Process AI translation job
     */
    private function process_ai_job($job) {
        
        if (!$job || !$job->job_id) {
            return;
        }

        // Safety guard: WPML can re-fire assignment/saved hooks for already completed jobs.
        // If a job is already translated and does NOT need update, do NOT requeue it.
        // Requeuing would reset existing completed queue rows back to pending (and may wipe WPML fields).
        if (isset($job->translated) && (int) $job->translated === 1 && empty($job->needs_update)) {
            $this->log_info(
                'Skipping queue add: job already translated and does not need update',
                array(
                    'job_id' => $job->job_id,
                    'translated' => (int) $job->translated,
                    'needs_update' => (int) $job->needs_update,
                )
            );
            return;
        }
        
        // Get job content
        $job_content = $this->get_job_content($job->job_id);
        
        if (!$job_content) {
            $this->log_error("No content found for job ID: " . $job->job_id);
            return;
        }
        
        // Add to AI translation queue
        $this->add_to_queue($job, $job_content);
        
        // Update job status
        $this->update_job_status($job->job_id, 'in_progress');
        
        $this->log_info("AI translation job added to queue: " . $job->job_id);
    }
    
    /**
     * Get job content for translation
     * Always include ALL fields (even finished ones) to ensure re-translation works
     */
    public function get_job_content($job_id, $force_all = false) {
        global $wpdb;
        
        $job_elements = $wpdb->get_results($wpdb->prepare("
            SELECT field_type, field_data, field_data_translated, field_finished, tid
            FROM {$wpdb->prefix}icl_translate
            WHERE job_id = %d
        ", $job_id));
        
        if (!$job_elements) {
            $this->log_error('No elements found in icl_translate for job: ' . $job_id);
            return false;
        }
        
        $content = array();
        
        // Skip patterns - these field types don't need translation
        $skip_patterns = array(
            'should_translate_media_',
            'original_id',
            '_wp_attachment_',
            'field_type_',
            'md5_',
        );
        
        // Load ALL fields with data, regardless of finished status
        foreach ($job_elements as $element) {
            if (!empty($element->field_data)) {
                // Check if this field type should be skipped
                $should_skip = false;
                foreach ($skip_patterns as $pattern) {
                    if (strpos($element->field_type, $pattern) === 0) {
                        $should_skip = true;
                        break;
                    }
                }
                
                if (!$should_skip) {
                    $content[] = array(
                        'type' => $element->field_type,
                        'content' => $element->field_data,
                        'tid' => $element->tid
                    );
                }
            }
        }
        
        $this->log_info('Loaded ' . count($content) . ' fields for job ' . $job_id);
        return $content;
    }
    
    /**
     * Add job to AI translation queue
     */
    public function add_to_queue($job, $content) {
        
        require_once LUMO_AITR_LITE_PATH . 'includes/class-queue-manager.php';
        $queue_manager = new Lumo_AITR_Lite_Queue_Manager('lumo_ai_translator_queue');
        
        // Prepare content for translation
        $prepared_content = $this->prepare_content_for_translation($content);
        
        // Calculate priority
        $priority = $this->calculate_priority($job, $content);
        
        // Add to queue
        $queue_id = $queue_manager->add_to_queue(
            $job->job_id,
            'lumo_ai_translator',
            $prepared_content,
            $job->source_language ?: 'en',
            $job->target_language ?: 'fa',
            $priority
        );
        
        if ($queue_id) {
            $this->log_info("Job added to AI queue: " . $job->job_id . " (Queue ID: $queue_id)");
        } else {
            $this->log_error("Failed to add job to AI queue: " . $job->job_id);
        }
    }
    
    /**
     * Prepare content for AI translation
     */
    private function prepare_content_for_translation($content) {
        $prepared = array();
        
        foreach ($content as $item) {
            $original_content = $item['content'];
            $processed_content = $this->decode_content_if_needed($original_content);
            
            $prepared[] = array(
                'type' => $item['type'],
                'content' => $processed_content,
                'tid' => $item['tid']
            );
            
            // Log if content was decoded
            if ($processed_content !== $original_content) {
                $this->log_info('Content was base64 decoded', array(
                    'original_length' => strlen($original_content),
                    'decoded_length' => strlen($processed_content),
                    'preview' => substr($processed_content, 0, 100)
                ));
            }
        }
        
        return $prepared;
    }
    
    /**
     * Detect and decode base64 content if needed
     * Also handles ZLIB decompression (WPML compresses content!)
     */
    private function decode_content_if_needed($content) {
        // Skip empty content
        if (empty($content)) {
            return $content;
        }
        
        // Check if content looks like base64
        if ($this->is_likely_base64($content)) {
            $decoded = base64_decode($content, true);
            
            if ($decoded !== false) {
                // Check if decoded content is ZLIB compressed
                // WPML compresses content with zlib before base64 encoding
                // Zlib compressed data starts with 0x78 (0x789c for default compression)
                if (strlen($decoded) >= 2) {
                    $first_byte = ord($decoded[0]);
                    $second_byte = ord($decoded[1]);
                    
                    // Check for zlib header (0x78 0x01, 0x78 0x5e, 0x78 0x9c, 0x78 0xda)
                    if ($first_byte === 0x78 && in_array($second_byte, [0x01, 0x5e, 0x9c, 0xda])) {
                        // Try to decompress with zlib
                        $decompressed = @gzuncompress($decoded);
                        if ($decompressed !== false) {
                            $this->log_info('Successfully decompressed ZLIB content (was ' . strlen($decoded) . ' bytes, now ' . strlen($decompressed) . ' bytes)');
                            $content = $decompressed;
                        } else {
                            // Try gzinflate as fallback (raw deflate without header)
                            $decompressed = @gzinflate(substr($decoded, 2, -4));
                            if ($decompressed !== false) {
                                $this->log_info('Successfully decompressed with gzinflate');
                                $content = $decompressed;
                            } else {
                                $this->log_info('ZLIB decompression failed, using raw decoded content');
                                // Use decoded content as-is if decompression fails
                                if ($this->is_valid_text_content($decoded)) {
                                    $content = $decoded;
                                }
                            }
                        }
                    } elseif ($this->is_valid_text_content($decoded)) {
                        // Not compressed, just base64 encoded text
                        $this->log_info('Successfully decoded base64 content (no compression)');
                        $content = $decoded;
                    }
                } elseif ($this->is_valid_text_content($decoded)) {
                    $this->log_info('Successfully decoded base64 content');
                    $content = $decoded;
                }
            }
        }
        
        // Normalize escaped newlines in source content
        // This fixes issues where original content has literal \n sequences
        $content = $this->normalize_newlines($content);
        
        return $content;
    }
    
    /**
     * Normalize escaped newlines in content
     * Converts literal \n sequences to actual newlines
     * This fixes the \\n\\n issue in both source and translated content
     */
    private function normalize_newlines($text) {
        if (empty($text) || !is_string($text)) {
            return $text;
        }
        
        $original_length = strlen($text);
        
        // Convert double-escaped newlines (\\n) to actual newlines
        // This handles JSON-escaped newlines
        $text = str_replace('\\\\n', "\n", $text);
        
        // Convert literal \n (two characters: backslash + n) to actual newlines
        // Use negative lookbehind to not match \\n (already handled above)
        $text = preg_replace('/(?<!\\\\)\\\\n/', "\n", $text);
        
        // Handle carriage returns similarly
        $text = str_replace('\\\\r', "\r", $text);
        $text = preg_replace('/(?<!\\\\)\\\\r/', "\r", $text);
        
        // Handle tabs
        $text = str_replace('\\\\t', "\t", $text);
        $text = preg_replace('/(?<!\\\\)\\\\t/', "\t", $text);
        
        if (strlen($text) !== $original_length) {
            $this->log_info('Normalized newlines in content', array(
                'original_length' => $original_length,
                'new_length' => strlen($text)
            ));
        }
        
        return $text;
    }
    
    /**
     * Check if content is likely base64 encoded
     * FIXED: More lenient check to handle short titles too
     */
    private function is_likely_base64($content) {
        // Must be a string
        if (!is_string($content)) {
            return false;
        }
        
        // Remove whitespace for checking
        $clean_content = preg_replace('/\s/', '', $content);
        
        // Allow even short base64 strings (min 4 chars for valid base64)
        // FIXED: was 10, now 4 to handle short titles
        if (strlen($clean_content) < 4 || strlen($clean_content) > 2000000) {
            return false;
        }
        
        // Check if it matches base64 pattern
        if (!preg_match('/^[A-Za-z0-9+\/]*={0,2}$/', $clean_content)) {
            return false;
        }
        
        // Length should be multiple of 4 (with padding)
        if (strlen($clean_content) % 4 !== 0) {
            return false;
        }
        
        return true;
    }
    
    /**
     * Check if decoded content looks like valid text
     */
    private function is_valid_text_content($content) {
        // Must be a string
        if (!is_string($content)) {
            $this->log_info('Content validation failed: not a string');
            return false;
        }
        
        // Should contain printable characters
        if (strlen(trim($content)) === 0) {
            $this->log_info('Content validation failed: empty after trimming');
            return false;
        }
        
        // Log content for debugging
        $this->log_info('Validating content', array(
            'length' => strlen($content),
            'preview' => substr($content, 0, 50),
            'encoding' => mb_detect_encoding($content, 'UTF-8,ASCII', true)
        ));
        
        // More lenient check for Persian/Arabic text
        // Check if content contains Persian/Arabic characters
        if (preg_match('/[\x{0600}-\x{06FF}]/u', $content)) {
            $this->log_info('Content contains Persian/Arabic characters - valid');
            return true;
        }
        
        // Check for English letters and common characters
        if (preg_match('/[a-zA-Z]/', $content)) {
            $this->log_info('Content contains English letters - valid');
            return true;
        }
        
        // Check for HTML content
        if (strpos($content, '<') !== false && strpos($content, '>') !== false) {
            $this->log_info('Content contains HTML tags - valid');
            return true;
        }
        
        // Check for numbers and basic punctuation
        if (preg_match('/[0-9\s\.,;:!?\-_(){}[\]]+/', $content)) {
            $this->log_info('Content contains numbers/punctuation - valid');
            return true;
        }
        
        $this->log_info('Content validation failed: no recognizable text patterns');
        return false;
    }
    
    /**
     * Calculate priority based on content
     */
    private function calculate_priority($job, $content) {
        
        // Default priority
        $priority = 5;
        
        // Higher priority for smaller content
        $total_length = 0;
        foreach ($content as $item) {
            $total_length += strlen($item['content']);
        }
        
        if ($total_length < 500) {
            $priority = 3; // Higher priority for short content
        } elseif ($total_length > 2000) {
            $priority = 7; // Lower priority for long content
        }
        
        return $priority;
    }
    
    /**
     * Update WPML job status
     */
    private function update_job_status($job_id, $status) {
        global $wpdb;
        
        // Log status update
        $this->log_info("Updating job status: $job_id to $status");
    }
    
    /**
     * Modify translator display name
     */
    public function modify_translator_display($display, $translator_id, $translator_data) {
        
        if ($translator_id == $this->ai_translator_id) {
            return $this->plugin_name . ' (AI)';
        }
        
        return $display;
    }
    
    /**
     * Whether this request may create or mutate the WPML translator account.
     *
     * @return bool
     */
    private function current_request_may_provision_translator() {
        if (defined('WP_CLI') && WP_CLI) {
            return true;
        }

        return is_admin() && current_user_can('manage_options');
    }

    /**
     * Create or repair the AI translator user.
     *
     * Front-end visitors must not be able to provision this account.
     */
    private function ensure_ai_translator_user() {
        $this->resolve_ai_translator_user_id();

        if (!$this->current_request_may_provision_translator()) {
            return;
        }

        // Use static flag to prevent duplicate bootstrap work in the same request.
        static $executed = false;
        if ($executed) {
            return;
        }
        $executed = true;
        
        $user = get_user_by('login', 'lumo_ai_translator');
        
        if (!$user) {
            // Create AI translator user
            $user_id = wp_create_user(
                'lumo_ai_translator',
                wp_generate_password(20, false),
                'lumo-ai-translator-lite@localhost'
            );
            
            if (!is_wp_error($user_id)) {
                // Add translate capability
                $user = new WP_User($user_id);
                $user->add_cap('translate');
                
                // Set display name
                wp_update_user(array(
                    'ID' => $user_id,
                    'display_name' => 'Auto AI Translator For WPML',
                    'nickname' => 'Auto AI Translator',
                    'first_name' => 'AI',
                    'last_name' => 'Translator'
                ));
                
                // Set language pairs for AI translator
                $this->set_language_pairs_for_ai_translator($user_id);
                
                $this->ai_translator_id = $user_id;
                $this->log_info('AI Translator user created with ID: ' . $user_id);
            } else {
                $this->log_error('Failed to create AI translator user: ' . $user_id->get_error_message());
            }
        } else {
            $this->ai_translator_id = $user->ID;
            
            // Ensure user has translate capability
            if (!$user->has_cap('translate')) {
                $user->add_cap('translate');
            }
            
            if (!$this->is_registered_as_wpml_translator($user->ID)) {
                $this->set_language_pairs_for_ai_translator($user->ID);
            }
            
            // Only log once per day
            $last_log = get_transient('lumo_ai_translator_user_logged');
            if (!$last_log) {
                $this->log_info('AI Translator user exists');
                set_transient('lumo_ai_translator_user_logged', true, DAY_IN_SECONDS);
            }
        }
        
        $this->clear_wpml_translator_caches();
    }

    /**
     * Resolve and cache the AI translator user ID for the current object.
     *
     * @return int
     */
    private function resolve_ai_translator_user_id() {
        if ($this->ai_translator_id && is_numeric($this->ai_translator_id)) {
            return (int) $this->ai_translator_id;
        }

        $user = get_user_by('login', 'lumo_ai_translator');
        if ($user) {
            $this->ai_translator_id = (int) $user->ID;
            return $this->ai_translator_id;
        }

        $this->ai_translator_id = 0;
        return 0;
    }

    /**
     * Whether the AI user is registered as a WPML translator (capability + language pairs).
     *
     * @param int|null $user_id Optional user ID.
     * @return bool
     */
    public function is_registered_as_wpml_translator($user_id = null) {
        if (!$user_id) {
            $user_id = $this->resolve_ai_translator_user_id();
        }

        if (!$user_id) {
            return false;
        }

        $user = get_userdata($user_id);
        if (!$user) {
            return false;
        }

        $translate_cap = $this->get_wpml_translate_capability();
        if (!$user->has_cap($translate_cap)) {
            return false;
        }

        $pairs = $this->get_wpml_language_pairs($user_id);

        return !empty($pairs);
    }

    /**
     * Register (or repair) the AI translator inside WPML Translation Management.
     *
     * @param bool $force_refresh_pairs Re-apply all active language pairs.
     * @return array{success:bool,message:string,user_id:int,already_registered:bool}
     */
    public function register_as_wpml_translator($force_refresh_pairs = true) {
        if (!$this->current_request_may_provision_translator()) {
            return array(
                'success' => false,
                'message' => __('Translator registration can only be run by an administrator.', 'lumo-ai-translator-lite'),
                'user_id' => (int) $this->resolve_ai_translator_user_id(),
                'already_registered' => false,
            );
        }

        $this->ensure_ai_translator_user();

        $user_id = (int) $this->resolve_ai_translator_user_id();
        if (!$user_id) {
            return array(
                'success' => false,
                'message' => __('Could not create the Auto AI Translator For WPML user.', 'lumo-ai-translator-lite'),
                'user_id' => 0,
                'already_registered' => false,
            );
        }

        $already_registered = $this->is_registered_as_wpml_translator($user_id);
        $user = new WP_User($user_id);
        $translate_cap = $this->get_wpml_translate_capability();

        if (!$user->has_cap($translate_cap)) {
            $user->add_cap($translate_cap);
        }

        if ($force_refresh_pairs || !$already_registered) {
            $this->set_language_pairs_for_ai_translator($user_id);
        }

        do_action('wpml_update_translator', $user_id);
        $this->clear_wpml_translator_caches();

        $registered_now = $this->is_registered_as_wpml_translator($user_id);
        if (!$registered_now) {
            return array(
                'success' => false,
                'message' => __('Registration failed. Check that WPML has at least two active languages.', 'lumo-ai-translator-lite'),
                'user_id' => $user_id,
                'already_registered' => false,
            );
        }

        if ($already_registered && !$force_refresh_pairs) {
            $message = __('Auto AI Translator For WPML is already listed in WPML.', 'lumo-ai-translator-lite');
        } elseif ($already_registered) {
            $message = __('Auto AI Translator For WPML was refreshed in WPML.', 'lumo-ai-translator-lite');
        } else {
            $message = __('Auto AI Translator For WPML was added to WPML translators.', 'lumo-ai-translator-lite');
        }

        return array(
            'success' => true,
            'message' => $message,
            'user_id' => $user_id,
            'already_registered' => $already_registered,
        );
    }

    /**
     * Clear WPML translator caches.
     */
    public function clear_wpml_translator_caches() {
        delete_transient('icl_translators_cached');
        wp_cache_delete('blog_translators', 'wpml');

        if (class_exists('WPML_Translation_Roles_Records')) {
            delete_option('wpml-cache-translators-translate');
            delete_option('wpml-cache-translators-manage_translations');
        }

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
    }

    /**
     * @return string
     */
    private function get_wpml_translate_capability() {
        if (class_exists('\WPML\LIB\WP\User')) {
            return \WPML\LIB\WP\User::CAP_TRANSLATE;
        }

        return 'translate';
    }

    /**
     * @param int $user_id User ID.
     * @return array
     */
    private function get_wpml_language_pairs($user_id) {
        if (!class_exists('WPML_Language_Pair_Records') || !class_exists('WPML_Language_Records')) {
            return array();
        }

        global $wpdb;
        $language_records = new WPML_Language_Records($wpdb);
        $pair_records = new WPML_Language_Pair_Records($wpdb, $language_records);

        return $pair_records->get($user_id);
    }
    
    /**
     * Set language pairs for AI translator
     */
    private function set_language_pairs_for_ai_translator($user_id) {
        global $wpdb, $sitepress;

        if (!$sitepress) {
            return false;
        }

        if (class_exists('WPML_All_Language_Pairs') && class_exists('WPML_Language_Pair_Records') && class_exists('WPML_Language_Records')) {
            $language_pairs = WPML_All_Language_Pairs::get();

            if (empty($language_pairs)) {
                $this->set_translator_capabilities_fallback($user_id);
                return false;
            }

            $language_records = new WPML_Language_Records($wpdb);
            $pair_records = new WPML_Language_Pair_Records($wpdb, $language_records);
            $pair_records->store($user_id, $language_pairs);

            $this->log_info('Language pairs stored for AI translator: ' . $user_id);
            return true;
        }

        $active_languages = $sitepress->get_active_languages();
        if (empty($active_languages) || count($active_languages) < 2) {
            $this->set_translator_capabilities_fallback($user_id);
            return false;
        }

        $language_pairs = array();
        foreach ($active_languages as $from_lang => $from_data) {
            $language_pairs[$from_lang] = array();
            foreach ($active_languages as $to_lang => $to_data) {
                if ($from_lang !== $to_lang) {
                    $language_pairs[$from_lang][] = $to_lang;
                }
            }
        }

        $meta_key = $wpdb->prefix . 'language_pairs';
        update_user_meta($user_id, $meta_key, $this->convert_language_pairs_to_storage_format($language_pairs));

        $this->log_info('Language pairs stored via user meta for AI translator: ' . $user_id);
        return true;
    }

    /**
     * @param array $language_pairs Language pairs in list format.
     * @return array
     */
    private function convert_language_pairs_to_storage_format($language_pairs) {
        $stored = array();

        foreach ($language_pairs as $from => $to_langs) {
            $stored[$from] = array();
            foreach ($to_langs as $lang) {
                $stored[$from][$lang] = 1;
            }
        }

        return $stored;
    }
    
    /**
     * Fallback method to set translator capabilities when table doesn't exist
     */
    private function set_translator_capabilities_fallback($user_id) {
        global $sitepress;
        
        // Use static flag to prevent multiple executions in same request
        static $executed = false;
        if ($executed) {
            return;
        }
        $executed = true;
        
        // Try to use WPML's translation management functions
        if (function_exists('wpml_tm_load_blog_translators')) {
            $this->clear_wpml_translator_caches();
            
            // Only log once per day
            $log_key = 'lumo_wpml_fallback_logged';
            if (!get_transient($log_key)) {
                $this->log_info('Using WPML fallback approach for translator capabilities');
                set_transient($log_key, true, DAY_IN_SECONDS);
            }
        }
        
        // Try to add the user to WPML's translator role
        if (function_exists('wpml_tm_add_translator_role')) {
            $active_languages = $sitepress ? $sitepress->get_active_languages() : array();
            $language_pairs = array();
            
            foreach ($active_languages as $from_lang => $from_data) {
                foreach ($active_languages as $to_lang => $to_data) {
                    if ($from_lang !== $to_lang) {
                        $language_pairs[] = array(
                            'from' => $from_lang,
                            'to' => $to_lang
                        );
                    }
                }
            }
            
            if (!empty($language_pairs)) {
                // Only log once per day
                $log_key = 'lumo_wpml_pairs_logged';
                if (!get_transient($log_key)) {
                    $this->log_info('Set translator capabilities via WPML functions', array('pairs' => count($language_pairs)));
                    set_transient($log_key, true, DAY_IN_SECONDS);
                }
            }
        }
        
        // Ensure user has the right capabilities
        $user = new WP_User($user_id);
        if (!$user->has_cap('translate')) {
            $user->add_cap('translate');
        }
        
        // Add WPML translator role if it exists
        if (get_role('wpml_translator')) {
            $user->add_role('wpml_translator');
        }
        
        // Only log once per day
        $log_key = 'lumo_wpml_capabilities_logged_' . $user_id;
        if (!get_transient($log_key)) {
            $this->log_info('Applied fallback translator capabilities for user: ' . $user_id);
            set_transient($log_key, true, DAY_IN_SECONDS);
        }
    }
    
    /**
     * Get AI translator ID
     */
    public function get_ai_translator_id() {
        return $this->ai_translator_id;
    }
    
    /**
     * Log info message
     */
    private function log_info($message, $context = array()) {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            $log_message = '[Lumo AI Translator] INFO: ' . $message;
            if (!empty($context)) {
                $log_message .= ' | Context: ' . json_encode($context);
            }
            lumoaitr_lite_log($log_message);
        }
    }
    
    /**
     * Log error message
     */
    private function log_error($message, $context = array()) {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            $log_message = '[Lumo AI Translator] ERROR: ' . $message;
            if (!empty($context)) {
                $log_message .= ' | Context: ' . json_encode($context);
            }
            lumoaitr_lite_log($log_message);
        }
    }
} 