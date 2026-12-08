<?php
/**
 * Dashboard Tab for Lumo AI Translator
 * At-a-glance overview: engine status, KPIs, activity chart, recent jobs and health checks.
 *
 * @package Lumo_AITR_Lite
 * @version 3.20.0
 */

if (!defined('ABSPATH')) {
    exit;
}

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This template is included from a class method, so its variables are function scoped.

global $wpdb;

$lumo_queue_table    = $wpdb->prefix . 'lumo_ai_translator_queue';
$lumo_chunks_table   = $wpdb->prefix . 'lumo_ai_translator_chunks';
$lumo_logs_table     = $wpdb->prefix . 'lumo_ai_translator_job_logs';
$lumo_settings_table = $wpdb->prefix . 'lumo_ai_translator_settings';

if (!function_exists('lumo_get_setting_value')) {
    function lumo_get_setting_value($key, $default = '') {
        global $wpdb;
        $table = $wpdb->prefix . 'lumo_ai_translator_settings';
        $value = $wpdb->get_var($wpdb->prepare("SELECT setting_value FROM $table WHERE setting_key = %s", $key));
        return $value !== null ? $value : $default;
    }
}

if (!function_exists('lumo_dash_time_ago')) {
    function lumo_dash_time_ago($datetime) {
        if (!$datetime) {
            return '';
        }
        $ts = strtotime($datetime);
        if (!$ts) {
            return '';
        }
        $diff = time() - $ts;
        if ($diff < 5) {
            return __('just now', 'lumo-ai-translator-lite');
        }
        if ($diff < 60) {
            /* translators: %d is a number of seconds. */
            return sprintf(__('%ds ago', 'lumo-ai-translator-lite'), $diff);
        }
        if ($diff < 3600) {
            $m = (int) ($diff / 60);
            /* translators: %d is a number of minutes. */
            return sprintf(_n('%d min ago', '%d min ago', $m, 'lumo-ai-translator-lite'), $m);
        }
        if ($diff < 86400) {
            $h = (int) ($diff / 3600);
            /* translators: %d is a number of hours. */
            return sprintf(_n('%d hour ago', '%d hours ago', $h, 'lumo-ai-translator-lite'), $h);
        }
        if ($diff < 604800) {
            $d = (int) ($diff / 86400);
            /* translators: %d is a number of days. */
            return sprintf(_n('%d day ago', '%d days ago', $d, 'lumo-ai-translator-lite'), $d);
        }
        return date_i18n(get_option('date_format'), $ts);
    }
}

/* --------------------------------------------------
 * Settings snapshot
 * -------------------------------------------------- */
$lumo_api_key      = lumo_get_setting_value('ai_api_key', '');
$lumo_has_api_key  = !empty($lumo_api_key);
$lumo_provider     = lumo_get_setting_value('ai_provider', 'openai');
if (in_array((string) $lumo_provider, array('lumo', 'nexu'), true)) {
    $lumo_provider = 'openai';
}
$lumo_model        = lumo_get_setting_value('ai_model', 'gpt-5.6-luna');
$lumo_bg_enabled   = 'yes' === lumo_get_setting_value('enable_background_processing', 'yes');

/* --------------------------------------------------
 * Queue stats (all-time + windows)
 * -------------------------------------------------- */
$lumo_status_counts = $wpdb->get_results(
    "SELECT status, COUNT(*) AS c FROM $lumo_queue_table GROUP BY status",
    OBJECT_K
);
$lumo_total = 0;
$lumo_pending = $lumo_processing = $lumo_completed = $lumo_failed = 0;
foreach ((array) $lumo_status_counts as $st => $row) {
    $c = (int) $row->c;
    $lumo_total += $c;
    switch ($st) {
        case 'pending':    $lumo_pending    = $c; break;
        case 'processing': $lumo_processing = $c; break;
        case 'completed':  $lumo_completed  = $c; break;
        case 'failed':     $lumo_failed     = $c; break;
    }
}
$lumo_in_flight   = $lumo_pending + $lumo_processing;
$lumo_success_pct = $lumo_total > 0 ? round(($lumo_completed / $lumo_total) * 100, 1) : 0;

$lumo_today = (int) $wpdb->get_var(
    "SELECT COUNT(*) FROM $lumo_queue_table WHERE DATE(created_at) = CURDATE()"
);
$lumo_last7 = (int) $wpdb->get_var(
    "SELECT COUNT(*) FROM $lumo_queue_table WHERE created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)"
);
$lumo_prev7 = (int) $wpdb->get_var(
    "SELECT COUNT(*) FROM $lumo_queue_table
     WHERE created_at < DATE_SUB(NOW(), INTERVAL 7 DAY)
       AND created_at >= DATE_SUB(NOW(), INTERVAL 14 DAY)"
);
if ($lumo_prev7 > 0) {
    $lumo_delta_pct = (int) round((($lumo_last7 - $lumo_prev7) / $lumo_prev7) * 100);
} elseif ($lumo_last7 > 0) {
    $lumo_delta_pct = 100;
} else {
    $lumo_delta_pct = 0;
}

/* --------------------------------------------------
 * Daily breakdown — last 7 days
 * -------------------------------------------------- */
$lumo_daily_rows = $wpdb->get_results(
    "SELECT DATE(created_at) AS d, COUNT(*) AS c
     FROM $lumo_queue_table
     WHERE created_at >= DATE_SUB(CURDATE(), INTERVAL 6 DAY)
     GROUP BY DATE(created_at)",
    OBJECT_K
);
$lumo_days = array();
$lumo_max_day = 0;
for ($i = 6; $i >= 0; $i--) {
    $d = gmdate('Y-m-d', strtotime("-$i days"));
    $c = isset($lumo_daily_rows[$d]) ? (int) $lumo_daily_rows[$d]->c : 0;
    $lumo_days[] = array(
        'date'  => $d,
        'count' => $c,
        'label' => gmdate('D', strtotime($d)),
    );
    if ($c > $lumo_max_day) {
        $lumo_max_day = $c;
    }
}

/* --------------------------------------------------
 * Top language pairs (all-time)
 * -------------------------------------------------- */
$lumo_pairs = $wpdb->get_results(
    "SELECT source_language AS src, target_language AS tgt, COUNT(*) AS c
     FROM $lumo_queue_table
     WHERE source_language <> '' AND target_language <> ''
     GROUP BY source_language, target_language
     ORDER BY c DESC
     LIMIT 5"
);
$lumo_pairs_max = 0;
foreach ((array) $lumo_pairs as $p) {
    if ((int) $p->c > $lumo_pairs_max) {
        $lumo_pairs_max = (int) $p->c;
    }
}

/* --------------------------------------------------
 * Recent jobs feed
 * -------------------------------------------------- */
$lumo_recent_jobs = $wpdb->get_results(
    "SELECT id, job_id, source_language, target_language, status, progress_percent,
            attempts, max_attempts, created_at, updated_at, error_message
     FROM $lumo_queue_table
     ORDER BY id DESC
     LIMIT 6"
);

/* --------------------------------------------------
 * Health checks
 * -------------------------------------------------- */
$lumo_db_present = array(
    'queue'    => (bool) $wpdb->get_var("SHOW TABLES LIKE '$lumo_queue_table'"),
    'chunks'   => (bool) $wpdb->get_var("SHOW TABLES LIKE '$lumo_chunks_table'"),
    'logs'     => (bool) $wpdb->get_var("SHOW TABLES LIKE '$lumo_logs_table'"),
    'settings' => (bool) $wpdb->get_var("SHOW TABLES LIKE '$lumo_settings_table'"),
);
$lumo_db_ok = !in_array(false, $lumo_db_present, true);

$lumo_cron_disabled = defined('DISABLE_WP_CRON') && DISABLE_WP_CRON;
$lumo_cron_next     = wp_next_scheduled('lumo_process_translation_queue');
$lumo_wpml_active   = defined('ICL_LANGUAGE_CODE') || function_exists('icl_object_id') || function_exists('wpml_load_settings_filter');

/* --------------------------------------------------
 * Hero state
 * -------------------------------------------------- */
if (!$lumo_has_api_key) {
    $lumo_hero_state = 'setup';
    $lumo_hero_title = __('Setup needed', 'lumo-ai-translator-lite');
    $lumo_hero_sub   = __('Add your API key in Settings to start translating.', 'lumo-ai-translator-lite');
} elseif ($lumo_in_flight > 0) {
    $lumo_hero_state = 'busy';
    /* translators: %d: number of jobs currently being processed */
    $lumo_hero_title = sprintf(_n('Processing %d job', 'Processing %d jobs', $lumo_in_flight, 'lumo-ai-translator-lite'), $lumo_in_flight);
    $lumo_hero_sub   = __('Translations are flowing — sit back and let the engine do the work.', 'lumo-ai-translator-lite');
} elseif ($lumo_failed > 0) {
    $lumo_hero_state = 'warn';
    /* translators: %d: number of failed jobs */
    $lumo_hero_title = sprintf(_n('%d failed job needs a look', '%d failed jobs need a look', $lumo_failed, 'lumo-ai-translator-lite'), $lumo_failed);
    $lumo_hero_sub   = __('Open the queue to retry or inspect what went wrong.', 'lumo-ai-translator-lite');
} else {
    $lumo_hero_state = 'ready';
    $lumo_hero_title = __('All systems ready', 'lumo-ai-translator-lite');
    $lumo_hero_sub   = __('Your translation engine is configured and waiting for the next job.', 'lumo-ai-translator-lite');
}

$lumo_setup_hero_dismissed = ('1' === (string) get_user_meta(get_current_user_id(), 'lumoaitr_dismiss_setup_hero', true));
$lumo_show_hero = !('setup' === $lumo_hero_state && $lumo_setup_hero_dismissed);

/* Provider display label */
$lumo_provider_labels = array(
    'openai' => 'OpenAI',
);
$lumo_provider_label = isset($lumo_provider_labels[$lumo_provider]) ? $lumo_provider_labels[$lumo_provider] : ucfirst((string) $lumo_provider);

/* URLs */
$lumo_settings_url   = admin_url('admin.php?page=lumo-ai-translator-lite&tab=settings');
$lumo_queue_url      = admin_url('admin.php?page=lumo-ai-translator-lite&tab=queue');
$lumo_stats_url      = admin_url('admin.php?page=lumo-ai-translator-lite&tab=statistics');
$lumo_cron_url       = admin_url('admin.php?page=lumo-ai-translator-lite&tab=cron-setup');
$lumo_full_url       = admin_url('admin.php?page=lumo-ai-translator-lite&tab=full-edition');
$lumo_mascot_url     = LUMO_AITR_LITE_URL . 'assets/image/mascot.png';

/* Status pill colors per row */
$lumo_status_styles = array(
    'pending'    => array('bg' => '#FEF3C7', 'fg' => '#92400E', 'label' => __('Pending', 'lumo-ai-translator-lite')),
    'processing' => array('bg' => '#DBEAFE', 'fg' => '#1E40AF', 'label' => __('Processing', 'lumo-ai-translator-lite')),
    'completed'  => array('bg' => '#D1FAE5', 'fg' => '#065F46', 'label' => __('Completed', 'lumo-ai-translator-lite')),
    'failed'     => array('bg' => '#FEE2E2', 'fg' => '#991B1B', 'label' => __('Failed', 'lumo-ai-translator-lite')),
);
?>


<div class="lumo-page-header">
    <div>
        <h2 class="lumo-page-title">
            <span class="dashicons dashicons-dashboard"></span>
            <?php esc_html_e('Dashboard', 'lumo-ai-translator-lite'); ?>
        </h2>
        <p class="lumo-page-description"><?php esc_html_e('At-a-glance overview of your translation engine, queue and activity.', 'lumo-ai-translator-lite'); ?></p>
    </div>
</div>

<div class="lumo-tab-content lumo-dashboard">

    <!-- 1. Hero -->
    <?php if ($lumo_show_hero) : ?>
    <div class="lumo-dash-hero<?php echo 'setup' === $lumo_hero_state ? ' is-dismissible' : ''; ?>">
        <?php if ('setup' === $lumo_hero_state) : ?>
            <button type="button" class="lumo-dash-hero__close" aria-label="<?php esc_attr_e('Dismiss this notice', 'lumo-ai-translator-lite'); ?>">
                <span class="dashicons dashicons-no-alt" aria-hidden="true"></span>
            </button>
        <?php endif; ?>
        <div class="lumo-dash-hero__row">
            <div class="lumo-dash-hero__main">
                <span class="lumo-dash-hero__pill is-<?php echo esc_attr($lumo_hero_state); ?>">
                    <span class="dot" aria-hidden="true"></span>
                    <?php echo esc_html($lumo_hero_title); ?>
                </span>
                <h3 class="lumo-dash-hero__title">
                    <?php
                    if (!$lumo_has_api_key) {
                        esc_html_e('Welcome to Auto AI Translator For WPML', 'lumo-ai-translator-lite');
                    } else {
                        esc_html_e('Your translation cockpit', 'lumo-ai-translator-lite');
                    }
                    ?>
                </h3>
                <p class="lumo-dash-hero__sub"><?php echo esc_html($lumo_hero_sub); ?></p>

                <div class="lumo-dash-hero__meta">
                    <span class="lumo-dash-hero__chip" title="<?php esc_attr_e('AI provider', 'lumo-ai-translator-lite'); ?>">
                        <span class="dashicons dashicons-admin-network"></span>
                        <?php echo esc_html($lumo_provider_label); ?>
                    </span>
                    <span class="lumo-dash-hero__chip" title="<?php esc_attr_e('Selected model', 'lumo-ai-translator-lite'); ?>">
                        <span class="dashicons dashicons-superhero-alt"></span>
                        <code><?php echo esc_html($lumo_model); ?></code>
                    </span>
                    <?php if ($lumo_has_api_key) : ?>
                        <span class="lumo-dash-hero__chip">
                            <span class="dashicons dashicons-yes-alt"></span>
                            <?php esc_html_e('API key saved', 'lumo-ai-translator-lite'); ?>
                        </span>
                    <?php else : ?>
                        <span class="lumo-dash-hero__chip is-bad">
                            <span class="dashicons dashicons-warning"></span>
                            <?php esc_html_e('API key missing', 'lumo-ai-translator-lite'); ?>
                        </span>
                    <?php endif; ?>
                    <?php if ($lumo_wpml_active) : ?>
                        <span class="lumo-dash-hero__chip">
                            <span class="dashicons dashicons-translation"></span>
                            <?php esc_html_e('WPML detected', 'lumo-ai-translator-lite'); ?>
                        </span>
                    <?php else : ?>
                        <span class="lumo-dash-hero__chip is-bad">
                            <span class="dashicons dashicons-warning"></span>
                            <?php esc_html_e('WPML not active', 'lumo-ai-translator-lite'); ?>
                        </span>
                    <?php endif; ?>
                </div>

                <div class="lumo-dash-hero__actions">
                    <?php if (!$lumo_has_api_key) : ?>
                        <a class="lumo-dash-hero__btn lumo-dash-hero__btn--primary" href="<?php echo esc_url($lumo_settings_url); ?>">
                            <span class="dashicons dashicons-admin-generic"></span>
                            <?php esc_html_e('Configure provider & API key', 'lumo-ai-translator-lite'); ?>
                        </a>
                    <?php else : ?>
                        <a class="lumo-dash-hero__btn lumo-dash-hero__btn--primary" href="<?php echo esc_url($lumo_queue_url); ?>">
                            <span class="dashicons dashicons-list-view"></span>
                            <?php esc_html_e('Open translation queue', 'lumo-ai-translator-lite'); ?>
                        </a>
                    <?php endif; ?>
                    <a class="lumo-dash-hero__btn lumo-dash-hero__btn--ghost" href="<?php echo esc_url($lumo_settings_url); ?>">
                        <span class="dashicons dashicons-admin-tools"></span>
                        <?php esc_html_e('Settings', 'lumo-ai-translator-lite'); ?>
                    </a>
                </div>
            </div>

            <div class="lumo-dash-hero__mascot" aria-hidden="true">
                <img src="<?php echo esc_url($lumo_mascot_url); ?>" alt="" />
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- 2. KPI cards -->
    <div class="lumo-dash-kpis">
        <div class="lumo-dash-kpi">
            <div class="lumo-dash-kpi__icon"><span class="dashicons dashicons-translation"></span></div>
            <p class="lumo-dash-kpi__label"><?php esc_html_e('Total Translations', 'lumo-ai-translator-lite'); ?></p>
            <div class="lumo-dash-kpi__value"><?php echo esc_html(number_format_i18n($lumo_total)); ?></div>
            <div class="lumo-dash-kpi__sub">
                <?php
                /* translators: %s: number of jobs created today */
                printf(esc_html__('%s today', 'lumo-ai-translator-lite'), '<strong>' . esc_html(number_format_i18n($lumo_today)) . '</strong>');
                ?>
            </div>
        </div>

        <div class="lumo-dash-kpi lumo-dash-kpi--ok">
            <div class="lumo-dash-kpi__icon"><span class="dashicons dashicons-yes-alt"></span></div>
            <p class="lumo-dash-kpi__label"><?php esc_html_e('Completed', 'lumo-ai-translator-lite'); ?></p>
            <div class="lumo-dash-kpi__value"><?php echo esc_html(number_format_i18n($lumo_completed)); ?></div>
            <div class="lumo-dash-kpi__sub">
                <span class="lumo-dash-kpi__delta <?php echo $lumo_success_pct >= 90 ? 'up' : ($lumo_success_pct >= 60 ? 'flat' : 'down'); ?>">
                    <?php echo esc_html($lumo_success_pct); ?>%
                </span>
                <?php esc_html_e('success rate', 'lumo-ai-translator-lite'); ?>
            </div>
        </div>

        <div class="lumo-dash-kpi lumo-dash-kpi--busy">
            <?php if ($lumo_in_flight > 0) : ?>
                <span class="lumo-dash-kpi__live" aria-hidden="true"></span>
            <?php endif; ?>
            <div class="lumo-dash-kpi__icon"><span class="dashicons dashicons-update"></span></div>
            <p class="lumo-dash-kpi__label"><?php esc_html_e('In Flight', 'lumo-ai-translator-lite'); ?></p>
            <div class="lumo-dash-kpi__value"><?php echo esc_html(number_format_i18n($lumo_in_flight)); ?></div>
            <div class="lumo-dash-kpi__sub">
                <?php
                printf(
                    /* translators: 1: pending count, 2: processing count */
                    esc_html__('%1$s pending · %2$s running', 'lumo-ai-translator-lite'),
                    '<strong>' . esc_html(number_format_i18n($lumo_pending)) . '</strong>',
                    '<strong>' . esc_html(number_format_i18n($lumo_processing)) . '</strong>'
                );
                ?>
            </div>
        </div>

        <div class="lumo-dash-kpi lumo-dash-kpi--trend">
            <div class="lumo-dash-kpi__icon"><span class="dashicons dashicons-chart-line"></span></div>
            <p class="lumo-dash-kpi__label"><?php esc_html_e('Last 7 days', 'lumo-ai-translator-lite'); ?></p>
            <div class="lumo-dash-kpi__value"><?php echo esc_html(number_format_i18n($lumo_last7)); ?></div>
            <div class="lumo-dash-kpi__sub">
                <?php
                $delta_class = 'flat';
                $delta_icon = 'dashicons-minus';
                if ($lumo_delta_pct > 0) {
                    $delta_class = 'up';
                    $delta_icon = 'dashicons-arrow-up-alt';
                } elseif ($lumo_delta_pct < 0) {
                    $delta_class = 'down';
                    $delta_icon = 'dashicons-arrow-down-alt';
                }
                ?>
                <span class="lumo-dash-kpi__delta <?php echo esc_attr($delta_class); ?>">
                    <span class="dashicons <?php echo esc_attr($delta_icon); ?>" style="width:12px;height:12px;font-size:12px;line-height:1;"></span>
                    <?php echo esc_html(abs($lumo_delta_pct)); ?>%
                </span>
                <?php esc_html_e('vs prior 7d', 'lumo-ai-translator-lite'); ?>
            </div>
        </div>
    </div>

    <!-- 3. Activity row -->
    <div class="lumo-dash-grid">
        <!-- Daily chart -->
        <div class="lumo-dash-card">
            <div class="lumo-dash-card__head">
                <div>
                    <h3 class="lumo-dash-card__title">
                        <span class="dashicons dashicons-chart-bar"></span>
                        <?php esc_html_e('Translation activity — last 7 days', 'lumo-ai-translator-lite'); ?>
                    </h3>
                    <p class="lumo-dash-card__sub"><?php esc_html_e('Jobs created per day, brand-new and resumed.', 'lumo-ai-translator-lite'); ?></p>
                </div>
            </div>
            <?php if ($lumo_max_day === 0) : ?>
                <div class="lumo-dash-empty"><?php esc_html_e('No translation jobs in the last 7 days yet — they will appear here as soon as you start one.', 'lumo-ai-translator-lite'); ?></div>
            <?php else : ?>
                <div class="lumo-dash-chart" role="img" aria-label="<?php esc_attr_e('Jobs per day for the last 7 days', 'lumo-ai-translator-lite'); ?>">
                    <?php foreach ($lumo_days as $idx => $day) :
                        $is_today  = ($idx === count($lumo_days) - 1);
                        $pct       = $lumo_max_day > 0 ? max(4, ($day['count'] / $lumo_max_day) * 100) : 4;
                        $bar_class = ($day['count'] === 0) ? 'lumo-dash-chart__bar lumo-dash-chart__bar--zero' : 'lumo-dash-chart__bar';
                    ?>
                        <div class="lumo-dash-chart__col<?php echo $is_today ? ' lumo-dash-chart__today' : ''; ?>">
                            <span class="lumo-dash-chart__val"><?php echo esc_html(number_format_i18n($day['count'])); ?></span>
                            <div class="<?php echo esc_attr($bar_class); ?>" style="height: <?php echo esc_attr($pct); ?>%;"
                                 title="<?php echo esc_attr(date_i18n(get_option('date_format'), strtotime($day['date'])) . ' — ' . $day['count']); ?>"></div>
                            <span class="lumo-dash-chart__label"><?php echo esc_html($is_today ? __('Today', 'lumo-ai-translator-lite') : $day['label']); ?></span>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>

        <!-- Top language pairs -->
        <div class="lumo-dash-card">
            <div class="lumo-dash-card__head">
                <div>
                    <h3 class="lumo-dash-card__title">
                        <span class="dashicons dashicons-admin-site"></span>
                        <?php esc_html_e('Top language pairs', 'lumo-ai-translator-lite'); ?>
                    </h3>
                    <p class="lumo-dash-card__sub"><?php esc_html_e('Most translated source → target combinations.', 'lumo-ai-translator-lite'); ?></p>
                </div>
            </div>
            <?php if (empty($lumo_pairs)) : ?>
                <div class="lumo-dash-empty"><?php esc_html_e('No language pairs yet — they will show up here after your first translations.', 'lumo-ai-translator-lite'); ?></div>
            <?php else : ?>
                <div class="lumo-dash-pairs">
                    <?php foreach ($lumo_pairs as $pair) :
                        $pct = $lumo_pairs_max > 0 ? max(4, ((int) $pair->c / $lumo_pairs_max) * 100) : 4;
                    ?>
                        <div class="lumo-dash-pair">
                            <span class="lumo-dash-pair__label">
                                <code><?php echo esc_html(strtoupper($pair->src)); ?></code>
                                <span class="lumo-dash-pair__arrow">→</span>
                                <code><?php echo esc_html(strtoupper($pair->tgt)); ?></code>
                            </span>
                            <div class="lumo-dash-pair__bar"><div class="lumo-dash-pair__fill" style="width: <?php echo esc_attr($pct); ?>%;"></div></div>
                            <span class="lumo-dash-pair__count"><?php echo esc_html(number_format_i18n((int) $pair->c)); ?></span>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- 4. Recent jobs feed -->
    <div class="lumo-dash-card" style="margin-bottom: 22px;">
        <div class="lumo-dash-card__head">
            <div>
                <h3 class="lumo-dash-card__title">
                    <span class="dashicons dashicons-clock"></span>
                    <?php esc_html_e('Recent translation jobs', 'lumo-ai-translator-lite'); ?>
                </h3>
                <p class="lumo-dash-card__sub"><?php esc_html_e('The latest entries in your queue — status, progress and timing.', 'lumo-ai-translator-lite'); ?></p>
            </div>
            <a class="lumo-dash-hero__btn lumo-dash-hero__btn--ghost" href="<?php echo esc_url($lumo_queue_url); ?>" style="padding:6px 12px;font-size:12px;">
                <?php esc_html_e('Open queue', 'lumo-ai-translator-lite'); ?>
                <span class="dashicons dashicons-arrow-right-alt"></span>
            </a>
        </div>

        <?php if (empty($lumo_recent_jobs)) : ?>
            <div class="lumo-dash-empty"><?php esc_html_e('No translation jobs yet. Once WPML hands jobs to the engine they will show up here.', 'lumo-ai-translator-lite'); ?></div>
        <?php else : ?>
            <div class="lumo-dash-feed">
                <?php foreach ($lumo_recent_jobs as $row) :
                    $st = isset($row->status) ? $row->status : 'pending';
                    $style = isset($lumo_status_styles[$st]) ? $lumo_status_styles[$st] : array('bg' => '#f3f4f6', 'fg' => '#374151', 'label' => ucfirst($st));
                    $icon = 'dashicons-clock';
                    if ($st === 'processing') {
                        $icon = 'dashicons-update';
                    } elseif ($st === 'completed') {
                        $icon = 'dashicons-yes-alt';
                    } elseif ($st === 'failed') {
                        $icon = 'dashicons-warning';
                    } elseif ($st === 'pending') {
                        $icon = 'dashicons-hourglass';
                    }
                    $progress = max(0, min(100, (int) $row->progress_percent));
                ?>
                    <div class="lumo-dash-feed-row">
                        <div class="lumo-dash-feed-row__icon"><span class="dashicons <?php echo esc_attr($icon); ?>"></span></div>
                        <div class="lumo-dash-feed-row__body">
                            <div class="lumo-dash-feed-row__title">
                                <?php
                                /* translators: %s: WPML job id */
                                printf(esc_html__('Job #%s', 'lumo-ai-translator-lite'), esc_html((string) $row->job_id));
                                ?>
                                <code><?php echo esc_html(strtoupper($row->source_language)); ?> → <?php echo esc_html(strtoupper($row->target_language)); ?></code>
                            </div>
                            <div class="lumo-dash-feed-row__meta">
                                <span><?php echo esc_html(lumo_dash_time_ago($row->updated_at ? $row->updated_at : $row->created_at)); ?></span>
                                <?php if ((int) $row->attempts > 0 && $st !== 'completed') : ?>
                                    <span>·</span>
                                    <span>
                                        <?php
                                        /* translators: 1: current attempt, 2: max attempts */
                                        printf(esc_html__('Attempt %1$d / %2$d', 'lumo-ai-translator-lite'), (int) $row->attempts, (int) $row->max_attempts);
                                        ?>
                                    </span>
                                <?php endif; ?>
                            </div>
                        </div>
                        <?php if ($st === 'processing') : ?>
                            <div class="lumo-dash-feed-row__progress" title="<?php echo esc_attr($progress . '%'); ?>">
                                <span style="width: <?php echo esc_attr($progress); ?>%;"></span>
                            </div>
                        <?php else : ?>
                            <div></div>
                        <?php endif; ?>
                        <span class="lumo-dash-status" style="background: <?php echo esc_attr($style['bg']); ?>; color: <?php echo esc_attr($style['fg']); ?>;">
                            <?php echo esc_html($style['label']); ?>
                        </span>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>

    <!-- 5. Health + Quick actions -->
    <div class="lumo-dash-grid lumo-dash-grid--bottom">
        <div class="lumo-dash-card">
            <div class="lumo-dash-card__head">
                <div>
                    <h3 class="lumo-dash-card__title">
                        <span class="dashicons dashicons-heart"></span>
                        <?php esc_html_e('Health check', 'lumo-ai-translator-lite'); ?>
                    </h3>
                    <p class="lumo-dash-card__sub"><?php esc_html_e('Everything the engine needs to run smoothly.', 'lumo-ai-translator-lite'); ?></p>
                </div>
            </div>
            <div class="lumo-dash-health">

                <?php
                $rows = array();

                $rows[] = array(
                    'ok'   => $lumo_has_api_key,
                    'name' => __('API key configured', 'lumo-ai-translator-lite'),
                    'hint' => $lumo_has_api_key
                        ? __('A key is saved for the current provider.', 'lumo-ai-translator-lite')
                        : __('Add your provider API key to start translating.', 'lumo-ai-translator-lite'),
                );

                $rows[] = array(
                    'ok'   => $lumo_db_ok,
                    'name' => __('Database tables', 'lumo-ai-translator-lite'),
                    'hint' => $lumo_db_ok
                        ? __('All required tables are present.', 'lumo-ai-translator-lite')
                        : __('One or more tables are missing — visit Settings → Database Status.', 'lumo-ai-translator-lite'),
                );

                $rows[] = array(
                    'ok'   => $lumo_bg_enabled,
                    'name' => __('Background processing', 'lumo-ai-translator-lite'),
                    'hint' => $lumo_bg_enabled
                        ? __('Queue is processed automatically by WordPress cron.', 'lumo-ai-translator-lite')
                        : __('Manual processing only — enable in Settings → Advanced Options.', 'lumo-ai-translator-lite'),
                    'warn' => !$lumo_bg_enabled,
                );

                if ($lumo_cron_disabled) {
                    $cron_hint = __('WordPress cron is disabled (DISABLE_WP_CRON). Set up an external cron from Cron Setup.', 'lumo-ai-translator-lite');
                    $cron_ok = false;
                    $cron_warn = true;
                } elseif ($lumo_cron_next) {
                    $delta = $lumo_cron_next - time();
                    if ($delta < 0) {
                        /* translators: %s: human-readable time ago */
                        $cron_hint = sprintf(__('Overdue by %s — should run on next page load.', 'lumo-ai-translator-lite'), human_time_diff($lumo_cron_next, time()));
                    } else {
                        /* translators: %s: human-readable time until */
                        $cron_hint = sprintf(__('Next run in %s.', 'lumo-ai-translator-lite'), human_time_diff(time(), $lumo_cron_next));
                    }
                    $cron_ok = true;
                    $cron_warn = false;
                } else {
                    $cron_hint = __('No cron event scheduled — open Cron Setup to fix.', 'lumo-ai-translator-lite');
                    $cron_ok = false;
                    $cron_warn = false;
                }

                $rows[] = array(
                    'ok'   => $cron_ok,
                    'warn' => $cron_warn,
                    'name' => __('WordPress cron', 'lumo-ai-translator-lite'),
                    'hint' => $cron_hint,
                );

                $rows[] = array(
                    'ok'   => $lumo_wpml_active,
                    'name' => __('WPML detected', 'lumo-ai-translator-lite'),
                    'hint' => $lumo_wpml_active
                        ? __('WPML is active — the addon can attach to its translation jobs.', 'lumo-ai-translator-lite')
                        : __('WPML is not active. Install and activate WPML so the addon can pick up jobs.', 'lumo-ai-translator-lite'),
                );

                foreach ($rows as $r) :
                    $state_class = 'is-ok';
                    $icon_class  = 'dashicons-yes';
                    if (empty($r['ok']) && !empty($r['warn'])) {
                        $state_class = 'is-warn';
                        $icon_class  = 'dashicons-warning';
                    } elseif (empty($r['ok'])) {
                        $state_class = 'is-bad';
                        $icon_class  = 'dashicons-no';
                    }
                ?>
                    <div class="lumo-dash-health__row <?php echo esc_attr($state_class); ?>">
                        <div class="lumo-dash-health__icon"><span class="dashicons <?php echo esc_attr($icon_class); ?>"></span></div>
                        <div class="lumo-dash-health__name"><?php echo esc_html($r['name']); ?></div>
                        <div class="lumo-dash-health__hint"><?php echo esc_html($r['hint']); ?></div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>

        <div class="lumo-dash-card">
            <div class="lumo-dash-card__head">
                <div>
                    <h3 class="lumo-dash-card__title">
                        <span class="dashicons dashicons-controls-play"></span>
                        <?php esc_html_e('Quick actions', 'lumo-ai-translator-lite'); ?>
                    </h3>
                    <p class="lumo-dash-card__sub"><?php esc_html_e('Jump straight to where the work happens.', 'lumo-ai-translator-lite'); ?></p>
                </div>
            </div>
            <div class="lumo-dash-quick">
                <?php if (lumoaitr_lite_feature_enabled('queue')) : ?>
                <a class="lumo-dash-quick__btn" href="<?php echo esc_url($lumo_queue_url); ?>">
                    <span class="lumo-dash-quick__icon"><span class="dashicons dashicons-list-view"></span></span>
                    <span class="lumo-dash-quick__body">
                        <span class="lumo-dash-quick__name"><?php esc_html_e('Translation queue', 'lumo-ai-translator-lite'); ?></span>
                        <span class="lumo-dash-quick__hint"><?php esc_html_e('Watch, retry and resume jobs', 'lumo-ai-translator-lite'); ?></span>
                    </span>
                </a>
                <?php endif; ?>
                <?php if (lumoaitr_lite_feature_enabled('settings')) : ?>
                <a class="lumo-dash-quick__btn" href="<?php echo esc_url($lumo_settings_url); ?>">
                    <span class="lumo-dash-quick__icon"><span class="dashicons dashicons-admin-generic"></span></span>
                    <span class="lumo-dash-quick__body">
                        <span class="lumo-dash-quick__name"><?php esc_html_e('Settings', 'lumo-ai-translator-lite'); ?></span>
                        <span class="lumo-dash-quick__hint"><?php esc_html_e('Provider, model & instructions', 'lumo-ai-translator-lite'); ?></span>
                    </span>
                </a>
                <?php endif; ?>
                <?php if (lumoaitr_lite_feature_enabled('cron_setup')) : ?>
                <a class="lumo-dash-quick__btn" href="<?php echo esc_url($lumo_cron_url); ?>">
                    <span class="lumo-dash-quick__icon"><span class="dashicons dashicons-clock"></span></span>
                    <span class="lumo-dash-quick__body">
                        <span class="lumo-dash-quick__name"><?php esc_html_e('Cron setup', 'lumo-ai-translator-lite'); ?></span>
                        <span class="lumo-dash-quick__hint"><?php esc_html_e('External cron for 24/7 processing', 'lumo-ai-translator-lite'); ?></span>
                    </span>
                </a>
                <?php endif; ?>
                <?php if (lumoaitr_lite_feature_enabled('statistics')) : ?>
                <a class="lumo-dash-quick__btn" href="<?php echo esc_url($lumo_stats_url); ?>">
                    <span class="lumo-dash-quick__icon"><span class="dashicons dashicons-chart-area"></span></span>
                    <span class="lumo-dash-quick__body">
                        <span class="lumo-dash-quick__name"><?php esc_html_e('Statistics', 'lumo-ai-translator-lite'); ?></span>
                        <span class="lumo-dash-quick__hint"><?php esc_html_e('Deep dive into metrics', 'lumo-ai-translator-lite'); ?></span>
                    </span>
                </a>
                <?php endif; ?>
                <?php if (lumoaitr_lite_feature_enabled('full_edition')) : ?>
                <a class="lumo-dash-quick__btn" href="<?php echo esc_url($lumo_full_url); ?>">
                    <span class="lumo-dash-quick__icon"><span class="dashicons dashicons-superhero"></span></span>
                    <span class="lumo-dash-quick__body">
                        <span class="lumo-dash-quick__name"><?php esc_html_e('Full edition', 'lumo-ai-translator-lite'); ?></span>
                        <span class="lumo-dash-quick__hint"><?php esc_html_e('Bulk tools, extra providers, SEO', 'lumo-ai-translator-lite'); ?></span>
                    </span>
                </a>
                <?php endif; ?>
                <a class="lumo-dash-quick__btn" href="#" id="lumo-dash-open-tour">
                    <span class="lumo-dash-quick__icon"><span class="dashicons dashicons-book-alt"></span></span>
                    <span class="lumo-dash-quick__body">
                        <span class="lumo-dash-quick__name"><?php esc_html_e('Documentation', 'lumo-ai-translator-lite'); ?></span>
                        <span class="lumo-dash-quick__hint"><?php esc_html_e('Open the in-app guided tour', 'lumo-ai-translator-lite'); ?></span>
                    </span>
                </a>
            </div>
        </div>
    </div>

    <?php require_once LUMO_AITR_LITE_PATH . 'includes/upgrade-card.php'; ?>

</div>

