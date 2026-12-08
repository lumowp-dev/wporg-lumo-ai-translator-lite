<?php
/**
 * Job Logger Class for Lumo AI Translator
 * Provides real-time activity logging and progress tracking for translation jobs
 * 
 * @package Lumo_AITR_Lite
 * @version 1.0.0
 */

if (!defined('ABSPATH')) {
    exit;
}

class Lumo_AITR_Lite_Job_Logger {
    
    private $table_name;
    private $queue_id;
    private $job_id;
    private $start_time;
    
    // Log types
    const TYPE_INFO = 'info';
    const TYPE_SUCCESS = 'success';
    const TYPE_WARNING = 'warning';
    const TYPE_ERROR = 'error';
    const TYPE_PROGRESS = 'progress';
    const TYPE_DEBUG = 'debug';
    
    // Translation steps
    const STEP_INIT = 'initialization';
    const STEP_FETCH = 'fetching_content';
    const STEP_PREPARE = 'preparing_content';
    const STEP_PROTECT_HTML = 'protecting_html';
    const STEP_CHUNK = 'creating_chunks';
    const STEP_TRANSLATE = 'translating';
    const STEP_TRANSLATE_CHUNK = 'translating_chunk';
    const STEP_API_REQUEST = 'api_request';
    const STEP_API_RESPONSE = 'api_response';
    const STEP_RESTORE_HTML = 'restoring_html';
    const STEP_VALIDATE = 'validating';
    const STEP_SAVE = 'saving';
    const STEP_COMPLETE = 'complete';
    const STEP_FAILED = 'failed';
    
    /**
     * Constructor
     */
    public function __construct($queue_id = null, $job_id = null) {
        global $wpdb;
        $this->table_name = $wpdb->prefix . 'lumo_ai_translator_job_logs';
        $this->queue_id = $queue_id;
        $this->job_id = $job_id;
        $this->start_time = microtime(true);
    }
    
    /**
     * Set context for logging
     */
    public function set_context($queue_id, $job_id) {
        $this->queue_id = $queue_id;
        $this->job_id = $job_id;
        $this->start_time = microtime(true);
    }
    
    /**
     * Log an activity
     */
    public function log($step, $message, $details = null, $type = self::TYPE_INFO, $progress_percent = null) {
        global $wpdb;
        
        if (!$this->queue_id) {
            return false;
        }
        
        $duration_ms = round((microtime(true) - $this->start_time) * 1000);
        
        // Prepare details
        $details_json = null;
        if ($details !== null) {
            if (is_array($details) || is_object($details)) {
                $details_json = wp_json_encode($details, JSON_UNESCAPED_UNICODE);
            } else {
                $details_json = $details;
            }
        }
        
        $result = $wpdb->insert(
            $this->table_name,
            array(
                'queue_id' => $this->queue_id,
                'job_id' => $this->job_id,
                'log_type' => $type,
                'step' => $step,
                'message' => $message,
                'details' => $details_json,
                'progress_percent' => $progress_percent !== null ? $progress_percent : 0,
                'duration_ms' => $duration_ms,
                'created_at' => current_time('mysql')
            ),
            array('%d', '%d', '%s', '%s', '%s', '%s', '%d', '%d', '%s')
        );
        
        // Also update queue progress + updated_at (CRITICAL: prevents watchdog from resetting active jobs!)
        if ($progress_percent !== null && $progress_percent > 0) {
            $queue_table = $wpdb->prefix . 'lumo_ai_translator_queue';
            $wpdb->update(
                $queue_table,
                array(
                    'progress_percent' => $progress_percent,
                    'updated_at' => current_time('mysql')
                ),
                array('id' => $this->queue_id),
                array('%d', '%s'),
                array('%d')
            );
        }
        
        return $result !== false;
    }
    
    /**
     * Shortcut methods for different log types
     */
    public function info($step, $message, $details = null, $progress = null) {
        return $this->log($step, $message, $details, self::TYPE_INFO, $progress);
    }
    
    public function success($step, $message, $details = null, $progress = null) {
        return $this->log($step, $message, $details, self::TYPE_SUCCESS, $progress);
    }
    
    public function warning($step, $message, $details = null, $progress = null) {
        return $this->log($step, $message, $details, self::TYPE_WARNING, $progress);
    }
    
    public function error($step, $message, $details = null, $progress = null) {
        return $this->log($step, $message, $details, self::TYPE_ERROR, $progress);
    }
    
    public function progress($step, $message, $percent, $details = null) {
        return $this->log($step, $message, $details, self::TYPE_PROGRESS, $percent);
    }
    
    public function debug($step, $message, $details = null) {
        return $this->log($step, $message, $details, self::TYPE_DEBUG, null);
    }
    
    /**
     * Get all logs for a queue item
     */
    public static function get_logs($queue_id, $limit = 100) {
        global $wpdb;
        $table_name = $wpdb->prefix . 'lumo_ai_translator_job_logs';
        
        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM $table_name 
             WHERE queue_id = %d 
             ORDER BY created_at ASC, id ASC 
             LIMIT %d",
            $queue_id,
            $limit
        ));
    }
    
    /**
     * Get latest log for a queue item
     */
    public static function get_latest_log($queue_id) {
        global $wpdb;
        $table_name = $wpdb->prefix . 'lumo_ai_translator_job_logs';
        
        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM $table_name 
             WHERE queue_id = %d 
             ORDER BY created_at DESC, id DESC 
             LIMIT 1",
            $queue_id
        ));
    }
    
    /**
     * Get current progress for a queue item
     */
    public static function get_progress($queue_id) {
        global $wpdb;
        $table_name = $wpdb->prefix . 'lumo_ai_translator_job_logs';
        
        $latest = $wpdb->get_row($wpdb->prepare(
            "SELECT progress_percent, step, message, log_type, duration_ms 
             FROM $table_name 
             WHERE queue_id = %d AND progress_percent > 0
             ORDER BY progress_percent DESC, id DESC 
             LIMIT 1",
            $queue_id
        ));
        
        if (!$latest) {
            return array(
                'percent' => 0,
                'step' => 'waiting',
                'message' => 'Waiting to start...',
                'type' => 'info',
                'duration' => 0
            );
        }
        
        return array(
            'percent' => (int) $latest->progress_percent,
            'step' => $latest->step,
            'message' => $latest->message,
            'type' => $latest->log_type,
            'duration' => (int) $latest->duration_ms
        );
    }
    
    /**
     * Get logs count for a queue item
     */
    public static function get_logs_count($queue_id) {
        global $wpdb;
        $table_name = $wpdb->prefix . 'lumo_ai_translator_job_logs';
        
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM $table_name WHERE queue_id = %d",
            $queue_id
        ));
    }
    
    /**
     * Clear logs for a queue item
     */
    public static function clear_logs($queue_id) {
        global $wpdb;
        $table_name = $wpdb->prefix . 'lumo_ai_translator_job_logs';
        
        return $wpdb->delete($table_name, array('queue_id' => $queue_id), array('%d'));
    }
    
    /**
     * Clear old logs (keep last X days)
     */
    public static function cleanup_old_logs($days = 7) {
        global $wpdb;
        $table_name = $wpdb->prefix . 'lumo_ai_translator_job_logs';
        
        return $wpdb->query($wpdb->prepare(
            "DELETE FROM $table_name WHERE created_at < DATE_SUB(NOW(), INTERVAL %d DAY)",
            $days
        ));
    }
    
    /**
     * Get formatted logs for display (with icons)
     */
    public static function get_formatted_logs($queue_id, $limit = 50) {
        $logs = self::get_logs($queue_id, $limit);
        $formatted = array();
        
        // Professional text icons (no emoji)
        $icons = array(
            self::TYPE_INFO => '[i]',
            self::TYPE_SUCCESS => '[OK]',
            self::TYPE_WARNING => '[!]',
            self::TYPE_ERROR => '[X]',
            self::TYPE_PROGRESS => '[%]',
            self::TYPE_DEBUG => '[D]'
        );
        
        $step_labels = array(
            self::STEP_INIT => 'Initializing',
            self::STEP_FETCH => 'Fetching Content',
            self::STEP_PREPARE => 'Preparing Content',
            self::STEP_PROTECT_HTML => 'Protecting HTML',
            self::STEP_CHUNK => 'Creating Chunks',
            self::STEP_TRANSLATE => 'Translating',
            self::STEP_TRANSLATE_CHUNK => 'Translating Chunk',
            self::STEP_API_REQUEST => 'API Request',
            self::STEP_API_RESPONSE => 'API Response',
            self::STEP_RESTORE_HTML => 'Restoring HTML',
            self::STEP_VALIDATE => 'Validating',
            self::STEP_SAVE => 'Saving',
            self::STEP_COMPLETE => 'Complete',
            self::STEP_FAILED => 'Failed'
        );
        
        foreach ($logs as $log) {
            $icon = isset($icons[$log->log_type]) ? $icons[$log->log_type] : '[i]';
            $step_label = isset($step_labels[$log->step]) ? $step_labels[$log->step] : ucfirst($log->step);
            
            $formatted[] = array(
                'id' => $log->id,
                'icon' => $icon,
                'type' => $log->log_type,
                'step' => $log->step,
                'step_label' => $step_label,
                'message' => $log->message,
                'details' => $log->details ? json_decode($log->details, true) : null,
                'progress' => (int) $log->progress_percent,
                'duration' => (int) $log->duration_ms,
                'duration_formatted' => self::format_duration($log->duration_ms),
                'time' => $log->created_at,
                'time_ago' => human_time_diff(strtotime($log->created_at), current_time('timestamp'))
            );
        }
        
        return $formatted;
    }
    
    /**
     * Format duration in human readable format
     */
    public static function format_duration($ms) {
        if ($ms < 1000) {
            return $ms . 'ms';
        } elseif ($ms < 60000) {
            return round($ms / 1000, 1) . 's';
        } else {
            $minutes = floor($ms / 60000);
            $seconds = round(($ms % 60000) / 1000);
            return $minutes . 'm ' . $seconds . 's';
        }
    }
    
    /**
     * Ensure table exists (auto-create)
     */
    public static function ensure_table_exists() {
        global $wpdb;
        
        $table_name = $wpdb->prefix . 'lumo_ai_translator_job_logs';
        $table_exists = $wpdb->get_var("SHOW TABLES LIKE '$table_name'");
        
        if ($table_exists != $table_name) {
            $charset_collate = $wpdb->get_charset_collate();
            
            $sql = "CREATE TABLE IF NOT EXISTS $table_name (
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
            
            require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
            dbDelta($sql);
            
            return true;
        }
        
        return false;
    }
}
