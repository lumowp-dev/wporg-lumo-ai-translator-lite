<?php
/**
 * Tour Guide Modal HTML
 * Complete documentation and step-by-step guide
 * 
 * @package Lumo_AITR_Lite
 * @version 1.0.0
 */

if (!defined('ABSPATH')) {
    exit;
}

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This template is included from a class method, so its variables are function scoped.

$plugin_url = plugins_url('', dirname(__FILE__));
?>

<!-- Tour Guide Modal Overlay -->
<div class="lumo-tour-overlay">
    <div class="lumo-tour-modal">
        <!-- Header -->
        <div class="lumo-tour-header">
            <h2>
                <span class="dashicons dashicons-book-alt"></span>
                <?php esc_html_e('Complete Guide', 'lumo-ai-translator-lite'); ?>
            </h2>
            <button type="button" class="lumo-tour-close">
                <span class="dashicons dashicons-no-alt"></span>
            </button>
        </div>

        <!-- Body -->
        <div class="lumo-tour-body">
            <!-- Sidebar Navigation -->
            <div class="lumo-tour-sidebar">
                <nav class="lumo-tour-nav">
                    <button class="lumo-tour-nav-item active" data-step="0">
                        <span class="lumo-step-num">1</span>
                        <?php esc_html_e('Requirements', 'lumo-ai-translator-lite'); ?>
                    </button>
                    <button class="lumo-tour-nav-item" data-step="1">
                        <span class="lumo-step-num">2</span>
                        <?php esc_html_e('Add Translator', 'lumo-ai-translator-lite'); ?>
                    </button>
                    <button class="lumo-tour-nav-item" data-step="2">
                        <span class="lumo-step-num">3</span>
                        <?php esc_html_e('Send to Queue', 'lumo-ai-translator-lite'); ?>
                    </button>
                    <button class="lumo-tour-nav-item" data-step="3">
                        <span class="lumo-step-num">4</span>
                        <?php esc_html_e('Settings', 'lumo-ai-translator-lite'); ?>
                    </button>
                    <button class="lumo-tour-nav-item" data-step="4">
                        <span class="lumo-step-num">5</span>
                        <?php esc_html_e('Queue Status', 'lumo-ai-translator-lite'); ?>
                    </button>
                    <button class="lumo-tour-nav-item" data-step="5">
                        <span class="lumo-step-num">6</span>
                        <?php esc_html_e('Cron Setup', 'lumo-ai-translator-lite'); ?>
                    </button>
                    <button class="lumo-tour-nav-item" data-step="6">
                        <span class="lumo-step-num">7</span>
                        <?php esc_html_e('Statistics', 'lumo-ai-translator-lite'); ?>
                    </button>
                </nav>
            </div>

            <!-- Content Area -->
            <div class="lumo-tour-content">

                <!-- Step 1: Requirements -->
                <div class="lumo-tour-step active" data-step="0">
                    <h3>
                        <span class="dashicons dashicons-warning"></span>
                        <?php esc_html_e('Prerequisites', 'lumo-ai-translator-lite'); ?>
                    </h3>
                    
                    <p><?php esc_html_e('Before using Auto AI Translator For WPML, make sure you have the following plugins installed and activated:', 'lumo-ai-translator-lite'); ?></p>

                    <div class="lumo-tour-requirements">
                        <h4>
                            <span class="dashicons dashicons-yes-alt"></span>
                            <?php esc_html_e('Required Plugins', 'lumo-ai-translator-lite'); ?>
                        </h4>
                        <ul>
                            <li><strong>WPML Multilingual CMS</strong> - <?php esc_html_e('Core multilingual plugin', 'lumo-ai-translator-lite'); ?></li>
                            <li><strong>WPML String Translation</strong> - <?php esc_html_e('For translating theme/plugin strings', 'lumo-ai-translator-lite'); ?></li>
                            <li><strong>WPML Translation Management</strong> - <?php esc_html_e('Required for job management', 'lumo-ai-translator-lite'); ?></li>
                        </ul>
                    </div>

                    <div class="lumo-tour-info">
                        <span class="dashicons dashicons-info"></span>
                        <p><?php esc_html_e('Optional but recommended: WPML WooCommerce Multilingual (for WooCommerce stores) and WPML Media Translation.', 'lumo-ai-translator-lite'); ?></p>
                    </div>

                    <h4><?php esc_html_e('OpenAI API Key Required', 'lumo-ai-translator-lite'); ?></h4>
                    <p><?php esc_html_e('You will also need your own OpenAI API key:', 'lumo-ai-translator-lite'); ?></p>

                    <div class="lumo-tour-features">
                        <div class="lumo-tour-feature">
                            <h5><span class="dashicons dashicons-cloud"></span> OpenAI</h5>
                            <p>GPT-5.6 Sol, Terra, Luna</p>
                        </div>
                        <div class="lumo-tour-feature">
                            <h5><span class="dashicons dashicons-admin-links"></span> <?php esc_html_e('Where to get it', 'lumo-ai-translator-lite'); ?></h5>
                            <p><?php esc_html_e('Create the key in your OpenAI account, then paste it in Settings.', 'lumo-ai-translator-lite'); ?></p>
                        </div>
                    </div>
                </div>

                <!-- Step 2: Add Translator to WPML -->
                <div class="lumo-tour-step" data-step="1">
                    <h3>
                        <span class="dashicons dashicons-admin-users"></span>
                        <?php esc_html_e('Add AI Translator to WPML', 'lumo-ai-translator-lite'); ?>
                    </h3>
                    
                    <p><?php esc_html_e('First, you need to add our AI Translator as a translator in WPML Translation Management.', 'lumo-ai-translator-lite'); ?></p>

                    <ol class="lumo-tour-steps-list">
                        <li>
                            <strong><?php esc_html_e('Go to WPML > Translation Management', 'lumo-ai-translator-lite'); ?></strong>
                            <span><?php esc_html_e('In your WordPress admin menu, navigate to WPML > Translation Management.', 'lumo-ai-translator-lite'); ?></span>
                        </li>
                        <li>
                            <strong><?php esc_html_e('Click on "Translators" tab', 'lumo-ai-translator-lite'); ?></strong>
                            <span><?php esc_html_e('Select the Translators tab at the top of the page.', 'lumo-ai-translator-lite'); ?></span>
                        </li>
                        <li>
                            <strong><?php esc_html_e('Find "Auto AI Translator For WPML" user', 'lumo-ai-translator-lite'); ?></strong>
                            <span><?php esc_html_e('Our plugin creates a special user. Add it as translator for all language pairs.', 'lumo-ai-translator-lite'); ?></span>
                        </li>
                        <li>
                            <strong><?php esc_html_e('Assign language pairs', 'lumo-ai-translator-lite'); ?></strong>
                            <span><?php esc_html_e('Enable translation from your default language to all target languages.', 'lumo-ai-translator-lite'); ?></span>
                        </li>
                    </ol>

                    <div class="lumo-tour-image">
                        <img src="<?php echo esc_url($plugin_url . '/assets/image/add-ai-translator-in-wpml.jpg'); ?>" alt="Add AI Translator in WPML">
                        <div class="lumo-tour-image-caption">
                            <span class="dashicons dashicons-camera"></span>
                            <?php esc_html_e('Screenshot: Adding Auto AI Translator For WPML in WPML Translation Management', 'lumo-ai-translator-lite'); ?>
                        </div>
                    </div>

                    <div class="lumo-tour-success">
                        <span class="dashicons dashicons-yes-alt"></span>
                        <p><?php esc_html_e('After adding the translator, you can start sending content for AI translation!', 'lumo-ai-translator-lite'); ?></p>
                    </div>
                </div>

                <!-- Step 3: Send Content to Queue -->
                <div class="lumo-tour-step" data-step="2">
                    <h3>
                        <span class="dashicons dashicons-upload"></span>
                        <?php esc_html_e('Send Content to Translation Queue', 'lumo-ai-translator-lite'); ?>
                    </h3>
                    
                    <p><?php esc_html_e('Now you can send any post, page, or product for AI translation. Here is how:', 'lumo-ai-translator-lite'); ?></p>

                    <ol class="lumo-tour-steps-list">
                        <li>
                            <strong><?php esc_html_e('Go to WPML > Translation Management', 'lumo-ai-translator-lite'); ?></strong>
                            <span><?php esc_html_e('Navigate to the Translation Dashboard.', 'lumo-ai-translator-lite'); ?></span>
                        </li>
                        <li>
                            <strong><?php esc_html_e('Select content to translate', 'lumo-ai-translator-lite'); ?></strong>
                            <span><?php esc_html_e('Use filters to find posts/pages, then check the ones you want to translate.', 'lumo-ai-translator-lite'); ?></span>
                        </li>
                        <li>
                            <strong><?php esc_html_e('Choose target languages', 'lumo-ai-translator-lite'); ?></strong>
                            <span><?php esc_html_e('Select which languages you want to translate to.', 'lumo-ai-translator-lite'); ?></span>
                        </li>
                        <li>
                            <strong><?php esc_html_e('Select "Auto AI Translator For WPML"', 'lumo-ai-translator-lite'); ?></strong>
                            <span><?php esc_html_e('Choose our translator from the dropdown and click "Add to translation basket".', 'lumo-ai-translator-lite'); ?></span>
                        </li>
                        <li>
                            <strong><?php esc_html_e('Send the basket', 'lumo-ai-translator-lite'); ?></strong>
                            <span><?php esc_html_e('Go to Translation Basket and send all jobs.', 'lumo-ai-translator-lite'); ?></span>
                        </li>
                    </ol>

                    <div class="lumo-tour-image">
                        <img src="<?php echo esc_url($plugin_url . '/assets/image/add-post-to-job-in-wpml-page.png'); ?>" alt="Add post to translation job">
                        <div class="lumo-tour-image-caption">
                            <span class="dashicons dashicons-camera"></span>
                            <?php esc_html_e('Screenshot: Sending content to AI translation queue', 'lumo-ai-translator-lite'); ?>
                        </div>
                    </div>

                    <div class="lumo-tour-info">
                        <span class="dashicons dashicons-info"></span>
                        <p><?php esc_html_e('Jobs will appear in our Queue Status tab and start processing automatically!', 'lumo-ai-translator-lite'); ?></p>
                    </div>
                </div>

                <!-- Step 4: Settings -->
                <div class="lumo-tour-step" data-step="3">
                    <h3>
                        <span class="dashicons dashicons-admin-settings"></span>
                        <?php esc_html_e('Configure Settings', 'lumo-ai-translator-lite'); ?>
                    </h3>
                    
                    <p><?php esc_html_e('Configure your AI provider and translation settings for optimal results.', 'lumo-ai-translator-lite'); ?></p>

                    <div class="lumo-tour-features">
                        <div class="lumo-tour-feature">
                            <h5><span class="dashicons dashicons-admin-network"></span> <?php esc_html_e('AI Provider', 'lumo-ai-translator-lite'); ?></h5>
                            <p><?php esc_html_e('Select your preferred AI service and enter API key.', 'lumo-ai-translator-lite'); ?></p>
                        </div>
                        <div class="lumo-tour-feature">
                            <h5><span class="dashicons dashicons-performance"></span> <?php esc_html_e('Model Selection', 'lumo-ai-translator-lite'); ?></h5>
                            <p><?php esc_html_e('Choose AI model based on quality vs speed needs.', 'lumo-ai-translator-lite'); ?></p>
                        </div>
                        <div class="lumo-tour-feature">
                            <h5><span class="dashicons dashicons-editor-quote"></span> <?php esc_html_e('Custom Instructions', 'lumo-ai-translator-lite'); ?></h5>
                            <p><?php esc_html_e('Add custom prompts for titles, body, terms, etc.', 'lumo-ai-translator-lite'); ?></p>
                        </div>
                        <div class="lumo-tour-feature">
                            <h5><span class="dashicons dashicons-controls-repeat"></span> <?php esc_html_e('Processing Settings', 'lumo-ai-translator-lite'); ?></h5>
                            <p><?php esc_html_e('Configure batch size, timeouts, and chunking.', 'lumo-ai-translator-lite'); ?></p>
                        </div>
                    </div>

                    <div class="lumo-tour-warning">
                        <span class="dashicons dashicons-warning"></span>
                        <p><?php esc_html_e('Keep your API key secure! Never share it publicly.', 'lumo-ai-translator-lite'); ?></p>
                    </div>

                    <h4><?php esc_html_e('Custom Instructions Tips', 'lumo-ai-translator-lite'); ?></h4>
                    <p><?php esc_html_e('You can provide specific instructions for different content types:', 'lumo-ai-translator-lite'); ?></p>
                    <ul class="lumo-tour-steps-list">
                        <li>
                            <strong><?php esc_html_e('Titles', 'lumo-ai-translator-lite'); ?></strong>
                            <span><?php esc_html_e('Keep SEO-friendly, maintain keywords, be concise.', 'lumo-ai-translator-lite'); ?></span>
                        </li>
                        <li>
                            <strong><?php esc_html_e('Body Content', 'lumo-ai-translator-lite'); ?></strong>
                            <span><?php esc_html_e('Preserve formatting, maintain tone and style.', 'lumo-ai-translator-lite'); ?></span>
                        </li>
                        <li>
                            <strong><?php esc_html_e('Categories & Tags', 'lumo-ai-translator-lite'); ?></strong>
                            <span><?php esc_html_e('Use common terms in target language.', 'lumo-ai-translator-lite'); ?></span>
                        </li>
                    </ul>
                </div>

                <!-- Step 5: Queue Status -->
                <div class="lumo-tour-step" data-step="4">
                    <h3>
                        <span class="dashicons dashicons-list-view"></span>
                        <?php esc_html_e('Queue Status Tab', 'lumo-ai-translator-lite'); ?>
                    </h3>
                    
                    <p><?php esc_html_e('Monitor all your translation jobs in real-time with live progress tracking.', 'lumo-ai-translator-lite'); ?></p>

                    <div class="lumo-tour-features">
                        <div class="lumo-tour-feature">
                            <h5><span class="dashicons dashicons-clock"></span> <?php esc_html_e('Pending', 'lumo-ai-translator-lite'); ?></h5>
                            <p><?php esc_html_e('Jobs waiting to be processed.', 'lumo-ai-translator-lite'); ?></p>
                        </div>
                        <div class="lumo-tour-feature">
                            <h5><span class="dashicons dashicons-update"></span> <?php esc_html_e('Processing', 'lumo-ai-translator-lite'); ?></h5>
                            <p><?php esc_html_e('Currently being translated by AI.', 'lumo-ai-translator-lite'); ?></p>
                        </div>
                        <div class="lumo-tour-feature">
                            <h5><span class="dashicons dashicons-yes-alt"></span> <?php esc_html_e('Completed', 'lumo-ai-translator-lite'); ?></h5>
                            <p><?php esc_html_e('Successfully translated jobs.', 'lumo-ai-translator-lite'); ?></p>
                        </div>
                        <div class="lumo-tour-feature">
                            <h5><span class="dashicons dashicons-warning"></span> <?php esc_html_e('Failed', 'lumo-ai-translator-lite'); ?></h5>
                            <p><?php esc_html_e('Jobs that need attention (will auto-retry).', 'lumo-ai-translator-lite'); ?></p>
                        </div>
                    </div>

                    <div class="lumo-tour-info">
                        <span class="dashicons dashicons-info"></span>
                        <p><?php esc_html_e('Click on any job to see detailed logs with step-by-step progress and timing information.', 'lumo-ai-translator-lite'); ?></p>
                    </div>

                    <h4><?php esc_html_e('Features', 'lumo-ai-translator-lite'); ?></h4>
                    <ul class="lumo-tour-steps-list">
                        <li>
                            <strong><?php esc_html_e('Live Progress', 'lumo-ai-translator-lite'); ?></strong>
                            <span><?php esc_html_e('Watch translation progress in real-time with percentage.', 'lumo-ai-translator-lite'); ?></span>
                        </li>
                        <li>
                            <strong><?php esc_html_e('Detailed Logs', 'lumo-ai-translator-lite'); ?></strong>
                            <span><?php esc_html_e('Every step is logged with timestamps and duration.', 'lumo-ai-translator-lite'); ?></span>
                        </li>
                        <li>
                            <strong><?php esc_html_e('Filter & Search', 'lumo-ai-translator-lite'); ?></strong>
                            <span><?php esc_html_e('Filter by status, search by title or ID.', 'lumo-ai-translator-lite'); ?></span>
                        </li>
                    </ul>
                </div>

                <!-- Step 6: Cron Setup -->
                <div class="lumo-tour-step" data-step="5">
                    <h3>
                        <span class="dashicons dashicons-clock"></span>
                        <?php esc_html_e('Cron Setup Tab', 'lumo-ai-translator-lite'); ?>
                    </h3>
                    
                    <p><?php esc_html_e('Set up external cron for 24/7 automatic translation processing.', 'lumo-ai-translator-lite'); ?></p>

                    <div class="lumo-tour-success">
                        <span class="dashicons dashicons-yes-alt"></span>
                        <p><?php esc_html_e('With external cron, translations continue even when your browser is closed!', 'lumo-ai-translator-lite'); ?></p>
                    </div>

                    <h4><?php esc_html_e('Why External Cron?', 'lumo-ai-translator-lite'); ?></h4>
                    <ul class="lumo-tour-steps-list">
                        <li>
                            <strong><?php esc_html_e('WordPress Cron Limitation', 'lumo-ai-translator-lite'); ?></strong>
                            <span><?php esc_html_e('WP-Cron only runs when someone visits your site.', 'lumo-ai-translator-lite'); ?></span>
                        </li>
                        <li>
                            <strong><?php esc_html_e('Server Cron Solution', 'lumo-ai-translator-lite'); ?></strong>
                            <span><?php esc_html_e('External cron runs independently, every 2 minutes.', 'lumo-ai-translator-lite'); ?></span>
                        </li>
                        <li>
                            <strong><?php esc_html_e('Easy Setup', 'lumo-ai-translator-lite'); ?></strong>
                            <span><?php esc_html_e('We provide commands for cPanel, DirectAdmin, and external services.', 'lumo-ai-translator-lite'); ?></span>
                        </li>
                    </ul>

                    <div class="lumo-tour-info">
                        <span class="dashicons dashicons-info"></span>
                        <p><?php esc_html_e('The Cron Setup tab has step-by-step instructions with copy-paste commands for your hosting panel.', 'lumo-ai-translator-lite'); ?></p>
                    </div>
                </div>

                <!-- Step 7: Statistics -->
                <div class="lumo-tour-step" data-step="6">
                    <h3>
                        <span class="dashicons dashicons-chart-area"></span>
                        <?php esc_html_e('Statistics Tab', 'lumo-ai-translator-lite'); ?>
                    </h3>
                    
                    <p><?php esc_html_e('View detailed analytics about your translations.', 'lumo-ai-translator-lite'); ?></p>

                    <div class="lumo-tour-features">
                        <div class="lumo-tour-feature">
                            <h5><span class="dashicons dashicons-chart-bar"></span> <?php esc_html_e('Total Translations', 'lumo-ai-translator-lite'); ?></h5>
                            <p><?php esc_html_e('See how many jobs you have processed.', 'lumo-ai-translator-lite'); ?></p>
                        </div>
                        <div class="lumo-tour-feature">
                            <h5><span class="dashicons dashicons-performance"></span> <?php esc_html_e('Success Rate', 'lumo-ai-translator-lite'); ?></h5>
                            <p><?php esc_html_e('Monitor translation success percentage.', 'lumo-ai-translator-lite'); ?></p>
                        </div>
                        <div class="lumo-tour-feature">
                            <h5><span class="dashicons dashicons-translation"></span> <?php esc_html_e('By Language', 'lumo-ai-translator-lite'); ?></h5>
                            <p><?php esc_html_e('Breakdown by target language.', 'lumo-ai-translator-lite'); ?></p>
                        </div>
                        <div class="lumo-tour-feature">
                            <h5><span class="dashicons dashicons-calendar-alt"></span> <?php esc_html_e('Over Time', 'lumo-ai-translator-lite'); ?></h5>
                            <p><?php esc_html_e('Track translation activity trends.', 'lumo-ai-translator-lite'); ?></p>
                        </div>
                    </div>

                    <div class="lumo-tour-success">
                        <span class="dashicons dashicons-yes-alt"></span>
                        <p><strong><?php esc_html_e('Congratulations!', 'lumo-ai-translator-lite'); ?></strong> <?php esc_html_e('You now know how to use Auto AI Translator For WPML. Start translating!', 'lumo-ai-translator-lite'); ?></p>
                    </div>

                    <div class="lumo-tour-info">
                        <span class="dashicons dashicons-info"></span>
                        <p><?php esc_html_e('Need help? Check our GitHub repository or contact support.', 'lumo-ai-translator-lite'); ?></p>
                    </div>
                </div>

            </div>
        </div>

        <!-- Footer -->
        <div class="lumo-tour-footer">
            <div class="lumo-tour-progress">
                <div class="lumo-tour-progress-dot active"></div>
                <div class="lumo-tour-progress-dot"></div>
                <div class="lumo-tour-progress-dot"></div>
                <div class="lumo-tour-progress-dot"></div>
                <div class="lumo-tour-progress-dot"></div>
                <div class="lumo-tour-progress-dot"></div>
                <div class="lumo-tour-progress-dot"></div>
                <div class="lumo-tour-progress-dot"></div>
            </div>
            <div class="lumo-tour-nav-buttons">
                <button type="button" class="lumo-tour-btn lumo-tour-btn-secondary lumo-tour-btn-prev" style="visibility: hidden;">
                    <span class="dashicons dashicons-arrow-left-alt2"></span>
                    <?php esc_html_e('Previous', 'lumo-ai-translator-lite'); ?>
                </button>
                <button type="button" class="lumo-tour-btn lumo-tour-btn-primary lumo-tour-btn-next">
                    <?php esc_html_e('Next', 'lumo-ai-translator-lite'); ?>
                    <span class="dashicons dashicons-arrow-right-alt2"></span>
                </button>
            </div>
        </div>
    </div>
</div>
