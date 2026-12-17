<?php
namespace CortAIStudio\SeoOptimizer;

use CortAIStudio\Admin;
use CortAIStudio\OpenAI;
use CortAIStudio\Plugin;
use CortAIStudio\Settings;
use CortAIStudio\Text;
use WP_Error;
use WP_Query;
use WP_REST_Request;

defined('ABSPATH') || exit;

final class Module
{
    public const PAGE = 'cort-ai-studio-seo-optimizer';
    public const ROUTE = 'cort-ai-studio/v1/seo-optimizer';

    private Service $service;
    private string $screen = '';

    public function __construct(private Settings $settings, OpenAI $api)
    {
        $this->service = new Service($settings, $api);
    }

    public function register(): void
    {
        add_action('admin_menu', [$this, 'menu'], 21);
        add_action('admin_enqueue_scripts', [$this, 'assets']);
        add_action('rest_api_init', [$this, 'routes']);
        add_action('deleted_post', [$this->service, 'deleted']);
        add_filter('render_block', [Placements::class, 'block'], 20, 3);
        add_filter('elementor/widget/render_content', [Placements::class, 'widget'], 20, 2);
    }

    public function menu(): void
    {
        $label = __('AI SEO Optimizer', 'cort-ai-studio');
        $this->screen = (string) add_submenu_page('cort-ai-studio', $label, $label, 'edit_others_posts', self::PAGE, [$this, 'page'], 3);
    }

    public function page(): void
    {
        if (!Plugin::can_write()) wp_die(esc_html__('You cannot access AI SEO Optimizer.', 'cort-ai-studio'), '', ['response' => 403]);
        $settings = $this->settings->read();
        $models = Settings::models();
        $image_models = ImageVision::models();
        $configured = $this->settings->api_key() !== '';
        require dirname(__DIR__, 2) . '/views/seo-optimizer.php';
    }

    public function assets(string $screen): void
    {
        if ($screen !== $this->screen || !Plugin::can_write()) return;
        Admin::module_styles();
        $style = 'assets/seo-optimizer.css';
        $script = 'assets/seo-optimizer.js';
        wp_enqueue_style('cort-ai-seo', plugins_url($style, CORT_AI_STUDIO_FILE), ['cort-ai-studio-modules'],
            CORT_AI_STUDIO_VERSION . '.' . filemtime(dirname(__DIR__, 2) . '/' . $style));
        wp_enqueue_script('cort-ai-seo', plugins_url($script, CORT_AI_STUDIO_FILE), ['cort-ai-diagnostics'],
            CORT_AI_STUDIO_VERSION . '.' . filemtime(dirname(__DIR__, 2) . '/' . $script), true);
        $config = [
            'root' => rest_url(self::ROUTE . '/'), 'nonce' => wp_create_nonce('wp_rest'), 'limits' => Fields::LIMITS,
            'altLimit' => Fields::ALT_LIMIT, 'imageModelKey' => 'cort-ai-seo-image-model-' . get_current_user_id(),
            'strings' => [
                'searching' => __('Loading documents…', 'cort-ai-studio'),
                'select' => __('Choose a page or post', 'cort-ai-studio'),
                'noPosts' => __('No editable pages or posts match the search.', 'cort-ai-studio'),
                'analyzing' => __('Analyzing the saved document…', 'cort-ai-studio'),
                'analyzed' => __('Analysis ready.', 'cort-ai-studio'),
                'generating' => __('Generating suggestions…', 'cort-ai-studio'),
                'ready' => __('Suggestions are ready for review.', 'cort-ai-studio'),
                'cached' => __('Loaded saved suggestions.', 'cort-ai-studio'),
                'pending' => __('Generation is still running. Resume it to retrieve your suggestions.', 'cort-ai-studio'),
                'saving' => __('Saving the approved metadata…', 'cort-ai-studio'),
                'saved' => __('Selected metadata saved and verified.', 'cort-ai-studio'),
                'unchanged' => __('The approved values were already saved.', 'cort-ai-studio'),
                'backup' => __('Backup ID', 'cort-ai-studio'),
                'network' => __('WordPress did not return a usable response. Check your connection and analyze the document again if needed.', 'cort-ai-studio'),
                'empty' => __('Not set', 'cort-ai-studio'),
                'untitled' => __('Untitled', 'cort-ai-studio'),
                'imageLabel' => __('Image', 'cort-ai-studio'),
                'selectImage' => __('Select image', 'cort-ai-studio'),
                'selected' => __('Selected images', 'cort-ai-studio'),
                'analyzingImage' => __('Analyzing image %1$d of %2$d…', 'cort-ai-studio'),
                'analyzingImages' => __('Analyzing images %1$d–%2$d of %3$d…', 'cort-ai-studio'),
                'imageProgress' => __('%1$d completed · %2$d failed · %3$d pending', 'cort-ai-studio'),
                'imagePending' => __('Pending', 'cort-ai-studio'),
                'imageAnalyzing' => __('Analyzing', 'cort-ai-studio'),
                'imageGenerated' => __('Generated', 'cort-ai-studio'),
                'imageReview' => __('Needs Review', 'cort-ai-studio'),
                'imageFailed' => __('Failed', 'cort-ai-studio'),
                'imageSaved' => __('Saved', 'cort-ai-studio'),
                'imageChanges' => __('Image changes', 'cort-ai-studio'),
                'mediaId' => __('Media ID', 'cort-ai-studio'),
                'review' => __('Ready to save', 'cort-ai-studio'),
                'intent' => __('Search intent', 'cort-ai-studio'),
                'seoFields' => __('SEO fields', 'cort-ai-studio'),
                'characters' => __('characters', 'cort-ai-studio'),
                'noneMissing' => __('No images with missing or unhelpful alt text were found.', 'cort-ai-studio'),
                'noImages' => __('No images were found in the supported content.', 'cort-ai-studio'),
                'readOnly' => __('This placement is available for review.', 'cort-ai-studio'),
                'background' => __('Decorative background', 'cort-ai-studio'),
                'decorative' => __('Decorative image', 'cort-ai-studio'),
                'decorativeSuggestion' => __('Suggested as decorative', 'cort-ai-studio'),
                'missing' => __('Missing or unhelpful alt text', 'cort-ai-studio'),
                'current' => __('Current alt', 'cort-ai-studio'),
                'location' => __('Location', 'cort-ai-studio'),
                'libraryAlt' => __('Media Library alt', 'cort-ai-studio'),
                'scope' => __('Save scope', 'cort-ai-studio'),
                'choose' => __('Choose save scope', 'cort-ai-studio'),
                'placement' => __('Page-Specific Alt Text', 'cort-ai-studio'),
                'attachment' => __('Attachment Alt Text', 'cort-ai-studio'),
                'proposed' => __('Proposed Alt Text', 'cort-ai-studio'),
                'mark' => __('Mark as decorative', 'cort-ai-studio'),
                'generate' => __('Generate', 'cort-ai-studio'),
                'retry' => __('Retry', 'cort-ai-studio'),
                'applyImage' => __('Apply this alt text', 'cort-ai-studio'),
                'replaceAlt' => __('Replace existing alt text', 'cort-ai-studio'),
                'completeAlt' => __('Enter a complete alt text and choose its save scope for each image marked Apply.', 'cort-ai-studio'),
                'generationChanged' => __('The document changed during generation. Analyze it again to review the latest images.', 'cort-ai-studio'),
                'duplicate' => __('A published document already has this title. Consider a unique title before saving.', 'cort-ai-studio'),
                'both' => __('Rank Math is the save target while both SEO plugins are active.', 'cort-ai-studio'),
                'locked' => __('This placement already has its own alt. A Media Library change applies to uses that inherit the attachment value.', 'cort-ai-studio'),
                'shared' => __('Media Library edits can affect other pages that reuse this file.', 'cort-ai-studio'),
                'tokens' => __('Input and output tokens', 'cort-ai-studio'),
                'cost' => __('Estimated cost (USD)', 'cort-ai-studio'),
                'estimate' => __('Request estimate (USD)', 'cort-ai-studio'),
                'rank_math' => 'Rank Math', 'yoast' => 'Yoast SEO', 'localProvider' => __('Cort AI Studio metadata', 'cort-ai-studio'),
                'classic' => __('Classic content', 'cort-ai-studio'), 'gutenberg' => 'Gutenberg', 'elementor' => 'Elementor',
            ],
        ];
        wp_add_inline_script('cort-ai-seo', 'window.CortAIStudioSeo = ' .
            wp_json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';', 'before');
    }

    public function routes(): void
    {
        $base = '/posts/(?P<id>[1-9][0-9]*)';
        register_rest_route(self::ROUTE, '/posts', [
            'methods' => 'GET', 'permission_callback' => [$this, 'permission'], 'callback' => [$this, 'posts'],
        ]);
        register_rest_route(self::ROUTE, $base, [
            'methods' => 'GET', 'permission_callback' => [$this, 'permission'],
            'callback' => fn(WP_REST_Request $r) => \CortAIStudio\Diagnostics::run(
                fn(WP_REST_Request $request) => $this->service->analyze((int) $request->get_url_params()['id'], $request['model'], $request['image_model']), $r),
        ]);
        foreach (['generate' => 'start', 'advance' => 'advance', 'save' => 'save'] as $route => $method) {
            register_rest_route(self::ROUTE, $base . '/' . $route, [
                'methods' => 'POST', 'permission_callback' => [$this, 'permission'],
                'callback' => fn(WP_REST_Request $r) => \CortAIStudio\Diagnostics::run(function (WP_REST_Request $request) use ($method) {
                    if (strlen($request->get_body()) > 100000) return new WP_Error('cort_ai_request_size', __('Reduce the SEO request size and try again.', 'cort-ai-studio'), ['status' => 413]);
                    $body = $request->get_json_params();
                    if (!is_array($body)) return Fields::error('input', __('Send the request as a JSON object.', 'cort-ai-studio'));
                    $id = (int) $request->get_url_params()['id'];
                    return $method === 'advance' ? $this->service->advance($id, $body['job'] ?? null, $body) : $this->service->$method($id, $body);
                }, $r),
            ]);
        }
    }

    public function permission(WP_REST_Request $request): bool|WP_Error
    {
        if (!Plugin::can_write()) return Fields::error('permission', __('You cannot access AI SEO Optimizer.', 'cort-ai-studio'), 403);
        if (!wp_verify_nonce($request->get_header('X-WP-Nonce'), 'wp_rest')) {
            return Fields::error('nonce', __('Reload AI SEO Optimizer to renew the WordPress session.', 'cort-ai-studio'), 403);
        }
        $id = (int) ($request->get_url_params()['id'] ?? 0);
        if (!$id) return true;
        $post = $this->service->post($id);
        return is_wp_error($post) ? $post : true;
    }

    public function posts(WP_REST_Request $request): array
    {
        $page = max(1, min(50000, (int) $request['page']));
        $query = new WP_Query(['post_type' => ['page', 'post'], 'post_status' => Fields::STATUSES, 'posts_per_page' => 30,
            'paged' => $page, 's' => Text::field($request['search'], 100), 'orderby' => ['modified' => 'DESC', 'ID' => 'DESC'],
            'ignore_sticky_posts' => true, 'update_post_term_cache' => false, 'meta_query' => [
                ['key' => '_cort_ai_pb_preview', 'compare' => 'NOT EXISTS'],
            ],
        ]);
        $items = [];
        foreach ($query->posts as $post) {
            if (is_wp_error($this->service->post($post->ID))) continue;
            $type = get_post_type_object($post->post_type);
            $status = get_post_status_object($post->post_status);
            $items[] = ['id' => $post->ID, 'title' => Text::plain($post->post_title, 160),
                'type' => $type->labels->singular_name ?? $post->post_type, 'status' => $status->label ?? $post->post_status];
        }
        return ['items' => $items, 'page' => $page, 'more' => $page < $query->max_num_pages && $page < 50000];
    }
}
