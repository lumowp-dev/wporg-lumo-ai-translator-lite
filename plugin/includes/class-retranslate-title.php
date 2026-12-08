<?php
/**
 * Retranslate Title Class
 * Adds a button to retranslate post/product titles from original language
 * 
 * @package Lumo_AITR_Lite
 * @since 1.1.0
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Shared WPML translation cache for admin list screens.
 * Replaces per-row DB queries with a single batch query for all visible posts.
 */
if (!class_exists('Lumo_AITR_Lite_WPML_Cache')) {

    class Lumo_AITR_Lite_WPML_Cache {

        /** @var array Cached translation rows keyed by element_id. */
        private static $cache = null;

        /**
         * Return WPML translation metadata for a single post.
         *
         * On the first call the method runs ONE batch query that covers every
         * post currently shown in the admin list table (via $wp_query->posts).
         * All subsequent calls for other posts on the same page are served
         * from the in-memory cache with zero additional queries.
         *
         * @param int $post_id Post / product ID.
         * @return object|null Object with language_code, trid, original_element_id.
         */
        public static function get($post_id) {
            if (null === self::$cache) {
                self::load_batch();
            }

            if (isset(self::$cache[$post_id])) {
                return self::$cache[$post_id];
            }

            return self::load_single($post_id);
        }

        /**
         * Batch-load translation data for every post on the current admin page.
         */
        private static function load_batch() {
            global $wp_query, $wpdb, $sitepress;

            self::$cache = array();

            if (!$sitepress || !isset($wp_query->posts) || empty($wp_query->posts)) {
                return;
            }

            $default_lang = $sitepress->get_default_language();

            $post_ids = array();
            foreach ($wp_query->posts as $p) {
                $post_ids[] = (int) $p->ID;
            }

            if (empty($post_ids)) {
                return;
            }

            $id_placeholders = implode(',', array_fill(0, count($post_ids), '%d'));
            $args            = array_merge(array($default_lang), $post_ids);

            // phpcs:disable WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- 'post_%' is a fixed WPML element_type prefix, not user input.
            // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
            $results = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT t1.element_id, t1.element_type, t1.language_code, t1.trid,
                            t2.element_id AS original_element_id
                     FROM {$wpdb->prefix}icl_translations t1
                     LEFT JOIN {$wpdb->prefix}icl_translations t2
                        ON  t1.trid = t2.trid
                        AND t2.language_code = %s
                        AND t2.element_type  = t1.element_type
                     WHERE t1.element_id IN ({$id_placeholders})
                       AND t1.element_type LIKE 'post_%%'",
                    $args
                )
            );
            // phpcs:enable WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery

            if ($results) {
                foreach ($results as $row) {
                    self::$cache[(int) $row->element_id] = $row;
                }
            }
        }

        /**
         * Fallback: load a single post that was not part of the batch.
         *
         * @param int $post_id Post ID.
         * @return object|null
         */
        private static function load_single($post_id) {
            global $wpdb, $sitepress;

            if (!$sitepress) {
                return null;
            }

            $default_lang = $sitepress->get_default_language();

            // phpcs:disable WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- 'post_%' is a fixed WPML element_type prefix, not user input.
            $row = $wpdb->get_row(
                $wpdb->prepare(
                    "SELECT t1.element_id, t1.element_type, t1.language_code, t1.trid,
                            t2.element_id AS original_element_id
                     FROM {$wpdb->prefix}icl_translations t1
                     LEFT JOIN {$wpdb->prefix}icl_translations t2
                        ON  t1.trid = t2.trid
                        AND t2.language_code = %s
                        AND t2.element_type  = t1.element_type
                     WHERE t1.element_id = %d
                       AND t1.element_type LIKE 'post_%%'",
                    $default_lang,
                    $post_id
                )
            );
            // phpcs:enable WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery

            if ($row) {
                self::$cache[(int) $post_id] = $row;
            }

            return $row;
        }
    }
}

class Lumo_AITR_Lite_Retranslate_Title {
    
    /**
     * Constructor
     */
    public function __construct() {
        $this->init_hooks();
    }
    
    /**
     * Initialize hooks
     */
    private function init_hooks() {
        if (!Lumo_AITR_Lite_Features::enabled('retranslate_title')) {
            return;
        }

        // Add action buttons to post/page/product lists
        add_filter('post_row_actions', array($this, 'add_retranslate_button'), 10, 2);
        add_filter('page_row_actions', array($this, 'add_retranslate_button'), 10, 2);
        
        // WooCommerce products support
        if (class_exists('WooCommerce') && Lumo_AITR_Lite_Features::enabled('woocommerce')) {
            add_filter('product_row_actions', array($this, 'add_retranslate_button'), 10, 2);
        }
        
        // AJAX handler for retranslation
        add_action('wp_ajax_lumo_retranslate_title', array($this, 'ajax_retranslate_title'));
        
        // Enqueue admin scripts
        add_action('admin_enqueue_scripts', array($this, 'enqueue_scripts'));
    }
    
    /**
     * Add retranslate button to post row actions
     */
    public function add_retranslate_button($actions, $post) {
        
        global $sitepress;
        if (!$sitepress) {
            return $actions;
        }
        
        if (!current_user_can('edit_post', $post->ID)) {
            return $actions;
        }
        
        $default_lang = $sitepress->get_default_language();
        
        // Batch-cached lookup — one query for the entire page instead of per-row.
        $tr = Lumo_AITR_Lite_WPML_Cache::get($post->ID);
        
        if (!$tr || empty($tr->language_code)) {
            return $actions;
        }
        
        if ($tr->language_code === $default_lang) {
            return $actions;
        }
        
        $original_post_id = $tr->original_element_id;
        
        if (!$original_post_id || $original_post_id == $post->ID) {
            return $actions;
        }
        
        $actions['lumo_retranslate'] = sprintf(
            '<a href="#" class="lumo-retranslate-title" data-post-id="%d" data-original-id="%d" data-source-lang="%s" data-target-lang="%s" data-nonce="%s">
                <span class="dashicons dashicons-translation"></span>
                %s
            </a>',
            $post->ID,
            $original_post_id,
            $default_lang,
            $tr->language_code,
            wp_create_nonce('lumo_retranslate_title_' . $post->ID),
            __('Re-translate Title', 'lumo-ai-translator-lite')
        );
        
        return $actions;
    }
    
    /**
     * AJAX handler for retranslating title
     */
    public function ajax_retranslate_title() {
        
        // Verify nonce
        $post_id = intval($_POST['post_id'] ?? 0);
        $nonce = sanitize_text_field(wp_unslash($_POST['nonce'] ?? ''));
        
        if (!wp_verify_nonce($nonce, 'lumo_retranslate_title_' . $post_id)) {
            wp_send_json_error(array(
                'message' => __('Security check failed', 'lumo-ai-translator-lite')
            ));
        }
        
        // Check user capability
        if (!current_user_can('edit_post', $post_id)) {
            wp_send_json_error(array(
                'message' => __('You do not have permission to edit this post', 'lumo-ai-translator-lite')
            ));
        }
        
        global $wpdb;
        
        // Get post using direct database query
        $post = $wpdb->get_row($wpdb->prepare("
            SELECT ID, post_title, post_type FROM {$wpdb->posts} WHERE ID = %d
        ", $post_id));
        
        if (!$post) {
            wp_send_json_error(array(
                'message' => __('Post not found', 'lumo-ai-translator-lite')
            ));
        }
        
        // Get original post ID and languages from request
        $original_post_id = intval($_POST['original_id'] ?? 0);
        $source_language = sanitize_text_field(wp_unslash($_POST['source_lang'] ?? ''));
        $target_language = sanitize_text_field(wp_unslash($_POST['target_lang'] ?? ''));
        
        // Get original post using direct database query
        $original_post = $wpdb->get_row($wpdb->prepare("
            SELECT ID, post_title FROM {$wpdb->posts} WHERE ID = %d
        ", $original_post_id));
        
        if (!$original_post) {
            wp_send_json_error(array(
                'message' => __('Original post not found', 'lumo-ai-translator-lite')
            ));
        }
        
        // Validate languages
        if (empty($source_language) || empty($target_language)) {
            wp_send_json_error(array(
                'message' => __('Could not get language information', 'lumo-ai-translator-lite')
            ));
        }
        
        // Get original title
        $original_title = $original_post->post_title;
        
        if (empty($original_title)) {
            wp_send_json_error(array(
                'message' => __('Original post has no title', 'lumo-ai-translator-lite')
            ));
        }
        
        $this->log_info('Starting title retranslation', array(
            'post_id' => $post_id,
            'original_post_id' => $original_post_id,
            'original_title' => $original_title,
            'source_language' => $source_language,
            'target_language' => $target_language
        ));
        
        // Translate title using AI Processor
        try {
            
            // Initialize AI Processor
            if (!class_exists('Lumo_AITR_Lite_Processor')) {
                require_once LUMO_AITR_LITE_PATH . 'includes/class-ai-processor.php';
            }
            
            $ai_processor = new Lumo_AITR_Lite_Processor();
            
            // Translate title (use 'title' field_type for custom instructions)
            $translation_result = $ai_processor->translate_text(
                $original_title,
                $source_language,
                $target_language,
                null, // No job_id for manual retranslation
                null, // No queue_id
                'title' // Field type - uses Title custom instructions
            );
            
            if (!$translation_result['success']) {
                $this->log_error('Translation failed', array(
                    'error' => $translation_result['message']
                ));
                
                wp_send_json_error(array(
                    'message' => __('Translation failed: ', 'lumo-ai-translator-lite') . $translation_result['message']
                ));
            }
            
            $translated_title = $translation_result['translation'];
            
            // Update post title using direct database query
            $result = $wpdb->update(
                $wpdb->posts,
                array('post_title' => $translated_title),
                array('ID' => $post_id),
                array('%s'),
                array('%d')
            );
            
            if ($result === false) {
                $this->log_error('Failed to update post title', array(
                    'error' => $wpdb->last_error
                ));
                
                wp_send_json_error(array(
                    'message' => __('Failed to update post title: ', 'lumo-ai-translator-lite') . $wpdb->last_error
                ));
            }
            
            // Clear cache
            clean_post_cache($post_id);
            
            $this->log_info('Title retranslated successfully', array(
                'post_id' => $post_id,
                'new_title' => $translated_title
            ));
            
            // Return success
            wp_send_json_success(array(
                'message' => __('Title retranslated successfully!', 'lumo-ai-translator-lite'),
                'original_title' => $original_title,
                'translated_title' => $translated_title,
                'post_id' => $post_id
            ));
            
        } catch (Exception $e) {
            $this->log_error('Exception during retranslation', array(
                'exception' => $e->getMessage()
            ));
            
            wp_send_json_error(array(
                'message' => __('Error: ', 'lumo-ai-translator-lite') . $e->getMessage()
            ));
        }
    }
    
    /**
     * Enqueue admin scripts
     */
    public function enqueue_scripts($hook) {
        
        // Only load on post list pages
        if (!in_array($hook, array('edit.php', 'edit-tags.php'))) {
            return;
        }
        
        // Enqueue script
        wp_enqueue_script(
            'lumo-retranslate-title',
            LUMO_AITR_LITE_URL . 'assets/js/retranslate-title.js',
            array('jquery'),
            LUMO_AITR_LITE_VERSION,
            true
        );

        // Enqueue styles (no inline CSS in PHP files)
        wp_enqueue_style(
            'lumo-retranslate-title',
            LUMO_AITR_LITE_URL . 'assets/css/retranslate-title.css',
            array(),
            LUMO_AITR_LITE_VERSION
        );
        
        // Localize script
        wp_localize_script('lumo-retranslate-title', 'lumoRetranslate', array(
            'ajax_url' => admin_url('admin-ajax.php'),
            'strings' => array(
                'confirm' => __('Are you sure you want to retranslate this title from the original language?', 'lumo-ai-translator-lite'),
                'processing' => __('Translating...', 'lumo-ai-translator-lite'),
                'success' => __('Title retranslated successfully!', 'lumo-ai-translator-lite'),
                'error' => __('Error retranslating title', 'lumo-ai-translator-lite'),
                'retranslate' => __('Re-translate Title', 'lumo-ai-translator-lite')
            )
        ));
    }
    
    /**
     * Log info message
     */
    private function log_info($message, $context = array()) {
        if (!class_exists('Lumo_AITR_Lite_Logger')) {
            return;
        }
        Lumo_AITR_Lite_Logger::debug_log('INFO', $message, $context);
    }
    
    /**
     * Log error message
     */
    private function log_error($message, $context = array()) {
        if (!class_exists('Lumo_AITR_Lite_Logger')) {
            return;
        }
        Lumo_AITR_Lite_Logger::debug_log('ERROR', $message, $context);
    }
}

