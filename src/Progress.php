<?php
namespace CortAIStudio;

use WP_Error;

defined('ABSPATH') || exit;

final class Progress
{
    public static function report(array &$state, WP_Error $error, array $context, string $recovery, ?string $code = null, array $evidence = []): array
    {
        $report = Diagnostics::capture($error, $context, $code, ['recovery' => $recovery] + $evidence);
        $state['diagnostics'][$report['id']] = $report;
        $state['diagnostics'] = array_slice($state['diagnostics'], -16, null, true);
        return $report;
    }

    public static function mark(array &$state, string $stage, string $recovery): void
    {
        $ids = [];
        foreach ($state['diagnostics'] ?? [] as $id => $report) {
            if (($report['stage'] ?? '') === $stage && in_array($report['recovery'], ['pending', 'retry_scheduled'], true)) {
                $ids[] = $id;
                $state['diagnostics'][$id]['recovery'] = $recovery;
            }
        }
        // History is updated after the operation state has been committed.
        foreach ($ids as $id) $state['history_updates'][$recovery][$id] = true;
    }

    public static function sync(array $updates): void
    {
        foreach ($updates as $recovery => $ids) ErrorHistory::mark(array_keys($ids), $recovery);
    }

    public static function permits(array $state, string $action, bool $confirmed, string $id): bool
    {
        if (empty($state['paused'])) return $action === '';
        if (empty($state['failure'])) return $action === 'resume';
        $failure = $state['failure'];
        if ($id !== $failure['id'] || time() < $failure['retry_at']) return false;
        return match ($action) {
            'resume' => $failure['mode'] === 'resume',
            'retry' => $failure['mode'] === 'safe' || ($failure['mode'] === 'confirm' && $confirmed),
            default => false,
        };
    }

    public static function steps(array $labels, string $current, string $status, array $overrides): array
    {
        $steps = [];
        $active = array_search($current, array_keys($labels), true);
        foreach ($labels as $key => $label) {
            $index = count($steps);
            $value = match (true) {
                isset($overrides[$key]) => $overrides[$key],
                $active === $index => $status,
                $active !== false && $index < $active => 'completed',
                default => 'pending',
            };
            $steps[] = ['id' => $key, 'label' => $label, 'status' => $value];
        }
        return $steps;
    }
}
