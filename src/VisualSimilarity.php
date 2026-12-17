<?php
namespace CortAIStudio;

defined('ABSPATH') || exit;

final class VisualSimilarity
{
    private const ALIASES = [
        '/\b(?:top down|bird s eye|birds eye|from (?:directly )?above|cenital)\b/u' => 'overhead',
        '/\b(?:close up|tight crop|tight shot|primer plano|macro)\b/u' => 'closeup',
        '/\b(?:wide angle|wide shot|establishing shot|plano general)\b/u' => 'wide',
        '/\b(?:three quarter|3 4 view|tres cuartos)\b/u' => 'oblique',
        '/\b(?:eye level|at eye height|a la altura de los ojos)\b/u' => 'eyelevel',
        '/\b(?:stock room|stockroom|storage (?:area|room)|almacen|bodega)\b/u' => 'warehouse',
        '/\b(?:stock|merchandise|existencias|mercancia)\b/u' => 'inventory',
        '/\b(?:employee|associate|staff member|empleado|trabajador)s?\b/u' => 'worker',
        '/\b(?:checks?|checking|counts?|counting|tallying|cuenta|contando|revisa|revisando)\b/u' => 'check',
        '/\b(?:checklist|clip board|portapapeles)s?\b/u' => 'clipboard',
        '/\b(?:centred|centered|central|centrad[oa])\b/u' => 'center',
        '/\b(?:fulfilment|cumplimiento logistico)\b/u' => 'fulfillment',
    ];
    private const COMMON = 'a an and as at be by for from in is of on one or the to two using with '
        . 'al con de del el en la las los o para por un una y '
        . 'article blog editorial photo photograph photography photographic realistic original professional '
        . 'format visual scene image view depicting showing illustrate guide tip benefit solution service';
    private const WEIGHTS = [
        'subject' => .25, 'activity' => .20, 'environment' => .14, 'elements' => .10,
        'angle' => .07, 'framing' => .07, 'composition' => .08, 'archetype' => .06, 'people' => .03,
    ];

    public static function terms(string $description): array
    {
        $description = remove_accents($description, 'en_US');
        $description = function_exists('mb_strtolower') ? mb_strtolower($description, 'UTF-8') : strtolower($description);
        $description = preg_replace('/[^\pL\pN]+/u', ' ', $description) ?? '';
        $description = preg_replace(array_keys(self::ALIASES), array_values(self::ALIASES), $description) ?? '';
        $terms = explode(' ', trim($description));
        // Keep the original word unless a common English plural ending can be removed.
        $terms = preg_replace(['/([cs]h|ss|x)es$/u', '/(?<=[a-rt-z]{3})s$/u'], ['$1', ''], $terms) ?? [];
        return array_values(array_unique(array_diff($terms, explode(' ', self::COMMON . ' '))));
    }

    public static function repeats(array $plan, array $reference): bool
    {
        $left = $plan['visual'] ?? [];
        $right = $reference['visual'] ?? [];
        $similar_text = self::similar_text($plan['scene'] ?? $plan['prompt'] ?? '', $reference['scene'] ?? $reference['prompt'] ?? '');
        if (empty($left['subject']) || empty($right['subject'])) {
            return $similar_text || self::similar_text($plan['alt'] ?? $plan['description'] ?? '', $reference['description'] ?? $reference['alt'] ?? '');
        }

        $matches = [];
        $score = 0.0;
        foreach (self::WEIGHTS as $field => $weight) {
            $a = $left[$field] ?? '';
            $b = $right[$field] ?? '';
            $match = match ($field) {
                'people' => (float) ($a !== '' && $a === $b),
                'elements' => self::overlap(self::terms(implode(' ', $a ?: [])), self::terms(implode(' ', $b ?: []))),
                default => self::overlap(self::terms($a), self::terms($b)),
            };
            $matches[$field] = $match;
            $score += $match * $weight;
        }

        $scene_matches = 0;
        foreach (['subject', 'activity', 'environment', 'elements'] as $field) {
            $scene_matches += (int) ($matches[$field] >= .55);
        }
        $same_view = max($matches['angle'], $matches['framing'], $matches['composition']) >= .65;
        return $scene_matches >= 2 && ($score >= .74 || ($similar_text && $same_view));
    }

    private static function overlap(array $a, array $b): float
    {
        return $a && $b ? 2 * count(array_intersect($a, $b)) / (count($a) + count($b)) : 0.0;
    }

    private static function similar_text(string $a, string $b): bool
    {
        $left = self::terms($a);
        $right = self::terms($b);
        $overlap = self::overlap($left, $right);
        return count($left) >= 2 && ($overlap === 1.0 || (count(array_intersect($left, $right)) >= 3 && $overlap >= .78));
    }
}
