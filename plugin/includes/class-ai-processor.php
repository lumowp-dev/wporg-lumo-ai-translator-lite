<?php
/**
 * AI Processor Class
 * Handles AI translation processing and API communication
 */

if (!defined('ABSPATH')) {
    exit;
}

class Lumo_AITR_Lite_Processor {

    
    private $ai_api_key;
    private $ai_provider;
    private $ai_model;
    private $max_content_length;
    private $processing_timeout;
    private $enable_chunking;
    private $chunk_delay;
    private $chunks_per_batch;
    private $chunk_manager;
    private $settings = array();
    private $prompt_signature = '';
    
    // Job Logger for real-time progress tracking
    private $logger;
    private $current_queue_id;
    private $current_job_id;

    /** Last reason complete_wpml_job_fallback failed (for exception message) */
    private $last_wpml_fallback_error = '';

    // Official OpenAI chat completions endpoint.
    private $api_urls = array(
        'openai' => 'https://api.openai.com/v1/chat/completions',
    );
    
    public function __construct() {
        $this->load_settings();
        $this->chunk_manager = new Lumo_AITR_Lite_Chunk_Manager();
        $this->logger = null;
    }
    
    /**
     * Initialize logger for a specific job
     */
    private function init_logger($queue_id, $job_id) {
        $this->current_queue_id = $queue_id;
        $this->current_job_id = $job_id;
        
        if (class_exists('Lumo_AITR_Lite_Job_Logger')) {
            $this->logger = new Lumo_AITR_Lite_Job_Logger($queue_id, $job_id);
        }
    }
    
    /**
     * Log a message (wrapper for logger)
     */
    private function job_log($step, $message, $details = null, $type = 'info', $progress = null) {
        if ($this->logger) {
            $this->logger->log($step, $message, $details, $type, $progress);
        }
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
     * Decode WPML field data (base64 + ZLIB compressed)
     * WPML uses zlib compression + base64 encoding for all field data
     */
    private function decode_wpml_field_data($raw) {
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
        
        // Check if decoded is valid UTF-8 text
        if (mb_check_encoding($decoded, 'UTF-8')) {
            return $decoded;
        }
        
        // Return original if nothing worked
        return $raw;
    }

    /**
     * Decode a WPML PB field type like "field-mfn-page-items-0-0-title" into an array path.
     * Uses the same logic as WPML_TM_Field_Type_Encoding::decode().
     * Returns the path array (e.g. ['0', 'title']) or null if not an mfn-page-items field.
     */
    private function decode_wpml_mfn_field_path($field_type) {
        $parts = explode('-', $field_type);
        $count = count($parts);
        if ($count < 3 || $parts[0] !== 'field') {
            return null;
        }

        $field_name = $parts[1];
        $found_first_numeric = false;
        $attributes = array();

        for ($i = 2; $i < $count; $i++) {
            if (!$found_first_numeric && is_numeric($parts[$i])) {
                $found_first_numeric = true;
                continue; // skip the meta-value index (always first numeric)
            }
            if (!$found_first_numeric) {
                $field_name .= '-' . $parts[$i];
            } else {
                $attributes[] = str_replace(':::', '-', $parts[$i]);
            }
        }

        if ($field_name !== 'mfn-page-items') {
            return null;
        }
        return $attributes;
    }

    /**
     * Set a value at a deep array path. E.g. path=['0','wraps','0','items','0','attr','content']
     */
    private function set_nested_array_value(&$array, $path, $value) {
        $ref = &$array;
        foreach ($path as $i => $key) {
            $access_key = is_numeric($key) ? (int) $key : $key;
            if ($i === count($path) - 1) {
                $ref[$access_key] = $value;
                return true;
            }
            if (!isset($ref[$access_key]) || (!is_array($ref[$access_key]) && !is_object($ref[$access_key]))) {
                return false;
            }
            $ref = &$ref[$access_key];
        }
        return false;
    }

    /**
     * Match WPML TM storage: icl_translate.field_data_translated is base64-encoded for format "base64"
     * (see WPML_Translation_Job_Helper::encode_field_data + TranslationManagement::decode_field_data).
     */
    private function wpml_encode_stored_field_for_icl_translate($plain_text, $field_format) {
        if ($plain_text === null || $plain_text === '') {
            return '';
        }
        $plain_text = (string) $plain_text;
        if ($field_format === 'base64' || $field_format === '' || $field_format === null) {
            return base64_encode($plain_text);
        }
        if ($field_format === 'csv_base64') {
            return base64_encode($plain_text);
        }
        return $plain_text;
    }

    /**
     * Encode for WPML field_data (original content) column.
     * WPML stores field_data as base64(gzcompress(text)) — different from
     * field_data_translated which uses plain base64.
     */
    private function wpml_encode_field_data_original($plain_text, $field_format) {
        if ($plain_text === null || $plain_text === '') {
            return '';
        }
        $plain_text = (string) $plain_text;
        if ($field_format === 'base64' || $field_format === '' || $field_format === null) {
            return base64_encode(gzcompress($plain_text));
        }
        if ($field_format === 'csv_base64') {
            return base64_encode(gzcompress($plain_text));
        }
        return $plain_text;
    }

    /**
     * Resolve original (source) post ID for a WPML translation job.
     */
    private function get_original_post_id_for_job($job_id) {
        global $wpdb;
        $job_id = (int) $job_id;
        if ($job_id < 1) {
            return 0;
        }
        $original_post_id = $wpdb->get_var($wpdb->prepare("
            SELECT tr_orig.element_id
            FROM {$wpdb->prefix}icl_translate_job tj
            JOIN {$wpdb->prefix}icl_translation_status ts ON tj.rid = ts.rid
            JOIN {$wpdb->prefix}icl_translations tr ON ts.translation_id = tr.translation_id
            JOIN {$wpdb->prefix}icl_translations tr_orig ON tr.trid = tr_orig.trid AND tr_orig.source_language_code IS NULL
            WHERE tj.job_id = %d
        ", $job_id));
        if (!$original_post_id) {
            $original_post_id = $wpdb->get_var($wpdb->prepare("
                SELECT tr.element_id
                FROM {$wpdb->prefix}icl_translations tr
                JOIN {$wpdb->prefix}icl_translation_status ts ON tr.translation_id = ts.translation_id
                JOIN {$wpdb->prefix}icl_translate_job tj ON ts.rid = tj.rid
                WHERE tj.job_id = %d AND tr.source_language_code IS NULL
            ", $job_id));
        }
        if (!$original_post_id) {
            $original_post_id = $wpdb->get_var($wpdb->prepare(
                "SELECT original_doc_id FROM {$wpdb->prefix}icl_translate_job WHERE job_id = %d",
                $job_id
            ));
        }
        return (int) $original_post_id;
    }

    /**
     * Elementor stores layout in _elementor_data JSON. Translating the WPML "body" blob with HTML AI
     * breaks escaped quotes inside JSON widget HTML; skip AI on body for Elementor-built posts.
     * Classic editor HTML-only posts (no Elementor builder) are unaffected.
     */
    private function is_elementor_built_post($post_id) {
        $post_id = (int) $post_id;
        if ($post_id < 1) {
            return false;
        }
        return get_post_meta($post_id, '_elementor_edit_mode', true) === 'builder';
    }

    private static $elementor_text_keys = array(
        'title', 'editor', 'text', 'description_text', 'title_text',
        'testimonial_content', 'testimonial_name', 'testimonial_job',
        'html', 'prefix', 'suffix', 'before_text', 'highlighted_text',
        'after_text', 'rotating_text', 'fallback_text', 'alert_title',
        'alert_description', 'inner_text', 'item_description',
    );

    private function extract_elementor_texts($elements, &$texts) {
        if (!is_array($elements)) return;
        foreach ($elements as $element) {
            if (!is_array($element)) continue;
            $el_id = isset($element['id']) ? $element['id'] : '';
            $widget_type = isset($element['widgetType']) ? $element['widgetType'] : '';
            $el_type = isset($element['elType']) ? $element['elType'] : '';

            if ($el_type === 'widget' && !empty($el_id) && isset($element['settings']) && is_array($element['settings'])) {
                foreach (self::$elementor_text_keys as $key) {
                    if (isset($element['settings'][$key]) && is_string($element['settings'][$key])
                        && trim(wp_strip_all_tags($element['settings'][$key])) !== '') {
                        $texts['elementor_' . $el_id . '_' . $key] = array(
                            'element_id' => $el_id,
                            'setting_key' => $key,
                            'widget_type' => $widget_type,
                            'text' => $element['settings'][$key],
                        );
                    }
                }
                if (isset($element['settings']['tabs']) && is_array($element['settings']['tabs'])) {
                    foreach ($element['settings']['tabs'] as $ti => $tab) {
                        foreach (array('tab_title', 'tab_content') as $tk) {
                            if (isset($tab[$tk]) && is_string($tab[$tk]) && trim(wp_strip_all_tags($tab[$tk])) !== '') {
                                $texts['elementor_' . $el_id . '_tab' . $ti . '_' . $tk] = array(
                                    'element_id' => $el_id,
                                    'setting_key' => 'tabs.' . $ti . '.' . $tk,
                                    'widget_type' => $widget_type,
                                    'text' => $tab[$tk],
                                );
                            }
                        }
                    }
                }
            }
            if (isset($element['elements']) && is_array($element['elements'])) {
                $this->extract_elementor_texts($element['elements'], $texts);
            }
        }
    }

    private function apply_elementor_translations($elements, $translations) {
        if (!is_array($elements)) return $elements;
        foreach ($elements as &$element) {
            if (!is_array($element)) continue;
            $el_id = isset($element['id']) ? $element['id'] : '';
            $el_type = isset($element['elType']) ? $element['elType'] : '';

            if ($el_type === 'widget' && !empty($el_id) && isset($element['settings'])) {
                foreach (self::$elementor_text_keys as $key) {
                    $fk = 'elementor_' . $el_id . '_' . $key;
                    if (isset($translations[$fk])) {
                        $element['settings'][$key] = $translations[$fk];
                    }
                }
                if (isset($element['settings']['tabs']) && is_array($element['settings']['tabs'])) {
                    foreach ($element['settings']['tabs'] as $ti => &$tab) {
                        foreach (array('tab_title', 'tab_content') as $tk) {
                            $fk = 'elementor_' . $el_id . '_tab' . $ti . '_' . $tk;
                            if (isset($translations[$fk])) {
                                $tab[$tk] = $translations[$fk];
                            }
                        }
                    }
                    unset($tab);
                }
            }
            if (isset($element['elements']) && is_array($element['elements'])) {
                $element['elements'] = $this->apply_elementor_translations($element['elements'], $translations);
            }
        }
        unset($element);
        return $elements;
    }

    // --- Muffin Builder (BeTheme) helpers ---

    private static $mfn_text_keys = array(
        'content', 'title', 'heading', 'description', 'label', 'btn_text',
        'link_title', 'placeholder', 'author', 'company', 'quote',
        'alert_title', 'tab_title', 'tab_content',
    );

    /**
     * Read mfn-page-items as array, handling JSON string storage in newer BeTheme.
     */
    private function get_mfn_page_items($post_id) {
        $post_id = (int) $post_id;
        global $wpdb;
        
        $items = get_post_meta($post_id, 'mfn-page-items', true);
        if (is_array($items) && !empty($items)) return $items;
        
        // BeTheme >=21 stores JSON string
        if (is_string($items) && !empty($items)) {
            $decoded = json_decode($items, true);
            if (is_array($decoded) && !empty($decoded)) return $decoded;
        }
        
        // Direct SQL fallback
        $raw = $wpdb->get_var($wpdb->prepare(
            "SELECT SQL_NO_CACHE meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = 'mfn-page-items' LIMIT 1",
            $post_id
        ));
        if (empty($raw)) return array();
        
        $unserialized = maybe_unserialize($raw);
        if (is_array($unserialized) && !empty($unserialized)) return $unserialized;
        
        if (is_string($unserialized)) {
            $decoded = json_decode($unserialized, true);
            if (is_array($decoded) && !empty($decoded)) return $decoded;
        }
        
        $decoded = json_decode($raw, true);
        if (is_array($decoded) && !empty($decoded)) return $decoded;
        
        // base64 fallback
        $b64 = base64_decode($raw, true);
        if ($b64 !== false) {
            $decoded = json_decode($b64, true);
            if (is_array($decoded) && !empty($decoded)) return $decoded;
            $unserialized = maybe_unserialize($b64);
            if (is_array($unserialized) && !empty($unserialized)) return $unserialized;
        }
        
        return array();
    }

    private function is_muffin_built_post($post_id) {
        $post_id = (int) $post_id;
        
        $items = get_post_meta($post_id, 'mfn-page-items', true);
        if (is_array($items) && !empty($items)) return true;
        
        // Fallback: direct SQL to bypass object cache issues
        global $wpdb;
        $raw = $wpdb->get_var($wpdb->prepare(
            "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = 'mfn-page-items' LIMIT 1",
            $post_id
        ));
        if (!empty($raw)) return true;

        // Check alternative BeTheme indicators
        $mfn_keys = array('mfn-page-items-seo', 'mfn-builder-preview', 'mfn_template_type');
        foreach ($mfn_keys as $key) {
            $val = $wpdb->get_var($wpdb->prepare(
                "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s LIMIT 1",
                $post_id, $key
            ));
            if (!empty($val)) return true;
        }

        // Check if BeTheme/Muffin Builder is the active theme
        $theme = wp_get_theme();
        $theme_slug = strtolower($theme->get_template());
        if (in_array($theme_slug, array('betheme', 'flavor', 'flavor2', 'flavor3'), true)) {
            // phpcs:disable WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- 'mfn%' is a fixed BeTheme meta_key prefix, not user input.
            $has_any_mfn = (bool) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key LIKE 'mfn%%'",
                $post_id
            ));
            // phpcs:enable WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery
            if ($has_any_mfn) return true;
        }

        return false;
    }

    private function extract_muffin_texts($items, &$texts) {
        if (!is_array($items)) return;
        foreach ($items as $item) {
            if (!is_array($item)) continue;
            $uid = isset($item['uid']) ? $item['uid'] : '';
            if (!empty($uid) && isset($item['attr']) && is_array($item['attr'])) {
                foreach (self::$mfn_text_keys as $key) {
                    if (isset($item['attr'][$key]) && is_string($item['attr'][$key])
                        && trim(wp_strip_all_tags($item['attr'][$key])) !== '') {
                        $texts['mfn_' . $uid . '_' . $key] = array(
                            'uid' => $uid,
                            'attr_key' => $key,
                            'text' => $item['attr'][$key],
                        );
                    }
                }
            }
            if (isset($item['wraps']) && is_array($item['wraps'])) {
                $this->extract_muffin_texts($item['wraps'], $texts);
            }
            if (isset($item['items']) && is_array($item['items'])) {
                $this->extract_muffin_texts($item['items'], $texts);
            }
        }
    }

    private function apply_muffin_translations($items, $translations) {
        if (!is_array($items)) return $items;
        foreach ($items as &$item) {
            if (!is_array($item)) continue;
            $uid = isset($item['uid']) ? $item['uid'] : '';
            if (!empty($uid) && isset($item['attr']) && is_array($item['attr'])) {
                foreach (self::$mfn_text_keys as $key) {
                    $fk = 'mfn_' . $uid . '_' . $key;
                    if (isset($translations[$fk])) {
                        $item['attr'][$key] = $translations[$fk];
                    }
                }
            }
            if (isset($item['wraps']) && is_array($item['wraps'])) {
                $item['wraps'] = $this->apply_muffin_translations($item['wraps'], $translations);
            }
            if (isset($item['items']) && is_array($item['items'])) {
                $item['items'] = $this->apply_muffin_translations($item['items'], $translations);
            }
        }
        unset($item);
        return $items;
    }

    private function rebuild_mfn_seo($items) {
        $parts = array();
        $this->collect_mfn_seo_texts($items, $parts);
        return implode("\n", $parts);
    }

    private function collect_mfn_seo_texts($items, &$parts) {
        if (!is_array($items)) return;
        foreach ($items as $item) {
            if (!is_array($item)) continue;
            if (isset($item['attr']) && is_array($item['attr'])) {
                foreach (self::$mfn_text_keys as $key) {
                    if (isset($item['attr'][$key]) && is_string($item['attr'][$key])
                        && trim(wp_strip_all_tags($item['attr'][$key])) !== '') {
                        $parts[] = $item['attr'][$key];
                    }
                }
            }
            if (isset($item['wraps'])) $this->collect_mfn_seo_texts($item['wraps'], $parts);
            if (isset($item['items'])) $this->collect_mfn_seo_texts($item['items'], $parts);
        }
    }
    
    private function load_settings() {
        global $wpdb;
        $settings_table = $wpdb->prefix . 'lumo_ai_translator_settings';
        
        // Load settings from database
        $settings = $wpdb->get_results("SELECT setting_key, setting_value FROM $settings_table", OBJECT_K);
        $this->settings = array();
        foreach ($settings as $key => $setting) {
            $this->settings[$key] = (string) $setting->setting_value;
        }
        
        $this->ai_api_key = $this->get_setting_value('ai_api_key', '');
        $this->ai_provider = $this->get_setting_value('ai_provider', 'openai');
        if (in_array((string) $this->ai_provider, array('lumo', 'nexu'), true)) {
            $this->ai_provider = 'openai';
        }
        if (!Lumo_AITR_Lite_Features::provider_allowed($this->ai_provider)) {
            $allowed = Lumo_AITR_Lite_Features::allowed_providers();
            $this->ai_provider = $allowed[0];
        }
        $this->ai_model = $this->get_setting_value('ai_model', 'gpt-5.6-luna');
        if (in_array((string) $this->ai_model, array('lumo-ai', 'nexu-ai', 'gpt-5.4-mini', 'gpt-5.4-nano', 'gpt-5.4'), true)) {
            $this->ai_model = 'gpt-5.6-luna';
        }
        $this->max_content_length = intval($this->get_setting_value('max_content_length', 4000));
        // Note: translation_prompt removed - using optimized hardcoded prompts instead
        $this->processing_timeout = intval($this->get_setting_value('processing_timeout', 120));
        $this->enable_chunking = $this->get_setting_value('enable_chunking', 'yes');
        $this->chunk_delay = floatval($this->get_setting_value('chunk_delay', 5));
        $this->chunks_per_batch = intval($this->get_setting_value('chunks_per_batch', 5));
        $this->prompt_signature = $this->build_prompt_signature();
    }
    
    private function get_setting_value($key, $default = '') {
        return array_key_exists($key, $this->settings) ? $this->settings[$key] : $default;
    }
    
    private function build_prompt_signature() {
        $signature_data = array(
            'ai_provider' => $this->get_setting_value('ai_provider', 'openai'),
            'ai_model' => $this->get_setting_value('ai_model', 'gpt-5.6-luna'),
            'translation_prompt' => $this->get_setting_value('translation_prompt', ''),
            'custom_instructions' => $this->get_setting_value('custom_instructions', ''),
            'custom_instructions_titles' => $this->get_setting_value('custom_instructions_titles', ''),
            'custom_instructions_body' => $this->get_setting_value('custom_instructions_body', ''),
            'custom_instructions_elementor' => $this->get_setting_value('custom_instructions_elementor', ''),
            'custom_instructions_terms' => $this->get_setting_value('custom_instructions_terms', ''),
        );
        
        return md5(wp_json_encode($signature_data));
    }
    
    private function get_prompt_signature() {
        if (empty($this->prompt_signature)) {
            $this->prompt_signature = $this->build_prompt_signature();
        }
        
        return $this->prompt_signature;
    }

    
    /**
     * Get AI service URL based on provider
     */
    private function get_ai_service_url() {
        return isset($this->api_urls[$this->ai_provider]) ? $this->api_urls[$this->ai_provider] : $this->api_urls['openai'];
    }
    
    /**
     * Process translation job
     */
    public function process_job($job_id, $queue_id = null) {
        try {
            // Resolve the exact queue row first so resume state always stays tied
            // to the same queue item, even if duplicate rows were created earlier.
            $queue_item = $queue_id
                ? $this->get_queue_item_by_id($queue_id)
                : $this->get_queue_item_by_job_id($job_id);
            
            if (!$queue_item) {
                return array(
                    'success' => false,
                    'message' => 'Job not found in queue'
                );
            }

            if ((int) $queue_item->job_id !== (int) $job_id) {
                return array(
                    'success' => false,
                    'message' => 'Queue item does not match requested job'
                );
            }

            $pre = apply_filters('lumoaitr/job/before_process', null, $job_id, $queue_item);
            if (is_array($pre)) {
                return $pre;
            }
            
            // Initialize logger for this job
            $this->init_logger($queue_item->id, $job_id);
            // Minimal start log
            $this->job_log(Lumo_AITR_Lite_Job_Logger::STEP_INIT, 'Started', null, 'info', 1);
            
            // If translation already succeeded and only WPML save failed previously,
            // reuse the cached translation instead of burning tokens again.
            $saved_translation = $this->get_saved_translation_for_wpml_retry($queue_item);
            if ($saved_translation !== null) {
                $result = array(
                    'success' => true,
                    'translation' => $saved_translation,
                );
                $this->job_log(Lumo_AITR_Lite_Job_Logger::STEP_SAVE, 'Reusing cached translation for WPML retry', null, 'info', 95);
            } else {
                $result = $this->translate_content($queue_item);
            }

            $result = apply_filters('lumoaitr/job/translation_result', $result, $job_id, $queue_item);
            
            if ($result['success']) {
                // Save translation to our queue table first
                $this->save_translation($queue_item, $result['translation']);
                
                // Complete WPML job and CREATE translated post
                $wpml_success = false;
                $wpml_error = '';
                
                try {
                    $this->complete_wpml_job($job_id, $result['translation']);
                    $wpml_success = true;
                } catch (Exception $e) {
                    $wpml_error = $e->getMessage();
                } catch (Error $e) {
                    $wpml_error = $e->getMessage();
                }
                
                // Only mark as completed if WPML job was successful
                if ($wpml_success) {
                    $this->update_queue_status($queue_item->id, 'completed');
                    $this->job_log(Lumo_AITR_Lite_Job_Logger::STEP_COMPLETE, 'Completed', null, 'success', 100);

                    $done = array(
                        'success' => true,
                        'data' => $result['translation']
                    );
                    do_action('lumoaitr/job/processed', $job_id, $queue_item, $done);
                    return apply_filters('lumoaitr/job/process_result', $done, $job_id, $queue_item);
                } else {
                    // WPML failed - set to PENDING for automatic retry
                    // Use consistent prefix "WPML failed" so retry-reuse detection works
                    $wpml_msg = 'WPML failed (will retry): ' . $wpml_error;
                    $this->update_queue_status($queue_item->id, 'pending', $wpml_msg);
                    $this->job_log(Lumo_AITR_Lite_Job_Logger::STEP_FAILED, $wpml_msg, null, 'warning', 95);
                    
                    return array(
                        'success' => false,
                        'message' => $wpml_msg,
                        'wpml_retry' => true,
                    );
                }
            } else {
                $fail_message = !empty($result['message']) ? $result['message'] : 'Unknown error (no message from AI processor)';
                // Check if this is partial progress (Resume System)
                if (isset($result['partial']) && $result['partial'] === true) {
                    // Keep in pending for resume
                    $this->update_queue_status($queue_item->id, 'pending');
                    
                    // Log chunk progress
                    $progress_info = isset($result['progress']) ? $result['progress'] : array();
                    $completed = isset($progress_info['completed']) ? $progress_info['completed'] : 0;
                    $total = isset($progress_info['total']) ? $progress_info['total'] : 1;
                    $remaining = $total - $completed;
                    $percent = $total > 0 ? round(($completed / $total) * 100) : 0;
                    
                    $this->job_log(Lumo_AITR_Lite_Job_Logger::STEP_TRANSLATE_CHUNK, 
                        "Chunk $completed/$total done ($remaining remaining)", 
                        null, 'progress', $percent);
                    
                    // Forward partial info
                    return array(
                        'success' => false,
                        'message' => $result['message'],
                        'partial' => true,
                        'progress' => isset($result['progress']) ? $result['progress'] : null
                    );
                } else {
                    // Error occurred - set to PENDING for automatic retry (never fail permanently)
                    $this->update_queue_status($queue_item->id, 'pending', 'Error (will retry): ' . $fail_message);
                    $this->job_log(Lumo_AITR_Lite_Job_Logger::STEP_FAILED, 'Error, will retry: ' . $fail_message, null, 'warning', 0);
                
                    return array(
                        'success' => false,
                        'message' => $fail_message
                    );
                }
            }
            
        } catch (Exception $e) {
            if ($this->logger) {
                $this->job_log(Lumo_AITR_Lite_Job_Logger::STEP_FAILED, 'Processing error: ' . $e->getMessage(), null, 'error', 0);
            }
            return array(
                'success' => false,
                'message' => 'Processing error: ' . $e->getMessage()
            );
        }
    }
    
    /**
     * Translate content using AI service
     * Now with Resume System support - each field can be chunked and resumed
     */
    private function translate_content($queue_item) {
        
        if (empty($this->ai_api_key)) {
            $this->job_log(Lumo_AITR_Lite_Job_Logger::STEP_INIT, 'AI API key not configured', null, 'error', 0);
            return array(
                'success' => false,
                'message' => 'AI API key not configured'
            );
        }
        
        // =====================================================
        // LOAD FRESH CONTENT - Priority order:
        // 1. Direct from WordPress post (ALWAYS fresh!)
        // 2. From WPML icl_translate (might be cached)
        // 3. From queue source_content (last resort)
        // =====================================================
        $this->job_log(Lumo_AITR_Lite_Job_Logger::STEP_FETCH, 'Loading FRESH content from WordPress...', null, 'info', 5);
        
        // Try loading directly from WordPress post first (GUARANTEED fresh!)
        $source_content = $this->load_fresh_content_from_post($queue_item->job_id);
        
        // Fallback 1: Try WPML if direct load failed
        if (empty($source_content)) {
            $this->job_log(Lumo_AITR_Lite_Job_Logger::STEP_FETCH, 'Direct load failed, trying WPML...', null, 'warning', 6);
            $source_content = $this->reload_content_from_wpml($queue_item->job_id);
        }
        
        // Fallback 2: Use cached content as last resort
        if (empty($source_content)) {
            $this->job_log(Lumo_AITR_Lite_Job_Logger::STEP_FETCH, 'WPML failed, using cached content...', null, 'warning', 8);
            $source_content = json_decode($queue_item->source_content, true);
        }
        
        if (empty($source_content)) {
            $this->job_log(Lumo_AITR_Lite_Job_Logger::STEP_FETCH, 'No translatable content found', null, 'error', 0);
            return array(
                'success' => false,
                'message' => 'No translatable content found - job may have been already translated or has no fields'
            );
        }
        
        // Update queue with fresh content and SYNC with WPML
        $new_source_json = wp_json_encode($source_content, JSON_UNESCAPED_UNICODE);
        $old_source_content = json_decode($queue_item->source_content, true);
        $old_source_signature = $this->get_source_content_signature($old_source_content);
        $new_source_signature = $this->get_source_content_signature($source_content);
        
        // Compare normalized source snapshots so harmless ordering/encoding
        // differences do not wipe chunks and restart background progress.
        $is_content_changed = empty($old_source_content) || ($old_source_signature !== $new_source_signature);

        // NASA-GRADE v13.1: Only clear chunks if content CHANGED or this is first attempt
        // DO NOT clear chunks on resume (would cause infinite loop!)
        if ($is_content_changed) {
            $this->chunk_manager->cleanup_chunks($queue_item->id, null);
            
            // Clear legacy transient caches
            delete_transient('lumo_field_progress_' . $queue_item->id);
            delete_transient('lumo_html_progress_' . $queue_item->id);
            
            $this->job_log(Lumo_AITR_Lite_Job_Logger::STEP_FETCH, 'Content changed! Cleared old chunks and syncing to WPML...', null, 'warning', 10);
            
            // Sync the fresh content back to WPML's icl_translate table
            $this->sync_fresh_content_to_wpml($queue_item->job_id, $source_content);
            
            // Update queue with fresh content AND clear any partial field progress
            global $wpdb;
            $wpdb->update(
                $wpdb->prefix . 'lumo_ai_translator_queue',
                array('source_content' => $new_source_json, 'translated_content' => null),
                array('id' => $queue_item->id),
                array('%s', '%s'),
                array('%d')
            );
        }
        
        $total_fields = count($source_content);
        
        // Detailed diagnostic log for activity panel
        $field_types = array();
        $wpml_fields = 0;
        $el_fields = 0;
        $mfn_fields = 0;
        foreach ($source_content as $c) {
            $t = $c['type'];
            if (strpos($t, 'elementor_') === 0) { $el_fields++; }
            elseif (strpos($t, 'mfn_') === 0) { $mfn_fields++; }
            elseif (!empty($c['tid'])) { $wpml_fields++; }
            if (!isset($field_types[$t])) $field_types[$t] = 0;
            $field_types[$t]++;
        }
        $pb = 'none';
        if ($el_fields > 0) $pb = 'Elementor(' . $el_fields . ')';
        elseif ($mfn_fields > 0) $pb = 'Muffin(' . $mfn_fields . ')';
        $this->job_log(Lumo_AITR_Lite_Job_Logger::STEP_FETCH, 
            'Loaded ' . $total_fields . ' fields | WPML:' . $wpml_fields . ' PB:' . $pb . ' | Types: ' . implode(', ', array_keys($field_types)),
            null, 'success', 10);
        
        // =====================================================
        // FIELD PROGRESS RESUME SYSTEM
        // Load previously translated fields from DB (translated_content column)
        // =====================================================
        $field_cache_key = 'lumo_field_progress_' . $queue_item->id;
        $current_prompt_signature = $this->get_prompt_signature();
        $translated_content = array();
        $start_field_index = 0;
        
        // Read partial progress from the queue table's translated_content column
        $saved_partial = !empty($queue_item->translated_content)
            ? json_decode($queue_item->translated_content, true)
            : null;
        
        if ($saved_partial && !empty($saved_partial['_partial'])) {
            $cached_prompt_signature = isset($saved_partial['prompt_signature']) ? $saved_partial['prompt_signature'] : '';
            
            if ($cached_prompt_signature !== $current_prompt_signature) {
                $this->debug_log('DEBUG', 'Field progress cache invalidated (prompt changed)', array(
                    'queue_id' => (int) $queue_item->id,
                ));
            } else {
                $translated_content = isset($saved_partial['fields']) ? $saved_partial['fields'] : array();
                $start_field_index = isset($saved_partial['last_index']) ? (int) $saved_partial['last_index'] + 1 : 0;
            }
            
            if ($start_field_index > 0) {
                $this->debug_log('DEBUG', 'Resuming from field (DB-backed)', array(
                    'start_index' => $start_field_index,
                    'cached_fields' => count($translated_content),
                ));
            }
        }
        
        // Clean up any legacy transient progress
        delete_transient($field_cache_key);
        
        foreach ($source_content as $index => $item) {
            // Skip already translated fields
            if ($index < $start_field_index) {
                continue;
            }
            
            $field_number = $index + 1;
            $field_progress = round(5 + (($field_number / $total_fields) * 90)); // Progress 5-95%
            
            $field_type = isset($item['type']) ? $item['type'] : 'unknown';
            $content = isset($item['content']) ? trim($item['content']) : '';
            $content_length = strlen($content);
            
            // Skip empty fields or numeric-only fields (like original_id)
            if (empty($content) || is_numeric($content) || $content_length < 2) {
                // Add as-is to translated content
                $translated_content[] = array(
                    'tid'       => isset($item['tid']) ? $item['tid'] : null,
                    'type'      => $field_type,
                    'original'  => $content,
                    'translated'=> $content
                );
                
                // Save progress after each field
                $this->save_field_progress($field_cache_key, $translated_content, $index, $queue_item->id, $current_prompt_signature);
                continue;
            }

            // Last-chance: never send Yoast %%title%% (etc.) to the API — expand to source SEO text.
            if (class_exists('Lumo_AITR_Lite_SEO_Meta') && Lumo_AITR_Lite_SEO_Meta::is_seo_field($field_type) && Lumo_AITR_Lite_SEO_Meta::is_replace_var_template($content)) {
                $seo_key = Lumo_AITR_Lite_SEO_Meta::field_type_to_meta_key($field_type);
                $source_post_id = $this->get_original_post_id_for_job((int) $queue_item->job_id);
                $fresh_seo = $source_post_id > 0 ? Lumo_AITR_Lite_SEO_Meta::get_post_seo_values($source_post_id) : array();
                if ($seo_key !== '' && !empty($fresh_seo[$seo_key]) && !Lumo_AITR_Lite_SEO_Meta::is_replace_var_template($fresh_seo[$seo_key])) {
                    $content = $fresh_seo[$seo_key];
                    $content_length = strlen($content);
                    $this->debug_log('DEBUG', 'Expanded SEO replace-var before translate', array(
                        'field_type' => $field_type,
                        'meta_key' => $seo_key,
                        'length' => $content_length,
                    ));
                }
            }

            // Pass queue_id and field_type for chunk tracking
            $translation_result = $this->translate_text(
                $content,
                $queue_item->source_language,
                $queue_item->target_language,
                $queue_item->job_id,
                $queue_item->id,
                $item['type']
            );
            
            if ($translation_result['success']) {
                $translated_content[] = array(
                    'tid'       => isset($item['tid']) ? $item['tid'] : null,
                    'type'      => $item['type'],
                    'original'  => $content,
                    'translated'=> $translation_result['translation']
                );
                
                // Save progress after each successful field translation
                $this->save_field_progress($field_cache_key, $translated_content, $index, $queue_item->id, $current_prompt_signature);
                
                $short_type = $item['type'];
                if (strlen($short_type) > 40) $short_type = substr($short_type, 0, 37) . '...';
                $this->job_log(Lumo_AITR_Lite_Job_Logger::STEP_TRANSLATE, 
                    "[$field_number/$total_fields] {$short_type} (" . strlen($content) . " chars)", 
                    null, 'success', $field_progress);
            } else {
                $this->job_log(Lumo_AITR_Lite_Job_Logger::STEP_TRANSLATE, 
                    "[$field_number/$total_fields] FAILED: {$item['type']} — " . $translation_result['message'], 
                    null, 'error', $field_progress);
                $this->debug_log('DEBUG', 'Field translation failed', array(
                    'field_number' => (int) $field_number,
                    'total_fields' => (int) $total_fields,
                    'field_type' => isset($item['type']) ? $item['type'] : null,
                    'message' => $translation_result['message'],
                ));
                
                // Check if this is partial progress (Resume System)
                if (isset($translation_result['partial']) && $translation_result['partial'] === true) {
                    // Save current field progress before returning partial
                    $this->save_field_progress($field_cache_key, $translated_content, $index - 1, $queue_item->id, $current_prompt_signature);
                    
                    // Forward chunk progress info
                    $progress_info = isset($translation_result['progress']) ? $translation_result['progress'] : array();
                    $completed = isset($progress_info['completed']) ? $progress_info['completed'] : 0;
                    $total = isset($progress_info['total']) ? $progress_info['total'] : 1;
                    $remaining = $total - $completed;
                    $chunk_percent = $total > 0 ? round(($completed / $total) * 100) : 0;
                    
                    $this->job_log(Lumo_AITR_Lite_Job_Logger::STEP_TRANSLATE_CHUNK, 
                        "Field $field_number/$total_fields - Batch $completed/$total ($remaining remaining)", 
                        null, 'progress', $chunk_percent);
                        
                    return array(
                        'success' => false,
                        'message' => 'Partial: ' . $translation_result['message'],
                        'partial' => true,
                        'progress' => array_merge($progress_info, array(
                            'field_index' => $index,
                            'field_total' => $total_fields
                        ))
                    );
                } else {
                    // Real failure
                    $this->job_log(Lumo_AITR_Lite_Job_Logger::STEP_FAILED, $translation_result['message'], null, 'error', $field_progress);
                    return array(
                        'success' => false,
                        'message' => $translation_result['message']
                    );
                }
            }
        }
        
        return array(
            'success' => true,
            'translation' => $translated_content
        );
    }
    
    /**
     * Translate individual text using AI API
     * v3.7.0: DOM-based approach for HTML - AI NEVER sees HTML structure
     */
    public function translate_text($text, $source_lang, $target_lang, $job_id = null, $queue_id = null, $field_type = null) {
        $text = apply_filters('lumoaitr/translate/text', $text, $source_lang, $target_lang, $field_type, $job_id);
        
        // Detect content type
        $is_html = $this->is_html_content($text);
        $is_title_or_name = ($field_type === 'title' || $field_type === 'name' || $field_type === 'post_title');
        // SEO titles must use the same short-title path (no plaintext markers / ultra-clean damage).
        if (!$is_title_or_name && class_exists('Lumo_AITR_Lite_SEO_Meta') && Lumo_AITR_Lite_SEO_Meta::is_seo_field($field_type)) {
            $seo_key = Lumo_AITR_Lite_SEO_Meta::field_type_to_meta_key($field_type);
            if ($seo_key === '') {
                $seo_key = (string) $field_type;
            }
            if (Lumo_AITR_Lite_SEO_Meta::is_primary_title_key($seo_key) || preg_match('/(?:title|focuskw|focus_keyword|bctitle)$/i', $seo_key)) {
                $is_title_or_name = true;
            }
        }
        
        // Check if text is empty
        if (empty(trim($text))) {
            return array(
                'success' => false,
                'message' => __('Text is empty after processing', 'lumo-ai-translator-lite')
            );
        }
        
        $this->debug_log('DEBUG', 'translate_text v3.7.0', array(
            'job_id' => $job_id ?: null,
            'field_type' => $field_type ?: null,
            'length' => strlen($text),
            'is_html' => $is_html,
        ));
        
        // ═══════════════════════════════════════════════════════════════
        // v3.7.0: For HTML content, use DOM-based translation
        // AI only sees TEXT, never sees HTML structure
        // This GUARANTEES 100% structure preservation
        // ═══════════════════════════════════════════════════════════════
        if ($is_html && !$is_title_or_name) {
            $this->debug_log('DEBUG', 'Using DOM-based HTML translation');
            return $this->translate_html_content($text, $source_lang, $target_lang, $job_id, $queue_id, $field_type);
        }
        
        // For non-HTML content (titles, plain text), use simple translation
        $source_original = is_string($text) ? $text : '';
        $plaintext_structure_source = null;
        if ($is_title_or_name) {
            $text = trim($text);
        } else {
            $text = $this->normalize_newlines($text);
            $plaintext_structure_source = $text;
            $text = $this->protect_plaintext_line_breaks($text);
        }
        
        $prompt = $this->get_optimized_prompt($text, $source_lang, $target_lang, $field_type, false);
        $request_data = $this->prepare_request_data($prompt, $text);
        $response = $this->make_ai_request($request_data, $job_id, $source_lang, $target_lang);

        if ($response['success']) {
            $translation = trim($response['data']);
            
            // Clean up for titles
            if ($is_title_or_name) {
                if (preg_match('/^.+?\s*→\s*(.+)$/u', $translation, $m)) {
                    $translation = trim($m[1]);
                }
            }

            // v3.2.2: Minimal post-processing
            // For titles: just trim
            // For HTML: remove AI commentary but keep HTML
            if ($is_title_or_name) {
                $translation = $this->collapse_whitespace_single_line($translation);
                // Remove any "original → translated" format
                if (preg_match('/^.+?\s*→\s*(.+)$/u', $translation, $m)) {
                    $translation = trim($m[1]);
                }
            } elseif ($is_html) {
                // For HTML: remove AI commentary but preserve HTML structure
                $translation = $this->remove_ai_commentary($translation);
            } else {
                // Plain text: decode escapes and restore paragraph structure
                $translation = $this->normalize_newlines($translation);
                $translation = $this->restore_plaintext_line_breaks($translation, $plaintext_structure_source);
            }
            
            // Validate translation output
            $validation = $this->validate_translation($text, $translation, $source_lang, $target_lang, $field_type);
            
            if (!$validation['valid']) {
                $this->debug_log('DEBUG', 'Translation validation failed', array(
                    'reason' => $validation['reason'],
                    'field_type' => $field_type,
                ));
                
                // If validation failed for title, try again with even stricter prompt
                if (($field_type === 'title' || strlen($text) < 300) && !isset($response['retry_attempted'])) {
                    $this->debug_log('DEBUG', 'Retrying with ultra-strict prompt', array(
                        'field_type' => $field_type,
                    ));
                    return $this->translate_with_ultra_strict_prompt($text, $source_lang, $target_lang, $job_id, $field_type);
                }
                
                // Log warning but still return the translation (user can review)
                $this->debug_log('DEBUG', 'Returning potentially invalid translation for review', array(
                    'field_type' => $field_type,
                ));
            }

            $brand_source = ($plaintext_structure_source !== null) ? $plaintext_structure_source : $source_original;
            $translation = $this->strip_prompt_brand_leak($translation, $brand_source);
            
            return array(
                'success' => true,
                'translation' => $translation
            );
        } else {
            return array(
                'success' => false,
                'message' => $response['message']
            );
        }
    }
    
    /**
     * Check if content contains HTML tags
     * Returns true if content has HTML structure (tags, attributes, etc.)
     */
    private function is_html_content($text) {
        if (empty($text) || !is_string($text)) {
            return false;
        }
        
        // Check for HTML tags (opening and closing tags)
        // Look for common HTML patterns: <tag>, </tag>, <tag attr="value">, etc.
        $html_patterns = array(
            '/<[a-z][a-z0-9]*\s+[^>]*>/i',           // Opening tags with attributes
            '/<[a-z][a-z0-9]*>/i',                    // Simple opening tags
            '/<\/[a-z][a-z0-9]*>/i',                  // Closing tags
            '/<[a-z][a-z0-9]*\s*\/>/i',              // Self-closing tags
            '/style\s*=\s*["\'][^"\']*["\']/i',       // Style attributes
            '/class\s*=\s*["\'][^"\']*["\']/i',       // Class attributes
        );
        
        foreach ($html_patterns as $pattern) {
            if (preg_match($pattern, $text)) {
                return true;
            }
        }
        
        // Also check if content has multiple HTML-like structures
        // If we find at least 2 HTML tags, it's likely HTML content
        $tag_count = preg_match_all('/<[^>]+>/', $text);
        if ($tag_count >= 2) {
            return true;
        }
        
        return false;
    }
    
    /**
     * FULL HTML PROTECTION - Replaces ALL HTML tags with simple numbered markers
     * AI only sees plain text with [[X]] markers that it cannot modify
     * This prevents ANY HTML corruption
     */
    private function protect_html_structure($text) {
        $placeholders = array();
        $counter = 0;
        
        // Step 1: Protect HTML comments first (they can contain < >)
        $text = preg_replace_callback('/<!--[\s\S]*?-->/', function($match) use (&$placeholders, &$counter) {
            $placeholder = '[[' . $counter . ']]';
            $placeholders[$placeholder] = $match[0];
            $counter++;
            return $placeholder;
        }, $text);
        
        // Step 2: Protect ALL HTML tags (opening, closing, self-closing)
        // This regex matches any HTML tag
        $text = preg_replace_callback('/<\/?[a-z][a-z0-9]*(?:\s+[^>]*)?(?:\/)?>/i', function($match) use (&$placeholders, &$counter) {
            $placeholder = '[[' . $counter . ']]';
            $placeholders[$placeholder] = $match[0];
            $counter++;
            return $placeholder;
        }, $text);
        
        // Step 3: Protect any remaining angle brackets that might be in attributes
        $text = preg_replace_callback('/<[^>]+>/', function($match) use (&$placeholders, &$counter) {
            $placeholder = '[[' . $counter . ']]';
            $placeholders[$placeholder] = $match[0];
            $counter++;
            return $placeholder;
        }, $text);
        
        $this->debug_log('DEBUG', 'Protected HTML elements (full protection)', array(
            'count' => (int) $counter,
        ));
        
        return array(
            'text' => $text,
            'placeholders' => $placeholders
        );
    }
    
    /**
     * Restore HTML tags from placeholders
     * Simple and robust - matches new [[X]] format
     */
    private function restore_html_structure($text, $placeholders) {
        if (empty($placeholders)) {
            return $text;
        }
        
        $restored_count = 0;
        $missing = array();
        
        // First pass: exact matches
        foreach ($placeholders as $placeholder => $original) {
            if (strpos($text, $placeholder) !== false) {
                $text = str_replace($placeholder, $original, $text);
                $restored_count++;
            } else {
                $missing[$placeholder] = $original;
            }
        }
        
        // Second pass: try variations for missing placeholders
        if (!empty($missing)) {
            foreach ($missing as $placeholder => $original) {
                // Extract number from [[X]] format
                if (preg_match('/\[\[(\d+)\]\]/', $placeholder, $m)) {
                    $num = $m[1];
                    // Try common AI modifications
                    $variations = array(
                        '[[ ' . $num . ' ]]',
                        '[ [' . $num . '] ]',
                        '[[' . $num . ' ]]',
                        '[[ ' . $num . ']]',
                        '(' . $num . ')',
                        '[' . $num . ']',
                        '{{' . $num . '}}',
                    );
                    foreach ($variations as $v) {
                        if (strpos($text, $v) !== false) {
                            $text = str_replace($v, $original, $text);
                            $restored_count++;
                            break;
                        }
                    }
                }
            }
        }
        
        // Third pass: Clean up
        $text = $this->fix_broken_html($text);
        
        // Log results
        $total = count($placeholders);
        if ($restored_count < $total) {
            $this->debug_log('DEBUG', 'Restored only some HTML elements', array(
                'restored' => (int) $restored_count,
                'total' => (int) $total,
            ));
        } else {
            $this->debug_log('DEBUG', 'Restored all HTML elements', array(
                'restored' => (int) $restored_count,
                'total' => (int) $total,
            ));
        }
        
        return $text;
    }
    
    /**
     * Remove AI commentary from translation output
     * v3.2.2: Focused only on removing commentary, NOT modifying HTML
     */
    private function remove_ai_commentary($text) {
        // Remove markdown code fences (AI sometimes adds these)
        $text = preg_replace('/^```\w*\s*/m', '', $text);
        $text = preg_replace('/\s*```\s*$/m', '', $text);
        
        // Remove code-fence markers that ended up inside HTML paragraphs, e.g.:
        // <p>”`html <!-- ... --> </p>
        // or <p>```html</p>
        // Keep the rest of the HTML (e.g. comments/tags) intact.
        $quote_chars = "\"'\\x{201C}\\x{201D}";

        // Strip an opening fence-like prefix inside <p> while preserving remaining content.
        $text = preg_replace(
            '/(<p\\b[^>]*>\\s*(?:&nbsp;\\s*)*(?:[' . $quote_chars . ']\\s*)*)`{1,3}\\s*[a-z0-9_-]{1,20}\\s+/iu',
            '$1',
            $text
        );

        // Remove paragraphs that contain only fence markers (with optional quotes/spaces).
        $text = preg_replace(
            '/<p\\b[^>]*>\\s*(?:&nbsp;\\s*)*(?:[' . $quote_chars . ']\\s*)*`{1,3}\\s*[a-z0-9_-]{0,20}\\s*(?:&nbsp;\\s*)*<\\/p>/iu',
            '',
            $text
        );

        // Remove AI commentary patterns (text BEFORE or AFTER the translation)
        $commentary_patterns = array(
            // Persian
            '/^.*\x{0627}\x{06CC}\x{0646}\x{0020}\x{0628}\x{062E}\x{0634}.*\x{062A}\x{0631}\x{062C}\x{0645}\x{0647}.*\n?/mu',
            '/^.*\x{0627}\x{06CC}\x{0646}\x{0020}\x{0642}\x{0633}\x{0645}\x{062A}.*\x{062A}\x{0631}\x{062C}\x{0645}\x{0647}.*\n?/mu',
            '/^.*\x{0646}\x{06CC}\x{0627}\x{0632}\x{06CC}\x{0020}\x{0628}\x{0647}\x{0020}\x{062A}\x{0631}\x{062C}\x{0645}\x{0647}.*\n?/mu',
            '/^.*\x{062A}\x{0648}\x{062C}\x{0647}\x{003A}.*\n?/mu',
            '/\n?.*\x{062F}\x{0631}\x{0020}\x{0635}\x{0648}\x{0631}\x{062A}\x{0020}\x{0646}\x{06CC}\x{0627}\x{0632}.*$/mu',
            '/\n?.*\x{0637}\x{0628}\x{0642}\x{0020}\x{062F}\x{0633}\x{062A}\x{0648}\x{0631}\x{0627}\x{0644}\x{0639}\x{0645}\x{0644}.*$/mu',
            // Arabic
            '/^.*\x{0647}\x{0630}\x{0627}\x{0020}\x{0627}\x{0644}\x{0642}\x{0633}\x{0645}.*\x{062A}\x{0631}\x{062C}\x{0645}\x{0629}.*\n?/mu',
            '/^.*\x{0644}\x{0627}\x{0020}\x{064A}\x{062D}\x{062A}\x{0627}\x{062C}.*\x{062A}\x{0631}\x{062C}\x{0645}\x{0629}.*\n?/mu',
            // Japanese
            '/^.*以下.*日本語訳.*[:：]\s*/mu',
            '/^.*この部分.*翻訳.*\n?/mu',
            // English
            '/^.*Here is the translation.*[:：]\s*/imu',
            '/^.*This section.*translation.*\n?/imu',
            '/^.*Note:.*\n?/imu',
            // Dashes/separators at start or end
            '/^[-—–]{2,}.*\n?/mu',
            '/\n?.*[-—–]{2,}$/mu',
        );
        
        foreach ($commentary_patterns as $pattern) {
            $text = preg_replace($pattern, '', $text);
        }

        // Remove quote-only noise that some models insert around HTML blocks.
        // This commonly shows up as a standalone line like """ or as <p>"""</p> after wpautop.
        // We intentionally only remove lines/paragraphs that contain ONLY quotes (no letters/numbers).
        // 1) Remove paragraphs that contain only quotes (incl. smart quotes) and whitespace.
        $text = preg_replace(
            '/<p\\b[^>]*>\\s*(?:&nbsp;\\s*)*(?:[' . $quote_chars . ']\\s*){2,}(?:&nbsp;\\s*)*<\\/p>/iu',
            '',
            $text
        );

        // 2) Remove standalone quote-only lines (keeps surrounding HTML intact).
        $text = preg_replace(
            '/^\\s*(?:[' . $quote_chars . ']\\s*){2,}\\s*$/mu',
            '',
            $text
        );

        // 3) Remove fence/comment noise that wraps content in empty paragraphs
        // Example: <p>“` <!-- ... --></p> or <p>`</p>
        $text = preg_replace(
            '/<p\\b[^>]*>\\s*(?:[' . $quote_chars . '`]\\s*)+(?:<!--.*?-->)*\\s*<\\/p>/isu',
            '',
            $text
        );

        // 4) Drop standalone lines that are only backticks
        $text = preg_replace('/^\\s*`{1,3}\\s*$/mu', '', $text);
        
        // =====================================================
        // NASA-GRADE HTML CLEANUP: Remove empty/broken p tags
        // These break flex layouts and card structures!
        // =====================================================
        
        // 5) Remove completely empty <p></p> tags (run multiple times for nested)
        for ($i = 0; $i < 3; $i++) {
            $text = preg_replace('/<p\\b[^>]*>\\s*<\\/p>/iu', '', $text);
        }
        
        // 6) Remove <p> tags that contain ONLY HTML comments
        // Example: <p> <!-- Card 2 --> </p>
        $text = preg_replace('/<p\\b[^>]*>\\s*(?:<!--[^>]*-->\\s*)+<\\/p>/iu', '', $text);
        
        // 7) Remove <p> tags that contain only &nbsp; or whitespace
        $text = preg_replace('/<p\\b[^>]*>(?:\\s|&nbsp;|&#160;)*<\\/p>/iu', '', $text);
        
        // 8) Remove <p> tags that AI incorrectly added around content
        // Pattern: </h4><p> or </h3><p> (paragraph right after heading is usually wrong)
        // Only if the p tag was added by AI (not in original)
        
        // 9) Clean up multiple consecutive newlines
        $text = preg_replace('/\\n{3,}/', "\n\n", $text);
        
        // 10) Remove <p> tags between flex children
        // Pattern: </div><p></p><div or </div><p><!--...--></p><div
        $text = preg_replace('/<\\/div>\\s*<p\\b[^>]*>\\s*(?:<!--[^>]*-->)?\\s*<\\/p>\\s*<div/iu', '</div><div', $text);
        
        // 11) Remove empty <div></div> or <div><div></div></div> that AI might add
        for ($i = 0; $i < 3; $i++) {
            $text = preg_replace('/<div>\\s*<\\/div>/iu', '', $text);
            $text = preg_replace('/<div>\\s*<div>\\s*<\\/div>\\s*<\\/div>/iu', '', $text);
        }
        
        // 12) Fix broken closing: </div><p></p></div> → </div></div>
        $text = preg_replace('/<\\/div>\\s*<p\\b[^>]*>\\s*<\\/p>\\s*<\\/div>/iu', '</div></div>', $text);
        
        // 13) Remove <p> wrapping HTML comments at end
        $text = preg_replace('/<p>\\s*<!--[^>]*-->\\s*<\\/p>\\s*<\\/div>/iu', '</div>', $text);
        
        // 14) FINAL NASA-GRADE CLEANUP: Remove any paragraph that was inserted into a clean flex layout
        // Look for: </div><p>...</p><div
        $text = preg_replace('/<\\/div>\\s*<p\\b[^>]*>(.*?)<\\/p>\\s*<div/isu', '</div>$1<div', $text);
        
        // 15) Remove AI comments that might have escaped placeholders
        $text = preg_replace('/^Here is the translation.*?:\s*/imu', '', $text);
        
        return trim($text);
    }
    
    /**
     * Fix common HTML issues that AI might introduce
     * DEPRECATED in v3.2.2 - now using remove_ai_commentary instead
     */
    private function fix_broken_html($text) {
        return $this->remove_ai_commentary($text);
    }
    
    /**
     * Clean PHP code and code snippets from text
     * Removes code blocks, PHP tags, and code patterns that shouldn't be in names/titles
     * NOTE: This should NOT be used for HTML content - use normalize_newlines() instead
     */
    private function clean_code_from_text($text) {
        if (empty($text)) {
            return $text;
        }
        
        $original_text = $text;
        
        // Pattern -1: Remove "original → translated" format from AI response
        // AI sometimes returns: "original text → translated text" - we only want the translated part
        if (preg_match('/^(.+?)\s*→\s*(.+)$/u', trim($text), $matches)) {
            // Check if right side looks like a valid translation (has some text)
            $right_side = trim($matches[2]);
            if (mb_strlen($right_side) >= 1) {
                $text = $right_side;
                $this->debug_log('DEBUG', 'Cleaned arrow format', array(
                    'left' => substr($matches[1], 0, 100),
                    'right' => substr($right_side, 0, 100),
                ));
            }
        }
        
        // Pattern 0: First normalize all escape sequences using existing function
        $text = $this->normalize_newlines($text);
        
        // Pattern 0.5: Remove excessive backslashes (\\\\\\\\\\\\\\\\\\\\\\\\\\\\\\\\ → empty)
        // This handles cases where backslashes were escaped multiple times
        $text = preg_replace('/\\\\{10,}/', '', $text);
        
        // Pattern 0.6: If text starts with escape sequences or is mostly escape sequences, extract real content
        // Check if first 50 chars are mostly escape sequences or backslashes
        $first_50 = mb_substr($text, 0, 50, 'UTF-8');
        $backslash_count = substr_count($first_50, '\\');
        if ($backslash_count > 20) {
            // Text starts with many escape sequences, try to find actual content
            // Look for first meaningful word (at least 3 letters)
            if (preg_match('/[a-zA-Z]{3,}/', $text, $matches, PREG_OFFSET_CAPTURE)) {
                $start_pos = $matches[0][1];
                $text = mb_substr($text, $start_pos, null, 'UTF-8');
            }
        }
        
        // Pattern 1: Remove markdown code blocks (```php ... ```)
        $text = preg_replace('/```[\w]*\s*.*?```/s', '', $text);
        
        // Pattern 2: Remove PHP opening/closing tags
        $text = preg_replace('/<\?php\s*.*?\?>/s', '', $text);
        $text = preg_replace('/\?>/', '', $text);
        
        // Pattern 3: Remove common code patterns
        $code_patterns = array(
            '/function\s+\w+\s*\([^)]*\)\s*\{[^}]*\}/s',  // function definitions
            '/add_action\s*\([^)]*\)/i',                  // WordPress hooks
            '/add_filter\s*\([^)]*\)/i',                   // WordPress filters
            '/\$[a-zA-Z_][a-zA-Z0-9_]*\s*=/',              // Variable assignments
            '/return\s+[^;]+;/',                           // Return statements
            '/echo\s+[^;]+;/',                             // Echo statements
            '/print\s+[^;]+;/',                            // Print statements
        );
        
        foreach ($code_patterns as $pattern) {
            $text = preg_replace($pattern, '', $text);
        }
        
        // Pattern 4: Remove lines that look like code (containing common code keywords)
        $lines = explode("\n", $text);
        $cleaned_lines = array();
        $code_keywords = array('function', 'class', 'namespace', 'use ', 'require', 'include', 'if (', 'foreach', 'while (', 'for (');
        
        foreach ($lines as $line) {
            $line_trimmed = trim($line);
            $is_code_line = false;
            
            // Check if line contains code keywords
            foreach ($code_keywords as $keyword) {
                if (stripos($line_trimmed, $keyword) !== false && strlen($line_trimmed) > 20) {
                    $is_code_line = true;
                    break;
                }
            }
            
            // Check if line looks like code (has brackets, semicolons, etc.)
            if (!$is_code_line && preg_match('/[{}();=]+/', $line_trimmed) && strlen($line_trimmed) > 30) {
                // Might be code, but check if it's also readable text
                if (!preg_match('/[a-zA-Z]{4,}/', $line_trimmed)) {
                    $is_code_line = true;
                }
            }
            
            if (!$is_code_line && !empty($line_trimmed)) {
                $cleaned_lines[] = $line;
            }
        }
        
        $text = implode("\n", $cleaned_lines);
        
        // Pattern 5: Remove duplicate words (e.g., "Utility Utility" → "Utility")
        // This works for both English and other languages (Arabic, Persian, etc.)
        $words = preg_split('/\s+/u', $text); // 'u' flag for Unicode support
        $unique_words = array();
        $last_word = '';
        
        foreach ($words as $word) {
            $word_trimmed = trim($word);
            if (!empty($word_trimmed)) {
                // Normalize for comparison (case-insensitive, remove special chars)
                $normalized_word = mb_strtolower($word_trimmed, 'UTF-8');
                $normalized_word = preg_replace('/[^\p{L}\p{N}]/u', '', $normalized_word); // Remove non-letters/numbers
                $normalized_last = mb_strtolower($last_word, 'UTF-8');
                $normalized_last = preg_replace('/[^\p{L}\p{N}]/u', '', $normalized_last);
                
                // Only add if different from last word (after normalization)
                if ($normalized_word !== $normalized_last) {
                    $unique_words[] = $word_trimmed;
                    $last_word = $word_trimmed;
                }
            }
        }
        
        $text = implode(' ', $unique_words);
        
        // Pattern 5.5: If text is very long and starts with escape sequences, it's likely corrupted
        // Extract first meaningful sentence or first 100 chars
        if (strlen($text) > 200 && preg_match('/^[\\\s\r\n]+/', $text)) {
            // Text starts with escape sequences or whitespace, find first real content
            $text = preg_replace('/^[\\\s\r\n]+/', '', $text);
            // If still long, take first sentence
            if (strlen($text) > 200) {
                $first_sentence = preg_split('/[.!?]+/', $text, 2);
                if (!empty($first_sentence[0]) && strlen($first_sentence[0]) > 10) {
                    $text = trim($first_sentence[0]);
                } else {
                    $text = mb_substr($text, 0, 100, 'UTF-8');
                    $text = preg_replace('/\s+\S*$/', '', $text);
                }
            }
        }
        
        // Pattern 6: Remove long descriptive content (likely AI explanations, not titles)
        // If text is very long (>200 chars) and contains explanation patterns, extract first sentence
        if (strlen($text) > 200) {
            // Check if it looks like a description/explanation (multiple languages)
            $is_description = preg_match('/(is een|is a|is an|biedt|offers|provides|features|kenmerken|belangrijkste|uitgebreide|comprehensive|powerful|advanced|complete|plugin|tool|solution|designed to|helps you|allows you|enables you|monitoring|tracking|detect|security|beveiliging|activiteiten|systeemwijzigingen)/i', $text);
            
            if ($is_description) {
                // Extract first sentence (up to first period, exclamation, or question mark)
                $first_sentence = preg_split('/[.!?]+/', $text, 2);
                if (!empty($first_sentence[0])) {
                    $text = trim($first_sentence[0]);
                    // If first sentence is still too long (>100 chars), take first 80 chars
                    if (strlen($text) > 100) {
                        $text = mb_substr($text, 0, 80, 'UTF-8');
                        // Remove partial words at the end
                        $text = preg_replace('/\s+\S*$/', '', $text);
                    }
                } else {
                    // No sentence delimiter found, take first 80 chars
                    $text = mb_substr($text, 0, 80, 'UTF-8');
                    $text = preg_replace('/\s+\S*$/', '', $text);
                }
            } else {
                // Not a description, but still long - take first 100 chars
                $text = mb_substr($text, 0, 100, 'UTF-8');
                $text = preg_replace('/\s+\S*$/', '', $text);
            }
        }
        
        // Pattern 7: Remove markdown formatting (###, **, etc.)
        $text = preg_replace('/#{1,6}\s*/', '', $text); // Headers
        $text = preg_replace('/\*\*([^*]+)\*\*/', '$1', $text); // Bold
        $text = preg_replace('/\*([^*]+)\*/', '$1', $text); // Italic
        $text = preg_replace('/-+\s*/', '', $text); // List markers
        
        // Pattern 8: Remove extra whitespace and clean up
        $text = preg_replace('/\s+/', ' ', $text);
        $text = trim($text);
        
        // If cleaning removed everything, return original (better than empty)
        if (empty($text) && !empty($original_text)) {
            $this->debug_log('DEBUG', 'Cleaning removed all text, keeping original');
            return $original_text;
        }
        
        // Log if significant cleaning occurred
        if ($text !== $original_text) {
            $this->debug_log('DEBUG', 'Cleaned code from text', array(
                'original' => substr($original_text, 0, 200),
                'cleaned' => substr($text, 0, 200),
            ));
        }
        
        return $text;
    }
    
    /**
     * Validate translation output
     * Detects if AI generated explanatory content instead of translating
     */
    private function validate_translation($original, $translation, $source_lang, $target_lang, $field_type = null) {
        $is_title = ($field_type === 'title' || $field_type === 'name' || $field_type === 'post_title');
        $original_length = strlen($original);
        $translation_length = strlen($translation);
        
        // Check 0: For titles, if translation is very long (>200 chars), it's likely a description
        if ($is_title && $translation_length > 200) {
            return array(
                'valid' => false,
                'reason' => 'Translation is too long for a title (likely a full description)'
            );
        }
        
        // Check 1: Translation should not be excessively longer than original (more than 3x for titles)
        if ($is_title && $translation_length > ($original_length * 3)) {
            return array(
                'valid' => false,
                'reason' => 'Translation is too long for a title (possible explanation instead of translation)'
            );
        }
        
        // Check 2: For titles, translation should not be more than 5x longer
        if ($translation_length > ($original_length * 5)) {
            return array(
                'valid' => false,
                'reason' => 'Translation is excessively longer than original'
            );
        }
        
        // Check 3: For titles with RTL target (Persian, Arabic, Hebrew), check for RTL characters
        $rtl_languages = array('fa', 'ar', 'he', 'ur');
        if ($is_title && in_array($target_lang, $rtl_languages)) {
            // Check if translation contains RTL characters
            if (!preg_match('/[\x{0600}-\x{06FF}\x{0750}-\x{077F}\x{08A0}-\x{08FF}\x{FB50}-\x{FDFF}\x{FE70}-\x{FEFF}\x{0590}-\x{05FF}]/u', $translation)) {
                return array(
                    'valid' => false,
                    'reason' => 'Translation to RTL language does not contain RTL characters'
                );
            }
        }
        
        // Check 4: Detect common AI explanation patterns (multiple languages)
        $explanation_patterns = array(
            '/^(Here is|Here\'s|This is|The following|Below is)/i',
            '/^(Translation:|Translated text:|Result:)/i',
            '/is (een|a|an) (uitgebreide|comprehensive|powerful|advanced|complete) (WordPress )?(plugin|tool|solution|activiteitenlogboekplugin)/i',
            '/(designed to|helps you|allows you to|enables you to|biedt|offers|provides)/i',
            '/(Key Features|Belangrijkste kenmerken|Kenmerken|Features):/i',
            '/\*\*[A-Z][^*]+\*\*:/i', // Bold headers like **Feature**: 
            '/(monitoring|tracking|detect|security|beveiliging|activiteiten|systeemwijzigingen|waarschuwingen)/i',
            '/\d+\s+(items|features|kenmerken)/i', // "5 features" patterns
        );
        
        foreach ($explanation_patterns as $pattern) {
            if (preg_match($pattern, $translation)) {
                return array(
                    'valid' => false,
                    'reason' => 'Translation contains AI explanation patterns'
                );
            }
        }
        
        return array('valid' => true, 'reason' => '');
    }
    
    /**
     * Ultra-strict translation for titles that failed validation
     */
    private function translate_with_ultra_strict_prompt($text, $source_lang, $target_lang, $job_id = null, $field_type = null) {
        $source_lang_name = $this->get_language_name($source_lang);
        $target_lang_name = $this->get_language_name($target_lang);
        
        $is_html = $this->is_html_content($text);
        
        $ultra_strict_prompt = "{$source_lang_name} -> {$target_lang_name}

OUTPUT = Translation ONLY. Nothing else.
FORBIDDEN: explanations, descriptions, notes, markdown, commentary.
Length: Similar to input (max 2x).
Keep proper nouns from the source unchanged. Do not add any names, brands, or extra words that are not in the source.";
        
        if ($is_html) {
            $ultra_strict_prompt .= "\nHTML: Keep ALL tags exactly. Translate only text.";
        }
        
        $instruction_type = $this->get_instruction_type_from_field($field_type);
        $custom_instructions = $this->get_custom_instructions($instruction_type, $source_lang, $target_lang);
        if (!empty($custom_instructions)) {
            $ultra_strict_prompt .= "\n" . $custom_instructions;
        }
        
        $ultra_strict_prompt .= "\n\nTRANSLATE:";
        
        $this->debug_log('DEBUG', 'Ultra-strict translation attempt');
        
        $request_data = $this->prepare_request_data($ultra_strict_prompt, $text);
        $response = $this->make_ai_request($request_data, $job_id, $source_lang, $target_lang);
        $response['retry_attempted'] = true;
        
        if ($response['success']) {
            // Critical: Clean code from ultra-strict translation result
            // Only apply aggressive cleaning for non-HTML content
            $is_seo_title = false;
            if (class_exists('Lumo_AITR_Lite_SEO_Meta') && Lumo_AITR_Lite_SEO_Meta::is_seo_field($field_type)) {
                $seo_key = Lumo_AITR_Lite_SEO_Meta::field_type_to_meta_key($field_type);
                if ($seo_key === '') {
                    $seo_key = (string) $field_type;
                }
                $is_seo_title = Lumo_AITR_Lite_SEO_Meta::is_primary_title_key($seo_key)
                    || (bool) preg_match('/(?:title|focuskw|focus_keyword|bctitle)$/i', $seo_key);
            }

            if ($is_html) {
                // For HTML content, only normalize escape sequences, preserve structure
                $translation = $this->normalize_html_escape_sequences($response['data']);
            } elseif ($is_seo_title || $field_type === 'title' || $field_type === 'post_title' || $field_type === 'name') {
                // Titles / SEO titles: never run clean_code_from_text (too destructive).
                $translation = $this->collapse_whitespace_single_line($response['data']);
                if (preg_match('/^.+?\s*→\s*(.+)$/u', $translation, $m)) {
                    $translation = trim($m[1]);
                }
            } else {
                // For non-HTML content, apply full cleaning
                $translation = $this->clean_code_from_text($response['data']);
            }

            $translation = $this->strip_prompt_brand_leak($translation, $text);
            
            return array(
                'success' => true,
                'translation' => $translation
            );
        }
        
        return array(
            'success' => false,
            'message' => $response['message']
        );
    }
    
    /**
     * Translate large content by splitting into manageable chunks
     * This ensures all content is translated, not just the first portion
     */
    private function translate_large_content($text, $source_lang, $target_lang, $job_id, $prompt) {
        
        $this->debug_log('DEBUG', 'Chunking mode activated', array(
            'input_size' => (int) strlen($text),
            'chunk_size_limit' => (int) $this->max_content_length,
            'chunk_delay_seconds' => (float) $this->chunk_delay,
        ));
        
        // Split content intelligently at HTML boundaries or paragraph breaks
        $chunks = $this->split_content_intelligently($text, $this->max_content_length);
        
        $this->debug_log('DEBUG', 'Split into chunks for translation', array(
            'chunks' => count($chunks),
        ));
        
        $translated_chunks = array();
        $chunk_number = 1;
        $start_time = time();
        $failed_chunks = array();
        
        foreach ($chunks as $chunk) {
            // NASA-GRADE: No transient heartbeat needed - database timestamp is the heartbeat
            try {
            $this->debug_log('DEBUG', 'Translating chunk', array(
                'chunk_number' => (int) $chunk_number,
                'total_chunks' => count($chunks),
                'length' => (int) strlen($chunk),
            ));
            
            // Prepare API request for this chunk
            $request_data = $this->prepare_request_data($prompt, $chunk);
            
                // Make API request with individual chunk retry (max 3 attempts per chunk)
            $chunk_start = microtime(true);
                $response = null;
                $last_error = '';
                
                for ($attempt = 1; $attempt <= 3; $attempt++) {
            $response = $this->make_ai_request($request_data, $job_id, $source_lang, $target_lang);
            
            if ($response['success']) {
                        break; // Success, exit retry loop
                    }
                    
                    $last_error = $response['message'];
                    
                    if ($attempt < 3) {
                        $this->debug_log('DEBUG', 'Chunk attempt failed; retrying', array(
                            'chunk_number' => (int) $chunk_number,
                            'attempt' => (int) $attempt,
                            'error' => $last_error,
                            'retry_in_seconds' => 3,
                        ));
                        sleep(3);
                    }
                }
                
                $chunk_time = microtime(true) - $chunk_start;
                
                if ($response && $response['success']) {
                $translated_chunks[] = $this->strip_prompt_brand_leak($response['data'], $chunk);
                $this->debug_log('DEBUG', 'Chunk translated successfully', array(
                    'chunk_number' => (int) $chunk_number,
                    'seconds' => (float) $chunk_time,
                    'input_chars' => (int) strlen($chunk),
                    'output_chars' => (int) strlen($response['data']),
                ));
            } else {
                    // Log failed chunk but CONTINUE processing other chunks
                    $error_msg = sprintf('Chunk %d failed after 3 attempts: %s', $chunk_number, $last_error);
                    $this->debug_log('DEBUG', $error_msg);
                    $failed_chunks[] = $chunk_number;
                    
                    // Add placeholder to maintain structure
                    $translated_chunks[] = '<!-- TRANSLATION FAILED FOR CHUNK ' . $chunk_number . ' -->';
                }
                
            } catch (Exception $e) {
                $this->debug_log('ERROR', 'Exception in chunk', array(
                    'chunk_number' => (int) $chunk_number,
                    'message' => $e->getMessage(),
                ));
                $failed_chunks[] = $chunk_number;
                $translated_chunks[] = '<!-- EXCEPTION IN CHUNK ' . $chunk_number . ': ' . $e->getMessage() . ' -->';
            }
            
            $chunk_number++;
            
            // Add delay between chunks to avoid rate limiting
            if ($chunk_number <= count($chunks) && $this->chunk_delay > 0) {
                $this->debug_log('DEBUG', 'Waiting before next chunk', array(
                    'seconds' => (float) $this->chunk_delay,
                ));
                usleep($this->chunk_delay * 1000000); // Convert seconds to microseconds
            }
        }
        
        // Combine all translated chunks
        $full_translation = implode('', $translated_chunks);
        $total_time = time() - $start_time;
        
        $successful_chunks = count($chunks) - count($failed_chunks);
        
        if (count($failed_chunks) > 0) {
            $this->debug_log('DEBUG', 'Chunking completed with errors', array(
                'failed_chunks' => $failed_chunks,
                'successful_chunks' => (int) $successful_chunks,
                'total_chunks' => count($chunks),
            ));
        } else {
            $this->debug_log('DEBUG', 'Chunking complete');
        }
        
        $this->debug_log('DEBUG', 'Chunking stats', array(
            'input_chars' => (int) strlen($text),
            'output_chars' => (int) strlen($full_translation),
            'seconds' => (int) $total_time,
            'total_chunks' => count($chunks),
            'successful_chunks' => (int) $successful_chunks,
            'failed_chunks' => count($failed_chunks),
            'avg_seconds_per_chunk' => count($chunks) > 0 ? round($total_time / count($chunks), 2) : null,
        ));
        
        // Return success if at least 70% of chunks were translated
        if ($successful_chunks / count($chunks) >= 0.7) {
            $message = count($failed_chunks) > 0 
                ? 'Translation completed with ' . count($failed_chunks) . ' failed chunks' 
                : 'Translation completed successfully';
        
        return array(
            'success' => true,
                'translation' => $full_translation,
                'message' => $message,
                'stats' => array(
                    'total_chunks' => count($chunks),
                    'successful_chunks' => $successful_chunks,
                    'failed_chunks' => count($failed_chunks)
                )
            );
        } else {
            return array(
                'success' => false,
                'message' => 'Translation failed: Too many chunks failed (' . count($failed_chunks) . '/' . count($chunks) . ')'
            );
        }
    }
    
    /**
     * Translate large content with RESUME SYSTEM
     * This method can resume from where it left off if timeout occurs
     * 
     * @param string $text Content to translate
     * @param string $source_lang Source language
     * @param string $target_lang Target language  
     * @param int $job_id WPML job ID
     * @param int $queue_id Queue item ID
     * @param string $field_type Field type (e.g., 'body', 'title')
     * @param string $prompt Translation prompt
     * @return array Translation result with success/failure status
     */
    /**
     * NASA-GRADE v14.2: XML-based HTML Translation with RESUME support
     * Saves progress after each batch so PHP timeout doesn't lose work
     */
    private function translate_html_content($html, $source_lang, $target_lang, $job_id, $queue_id = null, $field_type = null) {
        global $wpdb;
        
        // Promote &nbsp; entities to real HTML elements so the text
        // extractor treats them as structural boundaries (paragraph
        // separators) rather than translatable text.  Restored later.
        $has_nbsp = (stripos($html, '&nbsp;') !== false);
        if ($has_nbsp) {
            $html = str_ireplace('&nbsp;', '<lumo-nbsp/>', $html);
        }

        // Step 1: Extract all text segments from HTML
        $text_segments = array();
        $segment_ws = array(); // preserve leading/trailing whitespace around inline tags
        $segment_id = 0;
        
        $extract_segment = function($text) use (&$text_segments, &$segment_ws, &$segment_id) {
            if (strlen(trim($text)) < 2) {
                return $text;
            }
            $leading = '';
            $trailing = '';
            if (preg_match('/^(\s+)/', $text, $lm)) $leading = $lm[1];
            if (preg_match('/(\s+)$/', $text, $tm)) $trailing = $tm[1];
            $placeholder = "{{TX{$segment_id}}}";
            $text_segments[$segment_id] = trim($text);
            $segment_ws[$segment_id] = array($leading, $trailing);
            $segment_id++;
            return $placeholder;
        };

        $protected_html = preg_replace_callback(
            '/(?<=>)([^<]+)(?=<)/s',
            function($matches) use ($extract_segment) {
                return $extract_segment($matches[1]);
            },
            $html
        );

        // Leading text: content before the very first HTML tag
        $protected_html = preg_replace_callback(
            '/^([^<]+)/s',
            function($matches) use ($extract_segment) {
                return $extract_segment($matches[1]);
            },
            $protected_html
        );

        // Trailing text: content after the very last HTML tag
        $protected_html = preg_replace_callback(
            '/(?<=>)([^<]+)$/s',
            function($matches) use ($extract_segment) {
                return $extract_segment($matches[1]);
            },
            $protected_html
        );
        
        if (empty($text_segments)) {
            return array('success' => true, 'translation' => $html);
        }
        
        $total_segments = count($text_segments);
        $html_chunk_type = '_html_' . ($field_type ?: 'body');
        $chunks_table = $wpdb->prefix . 'lumo_ai_translator_chunks';
        
        // Step 2: Load completed batches from DB (survives restarts, no transient expiry)
        $translations = array();
        $completed_batch_nums = array();
        
        if ($queue_id) {
            // Clean up legacy transient
            delete_transient('lumo_html_progress_' . $queue_id);

            $saved_chunks = $wpdb->get_results($wpdb->prepare(
                "SELECT chunk_number, translated_content FROM $chunks_table
                 WHERE queue_id = %d AND field_type = %s AND status = 'completed'
                 ORDER BY chunk_number ASC",
                $queue_id, $html_chunk_type
            ));
            
            foreach ($saved_chunks as $chunk) {
                $completed_batch_nums[] = (int) $chunk->chunk_number;
                $batch_trans = json_decode($chunk->translated_content, true);
                if (is_array($batch_trans)) {
                    $translations = $translations + $batch_trans;
                }
            }
            
            if (!empty($completed_batch_nums)) {
                $this->debug_log('DEBUG', 'HTML resume: loaded completed batches from DB', array(
                    'queue_id' => (int) $queue_id,
                    'completed_batches' => count($completed_batch_nums),
                    'translated_segments' => count($translations),
                ));
            }
        }
        
        // Step 3: BATCH translation (25 per batch, RESUMABLE with time-based limit)
        $batch_size = 25;
        $batches = array_chunk($text_segments, $batch_size, true);
        $total_batches = count($batches);
        $batches_processed_this_run = 0;
        $batch_start_time = time();
        $max_batch_seconds = 120;
        
        foreach ($batches as $batch_num => $batch) {
            $actual_batch = $batch_num + 1;
            
            if (in_array($actual_batch, $completed_batch_nums)) {
                continue;
            }
            
            // Time-based limit: stop if we've been running too long
            if ($batches_processed_this_run > 0 && (time() - $batch_start_time) >= $max_batch_seconds) {
                $done = count($completed_batch_nums) + $batches_processed_this_run;
                return array(
                    'success' => false,
                    'partial' => true,
                    'message' => "HTML translation in progress ({$done}/{$total_batches} batches)",
                    'progress' => array(
                        'completed' => $done,
                        'total' => $total_batches,
                        'percentage' => $total_batches > 0 ? round(($done / $total_batches) * 100) : 0
                    )
                );
            }
            
            // Build XML for this batch (protect internal line breaks so models cannot flatten them)
            $xml_input = "<translations>\n";
            foreach ($batch as $id => $text) {
                $safe_text = htmlspecialchars($this->protect_plaintext_line_breaks($text), ENT_XML1, 'UTF-8');
                $xml_input .= "<t id=\"{$id}\">{$safe_text}</t>\n";
            }
            $xml_input .= "</translations>";
            
            $prompt = $this->get_xml_translation_prompt($source_lang, $target_lang, $field_type);
            $request_data = $this->prepare_request_data($prompt, $xml_input);
            $response = $this->make_ai_request($request_data, $job_id, $source_lang, $target_lang);
            
            if ($response['success']) {
                $batch_translations = $this->parse_xml_translations($response['data'], $batch);
                foreach ($batch_translations as $tid => $tval) {
                    $orig_seg = isset($batch[$tid]) ? $batch[$tid] : (isset($text_segments[$tid]) ? $text_segments[$tid] : '');
                    $tval = $this->strip_prompt_brand_leak($tval, $orig_seg);
                    $batch_translations[$tid] = $this->restore_plaintext_line_breaks($tval, $orig_seg);
                }
                $translations = $translations + $batch_translations;
                
                // Persist this batch to the chunks table immediately
                if ($queue_id) {
                    $this->save_html_batch_to_db($queue_id, $job_id, $html_chunk_type, $actual_batch, $total_batches, $batch_translations);
                }
            }
            
            $batches_processed_this_run++;
        }
        
        // All batches complete -- clean up chunk records for this HTML field
        if ($queue_id) {
            $wpdb->delete($chunks_table, array('queue_id' => $queue_id, 'field_type' => $html_chunk_type), array('%d', '%s'));
        }
        
        // Step 4: Reassemble HTML with translated segments, restoring boundary whitespace
        $result = $protected_html;
        foreach ($text_segments as $id => $original) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- wp_strip_all_tags() also trims, which would drop the boundary whitespace that $segment_ws restores below.
            $translated = isset($translations[$id]) ? strip_tags($translations[$id]) : $original;
            $translated = $this->strip_prompt_brand_leak($translated, $original);
            $translated = $this->restore_plaintext_line_breaks($translated, $original);
            $ws = isset($segment_ws[$id]) ? $segment_ws[$id] : array('', '');
            // Keep internal newlines; only trim pure edge spaces that markers already handled.
            $result = str_replace("{{TX{$id}}}", $ws[0] . $translated . $ws[1], $result);
        }
        
        // Safety net: ensure space around inline tags when adjacent to word characters
        $result = preg_replace('/([\p{L}\p{N}])(<(?:a|strong|b|em|i|span|abbr|code|mark|small|sub|sup|u)\b)/u', '$1 $2', $result);
        $result = preg_replace('/(<\/(?:a|strong|b|em|i|span|abbr|code|mark|small|sub|sup|u)>)([\p{L}\p{N}])/u', '$1 $2', $result);
        
        // Restore &nbsp; entities that were promoted to tags before extraction
        if ($has_nbsp) {
            $result = str_replace('<lumo-nbsp/>', '&nbsp;', $result);
        }

        return array(
            'success' => true,
            'translation' => $result
        );
    }
    
    /**
     * Persist a completed HTML batch to the chunks table for durable resume
     */
    private function save_html_batch_to_db($queue_id, $job_id, $field_type, $batch_num, $total_batches, $batch_translations) {
        global $wpdb;
        $chunks_table = $wpdb->prefix . 'lumo_ai_translator_chunks';

        $existing_id = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM $chunks_table WHERE queue_id = %d AND field_type = %s AND chunk_number = %d",
            $queue_id, $field_type, $batch_num
        ));
        
        $trans_json = wp_json_encode($batch_translations, JSON_UNESCAPED_UNICODE);
        
        if ($existing_id) {
            $wpdb->update(
                $chunks_table,
                array('translated_content' => $trans_json, 'status' => 'completed'),
                array('id' => $existing_id),
                array('%s', '%s'),
                array('%d')
            );
        } else {
            $wpdb->insert($chunks_table, array(
                'queue_id' => $queue_id,
                'job_id' => $job_id,
                'field_type' => $field_type,
                'chunk_number' => $batch_num,
                'total_chunks' => $total_batches,
                'chunk_content' => '',
                'translated_content' => $trans_json,
                'status' => 'completed',
                'attempts' => 0
            ), array('%d', '%d', '%s', '%d', '%d', '%s', '%s', '%s', '%d'));
        }
        
        // Update queue heartbeat + progress
        $progress = round(($batch_num / max(1, $total_batches)) * 95);
        $wpdb->update(
            $wpdb->prefix . 'lumo_ai_translator_queue',
            array('updated_at' => current_time('mysql'), 'progress_percent' => $progress),
            array('id' => $queue_id),
            array('%s', '%d'),
            array('%d')
        );
    }
    
    /**
     * Save field translation progress for resume
     * Stores in the queue table's translated_content column (database-backed, survives transient expiry)
     */
    private function save_field_progress($cache_key, $translated_content, $last_index, $queue_id, $prompt_signature = null) {
        if (!$queue_id) {
            return;
        }

        global $wpdb;
        $partial_data = wp_json_encode(array(
            '_partial' => true,
            'fields' => $translated_content,
            'last_index' => $last_index,
            'prompt_signature' => $prompt_signature ?: $this->get_prompt_signature()
        ), JSON_UNESCAPED_UNICODE);

        $wpdb->update(
            $wpdb->prefix . 'lumo_ai_translator_queue',
            array(
                'translated_content' => $partial_data,
                'updated_at' => current_time('mysql')
            ),
            array('id' => $queue_id),
            array('%s', '%s'),
            array('%d')
        );
        
        $this->debug_log('DEBUG', 'Field progress saved to DB', array(
            'queue_id' => (int) $queue_id,
            'fields_done' => count($translated_content),
            'last_index' => $last_index,
        ));
    }
    
    /**
     * Parse XML translations from AI response
     */
    private function parse_xml_translations($ai_response, $text_segments) {
        $translations = array();
        
        $this->debug_log('DEBUG', 'XML Parse: response length=' . strlen($ai_response));
        
        // Clean response
        $ai_response = preg_replace('/```\w*\s*/i', '', $ai_response);
        $ai_response = str_replace('```', '', $ai_response);
        
        // Method 1: Parse as XML with id attribute
        if (preg_match_all('/<t\s+id=["\']?(\d+)["\']?>(.*?)<\/t>/is', $ai_response, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $id = (int)$match[1];
                $text = html_entity_decode($match[2], ENT_XML1, 'UTF-8');
                $translations[$id] = trim($text);
            }
        }
        
        // Method 2: Try simpler pattern <t0>...</t0>
        if (count($translations) < count($text_segments) * 0.5) {
            if (preg_match_all('/<t(\d+)>(.*?)<\/t\1>/is', $ai_response, $matches, PREG_SET_ORDER)) {
                foreach ($matches as $match) {
                    $id = (int)$match[1];
                    $translations[$id] = trim($match[2]);
                }
            }
        }
        
        // Method 3: Try numbered lines [0], [1], etc
        if (count($translations) < count($text_segments) * 0.5) {
            if (preg_match_all('/\[(\d+)\]\s*([^\[\n]+)/s', $ai_response, $matches, PREG_SET_ORDER)) {
                foreach ($matches as $match) {
                    $id = (int)$match[1];
                    $translations[$id] = trim($match[2]);
                }
            }
        }
        
        // Method 4: Line-by-line fallback
        if (count($translations) < count($text_segments) * 0.5) {
            $lines = preg_split('/\n+/', trim($ai_response));
            $idx = 0;
            foreach ($lines as $line) {
                $line = trim($line);
                if (preg_match('/^<\/?translations/i', $line)) continue;
                $line = preg_replace('/<\/?t[^>]*>/i', '', $line);
                $line = preg_replace('/^\[\d+\]\s*/', '', $line);
                $line = preg_replace('/^\d+[\.\)\:]?\s*/', '', $line);
                if (!empty($line) && strlen($line) > 1 && $idx < count($text_segments)) {
                    $translations[$idx] = $line;
                    $idx++;
                }
            }
        }
        
        $this->debug_log('DEBUG', 'XML Parse result', array(
            'expected' => count($text_segments),
            'got' => count($translations),
        ));
        
        return $translations;
    }
    
    /**
     * Get XML translation prompt
     */
    private function get_xml_translation_prompt($source_lang, $target_lang, $field_type = null) {
        $target_name = $this->get_language_name($target_lang);
        
        $prompt = "Translate the text inside each <t> tag to {$target_name}.

CRITICAL RULES:
1. Keep EVERY <t id=\"X\"> tag exactly as shown
2. Only translate the text INSIDE each tag
3. Do NOT skip any tags
4. Do NOT change tag IDs
5. Do NOT add extra tags or formatting
6. Preserve spacing markers exactly: [[[P]]] = paragraph break, [[[N]]] = line break. Never remove, translate, or reorder them.
7. Do not add any names, brands, URLs, or extra words that are not in the source.

INPUT:
<translations>
<t id=\"0\">Hello world [[[P]]] Next paragraph</t>
<t id=\"1\">Welcome</t>
</translations>

OUTPUT:
<translations>
<t id=\"0\">Translation of hello world [[[P]]] Translation of next paragraph</t>
<t id=\"1\">Translation of welcome</t>
</translations>

NOW TRANSLATE:";
        
        $instruction_type = $this->get_instruction_type_from_field($field_type);
        $custom_instructions = $this->get_custom_instructions($instruction_type, $source_lang, $target_lang);
        if (!empty($custom_instructions)) {
            $prompt .= "\n" . $custom_instructions;
        }
        
        return $prompt;
    }
    
    /**
     * Legacy marker system (kept for non-HTML content)
     */
    private function protect_html_tags($text) {
        $placeholders = array();
        $text = preg_replace_callback('/<[^>]+>/is', function($matches) use (&$placeholders) {
            $id = count($placeholders);
            $placeholder = "{#T{$id}#}";
            $placeholders[$placeholder] = $matches[0];
            return $placeholder;
        }, $text);
        return array($text, $placeholders);
    }
    
    /**
     * Legacy restore (kept for fallback)
     */
    private function restore_html_tags($ai_response, $placeholders) {
        if (empty($placeholders)) return $ai_response;
        
        $result = str_ireplace(array('```html', '```', '`'), '', $ai_response);
        
        foreach ($placeholders as $marker => $original_tag) {
            $pattern = preg_quote($marker, '/');
            $pattern = str_replace(array('\{', '\#', '\}'), array('\\{\\s*', '\\#\\s*', '\\s*\\}'), $pattern);
            $result = preg_replace('/' . $pattern . '/i', $original_tag, $result);
        }
        
        return trim($result);
    }
    
    /**
     * v3.7.1: XML-based HTML translation with batching
     * For large HTML content, extracts ALL text first, then translates in batches using XML
     */
    private function translate_html_dom_batched($html, $source_lang, $target_lang, $job_id, $queue_id, $field_type) {
        
        // Step 1: Extract ALL text segments from HTML
        $text_segments = array();
        $segment_ws = array();
        $segment_id = 0;
        
        $protected_html = preg_replace_callback(
            '/(?<=>)([^<]+)(?=<)/s',
            function($matches) use (&$text_segments, &$segment_ws, &$segment_id) {
                $text = $matches[1];
                if (strlen(trim($text)) < 2) {
                    return $matches[0];
                }
                $leading = '';
                $trailing = '';
                if (preg_match('/^(\s+)/', $text, $lm)) $leading = $lm[1];
                if (preg_match('/(\s+)$/', $text, $tm)) $trailing = $tm[1];
                $placeholder = "{{TX{$segment_id}}}";
                $text_segments[$segment_id] = trim($text);
                $segment_ws[$segment_id] = array($leading, $trailing);
                $segment_id++;
                return $placeholder;
            },
            $html
        );
        
        $total_segments = count($text_segments);
        
        if ($total_segments === 0) {
            return array('success' => true, 'translation' => $html);
        }
        
        $this->debug_log('DEBUG', 'XML Batched: extracted segments', array(
            'total' => $total_segments
        ));
        
        if ($this->logger) {
            $this->job_log(Lumo_AITR_Lite_Job_Logger::STEP_FETCH, 
                "Extracted {$total_segments} text segments", 
                null, 'info', 10);
        }
        
        // Step 2: Batch segments (30 per batch for XML - smaller is safer)
        $batch_size = 30;
        $translations = array();
        $batches = array_chunk($text_segments, $batch_size, true);
        $batch_num = 0;
        $total_batches = count($batches);
        
        foreach ($batches as $batch) {
            $batch_num++;
            
            // Create XML for this batch
            $xml_input = "<translations>\n";
            foreach ($batch as $id => $text) {
                $safe_text = htmlspecialchars($this->protect_plaintext_line_breaks($text), ENT_XML1, 'UTF-8');
                $xml_input .= "<t id=\"{$id}\">{$safe_text}</t>\n";
            }
            $xml_input .= "</translations>";
            
            if ($this->logger) {
                $percent = round(($batch_num / $total_batches) * 90);
                $this->job_log(Lumo_AITR_Lite_Job_Logger::STEP_TRANSLATE_CHUNK, 
                    "Batch {$batch_num}/{$total_batches} (" . count($batch) . " segments)", 
                    null, 'progress', $percent);
            }
            
            // Translate batch
            $prompt = $this->get_xml_translation_prompt($source_lang, $target_lang, $field_type);
            $request_data = $this->prepare_request_data($prompt, $xml_input);
            $response = $this->make_ai_request($request_data, $job_id, $source_lang, $target_lang);
            
            if (!$response['success']) {
                sleep(2);
                $response = $this->make_ai_request($request_data, $job_id, $source_lang, $target_lang);
                
                if (!$response['success']) {
                    foreach ($batch as $id => $text) {
                        $translations[$id] = $text;
                    }
                    continue;
                }
            }
            
            // Parse XML response
            $batch_translations = $this->parse_xml_translations($response['data'], $batch);
            foreach ($batch_translations as $tid => $tval) {
                $orig_seg = isset($batch[$tid]) ? $batch[$tid] : '';
                $tval = $this->strip_prompt_brand_leak($tval, $orig_seg);
                $batch_translations[$tid] = $this->restore_plaintext_line_breaks($tval, $orig_seg);
            }
            $translations = $translations + $batch_translations;
            
            if ($this->logger) {
                $percent = round(($batch_num / $total_batches) * 90);
                $this->job_log(Lumo_AITR_Lite_Job_Logger::STEP_TRANSLATE_CHUNK, 
                    "Batch {$batch_num}/{$total_batches} done (" . count($batch_translations) . " translated)", 
                    null, 'success', $percent);
            }
            
            if ($batch_num < $total_batches) {
                usleep(500000);
            }
        }
        
        $this->debug_log('DEBUG', 'XML Batched: complete', array(
            'total' => $total_segments,
            'translated' => count($translations)
        ));
        
        // Step 3: Put translations back, restoring boundary whitespace
        $result = $protected_html;
        foreach ($text_segments as $id => $original) {
            $translated = isset($translations[$id]) ? $translations[$id] : $original;
            // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- wp_strip_all_tags() also trims, which would drop the boundary whitespace that $segment_ws restores below.
            $translated = strip_tags($translated);
            $translated = $this->strip_prompt_brand_leak($translated, $original);
            $translated = $this->restore_plaintext_line_breaks($translated, $original);
            $ws = isset($segment_ws[$id]) ? $segment_ws[$id] : array('', '');
            $result = str_replace("{{TX{$id}}}", $ws[0] . $translated . $ws[1], $result);
        }
        
        // Safety net: ensure space around inline tags when adjacent to word characters
        $result = preg_replace('/([\p{L}\p{N}])(<(?:a|strong|b|em|i|span|abbr|code|mark|small|sub|sup|u)\b)/u', '$1 $2', $result);
        $result = preg_replace('/(<\/(?:a|strong|b|em|i|span|abbr|code|mark|small|sub|sup|u)>)([\p{L}\p{N}])/u', '$1 $2', $result);
        
        if ($this->logger) {
            $this->job_log(Lumo_AITR_Lite_Job_Logger::STEP_COMPLETE, 
                "HTML complete - {$total_segments} segments", 
                null, 'success', 100);
        }
        
        return array(
            'success' => true,
            'translation' => $result
        );
    }

    private function translate_large_content_with_resume($text, $source_lang, $target_lang, $job_id, $queue_id, $field_type, $prompt) {
        
        $is_html = $this->is_html_content($text);
        
        // ═══════════════════════════════════════════════════════════════
        // v3.7.0: For HTML, use DOM-based translation (NO CHUNKING)
        // HTML structure is NEVER split - only text is extracted
        // ═══════════════════════════════════════════════════════════════
        if ($is_html) {
            $this->debug_log('DEBUG', 'Large HTML content - using DOM-based approach');
            return $this->translate_html_dom_batched($text, $source_lang, $target_lang, $job_id, $queue_id, $field_type);
        }
        
        // For non-HTML content, use regular chunk system
        $chunk_size = min(5000, $this->max_content_length);

        $this->debug_log('DEBUG', 'Resume system activated (non-HTML)', array(
            'queue_id' => $queue_id,
            'field_type' => $field_type,
            'input_size' => (int) strlen($text),
            'chunk_size_limit' => (int) $chunk_size,
            'chunks_per_batch' => (int) $this->chunks_per_batch,
        ));
        
        // Step 1: Create or get existing chunks
        $chunks = $this->chunk_manager->create_or_get_chunks(
            $queue_id,
            $job_id,
            $field_type,
            $text,
            $chunk_size
        );
        
        if (empty($chunks)) {
            return array(
                'success' => false,
                'message' => 'Failed to create chunks'
            );
        }
        
        $total_chunks = count($chunks);
        $this->debug_log('DEBUG', 'Total chunks', array('total_chunks' => (int) $total_chunks));
        
        // Step 2: Check current progress
        $stats = $this->chunk_manager->get_chunk_stats($queue_id, $field_type);
        $this->debug_log('DEBUG', 'Chunk progress', array(
            'completed' => isset($stats->completed) ? (int) $stats->completed : null,
            'pending' => isset($stats->pending) ? (int) $stats->pending : null,
            'failed' => isset($stats->failed) ? (int) $stats->failed : null,
        ));
        
        // Step 3: Process pending chunks (batch by batch)
        $pending_chunks = $this->chunk_manager->get_pending_chunks(
            $queue_id, 
            $field_type, 
            $this->chunks_per_batch
        );
        
        if (empty($pending_chunks)) {
            $this->debug_log('DEBUG', 'All chunks already completed; combining results');
        } else {
            $this->debug_log('DEBUG', 'Processing pending chunks', array(
                'pending_chunks' => count($pending_chunks),
            ));
            
            $batch_start = time();
            
            foreach ($pending_chunks as $chunk) {
                // Mark as processing (NASA-GRADE: database timestamp IS the heartbeat)
                $this->chunk_manager->mark_chunk_processing($chunk->id);
                
                // Calculate progress
                $remaining = $chunk->total_chunks - $chunk->chunk_number + 1;
                $chunk_percent = round((($chunk->chunk_number - 1) / $chunk->total_chunks) * 100);
                
                // Log chunk progress to job logger
                if ($this->logger) {
                    $this->job_log(Lumo_AITR_Lite_Job_Logger::STEP_TRANSLATE_CHUNK, 
                        "Chunk {$chunk->chunk_number}/{$chunk->total_chunks} ($remaining remaining)", 
                        null, 'progress', $chunk_percent);
                }
                
                // Translate this chunk
                try {
                    // NASA-GRADE PROTECTION: Protect icons and layout
                    list($protected_content, $placeholders) = $this->protect_html_tags($chunk->chunk_content);
                    
                    $request_data = $this->prepare_request_data($prompt, $protected_content);
                    $chunk_start = microtime(true);
                    $response = $this->make_ai_request($request_data, $job_id, $source_lang, $target_lang);
                    $chunk_time = microtime(true) - $chunk_start;
                    
                    if ($response['success']) {
                        $chunk_translation = $response['data'];

                        // v3.7.0: For non-HTML text chunks, restore any markers
                        $chunk_translation = $this->restore_html_tags($chunk_translation, $placeholders);
                        $chunk_translation = trim($chunk_translation);
                        $chunk_translation = $this->strip_prompt_brand_leak($chunk_translation, $chunk->chunk_content);

                        // Save translation immediately
                        $this->chunk_manager->save_chunk_translation($chunk->id, $chunk_translation);
                        
                        // NASA-GRADE HEARTBEAT: Update queue item timestamp to signal we're alive
                        global $wpdb;
                        $wpdb->update(
                            $wpdb->prefix . 'lumo_ai_translator_queue',
                            array('updated_at' => current_time('mysql')),
                            array('id' => $queue_id),
                            array('%s'),
                            array('%d')
                        );
                        
                        // Log success to job logger for visibility
                        if ($this->logger) {
                            $remaining = $chunk->total_chunks - $chunk->chunk_number;
                            $done_percent = round(($chunk->chunk_number / $chunk->total_chunks) * 100);
                            $this->job_log(Lumo_AITR_Lite_Job_Logger::STEP_TRANSLATE_CHUNK, 
                                "Chunk {$chunk->chunk_number}/{$chunk->total_chunks} done ($remaining remaining)", 
                                null, 'success', $done_percent);
                        }
                        
                        $this->debug_log('DEBUG', 'Chunk done', array(
                            'chunk_number' => (int) $chunk->chunk_number,
                            'total_chunks' => (int) $chunk->total_chunks,
                            'seconds' => (float) $chunk_time,
                        ));
                        
                        // Add delay between chunks (only if not last)
                        if ($chunk->chunk_number < $chunk->total_chunks && $this->chunk_delay > 0) {
                            sleep($this->chunk_delay);
                        }
                    } else {
                        $error_msg = !empty($response['message']) ? $response['message'] : 'Unknown API error';
                        $this->chunk_manager->mark_chunk_failed($chunk->id, $error_msg);
                        
                        // Log to job logger for visibility
                        if ($this->logger) {
                            $this->job_log(Lumo_AITR_Lite_Job_Logger::STEP_TRANSLATE_CHUNK, 
                                "Chunk {$chunk->chunk_number}/{$chunk->total_chunks} FAILED: {$error_msg}", 
                                null, 'error', $chunk_percent);
                        }
                        
                        $this->debug_log('ERROR', 'Chunk API failed', array(
                            'chunk_number' => (int) $chunk->chunk_number,
                            'chunk_id' => (int) $chunk->id,
                            'attempts' => (int) ($chunk->attempts + 1),
                            'message' => $error_msg,
                        ));
                    }
                    
                } catch (Exception $e) {
                    $error_msg = 'Exception: ' . $e->getMessage();
                    $this->chunk_manager->mark_chunk_failed($chunk->id, $error_msg);
                    
                    // Log to job logger for visibility
                    if ($this->logger) {
                        $this->job_log(Lumo_AITR_Lite_Job_Logger::STEP_TRANSLATE_CHUNK, 
                            "Chunk {$chunk->chunk_number}/{$chunk->total_chunks} EXCEPTION: {$e->getMessage()}", 
                            null, 'error', $chunk_percent);
                    }
                    
                    $this->debug_log('ERROR', 'Chunk exception', array(
                        'chunk_number' => (int) $chunk->chunk_number,
                        'chunk_id' => (int) $chunk->id,
                        'message' => $e->getMessage(),
                    ));
                }
            }
        }
        
        // Step 4: Check if all chunks are completed
        if ($this->chunk_manager->are_all_chunks_completed($queue_id, $field_type)) {
            // Get chunk statistics to check for permanently failed chunks
            $final_stats = $this->chunk_manager->get_chunk_stats($queue_id, $field_type);
            $permanently_failed = isset($final_stats->permanently_failed) ? (int) $final_stats->permanently_failed : 0;
            $total_chunks_count = isset($final_stats->total) ? (int) $final_stats->total : 0;
            $completed_count = isset($final_stats->completed) ? (int) $final_stats->completed : 0;
            
            // Do not auto-reset exhausted chunks forever; bubble a real failure so the
            // queue can stop retrying after the configured cap instead of burning tokens indefinitely.
            if ($permanently_failed > 0) {
                $error_msg = sprintf(
                    'Chunk retry limit exceeded for %d chunk(s) in field "%s"',
                    $permanently_failed,
                    $field_type
                );
                $this->debug_log('WARNING', $error_msg, array(
                    'queue_id' => $queue_id,
                    'field_type' => $field_type,
                    'permanently_failed' => $permanently_failed,
                ));

                if ($this->logger) {
                    $this->job_log(Lumo_AITR_Lite_Job_Logger::STEP_TRANSLATE_CHUNK, 
                        $error_msg, 
                        null, 'error', $total_chunks_count > 0 ? round(($completed_count / $total_chunks_count) * 100) : 0);
                }

                return array(
                    'success' => false,
                    'message' => $error_msg
                );
            }
            
            // Get all completed chunks
            $completed_chunks = $this->chunk_manager->get_completed_chunks($queue_id, $field_type);
            
            // SAFETY CHECK: Ensure we have chunks to combine
            if (empty($completed_chunks)) {
                $error_msg = 'No completed chunks found - resetting all chunks for retry';
                $this->debug_log('WARNING', $error_msg);
                if ($this->logger) {
                    $this->job_log(Lumo_AITR_Lite_Job_Logger::STEP_TRANSLATE_CHUNK, $error_msg, null, 'error', 0);
                }
                return array(
                    'success' => false,
                    'message' => $error_msg
                );
            }
            
            // Combine into final translation
            $final_translation = $this->chunk_manager->combine_chunks($completed_chunks);
            
            // NASA-GRADE: Clean up the combined translation (remove empty p tags, etc.)
            if ($is_html) {
                $final_translation = $this->remove_ai_commentary($final_translation);
                $final_translation = $this->normalize_html_escape_sequences($final_translation);
            }
            
            // SAFETY CHECK: Ensure translation is not empty
            if (empty(trim($final_translation))) {
                $error_msg = 'Combined translation is empty - resetting chunks for retry';
                $this->debug_log('WARNING', $error_msg);
                if ($this->logger) {
                    $this->job_log(Lumo_AITR_Lite_Job_Logger::STEP_TRANSLATE_CHUNK, $error_msg, null, 'error', 0);
                }
                return array(
                    'success' => false,
                    'message' => $error_msg
                );
            }
            
            // Clean up chunks from database
            $this->chunk_manager->cleanup_chunks($queue_id, $field_type);
            
            $this->debug_log('DEBUG', 'All chunks combined successfully', array(
                'completed_chunks' => count($completed_chunks),
                'translation_length' => strlen($final_translation),
            ));
            
            return array(
                'success' => true,
                'translation' => $final_translation
            );
            
        } else {
            // Not all chunks completed yet - this is NORMAL for resume system
            $stats = $this->chunk_manager->get_chunk_stats($queue_id, $field_type);
            $completed = isset($stats->completed) ? (int) $stats->completed : 0;
            $total = isset($stats->total) ? (int) $stats->total : 1;
            $pending = isset($stats->pending) ? (int) $stats->pending : 0;
            $failed = isset($stats->failed) ? (int) $stats->failed : 0;
            $perm_failed = isset($stats->permanently_failed) ? (int) $stats->permanently_failed : 0;
            
            $this->debug_log('DEBUG', 'Partial progress; will resume next time', array(
                'completed' => $completed,
                'total' => $total,
                'pending' => $pending,
                'failed' => $failed,
                'permanently_failed' => $perm_failed,
            ));
            
            // Log to job logger for visibility
            if ($this->logger) {
                $progress_msg = sprintf('Batch done: %d/%d chunks completed, %d pending, %d retryable. Resuming...', 
                    $completed, $total, $pending, $failed - $perm_failed);
                $this->job_log(Lumo_AITR_Lite_Job_Logger::STEP_TRANSLATE_CHUNK, 
                    $progress_msg, 
                    null, 'info', $total > 0 ? round(($completed / $total) * 100) : 0);
            }
            
            // Return partial success - background processor will retry
            return array(
                'success' => false,
                'message' => sprintf(
                    'Partial progress: %d/%d chunks completed. Will resume in next batch.',
                    $completed,
                    $total
                ),
                'partial' => true,  // Flag to indicate this is partial, not a real failure
                'progress' => array(
                    'completed' => $completed,
                    'total' => $total,
                    'percentage' => $total > 0 ? round(($completed / $total) * 100) : 0
                )
            );
        }
    }
    
    /**
     * Split content intelligently at natural boundaries
     * Prioritizes: closing tags > paragraph breaks > sentence breaks > word breaks
     */
    private function split_content_intelligently($text, $max_length) {
        
        $chunks = array();
        $remaining_text = $text;
        
        while (strlen($remaining_text) > 0) {
            
            if (strlen($remaining_text) <= $max_length) {
                // Last chunk - add remaining text
                $chunks[] = $remaining_text;
                break;
            }
            
            // Try to find a good break point near max_length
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
     * Looks for HTML tags, paragraphs, sentences, or words
     */
    private function find_best_break_point($text, $max_length) {
        
        // Search window (look back up to 500 chars from max_length)
        $search_start = max(0, $max_length - 500);
        $search_area = substr($text, $search_start, 500);
        
        // Priority 1: Find closing div or section tags
        if (preg_match('/<\/(div|section|article|main|aside|header|footer)>/i', $search_area, $matches, PREG_OFFSET_CAPTURE)) {
            $relative_pos = $matches[0][1] + strlen($matches[0][0]);
            return $search_start + $relative_pos;
        }
        
        // Priority 2: Find closing paragraph tags
        if (preg_match('/<\/p>/i', $search_area, $matches, PREG_OFFSET_CAPTURE)) {
            $relative_pos = $matches[0][1] + strlen($matches[0][0]);
            return $search_start + $relative_pos;
        }
        
        // Priority 3: Find double line breaks
        if (($pos = strrpos($search_area, "\n\n")) !== false) {
            return $search_start + $pos + 2;
        }
        
        // Priority 4: Find sentence endings
        if (preg_match('/[.!?]\s+/u', $search_area, $matches, PREG_OFFSET_CAPTURE)) {
            $relative_pos = $matches[0][1] + strlen($matches[0][0]);
            return $search_start + $relative_pos;
        }
        
        // Priority 5: Find word boundaries
        if (($pos = strrpos($search_area, ' ')) !== false) {
            return $search_start + $pos + 1;
        }
        
        // Fallback: Use max_length (hard break)
        return $max_length;
    }
    
    /**
     * Whether the OpenAI-compatible model rejects max_tokens / sampling knobs.
     * GPT-5 / o-series require max_completion_tokens and reject custom temperature.
     *
     * @param string $model Model ID.
     * @return bool
     */
    private function uses_openai_reasoning_token_limits($model) {
        $model = (string) $model;
        return (bool) preg_match('/^(gpt-5|o[0-9])/i', $model);
    }

    /**
     * Prepare request data based on AI provider.
     *
     * Note: temperature / top_p / top_k are intentionally omitted.
     * GPT-5, Gemini 3.x and several reasoning models reject or ignore them (HTTP 400).
     */
    private function prepare_request_data($prompt, $text) {
        // Harden against non-string inputs (PHP 8 TypeError on strlen/preg/mb_*).
        $prompt = is_scalar($prompt) ? (string) $prompt : '';
        $text = is_scalar($text) ? (string) $text : '';
        $model = is_scalar($this->ai_model) ? (string) $this->ai_model : '';
        $provider = is_scalar($this->ai_provider) ? (string) $this->ai_provider : 'openai';

        // Ensure text is valid UTF-8 (no deprecated utf8_encode()).
        if (function_exists('mb_check_encoding') && $text !== '' && !mb_check_encoding($text, 'UTF-8')) {
            $converted = function_exists('mb_convert_encoding') ? @mb_convert_encoding($text, 'UTF-8', 'UTF-8, ISO-8859-1, Windows-1252, ASCII') : false;
            if (is_string($converted) && $converted !== '') {
                $text = $converted;
            }
        }
        if (function_exists('mb_check_encoding') && $prompt !== '' && !mb_check_encoding($prompt, 'UTF-8')) {
            $converted = function_exists('mb_convert_encoding') ? @mb_convert_encoding($prompt, 'UTF-8', 'UTF-8, ISO-8859-1, Windows-1252, ASCII') : false;
            if (is_string($converted) && $converted !== '') {
                $prompt = $converted;
            }
        }
        
        // Remove any null bytes or invalid characters
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $text);
        $prompt = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $prompt);
        if (!is_string($text)) {
            $text = '';
        }
        if (!is_string($prompt)) {
            $prompt = '';
        }
        
        // Calculate output budget with minimum of 100 to avoid API errors
        $text_length = max(1, strlen($text));
        $max_tokens = max(100, min(4000, $text_length * 2));

        // GPT-5 reasoning can consume completion budget before visible text.
        if ($this->uses_openai_reasoning_token_limits($model)) {
            $max_tokens = max(800, $max_tokens);
        }

        $payload = array(
            'model' => $model,
            'messages' => array(
                array(
                    'role' => 'system',
                    'content' => $prompt
                ),
                array(
                    'role' => 'user',
                    'content' => $text
                )
            ),
        );

        // GPT-5 / o-series: max_tokens and temperature are unsupported.
        if ($this->uses_openai_reasoning_token_limits($model)) {
            $payload['max_completion_tokens'] = $max_tokens;
            // Keep reasoning light for high-volume WPML translation.
            $payload['reasoning_effort'] = 'low';
        } else {
            $payload['max_tokens'] = $max_tokens;
        }

        return $payload;
    }
    
    /**
     * Make request to AI API with retry mechanism
     */
    private function make_ai_request($request_data, $job_id = null, $source_lang = '', $target_lang = '', $retry_count = 0) {
        
        $headers = $this->get_request_headers();
        
        // Use longer timeout for API requests (5 minutes)
        // This prevents timeout errors for slow API responses during chunking
        $api_timeout = max(300, $this->processing_timeout); // At least 5 minutes
        
        // Encode request data to JSON with error handling
        $json_body = wp_json_encode($request_data, JSON_UNESCAPED_UNICODE);
        
        if ($json_body === false) {
            $json_error = json_last_error_msg();
            $this->debug_log('ERROR', 'JSON encode failed', array('error' => $json_error));
            return array(
                'success' => false,
                'message' => 'Failed to encode request data: ' . $json_error
            );
        }
        
        $args = array(
            'headers' => $headers,
            'body' => $json_body,
            'timeout' => $api_timeout,
            'method' => 'POST'
        );
        
        // Get appropriate service URL
        $url = $this->get_ai_service_url();
        $url = apply_filters('lumoaitr/api/url', $url, $this->ai_provider, $job_id);
        $args = apply_filters('lumoaitr/api/request_args', $args, $this->ai_provider, $job_id, $request_data);

        if ('' === $url || !is_string($url)) {
            return array(
                'success' => false,
                'message' => __('The translation service URL is missing.', 'lumo-ai-translator-lite'),
            );
        }
        
        $start_time = microtime(true);
        
        try {
        $response = wp_remote_request($url, $args);
        $response = apply_filters('lumoaitr/api/response', $response, $this->ai_provider, $job_id);
        $processing_time = microtime(true) - $start_time;
        
        if (is_wp_error($response)) {
            $error_message = 'API request failed: ' . $response->get_error_message();
                
                $this->debug_log('ERROR', 'API error', array('message' => $error_message));
            
                return array(
                    'success' => false,
                    'message' => $error_message
                );
            }
        } catch (Exception $e) {
            $processing_time = microtime(true) - $start_time;
            $error_message = 'API request exception: ' . $e->getMessage();
            
            $this->debug_log('ERROR', 'API exception', array('message' => $error_message));
            
            return array(
                'success' => false,
                'message' => $error_message
            );
        }
        
        $response_code = wp_remote_retrieve_response_code($response);
        $response_body = wp_remote_retrieve_body($response);
        
        // Check for server errors that should be retried (502, 500, 503, 429)
        $retryable_codes = array(500, 502, 503, 429);
        
        if ($response_code !== 200) {
            // Check if this is a retryable error
            if (in_array($response_code, $retryable_codes) && $retry_count < 3) {
                // Calculate exponential backoff delay (2^retry_count seconds)
                $delay = pow(2, $retry_count);
                
                $retry_message = sprintf(
                    'API returned temporary error %d. Retrying in %d seconds... (Attempt %d/3)',
                    $response_code,
                    $delay,
                    $retry_count + 1
                );
                
                // Wait before retrying (exponential backoff: 1s, 2s, 4s)
                sleep($delay);
                
                // Retry the request
                return $this->make_ai_request($request_data, $job_id, $source_lang, $target_lang, $retry_count + 1);
            }
            
            $error_message = 'API returned error code: ' . $response_code . ' - ' . $response_body;
            
            return array(
                'success' => false,
                'message' => $error_message
            );
        }
        
        $data = json_decode($response_body, true);
        
        // Extract content based on provider
        $content = $this->extract_response_content($data);
        
        if (!$content) {
            $stop_reason = (is_array($data) && isset($data['stop_reason'])) ? (string) $data['stop_reason'] : '';
            $thinking_only = false;
            if (is_array($data) && !empty($data['content']) && is_array($data['content'])) {
                $has_text = false;
                $has_thinking = false;
                foreach ($data['content'] as $block) {
                    if (!is_array($block)) {
                        continue;
                    }
                    $type = isset($block['type']) ? (string) $block['type'] : '';
                    if ($type === 'text' && !empty($block['text'])) {
                        $has_text = true;
                    }
                    if ($type === 'thinking' || $type === 'redacted_thinking') {
                        $has_thinking = true;
                    }
                }
                $thinking_only = $has_thinking && !$has_text;
            }

            if ($stop_reason === 'max_tokens' && $thinking_only) {
                $error_message = 'The model used its whole output budget and returned no translation text. Retry the job or pick a lighter model. Raw: ' . $response_body;
            } else {
                $error_message = 'Invalid API response format: ' . $response_body;
            }
            
            return array(
                'success' => false,
                'message' => $error_message
            );
        }
        
        return array(
            'success' => true,
            'data' => trim($content)
        );
    }
    
    /**
     * Request headers for the OpenAI chat completions API.
     */
    private function get_request_headers() {
        return array(
            'Authorization' => 'Bearer ' . $this->ai_api_key,
            'Content-Type' => 'application/json'
        );
    }

    /**
     * Extract content from the API response
     */
    private function extract_response_content($data) {
        if (!$data) {
            return false;
        }
        
        $content = false;
        
        if (isset($data['choices'][0]['message']['content'])) {
            $content = $data['choices'][0]['message']['content'];
        }
        
        // Normalize escaped newlines in AI response
        if ($content !== false) {
            $content = $this->normalize_newlines($content);
        }
        
        return $content;
    }

    /**
     * Shared instruction: never invent vendor/plugin names in translated output.
     */
    private function translation_no_invent_rule() {
        return 'Do not add any names, brands, URLs, or extra words that are not in the source. Keep proper nouns from the source unchanged.';
    }

    /**
     * Strip plugin brand names that leaked from translation instructions into output.
     * Leaves them in place when they already appear in the source string.
     * Protects internal placeholders such as <lumo-nbsp/>.
     *
     * @param string $output Translated text.
     * @param string $source Original source text.
     * @return string
     */
    private function strip_prompt_brand_leak($output, $source) {
        if (!is_string($output) || $output === '') {
            return $output;
        }

        $source = is_string($source) ? $source : '';

        $protected = array();
        $replaced = preg_replace_callback(
            '/<lumo-nbsp\s*\/>/i',
            function ($matches) use (&$protected) {
                $key = '{{LUMONBSP' . count($protected) . '}}';
                $protected[$key] = $matches[0];
                return $key;
            },
            $output
        );
        if (is_string($replaced)) {
            $output = $replaced;
        }

        $tokens = array(
            'lumowp.com',
            'Lumo AI Translator',
            'Lumo WP',
            'LumoWP',
            'Lumo AI',
            'Lumo',
        );

        foreach ($tokens as $token) {
            if ($this->text_has_brand_token($source, $token)) {
                continue;
            }
            $output = $this->remove_brand_token($output, $token);
        }

        $output = preg_replace('/[ \t]{2,}/', ' ', $output);
        $output = preg_replace('/\s+([,.;:!?])/u', '$1', $output);

        if (!empty($protected)) {
            $output = str_replace(array_keys($protected), array_values($protected), $output);
        }

        $trimmed = is_string($output) ? trim($output) : '';
        if ($trimmed === '' && trim($source) !== '') {
            return $source;
        }

        return $output;
    }

    /**
     * Whether $text already contains a brand token (case-insensitive, whole token).
     *
     * @param string $text  Haystack.
     * @param string $token Brand token.
     * @return bool
     */
    private function text_has_brand_token($text, $token) {
        if ($text === '' || $token === '') {
            return false;
        }
        if (false !== strpos($token, '.')) {
            return (bool) preg_match('/' . preg_quote($token, '/') . '/i', $text);
        }
        return (bool) preg_match('/(?<![\p{L}\p{N}_])' . preg_quote($token, '/') . '(?![\p{L}\p{N}_])/iu', $text);
    }

    /**
     * Remove a brand token from translated text without touching other words.
     *
     * @param string $text  Haystack.
     * @param string $token Brand token.
     * @return string
     */
    private function remove_brand_token($text, $token) {
        if (false !== strpos($token, '.')) {
            $pattern = '/' . preg_quote($token, '/') . '/i';
        } else {
            $pattern = '/(?<![\p{L}\p{N}_])' . preg_quote($token, '/') . '(?![\p{L}\p{N}_])/iu';
        }
        $removed = preg_replace($pattern, '', $text);
        return is_string($removed) ? $removed : $text;
    }
    
    /**
     * Get optimized prompt based on field type and content
     * Uses stricter, simpler prompts for titles and short content
     * Uses full prompt for body content
     */
    /**
     * v3.2.2: Completely rewritten prompt system
     * TITLES: Ultra-simple, just translate
     * HTML: Keep HTML exactly, translate text only
     */
    private function get_optimized_prompt($text, $source_lang, $target_lang, $field_type = null, $is_html = null) {
        $is_title = ($field_type === 'title' || $field_type === 'name' || $field_type === 'post_title');
        $instruction_type = $this->get_instruction_type_from_field($field_type);
        $custom_instructions = $this->get_custom_instructions($instruction_type, $source_lang, $target_lang);
        
        // If $is_html not explicitly passed, detect it
        if ($is_html === null) {
            $is_html = $this->is_html_content($text);
        }
        
        // Get full language names
        $source_lang_name = $this->get_language_name($source_lang);
        $target_lang_name = $this->get_language_name($target_lang);
        
        // ═══════════════════════════════════════════════════════════════
        // TITLE PROMPT: Ultra-simple
        // ═══════════════════════════════════════════════════════════════
        if ($is_title) {
            $prompt = "Translate to {$target_lang_name}. Output ONLY the translation, nothing else. " . $this->translation_no_invent_rule();
            
            if ($target_lang === 'fa') {
                $prompt .= " Plugin=\u{0627}\u{0641}\u{0632}\u{0648}\u{0646}\u{0647}";
            } elseif ($target_lang === 'ar') {
                $prompt .= " Plugin=\u{0625}\u{0636}\u{0627}\u{0641}\u{0629}";
            }
            
            if (!empty($custom_instructions)) {
                $prompt .= "\n" . $custom_instructions;
            }
            
            return $prompt;
        }
        
        // ═══════════════════════════════════════════════════════════════
        // HTML PROMPT: Keep HTML EXACTLY as-is - ULTRA STRICT (v12)
        // ═══════════════════════════════════════════════════════════════
        if ($is_html) {
            // Count markers to tell AI exactly how many to preserve
            preg_match_all('/\{#T\d+#\}/', $text, $marker_matches);
            $marker_count = count($marker_matches[0]);
            
            $prompt = "TRANSLATION TASK: Translate ALL text to {$target_lang_name}. Output the COMPLETE translation.

CRITICAL RULES - VIOLATION = FAILURE:
1. The input contains exactly {$marker_count} markers like {#T0#}, {#T1#}, etc.
2. Your output MUST contain ALL {$marker_count} markers in the SAME ORDER.
3. Translate ONLY the text between markers. Keep markers EXACTLY as they appear.
4. DO NOT summarize, shorten, or skip any content. Translate EVERYTHING.
5. DO NOT add HTML tags, attributes, or markdown. Output raw translated text with markers.
6. If markers appear consecutively like {#T5#}{#T6#}, keep them consecutively.
7. Do not add any names, brands, URLs, or extra words that are not in the source.

Example:
INPUT: {#T0#}Hello{#T1#}{#T2#}World{#T3#}
OUTPUT: {#T0#}Bonjour{#T1#}{#T2#}Monde{#T3#}

Translate COMPLETELY to {$target_lang_name}:";

            if ($target_lang === 'fa') {
                $prompt .= "\nPlugin=\u{0627}\u{0641}\u{0632}\u{0648}\u{0646}\u{0647}";
            } elseif ($target_lang === 'ar') {
                $prompt .= "\nPlugin=\u{0625}\u{0636}\u{0627}\u{0641}\u{0629}";
            }
            
            if (!empty($custom_instructions)) {
                $prompt .= "\n" . $custom_instructions;
            }
            
            $prompt .= "\n\nHTML TO TRANSLATE:";
            return $prompt;
        }
        
        // ═══════════════════════════════════════════════════════════════
        // PLAIN TEXT PROMPT
        // ═══════════════════════════════════════════════════════════════
        $prompt = "Translate {$source_lang_name} to {$target_lang_name}. Output ONLY the translation. " . $this->translation_no_invent_rule();
        
        if ($target_lang === 'fa') {
            $prompt .= " Plugin=\u{0627}\u{0641}\u{0632}\u{0648}\u{0646}\u{0647}";
        } elseif ($target_lang === 'ar') {
            $prompt .= " Plugin=\u{0625}\u{0636}\u{0627}\u{0641}\u{0629}";
        }
        
        if (!empty($custom_instructions)) {
            $prompt .= "\n" . $custom_instructions;
        }
        
        return $prompt;
    }
    
    /**
     * Get custom instructions from settings
     * @param string $type - 'global', 'titles', 'body', 'elementor', 'terms'
     */
    private function get_custom_instructions($type = 'global', $source_lang = '', $target_lang = '') {
        if (!Lumo_AITR_Lite_Features::enabled('custom_instructions')) {
            return apply_filters('lumoaitr/translate/custom_instructions', '', $type, $source_lang, $target_lang);
        }

        if ($type === 'title') {
            $type = 'titles';
        }

        if ($type !== 'global' && !Lumo_AITR_Lite_Features::enabled('custom_instructions_per_type')) {
            $type = 'global';
        }
        
        // Always get global instructions
        $global = trim($this->get_setting_value('custom_instructions', ''));
        
        // Get type-specific instructions
        $type_key = 'custom_instructions_' . $type;
        $specific = trim($this->get_setting_value($type_key, ''));
        
        // Combine global + specific
        $combined = array_filter([$global, $specific]);
        $instructions = implode("\n", $combined);

        if ($instructions === '') {
            return '';
        }

        $instructions = $this->replace_instruction_placeholders($instructions, $source_lang, $target_lang);

        return apply_filters('lumoaitr/translate/custom_instructions', $instructions, $type, $source_lang, $target_lang);
    }
    
    /**
     * Replace custom instruction placeholders with runtime language values.
     * This allows users to write one generic prompt (e.g. [LANGUAGE]) for all targets.
     */
    private function replace_instruction_placeholders($instructions, $source_lang, $target_lang) {
        $target_name = $this->get_language_name($target_lang);
        $source_name = $this->get_language_name($source_lang);
        
        $replacements = array(
            '[LANGUAGE]' => $target_name,
            '{LANGUAGE}' => $target_name,
            '[TARGET_LANGUAGE]' => $target_name,
            '{TARGET_LANGUAGE}' => $target_name,
            '{target_language}' => $target_name,
            '{target_lang}' => $target_lang,
            '[TARGET_LANG]' => $target_lang,
            '[SOURCE_LANGUAGE]' => $source_name,
            '{SOURCE_LANGUAGE}' => $source_name,
            '{source_language}' => $source_name,
            '{source_lang}' => $source_lang,
            '[SOURCE_LANG]' => $source_lang,
        );
        
        return str_ireplace(array_keys($replacements), array_values($replacements), $instructions);
    }
    
    /**
     * Map field_type to custom instructions type
     */
    private function get_instruction_type_from_field($field_type) {
        if (!$field_type) return 'body';
        
        // Title types
        if (in_array($field_type, ['title', 'name', 'post_title', 'term_name', 'product_name', 'heading'])) {
            return 'titles';
        }

        // SEO title/keyword fields behave like short titles.
        if (class_exists('Lumo_AITR_Lite_SEO_Meta') && Lumo_AITR_Lite_SEO_Meta::is_seo_field($field_type)) {
            $meta_key = Lumo_AITR_Lite_SEO_Meta::field_type_to_meta_key($field_type);
            if ($meta_key === '') {
                $meta_key = (string) $field_type;
            }
            if (preg_match('/(?:title|focuskw|focus_keyword|bctitle)$/i', $meta_key)) {
                return 'titles';
            }
            return 'body';
        }
        
        // Elementor types
        if (in_array($field_type, ['elementor', 'widget', 'menu_item', 'button', 'link'])) {
            return 'elementor';
        }
        
        // Term/taxonomy types
        if (in_array($field_type, ['term', 'category', 'tag', 'taxonomy', 'attribute'])) {
            return 'terms';
        }
        
        // Default to body
        return 'body';
    }
    
    /**
     * 🌍 Get full language name from code
     */
    private function get_language_name($lang_code) {
        $languages = array(
            'en' => 'English',
            'fa' => 'Persian (Farsi)',
            'ar' => 'Arabic',
            'de' => 'German',
            'fr' => 'French',
            'es' => 'Spanish',
            'it' => 'Italian',
            'pt' => 'Portuguese',
            'ru' => 'Russian',
            'zh' => 'Chinese',
            'ja' => 'Japanese',
            'ko' => 'Korean',
            'tr' => 'Turkish',
            'nl' => 'Dutch',
            'pl' => 'Polish',
            'sv' => 'Swedish',
            'da' => 'Danish',
            'no' => 'Norwegian',
            'fi' => 'Finnish',
            'he' => 'Hebrew',
            'hi' => 'Hindi',
            'th' => 'Thai',
            'vi' => 'Vietnamese',
            'id' => 'Indonesian',
            'ms' => 'Malay',
            'uk' => 'Ukrainian',
            'cs' => 'Czech',
            'el' => 'Greek',
            'hu' => 'Hungarian',
            'ro' => 'Romanian',
            'bg' => 'Bulgarian',
            'hr' => 'Croatian',
            'sk' => 'Slovak',
            'sl' => 'Slovenian',
            'et' => 'Estonian',
            'lv' => 'Latvian',
            'lt' => 'Lithuanian',
        );
        
        return isset($languages[$lang_code]) ? $languages[$lang_code] : $lang_code;
    }
    
    /**
     * Normalize escape sequences in HTML content
     * Only normalizes escape sequences, preserves all HTML structure, spacing, and attributes
     */
    private function normalize_html_escape_sequences($text) {
        if (empty($text) || !is_string($text)) {
            return $text;
        }
        
        $original_text = $text;
        
        // Step 0: Remove excessive backslashes (\\\\\\\\\\\\\\\\\\\\\\\\\\\\\\\\ → empty)
        $text = preg_replace('/\\\\{10,}/', '', $text);
        
        // Step 1: Convert quadruple-escaped newlines (\\\\n) to actual newlines
        $text = str_replace('\\\\\\\\n', "\n", $text);
        
        // Step 2: Convert triple-escaped newlines (\\\n) to actual newlines  
        $text = str_replace('\\\\\\n', "\n", $text);
        
        // Step 3: Convert double-escaped newlines (\\n) to actual newlines
        $text = str_replace('\\\\n', "\n", $text);
        
        // Step 4: Convert literal \n (two characters: backslash + n) to actual newlines
        // Only if it's truly a literal escape sequence, not part of valid content
        $text = preg_replace('/(?<!\\\\)\\\\n/', "\n", $text);
        
        // Step 5: Handle escaped carriage returns similarly
        $text = str_replace('\\\\r', "\r", $text);
        $text = preg_replace('/(?<!\\\\)\\\\r/', "\r", $text);
        
        // Step 6: Handle escaped tabs
        $text = str_replace('\\\\t', "\t", $text);
        $text = preg_replace('/(?<!\\\\)\\\\t/', "\t", $text);
        
        // IMPORTANT: Do NOT normalize newlines to spaces or remove whitespace
        // This preserves HTML structure, spacing between attributes, etc.
        
        // Log if significant changes were made
        if (strlen($text) !== strlen($original_text)) {
            lumoaitr_lite_log(sprintf(
                '[Lumo AI Translator] Normalized HTML escape sequences: %d chars -> %d chars',
                strlen($original_text),
                strlen($text)
            ));
        }
        
        return $text;
    }
    
    /**
     * Whether translated posts should keep the original post slug / URL path.
     * Default YES — matches WPML Automated Translation behavior.
     *
     * @return bool
     */
    private function should_keep_original_slug() {
        return $this->get_setting_value('keep_original_slug', 'yes') === 'yes';
    }

    /**
     * Force the translated post slug to match the source slug when enabled.
     * Runs last so WPML hooks cannot leave a translated / suffixed slug behind.
     *
     * @param int    $translated_post_id
     * @param int    $original_post_id
     * @param string $translated_title
     * @param string $target_lang
     * @return string|false Final slug written, or false when unchanged / skipped.
     */
    private function finalize_translated_post_slug($translated_post_id, $original_post_id, $translated_title, $target_lang) {
        $translated_post_id = (int) $translated_post_id;
        $original_post_id = (int) $original_post_id;
        if ($translated_post_id <= 0 || $original_post_id <= 0 || !$this->should_keep_original_slug()) {
            return false;
        }

        global $wpdb;
        $orig_slug = $wpdb->get_var($wpdb->prepare(
            "SELECT post_name FROM {$wpdb->posts} WHERE ID = %d",
            $original_post_id
        ));
        $desired = $this->generate_translated_slug(
            (string) $translated_title,
            is_string($orig_slug) ? $orig_slug : '',
            $original_post_id,
            (string) $target_lang
        );
        if ($desired === '') {
            return false;
        }

        $current = $wpdb->get_var($wpdb->prepare(
            "SELECT post_name FROM {$wpdb->posts} WHERE ID = %d",
            $translated_post_id
        ));
        if (is_string($current) && $current === $desired) {
            return false;
        }

        $wpdb->update(
            $wpdb->posts,
            array(
                'post_name' => $desired,
                'post_modified' => current_time('mysql'),
                'post_modified_gmt' => current_time('mysql', true),
            ),
            array('ID' => $translated_post_id),
            array('%s', '%s', '%s'),
            array('%d')
        );
        clean_post_cache($translated_post_id);

        return $desired;
    }

    /**
     * Generate a clean, readable slug for a translated post.
     * Falls back to original post slug when transliteration can't produce Latin output (CJK, Thai, etc.).
     * When keep_original_slug is enabled, returns the source slug unchanged (no language suffix).
     */
    private function generate_translated_slug($translated_title, $original_slug, $original_post_id, $target_lang) {
        $original_slug = is_string($original_slug) ? sanitize_title($original_slug) : '';

        // Keep permalink path identical to the source language (e.g. /de/ai-copilot-.../).
        if ($this->should_keep_original_slug()) {
            if ($original_slug !== '' && strlen($original_slug) >= 1) {
                return $original_slug;
            }
            $fallback = sanitize_title($this->transliterate_slug_for_title((string) $translated_title));
            if ($fallback !== '') {
                return $fallback;
            }
            return 'post-' . (int) $original_post_id;
        }

        $suffix = '-' . $target_lang;
        $max_len = 200;

        $title_for_slug = $this->transliterate_slug_for_title($translated_title);
        $slug_base = sanitize_title($title_for_slug);

        $is_unusable = $slug_base === ''
            || (bool) preg_match('/%[a-f0-9]{2}/i', $slug_base)
            || (bool) preg_match('/^[a-f0-9]+$/', $slug_base)
            || (bool) preg_match('/[^\x00-\x7F]/', $slug_base);

        if ($is_unusable && $original_slug !== '') {
            $slug_base = $original_slug;
        }

        if (empty($slug_base) || strlen($slug_base) < 2) {
            return 'post-' . (int) $original_post_id . $suffix;
        }

        $slug_base = substr($slug_base, 0, $max_len - strlen($suffix));
        return rtrim($slug_base, '-') . $suffix;
    }

    /**
     * Transliterate non-Latin script (Cyrillic, Arabic, etc.) to Latin for slug.
     * So translated title "Автоматическое внутреннее связ..." becomes "avtomaticheskoe-vnutrennee-svyazi" slug.
     */
    private function transliterate_slug_for_title($title) {
        if (empty($title) || !is_string($title)) {
            return $title;
        }
        $t = $title;
        // Cyrillic (Russian, Ukrainian, etc.) -> Latin
        $cyr = array(
            'а','б','в','г','д','е','ё','ж','з','и','й','к','л','м','н','о','п','р','с','т','у','ф','х','ц','ч','ш','щ','ъ','ы','ь','э','ю','я',
            'А','Б','В','Г','Д','Е','Ё','Ж','З','И','Й','К','Л','М','Н','О','П','Р','С','Т','У','Ф','Х','Ц','Ч','Ш','Щ','Ъ','Ы','Ь','Э','Ю','Я'
        );
        $lat = array(
            'a','b','v','g','d','e','e','zh','z','i','j','k','l','m','n','o','p','r','s','t','u','f','h','ts','ch','sh','sch','','y','','e','yu','ya',
            'a','b','v','g','d','e','e','zh','z','i','j','k','l','m','n','o','p','r','s','t','u','f','h','ts','ch','sh','sch','','y','','e','yu','ya'
        );
        $t = str_replace($cyr, $lat, $t);
        // Arabic (common) -> Latin
        $ar = array("\u{627}","\u{628}","\u{62a}","\u{62b}","\u{62c}","\u{62d}","\u{62e}","\u{62f}","\u{630}","\u{631}","\u{632}","\u{633}","\u{634}","\u{635}","\u{636}","\u{637}","\u{638}","\u{639}","\u{63a}","\u{641}","\u{642}","\u{643}","\u{644}","\u{645}","\u{646}","\u{647}","\u{648}","\u{64a}","\u{621}","\u{626}","\u{623}","\u{625}","\u{622}","\u{649}","\u{629}",' ');
        $ar_lat = array('a','b','t','th','j','h','kh','d','dh','r','z','s','sh','s','d','t','z','a','gh','f','q','k','l','m','n','h','w','y','','i','a','i','a','a','a',' ');
        $t = str_replace($ar, $ar_lat, $t);
        // Persian/Farsi digits and common letters
        $fa = array("\u{6f0}","\u{6f1}","\u{6f2}","\u{6f3}","\u{6f4}","\u{6f5}","\u{6f6}","\u{6f7}","\u{6f8}","\u{6f9}","\u{67e}","\u{686}","\u{698}","\u{6a9}","\u{6af}","\u{6cc}");
        $fa_lat = array('0','1','2','3','4','5','6','7','8','9','p','ch','zh','k','g','i');
        $t = str_replace($fa, $fa_lat, $t);
        return $t;
    }

    /**
     * Decode escaped newline/tab sequences into real characters.
     * NEVER collapses whitespace — body/HTML spacing must survive for wpautop.
     * For single-line fields (titles), use collapse_whitespace_single_line().
     */
    private function normalize_newlines($text) {
        if (empty($text) || !is_string($text)) {
            return $text;
        }

        // Step 0: Remove excessive backslashes
        $text = preg_replace('/\\\\{10,}/', '', $text);

        // Steps 1-4: Convert escaped newlines to real newlines
        $text = str_replace('\\\\\\\\n', "\n", $text);
        $text = str_replace('\\\\\\n', "\n", $text);
        $text = str_replace('\\\\n', "\n", $text);
        $text = preg_replace('/(?<!\\\\)\\\\n/', "\n", $text);

        // Steps 5-6: Escaped CR / tabs
        $text = str_replace('\\\\r', "\r", $text);
        $text = preg_replace('/(?<!\\\\)\\\\r/', "\r", $text);
        $text = str_replace('\\\\t', "\t", $text);
        $text = preg_replace('/(?<!\\\\)\\\\t/', "\t", $text);

        // Soft-normalize only runaway blank lines (keep paragraph breaks).
        $text = preg_replace('/\n{3,}/', "\n\n", $text);

        return $text;
    }

    /**
     * Collapse all whitespace to a single line (titles / short labels only).
     */
    private function collapse_whitespace_single_line($text) {
        $text = $this->normalize_newlines($text);
        if (!is_string($text) || $text === '') {
            return $text;
        }
        $text = preg_replace('/[\r\n]+/', ' ', $text);
        $text = preg_replace('/\s+/', ' ', $text);
        return trim($text);
    }

    /**
     * Whether a WPML/Lumo field should be forced to a single line.
     */
    private function is_single_line_field($field_type) {
        $field_type = strtolower((string) $field_type);
        if (in_array($field_type, array(
            'title',
            'post_title',
            'name',
            'product_title',
            'product_name',
            'heading',
            'term_name',
        ), true)) {
            return true;
        }

        // SEO titles / keywords are single-line; descriptions may keep soft breaks.
        $meta_key = class_exists('Lumo_AITR_Lite_SEO_Meta') ? Lumo_AITR_Lite_SEO_Meta::field_type_to_meta_key($field_type) : $field_type;
        if ($meta_key === '') {
            $meta_key = $field_type;
        }
        return (bool) preg_match('/(?:^|_)(title|focuskw|focus_keyword|bctitle)(?:$|_)/i', $meta_key);
    }

    /**
     * Protect paragraph/line breaks inside plaintext segments before AI sees them.
     */
    private function protect_plaintext_line_breaks($text) {
        if (!is_string($text) || $text === '' || strpos($text, "\n") === false) {
            return $text;
        }
        $text = str_replace(array("\r\n", "\r"), "\n", $text);
        $text = preg_replace('/\n{3,}/', "\n\n", $text);
        $text = str_replace("\n\n", ' [[[P]]] ', $text);
        $text = str_replace("\n", ' [[[N]]] ', $text);
        return $text;
    }

    /**
     * Restore protected line-break markers; if AI dropped them, realign from original.
     */
    private function restore_plaintext_line_breaks($text, $original = null) {
        if (!is_string($text)) {
            return $text;
        }

        $text = preg_replace('/\s*\[\[\[P\]\]\]\s*/', "\n\n", $text);
        $text = preg_replace('/\s*\[\[\[N\]\]\]\s*/', "\n", $text);

        if ($original !== null && is_string($original) && $original !== '') {
            $orig = str_replace(array("\r\n", "\r"), "\n", $original);
            $flat = (strpos($text, "\n") === false);
            if ($flat && strpos($orig, "\n") !== false) {
                $text = $this->realign_line_breaks_from_original($orig, $text);
            }
        }

        return $text;
    }

    /**
     * Re-insert paragraph/line breaks into a flattened translation using original proportions.
     */
    private function realign_line_breaks_from_original($original, $translated) {
        $original = trim(str_replace(array("\r\n", "\r"), "\n", $original));
        $translated = trim(str_replace(array("\r\n", "\r"), "\n", $translated));
        if ($original === '' || $translated === '' || strpos($translated, "\n") !== false) {
            return $translated;
        }

        $joiner = "\n\n";
        $parts = preg_split('/\n\n+/', $original);
        if (!is_array($parts) || count($parts) < 2) {
            $parts = preg_split('/\n+/', $original);
            $joiner = "\n";
        }
        if (!is_array($parts) || count($parts) < 2) {
            return $translated;
        }

        $lengths = array();
        $total = 0;
        foreach ($parts as $part) {
            $len = max(1, mb_strlen($part, 'UTF-8'));
            $lengths[] = $len;
            $total += $len;
        }

        $trans_len = mb_strlen($translated, 'UTF-8');
        $out = array();
        $offset = 0;
        $count = count($parts);

        for ($i = 0; $i < $count; $i++) {
            if ($i === $count - 1) {
                $out[] = trim(mb_substr($translated, $offset, max(0, $trans_len - $offset), 'UTF-8'));
                break;
            }

            $target = (int) round($trans_len * ($lengths[$i] / $total));
            $cut = min($trans_len - ($count - $i), $offset + max(1, $target));

            // Prefer a sentence boundary near the proportional cut.
            $search_from = $offset;
            $search_len = max(1, min($trans_len - $search_from, ($cut - $offset) + 60));
            $region = mb_substr($translated, $search_from, $search_len, 'UTF-8');
            $best = null;
            if (preg_match_all('/[.!?…]\s+/u', $region, $matches, PREG_OFFSET_CAPTURE)) {
                $ideal = $cut - $offset;
                foreach ($matches[0] as $m) {
                    $pos = $m[1] + strlen($m[0]);
                    $pos_chars = mb_strlen(substr($region, 0, $pos), 'UTF-8');
                    if ($best === null || abs($pos_chars - $ideal) < abs($best - $ideal)) {
                        $best = $pos_chars;
                    }
                }
            }

            if ($best !== null && $best > 0) {
                $cut = $offset + $best;
            }

            $slice = trim(mb_substr($translated, $offset, max(1, $cut - $offset), 'UTF-8'));
            if ($slice !== '') {
                $out[] = $slice;
            }
            $offset = $cut;
            while ($offset < $trans_len && preg_match('/\s/u', mb_substr($translated, $offset, 1, 'UTF-8'))) {
                $offset++;
            }
        }

        $out = array_values(array_filter($out, function ($p) {
            return $p !== '';
        }));

        return !empty($out) ? implode($joiner, $out) : $translated;
    }

    /**
     * Prepare translated field content for WPML save without destroying spacing.
     */
    private function prepare_translated_field_for_save($translated, $field_type = '') {
        if ($this->is_single_line_field($field_type)) {
            return $this->collapse_whitespace_single_line($translated);
        }
        return $this->normalize_newlines($translated);
    }
    
    /**
     * Save translation to database
     */
    private function save_translation($queue_item, $translation) {
        global $wpdb;
        
        $queue_table = $wpdb->prefix . 'lumo_ai_translator_queue';
        
        $wpdb->update(
            $queue_table,
            array(
                'translated_content' => json_encode($translation),
                'status' => 'completed',
                'updated_at' => current_time('mysql')
            ),
            array('id' => $queue_item->id),
            array('%s', '%s', '%s'),
            array('%d')
        );
    }

    /**
     * Reuse saved translations when only the WPML save step failed.
     */
    private function get_saved_translation_for_wpml_retry($queue_item) {
        $error_message = isset($queue_item->error_message) ? (string) $queue_item->error_message : '';
        if (stripos($error_message, 'WPML') === false) {
            return null;
        }

        if (empty($queue_item->translated_content)) {
            return null;
        }

        $decoded = json_decode($queue_item->translated_content, true);
        if (!is_array($decoded) || empty($decoded)) {
            return null;
        }

        // Skip partial field progress data (not a completed translation)
        if (!empty($decoded['_partial'])) {
            return null;
        }

        return $decoded;
    }
    
    /**
     * Complete WPML job
     */
    private function complete_wpml_job($job_id, $translation) {
        global $wpdb;
        
        $this->debug_log('DEBUG', 'complete_wpml_job called', array(
            'job_id' => (int) $job_id,
            'translation_items' => count($translation),
        ));
        
        // Prepare data for wpml_tm_save_data function
        $data = array(
            'job_id' => $job_id,
            'fields' => array(),
            'complete' => 1
        );
        
        // Get job elements to map translations
        $job_elements = $wpdb->get_results($wpdb->prepare("
            SELECT tid, field_type, field_data, field_format
            FROM {$wpdb->prefix}icl_translate 
            WHERE job_id = %d
        ", $job_id));
        
        $this->debug_log('DEBUG', 'Loaded job elements from icl_translate', array(
            'count' => count($job_elements),
        ));
        
        // Build quick lookup table by tid for efficiency
        $elements_by_tid = array();
        foreach ($job_elements as $element) {
            $elements_by_tid[$element->tid] = $element;
        }

        // Map translations to the correct format for WPML
        foreach ($translation as $item) {
            // Decode escapes but keep paragraph/line breaks (titles collapse separately).
            $field_type_for_save = isset($item['type']) ? $item['type'] : '';
            if ($field_type_for_save === '' && isset($item['tid']) && isset($elements_by_tid[$item['tid']])) {
                $field_type_for_save = $elements_by_tid[$item['tid']]->field_type;
            }
            $translated_content = $this->prepare_translated_field_for_save($item['translated'], $field_type_for_save);
            
            // Prefer mapping by tid when present
            if (isset($item['tid']) && isset($elements_by_tid[$item['tid']])) {
                $element = $elements_by_tid[$item['tid']];

                $data['fields']['field-' . $element->tid] = array(
                    'data'       => $translated_content,
                    'finished'   => 1,
                    'tid'        => $element->tid,
                    'field_type' => $element->field_type,
                    'format'     => $element->field_format
                );
                continue;
            }

            // --- Fallback legacy mapping by content if tid missing ---
            $original_content = $item['original'];
            if (base64_encode(base64_decode($original_content, true)) === $original_content) {
                $original_content = base64_decode($original_content);
            }

            foreach ($job_elements as $element) {
                $element_data = $element->field_data;
                if (base64_encode(base64_decode($element_data, true)) === $element_data) {
                    $element_data = base64_decode($element_data);
                }
                if ($element_data === $original_content) {
                    $data['fields']['field-' . $element->tid] = array(
                        'data'       => $translated_content,
                        'finished'   => 1,
                        'tid'        => $element->tid,
                        'field_type' => $element->field_type,
                        'format'     => $element->field_format
                    );
                    break;
                }
            }
        }
        
        // SKIP wpml_tm_save_data() as it internally calls SitePress::get_language_code_from_element_id()
        // which doesn't exist in some WPML versions and causes fatal errors
        $this->debug_log('DEBUG', 'Skipping wpml_tm_save_data; using direct database method');
        
        // Use direct database method instead
        // Return the result and throw exception on failure
        $this->last_wpml_fallback_error = '';
        $result = $this->complete_wpml_job_fallback($job_id, $translation);
        
        if ($result === false) {
            $reason = $this->last_wpml_fallback_error ?: 'Unknown (check PHP error_log for details)';
            $this->debug_log('ERROR', 'complete_wpml_job_fallback returned false - post creation failed', array(
                'job_id' => (int) $job_id,
                'reason' => $reason,
            ));
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Caught by the queue processor and stored as the job error message; it is escaped when the queue table renders it.
            throw new Exception('Failed to create translated post in WPML: ' . $reason);
        }
        
        return $result;
    }
    
    /**
     * Complete WPML job and CREATE/UPDATE the translated post
     * This is the critical method that actually creates the translated content
     */
    private function complete_wpml_job_fallback($job_id, $translation) {
        global $wpdb;
        
        $this->debug_log('DEBUG', 'Starting complete_wpml_job_fallback', array(
            'job_id' => (int) $job_id,
            'translation_items' => count($translation),
        ));
        
        // Step 1: Get job info to find original post and target language
        // First get translation_id from translation_status
        $job_info = $wpdb->get_row($wpdb->prepare("
            SELECT j.job_id, j.rid, j.translated, j.translator_id,
                   ts.translation_id, ts.status as ts_status
            FROM {$wpdb->prefix}icl_translate_job j
            LEFT JOIN {$wpdb->prefix}icl_translation_status ts ON j.rid = ts.rid
            WHERE j.job_id = %d
        ", $job_id));
        
        // Diagnostic: log exactly what we got
        if ($job_info) {
            $this->debug_log('DEBUG', 'Job info loaded', array(
                'job_id' => isset($job_info->job_id) ? (int) $job_info->job_id : null,
                'rid' => $job_info->rid ?: null,
                'translation_id' => $job_info->translation_id ?: null,
                'ts_status' => $job_info->ts_status ?: null,
            ));
        } else {
            $this->debug_log('ERROR', 'Job info is NULL', array('job_id' => (int) $job_id));
        }
        
        if (!$job_info || !$job_info->translation_id) {
            // Fallback: Try to get translation_id directly from icl_translations via rid
            if ($job_info && $job_info->rid) {
                $this->debug_log('DEBUG', 'Attempting fallback: get translation_id via rid lookup', array(
                    'rid' => $job_info->rid,
                ));
                
                $fallback_translation = $wpdb->get_row($wpdb->prepare("
                    SELECT ts.translation_id, tr.trid, tr.element_id, tr.element_type, 
                           tr.language_code, tr.source_language_code
                    FROM {$wpdb->prefix}icl_translation_status ts
                    JOIN {$wpdb->prefix}icl_translations tr ON ts.translation_id = tr.translation_id
                    WHERE ts.rid = %d
                ", $job_info->rid));
                
                if ($fallback_translation && $fallback_translation->translation_id) {
                    $this->debug_log('DEBUG', 'Fallback successful: found translation_id', array(
                        'translation_id' => $fallback_translation->translation_id,
                    ));
                    $job_info->translation_id = $fallback_translation->translation_id;
                } else {
                    $this->last_wpml_fallback_error = 'No translation_status found for rid=' . $job_info->rid;
                    $this->debug_log('ERROR', 'Fallback failed: no translation_status found for rid', array(
                        'rid' => $job_info->rid,
                        'job_id' => (int) $job_id,
                    ));
                    return false;
                }
            } else {
                $this->last_wpml_fallback_error = 'Job info or translation_id not found for job_id=' . $job_id;
                $this->debug_log('ERROR', 'Could not find job info', array('job_id' => (int) $job_id));
                return false;
            }
        }
        
        // Get target translation info (the translation we're creating)
        $target_translation = $wpdb->get_row($wpdb->prepare("
            SELECT translation_id, element_id, element_type, trid, language_code, source_language_code
            FROM {$wpdb->prefix}icl_translations
            WHERE translation_id = %d
        ", $job_info->translation_id));
        
        if (!$target_translation || !$target_translation->trid) {
            $this->last_wpml_fallback_error = 'Target translation or trid not found (translation_id=' . (isset($job_info->translation_id) ? $job_info->translation_id : 'null') . ')';
            $this->debug_log('ERROR', 'Could not find target translation', array(
                'translation_id' => $job_info->translation_id,
            ));
            return false;
        }
        
        // Get original post (source_language_code is NULL for original)
        $original_translation = $wpdb->get_row($wpdb->prepare("
            SELECT element_id, element_type, language_code
            FROM {$wpdb->prefix}icl_translations
            WHERE trid = %d AND source_language_code IS NULL
        ", $target_translation->trid));
        
        if (!$original_translation) {
            $this->last_wpml_fallback_error = 'Original post not found for trid=' . $target_translation->trid;
            $this->debug_log('ERROR', 'Could not find original post for trid', array(
                'trid' => $target_translation->trid,
            ));
            return false;
        }
        
        // Combine info into job_info object
        $job_info->trid = $target_translation->trid;
        $job_info->original_post_id = $original_translation->element_id;
        $job_info->element_type = $original_translation->element_type;
        $job_info->source_lang = $original_translation->language_code;
        $job_info->target_lang = $target_translation->language_code;
        $job_info->target_element_id = $target_translation->element_id; // May already exist
        
        $this->debug_log('DEBUG', 'Job info ready', array(
            'job_id' => (int) $job_id,
            'original_post' => isset($job_info->original_post_id) ? (int) $job_info->original_post_id : null,
            'source' => $job_info->source_lang ?: null,
            'target' => $job_info->target_lang ?: null,
            'trid' => $job_info->trid ?: null,
            'element_type' => $job_info->element_type ?: null,
            'existing_target_element' => $job_info->target_element_id ?: null,
        ));

        $elementor_protect = $this->is_elementor_built_post((int) $job_info->original_post_id);
        
        // Step 2: Update icl_translate table with translations
        $updated_count = 0;
        $translated_title = '';
        $translated_body = '';
        $translated_excerpt = '';

        // Prefer exact WPML field types by tid (avoids accidentally using SEO/meta "title" fields).
        $title_tid = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT tid
             FROM {$wpdb->prefix}icl_translate
             WHERE job_id = %d
             AND field_type IN ('title','post_title','name','product_title')
             ORDER BY FIELD(field_type,'title','post_title','name','product_title')
             LIMIT 1",
            $job_id
        ));

        $body_tid = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT tid
             FROM {$wpdb->prefix}icl_translate
             WHERE job_id = %d
             AND field_type IN ('body','post_content')
             ORDER BY FIELD(field_type,'body','post_content')
             LIMIT 1",
            $job_id
        ));

        $excerpt_tid = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT tid
             FROM {$wpdb->prefix}icl_translate
             WHERE job_id = %d
             AND field_type IN ('excerpt','post_excerpt')
             ORDER BY FIELD(field_type,'excerpt','post_excerpt')
             LIMIT 1",
            $job_id
        ));

        $format_rows = $wpdb->get_results($wpdb->prepare(
            "SELECT tid, field_format FROM {$wpdb->prefix}icl_translate WHERE job_id = %d",
            $job_id
        ));
        $format_by_tid = array();
        if (is_array($format_rows)) {
            foreach ($format_rows as $fr) {
                $format_by_tid[(int) $fr->tid] = isset($fr->field_format) ? (string) $fr->field_format : '';
            }
        }
        
        foreach ($translation as $item) {
            $field_type_lower = strtolower($item['type'] ?? '');
            $translated_content = $this->prepare_translated_field_for_save($item['translated'], $field_type_lower);
            
            // Store title/body/excerpt for post creation.
            // IMPORTANT: Only accept exact title fields; do not match on substring "title" (can capture seo_title etc).
            $title_fields_exact = array('title', 'post_title', 'name', 'product_title');
            $body_fields_exact = array('body', 'post_content');
            $excerpt_fields_exact = array('excerpt', 'post_excerpt');

            $item_tid = isset($item['tid']) ? (int) $item['tid'] : 0;

            if (empty($translated_title)) {
                if ($title_tid > 0 && $item_tid === $title_tid) {
                    $translated_title = $translated_content;
                    $this->debug_log('DEBUG', 'Selected translated title by tid', array(
                        'job_id' => (int) $job_id,
                        'tid' => (int) $item_tid,
                        'field_type' => $item['type'] ?? null,
                    ));
                } elseif (in_array($field_type_lower, $title_fields_exact, true)) {
                    $translated_title = $translated_content;
                    $this->debug_log('DEBUG', 'Selected translated title by type', array(
                        'job_id' => (int) $job_id,
                        'tid' => $item_tid ?: null,
                        'field_type' => $item['type'] ?? null,
                    ));
                }
            }

            if (empty($translated_body)) {
                if ($body_tid > 0 && $item_tid === $body_tid) {
                    $translated_body = $translated_content;
                } elseif (in_array($field_type_lower, $body_fields_exact, true)) {
                    $translated_body = $translated_content;
                }
            }

            if (empty($translated_excerpt)) {
                if ($excerpt_tid > 0 && $item_tid === $excerpt_tid) {
                    $translated_excerpt = $translated_content;
                    $this->debug_log('DEBUG', 'Selected translated excerpt by tid', array(
                        'job_id' => (int) $job_id,
                        'tid' => (int) $item_tid,
                        'field_type' => $item['type'] ?? null,
                    ));
                } elseif (in_array($field_type_lower, $excerpt_fields_exact, true)) {
                    $translated_excerpt = $translated_content;
                    $this->debug_log('DEBUG', 'Selected translated excerpt by type', array(
                        'job_id' => (int) $job_id,
                        'tid' => $item_tid ?: null,
                        'field_type' => $item['type'] ?? null,
                    ));
                }
            }
            
            // Page builder widget fields are stored in post meta, not in icl_translate
            $type_prefix = $item['type'] ?? '';
            if (strpos($type_prefix, 'elementor_') === 0 || strpos($type_prefix, 'mfn_') === 0) {
                continue;
            }

            $tid_for_row = isset($item['tid']) ? (int) $item['tid'] : 0;
            $field_fmt = $tid_for_row > 0 && isset($format_by_tid[$tid_for_row]) ? $format_by_tid[$tid_for_row] : 'base64';
            $stored_translated = $this->wpml_encode_stored_field_for_icl_translate($translated_content, $field_fmt);

            if (isset($item['tid']) && !empty($item['tid'])) {
                $rows = $wpdb->update(
                $wpdb->prefix . 'icl_translate',
                array(
                        'field_data_translated' => $stored_translated,
                        'field_finished' => 1
                    ),
                    array('tid' => $item['tid']),
                    array('%s', '%d'),
                    array('%d')
                );
                if ($rows) $updated_count++;
            } else {
                // Fallback: update by job_id and field_data
                $rows = $wpdb->update(
                    $wpdb->prefix . 'icl_translate',
                    array(
                        'field_data_translated' => $stored_translated,
                    'field_finished' => 1
                ),
                array(
                    'job_id' => $job_id,
                    'field_data' => $item['original']
                ),
                array('%s', '%d'),
                array('%d', '%s')
            );
                if ($rows) $updated_count++;
            }
        }
        
        $this->debug_log('DEBUG', 'icl_translate updated', array(
            'job_id' => (int) $job_id,
            'updated_fields' => (int) $updated_count,
            'has_title' => !empty($translated_title),
            'has_body' => !empty($translated_body),
            'has_excerpt' => !empty($translated_excerpt),
        ));
        $this->job_log(Lumo_AITR_Lite_Job_Logger::STEP_COMPLETE, 
            'icl_translate: ' . $updated_count . ' fields written | title=' . (!empty($translated_title) ? 'YES' : 'NO') . ' body=' . (!empty($translated_body) ? 'YES(' . strlen($translated_body) . 'ch)' : 'NO') . ' excerpt=' . (!empty($translated_excerpt) ? 'YES(' . strlen($translated_excerpt) . 'ch)' : 'NO'),
            null, 'info', 96);
        
        // ── Sync package-string translations to icl_string_translations ──
        // WPML reads package strings from icl_string_translations on the frontend.
        // Our fallback path doesn't call WPML's save_translation(), so we must
        // push the translated values there ourselves.
        $pkg_synced = $this->sync_package_strings_to_icl_string_translations(
            $job_id, $job_info->target_lang
        );
        if ($pkg_synced > 0) {
            $this->job_log(Lumo_AITR_Lite_Job_Logger::STEP_COMPLETE,
                'Package strings synced to icl_string_translations: ' . $pkg_synced . ' strings',
                null, 'success', 97);
        }

        // ── Non-post types (packages, strings): skip post creation entirely ──
        // Packages live in icl_string_translations, not in wp_posts.
        // We only need to mark the WPML job as complete and fire hooks
        // so WPML syncs icl_translate → icl_string_translations itself.
        $is_post_element = (strpos($job_info->element_type, 'post_') === 0);

        if (!$is_post_element) {
            $this->job_log(Lumo_AITR_Lite_Job_Logger::STEP_COMPLETE,
                'Non-post element (' . $job_info->element_type . ') — skipping post creation, updating WPML status only',
                null, 'info', 96);

            if ($job_info->rid) {
                $ts_exists = $wpdb->get_var($wpdb->prepare(
                    "SELECT COUNT(*) FROM {$wpdb->prefix}icl_translation_status WHERE rid = %d",
                    $job_info->rid
                ));
                if ($ts_exists) {
                    $wpdb->update(
                        $wpdb->prefix . 'icl_translation_status',
                        array('status' => 10, 'needs_update' => 0),
                        array('rid' => $job_info->rid),
                        array('%d', '%d'),
                        array('%d')
                    );
                }
            }

            $wpdb->update(
                $wpdb->prefix . 'icl_translate_job',
                array('translated' => 1),
                array('job_id' => $job_id),
                array('%d'),
                array('%d')
            );

            try {
                do_action('wpml_tm_job_completed', $job_id);
            } catch (Exception $e) {
                $this->debug_log('ERROR', 'wpml_tm_job_completed (package) failed: ' . $e->getMessage());
            } catch (Error $e) {
                $this->debug_log('ERROR', 'wpml_tm_job_completed (package) error: ' . $e->getMessage());
            }

            try {
                if (function_exists('icl_cache_clear')) {
                    icl_cache_clear();
                }
            } catch (Exception $e) { /* non-critical */ }

            $this->job_log(Lumo_AITR_Lite_Job_Logger::STEP_COMPLETE,
                'Package/string job #' . $job_id . ' completed — WPML hook fired',
                null, 'success', 100);

            return true;
        }

        // Step 3: Check if translated post already exists
        // First check if we already have element_id from target_translation
        $translated_post_id = null;
        
        if (!empty($job_info->target_element_id)) {
            // Check if this post actually exists
            $post_exists = $wpdb->get_var($wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE ID = %d", $job_info->target_element_id));
            if ($post_exists) {
                $translated_post_id = $job_info->target_element_id;
                lumoaitr_lite_log('[Lumo AI Translator] Found existing translated post from translation record: ' . $translated_post_id);
            }
        }
        
        // Fallback: query icl_translations
        if (!$translated_post_id) {
            $existing_translation = $wpdb->get_row($wpdb->prepare("
                SELECT element_id 
                FROM {$wpdb->prefix}icl_translations 
                WHERE trid = %d AND language_code = %s AND element_id IS NOT NULL
            ", $job_info->trid, $job_info->target_lang));
            
            if ($existing_translation && $existing_translation->element_id) {
                $post_exists = $wpdb->get_var($wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE ID = %d", $existing_translation->element_id));
                if ($post_exists) {
                    $translated_post_id = $existing_translation->element_id;
                    lumoaitr_lite_log('[Lumo AI Translator] Found existing translated post from trid lookup: ' . $translated_post_id);
                }
            }
        }

        // For WPBakery / page-builder pages we must compile the translated content
        // ourselves: take the original post_content (shortcode structure) and replace
        // each registered package-string with its translation from icl_translate.
        // WPML does NOT apply runtime string translation to separate translated posts.
        // phpcs:disable WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- 'package-string-%' is a fixed WPML field_type prefix, not user input.
        $has_pkg_fields = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}icl_translate
             WHERE job_id = %d AND field_type LIKE 'package-string-%%'",
            $job_id
        ));
        // phpcs:enable WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery

        $compiled_pkg_content = null;
        if ($has_pkg_fields > 0) {
            $compiled_pkg_content = $this->compile_page_builder_content(
                $job_id, (int) $job_info->original_post_id, $job_info->target_lang
            );
        }
        
        if ($translated_post_id) {
            // Update existing translated post
            lumoaitr_lite_log('[Lumo AI Translator] Updating existing translated post: ' . $translated_post_id);
            
            // Use direct DB update to avoid WPML hooks
            $post_update = array(
                'post_status' => 'publish',
                'post_modified' => current_time('mysql'),
                'post_modified_gmt' => current_time('mysql', true),
            );
            if (!empty($translated_title)) {
                $post_update['post_title'] = $translated_title;
            }
            if ($compiled_pkg_content !== null) {
                $post_update['post_content'] = $compiled_pkg_content;
            } elseif (!empty($translated_body)) {
                $post_update['post_content'] = $translated_body;
            }
            if (!empty($translated_excerpt)) {
                $post_update['post_excerpt'] = $translated_excerpt;
            }

            $current_slug = $wpdb->get_var($wpdb->prepare("SELECT post_name FROM {$wpdb->posts} WHERE ID = %d", $translated_post_id));
            $orig_slug = $wpdb->get_var($wpdb->prepare("SELECT post_name FROM {$wpdb->posts} WHERE ID = %d", $job_info->original_post_id));
            // Regenerate slug when missing (otherwise get_permalink() falls back to ?page_id= on pretty URLs),
            // or when WPML used a short hex placeholder slug at creation time.
            // When "Keep original URL slug" is on, always sync slug to the source post.
            $slug_missing = ($current_slug === null || $current_slug === '');
            $slug_placeholder = (is_string($current_slug) && preg_match('/^[a-f0-9]{2}-[a-f0-9]{2}/', $current_slug));
            $force_original_slug = $this->should_keep_original_slug();
            if ($force_original_slug || $slug_missing || $slug_placeholder) {
                $post_update['post_name'] = $this->generate_translated_slug(
                    $translated_title ?: '', $orig_slug ?: '', $job_info->original_post_id, $job_info->target_lang
                );
            }

            $wpdb->update(
                $wpdb->posts,
                $post_update,
                array('ID' => $translated_post_id)
            );
        
            clean_post_cache($translated_post_id);
            lumoaitr_lite_log('[Lumo AI Translator] Updated existing translated post: ' . $translated_post_id);
            $slug_note = !empty($post_update['post_name'])
                ? (' slug=' . $post_update['post_name'] . ($force_original_slug ? ' (kept original)' : ''))
                : '';
            $this->job_log(Lumo_AITR_Lite_Job_Logger::STEP_COMPLETE, 
                'Updated existing post #' . $translated_post_id . ' | title=' . (!empty($post_update['post_title']) ? 'YES' : 'NO') . ' content=' . (!empty($post_update['post_content']) ? 'YES' : 'NO') . ' excerpt=' . (!empty($post_update['post_excerpt']) ? 'YES' : 'NO') . $slug_note,
                null, 'success', 97);
            
        } else {
            // Create new translated post - USE DIRECT DB INSERT to avoid WPML hooks
            lumoaitr_lite_log('[Lumo AI Translator] Creating new translated post for language: ' . $job_info->target_lang);
            
            // Get original post data
            $original_post = get_post($job_info->original_post_id);
            if (!$original_post) {
                $this->last_wpml_fallback_error = 'Original post not found: post_id=' . $job_info->original_post_id;
                lumoaitr_lite_log('[Lumo AI Translator] Original post not found: ' . $job_info->original_post_id);
                return false;
            }
            
            lumoaitr_lite_log('[Lumo AI Translator] Original post: ID=' . $original_post->ID . 
                      ', type=' . $original_post->post_type . 
                      ', title=' . mb_substr($original_post->post_title, 0, 50) . '...' .
                      ', status=' . $original_post->post_status);
            
            $element_type = $job_info->element_type ?: 'post_' . $original_post->post_type;
            
            // Critical: Check if there's already a translation record that needs element_id
            $existing_translation_record = $wpdb->get_row($wpdb->prepare("
                SELECT translation_id, element_id FROM {$wpdb->prefix}icl_translations 
                WHERE trid = %d AND language_code = %s
            ", $job_info->trid, $job_info->target_lang));
            
            // Direct DB insert to create post (bypasses ALL WordPress and WPML hooks)
            $post_title = !empty($translated_title) ? $translated_title : $original_post->post_title;
            $post_content = ($compiled_pkg_content !== null)
                ? $compiled_pkg_content
                : (!empty($translated_body) ? $translated_body : $original_post->post_content);
            // Never leave the source-language excerpt on a new translation.
            $post_excerpt = !empty($translated_excerpt) ? $translated_excerpt : '';
            $post_name = $this->generate_translated_slug($post_title, $original_post->post_name, $job_info->original_post_id, $job_info->target_lang);
            
            $insert_result = $wpdb->insert(
                $wpdb->posts,
                array(
                    'post_author' => $original_post->post_author,
                    'post_date' => current_time('mysql'),
                    'post_date_gmt' => current_time('mysql', true),
                    'post_content' => $post_content,
                    'post_title' => $post_title,
                    'post_excerpt' => $post_excerpt,
                    'post_status' => 'publish',
                    'comment_status' => $original_post->comment_status,
                    'ping_status' => $original_post->ping_status,
                    'post_password' => '',
                    'post_name' => $post_name,
                    'to_ping' => '',
                    'pinged' => '',
                    'post_modified' => current_time('mysql'),
                    'post_modified_gmt' => current_time('mysql', true),
                    'post_content_filtered' => '',
                    'post_parent' => 0,
                    'guid' => '',
                    'menu_order' => $original_post->menu_order,
                    'post_type' => $original_post->post_type,
                    'post_mime_type' => '',
                    'comment_count' => 0
                ),
                array('%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%d', '%s', '%s', '%d')
            );
            
            if ($insert_result === false) {
                $this->last_wpml_fallback_error = 'DB insert failed: ' . $wpdb->last_error;
                lumoaitr_lite_log('[Lumo AI Translator] Failed to create post via direct DB: ' . $wpdb->last_error);
                return false;
            }
            
            $translated_post_id = $wpdb->insert_id;
            
            if (!$translated_post_id || $translated_post_id == 0) {
                $this->last_wpml_fallback_error = 'Insert returned invalid post ID (0 or null)';
                lumoaitr_lite_log('[Lumo AI Translator] Insert succeeded but got invalid post ID: ' . $translated_post_id);
                lumoaitr_lite_log('[Lumo AI Translator] Last query: ' . $wpdb->last_query);
                return false;
            }
            
            // Verify the post was actually created
            $verify_post = $wpdb->get_var($wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE ID = %d", $translated_post_id));
            if (!$verify_post) {
                $this->last_wpml_fallback_error = 'Post not found in DB after insert, ID=' . $translated_post_id;
                lumoaitr_lite_log('[Lumo AI Translator] Post insert claimed success but post not found in DB: ' . $translated_post_id);
                return false;
            }
            
            lumoaitr_lite_log('[Lumo AI Translator] Verified post exists in database: ID=' . $translated_post_id);
            
            // Update GUID
            $guid = get_site_url() . '/?p=' . $translated_post_id;
            $wpdb->update($wpdb->posts, array('guid' => $guid), array('ID' => $translated_post_id), array('%s'), array('%d'));
            
            lumoaitr_lite_log('[Lumo AI Translator] Created new translated post: ' . $translated_post_id . ' in language: ' . $job_info->target_lang);
            
            // Register translation with WPML
            if ($existing_translation_record && $existing_translation_record->translation_id) {
                // Update existing record with new element_id
                $rows_updated = $wpdb->update(
                    $wpdb->prefix . 'icl_translations',
                    array('element_id' => $translated_post_id),
                    array('translation_id' => $existing_translation_record->translation_id),
                    array('%d'),
                    array('%d')
                );
                lumoaitr_lite_log('[Lumo AI Translator] Updated existing translation record (ID: ' . $existing_translation_record->translation_id . ') with element_id: ' . $translated_post_id . ', rows=' . $rows_updated);
                
                // Verify the update
                $verify_element = $wpdb->get_var($wpdb->prepare(
                    "SELECT element_id FROM {$wpdb->prefix}icl_translations WHERE translation_id = %d",
                    $existing_translation_record->translation_id
                ));
                if ($verify_element != $translated_post_id) {
                    lumoaitr_lite_log('[Lumo AI Translator] WARNING: element_id verification failed! Expected=' . $translated_post_id . ', Got=' . $verify_element);
                } else {
                    lumoaitr_lite_log('[Lumo AI Translator] element_id verification passed');
                }
            } else {
                // Insert new translation record
                lumoaitr_lite_log('[Lumo AI Translator] No existing translation record found, creating new one...');
                lumoaitr_lite_log('[Lumo AI Translator] Data: element_type=' . $element_type . ', element_id=' . $translated_post_id . ', trid=' . $job_info->trid . ', lang=' . $job_info->target_lang);
                
                $insert_result = $wpdb->insert(
                    $wpdb->prefix . 'icl_translations',
                    array(
                        'element_type' => $element_type,
                        'element_id' => $translated_post_id,
                        'trid' => $job_info->trid,
                        'language_code' => $job_info->target_lang,
                        'source_language_code' => $job_info->source_lang
                    ),
                    array('%s', '%d', '%d', '%s', '%s')
                );
                
                if ($insert_result === false) {
                    lumoaitr_lite_log('[Lumo AI Translator] Failed to insert translation record: ' . $wpdb->last_error);
                } else {
                    lumoaitr_lite_log('[Lumo AI Translator] Inserted new translation record in icl_translations, insert_id=' . $wpdb->insert_id);
                }
            }
            
            // Copy post meta from original
            $this->copy_post_meta($job_info->original_post_id, $translated_post_id);
            
            // Copy taxonomies (categories, tags, product_cat, etc.)
            $this->copy_post_taxonomies($job_info->original_post_id, $translated_post_id);
            
            // Clear caches
            clean_post_cache($translated_post_id);
            
            lumoaitr_lite_log('[Lumo AI Translator] New translated post created successfully: ID=' . $translated_post_id);
            $this->job_log(Lumo_AITR_Lite_Job_Logger::STEP_COMPLETE, 
                'Created new post #' . $translated_post_id . ' for language ' . $job_info->target_lang,
                null, 'success', 97);
        }
        
        // Step 4: Update translation_status to complete (status = 10)
        // Note: translation_id in icl_translation_status refers to icl_translations.translation_id, NOT post_id
        if ($job_info->rid) {
            // Critical: Check if translation_status record exists first
            $ts_exists = $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}icl_translation_status WHERE rid = %d",
                $job_info->rid
            ));
            
            if ($ts_exists) {
                $rows_updated = $wpdb->update(
                $wpdb->prefix . 'icl_translation_status',
                    array(
                        'status' => 10, // 10 = complete in WPML
                        'needs_update' => 0
                    ),
                array('rid' => $job_info->rid),
                    array('%d', '%d'),
                    array('%d')
                );
                lumoaitr_lite_log('[Lumo AI Translator] Updated translation_status to complete (status=10), rows=' . $rows_updated);
            } else {
                lumoaitr_lite_log('[Lumo AI Translator] No translation_status record found for rid=' . $job_info->rid . ', creating one...');
                // Create the translation_status record if it doesn't exist
                $wpdb->insert(
                    $wpdb->prefix . 'icl_translation_status',
                    array(
                        'rid' => $job_info->rid,
                        'translation_id' => $job_info->translation_id,
                        'status' => 10, // 10 = complete in WPML
                        'needs_update' => 0
                    ),
                    array('%d', '%d', '%d', '%d')
                );
                lumoaitr_lite_log('[Lumo AI Translator] Created new translation_status record');
            }
        }
        
        // Step 5: Update job status
        $rows_job = $wpdb->update(
            $wpdb->prefix . 'icl_translate_job',
            array('translated' => 1),
            array('job_id' => $job_id),
                array('%d'),
                array('%d')
            );
        lumoaitr_lite_log('[Lumo AI Translator] Updated job status to translated, rows=' . $rows_job);
        
        // Step 6: Critical - Update icl_translations to link element_id
        // This is what makes WPML recognize the translation exists
        if ($translated_post_id && $job_info->translation_id) {
            $rows_trans = $wpdb->update(
                $wpdb->prefix . 'icl_translations',
                array('element_id' => $translated_post_id),
                array('translation_id' => $job_info->translation_id),
                array('%d'),
                array('%d')
            );
            lumoaitr_lite_log('[Lumo AI Translator] Updated icl_translations.element_id=' . $translated_post_id . ' for translation_id=' . $job_info->translation_id . ', rows=' . $rows_trans);
        }
        
        // Step 7: Trigger WPML hooks (wrapped in try-catch)
        try {
        do_action('wpml_tm_job_completed', $job_id);
            lumoaitr_lite_log('[Lumo AI Translator] wpml_tm_job_completed action triggered');
        } catch (Exception $e) {
            lumoaitr_lite_log('[Lumo AI Translator] wpml_tm_job_completed failed: ' . $e->getMessage());
        } catch (Error $e) {
            lumoaitr_lite_log('[Lumo AI Translator] wpml_tm_job_completed error: ' . $e->getMessage());
        }
        
        // Step 8: Clear WPML caches to ensure changes are visible
        try {
            if (function_exists('icl_cache_clear')) {
                icl_cache_clear();
                lumoaitr_lite_log('[Lumo AI Translator] WPML cache cleared');
            }
        } catch (Exception $e) {
            lumoaitr_lite_log('[Lumo AI Translator] Cache clear failed: ' . $e->getMessage());
        }
        
        // Step 9: Verification - Confirm translation is properly registered in WPML
        $verification = $wpdb->get_row($wpdb->prepare("
            SELECT tr.element_id, tr.language_code, ts.status, tj.translated
            FROM {$wpdb->prefix}icl_translations tr
            LEFT JOIN {$wpdb->prefix}icl_translation_status ts ON tr.translation_id = ts.translation_id
            LEFT JOIN {$wpdb->prefix}icl_translate_job tj ON ts.rid = tj.rid
            WHERE tr.translation_id = %d
        ", $job_info->translation_id));
        
        if ($verification) {
            lumoaitr_lite_log('[Lumo AI Translator] VERIFICATION: element_id=' . ($verification->element_id ?: 'NULL') . 
                      ', language=' . ($verification->language_code ?: 'NULL') .
                      ', status=' . ($verification->status ?: 'NULL') .
                      ', translated=' . ($verification->translated ?: 'NULL'));
            
            // Check if everything is correct
            if (empty($verification->element_id)) {
                lumoaitr_lite_log('[Lumo AI Translator] WARNING: element_id is still NULL after update!');
            }
            if ($verification->status != 10) {
                lumoaitr_lite_log('[Lumo AI Translator] WARNING: status is not 10 (complete)!');
            }
        } else {
            lumoaitr_lite_log('[Lumo AI Translator] WARNING: Could not verify translation registration');
        }
        
        lumoaitr_lite_log('[Lumo AI Translator] Job ' . $job_id . ' completed. Translated post ID: ' . $translated_post_id);
        $this->job_log(Lumo_AITR_Lite_Job_Logger::STEP_COMPLETE, 
            'WPML registration done | post #' . $translated_post_id,
            null, 'success', 98);

        // Elementor: apply translated widget texts into _elementor_data JSON
        if ($translated_post_id && $elementor_protect && !empty($job_info->original_post_id)) {
            $el_translations = array();
            foreach ($translation as $item) {
                if (isset($item['type']) && strpos($item['type'], 'elementor_') === 0 && !empty($item['translated'])) {
                    $el_translations[$item['type']] = $item['translated'];
                }
            }
            $this->job_log(Lumo_AITR_Lite_Job_Logger::STEP_COMPLETE, 
                'Elementor apply: found ' . count($el_translations) . ' translated widget fields', null, 'info');
            $orig_el_raw = get_post_meta((int) $job_info->original_post_id, '_elementor_data', true);
            if (!empty($el_translations) && is_string($orig_el_raw) && $orig_el_raw !== '') {
                $orig_el = json_decode($orig_el_raw, true);
                if (is_array($orig_el)) {
                    $translated_el = $this->apply_elementor_translations($orig_el, $el_translations);
                    $encoded = wp_json_encode($translated_el);
                    if ($encoded) {
                        update_post_meta((int) $translated_post_id, '_elementor_data', wp_slash($encoded));
                        delete_post_meta((int) $translated_post_id, '_elementor_element_cache');
                        delete_post_meta((int) $translated_post_id, '_elementor_css');
                        clean_post_cache((int) $translated_post_id);
                        $this->job_log(Lumo_AITR_Lite_Job_Logger::STEP_COMPLETE, 
                            'Elementor _elementor_data UPDATED on post #' . $translated_post_id . ' with ' . count($el_translations) . ' fields',
                            null, 'success');
                    }
                }
            } elseif (is_string($orig_el_raw) && $orig_el_raw !== '' && empty($el_translations)) {
                update_post_meta((int) $translated_post_id, '_elementor_data', wp_slash($orig_el_raw));
                delete_post_meta((int) $translated_post_id, '_elementor_element_cache');
                clean_post_cache((int) $translated_post_id);
                $this->job_log(Lumo_AITR_Lite_Job_Logger::STEP_COMPLETE, 
                    'Elementor: no widget translations found, copied original _elementor_data', null, 'warning');
            }
        }

        // Muffin Builder (BeTheme): apply translated texts into mfn-page-items
        $mfn_protect = $this->is_muffin_built_post((int) $job_info->original_post_id);
        if ($translated_post_id && $mfn_protect && !empty($job_info->original_post_id)) {
            // Collect translations from BOTH sources:
            // 1) WPML PB fields: type = "field-mfn-page-items-0-0-title" etc.
            // 2) Our own extraction: type = "mfn_section_0_content" etc.
            $wpml_pb_mfn = array();
            $own_mfn = array();
            foreach ($translation as $item) {
                if (!isset($item['type']) || empty($item['translated'])) continue;
                if ($item['translated'] === $item['original']) continue;
                if (strpos($item['type'], 'field-mfn-page-items-') === 0) {
                    $path = $this->decode_wpml_mfn_field_path($item['type']);
                    if ($path && !empty($path)) {
                        $wpml_pb_mfn[] = array('path' => $path, 'value' => $item['translated'], 'field' => $item['type']);
                    }
                } elseif (strpos($item['type'], 'mfn_') === 0) {
                    $own_mfn[$item['type']] = $item['translated'];
                }
            }

            $this->job_log(Lumo_AITR_Lite_Job_Logger::STEP_COMPLETE,
                'Muffin apply: WPML-PB=' . count($wpml_pb_mfn) . ' own=' . count($own_mfn) . ' fields', null, 'info');

            $orig_mfn = $this->get_mfn_page_items((int) $job_info->original_post_id);

            if (!empty($wpml_pb_mfn) && is_array($orig_mfn) && !empty($orig_mfn)) {
                $applied = 0;
                $failed_paths = array();
                foreach ($wpml_pb_mfn as $t) {
                    if ($this->set_nested_array_value($orig_mfn, $t['path'], $t['value'])) {
                        $applied++;
                    } else {
                        $failed_paths[] = implode('.', $t['path']);
                    }
                }
                update_post_meta((int) $translated_post_id, 'mfn-page-items', $orig_mfn);
                $seo = $this->rebuild_mfn_seo($orig_mfn);
                update_post_meta((int) $translated_post_id, 'mfn-page-items-seo', $seo);
                $orig_preview = get_post_meta((int) $job_info->original_post_id, 'mfn-builder-preview', true);
                if ($orig_preview) {
                    update_post_meta((int) $translated_post_id, 'mfn-builder-preview', $orig_mfn);
                }
                clean_post_cache((int) $translated_post_id);
                $log_msg = 'Muffin WPML-PB reassembly: applied ' . $applied . '/' . count($wpml_pb_mfn) . ' translations to mfn-page-items on post #' . $translated_post_id;
                if (!empty($failed_paths)) {
                    $log_msg .= ' | failed paths: ' . implode(', ', array_slice($failed_paths, 0, 5));
                }
                $this->job_log(Lumo_AITR_Lite_Job_Logger::STEP_COMPLETE, $log_msg, null, $applied > 0 ? 'success' : 'warning');
            } elseif (!empty($own_mfn) && is_array($orig_mfn) && !empty($orig_mfn)) {
                $translated_mfn = $this->apply_muffin_translations($orig_mfn, $own_mfn);
                update_post_meta((int) $translated_post_id, 'mfn-page-items', $translated_mfn);
                $seo = $this->rebuild_mfn_seo($translated_mfn);
                update_post_meta((int) $translated_post_id, 'mfn-page-items-seo', $seo);
                $orig_preview = get_post_meta((int) $job_info->original_post_id, 'mfn-builder-preview', true);
                if ($orig_preview) {
                    update_post_meta((int) $translated_post_id, 'mfn-builder-preview', $translated_mfn);
                }
                clean_post_cache((int) $translated_post_id);
                $this->job_log(Lumo_AITR_Lite_Job_Logger::STEP_COMPLETE,
                    'Muffin own-extraction: applied ' . count($own_mfn) . ' translations on post #' . $translated_post_id, null, 'success');
            } else {
                if (is_array($orig_mfn) && !empty($orig_mfn)) {
                    update_post_meta((int) $translated_post_id, 'mfn-page-items', $orig_mfn);
                    $seo = get_post_meta((int) $job_info->original_post_id, 'mfn-page-items-seo', true);
                    if ($seo) update_post_meta((int) $translated_post_id, 'mfn-page-items-seo', $seo);
                }
                $this->job_log(Lumo_AITR_Lite_Job_Logger::STEP_COMPLETE,
                    'Muffin: no translated PB fields found — copied original mfn-page-items', null, 'warning');
            }
        }

        // Step 10: Merge custom fields / page builder fields into translated post
        // phpcs:disable WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- 'field-%' is a fixed WPML field_type prefix, not user input.
        $wpml_has_pb_fields = (bool) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}icl_translate WHERE job_id = %d AND field_type LIKE 'field-%%'", $job_id
        ));
        // phpcs:enable WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery
        $skip_custom_merge = $elementor_protect && !$wpml_has_pb_fields;
        
        $this->job_log(Lumo_AITR_Lite_Job_Logger::STEP_COMPLETE, 
            'Step10 merge: elementor_protect=' . ($elementor_protect ? 'Y' : 'N') 
            . ' wpml_has_pb_fields=' . ($wpml_has_pb_fields ? 'Y' : 'N') 
            . ' skip_merge=' . ($skip_custom_merge ? 'Y' : 'N')
            . ' translated_post=' . ($translated_post_id ?: 'NONE'),
            null, 'info');
        
        if ($translated_post_id && !$skip_custom_merge && function_exists('wpml_tm_load_job_factory') && class_exists('WPML_Element_Translation_Package')) {
            try {
                $job_factory = wpml_tm_load_job_factory();
                $wpml_job = $job_factory ? $job_factory->get_translation_job($job_id, true, 0) : null;
                $el_count = ($wpml_job && isset($wpml_job->elements)) ? count((array) $wpml_job->elements) : 0;
                $this->job_log(Lumo_AITR_Lite_Job_Logger::STEP_COMPLETE, 
                    'WPML get_translation_job: ' . ($wpml_job ? 'OK' : 'NULL') . ' elements=' . $el_count . ' translated=' . ($wpml_job ? ($wpml_job->translated ?? '?') : '?'),
                    null, 'info');
                if ($wpml_job && $el_count > 0) {
                    $package_helper = new WPML_Element_Translation_Package();
                    $custom_fields = class_exists('\WPML\TM\Settings\Repository')
                        ? \WPML\TM\Settings\Repository::getCustomFields()
                        : array();
                    if (!is_array($custom_fields)) {
                        $custom_fields = array();
                    }
                    $package_helper->save_job_custom_fields($wpml_job, (int) $translated_post_id, $custom_fields);
                    clean_post_cache((int) $translated_post_id);
                    $this->job_log(Lumo_AITR_Lite_Job_Logger::STEP_COMPLETE, 'WPML save_job_custom_fields OK — PB content merged by WPML (' . $el_count . ' elements)', null, 'success');
                } else {
                    $this->job_log(Lumo_AITR_Lite_Job_Logger::STEP_COMPLETE, 
                        'WPML job or elements empty — trying direct field merge as fallback',
                        null, 'warning');
                    // Fallback: directly reassemble mfn-page-items from icl_translate
                    if ($wpml_has_pb_fields && $translated_post_id) {
                        // phpcs:disable WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- 'field-%' is a fixed WPML field_type prefix, not user input.
                        $finished_fields = $wpdb->get_results($wpdb->prepare(
                            "SELECT field_type, field_data_translated FROM {$wpdb->prefix}icl_translate WHERE job_id = %d AND field_finished = 1 AND field_type LIKE 'field-%%'",
                            $job_id
                        ));
                        // phpcs:enable WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery
                        if (!empty($finished_fields)) {
                            do_action('wpml_tm_job_completed', $job_id);
                            clean_post_cache((int) $translated_post_id);
                            $this->job_log(Lumo_AITR_Lite_Job_Logger::STEP_COMPLETE, 
                                'Re-triggered wpml_tm_job_completed with ' . count($finished_fields) . ' finished PB fields',
                                null, 'info');
                        }
                    }
                }
            } catch (Exception $e) {
                $this->job_log(Lumo_AITR_Lite_Job_Logger::STEP_COMPLETE, 'WPML save_job_custom_fields FAILED: ' . $e->getMessage(), null, 'error');
                $this->debug_log('ERROR', 'WPML save_job_custom_fields failed', array('message' => $e->getMessage()));
            } catch (Error $e) {
                $this->job_log(Lumo_AITR_Lite_Job_Logger::STEP_COMPLETE, 'WPML save_job_custom_fields FATAL: ' . $e->getMessage(), null, 'error');
                $this->debug_log('ERROR', 'WPML save_job_custom_fields fatal', array('message' => $e->getMessage()));
            }
        } else {
            $reason = !$translated_post_id ? 'no translated post' : ($skip_custom_merge ? 'Elementor without WPML PB fields' : 'WPML functions missing');
            $this->job_log(Lumo_AITR_Lite_Job_Logger::STEP_COMPLETE, 'Skipped WPML custom field merge: ' . $reason, null, 'info');
        }

        // Fire wpml_pro_translation_completed so third-party integrations
        // (like QA Engine response translation) can process the completed job.
        // NOTE: SEO meta is applied AFTER this hook — WPML/Yoast listeners can
        // overwrite custom fields during the hook and used to wipe SEO titles.
        if ($translated_post_id) {
            try {
                $completed_fields = array();
                $icl_rows = $wpdb->get_results($wpdb->prepare(
                    "SELECT field_type, field_data_translated, field_format
                     FROM {$wpdb->prefix}icl_translate
                     WHERE job_id = %d AND field_finished = 1",
                    $job_id
                ));
                foreach ($icl_rows as $r) {
                    $decoded = $r->field_data_translated;
                    if ($r->field_format === 'base64' && $decoded) {
                        $decoded = base64_decode($decoded);
                    }
                    $completed_fields[$r->field_type] = array('data' => $decoded);
                }
                $job_obj = new \stdClass();
                $job_obj->job_id = $job_id;
                $job_obj->original_doc_id = $job_info->original_post_id ?? 0;
                do_action('wpml_pro_translation_completed', (int) $translated_post_id, $completed_fields, $job_obj);
            } catch (\Exception $e) {
                // Non-critical; log and continue
            } catch (\Error $e) {
                // Non-critical; log and continue
            }
        }

        // Explicitly write Yoast / Rank Math / Rank Rocket SEO meta LAST.
        // WPML field types like field-_yoast_wpseo_title-0 are unreliable for meta merge alone,
        // and wpml_pro_translation_completed may reset SEO title back to %%title%% / post title.
        if ($translated_post_id && class_exists('Lumo_AITR_Lite_SEO_Meta')) {
            $seo_written = Lumo_AITR_Lite_SEO_Meta::apply_translations_to_post((int) $translated_post_id, $translation);
            $seo_titles = Lumo_AITR_Lite_SEO_Meta::finalize_primary_seo_titles((int) $translated_post_id, $translation);
            if ($seo_written > 0 || $seo_titles > 0) {
                $this->job_log(
                    Lumo_AITR_Lite_Job_Logger::STEP_COMPLETE,
                    'SEO meta applied last: fields=' . (int) $seo_written . ' titles_forced=' . (int) $seo_titles . ' (Yoast / Rank Math / Rank Rocket)',
                    null,
                    'success'
                );
            } else {
                $this->job_log(
                    Lumo_AITR_Lite_Job_Logger::STEP_COMPLETE,
                    'SEO meta apply: no SEO fields present in translation payload',
                    null,
                    'warning'
                );
            }
        }

        // Final slug sync AFTER WPML hooks (same reason as SEO): keep source URL path.
        if ($translated_post_id && !empty($job_info->original_post_id)) {
            $final_slug = $this->finalize_translated_post_slug(
                (int) $translated_post_id,
                (int) $job_info->original_post_id,
                $translated_title ?: '',
                isset($job_info->target_lang) ? (string) $job_info->target_lang : ''
            );
            if (is_string($final_slug) && $final_slug !== '') {
                $this->job_log(
                    Lumo_AITR_Lite_Job_Logger::STEP_COMPLETE,
                    'Slug forced to original: ' . $final_slug,
                    null,
                    'success'
                );
            } elseif ($this->should_keep_original_slug()) {
                $this->job_log(
                    Lumo_AITR_Lite_Job_Logger::STEP_COMPLETE,
                    'Slug already matches original (keep_original_slug=yes)',
                    null,
                    'info'
                );
            }
        }

        $this->job_log(Lumo_AITR_Lite_Job_Logger::STEP_COMPLETE, 
            'JOB DONE | post=#' . ($translated_post_id ?: '?') . ' | PB=' . ($elementor_protect ? 'Elementor' : ($mfn_protect ? 'Muffin' : 'none')) . ' | wpml_pb_fields=' . ($wpml_has_pb_fields ? 'Y' : 'N'),
            null, 'success', 100);
        
        return $translated_post_id;
    }
    
    /**
     * Reload content from WPML icl_translate table
     * FIXED: Properly decode base64 + ZLIB compressed WPML data
     */
    private function reload_content_from_wpml($job_id) {
        global $wpdb;
        
        lumoaitr_lite_log('[Lumo AI Translator] Reloading content from WPML for job: ' . $job_id);
        
        // Get all translatable fields for this job
        $job_elements = $wpdb->get_results($wpdb->prepare("
            SELECT field_type, field_data, field_data_translated, field_finished, tid
            FROM {$wpdb->prefix}icl_translate
            WHERE job_id = %d
            ORDER BY FIELD(field_type, 'title', 'post_title', 'name', 'product_title', 'body', 'post_content', 'excerpt', 'post_excerpt'),
                     tid ASC
        ", $job_id));
        
        if (!$job_elements) {
            lumoaitr_lite_log('[Lumo AI Translator] No elements found in icl_translate for job: ' . $job_id);
            return array();
        }
        
        $content = array();
        $skipped_types = array();
        
        // CRITICAL: Load ALL fields with data, regardless of finished status
        foreach ($job_elements as $element) {
            if (!empty($element->field_data)) {
                // FIXED: Properly decode WPML's base64+zlib format
                $field_data = $this->decode_wpml_field_data($element->field_data);
                
                // Skip certain field types that don't need translation
                $skip_patterns = array(
                    'should_translate_media_',
                    'original_id',
                    '_wp_attachment_',
                    'field_type_',
                    'md5_',
                );
                
                $should_skip = false;
                foreach ($skip_patterns as $pattern) {
                    if (strpos($element->field_type, $pattern) === 0) {
                        $should_skip = true;
                        $skipped_types[] = $element->field_type;
                        break;
                    }
                }
                
                // Skip pure numeric content
                if (!$should_skip && is_numeric(trim($field_data))) {
                    $should_skip = true;
                    $skipped_types[] = $element->field_type . ' (numeric)';
                }
                
                // Skip empty or too short content
                if (!$should_skip && strlen(trim($field_data)) < 2) {
                    $should_skip = true;
                }
                
                if (!$should_skip) {
                    $content[] = array(
                        'type' => $element->field_type,
                        'content' => $field_data,
                        'tid' => $element->tid
                    );
                }
            }
        }
        
        lumoaitr_lite_log('[Lumo AI Translator] Reloaded ' . count($content) . ' fields from WPML (skipped: ' . count($skipped_types) . ')');
        
        // Fallback: if still empty somehow, load EVERYTHING
        if (empty($content)) {
            lumoaitr_lite_log('[Lumo AI Translator] No translatable content found, loading raw fields...');
            
            foreach ($job_elements as $element) {
                if (!empty($element->field_data)) {
                    $field_data = $element->field_data;
                    if (base64_encode(base64_decode($field_data, true)) === $field_data) {
                        $field_data = base64_decode($field_data);
                    }
                    
                    $content[] = array(
                        'type' => $element->field_type,
                        'content' => $field_data,
                        'tid' => $element->tid
                    );
                    
                    // Reset field_finished to allow re-translation
                    $wpdb->update(
                        $wpdb->prefix . 'icl_translate',
                        array('field_finished' => 0, 'field_data_translated' => ''),
                        array('tid' => $element->tid),
                        array('%d', '%s'),
                array('%d')
            );
                }
            }
            
            lumoaitr_lite_log('[Lumo AI Translator] Loaded ' . count($content) . ' fields for re-translation');
        }
        
        return $content;
    }
    
    /**
     * Sync fresh content from WordPress post back to WPML's icl_translate table.
     * Uses base64+gzcompress for field_data (original column) to match WPML's
     * native encoding. field_data_translated uses plain base64 — different codec.
     */
    private function sync_fresh_content_to_wpml($job_id, $source_content) {
        global $wpdb;
        $table = $wpdb->prefix . 'icl_translate';

        $format_map = array();
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT field_type, field_format FROM $table WHERE job_id = %d",
            $job_id
        ));
        foreach ($rows as $r) {
            $format_map[$r->field_type] = $r->field_format;
        }

        foreach ($source_content as $item) {
            $field_type = $item['type'];
            $content    = $item['content'];

            if (!isset($format_map[$field_type])) {
                continue;
            }

            $stored = $this->wpml_encode_field_data_original(
                $content,
                $format_map[$field_type]
            );

            $wpdb->update(
                $table,
                array('field_data' => $stored),
                array('job_id' => $job_id, 'field_type' => $field_type),
                array('%s'),
                array('%d', '%s')
            );
        }
    }

    /**
     * Build the translated post_content for a WPBakery / page-builder page.
     *
     * Takes the ORIGINAL post_content (shortcode structure) and replaces every
     * registered package-string with its translated value from icl_translate.
     * This mirrors what WPML's Translation Editor does when saving a translation.
     *
     * @return string|null  Compiled content, or null on failure.
     */
    public function compile_page_builder_content_public($job_id, $original_post_id, $target_lang = null) {
        return $this->compile_page_builder_content($job_id, $original_post_id, $target_lang);
    }

    /**
     * Build translated post_content for a page-builder page.
     *
     * Uses icl_strings (original plain text) and icl_string_translations
     * (translated plain text) so matching is encoding-agnostic.
     */
    private function compile_page_builder_content($job_id, $original_post_id, $target_lang = null) {
        global $wpdb;

        $original_content = $wpdb->get_var($wpdb->prepare(
            "SELECT post_content FROM {$wpdb->posts} WHERE ID = %d",
            $original_post_id
        ));
        if ($original_content === null || $original_content === '') {
            return null;
        }

        // Resolve target language from job if not provided
        if (empty($target_lang)) {
            $target_lang = $wpdb->get_var($wpdb->prepare(
                "SELECT tr.language_code
                 FROM {$wpdb->prefix}icl_translate_job j
                 JOIN {$wpdb->prefix}icl_translation_status ts ON j.rid = ts.rid
                 JOIN {$wpdb->prefix}icl_translations tr ON ts.translation_id = tr.translation_id
                 WHERE j.job_id = %d",
                $job_id
            ));
        }
        if (empty($target_lang)) {
            return null;
        }

        // Get all finished package-string field types for this job
        // phpcs:disable WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- 'package-string-%' is a fixed WPML field_type prefix, not user input.
        $pkg_fields = $wpdb->get_results($wpdb->prepare(
            "SELECT field_type
             FROM {$wpdb->prefix}icl_translate
             WHERE job_id = %d
               AND field_type LIKE 'package-string-%%'
               AND field_finished = 1",
            $job_id
        ));
        // phpcs:enable WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery

        if (empty($pkg_fields)) {
            return $original_content;
        }

        // Normalize all line endings to \n for consistent matching.
        // post_content may use \r\n (Windows), icl_strings may differ.
        $normalize = function ($s) {
            return str_replace(array("\r\n", "\r"), "\n", $s);
        };

        $compiled = $normalize($original_content);

        $replacements = array();
        foreach ($pkg_fields as $pf) {
            if (!preg_match('/(\d+)$/', $pf->field_type, $m)) continue;
            $string_id = (int) $m[1];

            $original_val = $wpdb->get_var($wpdb->prepare(
                "SELECT value FROM {$wpdb->prefix}icl_strings WHERE id = %d",
                $string_id
            ));
            $translated_val = $wpdb->get_var($wpdb->prepare(
                "SELECT value FROM {$wpdb->prefix}icl_string_translations
                 WHERE string_id = %d AND language = %s AND status = 10",
                $string_id, $target_lang
            ));

            if (empty($original_val) || empty($translated_val)) {
                continue;
            }

            $original_val  = $normalize($original_val);
            $translated_val = $normalize($translated_val);

            if ($original_val === $translated_val) {
                continue;
            }

            // Restore paragraph structure if AI / save path flattened spacing.
            if (strpos($original_val, "\n") !== false && strpos($translated_val, "\n") === false) {
                $translated_val = $this->restore_plaintext_line_breaks($translated_val, $original_val);
            }
            if (strpos($original_val, "\n\n") !== false && strpos($translated_val, "\n\n") === false) {
                $translated_val = preg_replace('/\s*(&nbsp;)\s*/', "\n\n$1\n\n", $translated_val);
            }

            // Restore \n before closing inline tags if original had them.
            // wpautop converts \n to <br>, so without it the title
            // visually sticks to the body text.
            if (preg_match('/\n\s*<\/strong>/i', $original_val) && !preg_match('/\n\s*<\/strong>/i', $translated_val)) {
                $translated_val = preg_replace('/\s*(<\/strong>)/i', "\n$1", $translated_val);
            }

            // Fallback: if exact match won't work, try trimmed version
            if (strpos($compiled, $original_val) === false) {
                $trimmed = trim($original_val);
                if (!empty($trimmed) && strpos($compiled, $trimmed) !== false) {
                    $original_val = $trimmed;
                    $translated_val = trim($translated_val);
                }
            }

            $replacements[$original_val] = $translated_val;
        }

        if (empty($replacements)) {
            return $compiled;
        }

        // Sort by key length (longest first) to avoid partial replacement issues
        uksort($replacements, function ($a, $b) {
            return strlen($b) - strlen($a);
        });

        $replaced_count = 0;
        $unmatched = array();
        foreach ($replacements as $search => $replace) {
            $before = $compiled;
            $compiled = str_replace($search, $replace, $compiled);
            if ($compiled !== $before) {
                $replaced_count++;
            } else {
                $unmatched[$search] = $replace;
            }
        }

        // Second pass: vc_raw_html shortcodes store content as base64.
        // Decode, replace, re-encode.
        if (!empty($unmatched) && preg_match_all(
            '/(\[vc_raw_html[^\]]*\])([\s\S]*?)(\[\/vc_raw_html\])/s',
            $compiled, $raw_matches, PREG_SET_ORDER
        )) {
            foreach ($raw_matches as $rm) {
                $raw_b64 = trim($rm[2]);
                if (empty($raw_b64)) continue;

                $raw_bytes = base64_decode($raw_b64, true);
                if ($raw_bytes === false) continue;

                $url_decoded = rawurldecode($raw_bytes);
                $is_urlencoded = ($url_decoded !== $raw_bytes
                    && mb_detect_encoding($url_decoded, 'UTF-8', true));
                $decoded = $is_urlencoded ? $url_decoded : $raw_bytes;
                $decoded = $normalize($decoded);

                $block_changed = false;
                foreach ($unmatched as $search => $replace) {
                    if (strpos($decoded, $search) !== false) {
                        $decoded = str_replace($search, $replace, $decoded);
                        $block_changed = true;
                        $replaced_count++;
                        unset($unmatched[$search]);
                    }
                }

                if ($block_changed) {
                    $re_encoded = $is_urlencoded
                        ? base64_encode(rawurlencode($decoded))
                        : base64_encode($decoded);
                    $compiled = str_replace($rm[0], $rm[1] . $re_encoded . $rm[3], $compiled);
                }
            }
        }

        $this->debug_log('DEBUG', 'Compiled page-builder content from icl_strings + icl_string_translations', array(
            'job_id'            => (int) $job_id,
            'target_lang'       => $target_lang,
            'total_pairs'       => count($replacements),
            'actually_replaced' => $replaced_count,
            'original_len'      => strlen($original_content),
            'compiled_len'      => strlen($compiled),
        ));

        return $compiled;
    }

    /**
     * Push translated package-string fields from icl_translate → icl_string_translations.
     * WPML's frontend reads string translations from icl_string_translations, not from
     * icl_translate.  Our fallback save path skips WPML's save_translation() which would
     * normally do this sync, so we handle it explicitly.
     *
     * @return int Number of strings synced.
     */
    private function sync_package_strings_to_icl_string_translations($job_id, $target_lang) {
        global $wpdb;

        // phpcs:disable WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- 'package-string-%' is a fixed WPML field_type prefix, not user input.
        $package_fields = $wpdb->get_results($wpdb->prepare(
            "SELECT tid, field_type, field_data, field_data_translated, field_format, field_finished
             FROM {$wpdb->prefix}icl_translate
             WHERE job_id = %d AND field_type LIKE 'package-string-%%' AND field_finished = 1",
            $job_id
        ));
        // phpcs:enable WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery

        if (empty($package_fields)) {
            return 0;
        }

        $synced = 0;
        foreach ($package_fields as $f) {
            if (!preg_match('/(\d+)$/', $f->field_type, $m)) {
                continue;
            }
            $string_id = (int) $m[1];

            $string_exists = $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM {$wpdb->prefix}icl_strings WHERE id = %d",
                $string_id
            ));
            if (!$string_exists) {
                continue;
            }

            $translated = $f->field_data_translated;
            if (($f->field_format === 'base64' || empty($f->field_format)) && !empty($translated)) {
                $translated = base64_decode($translated);
            }
            if (empty($translated)) {
                continue;
            }

            // Preserve leading/trailing whitespace from the original value.
            // AI translation often strips \r\n around HTML tags which causes
            // elements to visually stick together on the frontend.
            if (!empty($f->field_data)) {
                $orig_decoded = @base64_decode($f->field_data);
                if ($orig_decoded !== false) {
                    $gz = @gzuncompress($orig_decoded);
                    if ($gz !== false) $orig_decoded = $gz;
                    $lead = '';
                    $trail = '';
                    if (preg_match('/^(\s+)/', $orig_decoded, $lm)) $lead = $lm[1];
                    if (preg_match('/(\s+)$/', $orig_decoded, $tm)) $trail = $tm[1];
                    if ($lead || $trail) {
                        $translated = $lead . trim($translated) . $trail;
                    }
                }
            }

            $existing_id = $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM {$wpdb->prefix}icl_string_translations
                 WHERE string_id = %d AND language = %s",
                $string_id, $target_lang
            ));

            if ($existing_id) {
                $wpdb->update(
                    $wpdb->prefix . 'icl_string_translations',
                    array('value' => $translated, 'status' => 10),
                    array('id' => $existing_id),
                    array('%s', '%d'),
                    array('%d')
                );
            } else {
                $wpdb->insert(
                    $wpdb->prefix . 'icl_string_translations',
                    array(
                        'string_id'     => $string_id,
                        'language'      => $target_lang,
                        'status'        => 10,
                        'value'         => $translated,
                        'translator_id' => null,
                    ),
                    array('%d', '%s', '%d', '%s', '%s')
                );
            }
            $synced++;
        }

        if ($synced > 0) {
            $this->flush_wpml_string_caches();
        }

        return $synced;
    }

    /**
     * Aggressively flush every WPML string-translation cache layer so
     * freshly-synced package strings appear on the frontend immediately.
     */
    private function flush_wpml_string_caches() {
        global $wpdb;

        if (function_exists('icl_cache_clear')) {
            icl_cache_clear();
        }

        wp_cache_flush();

        $wpdb->query(
            "DELETE FROM {$wpdb->options}
             WHERE option_name LIKE '_transient_wpml_st%'
                OR option_name LIKE '_transient_timeout_wpml_st%'
                OR option_name LIKE '_transient_wpml_string%'
                OR option_name LIKE '_transient_timeout_wpml_string%'"
        );

        if (class_exists('WPML_ST_String_Factory')) {
            try {
                $factory = new \WPML_ST_String_Factory($wpdb);
                if (method_exists($factory, 'flush_cache')) {
                    $factory->flush_cache();
                }
            } catch (\Exception $e) { /* non-critical */ }
        }

        do_action('wpml_cache_clear');
    }

    /**
     * Load FRESH content directly from the original WordPress post
     * NASA-GRADE v4: Multiple query strategies for finding original post
     */
    private function load_fresh_content_from_post($job_id) {
        global $wpdb;
        
        // Step 1: Try multiple methods to find the original post ID
        
        // Method A: Via trid (most reliable)
        $original_post_id = $wpdb->get_var($wpdb->prepare("
            SELECT tr_orig.element_id
            FROM {$wpdb->prefix}icl_translate_job tj
            JOIN {$wpdb->prefix}icl_translation_status ts ON tj.rid = ts.rid
            JOIN {$wpdb->prefix}icl_translations tr ON ts.translation_id = tr.translation_id
            JOIN {$wpdb->prefix}icl_translations tr_orig ON tr.trid = tr_orig.trid AND tr_orig.source_language_code IS NULL
            WHERE tj.job_id = %d
        ", $job_id));
        
        // Method B: Fallback via source_language_code check
        if (!$original_post_id) {
            $original_post_id = $wpdb->get_var($wpdb->prepare("
                SELECT tr.element_id
                FROM {$wpdb->prefix}icl_translations tr
                JOIN {$wpdb->prefix}icl_translation_status ts ON tr.translation_id = ts.translation_id
                JOIN {$wpdb->prefix}icl_translate_job tj ON ts.rid = tj.rid
                WHERE tj.job_id = %d AND tr.source_language_code IS NULL
            ", $job_id));
        }
        
        // Method C: Get from original_doc_id in translate_job
        if (!$original_post_id) {
            $original_post_id = $wpdb->get_var($wpdb->prepare("
                SELECT original_doc_id FROM {$wpdb->prefix}icl_translate_job WHERE job_id = %d
            ", $job_id));
        }
        
        if (!$original_post_id) {
            lumoaitr_lite_log('[Lumo AI] Could not find original post for job ' . $job_id . ' using any method');
            $this->job_log(Lumo_AITR_Lite_Job_Logger::STEP_FETCH, 'ERROR: Could not find original post for job #' . $job_id, null, 'error');
            return array();
        }
        
        lumoaitr_lite_log('[Lumo AI] Loading FRESH content from post ID: ' . $original_post_id);
        $this->job_log(Lumo_AITR_Lite_Job_Logger::STEP_FETCH, 'Found original post ID: ' . $original_post_id, null, 'info');

        // Step 2: Direct SQL for post data - NO CACHE
        $post_data = $wpdb->get_row($wpdb->prepare("
            SELECT SQL_NO_CACHE post_title, post_content, post_excerpt, post_modified 
            FROM {$wpdb->prefix}posts 
            WHERE ID = %d
        ", $original_post_id));

        if (!$post_data) {
            lumoaitr_lite_log('[Lumo AI] Post not found: ' . $original_post_id);
            return array();
        }
        
        lumoaitr_lite_log('[Lumo AI] Post last modified: ' . $post_data->post_modified);
        
        // Diagnostic: log post info and builder meta keys for debugging
        $diag_parts = array();
        $diag_parts[] = 'title=' . strlen($post_data->post_title) . 'ch';
        $diag_parts[] = 'body=' . strlen($post_data->post_content) . 'ch';
        // phpcs:disable WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- Fixed page builder meta_key patterns, no user input.
        $builder_meta = $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT meta_key FROM {$wpdb->postmeta} WHERE post_id = %d AND (meta_key LIKE 'mfn%%' OR meta_key LIKE '_mfn%%' OR meta_key LIKE '%%elementor%%' OR meta_key LIKE '%%builder%%' OR meta_key LIKE '%%mfn%%') ORDER BY meta_key",
            $original_post_id
        ));
        // phpcs:enable WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery
        $diag_parts[] = 'builder_meta=[' . ($builder_meta ? implode(', ', $builder_meta) : 'NONE') . ']';
        $theme = wp_get_theme();
        $diag_parts[] = 'theme=' . $theme->get_template();
        $this->job_log(Lumo_AITR_Lite_Job_Logger::STEP_FETCH, 'Post diag: ' . implode(' | ', $diag_parts), null, 'info');
        
        // Step 3: Get TID mapping from WPML for correct updates later
        $tid_map = array();
        $wpml_fields = $wpdb->get_results($wpdb->prepare("
            SELECT tid, field_type FROM {$wpdb->prefix}icl_translate
            WHERE job_id = %d
        ", $job_id));
        $wpml_field_types = array();
        foreach ($wpml_fields as $f) {
            $tid_map[$f->field_type] = $f->tid;
            $wpml_field_types[] = $f->field_type;
        }
        $this->job_log(Lumo_AITR_Lite_Job_Logger::STEP_FETCH, 
            'WPML icl_translate fields (' . count($wpml_fields) . '): ' . implode(', ', $wpml_field_types),
            null, 'info');
        
        // Step 4: Build content array with TIDs
        $content = array();
        if (!empty($post_data->post_title)) {
            $tid = isset($tid_map['title']) ? $tid_map['title'] : (isset($tid_map['post_title']) ? $tid_map['post_title'] : 0);
            $content[] = array('type' => 'title', 'content' => $post_data->post_title, 'tid' => $tid);
        }
        if (!empty($post_data->post_content)) {
            $tid = isset($tid_map['body']) ? $tid_map['body'] : (isset($tid_map['post_content']) ? $tid_map['post_content'] : 0);
            $content[] = array('type' => 'body', 'content' => $post_data->post_content, 'tid' => $tid);
        }
        if (!empty($post_data->post_excerpt)) {
            $tid = isset($tid_map['excerpt']) ? $tid_map['excerpt'] : (isset($tid_map['post_excerpt']) ? $tid_map['post_excerpt'] : 0);
            $content[] = array('type' => 'excerpt', 'content' => $post_data->post_excerpt, 'tid' => $tid);
        }

        // Step 5: Load translatable custom fields with FRESH data
        // phpcs:disable WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- Fixed WPML field_type patterns, no user input.
        $translatable_meta = $wpdb->get_results($wpdb->prepare("
            SELECT DISTINCT field_type, tid FROM {$wpdb->prefix}icl_translate
            WHERE job_id = %d AND field_type NOT IN ('title', 'body', 'excerpt', 'post_title', 'post_content', 'post_excerpt')
            AND field_type NOT LIKE '%%_original_id'
            AND field_type NOT LIKE 'md5_%%'
            ORDER BY field_type ASC, tid ASC
        ", $job_id));
        // phpcs:enable WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery
        
        // WPML PB fields: filter out non-translatable metadata
        // -name and -type suffixed fields are WPML metadata descriptors, not content
        $skip_suffixes = array('-name', '-type');
        // Known non-text field segments (icons, UIDs, sizes, CSS switches, etc.)
        $skip_segments = array(
            '-icon', '-jsclass', '-uid', '-ver', '-size',
            '-tablet_size', '-mobile_size', '-laptop_size', '-tablet_resized',
            '-background_switcher', '-background_overlay_switcher',
            '-background_switcher_hover', '-background_switcher_scroll', '-background_switcher_ql',
            '-width_switcher', '-height_switcher',
            '-sticky', '-tablet_sticky', '-mobile_sticky', '-laptop_sticky',
            '-query_post_type', '-query_post_orderby', '-query_post_order',
            '-query_terms_taxonomy', '-query_terms_orderby', '-query_terms_order',
            '-query_slider_columns', '-query_slider_columns_laptop', '-query_slider_columns_tablet', '-query_slider_columns_mobile',
            '-query_display_slider_arrow_prev', '-query_display_slider_arrow_next',
            '-scroll:::visibility', '-closeable:::x', '-custom:::responsive',
            '-used_fonts', '-type',
        );
        $skipped_count = 0;
        $skipped_tids = array();
        
        foreach ($translatable_meta as $meta) {
            $ft = $meta->field_type;
            
            // Skip WPML metadata suffixes
            $is_meta_field = false;
            foreach ($skip_suffixes as $suf) {
                if (substr($ft, -strlen($suf)) === $suf) {
                    $is_meta_field = true;
                    break;
                }
            }
            if ($is_meta_field) {
                $skipped_count++;
                $skipped_tids[] = (int) $meta->tid;
                continue;
            }
            
            // Skip known non-translatable PB field segments
            if (strpos($ft, 'field-mfn-') === 0 || strpos($ft, 'field-elementor-') === 0) {
                $is_skip = false;
                foreach ($skip_segments as $seg) {
                    if (substr($ft, -strlen($seg)) === $seg) {
                        $is_skip = true;
                        break;
                    }
                }
                if ($is_skip) {
                    $skipped_count++;
                    $skipped_tids[] = (int) $meta->tid;
                    continue;
                }
            }
            
            // WPML uses field-<meta_key>-N (and tfield- for terms). Resolve real meta key.
            $meta_key = class_exists('Lumo_AITR_Lite_SEO_Meta')
                ? Lumo_AITR_Lite_SEO_Meta::field_type_to_meta_key($ft)
                : ((strpos($ft, 'field-') === 0) ? preg_replace('/-\d+$/', '', substr($ft, 6)) : $ft);

            $val = null;
            if ($meta_key !== '') {
                $val = $wpdb->get_var($wpdb->prepare("
                    SELECT SQL_NO_CACHE meta_value FROM {$wpdb->prefix}postmeta 
                    WHERE post_id = %d AND meta_key = %s
                    ORDER BY meta_id DESC LIMIT 1
                ", $original_post_id, $meta_key));
            }
            
            if ($val === null || $val === '') {
                $raw_field = $wpdb->get_var($wpdb->prepare(
                    "SELECT field_data FROM {$wpdb->prefix}icl_translate WHERE tid = %d",
                    (int) $meta->tid
                ));
                if ($raw_field !== null && $raw_field !== '') {
                    $val = $this->decode_wpml_field_data($raw_field);
                }
            }
            
            if ($val !== null && $val !== '' && strlen(trim($val)) >= 2 && !is_numeric(trim($val))) {
                $content[] = array('type' => $ft, 'content' => $val, 'tid' => $meta->tid);
            }
        }
        if ($skipped_count > 0 && !empty($skipped_tids)) {
            // Mark ONLY skipped descriptor/non-text rows finished (never wipe unfinished SEO/body fields).
            $tid_list = implode(',', array_map('intval', array_unique($skipped_tids)));
            $marked = $wpdb->query(
                "UPDATE {$wpdb->prefix}icl_translate 
                 SET field_data_translated = field_data, field_finished = 1 
                 WHERE job_id = " . (int) $job_id . "
                 AND field_finished = 0
                 AND tid IN ({$tid_list})"
            );
            $this->job_log(Lumo_AITR_Lite_Job_Logger::STEP_FETCH, 
                'Filtered out ' . $skipped_count . ' non-translatable PB metadata fields, marked ' . (int) $marked . ' as finished (original value kept)',
                null, 'info');
        }

        // Inject SEO meta (Yoast / Rank Math / Rank Rocket) even when WPML omitted them from the job.
        $content = $this->inject_seo_meta_fields($content, $original_post_id, $tid_map);
        
        // Check if WPML already extracted page builder fields (real PB prefixes only — not SEO meta).
        $wpml_has_pb_fields = false;
        $pb_field_count = 0;
        $pb_field_sample = '';
        foreach ($content as $c) {
            $ctype = isset($c['type']) ? (string) $c['type'] : '';
            if (
                (int) ($c['tid'] ?? 0) > 0
                && (
                    strpos($ctype, 'field-mfn-') === 0
                    || strpos($ctype, 'field-elementor-') === 0
                    || strpos($ctype, 'field-_elementor') === 0
                    || strpos($ctype, 'field-vc_') === 0
                )
            ) {
                $wpml_has_pb_fields = true;
                $pb_field_count++;
                if ($pb_field_count <= 3) {
                    $pb_field_sample .= ($pb_field_sample ? ', ' : '') . $ctype;
                }
            }
        }
        
        $is_elementor = (get_post_meta($original_post_id, '_elementor_edit_mode', true) === 'builder');
        $is_muffin = $this->is_muffin_built_post($original_post_id);
        $pb_name = $is_elementor ? 'Elementor' : ($is_muffin ? 'Muffin/BeBuilder' : 'None');
        
        $this->job_log(Lumo_AITR_Lite_Job_Logger::STEP_FETCH, 
            'Page builder: ' . $pb_name . ' | WPML has PB fields: ' . ($wpml_has_pb_fields ? 'YES (' . $pb_field_count . ' e.g. ' . $pb_field_sample . '...)' : 'NO'),
            null, 'info');

        // Only extract page builder widgets ourselves when WPML didn't create the fields
        if (!$wpml_has_pb_fields) {
            if ($is_elementor) {
                $el_raw = get_post_meta($original_post_id, '_elementor_data', true);
                if (is_string($el_raw) && $el_raw !== '') {
                    $el_parsed = json_decode($el_raw, true);
                    if (is_array($el_parsed)) {
                        $el_texts = array();
                        $this->extract_elementor_texts($el_parsed, $el_texts);
                        foreach ($el_texts as $field_key => $info) {
                            $content[] = array('type' => $field_key, 'content' => $info['text'], 'tid' => 0);
                        }
                        $this->job_log(Lumo_AITR_Lite_Job_Logger::STEP_FETCH, 'Lumo extracted ' . count($el_texts) . ' Elementor widget fields (own extraction)', null, 'info');
                        lumoaitr_lite_log('[Lumo AI] Extracted ' . count($el_texts) . ' Elementor widget fields');
                    }
                }
            }

            if ($is_muffin) {
                $mfn_items = $this->get_mfn_page_items($original_post_id);
                $this->job_log(Lumo_AITR_Lite_Job_Logger::STEP_FETCH, 
                    'get_mfn_page_items: ' . (is_array($mfn_items) && !empty($mfn_items) ? count($mfn_items) . ' sections loaded' : 'EMPTY'),
                    null, (!empty($mfn_items) ? 'success' : 'warning'));
                
                // If still empty, log raw data for debugging
                if (empty($mfn_items)) {
                    $raw_mfn = $wpdb->get_var($wpdb->prepare(
                        "SELECT SQL_NO_CACHE meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = 'mfn-page-items' LIMIT 1",
                        $original_post_id
                    ));
                    $first_150 = $raw_mfn ? substr($raw_mfn, 0, 150) : '(null)';
                    $this->job_log(Lumo_AITR_Lite_Job_Logger::STEP_FETCH, 
                        'mfn-page-items raw=' . ($raw_mfn ? strlen($raw_mfn) . 'b' : 'NULL') . ' | start: ' . $first_150,
                        null, 'warning');
                    
                    // phpcs:disable WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- 'mfn%' is a fixed BeTheme meta_key prefix, not user input.
                    $all_mfn_keys = $wpdb->get_results($wpdb->prepare(
                        "SELECT meta_key, LENGTH(meta_value) as len FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key LIKE 'mfn%%' ORDER BY meta_key",
                        $original_post_id
                    ));
                    // phpcs:enable WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery
                    $mfn_detail = array();
                    foreach ($all_mfn_keys as $mk) {
                        $mfn_detail[] = $mk->meta_key . '(' . $mk->len . 'b)';
                    }
                    $this->job_log(Lumo_AITR_Lite_Job_Logger::STEP_FETCH, 
                        'All mfn meta: ' . ($mfn_detail ? implode(', ', $mfn_detail) : 'NONE'),
                        null, 'warning');
                }

                if (is_array($mfn_items) && !empty($mfn_items)) {
                    $mfn_texts = array();
                    $this->extract_muffin_texts($mfn_items, $mfn_texts);
                    foreach ($mfn_texts as $field_key => $info) {
                        $content[] = array('type' => $field_key, 'content' => $info['text'], 'tid' => 0);
                    }
                    $this->job_log(Lumo_AITR_Lite_Job_Logger::STEP_FETCH, 'Lumo extracted ' . count($mfn_texts) . ' Muffin Builder fields (own extraction)', null, 'info');
                    lumoaitr_lite_log('[Lumo AI] Extracted ' . count($mfn_texts) . ' Muffin Builder fields');
                } else {
                    $this->job_log(Lumo_AITR_Lite_Job_Logger::STEP_FETCH, 'Muffin page detected but mfn-page-items is empty or not array — no PB content to translate', null, 'warning');
                }
            }
            
            if (!$is_elementor && !$is_muffin) {
                $this->job_log(Lumo_AITR_Lite_Job_Logger::STEP_FETCH, 'No page builder detected, using standard WPML fields only', null, 'info');
            }
        } else {
            $this->job_log(Lumo_AITR_Lite_Job_Logger::STEP_FETCH, 
                'WPML already has ' . $pb_field_count . ' page builder fields — skipping our extraction (WPML handles PB content)',
                null, 'info');
            lumoaitr_lite_log('[Lumo AI] WPML already has page builder fields, skipping own extraction');
        }

        lumoaitr_lite_log('[Lumo AI] Loaded ' . count($content) . ' FRESH fields for job ' . $job_id);
        
        return $content;
    }

    /**
     * Inject SEO meta fields from the original post when missing from the WPML job package.
     *
     * @param array $content
     * @param int   $original_post_id
     * @param array $tid_map field_type => tid
     * @return array
     */
    private function inject_seo_meta_fields($content, $original_post_id, $tid_map) {
        if (!class_exists('Lumo_AITR_Lite_SEO_Meta') || !is_array($content)) {
            return $content;
        }

        $seo_values = Lumo_AITR_Lite_SEO_Meta::get_post_seo_values((int) $original_post_id);
        if (empty($seo_values)) {
            return $content;
        }

        $existing_index_by_key = array();
        foreach ($content as $idx => $item) {
            $type = isset($item['type']) ? (string) $item['type'] : '';
            $meta_key = Lumo_AITR_Lite_SEO_Meta::field_type_to_meta_key($type);
            if ($meta_key === '' && in_array($type, Lumo_AITR_Lite_SEO_Meta::get_translatable_keys(), true)) {
                $meta_key = $type;
            }
            if ($meta_key !== '') {
                $existing_index_by_key[$meta_key] = (int) $idx;
            }
        }

        $added = 0;
        $refreshed = 0;
        foreach ($seo_values as $meta_key => $value) {
            $tid = 0;
            if (is_array($tid_map)) {
                foreach ($tid_map as $field_type => $field_tid) {
                    if (Lumo_AITR_Lite_SEO_Meta::field_type_to_meta_key($field_type) === $meta_key) {
                        $tid = (int) $field_tid;
                        break;
                    }
                }
            }

            if (isset($existing_index_by_key[$meta_key])) {
                $idx = $existing_index_by_key[$meta_key];
                $current = isset($content[$idx]['content']) ? trim((string) $content[$idx]['content']) : '';
                $current_is_template = ($current === '' || Lumo_AITR_Lite_SEO_Meta::is_replace_var_template($current));
                // Prefer fresh post meta / effective Yoast preview over stale WPML package data.
                // Always replace %%title%% / empty package values so SEO title is real text to translate.
                if ($current_is_template || $current !== $value) {
                    $content[$idx]['content'] = $value;
                    if (empty($content[$idx]['tid']) && $tid > 0) {
                        $content[$idx]['tid'] = $tid;
                    }
                    $refreshed++;
                }
                continue;
            }

            $content[] = array(
                'type' => $meta_key,
                'content' => $value,
                'tid' => $tid,
            );
            $existing_index_by_key[$meta_key] = count($content) - 1;
            $added++;
        }

        if ($added > 0 || $refreshed > 0) {
            $this->job_log(
                Lumo_AITR_Lite_Job_Logger::STEP_FETCH,
                'SEO meta sync: added=' . $added . ' refreshed=' . $refreshed . ' (Yoast / Rank Math / Rank Rocket)',
                null,
                'success'
            );
        }

        return $content;
    }

    /**
     * Copy post meta from original post to translated post
     */
    private function copy_post_meta($original_post_id, $translated_post_id) {
        global $wpdb;
        
        // Get all meta from original post
        $meta_data = $wpdb->get_results($wpdb->prepare(
            "SELECT meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d",
            $original_post_id
        ));
        
        $skip_keys = array(
            '_edit_lock', '_edit_last', '_wp_old_slug',
            '_wpml_media_duplicate', '_wpml_media_featured',
            '_elementor_data',
            'mfn-page-items', 'mfn-page-items-seo', 'mfn-builder-preview',
        );

        // SEO keys are copied as temporary placeholders, then overwritten by apply_translations_to_post().
        // Keep them in the copy so non-translated SEO keys still exist on the translation.
        
        foreach ($meta_data as $meta) {
            if (in_array($meta->meta_key, $skip_keys)) continue;
            if (strpos($meta->meta_key, '_icl_') === 0) continue; // Skip WPML internal meta
            
            update_post_meta($translated_post_id, $meta->meta_key, maybe_unserialize($meta->meta_value));
        }
        
        lumoaitr_lite_log('[Lumo AI Translator] Copied post meta to translated post');
    }
    
    /**
     * Copy post taxonomies (categories, tags, etc.) from original to translated post
     */
    private function copy_post_taxonomies($original_post_id, $translated_post_id) {
        $original_post = get_post($original_post_id);
        if (!$original_post) return;
        
        // Get all taxonomies for this post type
        $taxonomies = get_object_taxonomies($original_post->post_type);
        
        foreach ($taxonomies as $taxonomy) {
            // Skip language taxonomy
            if ($taxonomy === 'language' || $taxonomy === 'post_translations') continue;
            
            $terms = wp_get_object_terms($original_post_id, $taxonomy, array('fields' => 'ids'));
            
            if (!is_wp_error($terms) && !empty($terms)) {
                wp_set_object_terms($translated_post_id, $terms, $taxonomy);
            }
        }
        
        lumoaitr_lite_log('[Lumo AI Translator] Copied taxonomies to translated post');
    }
    
    /**
     * Get queue item by job ID
     */
    private function get_queue_item_by_id($queue_id) {
        global $wpdb;
        
        $queue_table = $wpdb->prefix . 'lumo_ai_translator_queue';
        
        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM $queue_table WHERE id = %d LIMIT 1",
            $queue_id
        ));
    }

    /**
     * Get queue item by job ID
     */
    private function get_queue_item_by_job_id($job_id) {
        global $wpdb;
        
        $queue_table = $wpdb->prefix . 'lumo_ai_translator_queue';
        
        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM $queue_table
             WHERE job_id = %d
             ORDER BY FIELD(status, 'processing', 'pending', 'completed', 'failed'),
                      progress_percent DESC,
                      updated_at DESC,
                      id DESC
             LIMIT 1",
            $job_id
        ));
    }

    /**
     * Build a stable content signature for change detection.
     */
    private function get_source_content_signature($source_content) {
        if (empty($source_content) || !is_array($source_content)) {
            return '';
        }

        $normalized = array();

        foreach ($source_content as $item) {
            if (!is_array($item)) {
                continue;
            }

            $normalized[] = array(
                'type' => (string) ($item['type'] ?? $item['field_type'] ?? ''),
                'tid' => isset($item['tid']) ? (int) $item['tid'] : 0,
                'content' => $this->normalize_newlines((string) ($item['content'] ?? $item['field_data'] ?? '')),
            );
        }

        usort($normalized, function ($left, $right) {
            $left_key = $left['type'] . '|' . $left['tid'] . '|' . md5($left['content']);
            $right_key = $right['type'] . '|' . $right['tid'] . '|' . md5($right['content']);
            return strcmp($left_key, $right_key);
        });

        return md5(wp_json_encode($normalized, JSON_UNESCAPED_UNICODE));
    }
    
    /**
     * Update queue status
     */
    private function update_queue_status($queue_id, $status, $error_message = null) {
        global $wpdb;
        
        $queue_table = $wpdb->prefix . 'lumo_ai_translator_queue';
        
        $update_data = array(
            'status' => $status,
            'error_message' => $error_message, // Always update - clears on success
            'updated_at' => current_time('mysql')
        );
        
        $wpdb->update(
            $queue_table,
            $update_data,
            array('id' => $queue_id),
            array('%s', '%s', '%s'),
            array('%d')
        );
    }
    
    /**
     * Test AI connection
     */
    public function test_connection() {
        
        if (empty($this->ai_api_key)) {
            return array(
                'success' => false,
                'message' => 'AI API key not configured'
            );
        }
        
        // Unique payload so proxies/gateways cannot serve a stale cached response for repeated tests.
        $test_text = 'Hello world [' . wp_generate_password(16, false, false) . ']';
        
        $result = $this->translate_text($test_text, 'en', 'fa');
        
        if ($result['success']) {
            return array(
                'success' => true,
                'message' => 'Connection successful. Test translation: ' . $result['translation']
            );
        } else {
            return array(
                'success' => false,
                'message' => 'Connection failed: ' . $result['message']
            );
        }
    }
    
    /**
     * Get translation statistics
     */
    public function get_translation_stats() {
        global $wpdb;
        
        $queue_table = $wpdb->prefix . 'lumo_ai_translator_queue';
        $settings_table = $wpdb->prefix . 'lumo_ai_translator_settings';
        
        // Get status counts
        $status_stats = $wpdb->get_results(
            "SELECT status, COUNT(*) as count FROM $queue_table GROUP BY status",
            OBJECT_K
        );
        
        // Initialize stats array
        $stats = array(
            'total_jobs' => 0,
            'completed_jobs' => 0,
            'failed_jobs' => 0,
            'avg_processing_time' => 0,
            'total_characters' => 0,
            'most_used_provider' => 'openai',
            'recent_jobs' => array()
        );
        
        // Fill in counts
        foreach ($status_stats as $status => $data) {
            $count = intval($data->count);
            $stats['total_jobs'] += $count;
            
            if ($status === 'completed') {
                $stats['completed_jobs'] = $count;
            } elseif ($status === 'failed') {
                $stats['failed_jobs'] = $count;
            }
        }
        
        // Get average processing time for completed jobs
        $avg_time = $wpdb->get_var(
            "SELECT AVG(TIMESTAMPDIFF(SECOND, created_at, updated_at)) 
             FROM $queue_table 
             WHERE status = 'completed' AND updated_at IS NOT NULL"
        );
        $stats['avg_processing_time'] = $avg_time ? floatval($avg_time) : 0;
        
        // Estimate total characters processed
        $total_chars = $wpdb->get_var(
            "SELECT SUM(CHAR_LENGTH(source_content)) FROM $queue_table WHERE status = 'completed'"
        );
        $stats['total_characters'] = $total_chars ? intval($total_chars) : 0;
        
        // Get most used provider from settings
        $provider = $wpdb->get_var($wpdb->prepare(
            "SELECT setting_value FROM $settings_table WHERE setting_key = %s",
            'ai_provider'
        ));
        $stats['most_used_provider'] = $provider ?: 'openai';
        
        // Get recent jobs (last 10)
        $stats['recent_jobs'] = $wpdb->get_results(
            "SELECT job_id, status, content_type, source_language, target_language, created_at,
                    TIMESTAMPDIFF(SECOND, created_at, updated_at) as processing_time
             FROM $queue_table 
             ORDER BY created_at DESC 
             LIMIT 10"
        );
        
        return $stats;
    }
    
    /**
     * Clean old queue items
     */
    public function clean_old_queue_items($days = 30) {
        global $wpdb;
        
        $queue_table = $wpdb->prefix . 'lumo_ai_translator_queue';
        
        $wpdb->query($wpdb->prepare(
            "DELETE FROM $queue_table WHERE created_at < DATE_SUB(NOW(), INTERVAL %d DAY)",
            $days
        ));
    }
    
    // AI request logging removed for sales build.
} 
