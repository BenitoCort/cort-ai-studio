<?php
namespace CortAIStudio;

defined('ABSPATH') || exit;

final class ArticleSeo
{
    public const TITLE_LIMIT = 50;

    public static function power_words(string $language): array
    {
        // A small editorial subset of the words recognized by Rank Math in each language.
        return $language === 'es'
            ? ['esencial', 'esenciales', 'eficaz', 'claro', 'importante', 'indispensable', 'valioso', 'vital']
            : ['essential', 'effective', 'proven', 'practical', 'clear', 'simple', 'useful', 'basics'];
    }

    public static function has_power_word(string $title, string $language): bool
    {
        $words = implode('|', self::power_words($language));
        return preg_match('/(?:^|[\t\p{Z}])(?:' . $words . ')\p{P}{0,4}(?=$|[\t\p{Z}])/iu', $title) === 1;
    }

    public static function rank_math_title(array $article, array $options): string
    {
        $language = $options['language'];
        $keyword = $options['keyword'];
        $candidate = ($article['seo_title_candidate'] ?? $article['seo_title']) ?: $article['title'];
        $short = $article['seo_title_short'] ?? '';
        $label = $language === 'es' ? 'lo esencial' : 'clear guide';
        $compact_label = $language === 'es' ? 'lo vital' : 'basics';
        $list_label = '';
        $number = '';

        // Keep a number and its original unit when shortening an explicitly numbered headline.
        $angle = $keyword === '' ? $candidate : preg_replace(self::phrase_pattern($keyword), '', $candidate, 1);
        $units = $language === 'es'
            ? 'pasos?|consejos?|claves?|formas?|ideas?|errores?|ejemplos?|medidas?|puntos?|preguntas?|pruebas?|beneficios?'
            : 'steps?|tips?|ways?|checks?|ideas?|mistakes?|examples?|actions?|rules?|questions?|benefits?';
        if (preg_match('/\b([1-9]\d?)\s+(?:[\pL\pM-]+\s+){0,3}(' . $units . ')\b/iu', $angle, $list)) {
            [, $number, $unit] = $list;
            $list_label = $language === 'es'
                ? $number . ' ' . $unit . ($number === '1' ? ' esencial' : ' esenciales')
                : $number . ' clear ' . $unit;
        }

        $alternative = '';
        foreach ([$candidate, $short] as $title) {
            if (Text::cut($title, self::TITLE_LIMIT) !== $title || !self::has_power_word($title, $language)) {
                continue;
            }
            $keeps_number = $number === '' || self::has_phrase($title, $number);
            if ($keeps_number && self::keyword_near_start($title, $keyword)) {
                return $title;
            }
            if ($alternative === '' || $keeps_number) {
                $alternative = $title;
            }
        }

        if ($keyword !== '') {
            foreach (array_filter([$list_label, $label, $compact_label]) as $ending) {
                $title = $keyword . ': ' . $ending;
                if (Text::cut($title, self::TITLE_LIMIT) === $title) {
                    return $title;
                }
            }
        }
        if ($alternative !== '') {
            return $alternative;
        }

        // Shorten the topic at a word boundary and leave space for a complete power word.
        $limit = self::TITLE_LIMIT - strlen($label) - 2;
        preg_match('/^.{1,' . $limit . '}(?=\s|$)/us', $candidate, $prefix);
        $subject = trim($prefix[0] ?? '', " \t:,-");
        return $subject !== '' ? $subject . ': ' . $label : Text::cut($candidate, $limit) . ': ' . $label;
    }

    public static function has_phrase(string $text, string $phrase): bool
    {
        return $phrase !== '' && preg_match(self::phrase_pattern($phrase), $text) === 1;
    }

    private static function keyword_near_start(string $title, string $keyword): bool
    {
        if ($keyword === '') {
            return true;
        }
        if (!preg_match(self::phrase_pattern($keyword), $title, $match, PREG_OFFSET_CAPTURE)) {
            return false;
        }
        $prefix = substr($title, 0, $match[0][1]);
        return preg_match('/^.{0,18}$/us', $prefix) === 1;
    }

    public static function has_keyword_heading(string $content, string $keyword): bool
    {
        preg_match_all('~<h2(?:\s[^>]*)?>(.*?)</h2>~is', $content, $headings);
        foreach ($headings[1] as $heading) {
            if (self::has_phrase(Text::plain($heading, 180), $keyword)) {
                return true;
            }
        }
        return false;
    }

    public static function keyword_usage(string $content, string $keyword): array
    {
        // Keep inline markup transparent and keep distinct blocks from forming a phrase.
        $text = str_replace(["\r", "\n"], ' ', $content);
        $text = preg_replace('~</(?:p|h[1-6]|li|div|figcaption|blockquote|td|th)>|<br\b[^>]*>~i', "\n", $text);
        $text = html_entity_decode(wp_strip_all_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('~\b(?:https?://|www\.)[^\s<>]+~iu', "\n", $text) ?? '';
        $words = preg_match_all('/[\pL\pN][\pL\pN\pM]*(?:[\x{2019}\x{27}-][\pL\pN][\pL\pN\pM]*)*/u', $text) ?: 0;
        $matches = $keyword === '' ? 0 : (preg_match_all(self::phrase_pattern($keyword), $text) ?: 0);
        return [
            'words' => $words,
            'matches' => $matches,
            'density' => $words ? 100 * $matches / $words : 0,
        ];
    }

    private static function phrase_pattern(string $phrase): string
    {
        $parts = preg_split('/[\s\p{Z}]+/u', $phrase, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (!$parts) {
            return '/(?!)/';
        }
        $escaped = array_map(static fn(string $part): string => preg_quote($part, '/'), $parts);
        return '/(?<![\pL\pN\pM_])' . implode('[\t\p{Z}]+', $escaped) . '(?![\pL\pN\pM_])/iu';
    }
}
