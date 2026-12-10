<?php
namespace CortAIStudio\PageBuilder;

defined('ABSPATH') || exit;

/** Native design values for the Create Page style profiles. Color and kit font choices come from the brief. */
final class PageStyles
{
    private const PRESETS = [
        'modern' => [
            'brief' => 'Use clean lines, crisp light-to-dark transitions, and one clear accent from the brand. Prefer an asymmetric hero, a two-column editorial introduction, and purposeful image-led service layouts. Use open sections with occasional framed groups.',
            'ranges' => [
                'typography' => ['display' => [58, 70], 'heading' => [34, 42], 'body' => [17, 19]],
                'spacing' => ['section' => [76, 96], 'gap' => [24, 36], 'content_width' => [1140, 1280]],
            ],
            'radius' => 12,
            'button' => 'rounded',
            'tokens' => [
                'heading_font_family' => 'Arial', 'body_font_family' => 'Arial',
                'display_weight' => '700', 'heading_weight' => '700', 'body_weight' => '400',
                'display_tracking' => -1.4, 'heading_tracking' => -.6, 'eyebrow_tracking' => 1.5,
                'display_line_height' => 1.06, 'heading_line_height' => 1.16, 'body_line_height' => 1.6,
                'button_radius' => 8, 'border_weight' => 1, 'shadow_opacity' => .09, 'gradient_mix' => .18,
            ],
        ],
        'classic' => [
            'brief' => 'Use balanced proportions, restrained surface tones, and thin rules. Prefer a balanced introduction, structured service rows, and a benefits list with separators. Reserve a deeper brand tone for the closing action.',
            'ranges' => [
                'typography' => ['display' => [50, 62], 'heading' => [32, 38], 'body' => [17, 19]],
                'spacing' => ['section' => [68, 88], 'gap' => [22, 30], 'content_width' => [1040, 1160]],
            ],
            'radius' => 4,
            'button' => 'square',
            'tokens' => [
                'heading_font_family' => 'Georgia', 'body_font_family' => 'Georgia',
                'display_weight' => '600', 'heading_weight' => '600', 'body_weight' => '400',
                'display_tracking' => -.5, 'heading_tracking' => -.2, 'eyebrow_tracking' => 1.2,
                'display_line_height' => 1.12, 'heading_line_height' => 1.22, 'body_line_height' => 1.67,
                'button_radius' => 0, 'border_weight' => 1, 'shadow_opacity' => .04, 'gradient_mix' => .08,
            ],
        ],
        'elegant' => [
            'brief' => 'Use editorial type, generous spacing, quiet surfaces, and large photographs with deliberate framing. Prefer a photographic hero, split editorial copy, and alternating image features or portrait profiles when supported by the brief. Use fine rules and a restrained accent.',
            'ranges' => [
                'typography' => ['display' => [64, 78], 'heading' => [38, 46], 'body' => [17, 19]],
                'spacing' => ['section' => [96, 118], 'gap' => [32, 44], 'content_width' => [1160, 1300]],
            ],
            'radius' => 6,
            'button' => 'rounded',
            'tokens' => [
                'heading_font_family' => 'Georgia', 'body_font_family' => 'Arial',
                'display_weight' => '400', 'heading_weight' => '500', 'body_weight' => '400',
                'display_tracking' => -1.6, 'heading_tracking' => -.7, 'eyebrow_tracking' => 2.2,
                'display_line_height' => 1.03, 'heading_line_height' => 1.15, 'body_line_height' => 1.7,
                'button_radius' => 3, 'border_weight' => 1, 'shadow_opacity' => .05, 'gradient_mix' => .1,
            ],
        ],
        'minimalist' => [
            'brief' => 'Use large spaces and a limited number of visual accents. Prefer a concise hero, narrow reading columns, open layouts and divider lists. Use one strong image where it adds information. Give the principal action a clear visual emphasis.',
            'ranges' => [
                'typography' => ['display' => [48, 60], 'heading' => [30, 36], 'body' => [16, 18]],
                'spacing' => ['section' => [94, 112], 'gap' => [32, 42], 'content_width' => [1000, 1120]],
            ],
            'radius' => 0,
            'button' => 'pill',
            'tokens' => [
                'heading_font_family' => 'Arial', 'body_font_family' => 'Arial',
                'display_weight' => '500', 'heading_weight' => '500', 'body_weight' => '400',
                'display_tracking' => -1, 'heading_tracking' => -.4, 'eyebrow_tracking' => 1.6,
                'display_line_height' => 1.1, 'heading_line_height' => 1.24, 'body_line_height' => 1.7,
                'button_radius' => 50, 'border_weight' => 1, 'shadow_opacity' => 0, 'gradient_mix' => .08,
            ],
        ],
        'bold' => [
            'brief' => 'Use expressive headline scale, strong brand contrast, and confident shifts in rhythm. Prefer an asymmetric hero or strong cover, wide feature and narrower companion cards, and full-width actions on a contrasting background. Use bold accents selectively.',
            'ranges' => [
                'typography' => ['display' => [68, 80], 'heading' => [40, 48], 'body' => [18, 20]],
                'spacing' => ['section' => [80, 104], 'gap' => [20, 32], 'content_width' => [1200, 1360]],
            ],
            'radius' => 16,
            'button' => 'rounded',
            'tokens' => [
                'heading_font_family' => 'Arial', 'body_font_family' => 'Arial',
                'display_weight' => '800', 'heading_weight' => '800', 'body_weight' => '400',
                'display_tracking' => -2, 'heading_tracking' => -.9, 'eyebrow_tracking' => 1.6,
                'display_line_height' => 1.04, 'heading_line_height' => 1.13, 'body_line_height' => 1.55,
                'button_radius' => 12, 'border_weight' => 2, 'shadow_opacity' => .16, 'gradient_mix' => .24,
            ],
        ],
    ];

    public static function choices(): array
    {
        return [
            'auto' => __('Automatic (choose from brief)', 'cort-ai-studio'),
            'modern' => __('Modern', 'cort-ai-studio'),
            'classic' => __('Classic', 'cort-ai-studio'),
            'elegant' => __('Elegant', 'cort-ai-studio'),
            'minimalist' => __('Minimalist', 'cort-ai-studio'),
            'bold' => __('Bold', 'cort-ai-studio'),
        ];
    }

    public static function description(string $style): string
    {
        return match ($style) {
            'modern' => __('Clean lines, clear contrasts and asymmetric compositions.', 'cort-ai-studio'),
            'classic' => __('Balanced columns, subtle borders and traditional typography.', 'cort-ai-studio'),
            'elegant' => __('Editorial typography, generous spacing and prominent imagery.', 'cort-ai-studio'),
            'minimalist' => __('Open layouts, generous whitespace and focused actions.', 'cort-ai-studio'),
            'bold' => __('Large headings, strong contrasts and varied proportions.', 'cort-ai-studio'),
            default => __('Choose a visual style based on the business, brand and brief.', 'cort-ai-studio'),
        };
    }

    public static function briefs(): array
    {
        return array_map(static fn(array $preset): string => $preset['brief'], self::PRESETS);
    }

    /** Fit the proposed scale and spacing into the selected style while preserving the plan's kit references. */
    public static function apply(array $direction, string $style): array
    {
        $preset = self::PRESETS[$style] ?? null;
        if (!$preset) return $direction;

        foreach ($preset['ranges'] as $group => $fields) {
            foreach ($fields as $field => [$minimum, $maximum]) {
                $direction[$group][$field] = min($maximum, max($minimum, $direction[$group][$field]));
            }
        }
        $direction['spacing']['radius'] = $preset['radius'];
        $direction['button_style'] = $preset['button'];
        $direction['visual_style'] = $style;
        $direction['style_tokens'] = $preset['tokens'];
        return $direction;
    }
}
