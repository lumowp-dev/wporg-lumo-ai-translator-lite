<?php
/**
 * Full edition tab — what this plugin already does, and what the paid edition adds.
 *
 * @package Lumo_AITR_Lite
 */

if (!defined('ABSPATH')) {
    exit;
}

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This template is included from a class method, so its variables are function scoped.

$lumo_full_url      = LUMO_AITR_LITE_UPGRADE_URL;
$lumo_full_mascot   = LUMO_AITR_LITE_URL . 'assets/image/mascot.png?ver=' . rawurlencode(LUMO_AITR_LITE_VERSION);
$lumo_full_dash_url = admin_url('admin.php?page=lumo-ai-translator-lite&tab=dashboard');

$lumo_full_compare_icons = array(
    'dashicons-translation',
    'dashicons-update',
    'dashicons-controls-repeat',
    'dashicons-cloud',
    'dashicons-editor-quote',
    'dashicons-search',
);

$lumo_full_compare = array(
    array(
        'icon'      => 'dashicons-translation',
        'kind'      => 'same',
        'task'      => __('WPML translation jobs', 'lumo-ai-translator-lite'),
        'lite_tag'  => __('Included', 'lumo-ai-translator-lite'),
        'full_tag'  => __('Same tables', 'lumo-ai-translator-lite'),
        'lite'      => __('Every job WPML sends, with no job cap', 'lumo-ai-translator-lite'),
        'full'      => __('The same queue — settings and history stay in place', 'lumo-ai-translator-lite'),
    ),
    array(
        'icon'      => 'dashicons-update',
        'kind'      => 'same',
        'task'      => __('Background processing', 'lumo-ai-translator-lite'),
        'lite_tag'  => __('Included', 'lumo-ai-translator-lite'),
        'full_tag'  => __('Same engine', 'lumo-ai-translator-lite'),
        'lite'      => __('Chunking, retry, resume and per-job logs', 'lumo-ai-translator-lite'),
        'full'      => __('The same engine, used by the bulk tools as well', 'lumo-ai-translator-lite'),
    ),
    array(
        'icon'      => 'dashicons-controls-repeat',
        'kind'      => 'more',
        'task'      => __('Re-translate a catalogue', 'lumo-ai-translator-lite'),
        'lite_tag'  => __('One item', 'lumo-ai-translator-lite'),
        'full_tag'  => __('Goes further', 'lumo-ai-translator-lite'),
        'lite'      => __('One title or one post from the posts list', 'lumo-ai-translator-lite'),
        'full'      => __('Hundreds of posts, terms, fields, menus and templates in one pass', 'lumo-ai-translator-lite'),
    ),
    array(
        'icon'      => 'dashicons-cloud',
        'kind'      => 'more',
        'task'      => __('Translation provider', 'lumo-ai-translator-lite'),
        'lite_tag'  => __('OpenAI only', 'lumo-ai-translator-lite'),
        'full_tag'  => __('Goes further', 'lumo-ai-translator-lite'),
        'lite'      => __('Your own OpenAI key', 'lumo-ai-translator-lite'),
        'full'      => __('OpenAI plus Claude, Gemini, Grok, DeepSeek and Mistral', 'lumo-ai-translator-lite'),
    ),
    array(
        'icon'      => 'dashicons-editor-quote',
        'kind'      => 'more',
        'task'      => __('Custom instructions', 'lumo-ai-translator-lite'),
        'lite_tag'  => __('One box', 'lumo-ai-translator-lite'),
        'full_tag'  => __('Goes further', 'lumo-ai-translator-lite'),
        'lite'      => __('One global glossary and tone for every field', 'lumo-ai-translator-lite'),
        'full'      => __('Separate rules for titles, body, taxonomies and page builders', 'lumo-ai-translator-lite'),
    ),
    array(
        'icon'      => 'dashicons-search',
        'kind'      => 'new',
        'task'      => __('SEO metadata', 'lumo-ai-translator-lite'),
        'lite_tag'  => __('Not included', 'lumo-ai-translator-lite'),
        'full_tag'  => __('Adds this', 'lumo-ai-translator-lite'),
        'lite'      => __('Only the content WPML puts in the job', 'lumo-ai-translator-lite'),
        'full'      => __('Yoast SEO and Rank Math titles, descriptions and keywords with the post', 'lumo-ai-translator-lite'),
    ),
);

$lumo_full_bulk = array(
    __('Selected posts — send a batch back through the queue', 'lumo-ai-translator-lite'),
    __('Post titles across a post type', 'lumo-ai-translator-lite'),
    __('Categories, tags and custom taxonomies', 'lumo-ai-translator-lite'),
    __('Custom fields that WPML already tracks', 'lumo-ai-translator-lite'),
    __('WPML strings and navigation menus', 'lumo-ai-translator-lite'),
    __('Elementor templates', 'lumo-ai-translator-lite'),
    __('A custom query when the built-in filters are not enough', 'lumo-ai-translator-lite'),
);

$lumo_full_providers = array(
    array('name' => 'OpenAI', 'note' => __('Already in this edition', 'lumo-ai-translator-lite'), 'in_lite' => true),
    array('name' => 'Anthropic Claude', 'note' => __('Long documents, careful wording', 'lumo-ai-translator-lite'), 'in_lite' => false),
    array('name' => 'Google Gemini', 'note' => __('High volume at a lower cost', 'lumo-ai-translator-lite'), 'in_lite' => false),
    array('name' => 'xAI Grok', 'note' => __('A second frontier option next to OpenAI', 'lumo-ai-translator-lite'), 'in_lite' => false),
    array('name' => 'DeepSeek', 'note' => __('Budget runs on large catalogues', 'lumo-ai-translator-lite'), 'in_lite' => false),
    array('name' => 'Mistral', 'note' => __('European hosting preference', 'lumo-ai-translator-lite'), 'in_lite' => false),
);
?>

<div class="lumo-page-header">
    <div>
        <h2 class="lumo-page-title">
            <?php esc_html_e('Full edition', 'lumo-ai-translator-lite'); ?>
        </h2>
        <p class="lumo-page-description"><?php esc_html_e('This plugin already translates every WPML job. The full edition is for the work you cannot do one post at a time.', 'lumo-ai-translator-lite'); ?></p>
    </div>
</div>

<div class="lumo-tab-content lumo-full">

    <section class="lumo-full-hero" aria-labelledby="lumo-full-hero-title">
        <div class="lumo-full-hero__copy">
            <h3 id="lumo-full-hero-title" class="lumo-full-hero__title"><?php esc_html_e('For work you cannot click through one post at a time.', 'lumo-ai-translator-lite'); ?></h3>
            <p class="lumo-full-hero__lead"><?php esc_html_e('Nothing in this screen is locked. Lite stays a complete translator. The full edition adds bulk tools, extra providers, SEO metadata and per-type instructions — then reuses the same tables, so you do not start over.', 'lumo-ai-translator-lite'); ?></p>
            <div class="lumo-full-hero__actions">
                <a class="lumo-full-btn lumo-full-btn--primary" href="<?php echo esc_url($lumo_full_url); ?>" target="_blank" rel="noopener noreferrer">
                    <?php esc_html_e('Get the full edition', 'lumo-ai-translator-lite'); ?>
                    <span class="dashicons dashicons-external" aria-hidden="true"></span>
                </a>
                <a class="lumo-full-btn lumo-full-btn--ghost" href="<?php echo esc_url($lumo_full_dash_url); ?>">
                    <?php esc_html_e('Stay on this edition', 'lumo-ai-translator-lite'); ?>
                </a>
            </div>
        </div>
        <div class="lumo-full-hero__figure" aria-hidden="true">
            <img src="<?php echo esc_url($lumo_full_mascot); ?>" alt="" decoding="async" />
        </div>
    </section>

    <section class="lumo-full-compare" aria-labelledby="lumo-full-compare-title">
        <header class="lumo-full-compare__head">
            <h3 id="lumo-full-compare-title" class="lumo-full-section-title"><?php esc_html_e('Already yours vs the full edition', 'lumo-ai-translator-lite'); ?></h3>
            <p class="lumo-full-compare__lead"><?php esc_html_e('Grey is running on this site today. Pink is the extra work you cannot click through one post at a time.', 'lumo-ai-translator-lite'); ?></p>
        </header>
        <div class="lumo-full-match-wrap">
            <table class="lumo-full-match">
                <thead>
                    <tr>
                        <th scope="col" class="lumo-full-match__col-task">
                            <span class="screen-reader-text"><?php esc_html_e('Capability', 'lumo-ai-translator-lite'); ?></span>
                        </th>
                        <th scope="col" class="lumo-full-match__col-lite">
                            <span class="lumo-full-match__col-label">
                                <span class="dashicons dashicons-yes-alt" aria-hidden="true"></span>
                                <?php esc_html_e('This edition', 'lumo-ai-translator-lite'); ?>
                            </span>
                        </th>
                        <th scope="col" class="lumo-full-match__col-full">
                            <span class="lumo-full-match__col-label">
                                <span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span>
                                <?php esc_html_e('Full edition', 'lumo-ai-translator-lite'); ?>
                            </span>
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($lumo_full_compare as $lumo_full_row) : ?>
                        <?php
                        $lumo_kind = isset($lumo_full_row['kind']) ? (string) $lumo_full_row['kind'] : 'same';
                        if (!in_array($lumo_kind, array('same', 'more', 'new'), true)) {
                            $lumo_kind = 'same';
                        }
                        $lumo_icon = isset($lumo_full_row['icon']) ? (string) $lumo_full_row['icon'] : 'dashicons-yes-alt';
                        if (!in_array($lumo_icon, $lumo_full_compare_icons, true)) {
                            $lumo_icon = 'dashicons-yes-alt';
                        }
                        $lumo_lite_mark  = ('new' === $lumo_kind) ? 'missing' : (('more' === $lumo_kind) ? 'limit' : 'keep');
                        $lumo_full_mark  = ('same' === $lumo_kind) ? 'keep' : 'add';
                        $lumo_lite_glyph = ('new' === $lumo_kind) ? 'dashicons-minus' : 'dashicons-yes-alt';
                        $lumo_full_glyph = ('same' === $lumo_kind) ? 'dashicons-yes-alt' : 'dashicons-plus-alt2';
                        ?>
                    <tr class="lumo-full-match__row lumo-full-match__row--<?php echo esc_attr($lumo_kind); ?>">
                        <th scope="row" class="lumo-full-match__task">
                            <span class="lumo-full-match__task-inner">
                                <span class="lumo-full-match__icon" aria-hidden="true">
                                    <span class="dashicons <?php echo esc_attr($lumo_icon); ?>"></span>
                                </span>
                                <span class="lumo-full-match__task-name"><?php echo esc_html($lumo_full_row['task']); ?></span>
                            </span>
                        </th>
                        <td class="lumo-full-match__cell lumo-full-match__cell--lite" data-label="<?php esc_attr_e('This edition', 'lumo-ai-translator-lite'); ?>">
                            <span class="lumo-full-match__tag lumo-full-match__tag--<?php echo esc_attr($lumo_lite_mark); ?>">
                                <span class="dashicons <?php echo esc_attr($lumo_lite_glyph); ?>" aria-hidden="true"></span>
                                <?php echo esc_html($lumo_full_row['lite_tag']); ?>
                            </span>
                            <span class="lumo-full-match__note"><?php echo esc_html($lumo_full_row['lite']); ?></span>
                        </td>
                        <td class="lumo-full-match__cell lumo-full-match__cell--full" data-label="<?php esc_attr_e('Full edition', 'lumo-ai-translator-lite'); ?>">
                            <span class="lumo-full-match__tag lumo-full-match__tag--<?php echo esc_attr($lumo_full_mark); ?>">
                                <span class="dashicons <?php echo esc_attr($lumo_full_glyph); ?>" aria-hidden="true"></span>
                                <?php echo esc_html($lumo_full_row['full_tag']); ?>
                            </span>
                            <span class="lumo-full-match__note"><?php echo esc_html($lumo_full_row['full']); ?></span>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <section class="lumo-full-work" aria-labelledby="lumo-full-bulk-title">
        <header class="lumo-full-work__head">
            <h3 id="lumo-full-bulk-title" class="lumo-full-work__title"><?php esc_html_e('Bulk translation tools', 'lumo-ai-translator-lite'); ?></h3>
            <p class="lumo-full-work__lead"><?php esc_html_e('This is the main reason people move up. Lite re-translates one title or one post. The full edition opens a Bulk Tools screen and queues the rest the same way WPML jobs already run — you do not sit in the browser waiting.', 'lumo-ai-translator-lite'); ?></p>
        </header>
        <ul class="lumo-full-work__list">
            <?php foreach ($lumo_full_bulk as $lumo_full_item) : ?>
            <li><?php echo esc_html($lumo_full_item); ?></li>
            <?php endforeach; ?>
        </ul>
    </section>

    <section class="lumo-full-work lumo-full-work--split" aria-labelledby="lumo-full-providers-title">
        <header class="lumo-full-work__head">
            <h3 id="lumo-full-providers-title" class="lumo-full-work__title"><?php esc_html_e('Six providers, one settings screen', 'lumo-ai-translator-lite'); ?></h3>
            <p class="lumo-full-work__lead"><?php esc_html_e('This edition talks to OpenAI only. The full edition lets you pick the provider that fits the job: quality, cost, or both. You still paste your own key — nothing is resold through a middleman.', 'lumo-ai-translator-lite'); ?></p>
        </header>
        <ul class="lumo-full-providers">
            <?php foreach ($lumo_full_providers as $lumo_full_provider) : ?>
            <li class="<?php echo !empty($lumo_full_provider['in_lite']) ? 'is-in-lite' : ''; ?>">
                <span class="lumo-full-providers__name"><?php echo esc_html($lumo_full_provider['name']); ?></span>
                <span class="lumo-full-providers__note"><?php echo esc_html($lumo_full_provider['note']); ?></span>
            </li>
            <?php endforeach; ?>
        </ul>
    </section>

    <div class="lumo-full-pair">
        <section class="lumo-full-work" aria-labelledby="lumo-full-seo-title">
            <h3 id="lumo-full-seo-title" class="lumo-full-work__title"><?php esc_html_e('SEO metadata with the post', 'lumo-ai-translator-lite'); ?></h3>
            <p class="lumo-full-work__lead"><?php esc_html_e('Lite translates what WPML puts in the job. Search titles, meta descriptions and focus keywords stay in the original language unless you copy them by hand. The full edition sends Yoast SEO and Rank Math fields through the same queue, so the translated page is not a blank result in search.', 'lumo-ai-translator-lite'); ?></p>
        </section>
        <section class="lumo-full-work" aria-labelledby="lumo-full-tone-title">
            <h3 id="lumo-full-tone-title" class="lumo-full-work__title"><?php esc_html_e('Instructions per content type', 'lumo-ai-translator-lite'); ?></h3>
            <p class="lumo-full-work__lead"><?php esc_html_e('Lite has one global instruction box. That is enough for a glossary. It is not enough when titles must stay short, product terms must stay exact, and Elementor widgets must not pick up the blog voice. The full edition splits those rules: titles, body, taxonomies, page builder.', 'lumo-ai-translator-lite'); ?></p>
        </section>
    </div>

    <section class="lumo-full-foot" aria-labelledby="lumo-full-foot-title">
        <div>
            <h3 id="lumo-full-foot-title" class="lumo-full-foot__title"><?php esc_html_e('Switching editions does not wipe the site', 'lumo-ai-translator-lite'); ?></h3>
            <p class="lumo-full-foot__text"><?php esc_html_e('Both editions use the same database tables, the same settings keys and the same WPML translator. Activate only one at a time. When you install the full edition, the queue, API key and instructions you already saved are still there.', 'lumo-ai-translator-lite'); ?></p>
        </div>
        <a class="lumo-full-btn lumo-full-btn--primary" href="<?php echo esc_url($lumo_full_url); ?>" target="_blank" rel="noopener noreferrer">
            <?php esc_html_e('Get the full edition', 'lumo-ai-translator-lite'); ?>
            <span class="dashicons dashicons-external" aria-hidden="true"></span>
        </a>
    </section>

</div>
