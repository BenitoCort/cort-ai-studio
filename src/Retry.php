<?php
namespace CortAIStudio;

use WP_Error;

defined('ABSPATH') || exit;

final class Retry
{
    private const AUTOMATIC = 3;

    public static function delay(WP_Error $error, int $attempt): ?int
    {
        $data = $error->get_error_data()['diagnostic'] ?? [];
        if (($data['retry'] ?? '') !== 'safe' || $attempt >= self::AUTOMATIC) return null;
        return max((int) ($data['retry_after'] ?? 0), (2 ** ($attempt + 1)) + wp_rand(0, 3));
    }

    public static function header(mixed $value, int $now): ?int
    {
        if (!is_string($value) && !is_int($value)) return null;
        $value = trim((string) $value);
        if (preg_match('/^\d{1,10}$/D', $value)) return (int) $value;
        if (!preg_match('/^[A-Z][a-z]{2}, \d{2} [A-Z][a-z]{2} \d{4} \d{2}:\d{2}:\d{2} GMT$/D', $value)) return null;
        $date = strtotime($value);
        return $date !== false ? max(0, $date - $now) : null;
    }

    public static function schedule(array &$state, WP_Error $error, string $deadline_key = ''): bool
    {
        $attempt = (int) ($state['retry_attempt'] ?? 0);
        $delay = self::delay($error, $attempt);
        if ($delay === null || ($deadline_key !== '' && time() + $delay >= ($state[$deadline_key] ?? 0))) return false;
        $state['retry_attempt'] = $attempt + 1;
        $state['retry_at'] = time() + $delay;
        return true;
    }

    public static function time(array $report): int
    {
        $timestamp = strtotime($report['timestamp'] ?? '');
        return $timestamp === false ? time() : $timestamp + (int) ($report['retry_after'] ?? 0);
    }
}
