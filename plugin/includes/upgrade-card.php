<?php
/**
 * Short pointer to the Full edition tab. Not a second sales page.
 *
 * @package LumoAITranslatorLite
 */

defined('ABSPATH') || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This template is included from a class method, so its variables are function scoped.

$lumo_full_tab_url = admin_url('admin.php?page=lumo-ai-translator-lite&tab=full-edition');
?>
<aside class="lumo-full-teaser" aria-label="<?php esc_attr_e('Full edition', 'lumo-ai-translator-lite'); ?>">
    <div class="lumo-full-teaser__copy">
        <p class="lumo-full-teaser__title"><?php esc_html_e('Need bulk tools, extra providers or SEO metadata?', 'lumo-ai-translator-lite'); ?></p>
        <p class="lumo-full-teaser__text"><?php esc_html_e('This edition already translates every WPML job. Open Full edition to see what the paid plugin adds — with a side-by-side comparison.', 'lumo-ai-translator-lite'); ?></p>
    </div>
    <a class="lumo-full-teaser__btn" href="<?php echo esc_url($lumo_full_tab_url); ?>">
        <?php esc_html_e('See the full edition', 'lumo-ai-translator-lite'); ?>
    </a>
</aside>
