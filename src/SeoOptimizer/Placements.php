<?php
namespace CortAIStudio\SeoOptimizer;

use CortAIStudio\PageBuilder\Support;
use WP_HTML_Tag_Processor;

defined('ABSPATH') || exit;

/** Attach an approved alternative to one stable source placement at render time. */
final class Placements
{
    public const META = '_cort_ai_seo_placement_alts';

    public static function block_key(array $block): string
    {
        if (!in_array($block['blockName'] ?? null, [null, 'core/image', 'core/html', 'core/freeform'], true)
            || !empty($block['innerBlocks']) || empty($block['innerHTML'])) return '';
        return 'block_' . Support::hash([$block['blockName'] ?? null, $block['attrs'] ?? [], $block['innerHTML']]);
    }

    public static function widget_key(string $id, array $image): string
    {
        $attachment = is_numeric($image['id'] ?? null) ? (int) $image['id'] : 0;
        $url = is_string($image['url'] ?? null) ? $image['url'] : '';
        return $id === '' ? '' : 'widget_' . Support::hash([$id, $attachment, $url]);
    }

    public static function read(int $post): array
    {
        $value = get_post_meta($post, self::META, true);
        return is_array($value) ? $value : [];
    }

    public static function block(string $html, array $block, \WP_Block $instance): string
    {
        $post = self::frontend_post();
        if (!$post || stripos($html, '<img') === false || (int) get_the_ID() !== $post || !doing_filter('the_content')
            || (int) ($instance->context['postId'] ?? $post) !== $post) return $html;
        $key = self::block_key($block);
        if ($key === '') return $html;
        $saved = self::read($post);
        if (!$saved || !self::unique_block($post, $key)) return $html;
        $tags = new WP_HTML_Tag_Processor($html);
        $index = 0;
        while ($tags->next_tag('IMG')) {
            $placement = $saved[$key . '_' . $index++] ?? null;
            if (!is_array($placement) || !isset($placement['alt'])) continue;
            $src = (string) $tags->get_attribute('src');
            // Match the actual image as well as the block, including rendered image sizes.
            if (self::source_matches($tags, $src, $placement)) $tags->set_attribute('alt', $placement['alt']);
        }
        return $tags->get_updated_html();
    }

    public static function widget(string $html, \Elementor\Widget_Base $widget): string
    {
        if (!in_array($widget->get_name(), ['image', 'image-box'], true) || stripos($html, '<img') === false) return $html;
        $post = self::frontend_post();
        $document = \Elementor\Plugin::$instance->documents->get_current();
        if (!$post || !$document || (int) $document->get_main_id() !== $post) return $html;
        $settings = $widget->get_data('settings');
        if (!is_array($settings['image'] ?? null) || !empty($settings['__dynamic__']['image'])) return $html;
        $key = self::widget_key($widget->get_id(), $settings['image']);
        $placement = self::read($post)[$key] ?? null;
        if (!is_array($placement) || !isset($placement['alt'])) return $html;
        $tags = new WP_HTML_Tag_Processor($html);
        if ($tags->next_tag('IMG') && self::source_matches($tags, (string) $tags->get_attribute('src'), $placement)) {
            $tags->set_attribute('alt', $placement['alt']);
        }
        return $tags->get_updated_html();
    }

    private static function source_matches(WP_HTML_Tag_Processor $tags, string $src, array $placement): bool
    {
        if ($src !== '' && $src === ($placement['url'] ?? '')) return true;
        $id = (int) ($placement['attachment_id'] ?? 0);
        if (!$id) return false;
        $classes = (string) $tags->get_attribute('class');
        if (preg_match('/(?:^|\s)wp-image-' . $id . '(?:\s|$)/D', $classes)) return true;
        foreach (['thumbnail', 'medium', 'medium_large', 'large', 'full'] as $size) {
            if ($src !== '' && wp_get_attachment_image_url($id, $size) === $src) return true;
        }
        return false;
    }

    private static function unique_block(int $post, string $key): bool
    {
        static $posts = [];
        if (!isset($posts[$post])) {
            $blocks = parse_blocks((string) get_post_field('post_content', $post, 'raw'));
            $counts = [];
            while ($blocks) {
                $block = array_pop($blocks);
                $signature = self::block_key($block);
                if ($signature !== '') $counts[$signature] = ($counts[$signature] ?? 0) + 1;
                foreach ($block['innerBlocks'] as $child) $blocks[] = $child;
            }
            $posts[$post] = $counts;
        }
        return ($posts[$post][$key] ?? 0) === 1;
    }

    private static function frontend_post(): int
    {
        return is_singular(['page', 'post']) ? (int) get_queried_object_id() : 0;
    }
}
