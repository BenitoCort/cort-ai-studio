<?php
namespace CortAIStudio;

defined('ABSPATH') || exit;

final class VisualHistory
{
    private const META = '_cort_ai_studio_visual';
    private const CANDIDATE_LIMIT = 60;
    private const REFERENCE_LIMIT = 4;
    private const LEGACY_SLUG = '^cort-ai-([a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12})-(featured|content-[12])$';

    public static function record(int $attachment, int $post, string $slot, string $topic, array $plan): bool
    {
        if (empty($plan['generation_prompt']) || metadata_exists('post', $attachment, self::META)) {
            return true;
        }

        $record = [
            'attachment_id' => $attachment,
            'post_id' => $post,
            'article_topic' => $topic,
            'image_role' => $slot === 'featured' ? 'featured' : 'content',
            'slot' => $slot,
            'section' => $slot === 'featured' ? '' : ($plan['focus'] ?? ''),
            'prompt' => $plan['generation_prompt'],
            'scene' => $plan['scene'] ?? $plan['prompt'],
            'visual' => $plan['visual'] ?? [],
            'description' => $plan['alt'],
            'generated_at' => get_post_time(DATE_ATOM, true, $attachment),
        ];

        return (bool) add_post_meta($attachment, self::META, wp_slash($record), true) || metadata_exists('post', $attachment, self::META);
    }

    public static function recent(array $options, array $profile): array
    {
        global $wpdb;

        // WordPress supplies the current site's tables, including after switch_to_blog().
        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT attachment.ID FROM {$wpdb->posts} attachment
             WHERE attachment.post_type = 'attachment' AND attachment.post_status = 'inherit' AND attachment.post_mime_type = 'image/jpeg'
               AND (EXISTS (SELECT 1 FROM {$wpdb->postmeta} history WHERE history.post_id = attachment.ID AND history.meta_key = %s)
                    OR (attachment.post_name LIKE %s AND attachment.post_name REGEXP %s))
             ORDER BY attachment.post_date DESC, attachment.ID DESC LIMIT %d",
            self::META, $wpdb->esc_like('cort-ai-') . '%', self::LEGACY_SLUG, self::CANDIDATE_LIMIT
        ));
        if (!$ids) return [];
        update_meta_cache('post', $ids);

        $brief = VisualSimilarity::terms($options['topic'] . ' ' . $options['keyword']);
        $business = VisualSimilarity::terms(($profile['main_services'] ?? '') . ' ' . ($profile['business_description'] ?? ''));
        $related = [];
        foreach ($ids as $id) {
            $attachment = get_post((int) $id);
            if (!$attachment) continue;
            $record = get_post_meta($attachment->ID, self::META, true);
            $post_id = is_array($record) ? (int) ($record['post_id'] ?? 0) : (int) $attachment->post_parent;
            if (!$post_id) continue;
            $post = get_post($post_id);
            if (!$post || $post->post_type !== 'post' || $post->post_status === 'trash' || $post->post_password !== '' ||
                !current_user_can('read_post', $post->ID)) {
                continue;
            }
            $record = is_array($record) ? $record : self::legacy($attachment, $post);
            if (!$record) continue;

            $topic = VisualSimilarity::terms($record['article_topic']);
            $scene = VisualSimilarity::terms($record['scene']);
            $score = 3 * count(array_intersect($brief, $topic)) + 2 * count(array_intersect($brief, $scene)) +
                min(2, count(array_intersect($business, array_merge($topic, $scene))));
            if ($score > 0) {
                $featured = !empty($options['featured']) && $record['image_role'] === 'featured';
                $related[] = ['rank' => [$score, $featured], 'record' => $record];
            }
        }

        // Keep a comparable featured image visible even when its content images were saved later.
        usort($related, static fn(array $a, array $b): int => $b['rank'] <=> $a['rank']);
        $selected = [];
        $per_post = [];
        foreach ($related as ['record' => $record]) {
            $post_id = $record['post_id'];
            if (($per_post[$post_id] ?? 0) >= 2) continue;
            $selected[] = $record;
            $per_post[$post_id] = ($per_post[$post_id] ?? 0) + 1;
            if (count($selected) === self::REFERENCE_LIMIT) break;
        }
        return $selected;
    }

    public static function for_prompt(array $records): array
    {
        $compact = [];
        foreach (array_slice($records, 0, self::REFERENCE_LIMIT) as $record) {
            $visual = $record['visual'] ?? [];
            $parts = [];
            foreach (['subject', 'activity', 'environment', 'angle', 'framing', 'composition', 'archetype'] as $field) {
                if (isset($visual[$field])) $parts[] = Text::cut($visual[$field], 26);
            }
            if (isset($visual['people'])) $parts[] = $visual['people'] . ' people';
            if (!empty($visual['elements'])) $parts[] = Text::cut(implode(', ', $visual['elements']), 32);
            $compact[] = [
                'topic' => Text::cut($record['article_topic'], 48),
                'scene' => $parts ? implode(' / ', $parts) : Text::cut($record['description'], 155),
            ];
        }
        return $compact;
    }

    private static function legacy(\WP_Post $attachment, \WP_Post $post): ?array
    {
        if (!preg_match('/' . self::LEGACY_SLUG . '/D', $attachment->post_name, $matches) ||
            !Drafts::was_generated_for($post->ID, $matches[1])) {
            return null;
        }

        $description = Text::plain(get_post_meta($attachment->ID, '_wp_attachment_image_alt', true), 180);
        $title = Text::plain($attachment->post_title, 140);
        if ($description === '' && $title === '') return null;

        return [
            'attachment_id' => $attachment->ID,
            'post_id' => $post->ID,
            'article_topic' => Text::plain($post->post_title, 180),
            'image_role' => $matches[2] === 'featured' ? 'featured' : 'content',
            'slot' => str_replace('-', '_', $matches[2]),
            'scene' => $description ?: $title,
            'description' => $description ?: $title,
            'generated_at' => get_post_time(DATE_ATOM, true, $attachment),
        ];
    }
}
