<?php
use CortAIStudio\SeoOptimizer\Generator;

defined('ABSPATH') || exit;

$fields = [
    'title' => [__('SEO title', 'cort-ai-studio'), __('Current SEO Title', 'cort-ai-studio'), __('Suggested SEO Title', 'cort-ai-studio')],
    'description' => [__('meta description', 'cort-ai-studio'), __('Current Meta Description', 'cort-ai-studio'), __('Suggested Meta Description', 'cort-ai-studio')],
];
?>
<div class="wrap cort-ai cort-seo" id="cort-seo">
    <header class="cort-ai-page-heading">
        <div>
            <h1><?php esc_html_e('AI SEO Optimizer', 'cort-ai-studio'); ?></h1>
            <p><?php esc_html_e('Review search metadata and image alternatives for an existing WordPress page or post.', 'cort-ai-studio'); ?></p>
        </div>
        <?php if (current_user_can('manage_options')) : ?>
            <a href="<?php echo esc_url(admin_url('admin.php?page=cort-ai-studio-settings')); ?>"><?php esc_html_e('Cort AI Studio Settings', 'cort-ai-studio'); ?></a>
        <?php endif; ?>
    </header>
    <?php if (!$configured) : ?>
        <p class="cort-ai-notice"><?php esc_html_e('Set up an OpenAI API key in Settings to generate suggestions. You can analyze and edit metadata manually.', 'cort-ai-studio'); ?></p>
    <?php endif; ?>
    <noscript><p class="cort-ai-notice"><?php esc_html_e('Enable JavaScript to use AI SEO Optimizer.', 'cort-ai-studio'); ?></p></noscript>
    <section class="cort-ai-card cort-seo-stack" aria-labelledby="cort-seo-picker">
        <h2 id="cort-seo-picker"><?php esc_html_e('Select Page or Post', 'cort-ai-studio'); ?></h2>
        <form id="cort-seo-search-form" class="cort-ai-actions" role="search" aria-label="<?php esc_attr_e('Search pages and posts', 'cort-ai-studio'); ?>">
            <label class="screen-reader-text" for="cort-seo-search"><?php esc_html_e('Search pages and posts', 'cort-ai-studio'); ?></label>
            <input type="search" id="cort-seo-search" maxlength="100" placeholder="<?php esc_attr_e('Search pages and posts', 'cort-ai-studio'); ?>">
            <button class="button" type="submit"><?php esc_html_e('Search', 'cort-ai-studio'); ?></button>
            <button class="button" type="button" id="cort-seo-previous" hidden><?php esc_html_e('Previous results', 'cort-ai-studio'); ?></button>
            <button class="button" type="button" id="cort-seo-next" hidden><?php esc_html_e('More results', 'cort-ai-studio'); ?></button>
        </form>
        <div class="cort-ai-actions">
            <label class="screen-reader-text" for="cort-seo-post"><?php esc_html_e('Page or post', 'cort-ai-studio'); ?></label>
            <select id="cort-seo-post" disabled></select>
            <label for="cort-seo-model"><?php esc_html_e('Model', 'cort-ai-studio'); ?></label>
            <select id="cort-seo-model">
                <?php foreach ($models as $id => $label) : ?>
                    <option value="<?php echo esc_attr($id); ?>" <?php selected($id, $settings['model']); ?>><?php echo esc_html($label); ?></option>
                <?php endforeach; ?>
            </select>
            <button class="button button-primary" type="button" id="cort-seo-analyze" disabled><?php esc_html_e('Analyze Page', 'cort-ai-studio'); ?></button>
        </div>
    </section>
    <p class="cort-ai-notice" id="cort-seo-status" role="status" aria-live="polite" aria-atomic="true" hidden></p>
    <p class="cort-ai-notice cort-ai-notice--error" id="cort-seo-error" role="alert" hidden></p>

    <div class="cort-seo-stack" id="cort-seo-results" hidden>
        <section class="cort-ai-card cort-seo-stack" aria-labelledby="cort-seo-document">
            <div class="cort-seo-toolbar">
                <div><h2 id="cort-seo-document"></h2><p id="cort-seo-document-details"></p></div>
                <div class="cort-ai-actions">
                    <a class="button" target="_blank" rel="noopener" id="cort-seo-edit" hidden><?php esc_html_e('Open WordPress Editor', 'cort-ai-studio'); ?></a>
                    <a class="button" target="_blank" rel="noopener" id="cort-seo-elementor" hidden><?php esc_html_e('Open Elementor', 'cort-ai-studio'); ?></a>
                    <a class="button" target="_blank" rel="noopener" id="cort-seo-preview" hidden><?php esc_html_e('Open Page', 'cort-ai-studio'); ?></a>
                </div>
            </div>
            <details>
                <summary><?php esc_html_e('Analyzed content', 'cort-ai-studio'); ?></summary>
                <dl class="cort-seo-details">
                    <dt><?php esc_html_e('URL', 'cort-ai-studio'); ?></dt><dd id="cort-seo-url"></dd>
                    <dt><?php esc_html_e('Slug', 'cort-ai-studio'); ?></dt><dd id="cort-seo-slug"></dd>
                    <dt><?php esc_html_e('Focus keyword', 'cort-ai-studio'); ?></dt><dd id="cort-seo-keyword"></dd>
                    <dt><?php esc_html_e('Summary', 'cort-ai-studio'); ?></dt><dd id="cort-seo-excerpt"></dd>
                </dl>
                <ul id="cort-seo-headings"></ul>
            </details>
            <ul class="cort-seo-warnings" id="cort-seo-notices" hidden></ul>
            <p id="cort-seo-usage" hidden></p>
            <button class="button cort-seo-fit" type="button" id="cort-seo-resume" hidden><?php esc_html_e('Resume Generation', 'cort-ai-studio'); ?></button>
        </section>

        <section class="cort-ai-card cort-seo-stack" aria-labelledby="cort-seo-metadata-heading">
            <div class="cort-seo-toolbar">
                <div><h2 id="cort-seo-metadata-heading"><?php esc_html_e('SEO Metadata', 'cort-ai-studio'); ?></h2><p id="cort-seo-provider"></p></div>
                <button class="button" type="button" id="cort-seo-generate"><?php esc_html_e('Generate SEO Suggestions', 'cort-ai-studio'); ?></button>
            </div>
            <div class="cort-seo-columns">
                <?php foreach ($fields as $id => [$label, $current, $suggested]) : ?>
                    <section class="cort-seo-field cort-seo-stack">
                        <div>
                            <h3><?php echo esc_html($current); ?></h3>
                            <p id="cort-seo-current-<?php echo esc_attr($id); ?>" class="cort-seo-current"></p>
                        </div>
                        <div>
                            <label for="cort-seo-<?php echo esc_attr($id); ?>"><strong><?php echo esc_html($suggested); ?></strong></label>
                            <textarea id="cort-seo-<?php echo esc_attr($id); ?>" dir="auto" rows="2" aria-describedby="cort-seo-count-<?php echo esc_attr($id); ?>"></textarea>
                            <p id="cort-seo-count-<?php echo esc_attr($id); ?>"></p>
                        </div>
                        <label>
                            <input type="checkbox" id="cort-seo-apply-<?php echo esc_attr($id); ?>">
                            <?php echo esc_html(sprintf(__('Apply %s', 'cort-ai-studio'), $label)); ?>
                        </label>
                    </section>
                <?php endforeach; ?>
            </div>
            <p id="cort-seo-intent" hidden></p>
            <p class="cort-seo-warnings" id="cort-seo-duplicate" hidden></p>
        </section>

        <section class="cort-ai-card cort-seo-stack" aria-labelledby="cort-seo-images-heading">
            <div class="cort-seo-toolbar">
                <h2 id="cort-seo-images-heading"><?php esc_html_e('Image Alt Text Manager', 'cort-ai-studio'); ?></h2>
                <div class="cort-ai-actions">
                    <label class="screen-reader-text" for="cort-seo-image-filter"><?php esc_html_e('Filter images', 'cort-ai-studio'); ?></label>
                    <select id="cort-seo-image-filter">
                        <option value="missing"><?php esc_html_e('Missing Alt Text', 'cort-ai-studio'); ?></option>
                        <option value="all"><?php esc_html_e('All Images', 'cort-ai-studio'); ?></option>
                    </select>
                    <button class="button" type="button" id="cort-seo-generate-images" aria-describedby="cort-seo-selection"><?php esc_html_e('Generate Selected Alt Texts', 'cort-ai-studio'); ?></button>
                </div>
            </div>
            <p id="cort-seo-selection" aria-live="polite"></p>
            <div id="cort-seo-image-table" class="cort-ai-table-wrap cort-seo-image-table" role="region" aria-label="<?php esc_attr_e('Image placements', 'cort-ai-studio'); ?>" tabindex="0" hidden>
                <table class="widefat">
                    <thead><tr>
                        <th scope="col"><?php esc_html_e('Select', 'cort-ai-studio'); ?></th>
                        <th scope="col"><?php esc_html_e('Image', 'cort-ai-studio'); ?></th>
                        <th scope="col"><?php esc_html_e('Location', 'cort-ai-studio'); ?></th>
                        <th scope="col"><?php esc_html_e('Current alt', 'cort-ai-studio'); ?></th>
                        <th scope="col"><?php esc_html_e('Proposed alt and scope', 'cort-ai-studio'); ?></th>
                    </tr></thead>
                    <tbody id="cort-seo-images"></tbody>
                </table>
            </div>
            <p id="cort-seo-image-empty" hidden></p>
            <div class="cort-seo-stack cort-seo-vision" id="cort-seo-vision" hidden>
                <label><input type="checkbox" id="cort-seo-allow-vision">
                    <?php esc_html_e('I authorize sending selected Media Library images that need visual evidence to OpenAI.', 'cort-ai-studio'); ?>
                </label>
                <div class="cort-ai-actions">
                    <button class="button" type="button" id="cort-seo-generate-vision"><?php esc_html_e('Use Vision for Selected Images', 'cort-ai-studio'); ?></button>
                    <p><?php echo esc_html(sprintf(__('Up to %d eligible images per request. Selecting vision incurs token costs.', 'cort-ai-studio'), Generator::VISION_BATCH)); ?></p>
                </div>
            </div>
        </section>

        <section class="cort-ai-card cort-seo-stack cort-seo-save" aria-labelledby="cort-seo-save-heading">
            <h2 id="cort-seo-save-heading"><?php esc_html_e('Review and Save', 'cort-ai-studio'); ?></h2>
            <p id="cort-seo-save-summary"></p>
            <label id="cort-seo-shared" hidden><input type="checkbox" id="cort-seo-confirm-shared">
                <?php esc_html_e('I understand that Media Library changes can affect other pages that reuse these files.', 'cort-ai-studio'); ?>
            </label>
            <label><input type="checkbox" id="cort-seo-approved"> <?php esc_html_e('I approve the selected changes.', 'cort-ai-studio'); ?></label>
            <button class="button button-primary cort-seo-fit" type="button" id="cort-seo-save" disabled><?php esc_html_e('Save Approved Changes', 'cort-ai-studio'); ?></button>
            <p id="cort-seo-save-result" role="status" tabindex="-1" hidden></p>
        </section>
    </div>
</div>
