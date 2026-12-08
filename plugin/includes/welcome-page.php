<?php
/**
 * Welcome Page Template
 *
 * First-time installation welcome screen
 *
 * @package Lumo_AITR_Lite
 * @since 3.9.7
 */

defined('ABSPATH') || exit;
?>

<div class="lumo-welcome-wrap">
    <div class="lumo-welcome-container">
        <!-- Left Side: Features -->
        <div class="lumo-welcome-content">
            <div class="lumo-welcome-header">
                <span class="lumo-welcome-badge"><?php esc_html_e('Welcome to', 'lumo-ai-translator-lite'); ?></span>
                <h1 class="lumo-welcome-title">Auto AI Translator For WPML</h1>
                <p class="lumo-welcome-subtitle"><?php esc_html_e('Machine translation for WPML jobs with a background queue, smart resume, and detailed job logs.', 'lumo-ai-translator-lite'); ?></p>
            </div>

            <div class="lumo-welcome-features">
                <div class="lumo-feature-item">
                    <div class="lumo-feature-icon lumo-feature-icon-purple">
                        <span class="dashicons dashicons-translation"></span>
                    </div>
                    <div class="lumo-feature-text">
                        <h3><?php esc_html_e('Machine Translation', 'lumo-ai-translator-lite'); ?></h3>
                        <p><?php esc_html_e('Use your own OpenAI API key and pick the GPT model that fits your content and budget.', 'lumo-ai-translator-lite'); ?></p>
                    </div>
                </div>

                <div class="lumo-feature-item">
                    <div class="lumo-feature-icon lumo-feature-icon-green">
                        <span class="dashicons dashicons-update"></span>
                    </div>
                    <div class="lumo-feature-text">
                        <h3><?php esc_html_e('Smart Resume System', 'lumo-ai-translator-lite'); ?></h3>
                        <p><?php esc_html_e('Never lose progress - translations automatically resume from where they stopped.', 'lumo-ai-translator-lite'); ?></p>
                    </div>
                </div>

                <div class="lumo-feature-item">
                    <div class="lumo-feature-icon lumo-feature-icon-blue">
                        <span class="dashicons dashicons-clock"></span>
                    </div>
                    <div class="lumo-feature-text">
                        <h3><?php esc_html_e('Background Processing', 'lumo-ai-translator-lite'); ?></h3>
                        <p><?php esc_html_e('Translate thousands of posts automatically without keeping your browser open.', 'lumo-ai-translator-lite'); ?></p>
                    </div>
                </div>

                <div class="lumo-feature-item">
                    <div class="lumo-feature-icon lumo-feature-icon-orange">
                        <span class="dashicons dashicons-admin-site-alt3"></span>
                    </div>
                    <div class="lumo-feature-text">
                        <h3><?php esc_html_e('WPML Integration', 'lumo-ai-translator-lite'); ?></h3>
                        <p><?php esc_html_e('Seamlessly integrates with WPML as a custom translation service.', 'lumo-ai-translator-lite'); ?></p>
                    </div>
                </div>

                <div class="lumo-feature-item">
                    <div class="lumo-feature-icon lumo-feature-icon-pink">
                        <span class="dashicons dashicons-admin-tools"></span>
                    </div>
                    <div class="lumo-feature-text">
                        <h3><?php esc_html_e('One-Click Re-Translation', 'lumo-ai-translator-lite'); ?></h3>
                        <p><?php esc_html_e('Re-translate a single title or a full post straight from the posts list.', 'lumo-ai-translator-lite'); ?></p>
                    </div>
                </div>

                <div class="lumo-feature-item">
                    <div class="lumo-feature-icon lumo-feature-icon-cyan">
                        <span class="dashicons dashicons-chart-bar"></span>
                    </div>
                    <div class="lumo-feature-text">
                        <h3><?php esc_html_e('Live Statistics', 'lumo-ai-translator-lite'); ?></h3>
                        <p><?php esc_html_e('Track your translations with detailed statistics and real-time progress.', 'lumo-ai-translator-lite'); ?></p>
                    </div>
                </div>
            </div>

            <div class="lumo-welcome-actions">
                <a href="<?php echo esc_url(admin_url('admin.php?page=lumo-ai-translator-lite&tab=settings')); ?>" class="lumo-welcome-btn lumo-welcome-btn-primary">
                    <span class="dashicons dashicons-arrow-right-alt"></span>
                    <?php esc_html_e('Start Setup', 'lumo-ai-translator-lite'); ?>
                </a>
                <a href="<?php echo esc_url(admin_url('admin.php?page=lumo-ai-translator-lite')); ?>" class="lumo-welcome-btn lumo-welcome-btn-secondary">
                    <?php esc_html_e('Go to Dashboard', 'lumo-ai-translator-lite'); ?>
                </a>
            </div>
        </div>

        <!-- Right Side: Mascot -->
        <div class="lumo-welcome-image">
            <img src="<?php echo esc_url(LUMO_AITR_LITE_URL . 'assets/image/mascot.png'); ?>" alt="Auto AI Translator For WPML">
        </div>
    </div>

    <div class="lumo-welcome-footer">
        <p><?php esc_html_e('Made with', 'lumo-ai-translator-lite'); ?> <span class="lumo-heart-icon">*</span> <?php esc_html_e('by', 'lumo-ai-translator-lite'); ?> <a href="https://lumowp.com" target="_blank">LumoWP</a></p>
    </div>
</div>
