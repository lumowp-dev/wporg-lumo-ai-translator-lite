<?php
/**
 * Logger Class
 * Handles logging for debugging and monitoring
 */

if (!defined('ABSPATH')) {
    exit;
}

class Lumo_AITR_Lite_Logger {
    
    private $log_enabled;
    
    public function __construct() {
        $this->log_enabled = $this->is_logging_enabled();
    }
    
    /**
     * Check if logging is enabled
     */
    private function is_logging_enabled() {
        // Disabled by default for production/sales builds.
        // Enable with: define('LUMO_AITR_LITE_DEBUG', true);
        return defined('LUMO_AITR_LITE_DEBUG') && (bool) constant('LUMO_AITR_LITE_DEBUG')
            && defined('WP_DEBUG') && WP_DEBUG;
    }
    
    /**
     * Static helper for lightweight debug logging.
     */
    public static function enabled() {
        return defined('LUMO_AITR_LITE_DEBUG') && (bool) constant('LUMO_AITR_LITE_DEBUG')
            && defined('WP_DEBUG') && WP_DEBUG;
    }

    /**
     * Static log helper (no file writes; error_log only when enabled()).
     */
    public static function debug_log($level, $message, $context = array()) {
        if (!self::enabled()) {
            return;
        }

        $timestamp = current_time('mysql');
        $log_entry = sprintf('[%s] %s: %s', $timestamp, $level, $message);

        if (!empty($context)) {
            $log_entry .= ' | Context: ' . wp_json_encode($context);
        }

        error_log('[Lumo AI Translator] ' . $log_entry); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
    }

    /**
     * Log info message
     */
    public function info($message, $context = array()) {
        $this->log('INFO', $message, $context);
    }
    
    /**
     * Log error message
     */
    public function error($message, $context = array()) {
        $this->log('ERROR', $message, $context);
    }
    
    /**
     * Log warning message
     */
    public function warning($message, $context = array()) {
        $this->log('WARNING', $message, $context);
    }
    
    /**
     * Log debug message
     */
    public function debug($message, $context = array()) {
        $this->log('DEBUG', $message, $context);
    }
    
    /**
     * Main logging method
     */
    private function log($level, $message, $context = array()) {
        
        if (!$this->log_enabled) {
            return;
        }
        
        self::debug_log($level, $message, $context);
    }
    
    /**
     * Get recent log entries
     */
    public function get_recent_logs($lines = 100) {
        // File logging removed in sales build; kept for backwards compatibility.
        return array();
    }
    
    /**
     * Clear log file
     */
    public function clear_logs() {
        // File logging removed in sales build; kept for backwards compatibility.
        return false;
    }
    
    /**
     * Get log file size
     */
    public function get_log_size() {
        return 0;
    }
    
    /**
     * Get log file path
     */
    public function get_log_file_path() {
        return '';
    }
} 