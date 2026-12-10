<?php
namespace CortAIStudio\PageBuilder;

use CortAIStudio\Text;
use WP_HTML_Tag_Processor;

defined('ABSPATH') || exit;

/** Supply a page-specific fallback while keeping attachment IDs and responsive native image markup. */
final class ImageAlternative
{
    public static function render(string $html, \Elementor\Widget_Base $widget): string
    {
        $field = match ($widget->get_name()) {
            'image', 'image-box' => 'image',
            'image-carousel' => 'carousel',
            'image-gallery' => 'wp_gallery',
            'gallery' => 'gallery',
            default => '',
        };
        if ($field === '' || $html === '') return $html;
        $images = (array) $widget->get_settings_for_display($field);
        if ($field === 'image') $images = [$images];
        $alternatives = [];
        $urls = [];
        foreach ($images as $image) {
            $id = (int) ($image['id'] ?? 0);
            $fallback = $image['cort_ai_alt'] ?? [];
            if (!$id || $id !== (int) ($fallback['id'] ?? 0) || get_post_meta($id, '_wp_attachment_image_alt', true)) continue;
            $alt = Text::plain($fallback['text'] ?? '', 180);
            if ($alt === '') continue;
            $alternatives[$id] = $alt;
            if (!empty($image['url'])) $urls[$image['url']] = $id;
        }
        if (!$alternatives) return $html;

        $tags = new WP_HTML_Tag_Processor($html);
        while ($tags->next_tag('IMG')) {
            $id = $field === 'image' ? (int) array_key_first($alternatives) : 0;
            if (!$id && preg_match('/(?:^|\s)wp-image-(\d+)(?:\s|$)/', (string) $tags->get_attribute('class'), $match)) $id = (int) $match[1];
            if (!$id) $id = $urls[(string) $tags->get_attribute('src')] ?? 0;
            if (isset($alternatives[$id])) $tags->set_attribute('alt', $alternatives[$id]);
            if ($field === 'image') break;
        }
        return $tags->get_updated_html();
    }
}
