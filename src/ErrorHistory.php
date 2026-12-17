<?php
namespace CortAIStudio;

defined('ABSPATH') || exit;

final class ErrorHistory
{
    private const OPTION = 'cort_ai_studio_error_history';
    private const LIMIT = 100;

    public static function recent(): array
    {
        return array_values(self::entries(self::read()));
    }

    public static function record(array $report): void
    {
        self::change(static function (array $entries) use ($report): array {
            if (isset($entries[$report['id']])) return $entries;
            return array_slice([$report['id'] => $report] + $entries, 0, self::LIMIT, true);
        });
    }

    public static function mark(array $ids, string $recovery): void
    {
        if (!$ids) return;
        self::change(static function (array $entries) use ($ids, $recovery): array {
            foreach ($ids as $id) {
                if (isset($entries[$id])) $entries[$id]['recovery'] = $recovery;
            }
            return $entries;
        });
    }

    public static function clear(): bool
    {
        global $wpdb;
        return $wpdb->delete($wpdb->options, ['option_name' => self::OPTION], ['%s']) !== false;
    }

    private static function read(): ?string
    {
        global $wpdb;
        return $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::OPTION));
    }

    private static function entries(?string $raw): array
    {
        $entries = $raw !== null ? json_decode($raw, true, 16) : [];
        return is_array($entries) ? $entries : [];
    }

    private static function change(callable $change): void
    {
        global $wpdb;
        $show = $wpdb->suppress_errors(true);
        try {
            for ($attempt = 0; $attempt < 3; ++$attempt) {
                $raw = self::read();
                if ($wpdb->last_error !== '') return;
                $entries = self::entries($raw);
                $next = $change($entries);
                if ($next === $entries) return;
                $json = wp_json_encode($next);
                if ($json === false) return;
                $updated = $raw === null
                    ? $wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", self::OPTION, $json))
                    : $wpdb->query($wpdb->prepare("UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND BINARY option_value = %s", $json, self::OPTION, $raw));
                if ($updated !== 0) return;
            }
        } catch (\Throwable) {
            // The diagnostic store is separate from the generation checkpoint.
        } finally {
            $wpdb->suppress_errors($show);
        }
    }
}
