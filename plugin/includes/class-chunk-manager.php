<?php
/**
 * Chunk Manager Class
 * Handles chunk creation, storage, and resume functionality
 * 
 * This class ensures translation can resume from where it left off
 * even after timeouts or crashes
 */

if (!defined('ABSPATH')) {
    exit;
}

class Lumo_AITR_Lite_Chunk_Manager {
    
    private $chunks_table;
    
    public function __construct() {
        global $wpdb;
        $this->chunks_table = $wpdb->prefix . 'lumo_ai_translator_chunks';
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
     * Reset chunks stuck in 'processing' status
     * Prevents infinite loop when chunks get stuck
     */
    private function reset_stale_chunks($queue_id, $field_type) {
        global $wpdb;
        
        // Reset chunks that have been in 'processing' for more than 10 minutes
        $reset_count = $wpdb->query($wpdb->prepare(
            "UPDATE {$this->chunks_table}
            SET status = 'pending'
            WHERE queue_id = %d
            AND field_type = %s
            AND status = 'processing'
            AND updated_at < DATE_SUB(NOW(), INTERVAL 10 MINUTE)",
            $queue_id,
            $field_type
        ));
        
        if ($reset_count > 0) {
            $this->debug_log('DEBUG', 'Reset stuck chunks back to pending', array(
                'queue_id' => $queue_id,
                'field_type' => $field_type,
                'reset_count' => (int) $reset_count,
            ));
        }
        
        return $reset_count;
    }
    
    /**
     * Create chunks for a field and store them in database
     * Returns existing chunks if already created
     */
    public function create_or_get_chunks($queue_id, $job_id, $field_type, $content, $max_length) {
        global $wpdb;
        
        // Check if chunks already exist for this field
        $existing_chunks = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$this->chunks_table} 
            WHERE queue_id = %d AND field_type = %s 
            ORDER BY chunk_number ASC",
            $queue_id,
            $field_type
        ));
        
        if (!empty($existing_chunks)) {
            $this->debug_log('DEBUG', 'Found existing chunks', array(
                'queue_id' => $queue_id,
                'field_type' => $field_type,
                'count' => count($existing_chunks),
            ));
            return $existing_chunks;
        }
        
        // Split content into chunks
        $chunks = $this->split_content_intelligently($content, $max_length);
        $total_chunks = count($chunks);
        
        $this->debug_log('DEBUG', 'Creating chunks', array(
            'queue_id' => $queue_id,
            'job_id' => $job_id,
            'field_type' => $field_type,
            'total_chunks' => (int) $total_chunks,
        ));
        
        // Store chunks in database
        $chunk_records = array();
        foreach ($chunks as $index => $chunk_content) {
            $chunk_number = $index + 1;
            
            $result = $wpdb->insert(
                $this->chunks_table,
                array(
                    'queue_id' => $queue_id,
                    'job_id' => $job_id,
                    'field_type' => $field_type,
                    'chunk_number' => $chunk_number,
                    'total_chunks' => $total_chunks,
                    'chunk_content' => $chunk_content,
                    'status' => 'pending',
                    'attempts' => 0
                ),
                array('%d', '%d', '%s', '%d', '%d', '%s', '%s', '%d')
            );
            
            if ($result) {
                $chunk_records[] = (object) array(
                    'id' => $wpdb->insert_id,
                    'queue_id' => $queue_id,
                    'job_id' => $job_id,
                    'field_type' => $field_type,
                    'chunk_number' => $chunk_number,
                    'total_chunks' => $total_chunks,
                    'chunk_content' => $chunk_content,
                    'translated_content' => null,
                    'status' => 'pending',
                    'attempts' => 0,
                    'error_message' => null
                );
            }
        }
        
        return $chunk_records;
    }
    
    /**
     * Get pending chunks for processing (limited batch)
     * Also includes failed chunks that can be retried
     */
    public function get_pending_chunks($queue_id, $field_type, $limit = 5) {
        global $wpdb;
        
        // Get pending chunks first (priority)
        $chunks = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$this->chunks_table} 
            WHERE queue_id = %d AND field_type = %s AND status = 'pending'
            ORDER BY chunk_number ASC
            LIMIT %d",
            $queue_id,
            $field_type,
            $limit
        ));
        
        // If we have space, also get failed chunks that can be retried (up to 5 attempts)
        $remaining_limit = $limit - count($chunks);
        if ($remaining_limit > 0) {
            $failed_chunks = $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM {$this->chunks_table} 
                WHERE queue_id = %d 
                AND field_type = %s 
                AND status = 'failed' 
                AND attempts < 5
                ORDER BY chunk_number ASC
                LIMIT %d",
                $queue_id,
                $field_type,
                $remaining_limit
            ));
            
            if (!empty($failed_chunks)) {
                $this->debug_log('DEBUG', 'Including failed chunks for retry', array(
                    'queue_id' => $queue_id,
                    'field_type' => $field_type,
                    'count' => count($failed_chunks),
                ));
                
                // Reset failed chunks to pending for retry
                foreach ($failed_chunks as $chunk) {
                    $this->reset_chunk_for_retry($chunk->id);
                }
                
                $chunks = array_merge($chunks, $failed_chunks);
            }
        }
        
        return $chunks;
    }
    
    /**
     * Reset a failed chunk to pending for intelligent retry
     */
    private function reset_chunk_for_retry($chunk_id) {
        global $wpdb;
        
        $wpdb->update(
            $this->chunks_table,
            array('status' => 'pending'),
            array('id' => $chunk_id),
            array('%s'),
            array('%d')
        );
        
        $this->debug_log('DEBUG', 'Chunk reset for retry', array('chunk_id' => (int) $chunk_id));
    }
    
    /**
     * Mark chunk as processing
     */
    public function mark_chunk_processing($chunk_id) {
        global $wpdb;
        
        $wpdb->update(
            $this->chunks_table,
            array('status' => 'processing'),
            array('id' => $chunk_id),
            array('%s'),
            array('%d')
        );
    }
    
    /**
     * Save translated chunk
     */
    public function save_chunk_translation($chunk_id, $translated_content) {
        global $wpdb;
        
        $result = $wpdb->update(
            $this->chunks_table,
            array(
                'translated_content' => $translated_content,
                'status' => 'completed'
            ),
            array('id' => $chunk_id),
            array('%s', '%s'),
            array('%d')
        );
        
        if ($result) {
            $this->debug_log('DEBUG', 'Chunk translation saved', array('chunk_id' => (int) $chunk_id));
            return true;
        }
        
        return false;
    }
    
    /**
     * Mark chunk as failed
     */
    public function mark_chunk_failed($chunk_id, $error_message) {
        global $wpdb;
        
        // Update status and error message
        $wpdb->update(
            $this->chunks_table,
            array(
                'status' => 'failed',
                'error_message' => $error_message
            ),
            array('id' => $chunk_id),
            array('%s', '%s'),
            array('%d')
        );
        
        // Increment attempts counter
        $wpdb->query($wpdb->prepare(
            "UPDATE {$this->chunks_table} 
             SET attempts = attempts + 1 
             WHERE id = %d",
            $chunk_id
        ));
    }
    
    /**
     * Check if all chunks for a field are done processing
     * Returns true if no more chunks can be processed (all completed OR all exhausted retries)
     * NOTE: Caller must check get_chunk_stats() for permanently_failed count to decide if this is success or failure
     */
    public function are_all_chunks_completed($queue_id, $field_type) {
        global $wpdb;
        
        // Reset chunks stuck in 'processing' for more than 10 minutes
        $this->reset_stale_chunks($queue_id, $field_type);
        
        // Check for chunks that are still processable (pending or can be retried up to 5 times)
        $processable_count = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$this->chunks_table} 
            WHERE queue_id = %d 
            AND field_type = %s 
            AND (status = 'pending' OR status = 'processing' OR (status = 'failed' AND attempts < 5))",
            $queue_id,
            $field_type
        ));
        
        // If no processable chunks remain, we're done (successfully or not)
        if ($processable_count == 0) {
            $stats = $this->get_chunk_stats($queue_id, $field_type);
            
            $this->debug_log('DEBUG', 'All chunks done processing', array(
                'queue_id' => $queue_id,
                'field_type' => $field_type,
                'total' => isset($stats->total) ? (int) $stats->total : 0,
                'completed' => isset($stats->completed) ? (int) $stats->completed : 0,
                'permanently_failed' => isset($stats->permanently_failed) ? (int) $stats->permanently_failed : 0,
            ));
            
            return true;
        }
        
        return false;
    }
    
    /**
     * Get all completed chunks for combining
     */
    public function get_completed_chunks($queue_id, $field_type) {
        global $wpdb;
        
        $chunks = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$this->chunks_table} 
            WHERE queue_id = %d AND field_type = %s AND status = 'completed'
            ORDER BY chunk_number ASC",
            $queue_id,
            $field_type
        ));
        
        return $chunks;
    }
    
    /**
     * Combine all completed chunks into final translation
     */
    public function combine_chunks($chunks) {
        $translations = array();
        
        foreach ($chunks as $chunk) {
            if (!empty($chunk->translated_content)) {
                $translations[] = $chunk->translated_content;
            }
        }
        
        $combined = implode('', $translations);
        
        // Normalize any escaped newlines that might have been introduced
        $combined = $this->normalize_newlines($combined);
        
        return $combined;
    }
    
    /**
     * Normalize escaped newlines in text
     * Converts literal \n sequences to actual newlines
     */
    private function normalize_newlines($text) {
        if (empty($text) || !is_string($text)) {
            return $text;
        }
        
        // Convert double-escaped newlines (\\n) to actual newlines
        $text = str_replace('\\\\n', "\n", $text);
        
        // Convert literal \n (two characters: backslash + n) to actual newlines
        $text = preg_replace('/(?<!\\\\)\\\\n/', "\n", $text);
        
        // Handle carriage returns similarly
        $text = str_replace('\\\\r', "\r", $text);
        $text = preg_replace('/(?<!\\\\)\\\\r/', "\r", $text);
        
        // Handle tabs
        $text = str_replace('\\\\t', "\t", $text);
        $text = preg_replace('/(?<!\\\\)\\\\t/', "\t", $text);
        
        return $text;
    }
    
    /**
     * Clean up chunks after successful completion or when content changes
     * If field_type is null, deletes ALL chunks for the given queue_id
     */
    public function cleanup_chunks($queue_id, $field_type = null) {
        global $wpdb;
        
        if ($field_type === null) {
            // Delete ALL chunks for this queue item
            $deleted = $wpdb->delete(
                $this->chunks_table,
                array('queue_id' => $queue_id),
                array('%d')
            );
        } else {
            // Delete chunks for specific field
            $deleted = $wpdb->delete(
                $this->chunks_table,
                array(
                    'queue_id' => $queue_id,
                    'field_type' => $field_type
                ),
                array('%d', '%s')
            );
        }
        
        $this->debug_log('DEBUG', 'Cleaned up chunks', array(
            'queue_id' => $queue_id,
            'field_type' => $field_type,
            'deleted' => (int) $deleted,
        ));
    }
    
    /**
     * Get chunk statistics
     * Includes permanently_failed count (chunks with attempts >= 3)
     */
    public function get_chunk_stats($queue_id, $field_type) {
        global $wpdb;
        
        $stats = $wpdb->get_row($wpdb->prepare(
            "SELECT 
                COUNT(*) as total,
                SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) as completed,
                SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) as pending,
                SUM(CASE WHEN status = 'processing' THEN 1 ELSE 0 END) as processing,
                SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) as failed,
                SUM(CASE WHEN status = 'failed' AND attempts >= 5 THEN 1 ELSE 0 END) as permanently_failed
            FROM {$this->chunks_table}
            WHERE queue_id = %d AND field_type = %s",
            $queue_id,
            $field_type
        ));
        
        return $stats;
    }
    
    /**
     * Get failed chunks with their error messages (for debugging)
     */
    public function get_failed_chunks_info($queue_id, $field_type) {
        global $wpdb;
        
        return $wpdb->get_results($wpdb->prepare(
            "SELECT chunk_number, attempts, error_message, updated_at
            FROM {$this->chunks_table}
            WHERE queue_id = %d AND field_type = %s AND status = 'failed'
            ORDER BY chunk_number ASC",
            $queue_id,
            $field_type
        ));
    }
    
    /**
     * Reset failed chunks back to pending for retry (NEVER give up)
     */
    public function reset_failed_chunks($queue_id, $field_type) {
        global $wpdb;
        
        $reset_count = $wpdb->query($wpdb->prepare(
            "UPDATE {$this->chunks_table} 
             SET status = 'pending', attempts = 0, error_message = NULL
             WHERE queue_id = %d AND field_type = %s AND status = 'failed'",
            $queue_id,
            $field_type
        ));
        
        $this->debug_log('DEBUG', 'Reset failed chunks to pending', array(
            'queue_id' => $queue_id,
            'field_type' => $field_type,
            'reset_count' => (int) $reset_count,
        ));
        
        return $reset_count;
    }
    
    /**
     * Split content intelligently at natural boundaries
     * Same logic as before but extracted to manager
     */
    private function split_content_intelligently($text, $max_length) {
        $chunks = array();
        $remaining_text = $text;
        
        while (strlen($remaining_text) > 0) {
            if (strlen($remaining_text) <= $max_length) {
                // Last chunk
                $chunks[] = $remaining_text;
                break;
            }
            
            // Find best break point
            $break_point = $this->find_best_break_point($remaining_text, $max_length);
            
            // Extract chunk
            $chunk = substr($remaining_text, 0, $break_point);
            $chunks[] = $chunk;
            
            // Remove chunk from remaining text
            $remaining_text = substr($remaining_text, $break_point);
        }
        
        return $chunks;
    }
    
    /**
     * Find the best break point for splitting content
     * CRITICAL: Never split inside a placeholder like {#T0#} or a raw HTML tag <...>
     */
    private function find_best_break_point($text, $max_length) {
        // Search window
        $search_window = $max_length + 500;
        $search_text = substr($text, 0, min($search_window, strlen($text)));
        
        // 1. Identify ALL protected regions that MUST NOT be split
        $protected_regions = array();
        
        // Markers: {#T0#}
        if (preg_match_all('/\{#\s*T\s*\d+\s*#\}/', $search_text, $matches, PREG_OFFSET_CAPTURE)) {
            foreach ($matches[0] as $match) {
                $protected_regions[] = array('start' => $match[1], 'end' => $match[1] + strlen($match[0]));
            }
        }
        
        // Raw HTML Tags: <...> (to prevent splitting tags if they haven't been protected yet)
        if (preg_match_all('/<[^>]*>?/s', $search_text, $matches, PREG_OFFSET_CAPTURE)) {
            foreach ($matches[0] as $match) {
                $protected_regions[] = array('start' => $match[1], 'end' => $match[1] + strlen($match[0]));
            }
        }

        // Helper: Check if a position is inside any protected region
        $is_protected = function($pos) use ($protected_regions) {
            foreach ($protected_regions as $region) {
                if ($pos > $region['start'] && $pos < $region['end']) return $region;
            }
            return false;
        };

        // Helper: Adjust position to the start of the protected region if it falls inside
        $adjust_pos = function($pos) use ($is_protected) {
            $region = $is_protected($pos);
            return $region ? $region['start'] : $pos;
        };
        
        // 2. Try to find the best break point in order of preference
        
        // Preference A: After a closing tag (safest for HTML)
        if (preg_match_all('/<\/[^>]+>/', $search_text, $matches, PREG_OFFSET_CAPTURE)) {
            foreach (array_reverse($matches[0]) as $match) {
                $pos = $match[1] + strlen($match[0]);
                if ($pos <= $max_length + 100 && $pos >= $max_length - 400) {
                    $pos = $adjust_pos($pos);
                    if (!$is_protected($pos)) return $pos;
                }
            }
        }
        
        // Preference B: Paragraph breaks
        if (preg_match_all('/\n\s*\n/', $search_text, $matches, PREG_OFFSET_CAPTURE)) {
            foreach (array_reverse($matches[0]) as $match) {
                $pos = $match[1];
                if ($pos <= $max_length && $pos >= $max_length - 500) {
                    $pos = $adjust_pos($pos);
                    if (!$is_protected($pos)) return $pos;
                }
            }
        }
        
        // Preference C: Sentence breaks
        if (preg_match_all('/[.!?]\s+/', $search_text, $matches, PREG_OFFSET_CAPTURE)) {
            foreach (array_reverse($matches[0]) as $match) {
                $pos = $match[1] + strlen($match[0]);
                if ($pos <= $max_length && $pos >= $max_length - 500) {
                    $pos = $adjust_pos($pos);
                    if (!$is_protected($pos)) return $pos;
                }
            }
        }
        
        // Fallback: Word boundary
        $last_space = strrpos(substr($search_text, 0, $max_length), ' ');
        if ($last_space !== false && $last_space > $max_length * 0.7) {
            $pos = $adjust_pos($last_space);
            if (!$is_protected($pos)) return $pos;
        }
        
        // Emergency Fallback: Just before the current position's protected region or hard cut
        return $adjust_pos($max_length);
    }
}

