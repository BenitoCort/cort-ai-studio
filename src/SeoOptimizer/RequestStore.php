<?php
namespace CortAIStudio\SeoOptimizer;

use CortAIStudio\Usage;
use WP_Error;

defined('ABSPATH') || exit;

/** A non-autoloaded record per document. Compare-and-swap prevents duplicate dispatch and usage. */
final class RequestStore
{
    public function read(int $post): array|WP_Error
    {
        global $wpdb;
        $raw = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $this->name($post)));
        if ($wpdb->last_error !== '') return $this->error();
        $state = is_string($raw) ? json_decode($raw, true, 24) : ['job' => null, 'cache' => [], 'usage' => Usage::empty()];
        if (!is_array($state) || !is_array($state['cache'] ?? null) || !is_array($state['usage'] ?? null)) return $this->error();
        return ['raw' => $raw, 'state' => $state];
    }

    public function replace(int $post, ?string $before, array $state): string|false|WP_Error
    {
        global $wpdb;
        $raw = wp_json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($raw)) return $this->error();
        if ($before === null) {
            $changed = $wpdb->query($wpdb->prepare(
                "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
                $this->name($post), $raw
            ));
        } else {
            $changed = $wpdb->query($wpdb->prepare(
                "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND BINARY option_value = %s",
                $raw, $this->name($post), $before
            ));
        }
        return $changed === false ? $this->error() : ($changed === 1 ? $raw : false);
    }

    public function remove(int $post): void
    {
        delete_option($this->name($post));
    }

    private function name(int $post): string
    {
        return 'cort_ai_seo_request_' . $post;
    }

    private function error(): WP_Error
    {
        return Fields::error('storage', __('The database could not read or store the SEO generation. Try again after checking the site database.', 'cort-ai-studio'), 503);
    }
}
