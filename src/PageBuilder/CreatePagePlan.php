<?php
namespace CortAIStudio\PageBuilder;

use CortAIStudio\Text;
use WP_Error;

defined('ABSPATH') || exit;

/** The new-page response is a composition and its actual copy in the same plan. */
final class CreatePagePlan
{
    public const PATTERNS = ['hero_split', 'hero_cover', 'hero_centered', 'editorial', 'cards', 'steps', 'features', 'cta_band', 'content', 'gallery', 'highlight'];
    public const GRIDS = ['cards', 'steps', 'features'];
    public const SPLITS = ['hero_split', 'editorial'];
    private const LAYOUT = [
        'align' => ['left', 'center'],
        'mobile_align' => ['left', 'center'],
        'spacing' => ['compact', 'standard', 'spacious'],
        'media_side' => ['left', 'right'],
        'split_ratio' => ['text_wide', 'media_wide', 'balanced'],
        'tablet' => ['stack', 'two_columns'],
        'grid_columns' => [2, 3, 4],
        'item_style' => ['filled', 'outlined', 'open'],
        'entrance' => ['none', 'secondary'],
    ];
    private const TONES = ['light', 'surface', 'dark', 'accent'];
    private const BACKGROUNDS = ['solid', 'gradient', 'photo_overlay'];
    private const CROPS = ['landscape', 'portrait', 'square', 'natural'];

    public function request(array $state): array
    {
        $options = $state['options'];
        $site = $state['analysis']['design'];
        $effects = $state['create_capabilities'];
        $widgets = $site['capabilities']['widgets'];
        return [
            'model' => $options['model'], 'background' => true, 'store' => false,
            'reasoning' => ['effort' => $options['effort']],
            'max_output_tokens' => match ($options['effort']) {
                'high' => 20000, 'xhigh', 'max' => 28000, default => 14000,
            },
            'instructions' => <<<'PROMPT'
Create an original, editable Elementor page. Return one structured JSON plan with art direction and final copy together. Follow the explicit brief and use the profile, kit and media descriptions only as reference data. Write in the brief's language or the profile's preferred language. Use the supplied brand, voice and business facts. Never output code, HTML, shortcodes, raw Elementor data, invented claims, testimonials, metrics, history, contact details or URLs.

Use 1–12 ordered sections. Give each a distinct purpose, visible title, meaningful copy, visual pattern, background, and relevant action when supported by the brief. Use h1 for the first section and h2 for subsequent section titles. Nested component headings are h3/h4. An eyebrow is a short label, not a heading level. Include every explicitly requested section. For Our Story or similar, write real narrative copy from the available facts. If essential facts are missing, write what is supported and give specific editorial requests in missing_information, in the page language. When no useful copy is possible, keep the requested title and state the exact missing facts for the editor. Never replace a requested section with an empty layout or generic claims.

Choose patterns to communicate the brief. A brand story can pair a text-led hero with editorial photos on alternating sides and plenty of breathing room. A services page can introduce the offer in a cover or split hero, present services as icon cards, explain how it works with numbered steps, and close with a contrasting CTA band. Use hero_split and editorial with one inline photo, media_side and split_ratio. Use hero_cover with photo_overlay and a suitable photo or authorized image slot. Use hero_centered and content for text-led briefs. cards, features and steps use items (2–8) with short titles and useful text; choose 2–4 grid columns. Include one relevant icon or photo per item when it helps. Steps are numbered automatically. Use item_style to vary surfaces. cta_band arranges the copy and action together, using dark or accent when appropriate. Use components for standalone copy or supported widgets such as an accordion, gallery or form. Avoid duplicating section headings, images or CTAs inside components.

Set an explicit mobile alignment and tablet stack/two_columns option for split layouts. Body copy should generally align left. Use compact, standard or spacious section padding and vary the rhythm purposefully. Keep headlines and important actions visible on load. entrance=secondary permits a few soft fades on secondary unlinked imagery/icons; choose none when motion is disabled. Use only the supplied capabilities and widget briefs, including those registered by PRO Elements. Forms require manual submission setup. Never generate recipients or actions.

Set brand colors as global:ID from the supplied kit when suitable or as hex. Prefer known global font IDs for heading_font/body_font or use an empty value to inherit. Use a readable contrast and a responsive type scale: display 40–80px, heading 28–48px, body 16–22px, section spacing 48–128px, gap 16–48px, max width 960–1360px, radius 0–32px. Solid backgrounds suit most sections; use gradient for a deliberate transition and photo_overlay for hero_cover. Use Default document layout unless the brief asks for full width or an explicitly standalone Canvas without header/footer. The form selection takes priority.

Use CTA label and link only when the action has a supplied destination, or a unique anchor on a section that fulfils the action. Honor primary_cta_destination for the primary action. Use exact confirmed destinations; do not guess paths. If an essential action lacks a link, leave the link empty and specify the missing destination in missing_information. Only use available media references or authorized generated slots. Fill image_subject for each planned photo and request generated images only if used. Never repeat media unless reuse is allowed. For unused strings/lists use ""/[], and choose neutral enum values in unused layout fields.
PROMPT,
            'input' => wp_json_encode([
                'brief' => $options['instructions'], 'title' => $options['title'],
                'website_profile' => $state['profile'], 'kit' => ['colors' => $site['colors'], 'fonts' => $site['fonts']],
                'native_capabilities' => $effects, 'layout_runtime' => $state['analysis']['layout'],
                'widget_briefs' => $site['capabilities']['widget_briefs'],
                'document_layout_selection' => $options['document_layout'], 'motion_selection' => $options['motion'],
                'primary_cta_destination' => $options['cta_destination'], 'confirmed_destinations' => $this->destinations($state),
                'available_media' => array_values(array_map(static fn(array $m): array => array_intersect_key($m, array_flip(['ref', 'title', 'alt', 'description', 'width', 'height'])), $state['media'])),
                'requested_image_slots' => array_values(array_filter(array_keys($state['media']), static fn(string $ref): bool => str_starts_with($ref, 'generated_'))),
                'allow_image_reuse' => $options['allow_image_reuse'],
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'text' => ['format' => ['type' => 'json_schema', 'name' => 'cort_ai_create_page', 'strict' => true, 'schema' => $this->schema($widgets, $effects)]],
        ];
    }

    private function schema(array $widgets, array $effects): array
    {
        $string = ['type' => 'string'];
        $object = static fn(array $p): array => ['type' => 'object', 'properties' => $p, 'required' => array_keys($p), 'additionalProperties' => false];
        $list = static fn(array $item): array => ['type' => 'array', 'items' => $item];
        $enum = static fn(array $values): array => ['type' => is_int($values[0]) ? 'integer' : 'string', 'enum' => $values];
        $direction = DesignDirection::schema()['properties'];
        unset($direction['sections']);
        $patterns = self::PATTERNS;
        if (!in_array('image', $widgets, true)) $patterns = array_diff($patterns, self::SPLITS);
        if (!$effects['photo_overlay']) $patterns = array_diff($patterns, ['hero_cover']);
        $backgrounds = ['solid'];
        if ($effects['gradient']) $backgrounds[] = 'gradient';
        if ($effects['photo_overlay']) $backgrounds[] = 'photo_overlay';
        $layout = array_map($enum, self::LAYOUT);
        if (!$effects['entrance']) $layout['entrance'] = $enum(['none']);
        $cta = $object(['label' => $string, 'link' => $string]);
        $media = $object(['media_ref' => $string, 'image_subject' => $string, 'image_treatment' => $enum(self::CROPS)]);
        $components = array_diff_key(Blueprint::widget_fields($widgets, true), array_flip(['color', 'background', 'font', 'size', 'align', 'animation', 'hover']));
        return $object([
            'summary' => $string, 'unsupported_reason' => $string, 'direction' => $object($direction),
            'sections' => $list($object([
                'label' => $string, 'purpose' => $string, 'pattern' => $enum(array_values($patterns)),
                'eyebrow' => $string, 'title' => $string, 'heading_level' => $enum(['h1', 'h2']), 'intro' => $string,
                'tone' => $enum(self::TONES), 'background_style' => $enum($backgrounds), 'anchor' => $string,
                'layout' => $object($layout),
                'media' => $media,
                'cta' => $cta,
                'items' => $list($object(['title' => $string, 'text' => $string, 'icon' => $enum(['', ...Blueprint::ICONS]), 'media' => $media, 'cta' => $cta])),
                'components' => $list($object($components)),
                'missing_information' => $list($string),
            ])),
            'images' => $list($object(array_fill_keys(['ref', 'title', 'alt', 'prompt'], $string))),
        ]);
    }

    public function normalize(array $plan, array $state): array|WP_Error
    {
        if (!$plan['sections'] || !empty($plan['updates']) || !is_array($plan['direction'] ?? null)) return $this->invalid();
        $kit = $state['analysis']['design'];
        $anchors = [];
        foreach ($plan['sections'] as $section) {
            if (!is_array($section) || !is_string($section['anchor'] ?? null)) return $this->invalid();
            $anchor = $section['anchor'];
            if ($anchor === '') continue;
            if (!preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,59}$/D', $anchor) || isset($anchors[$anchor])) return $this->invalid();
            $anchors[$anchor] = true;
        }
        $destinations = array_merge($this->destinations($state), array_map(static fn(string $id): string => '#' . $id, array_keys($anchors)));
        $warnings = [];
        $outline = [];
        $sections = [];
        $widgets = $kit['capabilities']['widgets'];
        foreach ($plan['sections'] as $index => $section) {
            $label = Blueprint::plain($section['label'] ?? '', 100);
            $purpose = Blueprint::plain($section['purpose'] ?? '', 240);
            $title = Blueprint::plain($section['title'] ?? '', 180);
            $pattern = $section['pattern'] ?? '';
            $tone = $section['tone'] ?? '';
            $background = $section['background_style'] ?? '';
            $level = $index === 0 ? 'h1' : 'h2';
            $grid = in_array($pattern, self::GRIDS, true);
            $split = in_array($pattern, self::SPLITS, true);
            if (!$label || !$title || !$purpose || ($section['heading_level'] ?? '') !== $level
                || !in_array($pattern, self::PATTERNS, true) || !in_array($tone, self::TONES, true) || !in_array($background, self::BACKGROUNDS, true)
                || (($background === 'photo_overlay') !== ($pattern === 'hero_cover'))) return $this->invalid();
            $layout = $section['layout'] ?? [];
            foreach (self::LAYOUT as $field => $values) {
                if (!is_array($layout) || !in_array($layout[$field] ?? null, $values, true)) return $this->invalid();
            }
            $layout = array_intersect_key($layout, self::LAYOUT);
            $media = $this->media($section['media'] ?? null, $state['media']);
            if (!$media) return $this->invalid();
            $missing = $section['missing_information'] ?? null;
            $items = $section['items'] ?? null;
            $components = $section['components'] ?? null;
            if (!$this->list($missing, 4) || !$this->list($items, 8) || !$this->list($components, 8)
                || ($grid && (count($items) < 2 || $components)) || (!$grid && $items)) return $this->invalid();
            $missing = array_values(array_filter(array_map(static fn($detail): string => Blueprint::plain($detail, 300), $missing)));
            $intro = Blueprint::plain($section['intro'] ?? '', 1500);
            $eyebrow = Blueprint::plain($section['eyebrow'] ?? '', 100);
            $chosen_destination = ($index === 0 || $pattern === 'cta_band') ? $state['options']['cta_destination'] : '';
            $cta = $this->button($section['cta'] ?? null, $destinations, $label, $warnings, $chosen_destination);
            if ($pattern === 'cta_band' && !$cta && !$missing) $missing[] = __('Provide the destination and label for this call to action.', 'cort-ai-studio');

            $content = [];
            foreach ($components as $component) {
                if (!is_array($component) || !is_string($component['type'] ?? null)
                    || !in_array($component['type'], $widgets, true)) return $this->invalid();
                if (in_array($component['type'], ['heading', 'text-editor'], true) && Blueprint::plain($component['text'] ?? '', 7000) === '') continue;
                $component['heading_tag'] = ($component['heading_tag'] ?? '') === 'h4' ? 'h4' : 'h3';
                if (in_array($component['role'] ?? '', ['display', 'title'], true)) $component['role'] = 'card_title';
                $component['link'] = $this->link($component['link'] ?? '', $destinations, $label, $warnings);
                if ($component['link'] === '' && $component['type'] === 'button') continue;
                if ($component['link'] === '' && in_array($component['type'], ['flip-box', 'call-to-action'], true)) $component['button_text'] = '';
                if (!$this->list($component['entries'] ?? [], 8)) return $this->invalid();
                foreach ($component['entries'] ?? [] as $i => $entry) {
                    if (!is_array($entry)) return $this->invalid();
                    $component['entries'][$i]['link'] = $this->link($entry['link'] ?? '', $destinations, $label, $warnings);
                    if ($component['entries'][$i]['link'] === '') $component['entries'][$i]['button_text'] = '';
                }
                $content[] = $component;
            }
            if ($intro === '' && !$items && !$content && $missing) $intro = implode("\n", $missing);
            if ($intro === '' && !$items && !$content && !$cta && !(($split || $pattern === 'hero_cover') && ($media['media_ref'] || $media['image_subject']))) return $this->invalid();

            $columns = [];
            if ($grid) {
                foreach ($items as $i => $item) {
                    if (!is_array($item)) return $this->invalid();
                    $item_title = Blueprint::plain($item['title'] ?? '', 130);
                    $item_text = Blueprint::plain($item['text'] ?? '', 900);
                    $photo = $this->media($item['media'] ?? null, $state['media']);
                    if (!$item_title || !$item_text || !$photo) return $this->invalid();
                    $parts = [];
                    if ($pattern === 'steps') $parts[] = ['type' => 'heading', 'text' => sprintf('%02d', $i + 1), 'role' => 'eyebrow'];
                    elseif (($photo['media_ref'] || $photo['image_subject']) && in_array('image', $widgets, true)) $parts[] = ['type' => 'image'] + $photo;
                    elseif (in_array($item['icon'] ?? '', Blueprint::ICONS, true) && in_array('icon', $widgets, true)) $parts[] = ['type' => 'icon', 'icon' => $item['icon']];
                    $parts[] = ['type' => 'heading', 'text' => $item_title, 'role' => 'card_title', 'heading_tag' => 'h3'];
                    $parts[] = ['type' => 'text-editor', 'text' => $item_text, 'role' => 'body'];
                    $action = $this->button($item['cta'] ?? null, $destinations, $label, $warnings);
                    if ($action) $parts[] = $action;
                    $columns[] = ['widgets' => $parts, 'surface' => $pattern === 'steps' ? 'step' : $layout['item_style']];
                }
            } else {
                $heading = [];
                if ($eyebrow !== '') $heading[] = ['type' => 'heading', 'text' => $eyebrow, 'role' => 'eyebrow'];
                $heading[] = ['type' => 'heading', 'text' => $title, 'role' => $level === 'h1' ? 'display' : 'title', 'heading_tag' => $level];
                if ($intro !== '') $heading[] = ['type' => 'text-editor', 'text' => $intro, 'role' => 'body'];
                $parts = array_merge($heading, $content);
                if ($cta && $pattern !== 'cta_band') $parts[] = $cta;
                $columns[] = ['widgets' => $parts, 'surface' => 'none'];
                if ($split && in_array('image', $widgets, true)) {
                    $columns[] = ['widgets' => [['type' => 'image'] + $media], 'surface' => 'none'];
                } elseif ($pattern === 'cta_band' && $cta) {
                    $columns[] = ['widgets' => [$cta], 'surface' => 'none'];
                }
            }
            $sections[] = ['label' => $label, 'pattern' => $pattern, 'tone' => $tone, 'anchor' => $section['anchor'],
                'title' => $grid ? $title : '', 'intro' => $grid ? $intro : '', 'eyebrow' => $grid ? $eyebrow : '',
                'background_style' => $background, 'layout' => $layout, 'columns' => $columns, 'footer' => $grid && $cta ? [$cta] : [],
                'heading_align' => $layout['align']] + ($pattern === 'hero_cover' ? $media : []);
            $outline[] = ['name' => $label, 'purpose' => $purpose, 'pattern' => $pattern, 'missing_information' => $missing];
        }
        $direction_fields = DesignDirection::schema()['properties'];
        $raw_direction = array_intersect_key($plan['direction'], $direction_fields);
        foreach (['palette', 'typography', 'spacing'] as $field) {
            if (!is_array($raw_direction[$field] ?? null)) return $this->invalid();
            $raw_direction[$field] = array_intersect_key($raw_direction[$field], $direction_fields[$field]['properties']);
        }
        $raw_direction['sections'] = array_map(static fn(array $item): array => ['pattern' => 'content', 'tone' => 'light'] + $item, $outline);
        $raw_direction['create_plan'] = true;
        $direction = (new DesignDirection())->normalize($raw_direction, $kit);
        if (is_wp_error($direction)) return $direction;
        $direction['sections'] = $outline;
        $direction['warnings'] = array_merge($direction['warnings'], $warnings);
        if ($state['options']['motion'] === 'none') $direction['motion'] = 'none';
        foreach ($direction['palette'] as $role => $hex) {
            $value = $plan['direction']['palette'][$role] ?? '';
            $id = str_starts_with($value, 'global:') ? substr($value, 7) : '';
            if ($id !== '' && DesignDirection::hex($kit['colors'][$id]['color']) === $hex) $direction['color_refs'][$hex] ??= $id;
        }
        foreach ($kit['colors'] as $id => $color) {
            if (!preg_match('/^#(?:[a-fA-F0-9]{3}|[a-fA-F0-9]{6})$/D', $color['color'])) continue;
            $hex = DesignDirection::hex($color['color']);
            if (in_array($hex, $direction['palette'], true)) $direction['color_refs'][$hex] ??= $id;
        }
        foreach (['heading_font' => 'primary', 'body_font' => 'text'] as $role => $id) {
            if ($direction['typography'][$role] === '' && !empty($kit['fonts'][$id]['family'])) $direction['typography'][$role] = $id;
        }
        return array_replace($plan, ['direction' => $direction, 'sections' => $sections]);
    }

    private function media(mixed $input, array $available): ?array
    {
        if (!is_array($input) || !is_string($input['media_ref'] ?? null)
            || ($input['media_ref'] !== '' && !isset($available[$input['media_ref']]))
            || !in_array($input['image_treatment'] ?? '', self::CROPS, true)) return null;
        return ['media_ref' => $input['media_ref'], 'image_subject' => Blueprint::plain($input['image_subject'] ?? '', 180), 'image_treatment' => $input['image_treatment']];
    }

    private function button(mixed $cta, array $destinations, string $section, array &$warnings, string $chosen = ''): ?array
    {
        $label = Blueprint::plain(is_array($cta) ? $cta['label'] ?? '' : '', 100);
        if ($label === '') return null;
        $link = $this->link($chosen ?: ($cta['link'] ?? ''), $destinations, $section, $warnings);
        if ($link === '') {
            $warnings[] = sprintf(__('A confirmed CTA destination is needed in “%s”.', 'cort-ai-studio'), $section);
            return null;
        }
        return ['type' => 'button', 'text' => $label, 'link' => $link, 'role' => 'primary_button'];
    }

    private function link(mixed $value, array $destinations, string $section, array &$warnings): string
    {
        $link = Blueprint::url($value);
        if ($link === '' || ($link !== false && in_array($link, $destinations, true))) return $link;
        $warnings[] = sprintf(__('An unconfirmed link was omitted in “%s”.', 'cort-ai-studio'), $section);
        return '';
    }

    private function destinations(array $state): array
    {
        $options = $state['options'];
        $reference = implode("\n", [$options['instructions'], ...array_values($state['profile'])]);
        preg_match_all("~(?<![\pL\pN/])(?:https?://|mailto:|tel:|/(?!/))[^\s<>\"'()]+~iu", $reference, $matches);
        $links = [$options['cta_destination']];
        foreach ($matches[0] as $value) $links[] = Blueprint::url(rtrim($value, '.,;!?)'));
        return array_values(array_unique(array_filter($links)));
    }

    private function list(mixed $value, int $max): bool
    {
        return is_array($value) && array_is_list($value) && count($value) <= $max;
    }

    private function invalid(): WP_Error
    {
        return Support::error('create_plan', __('The page plan contains an incomplete section or an unsupported composition. No draft was saved.', 'cort-ai-studio'));
    }
}
