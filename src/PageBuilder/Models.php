<?php
namespace CortAIStudio\PageBuilder;

use CortAIStudio\Settings;

defined('ABSPATH') || exit;

final class Models
{
    public const TERRA = 'gpt-6.1-terra';
    public const SOL = 'gpt-6.2-sol';

    public static function for_operation(string $operation): array
    {
        $models = Settings::models();
        if ($operation === 'create') $models[self::SOL] = 'GPT-6.2 Sol';
        return $models;
    }

    public static function efforts(string $model, string $operation): array
    {
        if ($operation !== 'create' || !in_array($model, [self::TERRA, self::SOL], true)) {
            return Settings::efforts($model);
        }
        $common = [
            'low' => __('Low', 'cort-ai-studio'),
            'medium' => __('Medium', 'cort-ai-studio'),
            'high' => __('High', 'cort-ai-studio'),
            'xhigh' => __('Extra high', 'cort-ai-studio'),
            'max' => __('Max', 'cort-ai-studio'),
        ];
        return $model === self::TERRA ? ['none' => __('None', 'cort-ai-studio')] + $common : $common;
    }
}
