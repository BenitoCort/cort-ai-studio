<?php
namespace CortAIStudio\SeoOptimizer;

use CortAIStudio\ArticleSeo;
use CortAIStudio\Drafts;
use CortAIStudio\Text;
use WP_Error;

defined('ABSPATH') || exit;

final class Fields
{
    public const LIMITS = ['title' => ArticleSeo::TITLE_LIMIT, 'description' => 150];
    public const ALT_LIMIT = 125;
    public const STATUSES = ['publish', 'draft', 'pending', 'private', 'future'];

    private const KEYS = [
        'rank_math' => ['title' => 'rank_math_title', 'description' => 'rank_math_description', 'keyword' => 'rank_math_focus_keyword'],
        'yoast' => ['title' => '_yoast_wpseo_title', 'description' => '_yoast_wpseo_metadesc', 'keyword' => '_yoast_wpseo_focuskw'],
        'local' => ['title' => '_cort_ai_studio_seo_title', 'description' => '_cort_ai_studio_seo_description'],
    ];

    public static function read(int $post): array
    {
        $rank_math = Drafts::rank_math_active();
        $yoast = defined('WPSEO_VERSION') || class_exists('WPSEO_Meta');
        $provider = $rank_math ? 'rank_math' : ($yoast ? 'yoast' : 'local');
        $values = [];
        $keys = self::KEYS[$provider];
        foreach ($keys as $field => $key) $values[$field] = get_post_meta($post, $key, false);
        $keyword = Text::plain($values['keyword'][0] ?? '', 100);
        if ($provider === 'rank_math') $keyword = trim(explode(',', $keyword, 2)[0]);
        return [
            'provider' => $provider, 'both_active' => $rank_math && $yoast, 'keys' => $keys, 'raw' => $values,
            'title' => Text::field($values['title'][0] ?? '', 600),
            'description' => Text::field($values['description'][0] ?? '', 1200), 'keyword' => $keyword,
        ];
    }

    public static function duplicate(int $post, string $key, string $title): bool
    {
        $query = ['post_type' => ['page', 'post'], 'post_status' => 'publish', 'has_password' => false,
            'post__not_in' => [$post], 'numberposts' => 1, 'fields' => 'ids', 'ignore_sticky_posts' => true];
        if (get_posts($query + ['meta_key' => $key, 'meta_value' => $title])) return true;
        return (bool) get_posts($query + ['title' => $title, 'meta_query' => ['relation' => 'OR',
            ['key' => $key, 'compare' => 'NOT EXISTS'], ['key' => $key, 'value' => '']]]);
    }

    public static function text(mixed $value, int $limit): ?string
    {
        if (!is_string($value) || strlen($value) > $limit * 4 + 40 || preg_match('/[\r\n\t\x00-\x1F]/', $value)) return null;
        $clean = Text::plain($value, $limit + 1);
        return Text::cut($clean, $limit) === $clean ? $clean : null;
    }

    public static function error(string $code, string $message, int $status = 400, array $details = []): WP_Error
    {
        return new WP_Error('cort_ai_seo_' . $code, $message, ['status' => $status] + $details);
    }
}
