<?php
/** Shared runtime for a compatible companion. No menu, queue or service registration. */
namespace LumoAITRCommunity;

defined( 'ABSPATH' ) || exit;

final class CoreV1 {
	public const API = 1;
	public const VERSION = '3.21.1';
	public static function healthy() {
		return class_exists( ContentSegments::class, false );
	}
}

final class ContentSegments {
    public function combine_chunks($chunks) {
        $translations = array();
        
        foreach ($chunks as $chunk) {
            if (isset($chunk->translated_content) && '' !== $chunk->translated_content) {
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
    
    public function split_content_intelligently($text, $max_length) {
        $chunks = array();
        $max_length = max(1, (int) $max_length);
        $remaining_text = $text;
        
        while (strlen($remaining_text) > 0) {
            if (strlen($remaining_text) <= $max_length) {
                // Last chunk
                $chunks[] = $remaining_text;
                break;
            }
            
            // Find best break point
            $break_point = $this->find_best_break_point($remaining_text, $max_length);
            
            // Keep each chunk valid UTF-8 even when a byte limit falls inside a character.
            while ($break_point > 0 && isset($remaining_text[$break_point]) && (ord($remaining_text[$break_point]) & 0xC0) === 0x80) {
                --$break_point;
            }
            if ($break_point < 1) {
                // A protected span may cover the entire search window.
                if (preg_match('/^(?:<[^>]*>|\{#\s*T\s*\d+\s*#\}|.)/us', $remaining_text, $token)) {
                    $break_point = strlen($token[0]);
                } else {
                    $break_point = $max_length;
                }
            }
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
