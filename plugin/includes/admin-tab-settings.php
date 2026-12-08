<?php
/**
 * Settings Tab for Lumo AI Translator
 * Modern card-based settings interface
 * 
 * @package Lumo_AITR_Lite
 * @version 2.1.0
 */

if (!defined('ABSPATH')) {
    exit;
}

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This template is included from a class method, so its variables are function scoped.

// Handle form submission
$lumo_settings_nonce = isset($_POST['lumo_settings_nonce'])
    ? sanitize_text_field(wp_unslash($_POST['lumo_settings_nonce']))
    : '';
if (isset($_POST['lumo_save_settings']) && wp_verify_nonce($lumo_settings_nonce, 'lumo_save_settings')) {
    if (current_user_can('manage_options')) {
        global $wpdb;
        $table = $wpdb->prefix . 'lumo_ai_translator_settings';
        
        // Settings to update
        $saved_provider = sanitize_text_field(wp_unslash($_POST['ai_provider'] ?? 'openai'));
        if (in_array($saved_provider, array('lumo', 'nexu'), true)) {
            $saved_provider = 'openai';
        }
        if (!Lumo_AITR_Lite_Features::provider_allowed($saved_provider)) {
            $allowed = Lumo_AITR_Lite_Features::allowed_providers();
            $saved_provider = $allowed[0];
        }
        $settings = array(
            'ai_provider' => $saved_provider,
            'ai_api_key' => sanitize_text_field(wp_unslash($_POST['ai_api_key'] ?? '')),
            'ai_model' => sanitize_text_field(wp_unslash($_POST['ai_model'] ?? 'gpt-5.6-luna')),
            'max_content_length' => absint(wp_unslash($_POST['max_content_length'] ?? 5000)),
            'queue_batch_size' => absint(wp_unslash($_POST['queue_batch_size'] ?? 10)),
            'processing_timeout' => absint(wp_unslash($_POST['processing_timeout'] ?? 60)),
            'chunk_delay' => absint(wp_unslash($_POST['chunk_delay'] ?? 2)),
            'enable_background_processing' => isset($_POST['enable_background_processing']) ? 'yes' : 'no',
            // Translation/API logging removed for sales build
            'enable_chunking' => isset($_POST['enable_chunking']) ? 'yes' : 'no',
            // Checked by default in UI; unchecked POST means user turned it off.
            'keep_original_slug' => isset($_POST['keep_original_slug']) ? 'yes' : 'no',
        );

        if (isset($_POST['custom_instructions'])) {
            $settings['custom_instructions'] = sanitize_textarea_field(wp_unslash($_POST['custom_instructions']));
        }

        $settings = apply_filters('lumoaitr/settings/save', $settings);
        
        foreach ($settings as $key => $value) {
            $wpdb->replace($table, array(
                'setting_key' => $key,
                'setting_value' => $value
            ));
        }
        
        echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__('Settings saved successfully!', 'lumo-ai-translator-lite') . '</p></div>';
    }
}

// Get current settings (use global helper or define)
if (!function_exists('lumo_get_setting_value')) {
    function lumo_get_setting_value($key, $default = '') {
        global $wpdb;
        $table = $wpdb->prefix . 'lumo_ai_translator_settings';
        $value = $wpdb->get_var($wpdb->prepare("SELECT setting_value FROM $table WHERE setting_key = %s", $key));
        return $value !== null ? $value : $default;
    }
}

$current_provider = lumo_get_setting_value('ai_provider', 'openai');
if (in_array($current_provider, array('lumo', 'nexu'), true)) {
    $current_provider = 'openai';
}
$current_model = lumo_get_setting_value('ai_model', 'gpt-5.6-luna');
if (in_array($current_model, array('lumo-ai', 'nexu-ai', 'gpt-5.4-mini', 'gpt-5.4-nano', 'gpt-5.4'), true)) {
    $current_model = 'gpt-5.6-luna';
}
?>

<div class="lumo-page-header">
    <div>
        <h2 class="lumo-page-title">
        <span class="dashicons dashicons-admin-generic"></span>
            <?php esc_html_e('Settings', 'lumo-ai-translator-lite'); ?>
            <?php if (defined('LUMO_AITR_LITE_VERSION')) : ?>
                <span class="lumo-badge" style="margin-left:8px;background:#E0E7FF;color:#3730A3;font-size:12px;vertical-align:middle;">
                    v<?php echo esc_html(LUMO_AITR_LITE_VERSION); ?>
                </span>
            <?php endif; ?>
        </h2>
        <p class="lumo-page-description"><?php esc_html_e('Configure AI providers, API settings, and translation parameters', 'lumo-ai-translator-lite'); ?></p>
    </div>
    </div>

<div class="lumo-tab-content">
    <form method="post" action="<?php echo esc_url(admin_url('admin.php?page=lumo-ai-translator-lite&tab=settings')); ?>" id="lumo-settings-form">
        <?php wp_nonce_field('lumo_save_settings', 'lumo_settings_nonce'); ?>
        <input type="hidden" name="lumo_save_settings" value="1">

        <!-- AI Provider Configuration -->
        <div class="lumo-card lumo-fade-in">
            <div class="lumo-card-header">
                <h3 class="lumo-card-title">
                    <span class="dashicons dashicons-admin-network"></span>
                    <?php esc_html_e('AI Provider Configuration', 'lumo-ai-translator-lite'); ?>
                </h3>
                <p class="lumo-card-description"><?php esc_html_e('Select and configure your AI translation service', 'lumo-ai-translator-lite'); ?></p>
            </div>
            <div class="lumo-card-body">
                <div class="lumo-ai-provider-fields">
                    <!-- AI Provider (card grid) -->
                    <div class="lumo-form-group">
                        <label class="lumo-form-label"><?php esc_html_e('AI Provider', 'lumo-ai-translator-lite'); ?></label>
                        <div class="lumo-provider-grid" id="lumo-provider-grid" role="radiogroup" aria-label="<?php esc_attr_e('AI provider', 'lumo-ai-translator-lite'); ?>">
                            <div class="lumo-cards-loading" aria-hidden="true"><span class="dashicons dashicons-update lumo-spin"></span></div>
                        </div>
                        <input type="hidden" name="ai_provider" id="ai-provider-value" value="<?php echo esc_attr($current_provider); ?>">
                        <p class="lumo-form-help lumo-provider-hint" id="lumo-provider-hint" aria-live="polite"></p>
                    </div>

                    <!-- API Key -->
                    <div class="lumo-form-group">
                        <label class="lumo-form-label" for="lumo-ai-api-key-input"><?php esc_html_e('API Key', 'lumo-ai-translator-lite'); ?></label>
                        <input type="password" name="ai_api_key" id="lumo-ai-api-key-input" class="lumo-form-input"
                               value="<?php echo esc_attr(lumo_get_setting_value('ai_api_key')); ?>"
                               placeholder="<?php esc_attr_e('Enter API key…', 'lumo-ai-translator-lite'); ?>" autocomplete="off" />
                        <p class="lumo-form-description"><?php esc_html_e('Paste the key from your provider dashboard.', 'lumo-ai-translator-lite'); ?></p>
                    </div>

                    <!-- AI Model (card grid) -->
                    <div class="lumo-form-group lumo-form-group--model">
                        <div class="lumo-model-grid-head">
                            <label class="lumo-form-label"><?php esc_html_e('AI Model', 'lumo-ai-translator-lite'); ?></label>
                        </div>
                        <div class="lumo-model-grid" id="lumo-model-grid"
                             role="radiogroup"
                             aria-label="<?php esc_attr_e('AI model', 'lumo-ai-translator-lite'); ?>"
                             data-current-model="<?php echo esc_attr($current_model); ?>">
                            <div class="lumo-cards-loading" aria-hidden="true"><span class="dashicons dashicons-update lumo-spin"></span></div>
                        </div>
                        <input type="hidden" name="ai_model" id="ai-model-value" value="<?php echo esc_attr($current_model); ?>">
                        <input type="hidden" name="current_ai_model" id="lumo-current-ai-model" value="<?php echo esc_attr($current_model); ?>">
                        <p class="lumo-form-description"><?php esc_html_e('Pick the model used for WPML translations. Each card shows what the model is best at.', 'lumo-ai-translator-lite'); ?></p>
                    </div>

                    <div class="lumo-ai-connection-panel" role="region" aria-label="<?php esc_attr_e('Connection test', 'lumo-ai-translator-lite'); ?>">
                        <div class="lumo-ai-connection-panel__head">
                            <span class="lumo-ai-connection-panel__icon dashicons dashicons-yes-alt" aria-hidden="true"></span>
                            <div class="lumo-ai-connection-panel__head-text">
                                <span class="lumo-ai-connection-panel__title"><?php esc_html_e('Connection test', 'lumo-ai-translator-lite'); ?></span>
                                <p class="lumo-ai-connection-panel__lead"><?php esc_html_e('Send a short live request using your saved key and model.', 'lumo-ai-translator-lite'); ?></p>
                            </div>
                        </div>
                        <div class="lumo-ai-connection-panel__row">
                            <button type="button" class="lumo-btn lumo-btn-secondary" id="test-connection-btn">
                                <?php esc_html_e('Test connection', 'lumo-ai-translator-lite'); ?>
                            </button>
                            <div id="test-result" class="lumo-connection-test-result" style="display:none;" role="status" aria-live="polite"></div>
                        </div>
                        <p class="lumo-form-description lumo-ai-connection-panel__note"><?php esc_html_e('Uses values already saved to the database. Save the form first if you changed the key or model.', 'lumo-ai-translator-lite'); ?></p>
                    </div>
                </div>
            </div>
        </div>

        <!-- Translation Settings -->
        <div class="lumo-card lumo-fade-in">
            <div class="lumo-card-header">
                <h3 class="lumo-card-title">
                    <span class="dashicons dashicons-translation"></span>
                    <?php esc_html_e('Translation Settings', 'lumo-ai-translator-lite'); ?>
                </h3>
                <p class="lumo-card-description"><?php esc_html_e('Configure how translations are processed', 'lumo-ai-translator-lite'); ?></p>
                    </div>
            <div class="lumo-card-body">
                <div class="lumo-form-grid">
                    <!-- Max Content Length -->
                    <div class="lumo-form-group">
                        <label class="lumo-form-label"><?php esc_html_e('Max Content Length (chars)', 'lumo-ai-translator-lite'); ?></label>
                        <input type="number" name="max_content_length" class="lumo-form-input" 
                               value="<?php echo esc_attr(lumo_get_setting_value('max_content_length', '5000')); ?>" 
                               min="1000" max="50000" step="1000" />
                        <p class="lumo-form-description"><?php esc_html_e('Maximum characters per chunk for large content', 'lumo-ai-translator-lite'); ?></p>
                </div>
                
                    <!-- Queue Batch Size -->
                    <div class="lumo-form-group">
                        <label class="lumo-form-label"><?php esc_html_e('Queue Batch Size', 'lumo-ai-translator-lite'); ?></label>
                        <input type="number" name="queue_batch_size" class="lumo-form-input" 
                               value="<?php echo esc_attr(lumo_get_setting_value('queue_batch_size', '10')); ?>" 
                               min="1" max="50" />
                        <p class="lumo-form-description"><?php esc_html_e('Number of jobs to process per batch', 'lumo-ai-translator-lite'); ?></p>
                </div>
                
                    <!-- Processing Timeout -->
                    <div class="lumo-form-group">
                        <label class="lumo-form-label"><?php esc_html_e('Processing Timeout (seconds)', 'lumo-ai-translator-lite'); ?></label>
                        <input type="number" name="processing_timeout" class="lumo-form-input" 
                               value="<?php echo esc_attr(lumo_get_setting_value('processing_timeout', '60')); ?>" 
                               min="30" max="300" />
                        <p class="lumo-form-description"><?php esc_html_e('Maximum time for each API request', 'lumo-ai-translator-lite'); ?></p>
                </div>
                
                    <!-- Chunk Delay -->
                    <div class="lumo-form-group">
                        <label class="lumo-form-label"><?php esc_html_e('Chunk Delay (seconds)', 'lumo-ai-translator-lite'); ?></label>
                        <input type="number" name="chunk_delay" class="lumo-form-input" 
                               value="<?php echo esc_attr(lumo_get_setting_value('chunk_delay', '2')); ?>" 
                               min="0" max="10" />
                        <p class="lumo-form-description"><?php esc_html_e('Delay between chunk translations to avoid rate limits', 'lumo-ai-translator-lite'); ?></p>
                    </div>
                </div>

                <div class="lumo-form-group" style="margin-top: 8px; padding: 16px; background: #F0FDF4; border: 1px solid #BBF7D0; border-radius: 8px;">
                    <label style="display: flex; align-items: flex-start; gap: 12px; cursor: pointer;">
                        <input type="checkbox" name="keep_original_slug" value="yes" style="margin-top: 3px;"
                               <?php checked(lumo_get_setting_value('keep_original_slug', 'yes'), 'yes'); ?> />
                        <span>
                            <strong><?php esc_html_e('Keep original URL slug', 'lumo-ai-translator-lite'); ?></strong>
                            <p class="lumo-form-description lumo-mb-0">
                                <?php esc_html_e('Recommended. Do not translate the post slug — same behavior as WPML Automated Translation. Example: /de/digital-transformation-services/ instead of a German slug with -de.', 'lumo-ai-translator-lite'); ?>
                            </p>
                        </span>
                    </label>
                </div>
                
                    </div>
                </div>
                
        <!-- Custom Instructions -->
        <?php if (lumoaitr_lite_feature_enabled('custom_instructions')) : ?>
        <div class="lumo-card lumo-fade-in">
            <div class="lumo-card-header">
                <h3 class="lumo-card-title">
                    <span class="dashicons dashicons-edit-page"></span>
                    <?php esc_html_e('Custom Instructions', 'lumo-ai-translator-lite'); ?>
                </h3>
                <p class="lumo-card-description"><?php esc_html_e('Add custom instructions for different types of content', 'lumo-ai-translator-lite'); ?></p>
            </div>
            <div class="lumo-card-body">
                
                <!-- Global Instructions -->
                <div class="lumo-form-group" style="margin-bottom: 24px;">
                    <label class="lumo-form-label">
                        <span class="dashicons dashicons-admin-site" style="color: #2271b1;"></span>
                        <?php esc_html_e('Global Instructions (applies to ALL translations)', 'lumo-ai-translator-lite'); ?>
                    </label>
                    <textarea name="custom_instructions" class="lumo-form-textarea" rows="4" 
                              placeholder="<?php esc_attr_e('Example: Keep brand names consistent. Keep technical terms in English. Use the site tone of voice...', 'lumo-ai-translator-lite'); ?>"
                              style="width: 100%; font-family: inherit; padding: 12px;"><?php echo esc_textarea(lumo_get_setting_value('custom_instructions', '')); ?></textarea>
                    <p class="lumo-form-description" style="margin-top: 4px;">
                        <?php esc_html_e('Brand names, terminology, words to keep untranslated, general tone/style', 'lumo-ai-translator-lite'); ?>
                    </p>
                </div>
                
                
            </div>
        </div>
        <?php endif; ?>
        
        <!-- Advanced Options -->
        <div class="lumo-card lumo-fade-in">
            <div class="lumo-card-header">
                <h3 class="lumo-card-title">
                    <span class="dashicons dashicons-admin-tools"></span>
                    <?php esc_html_e('Advanced Options', 'lumo-ai-translator-lite'); ?>
                </h3>
                <p class="lumo-card-description"><?php esc_html_e('Fine-tune plugin behavior and features', 'lumo-ai-translator-lite'); ?></p>
                    </div>
            <div class="lumo-card-body">
                <div class="lumo-form-group">
                    <label style="display: flex; align-items: center; gap: 12px; cursor: pointer;">
                        <input type="checkbox" name="enable_background_processing" value="yes" 
                               <?php checked(lumo_get_setting_value('enable_background_processing', 'yes'), 'yes'); ?> />
                        <span>
                            <strong><?php esc_html_e('Enable Background Processing', 'lumo-ai-translator-lite'); ?></strong>
                            <p class="lumo-form-description lumo-mb-0"><?php esc_html_e('Process translation queue automatically via WordPress cron', 'lumo-ai-translator-lite'); ?></p>
                        </span>
                    </label>
                </div>
                
                <div class="lumo-form-group">
                    <label style="display: flex; align-items: center; gap: 12px; cursor: pointer;">
                        <input type="checkbox" name="enable_chunking" value="yes" 
                               <?php checked(lumo_get_setting_value('enable_chunking', 'yes'), 'yes'); ?> />
                        <span>
                            <strong><?php esc_html_e('Enable Content Chunking', 'lumo-ai-translator-lite'); ?></strong>
                            <p class="lumo-form-description lumo-mb-0"><?php esc_html_e('Split large content into smaller chunks for better translation', 'lumo-ai-translator-lite'); ?></p>
                        </span>
                        </label>
                </div>

                </div>
            </div>
            
        <!-- Save Button (Footer) -->
        <div style="text-align: right; padding-top: 24px;">
            <button type="submit" class="lumo-btn lumo-btn-primary" style="padding: 12px 32px; font-size: 16px;">
                    <span class="dashicons dashicons-yes"></span>
                <?php esc_html_e('Save All Settings', 'lumo-ai-translator-lite'); ?>
                </button>
            </div>
        </form>
        
        <!-- Database Status Section -->
        <?php
        global $wpdb;
        
        // Check all required tables and columns
        $db_checks = array();
        
        // 1. Queue table
        $queue_table = $wpdb->prefix . 'lumo_ai_translator_queue';
        $queue_exists = $wpdb->get_var("SHOW TABLES LIKE '$queue_table'") == $queue_table;
        $db_checks['queue_table'] = array(
            'name' => 'Queue Table',
            'table' => $queue_table,
            'exists' => $queue_exists,
            'type' => 'table'
        );
        
        // 2. progress_percent column in queue
        if ($queue_exists) {
            $progress_col = $wpdb->get_var("SHOW COLUMNS FROM $queue_table LIKE 'progress_percent'");
            $db_checks['progress_column'] = array(
                'name' => 'Progress Column',
                'table' => $queue_table,
                'exists' => !empty($progress_col),
                'type' => 'column'
            );
        }
        
        // 3. Settings table
        $settings_table = $wpdb->prefix . 'lumo_ai_translator_settings';
        $db_checks['settings_table'] = array(
            'name' => 'Settings Table',
            'table' => $settings_table,
            'exists' => $wpdb->get_var("SHOW TABLES LIKE '$settings_table'") == $settings_table,
            'type' => 'table'
        );
        
        // 4. Chunks table
        $chunks_table = $wpdb->prefix . 'lumo_ai_translator_chunks';
        $db_checks['chunks_table'] = array(
            'name' => 'Chunks Table',
            'table' => $chunks_table,
            'exists' => $wpdb->get_var("SHOW TABLES LIKE '$chunks_table'") == $chunks_table,
            'type' => 'table'
        );
        
        // 5. Job Logs table
        $job_logs_table = $wpdb->prefix . 'lumo_ai_translator_job_logs';
        $db_checks['job_logs_table'] = array(
            'name' => 'Job Activity Logs Table',
            'table' => $job_logs_table,
            'exists' => $wpdb->get_var("SHOW TABLES LIKE '$job_logs_table'") == $job_logs_table,
            'type' => 'table'
        );
        
        // Count issues
        $issues = 0;
        foreach ($db_checks as $check) {
            if (!$check['exists']) $issues++;
        }
        ?>
        
        <div class="lumo-card lumo-mt-24">
            <div class="lumo-card-header">
                <h3 class="lumo-card-title">
                    <span class="dashicons dashicons-database"></span>
                    <?php esc_html_e('Database Status', 'lumo-ai-translator-lite'); ?>
                    <?php if ($issues > 0): ?>
                        <span class="lumo-badge" style="background: #FEE2E2; color: #991B1B;"><?php echo (int) $issues; ?> issues</span>
                    <?php else: ?>
                        <span class="lumo-badge" style="background: #D1FAE5; color: #065F46;">✓ OK</span>
                    <?php endif; ?>
                </h3>
                <p class="lumo-card-description"><?php esc_html_e('Check database tables and fix any issues', 'lumo-ai-translator-lite'); ?></p>
            </div>
            <div class="lumo-card-body">
                <table class="lumo-table" style="margin: 0;">
                    <thead>
                        <tr>
                            <th><?php esc_html_e('Component', 'lumo-ai-translator-lite'); ?></th>
                            <th><?php esc_html_e('Table/Column', 'lumo-ai-translator-lite'); ?></th>
                            <th><?php esc_html_e('Status', 'lumo-ai-translator-lite'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($db_checks as $key => $check): ?>
                        <tr>
                            <td><strong><?php echo esc_html($check['name']); ?></strong></td>
                            <td><code style="font-size: 11px;"><?php echo esc_html($check['table']); ?></code></td>
                            <td>
                                <?php if ($check['exists']): ?>
                                    <span style="color: #065F46; font-weight: 600;">✓ <?php esc_html_e('OK', 'lumo-ai-translator-lite'); ?></span>
                                <?php else: ?>
                                    <span style="color: #991B1B; font-weight: 600;">✗ <?php esc_html_e('Missing', 'lumo-ai-translator-lite'); ?></span>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                
                <?php if ($issues > 0): ?>
                <div style="margin-top: 16px; padding: 16px; background: #FEF2F2; border-radius: 8px; border-left: 4px solid #DC2626;">
                    <p style="margin: 0 0 12px 0; color: #991B1B; font-weight: 600;">
                        <span class="dashicons dashicons-warning lumo-dashicon-inline"></span>
                        <?php
                        /* translators: %d is the number of database problems that were detected. */
                        printf(esc_html__('%d database issue(s) found!', 'lumo-ai-translator-lite'), (int) $issues);
                        ?>
                    </p>
                    <button type="button" id="lumo-fix-database" class="lumo-btn lumo-btn-danger">
                        <span class="dashicons dashicons-admin-tools"></span>
                        <?php esc_html_e('Fix Database Issues', 'lumo-ai-translator-lite'); ?>
                    </button>
                </div>
                <?php else: ?>
                <div style="margin-top: 16px; padding: 16px; background: #F0FDF4; border-radius: 8px; border-left: 4px solid #10B981;">
                    <p style="margin: 0; color: #065F46; font-weight: 600;">
                        <span class="dashicons dashicons-yes-alt lumo-dashicon-inline"></span>
                        <?php esc_html_e('All database tables are properly configured!', 'lumo-ai-translator-lite'); ?>
                    </p>
                </div>
                <?php endif; ?>
            </div>
        </div>
        
        <!-- External Cron Configuration -->
        <?php
        $cron_secret = get_option('lumo_cron_secret_key');
        if (empty($cron_secret)) {
            $cron_secret = wp_generate_password(32, false);
            update_option('lumo_cron_secret_key', $cron_secret, false);
        }
        $cron_url_rest = rest_url('lumo-ai-translator-lite/v1/process') . '?key=' . $cron_secret;
        ?>
        <div class="lumo-card lumo-mt-24">
            <div class="lumo-card-header">
                <h3 class="lumo-card-title">
                    <span class="dashicons dashicons-clock"></span>
                    <?php esc_html_e('External Cron Setup (Recommended)', 'lumo-ai-translator-lite'); ?>
                </h3>
                <p class="lumo-card-description"><?php esc_html_e('For 100% reliable background processing, set up a server cron job', 'lumo-ai-translator-lite'); ?></p>
            </div>
            <div class="lumo-card-body">
                <div style="padding: 16px; background: #EFF6FF; border-radius: 8px; border-left: 4px solid #3B82F6; margin-bottom: 16px;">
                    <p style="margin: 0 0 8px 0; color: #1E40AF; font-weight: 600;">
                        <span class="dashicons dashicons-info lumo-dashicon-inline"></span>
                        <?php esc_html_e('Why use external cron?', 'lumo-ai-translator-lite'); ?>
                    </p>
                    <p style="margin: 0; color: #1E3A8A; font-size: 13px;">
                        <?php esc_html_e('WordPress cron only runs when someone visits your site. External cron ensures translations continue even when no one is browsing.', 'lumo-ai-translator-lite'); ?>
                    </p>
                </div>
                
                <!-- Server cron endpoint -->
                <div style="padding: 16px; background: #F9FAFB; border-radius: 8px; border: 1px solid #E5E7EB;">
                    <h4 style="margin: 0 0 12px 0; color: #374151; font-size: 14px;">
                        <span class="dashicons dashicons-rest-api lumo-dashicon-inline"></span>
                        <?php esc_html_e('Call this URL from your server cron', 'lumo-ai-translator-lite'); ?>
                    </h4>
                    
                    <div class="lumo-form-group">
                        <label class="lumo-form-label" style="font-size: 12px;"><?php esc_html_e('REST API URL', 'lumo-ai-translator-lite'); ?></label>
                        <div style="display: flex; gap: 8px;">
                            <input type="text" class="lumo-form-input" value="<?php echo esc_attr($cron_url_rest); ?>" readonly id="lumo-cron-rest" style="flex: 1; font-family: monospace; font-size: 11px;">
                            <button type="button" class="lumo-btn lumo-btn-secondary lumo-copy-to-clipboard" data-copy-target="lumo-cron-rest">
                                <span class="dashicons dashicons-clipboard"></span> Copy
                            </button>
                        </div>
                    </div>
                </div>
                
                <div style="margin-top: 16px; padding: 12px; background: #FEF3C7; border-radius: 8px;">
                    <p style="margin: 0; color: #92400E; font-size: 13px;">
                        <span class="dashicons dashicons-lock lumo-dashicon-inline"></span>
                        <strong><?php esc_html_e('Security:', 'lumo-ai-translator-lite'); ?></strong>
                        <?php esc_html_e('Keep this URL secret. The secret key protects against unauthorized access.', 'lumo-ai-translator-lite'); ?>
                    </p>
                </div>
            </div>
        </div>
</div>
