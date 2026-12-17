<?php
use CortAIStudio\Article;
use CortAIStudio\Settings;
use CortAIStudio\Usage;
use CortAIStudio\VisualPlanning;

defined('ABSPATH') || exit;

$module_header = [
    'title' => __('AI Blog Writer', 'cort-ai-studio'),
    'description' => __('Create a WordPress draft from a brief and your website content profile.', 'cort-ai-studio'),
    'icon' => 'edit',
    'accent' => 'violet',
];
?>
<hr class="wp-header-end">
<div class="wrap cort-ai cort-ai-module" data-cort-ai-writer>
    <?php require __DIR__ . '/module-header.php'; ?>

    <?php if (!$configured) : ?>
        <p class="cort-ai-notice" role="status">
            <?php esc_html_e('An OpenAI API key is required to generate articles.', 'cort-ai-studio'); ?>
            <?php if (current_user_can('manage_options')) : ?>
                <a href="<?php echo esc_url($this->url('settings')); ?>"><?php esc_html_e('Open settings', 'cort-ai-studio'); ?></a>
            <?php endif; ?>
        </p>
    <?php endif; ?>
    <noscript><p class="cort-ai-notice"><?php esc_html_e('Enable JavaScript to use the article writer.', 'cort-ai-studio'); ?></p></noscript>

    <section class="cort-ai-card cort-ai-run cort-ai-result" data-run hidden aria-label="<?php esc_attr_e('Generation status', 'cort-ai-studio'); ?>">
        <div class="cort-ai-run-head cort-ai-result-head cort-ai-card--dark">
            <div class="cort-ai-status-line" role="status">
                <span class="cort-ai-spinner" data-spinner hidden aria-hidden="true"></span>
                <h2 class="cort-ai-pill cort-ai-pill--state" data-stage></h2>
            </div>
            <div class="cort-ai-actions">
                <button type="button" class="button button-primary" data-resume hidden><?php esc_html_e('Resume Operation', 'cort-ai-studio'); ?></button>
                <button type="button" class="button" data-stop hidden><?php esc_html_e('Cancel generation', 'cort-ai-studio'); ?></button>
            </div>
        </div>
        <progress class="cort-ai-progress" data-progress aria-label="<?php esc_attr_e('Article generation progress', 'cort-ai-studio'); ?>" hidden></progress>
        <p data-run-message hidden></p>
        <ol data-steps class="cort-ai-operation-steps" aria-label="Article generation stages" hidden></ol>
        <div data-error class="cort-ai-diagnostic-stack" role="alert" hidden></div>
        <div data-diagnostics class="cort-ai-diagnostic-stack" aria-live="polite" hidden></div>
        <div data-recovery class="cort-ai-recovery" hidden></div>
        <div class="cort-ai-result-body" data-result hidden></div>
    </section>

    <form method="post" data-writer-form data-configured="<?php echo $configured ? 'yes' : 'no'; ?>" autocomplete="off">
        <div class="cort-ai-writer-grid">
            <section class="cort-ai-card">
                <div class="cort-ai-section-heading">
                    <h2 class="cort-ai-info"><span class="cort-ai-icon dashicons dashicons-media-document" aria-hidden="true"></span><?php esc_html_e('Article brief', 'cort-ai-studio'); ?></h2>
                </div>
                <div class="cort-ai-fields">
                    <div class="cort-ai-field cort-ai-full">
                        <label for="cort-topic"><?php esc_html_e('Blog post topic', 'cort-ai-studio'); ?></label>
                        <input id="cort-topic" name="topic" maxlength="240" required placeholder="<?php esc_attr_e('10 Benefits of Professional Pool Maintenance', 'cort-ai-studio'); ?>">
                    </div>
                    <div class="cort-ai-field cort-ai-full">
                        <label for="cort-keyword"><?php esc_html_e('Primary SEO keyword', 'cort-ai-studio'); ?></label>
                        <input id="cort-keyword" name="keyword" maxlength="160" placeholder="<?php esc_attr_e('professional pool maintenance', 'cort-ai-studio'); ?>">
                    </div>
                    <div class="cort-ai-field cort-ai-full">
                        <label for="cort-instructions"><?php esc_html_e('Additional instructions', 'cort-ai-studio'); ?></label>
                        <textarea id="cort-instructions" name="instructions" rows="5" maxlength="5000" placeholder="<?php esc_attr_e('Write for homeowners in Oklahoma and encourage readers to request a consultation.', 'cort-ai-studio'); ?>"></textarea>
                    </div>
                    <div class="cort-ai-field">
                        <label for="cort-language"><?php esc_html_e('Language', 'cort-ai-studio'); ?></label>
                        <?php $this->select('cort-language', 'language', Settings::languages(), $settings['profile']['preferred_language']); ?>
                    </div>
                    <div class="cort-ai-field">
                        <label for="cort-length"><?php esc_html_e('Article length', 'cort-ai-studio'); ?></label>
                        <?php $this->select('cort-length', 'length', Article::lengths(), 'standard'); ?>
                    </div>
                    <div class="cort-ai-field" data-custom-field hidden>
                        <label for="cort-custom"><?php esc_html_e('Target words', 'cort-ai-studio'); ?></label>
                        <input id="cort-custom" name="custom_words" type="number" value="1200"
                            min="<?php echo (int) Article::CUSTOM_MIN; ?>" max="<?php echo (int) Article::CUSTOM_MAX; ?>">
                    </div>
                    <div class="cort-ai-field cort-ai-full">
                        <label for="cort-category"><?php esc_html_e('WordPress category', 'cort-ai-studio'); ?></label>
                        <?php $this->select('cort-category', 'category_id', $categories, 0); ?>
                    </div>
                    <?php
                    $tone_picker = [
                        'id' => 'cort-article-tones',
                        'name' => 'tones',
                        'label' => __('Writing tones', 'cort-ai-studio'),
                        'selected' => [],
                        'defaults' => Article::default_tones($settings),
                        'inherit' => true,
                        'empty' => __('Website Content Profile', 'cort-ai-studio'),
                        'restore' => __('Restore defaults', 'cort-ai-studio'),
                    ];
                    require __DIR__ . '/writing-tones.php';
                    ?>
                </div>
            </section>

            <section class="cort-ai-card">
                <div class="cort-ai-section-heading">
                    <h2 class="cort-ai-info"><span class="cort-ai-icon dashicons dashicons-admin-settings" aria-hidden="true"></span><?php esc_html_e('Generation options', 'cort-ai-studio'); ?></h2>
                </div>
                <div class="cort-ai-fields">
                    <div class="cort-ai-field">
                        <label for="cort-model"><?php esc_html_e('AI model', 'cort-ai-studio'); ?></label>
                        <?php $this->select('cort-model', 'model', Settings::models(), $settings['model']); ?>
                    </div>
                    <div class="cort-ai-field">
                        <label for="cort-effort"><?php esc_html_e('Reasoning level', 'cort-ai-studio'); ?></label>
                        <?php $this->select('cort-effort', 'effort', Settings::efforts($settings['model']), $settings['effort']); ?>
                    </div>
                    <fieldset class="cort-ai-checks cort-ai-full">
                        <legend><?php esc_html_e('SEO and links', 'cort-ai-studio'); ?></legend>
                        <label><input type="checkbox" name="seo" checked> <?php esc_html_e('Generate SEO metadata', 'cort-ai-studio'); ?></label>
                        <label><input type="checkbox" name="internal" checked> <?php esc_html_e('Include internal links', 'cort-ai-studio'); ?></label>
                        <label><input type="checkbox" name="external"> <?php esc_html_e('Include external links with web research', 'cort-ai-studio'); ?></label>
                        <label data-require-sources hidden><input type="checkbox" name="require_sources"> <?php esc_html_e('Require verified sources before writing', 'cort-ai-studio'); ?></label>
                    </fieldset>
                    <fieldset class="cort-ai-checks cort-ai-full" <?php disabled(!$uploads); ?>>
                        <legend><?php esc_html_e('Image generation', 'cort-ai-studio'); ?></legend>
                        <label><input type="checkbox" name="featured"> <?php esc_html_e('Generate featured image', 'cort-ai-studio'); ?></label>
                        <label><input type="checkbox" name="content_images"> <?php esc_html_e('Generate content images', 'cort-ai-studio'); ?></label>
                        <div class="cort-ai-field" data-count-field hidden>
                            <label for="cort-image-count"><?php esc_html_e('Number of content images', 'cort-ai-studio'); ?></label>
                            <?php $this->select('cort-image-count', 'image_count', [0 => '0', 1 => '1', 2 => '2'], 1); ?>
                        </div>
                        <div class="cort-ai-fields" data-image-fields hidden>
                            <div class="cort-ai-field">
                                <label for="cort-size"><?php esc_html_e('Orientation', 'cort-ai-studio'); ?></label>
                                <?php $this->select('cort-size', 'size', Settings::sizes(), $settings['size']); ?>
                            </div>
                            <div class="cort-ai-field">
                                <label for="cort-quality"><?php esc_html_e('Quality', 'cort-ai-studio'); ?></label>
                                <?php $this->select('cort-quality', 'quality', Settings::qualities(), $settings['quality']); ?>
                            </div>
                            <div class="cort-ai-field cort-ai-full">
                                <label for="cort-visual-diversity"><?php esc_html_e('Visual Diversity', 'cort-ai-studio'); ?></label>
                                <?php $this->select('cort-visual-diversity', 'visual_diversity', VisualPlanning::modes(), VisualPlanning::DEFAULT_MODE, 'cort-visual-diversity-help'); ?>
                                <p class="description" id="cort-visual-diversity-help"><?php esc_html_e('Reduce repetitive image concepts across blog posts while maintaining relevance and brand consistency.', 'cort-ai-studio'); ?></p>
                            </div>
                        </div>
                    </fieldset>
                    <?php if (!$uploads) : ?><p class="cort-ai-full"><?php esc_html_e('Image generation requires media upload permission.', 'cort-ai-studio'); ?></p><?php endif; ?>
                </div>
            </section>
        </div>

        <div class="cort-ai-submit cort-ai-card cort-ai-action-bar">
            <button type="submit" data-generate class="button button-primary button-hero" disabled>
                <?php esc_html_e('Generate Article', 'cort-ai-studio'); ?>
            </button>
            <p>
                <?php esc_html_e('Saved as Draft', 'cort-ai-studio'); ?>
                <?php if ($settings['budget'] > 0) : ?>
                    <span aria-hidden="true">·</span>
                    <?php
                    /* translators: %s: estimated maximum cost in US dollars. */
                    echo esc_html(sprintf(__('Estimated limit %s USD', 'cort-ai-studio'), Usage::dollars($settings['budget'])));
                    ?>
                <?php endif; ?>
            </p>
        </div>
    </form>
</div>
