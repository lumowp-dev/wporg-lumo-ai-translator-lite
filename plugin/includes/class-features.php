<?php
/**
 * Feature registry for Lumo AI Translator Lite.
 *
 * Everything this edition ships is listed in defaults() and is always on.
 * Ids that are not listed resolve to false, so screens and AJAX actions that
 * are not part of this edition stay closed.
 *
 * @package LumoAITranslatorLite
 */

defined('ABSPATH') || exit;

class Lumo_AITR_Lite_Features {

    /** @var bool */
    private static $booted = false;

    /**
     * Wire guards and lifecycle actions.
     */
    public static function boot() {
        if (self::$booted) {
            return;
        }
        self::$booted = true;

        add_action('admin_init', array(__CLASS__, 'guard_ajax'), 0);

        /**
         * Fires once the feature layer is ready.
         */
        do_action('lumoaitr_init');
    }

    /**
     * Features shipped in this edition.
     *
     * @return array<string, array{enabled: bool, parent?: string}>
     */
    public static function defaults() {
        return array(
            'dashboard'                 => array('enabled' => true),
            'queue'                     => array('enabled' => true),
            'settings'                  => array('enabled' => true),
            'statistics'                => array('enabled' => true),
            'cron_setup'                => array('enabled' => true),
            'full_edition'              => array('enabled' => true),
            'woocommerce'               => array('enabled' => true),
            'custom_instructions'       => array('enabled' => true),
            'multiple_target_languages' => array('enabled' => true),
            'retranslate_title'         => array('enabled' => true),
            'retranslate_content'       => array('enabled' => true),
            'elementor_runtime'         => array('enabled' => true),
        );
    }

    /**
     * Filtered feature registry.
     *
     * @return array<string, array{enabled: bool, parent?: string}>
     */
    public static function all() {
        return apply_filters('lumoaitr/features', self::defaults());
    }

    /**
     * Whether a feature is part of this edition and switched on.
     *
     * @param string $feature Feature id.
     * @return bool
     */
    public static function enabled($feature) {
        $feature = sanitize_key((string) $feature);
        $all     = self::all();

        if (!isset($all[$feature])) {
            return false;
        }

        $row = $all[$feature];
        $on  = !empty($row['enabled']);

        /**
         * Filter a single feature flag.
         *
         * @param bool   $on      Default enabled state.
         * @param string $feature Feature id.
         */
        $on = (bool) apply_filters('lumoaitr/feature/' . $feature, $on, $feature);
        $on = (bool) apply_filters('lumoaitr/feature_enabled', $on, $feature);

        if ($on && !empty($row['parent']) && $row['parent'] !== $feature) {
            $on = $on && self::enabled($row['parent']);
        }

        return $on;
    }

    /**
     * Feature id => bool map for JS / admin.
     *
     * @return array<string, bool>
     */
    public static function enabled_map() {
        $out = array();
        foreach (array_keys(self::all()) as $id) {
            $out[$id] = self::enabled($id);
        }
        return $out;
    }

    /**
     * Numeric limit. 0 means unlimited.
     *
     * @param string $name Limit id: jobs_per_month, target_languages.
     * @return int
     */
    public static function limit($name) {
        $name    = sanitize_key((string) $name);
        $default = 0;

        /**
         * Filter a numeric cap. 0 = unlimited.
         *
         * @param int    $default Default cap.
         * @param string $name    Limit id.
         */
        return max(0, (int) apply_filters('lumoaitr/limit/' . $name, $default, $name));
    }

    /**
     * Capability used for plugin admin actions.
     *
     * @param string $context Context slug.
     * @return string
     */
    public static function capability($context = 'manage') {
        return (string) apply_filters('lumoaitr/capability', 'manage_options', $context);
    }

    /**
     * Providers this edition can talk to.
     *
     * @return string[]
     */
    public static function allowed_providers() {
        return array('openai');
    }

    /**
     * Whether this provider may be used.
     *
     * @param string $provider Provider id.
     * @return bool
     */
    public static function provider_allowed($provider) {
        return in_array((string) $provider, self::allowed_providers(), true);
    }

    /**
     * Whether a new queue job may be created.
     *
     * @param int         $job_id WPML job id.
     * @param object|null $job    Job row when available.
     * @return bool
     */
    public static function can_queue_job($job_id, $job = null) {
        $allowed = true;
        $max     = self::limit('jobs_per_month');

        if ($max > 0) {
            $allowed = self::count_jobs_this_month() < $max;
        }

        return (bool) apply_filters('lumoaitr/job/can_queue', $allowed, (int) $job_id, $job);
    }

    /**
     * Admin tab slug => feature id.
     *
     * @return array<string, string>
     */
    public static function tab_features() {
        $tabs = array(
            'dashboard'   => 'dashboard',
            'queue'       => 'queue',
            'settings'    => 'settings',
            'statistics'  => 'statistics',
            'cron-setup'   => 'cron_setup',
            'full-edition' => 'full_edition',
        );

        return apply_filters('lumoaitr/admin/tab_features', $tabs);
    }

    /**
     * Keep the requested tab, or fall back to the first enabled one.
     *
     * @param string $tab Requested tab.
     * @return string
     */
    public static function resolve_tab($tab) {
        $tab  = sanitize_key((string) $tab);
        $map  = self::tab_features();
        $feat = isset($map[$tab]) ? $map[$tab] : 'dashboard';

        if (self::enabled($feat)) {
            return $tab;
        }

        foreach ($map as $candidate => $feature) {
            if (self::enabled($feature)) {
                return $candidate;
            }
        }

        return 'dashboard';
    }

    /**
     * Block AJAX for features this edition does not ship.
     */
    public static function guard_ajax() {
        if (!function_exists('wp_doing_ajax') || !wp_doing_ajax()) {
            return;
        }

        $action = isset($_REQUEST['action']) ? sanitize_key(wp_unslash($_REQUEST['action'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if ($action === '') {
            return;
        }

        $features = self::ajax_action_features($action);
        if (empty($features)) {
            return;
        }

        foreach ((array) $features as $feature) {
            if (self::enabled($feature)) {
                return;
            }
        }

        wp_send_json_error(
            array(
                'code'    => 'feature_unavailable',
                'message' => __('This action is not available.', 'lumo-ai-translator-lite'),
            )
        );
    }

    /**
     * Map admin-ajax actions to one or more feature ids (OR logic).
     *
     * @param string $action AJAX action.
     * @return string[]
     */
    public static function ajax_action_features($action) {
        $map = array(
            'lumo_retranslate_title'       => array('retranslate_title'),
            'lumo_get_available_languages' => array('retranslate_content'),
            'lumo_create_retranslate_job'  => array('retranslate_content'),
        );

        $map = apply_filters('lumoaitr/ajax/action_features', $map);

        return isset($map[$action]) ? (array) $map[$action] : array();
    }

    /**
     * Jobs created in the current calendar month. Used only when a cap is set.
     *
     * @return int
     */
    private static function count_jobs_this_month() {
        global $wpdb;

        $table = $wpdb->prefix . 'lumo_ai_translator_queue';
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) !== $table) {
            return 0;
        }

        $count = $wpdb->get_var(
            "SELECT COUNT(*) FROM {$table} WHERE created_at >= DATE_FORMAT(NOW(), '%Y-%m-01')"
        );

        return (int) $count;
    }
}

/**
 * Convenience wrapper for templates.
 *
 * @param string $feature Feature id.
 * @return bool
 */
function lumoaitr_lite_feature_enabled($feature) {
    return Lumo_AITR_Lite_Features::enabled($feature);
}
