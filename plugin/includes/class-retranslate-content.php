<?php
/**
 * Retranslate Content Class
 * Adds "Re-translate" option to post/product quick actions
 * Allows selecting target language(s) for full content re-translation
 * 
 * @package Lumo_AITR_Lite
 * @since 2.9.0
 */

if (!defined('ABSPATH')) {
    exit;
}

class Lumo_AITR_Lite_Retranslate_Content {
    
    public function __construct() {
        $this->init_hooks();
    }
    
    private function init_hooks() {
        if (!Lumo_AITR_Lite_Features::enabled('retranslate_content')) {
            return;
        }

        // Add action buttons to post/page/product lists
        add_filter('post_row_actions', array($this, 'add_retranslate_action'), 20, 2);
        add_filter('page_row_actions', array($this, 'add_retranslate_action'), 20, 2);
        
        // WooCommerce products support
        if (class_exists('WooCommerce') && Lumo_AITR_Lite_Features::enabled('woocommerce')) {
            add_filter('woocommerce_admin_order_actions', array($this, 'add_retranslate_action'), 20, 2);
        }
        if (Lumo_AITR_Lite_Features::enabled('woocommerce')) {
            add_filter('product_row_actions', array($this, 'add_retranslate_action'), 20, 2);
        }
        
        // AJAX handlers
        add_action('wp_ajax_lumo_get_available_languages', array($this, 'ajax_get_available_languages'));
        add_action('wp_ajax_lumo_create_retranslate_job', array($this, 'ajax_create_retranslate_job'));
        
        // Add modal HTML to admin footer
        add_action('admin_footer', array($this, 'render_modal'));
        
        // Enqueue scripts
        add_action('admin_enqueue_scripts', array($this, 'enqueue_scripts'));
    }
    
    /**
     * Add Re-translate action to row actions
     */
    public function add_retranslate_action($actions, $post) {
        global $sitepress;
        if (!$sitepress) {
            return $actions;
        }
        
        if (!current_user_can('edit_post', $post->ID)) {
            return $actions;
        }
        
        $default_lang = $sitepress->get_default_language();
        
        // Batch-cached lookup — shared with Lumo_AITR_Lite_Retranslate_Title.
        if (class_exists('Lumo_AITR_Lite_WPML_Cache')) {
            $tr        = Lumo_AITR_Lite_WPML_Cache::get($post->ID);
            $post_lang = $tr ? $tr->language_code : null;
        } else {
            global $wpdb;
            $element_type = 'post_' . $post->post_type;
            $post_lang    = $wpdb->get_var($wpdb->prepare(
                "SELECT language_code FROM {$wpdb->prefix}icl_translations
                 WHERE element_id = %d AND element_type = %s",
                $post->ID,
                $element_type
            ));
        }
        
        if ($post_lang !== $default_lang) {
            return $actions;
        }
        
        $actions['lumo_retranslate'] = sprintf(
            '<a href="#" class="lumo-retranslate-content" data-post-id="%d" data-post-type="%s" data-title="%s">%s</a>',
            $post->ID,
            esc_attr($post->post_type),
            esc_attr($post->post_title),
            __('Re-translate', 'lumo-ai-translator-lite')
        );
        
        return $actions;
    }
    
    /**
     * Enqueue scripts for the modal
     */
    public function enqueue_scripts($hook) {
        if (!in_array($hook, array('edit.php', 'edit-tags.php'))) {
            return;
        }
        
        wp_enqueue_style('lumo-retranslate-modal', LUMO_AITR_LITE_URL . 'assets/css/retranslate-modal.css', array(), LUMO_AITR_LITE_VERSION);

        wp_enqueue_script(
            'lumo-retranslate-content',
            LUMO_AITR_LITE_URL . 'assets/js/retranslate-content.js',
            array('jquery'),
            LUMO_AITR_LITE_VERSION,
            true
        );

        wp_localize_script('lumo-retranslate-content', 'lumoRetranslateContent', array(
            'ajax_url' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('lumo_retranslate_nonce'),
            'redirect_url' => admin_url('admin.php?page=lumo-ai-translator-lite&tab=queue'),
            'strings' => array(
                'post_label' => __('Post:', 'lumo-ai-translator-lite'),
                'loading' => __('Loading...', 'lumo-ai-translator-lite'),
                'loading_languages' => __('Loading languages...', 'lumo-ai-translator-lite'),
                'translated' => __('(translated)', 'lumo-ai-translator-lite'),
                'select_language_required' => __('Please select at least one language', 'lumo-ai-translator-lite'),
                'creating_job_for' => __('Creating job for', 'lumo-ai-translator-lite'),
                'redirecting' => __('All jobs created. Redirecting...', 'lumo-ai-translator-lite'),
            ),
        ));
    }
    
    /**
     * Render modal HTML
     */
    public function render_modal() {
        $screen = get_current_screen();
        if (!$screen || $screen->base !== 'edit') {
            return;
        }
        ?>
        <div id="lumo-retranslate-modal" class="lumo-modal">
            <div class="lumo-modal-overlay"></div>
            <div class="lumo-modal-content">
                <div class="lumo-modal-header">
                    <h3><?php esc_html_e('Re-translate Content', 'lumo-ai-translator-lite'); ?></h3>
                    <button type="button" class="lumo-modal-close">&times;</button>
                </div>
                <div class="lumo-modal-body">
                    <p class="lumo-modal-post-title"></p>
                    
                    <div class="lumo-form-group">
                        <label><?php esc_html_e('Select Target Language(s):', 'lumo-ai-translator-lite'); ?></label>
                        <div class="lumo-language-options">
                            <label class="lumo-checkbox-all">
                                <input type="checkbox" id="lumo-select-all-langs" />
                                <strong><?php esc_html_e('All Languages', 'lumo-ai-translator-lite'); ?></strong>
                            </label>
                            <hr />
                            <div id="lumo-language-list" class="lumo-language-list">
                                <p class="loading"><?php esc_html_e('Loading languages...', 'lumo-ai-translator-lite'); ?></p>
                            </div>
                        </div>
                    </div>
                    
                    <div class="lumo-form-group">
                        <label>
                            <input type="checkbox" id="lumo-reset-existing" checked />
                            <?php esc_html_e('Reset existing translations (re-translate from scratch)', 'lumo-ai-translator-lite'); ?>
                        </label>
                    </div>
                </div>
                <div class="lumo-modal-footer">
                    <button type="button" class="button lumo-modal-cancel"><?php esc_html_e('Cancel', 'lumo-ai-translator-lite'); ?></button>
                    <button type="button" class="button button-primary" id="lumo-start-retranslate"><?php esc_html_e('Start Re-translation', 'lumo-ai-translator-lite'); ?></button>
                </div>
                <div class="lumo-modal-progress">
                    <div class="lumo-progress-bar">
                        <div class="lumo-progress-fill"></div>
                    </div>
                    <p class="lumo-progress-text"></p>
                </div>
            </div>
        </div>
        <?php
    }
    
    /**
     * AJAX: Get available languages for a post
     */
    public function ajax_get_available_languages() {
        check_ajax_referer('lumo_retranslate_nonce', 'nonce');
        
        if (!current_user_can('edit_posts')) {
            wp_send_json_error(__('Unauthorized', 'lumo-ai-translator-lite'));
        }
        
        $post_id = intval($_POST['post_id'] ?? 0);
        
        global $sitepress, $wpdb;
        if (!$sitepress) {
            wp_send_json_error(__('WPML not active', 'lumo-ai-translator-lite'));
        }
        
        $default_lang = $sitepress->get_default_language();
        $active_langs = $sitepress->get_active_languages();
        
        // Get post's trid
        $post = get_post($post_id);
        $element_type = 'post_' . $post->post_type;
        
        $trid = $wpdb->get_var($wpdb->prepare("
            SELECT trid FROM {$wpdb->prefix}icl_translations
            WHERE element_id = %d AND element_type = %s
        ", $post_id, $element_type));
        
        // Get existing translations
        $existing_translations = array();
        if ($trid) {
            $translations = $wpdb->get_results($wpdb->prepare("
                SELECT language_code, element_id FROM {$wpdb->prefix}icl_translations
                WHERE trid = %d AND element_id IS NOT NULL
            ", $trid));
            
            foreach ($translations as $t) {
                $existing_translations[$t->language_code] = $t->element_id;
            }
        }
        
        $languages = array();
        foreach ($active_langs as $code => $lang) {
            if ($code === $default_lang) {
                continue; // Skip default language
            }
            
            $languages[$code] = array(
                'code' => $code,
                'display_name' => $lang['display_name'],
                'native_name' => $lang['native_name'],
                'has_translation' => isset($existing_translations[$code])
            );
        }
        
        wp_send_json_success(array('languages' => $languages));
    }
    
    /**
     * AJAX: Create re-translation job
     */
    public function ajax_create_retranslate_job() {
        check_ajax_referer('lumo_retranslate_nonce', 'nonce');
        
        if (!current_user_can('edit_posts')) {
            wp_send_json_error(__('Unauthorized', 'lumo-ai-translator-lite'));
        }
        
        $post_id = intval($_POST['post_id'] ?? 0);
        $post_type = sanitize_text_field(wp_unslash($_POST['post_type'] ?? ''));
        $target_lang = sanitize_text_field(wp_unslash($_POST['target_lang'] ?? ''));
        $reset_existing = intval($_POST['reset_existing'] ?? 0);
        
        global $sitepress, $wpdb;
        
        $default_lang = $sitepress->get_default_language();
        $element_type = 'post_' . $post_type;
        
        // Get trid
        $trid = $wpdb->get_var($wpdb->prepare("
            SELECT trid FROM {$wpdb->prefix}icl_translations
            WHERE element_id = %d AND element_type = %s
        ", $post_id, $element_type));
        
        if (!$trid) {
            wp_send_json_error(__('Post not found in WPML', 'lumo-ai-translator-lite'));
        }
        
        // Check if translation exists
        $existing = $wpdb->get_row($wpdb->prepare("
            SELECT translation_id, element_id FROM {$wpdb->prefix}icl_translations
            WHERE trid = %d AND language_code = %s
        ", $trid, $target_lang));
        
        // Get AI translator user
        $ai_user = get_user_by('login', 'lumo_ai_translator');
        if (!$ai_user) {
            wp_send_json_error(__('AI Translator user not found', 'lumo-ai-translator-lite'));
        }
        
        // Find or create translation status record
        $rid = null;
        
        if ($existing && $existing->translation_id) {
            // Check if there's already a status record
            $status_record = $wpdb->get_row($wpdb->prepare("
                SELECT rid FROM {$wpdb->prefix}icl_translation_status
                WHERE translation_id = %d
            ", $existing->translation_id));
            
            if ($status_record) {
                $rid = $status_record->rid;
                
                // Reset status for re-translation
                if ($reset_existing) {
                    $wpdb->update(
                        $wpdb->prefix . 'icl_translation_status',
                        array('status' => 1, 'needs_update' => 1),
                        array('rid' => $rid),
                        array('%d', '%d'),
                        array('%d')
                    );
                }
            }
        }
        
        // Create new translation status if needed
        if (!$rid) {
            // First create translation record if it doesn't exist
            if (!$existing) {
                $wpdb->insert(
                    $wpdb->prefix . 'icl_translations',
                    array(
                        'element_type' => $element_type,
                        'element_id' => null,
                        'trid' => $trid,
                        'language_code' => $target_lang,
                        'source_language_code' => $default_lang
                    ),
                    array('%s', '%d', '%d', '%s', '%s')
                );
                $translation_id = $wpdb->insert_id;
            } else {
                $translation_id = $existing->translation_id;
            }
            
            // Create translation status
            $wpdb->insert(
                $wpdb->prefix . 'icl_translation_status',
                array(
                    'translation_id' => $translation_id,
                    'status' => 1, // waiting for translator
                    'translator_id' => $ai_user->ID,
                    'needs_update' => 1,
                    'md5' => md5($post_id . $target_lang . time()),
                    'translation_service' => 'local',
                    'batch_id' => 0,
                    'tp_id' => null,
                    'tp_revision' => 0,
                    'ts_status' => null,
                    'links_fixed' => 0,
                    '_prevstate' => null,
                    'review_status' => 'NONE'
                ),
                array('%d', '%d', '%d', '%d', '%s', '%s', '%d', '%d', '%d', '%s', '%d', '%s', '%s')
            );
            $rid = $wpdb->insert_id;
        }
        
        // Check if job already exists
        $existing_job = $wpdb->get_var($wpdb->prepare("
            SELECT job_id FROM {$wpdb->prefix}icl_translate_job
            WHERE rid = %d
        ", $rid));
        
        if ($existing_job) {
            // Reset existing job
            $wpdb->update(
                $wpdb->prefix . 'icl_translate_job',
                array(
                    'translated' => 0,
                    'translator_id' => $ai_user->ID
                ),
                array('job_id' => $existing_job),
                array('%d', '%d'),
                array('%d')
            );
            
            $job_id = $existing_job;
            
            // Check if icl_translate fields exist
            $fields_exist = $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}icl_translate WHERE job_id = %d",
                $job_id
            ));
            
            if ($fields_exist > 0) {
                // Reset existing fields
                $wpdb->update(
                    $wpdb->prefix . 'icl_translate',
                    array('field_finished' => 0, 'field_data_translated' => ''),
                    array('job_id' => $job_id),
                    array('%d', '%s'),
                    array('%d')
                );
                
                // Also update with fresh content
                $post = get_post($post_id);
                $wpdb->update(
                    $wpdb->prefix . 'icl_translate',
                    array('field_data' => base64_encode(gzcompress($post->post_title))),
                    array('job_id' => $job_id, 'field_type' => 'title'),
                    array('%s'),
                    array('%d', '%s')
                );
                $wpdb->update(
                    $wpdb->prefix . 'icl_translate',
                    array('field_data' => base64_encode(gzcompress($post->post_content))),
                    array('job_id' => $job_id, 'field_type' => 'body'),
                    array('%s'),
                    array('%d', '%s')
                );
            } else {
                // No fields exist - create them fresh (compatible with different WPML versions)
                $post = get_post($post_id);
                
                $fields = array(
                    array('field_type' => 'title', 'field_data' => base64_encode(gzcompress($post->post_title))),
                    array('field_type' => 'body', 'field_data' => base64_encode(gzcompress($post->post_content))),
                );
                
                if (!empty($post->post_excerpt)) {
                    $fields[] = array('field_type' => 'excerpt', 'field_data' => base64_encode(gzcompress($post->post_excerpt)));
                }
                
                foreach ($fields as $field) {
                    $wpdb->insert(
                        $wpdb->prefix . 'icl_translate',
                        array(
                            'job_id' => $job_id,
                            'content_id' => $post_id,
                            'field_type' => $field['field_type'],
                            'field_format' => 'base64',
                            'field_translate' => 1,
                            'field_data' => $field['field_data'],
                            'field_data_translated' => '',
                            'field_finished' => 0
                        ),
                        array('%d', '%d', '%s', '%s', '%d', '%s', '%s', '%d')
                    );
                }
            }
        } else {
            // Create new job (compatible with different WPML versions)
            $wpdb->insert(
                $wpdb->prefix . 'icl_translate_job',
                array(
                    'rid' => $rid,
                    'translator_id' => $ai_user->ID,
                    'translated' => 0,
                    'manager_id' => get_current_user_id(),
                    'revision' => 1,
                    'title' => get_the_title($post_id),
                    'deadline_date' => null,
                    'completed_date' => null,
                    'editor' => 'ate',
                    'edit_timestamp' => current_time('timestamp'),
                    'automatic' => 1
                ),
                array('%d', '%d', '%d', '%d', '%d', '%s', '%s', '%s', '%s', '%d', '%d')
            );
            $job_id = $wpdb->insert_id;
            
            // Create icl_translate fields (compatible with different WPML versions)
            $post = get_post($post_id);
            
            $fields = array(
                array('field_type' => 'title', 'field_data' => base64_encode(gzcompress($post->post_title))),
                array('field_type' => 'body', 'field_data' => base64_encode(gzcompress($post->post_content))),
            );
            
            if (!empty($post->post_excerpt)) {
                $fields[] = array('field_type' => 'excerpt', 'field_data' => base64_encode(gzcompress($post->post_excerpt)));
            }
            
            foreach ($fields as $field) {
                $wpdb->insert(
                    $wpdb->prefix . 'icl_translate',
                    array(
                        'job_id' => $job_id,
                        'content_id' => $post_id,
                        'field_type' => $field['field_type'],
                        'field_format' => 'base64',
                        'field_translate' => 1,
                        'field_data' => $field['field_data'],
                        'field_data_translated' => '',
                        'field_finished' => 0
                    ),
                    array('%d', '%d', '%s', '%s', '%d', '%s', '%s', '%d')
                );
            }
        }
        
        // First get the queue_id if it exists (to delete chunks)
        $existing_queue_id = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}lumo_ai_translator_queue WHERE job_id = %d",
            $job_id
        ));
        
        if ($existing_queue_id) {
            // Delete chunks first
            $wpdb->delete(
                $wpdb->prefix . 'lumo_ai_translator_chunks',
                array('queue_id' => $existing_queue_id),
                array('%d')
            );
            
            // Delete from queue
            $wpdb->delete(
                $wpdb->prefix . 'lumo_ai_translator_queue',
                array('job_id' => $job_id),
                array('%d')
            );
        }
        
        // DIRECTLY add to queue — include ALL translatable fields, not just title/body
        require_once LUMO_AITR_LITE_PATH . 'includes/class-queue-manager.php';
        $queue_manager = new Lumo_AITR_Lite_Queue_Manager('lumo_ai_translator_queue');
        
        $post = get_post($post_id);
        
        // Build TID map from icl_translate (matches what load_fresh_content_from_post uses)
        $tid_map = array();
        $icl_fields = $wpdb->get_results($wpdb->prepare(
            "SELECT tid, field_type FROM {$wpdb->prefix}icl_translate WHERE job_id = %d",
            $job_id
        ));
        foreach ($icl_fields as $f) {
            $tid_map[$f->field_type] = (int) $f->tid;
        }

        $content = array();

        if (!empty($post->post_title)) {
            $tid = isset($tid_map['title']) ? $tid_map['title'] : (isset($tid_map['post_title']) ? $tid_map['post_title'] : 0);
            $content[] = array('type' => 'title', 'content' => $post->post_title, 'tid' => $tid);
        }
        if (!empty($post->post_content)) {
            $tid = isset($tid_map['body']) ? $tid_map['body'] : (isset($tid_map['post_content']) ? $tid_map['post_content'] : 0);
            $content[] = array('type' => 'body', 'content' => $post->post_content, 'tid' => $tid);
        }
        if (!empty($post->post_excerpt)) {
            $tid = isset($tid_map['excerpt']) ? $tid_map['excerpt'] : (isset($tid_map['post_excerpt']) ? $tid_map['post_excerpt'] : 0);
            $content[] = array('type' => 'excerpt', 'content' => $post->post_excerpt, 'tid' => $tid);
        }

        // Include custom meta fields + package strings from existing WPML job
        // phpcs:disable WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- Fixed WPML field_type patterns, no user input.
        $extra_fields = $wpdb->get_results($wpdb->prepare(
            "SELECT tid, field_type, field_data, field_format FROM {$wpdb->prefix}icl_translate
             WHERE job_id = %d
               AND field_type NOT IN ('title','body','excerpt','post_title','post_content','post_excerpt')
               AND field_type NOT LIKE '%%_original_id'
               AND field_type NOT LIKE 'md5_%%'
               AND field_translate = 1",
            $job_id
        ));
        // phpcs:enable WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery

        foreach ($extra_fields as $ef) {
            $val = null;

            if (strpos($ef->field_type, 'field-') === 0) {
                $meta_key = substr($ef->field_type, 6);
                $val = get_post_meta($post_id, $meta_key, true);
            }

            if (empty($val) && !empty($ef->field_data)) {
                $decoded = @base64_decode($ef->field_data, true);
                if ($decoded !== false) {
                    if (strlen($decoded) >= 2 && ord($decoded[0]) === 0x78) {
                        $unz = @gzuncompress($decoded);
                        if ($unz !== false) $decoded = $unz;
                    }
                    $val = $decoded;
                }
            }

            if (!empty($val) && is_string($val) && strlen(trim($val)) >= 2 && !is_numeric(trim($val))) {
                $content[] = array(
                    'type'    => $ef->field_type,
                    'content' => $val,
                    'tid'     => (int) $ef->tid,
                );
            }
        }
        
        // Add directly to queue
        $queue_id = $queue_manager->add_to_queue(
            $job_id,
            'lumo_ai_translator',
            $content,
            $default_lang,
            $target_lang,
            5 // default priority
        );
        
        $added = ($queue_id !== false);
        
        wp_send_json_success(array(
            /* translators: %s is the target language code. */
            'message' => sprintf(__('Job created for %s', 'lumo-ai-translator-lite'), $target_lang),
            'job_id' => $job_id,
            'queue_id' => $queue_id,
            'added_to_queue' => $added
        ));
    }
}

// Initialize
new Lumo_AITR_Lite_Retranslate_Content();
