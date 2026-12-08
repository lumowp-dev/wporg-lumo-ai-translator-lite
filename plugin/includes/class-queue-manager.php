<?php
/**
 * Queue Manager Class
 * Handles background processing of translation jobs
 */

if (!defined('ABSPATH')) {
    exit;
}

// Ensure job logger is available for error logging
if (!class_exists('Lumo_AITR_Lite_Job_Logger')) {
    require_once LUMO_AITR_LITE_PATH . 'includes/class-job-logger.php';
}

class Lumo_AITR_Lite_Queue_Manager {
    
    private $queue_table;
    private $batch_size;
    private $max_execution_time;
    private $processing_timeout;

    // Heartbeat TTL (seconds). Must be longer than slow API calls.
    private $heartbeat_ttl = 900;
    // Hard watchdog: max minutes a job may stay in processing before forced reset
    private $hard_processing_timeout = 30;
    
    public function __construct($queue_table) {
        $this->queue_table = $queue_table;
        $this->load_settings();
        
        // Set execution time limits - REMOVED hardcoded timeout!
        // Let each individual job complete fully, regardless of time
        $this->max_execution_time = ini_get('max_execution_time') ?: 30;
        $this->processing_timeout = 3600; // 1 hour - enough for large content translations
    }
    
    private function load_settings() {
        global $wpdb;
        $settings_table = $wpdb->prefix . 'lumo_ai_translator_settings';
        
        $settings = $wpdb->get_results("SELECT setting_key, setting_value FROM $settings_table", OBJECT_K);
        
        // Increased batch size for better performance with many jobs
        $this->batch_size = isset($settings['queue_batch_size']) ? intval($settings['queue_batch_size']->setting_value) : 10;
    }
    
    /**
     * Debug logging (disabled by default).
     */
    private function debug_log($level, $message, $context = array()) {
        if (!class_exists('Lumo_AITR_Lite_Logger')) {
            return;
        }
        Lumo_AITR_Lite_Logger::debug_log($level, $message, $context);
    }

    /**
     * Reset stale processing jobs
     * Resets jobs that have been in processing for more than 7 minutes back to pending
     * BUT only if there's no active heartbeat (process is truly dead)
     * IMPORTANT: API calls can take 60-120 seconds each, so be conservative!
     */
    private function reset_stale_processing_jobs() {
        global $wpdb;
        
        $queue_table = $wpdb->prefix . $this->queue_table;
        
        // The modern processor updates queue.updated_at continuously.
        // Trust DB activity first so missing legacy transients cannot force resets.
        $active_processing = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM $queue_table
             WHERE status = 'processing'
             AND updated_at >= DATE_SUB(NOW(), INTERVAL 3 MINUTE)"
        );

        if ($active_processing > 0) {
            return 0; // Process is alive, don't interfere
        }
        
        // Legacy fallback for older code paths that still set a transient heartbeat
        $heartbeat = get_transient('lumo_ai_translation_heartbeat');
        $heartbeat_age = $heartbeat ? (time() - $heartbeat) : 999;
        if ($heartbeat_age < 180) {
            return 0;
        }
        
        // Jobs that have been in processing for more than 7 minutes
        // AND no active heartbeat = process is dead
        $stale_timeout = 7; // minutes
        
        $reset_count = $wpdb->query($wpdb->prepare(
            "UPDATE $queue_table 
             SET status = 'pending',
                 error_message = 'Auto-recovery: stale processing reset'
             WHERE status = 'processing' 
             AND updated_at < DATE_SUB(NOW(), INTERVAL %d MINUTE)",
            $stale_timeout
        ));
        
        if ($reset_count > 0) {
            $this->log_info("AUTO-RECOVERY: Reset $reset_count stale jobs (heartbeat: " . $heartbeat_age . "s)");
        }
        
        return $reset_count;
    }

    /**
     * Recover pending jobs that got stuck behind the retry cap.
     * Only recovers WPML-failed jobs with cached translations (safe to retry, no tokens burned).
     * Other retry-exhausted jobs are left as-is (processor skips them via attempts < max_attempts).
     */
    private function recover_retry_blocked_pending_jobs() {
        global $wpdb;

        $queue_table = $wpdb->prefix . $this->queue_table;

        // Only auto-recover WPML-failed jobs that have a saved translation,
        // because retrying them won't burn AI tokens.
        // Reduce attempts by 3 instead of resetting to 0 to prevent infinite loops.
        // Only if stuck for at least 10 minutes.
        $recovered = $wpdb->query(
            "UPDATE $queue_table
             SET attempts = GREATEST(0, attempts - 3),
                 updated_at = NOW()
             WHERE status = 'pending'
             AND attempts >= max_attempts
             AND error_message LIKE '%WPML%'
             AND translated_content IS NOT NULL
             AND translated_content != ''
             AND updated_at < DATE_SUB(NOW(), INTERVAL 10 MINUTE)"
        );

        if ($recovered > 0) {
            $this->log_info("AUTO-RECOVER: Reset attempts for $recovered WPML-failed jobs with cached translations");
        }

        return (int) $recovered;
    }

    /**
     * Force-reset long-running processing jobs regardless of heartbeat
     * Safety net to avoid jobs stuck at 90-99% indefinitely
     */
    public function force_reset_long_processing_jobs() {
        global $wpdb;

        $queue_table = $wpdb->prefix . $this->queue_table;
        $chunks_table = $wpdb->prefix . 'lumo_ai_translator_chunks';

        // Find processing jobs older than hard timeout
        $stuck_jobs = $wpdb->get_col($wpdb->prepare(
            "SELECT id FROM $queue_table
             WHERE status = 'processing'
             AND updated_at < DATE_SUB(NOW(), INTERVAL %d MINUTE)",
            $this->hard_processing_timeout
        ));

        if (empty($stuck_jobs)) {
            return 0;
        }

        $ids_in = implode(',', array_map('intval', $stuck_jobs));

        // Reset queue records
        $reset_count = $wpdb->query("
            UPDATE $queue_table
            SET status = 'pending',
                error_message = 'Auto-recovery: processing exceeded time limit',
                attempts = GREATEST(attempts - 1, 0),
                progress_percent = 0,
                updated_at = NOW()
            WHERE id IN ($ids_in)
        ");

        // Reset any processing chunks for these jobs to pending (best-effort)
        $wpdb->query("
            UPDATE $chunks_table
            SET status = 'pending',
                attempts = GREATEST(attempts - 1, 0)
            WHERE job_id IN (
                SELECT job_id FROM $queue_table WHERE id IN ($ids_in)
            )
            AND status = 'processing'
        ");

        $this->log_info('Hard reset for long-running jobs: ' . (int) $reset_count);

        return $reset_count;
    }
    
    /**
     * Process translation queue - ENTERPRISE EDITION
     * Supports intelligent resume, automatic retry, and zero data loss
     */
    public function process_queue() {
        // Try to extend time limit, but don't rely on it
        @set_time_limit(300);
        @ini_set('max_execution_time', '300');
        
        // Determine safe execution time
        // INCREASED: Allow longer processing time for large content
        $max_exec = intval(ini_get('max_execution_time'));
        
        // If max_execution_time is 0 (unlimited), use 180 seconds
        // Otherwise use 90% of max_execution_time
        if ($max_exec == 0) {
            $safe_time_limit = 180; // 3 minutes if unlimited
        } else {
            $safe_time_limit = max(60, $max_exec * 0.9); // At least 60 seconds
        }
        
        // If running via CLI or CRON, allow even longer
        if (php_sapi_name() === 'cli' || defined('DOING_CRON')) {
            $safe_time_limit = 180; // 3 minutes for background processes
        }
        
        $start_time = time();
        $processed = 0;
        $has_partial_progress = false; // Track if we need immediate resume
        
        $this->log_info('Queue processing started - Time limit: ' . $safe_time_limit . 's');

        // When many pending (>100), use smaller batch to avoid overload; but not too small (was 3 = too slow for 300+ jobs)
        global $wpdb;
        $pending_count = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}{$this->queue_table} WHERE status = 'pending'");
        $effective_batch = $pending_count > 100 ? min(5, max(3, $this->batch_size)) : $this->batch_size;
        if ($effective_batch != $this->batch_size) {
            $this->log_info("Large queue ($pending_count pending) - using batch size $effective_batch");
        }

        // Reset stale processing jobs (stuck jobs)
        $this->reset_stale_processing_jobs();
        $this->recover_retry_blocked_pending_jobs();

        // Get pending items from queue (use effective batch for limit)
        $queue_items = $this->get_pending_queue_items($effective_batch);
        
        if (empty($queue_items)) {
            $this->log_info('No pending items in queue');
            return 'empty';
        }
        
        $this->log_info('Found ' . count($queue_items) . ' pending items in queue');
        
        // Use the SAME AI processor that works in single job processing
        $ai_processor = new Lumo_AITR_Lite_Processor();
        
        foreach ($queue_items as $item) {
            // SMART TIMEOUT CHECK
            $elapsed = time() - $start_time;
            if ($elapsed >= $safe_time_limit) {
                $this->log_info("Time limit approaching ($elapsed >= $safe_time_limit). Stopping to allow chaining.");
                $has_partial_progress = true;
                break;
            }
            
            $this->log_info('Processing job ID: ' . $item->job_id . ' (Queue Item ID: ' . $item->id . ')');
            
            // Update status to processing with timestamp (this IS the heartbeat - NASA-grade)
            $this->update_queue_item_status($item->id, 'processing');
            
            // Increment attempts first and keep local copy in sync for max_attempts logic
            $this->increment_attempts($item->id);
            $item->attempts++;
            
            try {
                $result = $ai_processor->process_job($item->job_id, $item->id);
                
                if ($result['success']) {
                    $this->log_info('Successfully processed job ID: ' . $item->job_id);
                    $processed++;
                    
                    // Update our queue status to completed
                    $this->update_queue_item_status($item->id, 'completed', null);
                    
                } else {
                    // Check if this is partial progress (Resume System)
                    if (isset($result['partial']) && $result['partial'] === true) {
                        // This is partial progress, not a real failure
                        $has_partial_progress = true; // Flag for immediate resume
                        
                        $progress_info = isset($result['progress']) ? $result['progress'] : array();
                        $completed = isset($progress_info['completed']) ? $progress_info['completed'] : 0;
                        $total = isset($progress_info['total']) ? $progress_info['total'] : 1;
                        $percentage = isset($progress_info['percentage']) ? $progress_info['percentage'] : 0;
                        
                        $this->log_info(sprintf(
                            'PARTIAL PROGRESS for job ID %d: %d%% (%d/%d chunks) - will resume',
                            $item->job_id,
                            $percentage,
                            $completed,
                            $total
                        ));
                        
                        // Keep status as pending so it will be retried
                        // Decrement attempts because this is not a real failure
                        $this->decrement_attempts($item->id);
                        $item->attempts--; // Keep local copy in sync
                        $this->update_queue_item_status($item->id, 'pending');
                        
                        $this->log_info('Job ID ' . $item->job_id . ' reset to pending (attempts: ' . max(0, $item->attempts) . ')');
                        
                        // FIX: Do NOT break - continue to next job. Breaking meant only 1 job/run with 315 pending.
                        // Time limit will stop us; we make progress on multiple jobs per run.
                        
                    } else {
                        // Real failure - log detailed error
                        $error_msg = isset($result['message']) && !empty($result['message']) 
                            ? $result['message'] 
                            : 'Unknown error from AI processor';
                        
                        $this->log_error('REAL FAILURE for job ID: ' . $item->job_id . ' - ' . $error_msg);
                        
                        // Log to job logger for UI visibility
                        if (class_exists('Lumo_AITR_Lite_Job_Logger')) {
                            $logger = new Lumo_AITR_Lite_Job_Logger($item->id, $item->job_id);
                            $logger->error(
                                Lumo_AITR_Lite_Job_Logger::STEP_FAILED, 
                                'Job failed: ' . $error_msg,
                                array('job_id' => $item->job_id, 'attempts' => $item->attempts)
                            );
                        }
                        
                        // WPML-only failures (translation succeeded, only save failed):
                        // don't count toward max_attempts since no tokens were wasted.
                        if (isset($result['wpml_retry']) && $result['wpml_retry'] === true) {
                            $this->decrement_attempts($item->id);
                            $item->attempts = max(0, $item->attempts - 1);
                            $this->log_info('WPML-only failure for job ' . $item->job_id . ' - attempt NOT counted (translation cached)');
                        }
                        
                        // Handle retry logic
                        $this->handle_failed_item($item, $error_msg);
                    }
                }
            } catch (Exception $e) {
                $msg = 'Exception processing job ID: ' . $item->job_id . ' - ' . $e->getMessage();
                $this->log_error($msg);
                $this->log_error('Stack trace: ' . $e->getTraceAsString());
                if (class_exists('Lumo_AITR_Lite_Job_Logger')) {
                    $logger = new Lumo_AITR_Lite_Job_Logger($item->id, $item->job_id);
                    $logger->error(Lumo_AITR_Lite_Job_Logger::STEP_FAILED, $msg, array('trace' => $e->getTraceAsString()));
                }
                $this->handle_failed_item($item, 'Exception caught: ' . $e->getMessage());
            } catch (Error $e) {
                // Catch PHP 7+ Errors (like memory limit, fatal errors)
                $msg = 'Fatal error processing job ID: ' . $item->job_id . ' - ' . $e->getMessage();
                $this->log_error($msg);
                if (class_exists('Lumo_AITR_Lite_Job_Logger')) {
                    $logger = new Lumo_AITR_Lite_Job_Logger($item->id, $item->job_id);
                    $logger->error(Lumo_AITR_Lite_Job_Logger::STEP_FAILED, $msg, array('trace' => $e->getTraceAsString()));
                }
                $this->handle_failed_item($item, 'Fatal Error: ' . $e->getMessage());
            }
            
            // Check if we've processed enough items
            if ($processed >= $effective_batch) {
                $this->log_info('Batch size limit reached');
                break;
            }
        }
        
        $this->log_info('Queue processing completed. Processed: ' . $processed . ' items');
        
        if ($has_partial_progress) {
            $this->log_info('Returning "partial" for immediate resume');
            return 'partial';
        }
        
        if ($processed > 0) {
            return 'completed';
        }
        
        // Even if nothing succeeded in this batch, check if there are still
        // processable pending items. Without this, the processing chain dies
        // and hundreds of pending jobs never get attempted.
        $remaining = $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->prefix}{$this->queue_table}
             WHERE status = 'pending' AND attempts < max_attempts"
        );
        
        if ($remaining > 0) {
            $this->log_info("Batch had no successes but $remaining pending items remain - requesting continuation");
            return 'has_more';
        }
        
        return 'empty';
    }
    
    /**
     * Get pending queue items ordered by priority
     */
    private function get_pending_queue_items($limit = null) {
        global $wpdb;

        $queue_table = $wpdb->prefix . $this->queue_table;
        $fetch_limit = $limit !== null ? $limit * 2 : $this->batch_size * 2;

        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM $queue_table
             WHERE status = 'pending'
             AND attempts < max_attempts
             ORDER BY COALESCE(progress_percent, 0) DESC, priority ASC, created_at ASC
             LIMIT %d",
            $fetch_limit
        ));
    }
    
    /**
     * Process individual queue item - DEPRECATED - No longer used
     * Now using AI_Processor->process_job() directly for consistency
     */
    /*
    private function process_queue_item($item, $ai_processor) {
        try {
            // Increment attempts
            $this->increment_attempts($item->id);
            
            // Get source content
            $source_content = json_decode($item->source_content, true);
            
            if (!$source_content) {
                return array(
                    'success' => false,
                    'message' => 'Invalid source content format'
                );
            }
            
            // Process translation
            $translated_content = array();
            
            foreach ($source_content as $content_item) {
                $translation_result = $ai_processor->translate_text(
                    $content_item['content'],
                    $item->source_language,
                    $item->target_language
                );
                
                if ($translation_result['success']) {
                    $translated_content[] = array(
                        'type' => $content_item['type'],
                        'original' => $content_item['content'],
                        'translated' => $translation_result['translation']
                    );
                } else {
                    return array(
                        'success' => false,
                        'message' => 'Translation API error: ' . $translation_result['message']
                    );
                }
            }
            
            // Save translation
            $this->save_translation($item, $translated_content);
            
            // Complete WPML job
            $this->complete_wpml_job($item->job_id, $translated_content);
            
            // Update queue status
            $this->update_queue_item_status($item->id, 'completed');
            
            return array(
                'success' => true,
                'data' => $translated_content
            );
            
        } catch (Exception $e) {
            return array(
                'success' => false,
                'message' => 'Processing exception: ' . $e->getMessage()
            );
        }
    }
    */
    
    /**
     * Save translation to queue - DEPRECATED - No longer used
     * Now handled by AI_Processor directly
     */
    /*
    private function save_translation($item, $translation) {
        global $wpdb;
        
        $queue_table = $wpdb->prefix . $this->queue_table;
        
        $wpdb->update(
            $queue_table,
            array(
                'translated_content' => json_encode($translation),
                'updated_at' => current_time('mysql')
            ),
            array('id' => $item->id),
            array('%s', '%s'),
            array('%d')
        );
    }
    */

    /**
     * Complete WPML job - DEPRECATED - No longer used 
     * Now handled by AI_Processor directly
     */
    /*
    private function complete_wpml_job($job_id, $translation) {
        global $wpdb;
        
        // Update translate table with translations
        foreach ($translation as $item) {
            $wpdb->update(
                $wpdb->prefix . 'icl_translate',
                array(
                    'field_data_translated' => $item['translated'],
                    'field_finished' => 1
                ),
                array(
                    'job_id' => $job_id,
                    'field_data' => $item['original']
                ),
                array('%s', '%d'),
                array('%d', '%s')
            );
        }
        
        // Update job status
        $wpdb->update(
            $wpdb->prefix . 'icl_translate_job',
            array('translated' => 1),
            array('job_id' => $job_id),
            array('%d'),
            array('%d')
        );
        
        // Trigger WPML completion hooks
        do_action('wpml_tm_job_completed', $job_id);
        
        $this->log_info('WPML job completed: ' . $job_id);
    }
    */
    
    /**
     * Update queue item status
     */
    private function update_queue_item_status($item_id, $status, $error_message = null) {
        global $wpdb;
        
        $queue_table = $wpdb->prefix . $this->queue_table;
        
        $update_data = array(
            'status' => $status,
            'error_message' => $error_message, // Always update - clears on success
            'updated_at' => current_time('mysql')
        );
        
        $wpdb->update(
            $queue_table,
            $update_data,
            array('id' => $item_id),
            array('%s', '%s', '%s'),
            array('%d')
        );
    }
    
    /**
     * Increment attempts counter
     */
    private function increment_attempts($item_id) {
        global $wpdb;
        
        $queue_table = $wpdb->prefix . $this->queue_table;
        
        $wpdb->query($wpdb->prepare(
            "UPDATE $queue_table SET attempts = attempts + 1 WHERE id = %d",
            $item_id
        ));
    }
    
    /**
     * Decrement attempts counter (used for partial progress resume)
     */
    private function decrement_attempts($item_id) {
        global $wpdb;
        
        $queue_table = $wpdb->prefix . $this->queue_table;
        
        $wpdb->query($wpdb->prepare(
            "UPDATE $queue_table SET attempts = GREATEST(0, attempts - 1) WHERE id = %d",
            $item_id
        ));
    }
    
    /**
     * Handle failed queue item
     */
    private function handle_failed_item($item, $error_message) {
        if (empty($error_message)) {
            $error_message = 'Unknown error (no message returned)';
        }
        // $item->attempts is kept in sync with DB increment before processing
        $current_attempts = isset($item->attempts) ? (int) $item->attempts : 0;

        // Log into job logs for visibility in UI
        if (class_exists('Lumo_AITR_Lite_Job_Logger')) {
            $logger = new Lumo_AITR_Lite_Job_Logger($item->id, $item->job_id);
            $logger->error(
                Lumo_AITR_Lite_Job_Logger::STEP_FAILED,
                $error_message,
                array(
                    'attempts' => $current_attempts,
                    'max_attempts' => $item->max_attempts,
                    'queue_id' => $item->id,
                    'job_id' => $item->job_id,
                ),
                $current_attempts > 0 ? max(5, min(95, $current_attempts * 10)) : 0
            );
        }
        
        $max_attempts = isset($item->max_attempts) ? max(1, (int) $item->max_attempts) : 5;

        if ($current_attempts >= $max_attempts) {
            $this->update_queue_item_status($item->id, 'failed', $error_message);
            $this->log_info('Job marked failed after max attempts: ' . $item->job_id . ' (attempt ' . $current_attempts . ') - ' . $error_message);
            return;
        }

        $this->update_queue_item_status($item->id, 'pending', $error_message);
        $this->log_info('Job queued for retry: ' . $item->job_id . ' (attempt ' . $current_attempts . '/' . $max_attempts . ') - ' . $error_message);
        
        // Add delay for repeated failures to prevent API hammering
        // After 5+ attempts, add increasing delay
        if ($current_attempts >= 5) {
            $delay_seconds = min(60, ($current_attempts - 4) * 10); // 10s, 20s, 30s... max 60s
            sleep($delay_seconds);
            $this->log_info('Added ' . $delay_seconds . 's delay before next retry');
        }
    }
    
    /**
     * Add item to queue
     * 🔧 FIX: Check for existing job_id to prevent duplicates
     */
    public function add_to_queue($job_id, $translator_id, $source_content, $source_lang, $target_lang, $priority = 5) {
        global $wpdb;
        
        $queue_table = $wpdb->prefix . $this->queue_table;
        
        // Check for existing queue entry for this job
        $existing_row = $wpdb->get_row($wpdb->prepare(
            "SELECT id, status FROM $queue_table WHERE job_id = %d ORDER BY id DESC LIMIT 1",
            $job_id
        ));
        
        if ($existing_row) {
            if ($existing_row->status === 'processing') {
                $this->log_info('Job already processing, skipping: ' . $job_id);
                return $existing_row->id;
            }
            // Reset completed/failed job so it re-translates with fresh content
            $wpdb->update($queue_table, array(
                'status' => 'pending',
                'attempts' => 0,
                'progress_percent' => 0,
                'error_message' => null,
                'source_content' => json_encode($source_content),
                'translated_content' => null,
                'updated_at' => current_time('mysql'),
            ), array('id' => $existing_row->id));
            // Clear cached progress/chunks
            $wpdb->delete($wpdb->prefix . 'lumo_ai_translator_job_logs', array('queue_id' => $existing_row->id));
            $wpdb->delete($wpdb->prefix . 'lumo_ai_translator_chunks', array('queue_id' => $existing_row->id));
            // Reset WPML icl_translate so fields are re-translated
            $wpdb->update(
                $wpdb->prefix . 'icl_translate',
                array('field_data_translated' => null, 'field_finished' => 0),
                array('job_id' => $job_id)
            );
            $this->log_info('Job reset for re-translation: ' . $job_id . ' (queue_id: ' . $existing_row->id . ')');
            return $existing_row->id;
        }
        
        $result = $wpdb->insert(
            $queue_table,
            array(
                'job_id' => $job_id,
                'translator_id' => $translator_id,
                'source_content' => json_encode($source_content),
                'source_language' => $source_lang,
                'target_language' => $target_lang,
                'status' => 'pending',
                'priority' => $priority,
                'attempts' => 0,
                'max_attempts' => 10,
                'created_at' => current_time('mysql')
            ),
            array('%d', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%d', '%s')
        );
        
        if ($result) {
            $this->log_info('Job added to queue: ' . $job_id);
            $insert_id = $wpdb->insert_id;

            // When many pending (>100), use shorter throttle so chain doesn't break
            $pending_count = (int) $wpdb->get_var("SELECT COUNT(*) FROM $queue_table WHERE status = 'pending'");
            $throttle_seconds = $pending_count > 100 ? 2 : 5;
            $trigger_key = 'lumo_queue_trigger_throttle';

            if (!get_transient($trigger_key)) {
                wp_schedule_single_event(time(), 'lumo_process_translation_queue');

                $cron_key = get_option('lumo_cron_secret_key', '');
                if (empty($cron_key)) {
                    $cron_key = wp_generate_password(32, false);
                    update_option('lumo_cron_secret_key', $cron_key, false);
                }
                if (function_exists('rest_url')) {
                    $rest_url = rest_url('lumo-ai-translator-lite/v1/process') . '?key=' . urlencode($cron_key);
                    wp_remote_get($rest_url, array(
                        'timeout' => 3,
                        'blocking' => true,
                        'sslverify' => false,
                        'headers' => array('Connection' => 'close')
                    ));
                }
                wp_remote_get(site_url('wp-cron.php?doing_wp_cron=' . time()), array(
                    'timeout' => 3,
                    'blocking' => true,
                    'sslverify' => false,
                    'headers' => array('Connection' => 'close')
                ));

                set_transient($trigger_key, 1, $throttle_seconds);
                $this->log_info('Processing triggered for job: ' . $job_id);
            } else {
                // CRITICAL: When throttled, still schedule backup - prevents chain break with 700 jobs
                wp_schedule_single_event(time() + 2, 'lumo_process_translation_queue');
            }

            return $insert_id;
        } else {
            $this->log_error('Failed to add job to queue: ' . $job_id . ' - Error: ' . $wpdb->last_error);
            return false;
        }
    }
    
    /**
     * Get all queue items with optional filtering and pagination
     */
    public function get_queue_items($status = null, $limit = 50, $offset = 0) {
        global $wpdb;
        
        $queue_table = $wpdb->prefix . $this->queue_table;
        
        if ($status) {
            return $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM $queue_table WHERE status = %s ORDER BY created_at DESC LIMIT %d OFFSET %d",
                $status,
                $limit,
                $offset
            ));
        } else {
            // Order: processing first (so user always sees current job at top), then pending, failed, completed
            // Within each status: by updated_at DESC so active processing job is on top
            return $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM $queue_table 
                 ORDER BY FIELD(status, 'processing', 'pending', 'failed', 'completed') ASC, 
                          updated_at DESC, 
                          id DESC 
                 LIMIT %d OFFSET %d",
                $limit,
                $offset
            ));
        }
    }
    
    /**
     * Get queue statistics
     */
    public function get_queue_stats() {
        global $wpdb;
        
        $queue_table = $wpdb->prefix . $this->queue_table;
        
        // Get counts for each status
        $stats = $wpdb->get_results(
            "SELECT status, COUNT(*) as count FROM $queue_table GROUP BY status",
            OBJECT_K
        );
        
        // Initialize with default values
        $result = array(
            'total' => 0,
            'pending' => 0,
            'processing' => 0,
            'completed' => 0,
            'failed' => 0
        );
        
        // Fill in actual values
        foreach ($stats as $status => $data) {
            if (isset($result[$status])) {
                $result[$status] = intval($data->count);
            }
            $result['total'] += intval($data->count);
        }
        
        return $result;
    }
    
    /**
     * Clean completed queue items (older than specified days)
     */
    public function clean_completed_items($days = 7) {
        global $wpdb;
        
        $queue_table = $wpdb->prefix . $this->queue_table;
        
        $deleted = $wpdb->query($wpdb->prepare(
            "DELETE FROM $queue_table 
             WHERE status = 'completed' 
             AND updated_at < DATE_SUB(NOW(), INTERVAL %d DAY)",
            $days
        ));
        
        if ($deleted) {
            $this->log_info('Cleaned ' . $deleted . ' completed queue items (older than ' . $days . ' days)');
        }
        
        return $deleted;
    }
    
    /**
     * Clean ALL completed queue items (immediate cleanup)
     */
    public function clean_all_completed_items() {
        global $wpdb;
        
        $queue_table = $wpdb->prefix . $this->queue_table;
        
        $deleted = $wpdb->query("DELETE FROM $queue_table WHERE status = 'completed'");
        
        if ($deleted) {
            $this->log_info('Cleaned ' . $deleted . ' completed queue items (all)');
        }
        
        return $deleted;
    }
    
    /**
     * Delete a single queue item by job ID
     */
    public function delete_queue_item($job_id) {
        global $wpdb;
        
        $queue_table = $wpdb->prefix . $this->queue_table;
        
        $deleted = $wpdb->delete(
            $queue_table,
            array('job_id' => $job_id),
            array('%d')
        );
        
        if ($deleted) {
            $this->log_info('Deleted queue item with job ID: ' . $job_id);
            return true;
        }
        
        return false;
    }
    
    /**
     * Get failed queue items
     */
    public function get_failed_items() {
        global $wpdb;
        
        $queue_table = $wpdb->prefix . $this->queue_table;
        
        return $wpdb->get_results("
            SELECT * FROM $queue_table 
            WHERE status = 'failed' 
            ORDER BY updated_at DESC
        ");
    }
    
    /**
     * Retry failed items
     */
    public function retry_failed_items() {
        global $wpdb;
        
        $queue_table = $wpdb->prefix . $this->queue_table;
        $chunks_table = $wpdb->prefix . 'lumo_ai_translator_chunks';
        
        // Get IDs of failed items first
        $failed_ids = $wpdb->get_col("SELECT id FROM $queue_table WHERE status = 'failed'");
        
        if (!empty($failed_ids)) {
            // CRITICAL: Clear ALL chunks for failed items to prevent stale/corrupt data
            $ids_placeholder = implode(',', array_map('intval', $failed_ids));
            $deleted_chunks = $wpdb->query("DELETE FROM $chunks_table WHERE queue_id IN ($ids_placeholder)");
            $this->log_info('Cleared ' . $deleted_chunks . ' chunks for failed items');
        }
        
        $updated = $wpdb->query("
            UPDATE $queue_table 
            SET status = 'pending', attempts = 0, error_message = NULL, progress_percent = 0
            WHERE status = 'failed'
        ");
        
        if ($updated) {
            $this->log_info('Retrying ' . $updated . ' failed queue items (chunks cleared)');
        }
        
        return $updated;
    }
    
    /**
     * Update job priority
     */
    public function update_job_priority($job_id, $priority) {
        global $wpdb;
        
        $queue_table = $wpdb->prefix . $this->queue_table;
        
        $updated = $wpdb->update(
            $queue_table,
            array('priority' => $priority),
            array('job_id' => $job_id),
            array('%d'),
            array('%d')
        );
        
        if ($updated) {
            $this->log_info('Updated job priority: ' . $job_id . ' to ' . $priority);
        }
        
        return $updated;
    }
    
    /**
     * Get all queue items with details
     */
    public function get_all_queue_items() {
        global $wpdb;
        
        $queue_table = $wpdb->prefix . $this->queue_table;
        
        return $wpdb->get_results("
            SELECT 
                id,
                job_id,
                status,
                priority,
                source_language,
                target_language,
                attempts,
                max_attempts,
                error_message,
                created_at,
                updated_at
            FROM $queue_table 
            ORDER BY priority ASC, created_at ASC
        ");
    }
    
    /**
     * 🔧 Reset all jobs stuck in processing status
     * For manual use from Admin Panel
     */
    public function reset_all_stale_jobs() {
        global $wpdb;
        
        $queue_table = $wpdb->prefix . $this->queue_table;
        
        // Reset all processing jobs back to pending
        $reset_count = $wpdb->query(
            "UPDATE $queue_table 
             SET status = 'pending',
                 attempts = 0,
                 error_message = 'Manual reset by administrator - Will be processed in next queue run'
             WHERE status = 'processing'"
        );
        
        $this->log_info("Manual reset: Reset $reset_count processing jobs to pending");
        
        return $reset_count;
    }
    
    /**
     * Get count of stale jobs
     */
    public function get_stale_jobs_count() {
        global $wpdb;
        
        $queue_table = $wpdb->prefix . $this->queue_table;
        $stale_timeout = 10; // minutes
        
        return $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM $queue_table 
             WHERE status = 'processing' 
             AND updated_at < DATE_SUB(NOW(), INTERVAL %d MINUTE)",
            $stale_timeout
        ));
    }
    
    /**
     * Log error message
     */
    private function log_error($message) {
        $this->debug_log('ERROR', $message);
    }
    
    /**
     * Log info message
     */
    private function log_info($message) {
        $this->debug_log('INFO', $message);
    }
} 