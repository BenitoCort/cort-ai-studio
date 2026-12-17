<?php
use CortAIStudio\Settings;
use CortAIStudio\SeoOptimizer\Module as SeoModule;
use CortAIStudio\Usage;

defined('ABSPATH') || exit;

$writer_url = $this->url('writer');
$coming_soon_url = $this->url('coming_soon');
$modules = [
    'writer' => ['AI Blog Writer', __('Turn a brief into an editable WordPress draft.', 'cort-ai-studio'), $writer_url, 'edit', 'violet'],
    'builder' => ['AI Page Builder', __('Create Elementor pages and review proposals before applying them.', 'cort-ai-studio'), $this->url('page_builder'), 'layout', 'blue'],
    'seo' => ['AI SEO Optimizer', __('Review search metadata and accessible image alternatives.', 'cort-ai-studio'), admin_url('admin.php?page=' . SeoModule::PAGE), 'search', 'rose'],
];
if (!$can_build_pages) unset($modules['builder']);

$connection_tone = match ($connection['state']) {
    'ok' => 'success',
    'missing', 'error' => 'danger',
    default => 'info',
};
$statuses = [
    'running' => [__('In progress', 'cort-ai-studio'), 'info'],
    'complete' => [__('Complete', 'cort-ai-studio'), 'success'],
    'partial' => [__('Complete with notices', 'cort-ai-studio'), 'warning'],
    'failed' => [__('Failed', 'cort-ai-studio'), 'danger'],
    'cancelled' => [__('Cancelled', 'cort-ai-studio'), 'neutral'],
];
$usage_available = $metrics || $page_metrics;
$usage_scope = $metrics && $page_metrics ? __('Blog Writer + Page Builder', 'cort-ai-studio')
    : ($page_metrics ? 'AI Page Builder' : 'AI Blog Writer');
$sum = static fn(string $key): int => (int) ($metrics[$key] ?? 0) + (int) ($page_metrics[$key] ?? 0);
$incomplete = $sum('incomplete') > 0;
$stats = [
    'articles' => [__('Articles generated', 'cort-ai-studio'), $metrics ? number_format_i18n((int) $metrics['articles']) : null,
        'AI Blog Writer', 'media-document', 'violet'],
    'pages' => [__('Pages created', 'cort-ai-studio'), $page_metrics ? number_format_i18n((int) $page_metrics['pages']) : null,
        __('Approved creations', 'cort-ai-studio'), 'layout', 'blue'],
    'seo' => [__('SEO optimizations', 'cort-ai-studio'), $seo_saves === null ? null : number_format_i18n($seo_saves),
        __('Saved updates', 'cort-ai-studio'), 'chart-line', 'rose'],
    'images' => [__('Images generated', 'cort-ai-studio'), $usage_available ? number_format_i18n($sum('images')) : null,
        $usage_scope, 'images-alt2', 'rose'],
    'tokens' => [__('Recorded tokens', 'cort-ai-studio'), $usage_available ? number_format_i18n($sum('tokens')) : null,
        $usage_scope, 'performance', 'blue'],
    'cost' => [$incomplete ? __('Estimated subtotal (USD)', 'cort-ai-studio') : __('Estimated cost (USD)', 'cort-ai-studio'),
        $usage_available ? Usage::dollars((float) ($metrics['cost'] ?? 0) + (float) ($page_metrics['cost'] ?? 0)) : null,
        $usage_scope, 'money-alt', 'violet'],
];
if (!$can_build_pages) unset($stats['pages']);
?>
<div class="wrap cort-ai-dashboard-wrap">
    <hr class="wp-header-end">
    <div class="cort-ai cort-ai-dashboard">
        <header class="cort-ai-card cort-ai-card--dark cort-ai-dashboard-hero">
            <div class="cort-ai-dashboard-intro">
                <h1>Cort AI Studio</h1>
                <p><?php esc_html_e('Write articles, build Elementor pages, and optimize SEO in one WordPress workspace.', 'cort-ai-studio'); ?></p>
                <a class="button cort-ai-button cort-ai-button--primary" href="<?php echo esc_url($writer_url); ?>">
                    <span class="dashicons dashicons-edit" aria-hidden="true"></span>
                    <?php esc_html_e('Generate an article', 'cort-ai-studio'); ?>
                </a>
            </div>
            <section class="cort-ai-dashboard-connection" aria-labelledby="cort-ai-dashboard-connection">
                <div class="cort-ai-info">
                    <span class="cort-ai-icon dashicons dashicons-admin-plugins" aria-hidden="true"></span>
                    <h2 id="cort-ai-dashboard-connection"><?php esc_html_e('OpenAI connection', 'cort-ai-studio'); ?></h2>
                </div>
                <div>
                    <span class="cort-ai-pill cort-ai-pill--state" data-tone="<?php echo esc_attr($connection_tone); ?>">
                        <?php echo esc_html($connection['label']); ?>
                    </span>
                </div>
                <div class="cort-ai-dashboard-connection-footer">
                    <dl>
                        <dt><?php esc_html_e('Default model', 'cort-ai-studio'); ?></dt>
                        <dd><?php echo esc_html(Settings::models()[$settings['model']]); ?></dd>
                    </dl>
                    <?php if ($admin) : ?>
                        <a class="button cort-ai-button" href="<?php echo esc_url($this->url('settings')); ?>">
                            <?php esc_html_e('Open settings', 'cort-ai-studio'); ?>
                        </a>
                    <?php endif; ?>
                </div>
            </section>
        </header>

        <?php if (!$ready) : ?>
            <p class="cort-ai-notice cort-ai-notice--error" role="alert">
                <?php esc_html_e('The generation table is unavailable. Check the site database permissions.', 'cort-ai-studio'); ?>
            </p>
        <?php endif; ?>

        <section aria-labelledby="cort-ai-dashboard-overview">
            <div class="cort-ai-dashboard-heading">
                <h2 id="cort-ai-dashboard-overview"><?php esc_html_e('Studio overview', 'cort-ai-studio'); ?></h2>
                <span class="cort-ai-pill">
                    <?php echo esc_html($admin ? __('Site-wide activity', 'cort-ai-studio') : __('Your activity', 'cort-ai-studio')); ?>
                </span>
            </div>
            <dl class="cort-ai-dashboard-metrics">
                <?php foreach ($stats as $key => [$label, $value, $detail, $icon, $accent]) : ?>
                    <div class="cort-ai-card cort-ai-stat-card" data-metric="<?php echo esc_attr($key); ?>">
                        <dt>
                            <span class="cort-ai-icon dashicons dashicons-<?php echo esc_attr($icon); ?>" data-accent="<?php echo esc_attr($accent); ?>" aria-hidden="true"></span>
                            <span><?php echo esc_html($label); ?></span>
                        </dt>
                        <dd class="cort-ai-stat-value">
                            <?php if ($value === null) : ?>
                                <span aria-hidden="true">—</span><span class="screen-reader-text"><?php esc_html_e('Unavailable', 'cort-ai-studio'); ?></span>
                            <?php else : ?>
                                <?php echo esc_html($value); ?>
                            <?php endif; ?>
                        </dd>
                        <dd class="cort-ai-stat-detail"><?php echo esc_html($detail); ?></dd>
                    </div>
                <?php endforeach; ?>
            </dl>
            <?php if ($incomplete) : ?>
                <p class="cort-ai-dashboard-usage-note">
                    <span class="dashicons dashicons-info-outline" aria-hidden="true"></span>
                    <?php esc_html_e('Unknown usage may add charges beyond the recorded subtotal. AI SEO Optimizer usage is shown per document.', 'cort-ai-studio'); ?>
                </p>
            <?php endif; ?>
        </section>

        <section aria-labelledby="cort-ai-dashboard-tools">
            <div class="cort-ai-dashboard-heading">
                <h2 id="cort-ai-dashboard-tools"><?php esc_html_e('Your AI tools', 'cort-ai-studio'); ?></h2>
            </div>
            <div class="cort-ai-dashboard-modules">
                <?php foreach ($modules as $key => [$name, $description, $url, $icon, $accent]) : ?>
                    <a class="cort-ai-card cort-ai-card--dark cort-ai-module-card" data-accent="<?php echo esc_attr($accent); ?>"
                        href="<?php echo esc_url($url); ?>" aria-labelledby="cort-ai-module-<?php echo esc_attr($key); ?>"
                        aria-describedby="cort-ai-module-description-<?php echo esc_attr($key); ?>">
                        <span class="cort-ai-icon dashicons dashicons-<?php echo esc_attr($icon); ?>" data-accent="<?php echo esc_attr($accent); ?>" aria-hidden="true"></span>
                        <div>
                            <h3 id="cort-ai-module-<?php echo esc_attr($key); ?>"><?php echo esc_html($name); ?></h3>
                            <p id="cort-ai-module-description-<?php echo esc_attr($key); ?>"><?php echo esc_html($description); ?></p>
                        </div>
                        <span class="cort-ai-module-arrow dashicons dashicons-arrow-right-alt" aria-hidden="true"></span>
                    </a>
                <?php endforeach; ?>
            </div>
        </section>

        <div class="cort-ai-dashboard-columns">
            <section class="cort-ai-card cort-ai-dashboard-activity" aria-labelledby="cort-ai-dashboard-recent">
                <div class="cort-ai-section-heading">
                    <h2 id="cort-ai-dashboard-recent"><?php esc_html_e('Recent generations', 'cort-ai-studio'); ?></h2>
                    <p>AI Blog Writer</p>
                </div>
                <?php if (!$history) : ?>
                    <div class="cort-ai-empty">
                        <span class="cort-ai-icon dashicons dashicons-clock" aria-hidden="true"></span>
                        <p><?php esc_html_e('Generation activity will appear here.', 'cort-ai-studio'); ?></p>
                    </div>
                <?php else : ?>
                    <ul class="cort-ai-item-list" role="list">
                        <?php foreach ($history as $entry) :
                            $post_id = (int) $entry['post_id'];
                            $link = $post_id && current_user_can('edit_post', $post_id) ? get_edit_post_link($post_id) : '';
                            $user = $admin ? get_userdata((int) $entry['user_id']) : null;
                            $timestamp = (int) strtotime($entry['created_at'] . ' UTC');
                            [$status, $tone] = $statuses[$entry['status']] ?? [$entry['status'], 'neutral'];
                            ?>
                            <li class="cort-ai-dashboard-entry">
                                <span class="cort-ai-icon dashicons dashicons-media-document" aria-hidden="true"></span>
                                <div class="cort-ai-dashboard-entry-content">
                                    <?php if ($link) : ?>
                                        <a class="cort-ai-dashboard-entry-title" href="<?php echo esc_url($link); ?>">
                                            <?php echo esc_html(get_the_title($post_id) ?: __('Untitled draft', 'cort-ai-studio')); ?>
                                        </a>
                                    <?php else : ?>
                                        <span class="cort-ai-dashboard-entry-title"><?php esc_html_e('Article unavailable', 'cort-ai-studio'); ?></span>
                                    <?php endif; ?>
                                    <div class="cort-ai-dashboard-entry-meta">
                                        <time datetime="<?php echo esc_attr(gmdate('c', $timestamp)); ?>">
                                            <?php echo esc_html(wp_date(get_option('date_format') . ' ' . get_option('time_format'), $timestamp)); ?>
                                        </time>
                                        <span><?php echo esc_html(Settings::models()[$entry['model']] ?? $entry['model']); ?></span>
                                        <?php if ($admin) : ?>
                                            <span><?php echo esc_html($user ? $user->display_name : (string) $entry['user_id']); ?></span>
                                        <?php endif; ?>
                                    </div>
                                    <dl class="cort-ai-dashboard-entry-usage">
                                        <div>
                                            <dt><?php esc_html_e('Tokens (in / out)', 'cort-ai-studio'); ?></dt>
                                            <dd><?php echo esc_html(number_format_i18n((int) $entry['input_tokens']) . ' / ' . number_format_i18n((int) $entry['output_tokens'])); ?></dd>
                                        </div>
                                        <div>
                                            <dt><?php esc_html_e('Images', 'cort-ai-studio'); ?></dt>
                                            <dd><?php echo esc_html(number_format_i18n((int) $entry['images'])); ?></dd>
                                        </div>
                                        <div>
                                            <dt><?php esc_html_e('Web calls', 'cort-ai-studio'); ?></dt>
                                            <dd><?php echo esc_html(number_format_i18n((int) $entry['web_calls'])); ?></dd>
                                        </div>
                                    </dl>
                                </div>
                                <div class="cort-ai-dashboard-entry-result">
                                    <span class="cort-ai-pill" data-tone="<?php echo esc_attr($tone); ?>"><?php echo esc_html($status); ?></span>
                                    <span><span class="screen-reader-text"><?php echo esc_html($entry['usage_incomplete'] ? __('Estimated subtotal (USD)', 'cort-ai-studio') : __('Estimated cost (USD)', 'cort-ai-studio')); ?> </span><?php echo esc_html(Usage::dollars((float) $entry['estimated_usd'])); ?></span>
                                    <?php if ($entry['usage_incomplete']) : ?>
                                        <small><?php esc_html_e('Partial usage', 'cort-ai-studio'); ?></small>
                                    <?php endif; ?>
                                </div>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </section>
            <div class="cort-ai-dashboard-sidebar">
                <?php do_action('cort_ai_studio_dashboard_page_builder', $page_metrics); ?>
                <section class="cort-ai-card cort-ai-dashboard-side-card" aria-labelledby="cort-ai-dashboard-coming-soon">
                    <div class="cort-ai-info">
                        <span class="cort-ai-icon dashicons dashicons-admin-tools" data-accent="violet" aria-hidden="true"></span>
                        <h2 id="cort-ai-dashboard-coming-soon"><?php esc_html_e('Coming Soon', 'cort-ai-studio'); ?></h2>
                    </div>
                    <p><?php esc_html_e('More AI-powered WordPress tools are coming soon.', 'cort-ai-studio'); ?></p>
                    <a class="button cort-ai-button" href="<?php echo esc_url($coming_soon_url); ?>">
                        <?php esc_html_e('View Coming Soon', 'cort-ai-studio'); ?>
                        <span class="dashicons dashicons-arrow-right-alt2" aria-hidden="true"></span>
                    </a>
                </section>
            </div>
        </div>
    </div>
</div>
