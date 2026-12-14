<?php
namespace CortAIStudio\SeoOptimizer;

use Throwable;
use WP_Error;

defined('ABSPATH') || exit;

final class Changes
{
    public const ALT_META = '_wp_attachment_image_alt';
    public const BACKUP_PREFIX = '_cort_ai_seo_backup_';

    public function __construct(private Analyzer $analyzer) {}

    public static function saved_count(?int $user): ?int
    {
        global $wpdb;
        $sql = "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key LIKE %s";
        $args = [$wpdb->esc_like(self::BACKUP_PREFIX) . '%'];
        if ($user !== null) {
            // The backup begins with its timestamp and approving user, before any user-authored values.
            $sql .= ' AND meta_value REGEXP %s';
            $args[] = '^a:[0-9]+:[{]s:2:"at";i:[0-9]+;s:4:"user";i:' . $user . ';';
        }
        $count = $wpdb->get_var($wpdb->prepare($sql, $args));
        return is_numeric($count) ? (int) $count : null;
    }

    public function apply(int $id, array $input): array|WP_Error
    {
        if (($input['approved'] ?? null) !== true) return Fields::error('approval', __('Approve the selected changes before saving.', 'cort-ai-studio'));
        $current = $this->analyzer->read($id);
        if (is_wp_error($current)) return $current;
        $plan = $this->plan($current, $input);
        if (is_wp_error($plan)) return $plan;

        $ids = array_unique(array_merge([$id], array_keys($plan['attachments'])));
        sort($ids, SORT_NUMERIC);
        $saved = $this->transaction($ids, function () use ($id, $input): array|WP_Error {
            $locked = $this->analyzer->read($id);
            if (is_wp_error($locked)) return $locked;
            $changes = $this->plan($locked, $input);
            if (is_wp_error($changes)) return $changes;
            foreach (array_merge([$id], array_keys($changes['attachments'])) as $target) {
                $lock = explode(':', (string) get_post_meta($target, '_edit_lock', true));
                if ((int) ($lock[1] ?? 0) !== get_current_user_id() && (int) $lock[0] > time() - (int) apply_filters('wp_check_post_lock_window', 150)) {
                    return Fields::error('locked', __('Another user is editing the document or a selected attachment. Analyze it again before saving.', 'cort-ai-studio'), 409);
                }
            }
            return $this->write($locked, $changes);
        });
        if (is_wp_error($saved)) return $saved;
        // Discard the generated widget HTML for this document after a successful image change.
        if ($current['editor'] === 'elementor' && $saved['images']) delete_post_meta($id, '_elementor_element_cache');
        $after = $this->analyzer->read($id);
        if (is_wp_error($after)) return $after;
        $saved['analysis'] = $after;
        return $saved;
    }

    private function plan(array $current, array $input): array|WP_Error
    {
        if (!is_string($input['revision'] ?? null) || !hash_equals($current['revision'], $input['revision'])) return $this->conflict();
        $seo = $input['seo'] ?? [];
        $images = $input['images'] ?? [];
        if (!is_array($seo) || array_diff_key($seo, Fields::LIMITS) || !is_array($images) || !array_is_list($images) || count($images) > 100) {
            return Fields::error('fields', __('The selected changes are invalid. Select up to 100 images per save.', 'cort-ai-studio'));
        }
        $available = array_column($current['images'], null, 'id');
        $plan = ['seo' => [], 'placements' => [], 'attachments' => [], 'images' => []];
        foreach ($seo as $field => $value) {
            $value = Fields::text($value, Fields::LIMITS[$field]);
            if ($value === null || $value === '') return Fields::error('length', __('Enter a value within the displayed character limit for each selected SEO field.', 'cort-ai-studio'));
            $plan['seo'][$field] = $value;
        }
        foreach ($images as $row) {
            if (!is_array($row) || !is_string($row['id'] ?? null) || !is_string($row['scope'] ?? null) || !is_bool($row['decorative'] ?? null)
                || isset($plan['images'][$row['id']])) return Fields::error('image', __('One or more selected images are invalid.', 'cort-ai-studio'));
            $image = $available[$row['id']] ?? null;
            if (!$image || !is_string($row['version'] ?? null) || !hash_equals($image['version'], $row['version'])) return $this->conflict();
            $scope = $row['scope'];
            if (!in_array($scope, $image['scopes'], true)) return Fields::error('scope', __('The selected image cannot be saved with that scope.', 'cort-ai-studio'), 403);
            $alt = Fields::text($row['alt'] ?? null, Fields::ALT_LIMIT);
            $decorative = $row['decorative'];
            if ($alt === null || ($decorative ? ($alt !== '' || $scope !== 'placement') : $alt === '')) {
                return Fields::error('alt', __('Enter a descriptive alternative, or explicitly mark the placement as decorative.', 'cort-ai-studio'));
            }
            if ($scope === 'attachment' && ($input['confirm_shared'] ?? null) !== true) {
                return Fields::error('shared', __('Confirm that Media Library changes can affect other uses of the selected files.', 'cort-ai-studio'));
            }
            $existing = $scope === 'attachment' ? $image['attachment_alt'] : $image['alt'];
            if ($existing !== '' && $existing !== $alt && ($row['replace_existing'] ?? null) !== true) {
                return Fields::error('replace_alt', __('Authorize replacing the existing alt text for each selected image before saving.', 'cort-ai-studio'));
            }
            if ($scope === 'attachment') {
                $attachment = $image['attachment_id'];
                if (isset($plan['attachments'][$attachment]) && $plan['attachments'][$attachment] !== $alt) {
                    return Fields::error('attachment', __('Use one shared alt value for each Media Library file.', 'cort-ai-studio'));
                }
                $plan['attachments'][$attachment] = $alt;
            } else {
                $plan['placements'][$image['placement']] = ['alt' => $alt, 'decorative' => $decorative,
                    'attachment_id' => $image['attachment_id'], 'url' => $image['url']];
            }
            $plan['images'][$image['id']] = ['id' => $image['id'], 'scope' => $scope, 'alt' => $alt];
        }
        return $plan['seo'] || $images ? $plan : Fields::error('empty', __('Select at least one change to save.', 'cort-ai-studio'));
    }

    private function write(array $current, array $plan): array|WP_Error
    {
        $id = $current['id'];
        $writes = [];
        foreach ($plan['seo'] as $field => $value) {
            $writes[$id][$current['seo']['keys'][$field]] = $value;
        }
        if ($plan['placements']) {
            $writes[$id][Placements::META] = array_replace(Placements::read($id), $plan['placements']);
        }
        foreach ($plan['attachments'] as $attachment => $alt) $writes[$attachment][self::ALT_META] = $alt;

        $previous = [];
        foreach ($writes as $target => $fields) {
            foreach ($fields as $key => $value) {
                $raw = get_post_meta($target, $key, false);
                if ($raw === [$value]) {
                    unset($writes[$target][$key]);
                } else {
                    $previous[$target][$key] = $raw;
                }
            }
        }
        $backup = '';
        if ($previous) {
            $backup = wp_generate_uuid4();
            $before = ['at' => time(), 'user' => get_current_user_id(), 'provider' => $current['seo']['provider'], 'values' => $previous];
            if (!add_post_meta($id, self::BACKUP_PREFIX . $backup, wp_slash($before), true)) {
                return Fields::error('backup', __('WordPress could not save a backup of the selected values.', 'cort-ai-studio'), 500);
            }
            foreach ($writes as $target => $fields) {
                foreach ($fields as $key => $value) {
                    update_post_meta($target, $key, wp_slash($value));
                    wp_cache_delete($target, 'post_meta');
                    $stored = get_post_meta($target, $key, false);
                    if (!$stored || array_unique(array_map('maybe_serialize', $stored)) !== [maybe_serialize($value)]) {
                        return Fields::error('verify', __('WordPress could not verify a saved value. The changes were rolled back.', 'cort-ai-studio'), 500);
                    }
                }
            }
        }
        $duplicate = isset($plan['seo']['title']) && Fields::duplicate($id, $current['seo']['keys']['title'], $plan['seo']['title']);
        return ['backup' => $backup, 'seo' => $plan['seo'], 'images' => array_values($plan['images']), 'duplicate' => $duplicate];
    }

    private function transaction(array $ids, callable $save): array|WP_Error
    {
        global $wpdb;
        foreach ([$wpdb->posts, $wpdb->postmeta] as $table) {
            $info = $wpdb->get_row($wpdb->prepare('SHOW TABLE STATUS LIKE %s', $wpdb->esc_like($table)), ARRAY_A);
            if (strtolower($info['Engine'] ?? '') !== 'innodb') {
                return Fields::error('database', __('Safe SEO saves require InnoDB for WordPress posts and post metadata.', 'cort-ai-studio'), 503);
            }
        }
        if ($wpdb->query('START TRANSACTION') === false) return $this->database_error();
        try {
            foreach ($ids as $target) {
                $locked = $wpdb->get_var($wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE ID = %d FOR UPDATE", $target));
                if (!$locked || $wpdb->last_error !== '') throw new \RuntimeException('post_lock');
                $wpdb->get_col($wpdb->prepare("SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id = %d FOR UPDATE", $target));
                if ($wpdb->last_error !== '') throw new \RuntimeException('meta_lock');
                clean_post_cache($target);
            }
            $result = $save();
            if (is_wp_error($result)) {
                $wpdb->query('ROLLBACK');
            } elseif ($wpdb->query('COMMIT') === false) {
                throw new \RuntimeException('commit');
            }
        } catch (Throwable $error) {
            $wpdb->query('ROLLBACK');
            error_log('Cort AI SEO Optimizer: metadata transaction failed (' . get_class($error) . ').');
            $result = $this->database_error();
        }
        foreach ($ids as $target) clean_post_cache($target);
        return $result;
    }

    private function conflict(): WP_Error
    {
        return Fields::error('conflict', __('The document or an image changed after analysis. Analyze it again to review the latest values.', 'cort-ai-studio'), 409);
    }

    private function database_error(): WP_Error
    {
        return Fields::error('transaction', __('WordPress could not confirm the metadata save. Analyze the document again before retrying.', 'cort-ai-studio'), 503);
    }
}
