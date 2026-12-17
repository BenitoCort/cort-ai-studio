<?php
use CortAIStudio\SeoOptimizer\ImageVision;

defined('ABSPATH') || exit;

$module_header = [
    'title' => __('AI SEO Optimizer', 'cort-ai-studio'),
    'description' => __('Review search metadata and image alternatives for an existing WordPress page or post.', 'cort-ai-studio'),
    'icon' => 'search',
    'accent' => 'rose',
];
if (current_user_can('manage_options')) {
    $module_header['links'] = [[admin_url('admin.php?page=cort-ai-studio-settings'), __('Cort AI Studio Settings', 'cort-ai-studio')]];
}
$fields = [
    'title' => [__('SEO title', 'cort-ai-studio'), __('Current SEO Title', 'cort-ai-studio'), __('Suggested SEO Title', 'cort-ai-studio')],
    'description' => [__('meta description', 'cort-ai-studio'), __('Current Meta Description', 'cort-ai-studio'), __('Suggested Meta Description', 'cort-ai-studio')],
];
?>
<hr class="wp-header-end">
<div class="wrap cort-ai cort-ai-module cort-seo" id="cort-seo">
    <?php require __DIR__ . '/module-header.php'; ?>
    <?php if (!$configured) : ?>
        <p class="cort-ai-notice"><?php esc_html_e('Set up an OpenAI API key in Settings to generate suggestions. You can analyze and edit metadata manually.', 'cort-ai-studio'); ?></p>
    <?php endif; ?>
    <noscript><p class="cort-ai-notice"><?php esc_html_e('Enable JavaScript to use AI SEO Optimizer.', 'cort-ai-studio'); ?></p></noscript>
    <section class="cort-ai-card cort-seo-stack" aria-labelledby="cort-seo-picker">
        <h2 class="cort-ai-info" id="cort-seo-picker"><span class="cort-ai-icon dashicons dashicons-admin-page" data-accent="rose" aria-hidden="true"></span><?php esc_html_e('Select Page or Post', 'cort-ai-studio'); ?></h2>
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
            <label for="cort-seo-model"><?php esc_html_e('SEO metadata model', 'cort-ai-studio'); ?></label>
            <select id="cort-seo-model">
                <?php foreach ($models as $id => $label) : ?>
                    <option value="<?php echo esc_attr($id); ?>" <?php selected($id, $settings['model']); ?>><?php echo esc_html($label); ?></option>
                <?php endforeach; ?>
            </select>
            <button class="button button-primary" type="button" id="cort-seo-analyze" disabled><?php esc_html_e('Analyze Page', 'cort-ai-studio'); ?></button>
        </div>
    </section>
    <p class="cort-ai-notice" id="cort-seo-status" role="status" aria-live="polite" aria-atomic="true" hidden></p>
    <div class="cort-ai-diagnostic-stack" id="cort-seo-error" role="alert" hidden></div>

    <div class="cort-seo-stack" id="cort-seo-results" hidden>
        <section class="cort-ai-card cort-seo-stack" aria-labelledby="cort-seo-document">
            <div class="cort-seo-toolbar cort-ai-result-head cort-ai-card--dark">
                <div><h2 id="cort-seo-document"></h2><p id="cort-seo-document-details"></p></div>
                <div class="cort-ai-actions">
                    <a class="button" target="_blank" rel="noopener" id="cort-seo-edit" hidden><?php esc_html_e('Open WordPress Editor', 'cort-ai-studio'); ?></a>
                    <a class="button" target="_blank" rel="noopener" id="cort-seo-elementor" hidden><?php esc_html_e('Open Elementor', 'cort-ai-studio'); ?></a>
                    <a class="button" target="_blank" rel="noopener" id="cort-seo-preview" hidden><?php esc_html_e('Open Page', 'cort-ai-studio'); ?></a>
                </div>
            </div>
            <details class="cort-ai-disclosure cort-ai-inset">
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
            <dl class="cort-ai-result-details cort-ai-result-stats" id="cort-seo-usage" hidden></dl>
            <p class="cort-ai-notice" data-tone="warning" id="cort-seo-usage-note" hidden></p>
            <ol id="cort-seo-steps" class="cort-ai-operation-steps" aria-label="SEO generation stages" hidden></ol>
            <div id="cort-seo-diagnostics" class="cort-ai-diagnostic-stack" aria-live="polite" hidden></div>
            <div id="cort-seo-recovery" class="cort-ai-recovery" hidden></div>
            <div id="cort-seo-confirm-retry" class="cort-ai-recovery" hidden></div>
            <div class="cort-ai-actions">
                <button class="button cort-seo-fit" type="button" id="cort-seo-resume" hidden><?php esc_html_e('Resume Operation', 'cort-ai-studio'); ?></button>
                <button class="button cort-seo-fit" type="button" id="cort-seo-cancel" hidden><?php esc_html_e('Cancel Operation', 'cort-ai-studio'); ?></button>
            </div>
        </section>

        <section class="cort-ai-card cort-seo-stack" aria-labelledby="cort-seo-metadata-heading">
            <div class="cort-seo-toolbar">
                <div class="cort-ai-info">
                    <span class="cort-ai-icon dashicons dashicons-chart-line" data-accent="rose" aria-hidden="true"></span>
                    <div><h2 id="cort-seo-metadata-heading"><?php esc_html_e('SEO Metadata', 'cort-ai-studio'); ?></h2><p id="cort-seo-provider"></p></div>
                </div>
                <button class="button button-primary" type="button" id="cort-seo-generate"><?php esc_html_e('Generate SEO Suggestions', 'cort-ai-studio'); ?></button>
            </div>
            <div class="cort-seo-columns">
                <?php foreach ($fields as $id => [$label, $current, $suggested]) : ?>
                    <section class="cort-seo-field cort-seo-stack cort-ai-inset">
                        <div>
                            <h3><?php echo esc_html($current); ?></h3>
                            <p id="cort-seo-current-<?php echo esc_attr($id); ?>" class="cort-seo-current"></p>
                        </div>
                        <div>
                            <label for="cort-seo-<?php echo esc_attr($id); ?>"><strong><?php echo esc_html($suggested); ?></strong></label>
                            <textarea id="cort-seo-<?php echo esc_attr($id); ?>" dir="auto" rows="2" aria-describedby="cort-seo-count-<?php echo esc_attr($id); ?>"></textarea>
                            <p class="cort-ai-field-count" id="cort-seo-count-<?php echo esc_attr($id); ?>"></p>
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
                <h2 class="cort-ai-info" id="cort-seo-images-heading"><span class="cort-ai-icon dashicons dashicons-images-alt2" data-accent="rose" aria-hidden="true"></span><?php esc_html_e('Image Alt Text Manager', 'cort-ai-studio'); ?></h2>
                <div class="cort-ai-actions">
                    <label for="cort-seo-image-model"><?php esc_html_e('Image model', 'cort-ai-studio'); ?></label>
                    <select id="cort-seo-image-model">
                        <?php foreach ($image_models as $id => $label) : ?>
                            <option value="<?php echo esc_attr($id); ?>" <?php selected($id, ImageVision::DEFAULT_MODEL); ?>><?php echo esc_html($label); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <label class="screen-reader-text" for="cort-seo-image-filter"><?php esc_html_e('Filter images', 'cort-ai-studio'); ?></label>
                    <select id="cort-seo-image-filter">
                        <option value="missing"><?php esc_html_e('Missing Alt Text', 'cort-ai-studio'); ?></option>
                        <option value="all"><?php esc_html_e('All Images', 'cort-ai-studio'); ?></option>
                    </select>
                </div>
            </div>
            <p id="cort-seo-image-disclosure"><?php esc_html_e('Generate sends image data and nearby context to OpenAI. Review and apply each alt text you want to save.', 'cort-ai-studio'); ?></p>
            <div class="cort-ai-actions cort-ai-inset cort-seo-bulk">
                <label><input type="checkbox" id="cort-seo-select-all" aria-describedby="cort-seo-selection">
                    <?php esc_html_e('Select All', 'cort-ai-studio'); ?>
                </label>
                <button class="button" type="button" id="cort-seo-deselect-all"><?php esc_html_e('Deselect All', 'cort-ai-studio'); ?></button>
                <button class="button button-primary" type="button" id="cort-seo-generate-images" aria-describedby="cort-seo-selection cort-seo-image-disclosure"><?php esc_html_e('Generate Selected Alt Texts', 'cort-ai-studio'); ?></button>
                <button class="button" type="button" id="cort-seo-retry-images" aria-describedby="cort-seo-image-disclosure" hidden><?php esc_html_e('Retry Failed Images', 'cort-ai-studio'); ?></button>
                <span class="cort-ai-pill" id="cort-seo-selection" aria-live="polite"></span>
            </div>
            <p id="cort-seo-image-progress" role="status" aria-live="polite" aria-atomic="true" hidden></p>
            <progress class="cort-ai-progress" id="cort-seo-image-meter" aria-label="<?php esc_attr_e('Image analysis progress', 'cort-ai-studio'); ?>" aria-describedby="cort-seo-image-progress" hidden></progress>
            <div id="cort-seo-image-table" class="cort-ai-table-wrap cort-seo-image-table" role="region" aria-label="<?php esc_attr_e('Image placements', 'cort-ai-studio'); ?>" tabindex="0" hidden>
                <table class="widefat cort-ai-table" role="table">
                    <thead role="rowgroup"><tr role="row">
                        <th scope="col"><?php esc_html_e('Select', 'cort-ai-studio'); ?></th>
                        <th scope="col"><?php esc_html_e('Image', 'cort-ai-studio'); ?></th>
                        <th scope="col"><?php esc_html_e('Location', 'cort-ai-studio'); ?></th>
                        <th scope="col"><?php esc_html_e('Current alt', 'cort-ai-studio'); ?></th>
                        <th scope="col"><?php esc_html_e('Proposed alt and scope', 'cort-ai-studio'); ?></th>
                    </tr></thead>
                    <tbody id="cort-seo-images" role="rowgroup"></tbody>
                </table>
            </div>
            <p class="cort-ai-empty" id="cort-seo-image-empty" hidden></p>
        </section>

        <section class="cort-ai-card cort-seo-stack cort-seo-save" aria-labelledby="cort-seo-save-heading">
            <h2 class="cort-ai-info" id="cort-seo-save-heading"><span class="cort-ai-icon dashicons dashicons-saved" data-accent="rose" aria-hidden="true"></span><?php esc_html_e('Review and Save', 'cort-ai-studio'); ?></h2>
            <p id="cort-seo-save-summary"></p>
            <p id="cort-seo-image-save-help" hidden></p>
            <label id="cort-seo-shared" hidden><input type="checkbox" id="cort-seo-confirm-shared">
                <?php esc_html_e('I understand that Media Library changes can affect other pages that reuse these files.', 'cort-ai-studio'); ?>
            </label>
            <label><input type="checkbox" id="cort-seo-approved"> <?php esc_html_e('I approve the selected changes.', 'cort-ai-studio'); ?></label>
            <button class="button button-primary cort-seo-fit" type="button" id="cort-seo-save" disabled><?php esc_html_e('Save Approved Changes', 'cort-ai-studio'); ?></button>
            <p class="cort-ai-notice cort-ai-notice--success" id="cort-seo-save-result" role="status" tabindex="-1" hidden></p>
        </section>
    </div>
</div>
