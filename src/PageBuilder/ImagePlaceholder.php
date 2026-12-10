<?php
namespace CortAIStudio\PageBuilder;

defined('ABSPATH') || exit;

final class ImagePlaceholder
{
    // The value saved by the classic Elementor media control when an image is removed.
    public const EMPTY_MEDIA = ['url' => '', 'id' => ''];
    public const CSS_CLASS = 'cort-ai-image-slot';

    public static function settings(string $subject, string $treatment = 'landscape'): array
    {
        return [
            '_title' => $subject === '' ? __('Image', 'cort-ai-studio') : sprintf(__('Image · %s', 'cort-ai-studio'), $subject),
            '_css_classes' => self::CSS_CLASS . ' ' . self::CSS_CLASS . '-' . $treatment,
        ];
    }

    public static function keep_wrapper(bool $render, \Elementor\Widget_Base $widget): bool
    {
        if ($render || $widget->get_name() !== 'image') return $render;

        $settings = $widget->get_data('settings');
        return is_array($settings) && self::is_pending($settings);
    }

    private static function is_pending(array $settings): bool
    {
        $classes = $settings['_css_classes'] ?? '';
        return is_string($classes) && in_array(self::CSS_CLASS, preg_split('/\s+/', $classes) ?: [], true)
            && isset($settings['image']['url']) && $settings['image']['url'] === '' && empty($settings['image']['id'])
            && empty($settings['__dynamic__']['image']);
    }

    public static function summarize(array $sections): array
    {
        $count = 0;
        $locations = [];
        foreach ($sections as $section) {
            $pending = self::count_widgets($section);
            if (!$pending) continue;

            $count += $pending;
            $locations[] = ['name' => $section['settings']['_title'], 'count' => $pending];
        }
        return ['count' => $count, 'sections' => $locations];
    }

    private static function count_widgets(array $node): int
    {
        $count = ($node['widgetType'] ?? '') === 'image' && self::is_pending($node['settings']) ? 1 : 0;
        foreach ($node['elements'] as $child) $count += self::count_widgets($child);
        return $count;
    }
}
