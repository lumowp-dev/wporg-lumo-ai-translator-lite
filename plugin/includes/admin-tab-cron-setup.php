<?php
/**
 * Cron Setup Guide Tab
 * Step-by-step instructions for setting up server cron
 * 
 * @package Lumo_AITR_Lite
 * @version 1.2.0
 */

if (!defined('ABSPATH')) {
    exit;
}

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This template is included from a class method, so its variables are function scoped.

// Get cron secret key
$cron_secret = get_option('lumo_cron_secret_key');
if (empty($cron_secret)) {
    $cron_secret = wp_generate_password(32, false);
    update_option('lumo_cron_secret_key', $cron_secret, false);
}

// Generate URLs
$cron_url = rest_url('lumo-ai-translator-lite/v1/process') . '?key=' . $cron_secret;
?>

<div class="lumo-page-header">
    <div>
        <h2 class="lumo-page-title">
            <span class="dashicons dashicons-clock"></span>
            <?php esc_html_e('Cron Setup Guide', 'lumo-ai-translator-lite'); ?>
        </h2>
        <p class="lumo-page-description"><?php esc_html_e('Follow these steps to enable automatic background translation processing', 'lumo-ai-translator-lite'); ?></p>
    </div>
</div>

<div class="lumo-tab-content">

    <!-- Why External Cron -->
    <div class="lumo-card lumo-fade-in">
        <div class="lumo-card-header">
            <h3 class="lumo-card-title">
                <span class="dashicons dashicons-info"></span>
                <?php esc_html_e('Why Do I Need This?', 'lumo-ai-translator-lite'); ?>
            </h3>
        </div>
        <div class="lumo-card-body">
            <div class="lumo-cron-comparison">
                <div class="lumo-alert lumo-alert-danger">
                    <h4><span class="dashicons dashicons-no-alt"></span> <?php esc_html_e('Without External Cron', 'lumo-ai-translator-lite'); ?></h4>
                    <ul>
                        <li><?php esc_html_e('Translations stop when you close your browser', 'lumo-ai-translator-lite'); ?></li>
                        <li><?php esc_html_e('Depends on site visitors to trigger processing', 'lumo-ai-translator-lite'); ?></li>
                    </ul>
                </div>
                <div class="lumo-alert lumo-alert-success">
                    <h4><span class="dashicons dashicons-yes-alt"></span> <?php esc_html_e('With External Cron', 'lumo-ai-translator-lite'); ?></h4>
                    <ul>
                        <li><?php esc_html_e('Translations continue 24/7 automatically', 'lumo-ai-translator-lite'); ?></li>
                        <li><?php esc_html_e('Reliable and consistent processing', 'lumo-ai-translator-lite'); ?></li>
                    </ul>
                </div>
            </div>
        </div>
    </div>

    <!-- Your Cron URL -->
    <div class="lumo-card lumo-fade-in lumo-mt-24">
        <div class="lumo-card-header">
            <h3 class="lumo-card-title">
                <span class="dashicons dashicons-admin-links"></span>
                <?php esc_html_e('Your Cron URL', 'lumo-ai-translator-lite'); ?>
            </h3>
        </div>
        <div class="lumo-card-body">
            <div class="lumo-form-group">
                <label class="lumo-form-label"><?php esc_html_e('Cron URL (Keep this secret!)', 'lumo-ai-translator-lite'); ?></label>
                <div class="lumo-input-group">
                    <input type="text" class="lumo-form-input lumo-font-mono" value="<?php echo esc_attr($cron_url); ?>" readonly id="cron-url-main">
                    <button type="button" class="lumo-btn lumo-btn-primary lumo-copy-to-clipboard" data-copy-target="cron-url-main">
                        <span class="dashicons dashicons-clipboard"></span>
                        <?php esc_html_e('Copy', 'lumo-ai-translator-lite'); ?>
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- Hosting Panel Instructions (Tabbed) -->
    <div class="lumo-card lumo-fade-in lumo-mt-24">
        <div class="lumo-card-header">
            <h3 class="lumo-card-title">
                <span class="dashicons dashicons-admin-settings"></span>
                <?php esc_html_e('Setup Instructions', 'lumo-ai-translator-lite'); ?>
            </h3>
        </div>
        <div class="lumo-card-body lumo-card-body-no-padding">
            <!-- Inner Tabs -->
            <div class="lumo-inner-tabs">
                <button type="button" class="lumo-inner-tab active" data-tab="cpanel">
                    <span class="dashicons dashicons-desktop"></span> cPanel
                </button>
                <button type="button" class="lumo-inner-tab" data-tab="directadmin">
                    <span class="dashicons dashicons-admin-generic"></span> DirectAdmin
                </button>
                <button type="button" class="lumo-inner-tab" data-tab="external">
                    <span class="dashicons dashicons-cloud"></span> External Service
                </button>
            </div>

            <!-- cPanel Content -->
            <div class="lumo-inner-tab-content active" id="tab-cpanel">
                <ol class="lumo-steps-list">
                    <li>
                        <strong><?php esc_html_e('Login to cPanel', 'lumo-ai-translator-lite'); ?></strong>
                        <p><code>yourdomain.com/cpanel</code> <?php esc_html_e('or', 'lumo-ai-translator-lite'); ?> <code>yourdomain.com:2083</code></p>
                    </li>
                    <li>
                        <strong><?php esc_html_e('Find "Cron Jobs"', 'lumo-ai-translator-lite'); ?></strong>
                        <p><?php esc_html_e('Search for "Cron Jobs" or find it under "Advanced" section.', 'lumo-ai-translator-lite'); ?></p>
                    </li>
                    <li>
                        <strong><?php esc_html_e('Set Timing (Every 2 minutes)', 'lumo-ai-translator-lite'); ?></strong>
                        <div class="lumo-cron-timing">
                            <div><label>Min</label><input type="text" value="*/2" readonly></div>
                            <div><label>Hour</label><input type="text" value="*" readonly></div>
                            <div><label>Day</label><input type="text" value="*" readonly></div>
                            <div><label>Mon</label><input type="text" value="*" readonly></div>
                            <div><label>Week</label><input type="text" value="*" readonly></div>
                        </div>
                    </li>
                    <li>
                        <strong><?php esc_html_e('Paste Command', 'lumo-ai-translator-lite'); ?></strong>
                        <div class="lumo-input-group">
                            <input type="text" class="lumo-form-input lumo-font-mono" value="/usr/bin/wget -q -O /dev/null &quot;<?php echo esc_attr($cron_url); ?>&quot; >/dev/null 2>&1" readonly id="cpanel-command">
                            <button type="button" class="lumo-btn lumo-btn-secondary lumo-copy-to-clipboard" data-copy-target="cpanel-command">
                                <span class="dashicons dashicons-clipboard"></span>
                            </button>
                        </div>
                    </li>
                    <li>
                        <strong class="lumo-text-success"><span class="dashicons dashicons-yes-alt"></span> <?php esc_html_e('Click "Add New Cron Job" and done!', 'lumo-ai-translator-lite'); ?></strong>
                    </li>
                </ol>
            </div>

            <!-- DirectAdmin Content -->
            <div class="lumo-inner-tab-content" id="tab-directadmin">
                <ol class="lumo-steps-list">
                    <li>
                        <strong><?php esc_html_e('Login to DirectAdmin', 'lumo-ai-translator-lite'); ?></strong>
                        <p><code>yourdomain.com:2222</code></p>
                    </li>
                    <li>
                        <strong><?php esc_html_e('Navigate to Cron Jobs', 'lumo-ai-translator-lite'); ?></strong>
                        <p><?php esc_html_e('Advanced Features > Cron Jobs', 'lumo-ai-translator-lite'); ?></p>
                    </li>
                    <li>
                        <strong><?php esc_html_e('Set Timing (Every 2 minutes)', 'lumo-ai-translator-lite'); ?></strong>
                        <div class="lumo-cron-timing">
                            <div><label>Min</label><input type="text" value="*/2" readonly></div>
                            <div><label>Hour</label><input type="text" value="*" readonly></div>
                            <div><label>Day</label><input type="text" value="*" readonly></div>
                            <div><label>Mon</label><input type="text" value="*" readonly></div>
                            <div><label>Week</label><input type="text" value="*" readonly></div>
                        </div>
                    </li>
                    <li>
                        <strong><?php esc_html_e('Paste Command', 'lumo-ai-translator-lite'); ?></strong>
                        <div class="lumo-input-group">
                            <input type="text" class="lumo-form-input lumo-font-mono" value="/usr/bin/wget -q -O /dev/null &quot;<?php echo esc_attr($cron_url); ?>&quot; >/dev/null 2>&1" readonly id="directadmin-command">
                            <button type="button" class="lumo-btn lumo-btn-secondary lumo-copy-to-clipboard" data-copy-target="directadmin-command">
                                <span class="dashicons dashicons-clipboard"></span>
                            </button>
                        </div>
                    </li>
                    <li>
                        <strong class="lumo-text-success"><span class="dashicons dashicons-yes-alt"></span> <?php esc_html_e('Save and done!', 'lumo-ai-translator-lite'); ?></strong>
                    </li>
                </ol>
            </div>

            <!-- External Service Content -->
            <div class="lumo-inner-tab-content" id="tab-external">
                <div class="lumo-external-services">
                    <p><?php esc_html_e('If your hosting doesn\'t support cron jobs, use these free services:', 'lumo-ai-translator-lite'); ?></p>
                    <ul>
                        <li><strong>cron-job.org</strong> - <?php esc_html_e('Free, reliable', 'lumo-ai-translator-lite'); ?></li>
                        <li><strong>easycron.com</strong> - <?php esc_html_e('Free tier available', 'lumo-ai-translator-lite'); ?></li>
                        <li><strong>UptimeRobot</strong> - <?php esc_html_e('Monitoring + cron', 'lumo-ai-translator-lite'); ?></li>
                    </ul>
                    <p><?php esc_html_e('Simply paste your Cron URL and set interval to 2 minutes.', 'lumo-ai-translator-lite'); ?></p>
                </div>
            </div>
        </div>
    </div>

    <!-- Test & FAQ Row -->
    <div class="lumo-two-cols lumo-mt-24">
        <!-- Test Cron -->
        <div class="lumo-card lumo-fade-in">
            <div class="lumo-card-header">
                <h3 class="lumo-card-title">
                    <span class="dashicons dashicons-yes-alt"></span>
                    <?php esc_html_e('Test Cron', 'lumo-ai-translator-lite'); ?>
                </h3>
            </div>
            <div class="lumo-card-body">
                <p><?php esc_html_e('Verify that everything is working:', 'lumo-ai-translator-lite'); ?></p>
                <button type="button" id="test-cron-btn" class="lumo-btn lumo-btn-primary">
                    <span class="dashicons dashicons-update"></span>
                    <?php esc_html_e('Test Now', 'lumo-ai-translator-lite'); ?>
                </button>
                <div id="cron-test-result" class="lumo-mt-16"></div>
            </div>
        </div>

        <!-- FAQ -->
        <div class="lumo-card lumo-fade-in">
            <div class="lumo-card-header">
                <h3 class="lumo-card-title">
                    <span class="dashicons dashicons-editor-help"></span>
                    <?php esc_html_e('FAQ', 'lumo-ai-translator-lite'); ?>
                </h3>
            </div>
            <div class="lumo-card-body">
                <div class="lumo-faq-compact">
                    <div>
                        <strong><?php esc_html_e('Different interval?', 'lumo-ai-translator-lite'); ?></strong>
                        <p><?php esc_html_e('Change */2 to */5 for 5 minutes.', 'lumo-ai-translator-lite'); ?></p>
                    </div>
                    <div>
                        <strong><?php esc_html_e('How to verify?', 'lumo-ai-translator-lite'); ?></strong>
                        <p><?php esc_html_e('Add jobs, close browser, wait 5 min, check queue.', 'lumo-ai-translator-lite'); ?></p>
                    </div>
                </div>
            </div>
        </div>
    </div>

</div>


