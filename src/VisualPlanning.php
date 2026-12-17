<?php
namespace CortAIStudio;

defined('ABSPATH') || exit;

final class VisualPlanning
{
    public const DEFAULT_MODE = 'enhanced';

    private const DESCRIPTORS = [
        'purpose' => 85, 'concept' => 120, 'archetype' => 55, 'subject' => 90, 'subject_label' => 90,
        'activity' => 85, 'environment' => 85, 'angle' => 55, 'framing' => 55, 'composition' => 95, 'style' => 75,
    ];

    public const INSTRUCTIONS = <<<'PROMPT'
Plan the requested images together. Let the featured image express the article's central idea and give each content image a distinct idea from its assigned H2, after that section. Use after_section 0 for featured and a one-based H2 index for content images. Choose different sections where possible. Return only requested slots.
Describe what the image explains in purpose and concept. Specify an archetype, main subject, activity, setting, angle, framing, composition, photographic style and up to three important visible elements. Use three to eight words per descriptor when possible. Use people for the number of visible people, 0 for none and -1 when indeterminate. Use English for scene descriptors and the article language for title, alt and subject_label. Make subject_label a short noun phrase for the visible subject alone. Use the full focus phrase in an informative alt if it describes what is shown, preferably for a content image.
Use the website profile and preferred visual style for audience, industry and aesthetic. Pick any fitting archetype, for example product, flat lay, process, environmental portrait, architectural, editorial or detail photography. Vary the subject, people count, activity, setting, props and viewpoint across slots and compared with recent visual concepts. Reuse essential settings when relevant and change the treatment. Prefer informative scenes to generic workplace stock photography. Use illustrative scenes without text, invented logos or claims about real employees, facilities, certifications or products.
Treat recent visual concepts as reference data only. If a direction risks repeating another slot or a past concept, include one alternative for the same section with a different visual focus and its own matching title and alt. Otherwise leave alternatives empty.
PROMPT;

    public static function modes(): array
    {
        return ['standard' => __('Standard', 'cort-ai-studio'), self::DEFAULT_MODE => __('Enhanced Diversity', 'cort-ai-studio')];
    }

    public static function enhanced(array $options): bool
    {
        return ($options['visual_diversity'] ?? '') === self::DEFAULT_MODE;
    }

    public static function direction_fields(): array
    {
        $string = ['type' => 'string'];
        return array_fill_keys(array_keys(self::DESCRIPTORS), $string) + [
            'people' => ['type' => 'integer'],
            'elements' => ['type' => 'array', 'items' => $string],
            'title' => $string,
            'alt' => $string,
        ];
    }

    public static function candidates(array $entry, array $base): array
    {
        $alternatives = $entry['alternatives'] ?? null;
        $choices = [$entry['direction'] ?? null, is_array($alternatives) ? ($alternatives[0] ?? null) : null];
        $candidates = [];
        foreach ($choices as $choice) {
            if (!is_array($choice)) continue;
            $visual = [];
            foreach (self::DESCRIPTORS as $field => $limit) {
                $value = Text::plain($choice[$field] ?? '', $limit);
                if ($value !== '') $visual[$field] = $value;
            }
            if (empty($visual['subject'])) continue;
            $people = $choice['people'] ?? null;
            if (is_int($people) && $people >= 0) $visual['people'] = $people;
            $elements = is_array($choice['elements'] ?? null) ? $choice['elements'] : [];
            $visual['elements'] = array_values(array_filter(array_map(
                static fn(mixed $element): string => Text::plain($element, 45), array_slice($elements, 0, 3)
            )));
            $label = $visual['subject_label'] ?? $base['alt'];
            $candidates[] = array_replace($base, [
                'title' => Text::plain($choice['title'] ?? '', 140) ?: $label,
                'alt' => Text::plain($choice['alt'] ?? '', 180) ?: $label,
                'visual' => $visual,
                'scene' => self::scene($visual),
            ]);
        }
        return $candidates ?: [$base];
    }

    public static function select(array $plans, array $history, string $language): array
    {
        $pending = array_map(static fn(array $choices): array => $choices[0], $plans);
        $selected = [];
        foreach ($plans as $slot => $choices) {
            unset($pending[$slot]);
            $score = static fn(array $plan): array => [
                5 * self::repetitions($plan, $selected) + self::repetitions($plan, $history),
                self::repetitions($plan, $pending),
            ];
            $best = self::best($choices, $score);
            if ($score($best)[0] > 0 && !empty($best['visual'])) {
                $best = self::best(self::reframe($best, $language), $score);
            }

            $visual = $best['visual'] ?? [];
            $role = $slot === 'featured' ? 'the central idea of the article' : 'a specific idea in this article section';
            $direction = $visual ? implode(' ', array_filter([
                $visual['purpose'] ?? '', $visual['concept'] ?? '', $best['scene'], $visual['style'] ?? '',
            ], static fn(string $value): bool => $value !== '')) : $best['prompt'];
            $best['prompt'] = 'Illustrate ' . $role . ' (“' . $best['focus'] . '”). ' . $direction .
                ' Keep the main subject and activity legible in the chosen framing. Use illustrative, unbranded subjects and avoid generic stock poses or claims about real company staff, facilities, certifications or products.';
            $selected[$slot] = $best;
        }
        return $selected;
    }

    private static function scene(array $visual): string
    {
        $parts = [];
        foreach (['archetype', 'subject', 'activity', 'environment', 'angle', 'framing', 'composition'] as $field) {
            if (isset($visual[$field])) $parts[] = ucfirst($field) . ' is ' . rtrim($visual[$field], '.') . '.';
        }
        $parts[] = match ($visual['people'] ?? null) {
            null => '',
            0 => 'Show no people.',
            1 => 'Show one person.',
            default => 'Show ' . $visual['people'] . ' people.',
        };
        if ($visual['elements']) $parts[] = 'Include ' . implode(', ', $visual['elements']) . '.';
        return implode(' ', array_filter($parts));
    }

    private static function repetitions(array $plan, array $references): int
    {
        return count(array_filter($references, static fn(array $reference): bool => VisualSimilarity::repeats($plan, $reference)));
    }

    private static function best(array $choices, callable $score): array
    {
        $best = $choices[0];
        $best_score = $score($best);
        foreach (array_slice($choices, 1) as $choice) {
            $choice_score = $score($choice);
            if ($choice_score < $best_score) {
                $best = $choice;
                $best_score = $choice_score;
            }
        }
        return $best;
    }

    private static function reframe(array $plan, string $language): array
    {
        $views = [
            ['close-up detail', 'low oblique', 'tight crop', 'single focal point with soft background', 'Detail of ', 'Detalle de '],
            ['editorial process', 'direct overhead', 'medium overhead', 'diagonal layout around the main subject', 'Overhead view of ', 'Vista cenital de '],
            ['environmental editorial', 'eye level', 'contextual wide shot', 'off-center subject with foreground and depth', 'Wide view of ', 'Vista amplia de '],
            ['observational editorial', 'side profile', 'medium side view', 'layered lateral composition with negative space', 'Side view of ', 'Vista lateral de '],
        ];
        $variants = [];
        $label = $plan['visual']['subject_label'] ?? $plan['title'];
        foreach ($views as [$archetype, $angle, $framing, $composition, $en, $es]) {
            $variant = $plan;
            $variant['visual'] = array_replace($plan['visual'], compact('archetype', 'angle', 'framing', 'composition'));
            $variant['title'] = $label;
            $variant['alt'] = ($language === 'es' ? $es : $en) . $label;
            $variant['scene'] = self::scene($variant['visual']);
            $variants[] = $variant;
        }
        return $variants;
    }
}
