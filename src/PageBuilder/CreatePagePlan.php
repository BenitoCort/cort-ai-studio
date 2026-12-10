<?php
namespace CortAIStudio\PageBuilder;

use CortAIStudio\Text;
use WP_Error;

defined('ABSPATH') || exit;

/** The new-page response is a composition and its actual copy in the same plan. */
final class CreatePagePlan
{
    private const LEGACY_PATTERNS = ['hero_split', 'hero_cover', 'hero_centered', 'editorial', 'cards', 'steps', 'features', 'cta_band', 'content', 'gallery', 'highlight'];
    public const PATTERNS = [...self::LEGACY_PATTERNS, 'editorial_columns', 'image_feature', 'service_showcase', 'benefits_list', 'timeline', 'process_alternating', 'team'];
    public const GRIDS = ['cards', 'steps', 'features', 'service_showcase', 'team'];
    public const SPLITS = ['hero_split', 'editorial', 'image_feature'];
    public const STACKS = ['benefits_list', 'timeline', 'process_alternating'];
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
        $modern = ($state['create_design_version'] ?? 1) >= 2;
        $visual_brief = [
            'visual_style_selection' => $options['visual_style'] ?? 'auto',
            'style_directions' => PageStyles::briefs(),
            'public_site_destinations' => $state['site_destinations'] ?? [],
        ];
        return [
            'model' => $options['model'], 'background' => true, 'store' => false,
            'reasoning' => ['effort' => $options['effort']],
            'max_output_tokens' => match ($options['effort']) {
                'high' => 20000, 'xhigh', 'max' => 28000, default => 14000,
            },
            'instructions' => <<<'PROMPT'
Create an original, editable Elementor page. Return one structured JSON plan with art direction and final copy together. Follow the explicit brief and use the profile, kit and media descriptions only as reference data. Write in the brief's language or the profile's preferred language. Use the supplied brand, voice and business facts. Never output code, HTML, shortcodes, raw Elementor data, invented claims, testimonials, metrics, history, contact details or URLs.

Use 1–12 ordered sections. Give each a distinct purpose, visible title, meaningful copy, visual pattern, background, and relevant action when supported by the brief. Use h1 for the first section and h2 for subsequent section titles. Nested component headings are h3/h4. An eyebrow is a short label, not a heading level. Include every explicitly requested section. For Our Story or similar, write real narrative copy from the available facts. If essential facts are missing, write what is supported and give specific editorial requests in missing_information, in the page language. When no useful copy is possible, keep the requested title and state the exact missing facts for the editor. Never replace a requested section with an empty layout or generic claims.

Choose patterns to communicate the brief. A brand story can pair a text-led hero with editorial photos on alternating sides and plenty of breathing room. A services page can introduce the offer in a cover or split hero, present services as cards with relevant photos or icons, explain how it works with numbered steps, and close with a contrasting CTA band. Use hero_split and editorial with one inline photo, media_side and split_ratio. Use hero_cover with photo_overlay when a full-width photo suits the design. Use hero_centered and content for text-led briefs. cards, features and steps use items (2–8) with short titles and useful text; choose 2–4 grid columns. Include a relevant icon or photo per item when it helps. Steps are numbered automatically. Use item_style to vary surfaces. cta_band arranges the copy and action together, using dark or accent when appropriate. Use components for standalone copy or supported widgets such as an accordion, gallery or form. Avoid duplicating section headings, images or CTAs inside components.

Decide where photos improve the composition before choosing media, even when available_media and requested_image_slots are both empty. For each intended photo put a specific image_subject and image_treatment on the section, card, or image component. Leave media_ref empty for an unassigned photo so Elementor can provide an empty, editable Image widget in that position. Use explicit image components or gallery entries with image_subject for distinct unassigned photos. Leave both media_ref and image_subject empty for areas that do not need a photo. Use requested_image_slots only to order new AI images and return images=[] when no generated reference is used.

Set an explicit mobile alignment and tablet stack/two_columns option for split layouts. Body copy should generally align left. Use compact, standard or spacious section padding and vary the rhythm purposefully. Keep headlines and important actions visible on load. entrance=secondary permits a few soft fades on secondary unlinked imagery/icons; choose none when motion is disabled. Use only the supplied capabilities and widget briefs, including those registered by PRO Elements. Forms require manual submission setup. Never generate recipients or actions.

Set brand colors as global:ID from the supplied kit when suitable or as hex. Prefer known global font IDs for heading_font/body_font or use an empty value to inherit. Use a readable contrast and a responsive type scale: display 40–80px, heading 28–48px, body 16–22px, section spacing 48–128px, gap 16–48px, max width 960–1360px, radius 0–32px. Solid backgrounds suit most sections; use gradient for a deliberate transition and photo_overlay for hero_cover. Use Default document layout unless the brief asks for full width or an explicitly standalone Canvas without header/footer. The form selection takes priority.

Use exact confirmed destinations or unique anchors on sections that fulfil the action. Honor primary_cta_destination for the primary action. If an essential action lacks a link, leave the link empty and specify the missing destination in missing_information. Only use available media references or authorized generated slots. Fill image_subject for each planned photo and request generated images only if used. Never repeat media unless reuse is allowed. For unused strings/lists use ""/[], and choose neutral enum values in unused layout fields.
PROMPT
            . ($modern ? "\n\n" . <<<'PROMPT'
Resolve visual_style to the style selected in the form. When the selection is auto, choose a concrete style from style_directions based on the business, brand, audience and brief. Use that direction across the full page. Use configured kit colors and fonts as the brand base. Consider the opening and closing sections together, and vary the rhythm between adjacent sections with distinct structure, widths, background treatments, spacing and image placements. Consecutive grids should be reserved for content that genuinely needs comparison.

Choose from the available editorial compositions. editorial_columns places the heading in one column and the introductory text and details in the other. image_feature pairs one large inline photo with editorial copy, details and an optional action. service_showcase gives each service a heading, brief description, a relevant photo when it helps distinguish the service, and a destination when confirmed. benefits_list pairs an editorial introduction with a list of benefits separated by rules. timeline and process_alternating organize confirmed steps with a distinct reading sequence. team uses actual names supplied in the brief or profile, with an optional role in detail, confirmed bio and relevant portrait. Request missing team facts in missing_information. Use featured_first only for a grid with a real lead item. Reserve cta_band for a full-width, visually distinct action.

Give each action a contextual label, such as View available properties, Explore the leasing service, or Book a consultation. Use the best matching confirmed destination. For actions that need a destination even when none is available, return the label and an empty link so the editor can assign it. An optional widget that is unavailable should become native copy or another available component. Match supplied media to the planned placements and write descriptive alt for generated photos.
PROMPT
            : ''),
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
            ] + ($modern ? $visual_brief : []), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'text' => ['format' => ['type' => 'json_schema', 'name' => 'cort_ai_create_page', 'strict' => true, 'schema' => $this->schema($widgets, $effects, $modern)]],
        ];
    }

    private function schema(array $widgets, array $effects, bool $modern): array
    {
        $string = ['type' => 'string'];
        $object = static fn(array $p): array => ['type' => 'object', 'properties' => $p, 'required' => array_keys($p), 'additionalProperties' => false];
        $list = static fn(array $item): array => ['type' => 'array', 'items' => $item];
        $enum = static fn(array $values): array => ['type' => is_int($values[0]) ? 'integer' : 'string', 'enum' => $values];
        $direction = DesignDirection::schema()['properties'];
        unset($direction['sections']);
        $patterns = $modern ? self::PATTERNS : self::LEGACY_PATTERNS;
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
        $item = ['title' => $string, 'text' => $string, 'icon' => $enum(['', ...Blueprint::ICONS]), 'media' => $media, 'cta' => $cta];
        if ($modern) {
            $direction['visual_style'] = $enum(array_keys(PageStyles::briefs()));
            $layout['card_layout'] = $enum(['even', 'featured_first']);
            $item['detail'] = $string;
        }
        return $object([
            'summary' => $string, 'unsupported_reason' => $string, 'direction' => $object($direction),
            'sections' => $list($object([
                'label' => $string, 'purpose' => $string, 'pattern' => $enum(array_values($patterns)),
                'eyebrow' => $string, 'title' => $string, 'heading_level' => $enum(['h1', 'h2']), 'intro' => $string,
                'tone' => $enum(self::TONES), 'background_style' => $enum($backgrounds), 'anchor' => $string,
                'layout' => $object($layout),
                'media' => $media,
                'cta' => $cta,
                'items' => $list($object($item)),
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
        $modern = ($state['create_design_version'] ?? 1) >= 2;
        $patterns = $modern ? self::PATTERNS : self::LEGACY_PATTERNS;
        $selected_style = $state['options']['visual_style'] ?? 'auto';
        $style = $selected_style === 'auto' ? ($plan['direction']['visual_style'] ?? 'modern') : $selected_style;
        if ($modern && !in_array($style, array_keys(PageStyles::briefs()), true)) return $this->invalid();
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
            if (!$label || !$title || !$purpose || ($section['heading_level'] ?? '') !== $level
                || !in_array($pattern, $patterns, true) || !in_array($tone, self::TONES, true) || !in_array($background, self::BACKGROUNDS, true)
                || (($background === 'photo_overlay') !== ($pattern === 'hero_cover'))) return $this->invalid();
            $layout = $section['layout'] ?? [];
            foreach (self::LAYOUT as $field => $values) {
                if (!is_array($layout) || !in_array($layout[$field] ?? null, $values, true)) return $this->invalid();
            }
            $card_layout = $layout['card_layout'] ?? 'even';
            if ($modern && !in_array($card_layout, ['even', 'featured_first'], true)) return $this->invalid();
            $layout = array_intersect_key($layout, self::LAYOUT);
            if ($modern) $layout['card_layout'] = $card_layout;
            $media = $this->media($section['media'] ?? null, $state['media'], $modern);
            if (!$media) return $this->invalid();
            $missing = $section['missing_information'] ?? null;
            $items = $section['items'] ?? null;
            $components = $section['components'] ?? null;
            if (!$this->list($missing, 4) || !$this->list($items, 8) || !$this->list($components, 8)) return $this->invalid();
            $missing = array_values(array_filter(array_map(static fn($detail): string => Blueprint::plain($detail, 300), $missing)));
            if ($pattern === 'team') {
                $confirmed = array_values(array_filter($items, fn($item): bool => is_array($item) && $this->confirmed_name($item['title'] ?? '', $state)));
                if (count($confirmed) !== count($items) || !$confirmed) $missing[] = __('Provide the names and confirmed details for the remaining team profiles.', 'cort-ai-studio');
                $items = $confirmed;
                if (!$items) $pattern = 'editorial_columns';
            }
            if ($modern) $this->vary_adjacent_grid($pattern, $layout, $items, $sections[count($sections) - 1] ?? []);
            $grid = in_array($pattern, self::GRIDS, true);
            $split = in_array($pattern, self::SPLITS, true);
            $stack = in_array($pattern, self::STACKS, true);
            $section_photo = $media['media_ref'] !== '' || $media['image_subject'] !== '';
            $inline_photo = $section_photo && !$split && $pattern !== 'hero_cover' && in_array('image', $widgets, true)
                ? ['type' => 'image'] + $media : null;
            if ((($grid || $stack) && (count($items) < ($pattern === 'team' ? 1 : 2) || $components)) || (!$grid && !$stack && $items)) return $this->invalid();
            $intro = Blueprint::plain($section['intro'] ?? '', 1500);
            $eyebrow = Blueprint::plain($section['eyebrow'] ?? '', 100);
            $chosen_destination = ($index === 0 || $pattern === 'cta_band') ? $state['options']['cta_destination'] : '';
            $section_destination = Blueprint::url(is_array($section['cta'] ?? null) ? ($section['cta']['link'] ?? '') : '');
            if ($modern && $index > 0 && $section_destination && in_array($section_destination, $destinations, true)) $chosen_destination = '';
            $cta = $this->button($section['cta'] ?? null, $destinations, $label, $warnings, $chosen_destination, $modern);
            if ($cta && $modern && $index > 0 && $pattern !== 'cta_band') $cta['role'] = 'secondary_button';
            if ($pattern === 'cta_band' && !$cta && !$missing) $missing[] = __('Provide the destination and label for this call to action.', 'cort-ai-studio');

            $content = [];
            foreach ($components as $component) {
                if (!is_array($component) || !is_string($component['type'] ?? null)
                    || !in_array($component['type'], $widgets, true)) return $this->invalid();
                if (in_array($component['type'], ['heading', 'text-editor'], true) && Blueprint::plain($component['text'] ?? '', 7000) === '') continue;
                $component['heading_tag'] = ($component['heading_tag'] ?? '') === 'h4' ? 'h4' : 'h3';
                if (in_array($component['role'] ?? '', ['display', 'title'], true)) $component['role'] = 'card_title';
                $component['link'] = $this->link($component['link'] ?? '', $destinations, $label, $warnings);
                if ($component['link'] === '' && $component['type'] === 'button') {
                    if (!$modern || Blueprint::plain($component['text'] ?? '', 100) === '') continue;
                    $this->pending_cta($label, $warnings);
                    $component['pending_cta'] = true;
                }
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
            if ($intro === '' && !$items && !$content && !$cta && !$section_photo) return $this->invalid();

            $heading = [];
            if ($eyebrow !== '') $heading[] = ['type' => 'heading', 'text' => $eyebrow, 'role' => 'eyebrow'];
            $heading[] = ['type' => 'heading', 'text' => $title, 'role' => $level === 'h1' ? 'display' : 'title', 'heading_tag' => $level];
            $copy = $intro !== '' ? [['type' => 'text-editor', 'text' => $intro, 'role' => 'body']] : [];
            if ($inline_photo && !$grid) $copy[] = $inline_photo;
            $columns = [];
            if ($stack) $columns[] = ['widgets' => [...$heading, ...$copy, ...($cta ? [$cta] : [])], 'surface' => 'none'];
            if ($grid || $stack) {
                foreach ($items as $i => $item) {
                    if (!is_array($item)) return $this->invalid();
                    $item_title = Blueprint::plain($item['title'] ?? '', 130);
                    $item_text = Blueprint::plain($item['text'] ?? '', 900);
                    $photo = $this->media($item['media'] ?? null, $state['media'], $modern);
                    if (!$item_title || !$item_text || !$photo) return $this->invalid();
                    $parts = [];
                    $numbered = in_array($pattern, ['steps', 'timeline', 'process_alternating'], true);
                    if ($numbered) $parts[] = ['type' => 'heading', 'text' => sprintf('%02d', $i + 1), 'role' => 'eyebrow'];
                    if (($photo['media_ref'] || $photo['image_subject']) && in_array('image', $widgets, true)) {
                        if ($pattern === 'team') $photo['image_treatment'] = 'portrait';
                        $parts[] = ['type' => 'image'] + $photo;
                    } elseif (!$numbered && in_array($item['icon'] ?? '', Blueprint::ICONS, true) && in_array('icon', $widgets, true)) {
                        $parts[] = ['type' => 'icon', 'icon' => $item['icon']];
                    }
                    $parts[] = ['type' => 'heading', 'text' => $item_title, 'role' => 'card_title', 'heading_tag' => 'h3'];
                    $detail = $modern ? Blueprint::plain($item['detail'] ?? '', 120) : '';
                    if ($detail !== '') $parts[] = ['type' => 'heading', 'text' => $detail, 'role' => 'eyebrow'];
                    $parts[] = ['type' => 'text-editor', 'text' => $item_text, 'role' => 'body'];
                    $action = $this->button($item['cta'] ?? null, $destinations, $label, $warnings, '', $modern);
                    if ($action && $modern) $action['role'] = 'secondary_button';
                    if ($action) $parts[] = $action;
                    $columns[] = ['widgets' => $parts, 'surface' => $pattern === 'steps' ? 'step' : ($stack ? 'open' : $layout['item_style'])];
                }
            } else {
                $parts = [...$copy, ...$content];
                if ($cta && $pattern !== 'cta_band') $parts[] = $cta;
                if ($pattern === 'editorial_columns' && $parts) {
                    $columns = [['widgets' => $heading, 'surface' => 'none'], ['widgets' => $parts, 'surface' => 'none']];
                } else $columns[] = ['widgets' => [...$heading, ...$parts], 'surface' => 'none'];
                if ($split && in_array('image', $widgets, true)) {
                    $columns[] = ['widgets' => [['type' => 'image'] + $media], 'surface' => 'none'];
                } elseif ($pattern === 'cta_band' && $cta) {
                    $columns[] = ['widgets' => [$cta], 'surface' => 'none'];
                }
            }
            $sections[] = ['label' => $label, 'pattern' => $pattern, 'tone' => $tone, 'anchor' => $section['anchor'],
                'title' => $grid ? $title : '', 'intro' => $grid ? $intro : '', 'eyebrow' => $grid ? $eyebrow : '', 'header_image' => $grid ? $inline_photo : null,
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
        if ($modern) {
            foreach (['ink' => 'text', 'accent' => 'accent'] as $role => $id) {
                $color = $raw_direction['palette'][$role] ?? '';
                $kit_color = $kit['colors'][$id]['color'] ?? '';
                if (!is_string($color) || !preg_match('/^#(?:[a-fA-F0-9]{3}|[a-fA-F0-9]{6})$/D', $color)
                    || !preg_match('/^#(?:[a-fA-F0-9]{3}|[a-fA-F0-9]{6})$/D', $kit_color)) continue;
                $hex = DesignDirection::hex($color);
                foreach ($kit['colors'] as $candidate_id => $candidate) {
                    if (strtoupper($candidate['color']) === $hex) {
                        $id = $candidate_id;
                        break;
                    }
                }
                if (stripos($state['options']['instructions'], $color) === false) $raw_direction['palette'][$role] = 'global:' . $id;
            }
        }
        $raw_direction['sections'] = array_map(static fn(array $item): array => ['pattern' => 'content', 'tone' => 'light'] + $item, $outline);
        $raw_direction['create_plan'] = true;
        $direction = (new DesignDirection())->normalize($raw_direction, $kit);
        if (is_wp_error($direction)) return $direction;
        $direction['sections'] = $outline;
        $direction['warnings'] = array_merge($direction['warnings'], $warnings);
        if ($state['options']['motion'] === 'none') $direction['motion'] = 'none';
        if ($modern) $direction = PageStyles::apply($direction, $style);
        foreach ($direction['palette'] as $role => $hex) {
            $value = $raw_direction['palette'][$role] ?? '';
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

    private function media(mixed $input, array $available, bool $allow_missing): ?array
    {
        if (!is_array($input) || !is_string($input['media_ref'] ?? null)
            || !in_array($input['image_treatment'] ?? '', self::CROPS, true)) return null;
        $ref = $input['media_ref'];
        if ($ref !== '' && !isset($available[$ref])) {
            if (!$allow_missing || !preg_match('/^(?:media_\d+|generated_[12])$/D', $ref)) return null;
            $ref = '';
        }
        return ['media_ref' => $ref, 'image_subject' => Blueprint::plain($input['image_subject'] ?? '', 180), 'image_treatment' => $input['image_treatment']];
    }

    private function button(mixed $cta, array $destinations, string $section, array &$warnings, string $chosen = '', bool $keep_label = false): ?array
    {
        $label = Blueprint::plain(is_array($cta) ? $cta['label'] ?? '' : '', 100);
        if ($label === '') return null;
        $link = $this->link($chosen ?: ($cta['link'] ?? ''), $destinations, $section, $warnings);
        if ($link === '') {
            $this->pending_cta($section, $warnings);
            if (!$keep_label) return null;
        }
        return ['type' => 'button', 'text' => $label, 'link' => $link, 'role' => 'primary_button', 'pending_cta' => $link === ''];
    }

    private function pending_cta(string $section, array &$warnings): void
    {
        $warnings[] = sprintf(__('Set a confirmed CTA destination in “%s”.', 'cort-ai-studio'), $section);
    }

    private function confirmed_name(mixed $name, array $state): bool
    {
        $name = Blueprint::plain($name, 130);
        if ($name === '') return false;
        $facts = implode("\n", [$state['options']['instructions'], ...array_values($state['profile'])]);
        return preg_match('~(?<![\pL\pN])' . preg_quote(remove_accents($name), '~') . '(?![\pL\pN])~iu', remove_accents($facts)) === 1;
    }

    private function vary_adjacent_grid(string &$pattern, array &$layout, array $items, array $previous): void
    {
        $card_patterns = ['cards', 'features', 'service_showcase'];
        if (!in_array($pattern, $card_patterns, true) || !in_array($previous['pattern'] ?? '', $card_patterns, true)) return;
        $before = $previous['layout'];
        if ($before['item_style'] !== $layout['item_style'] || $before['card_layout'] !== $layout['card_layout']
            || $before['grid_columns'] !== $layout['grid_columns']) return;
        if ($pattern === 'features' && count($items) >= 2 && !array_filter($items, static fn($item): bool => is_array($item) && (!empty($item['media']['media_ref']) || !empty($item['media']['image_subject'])))) {
            $pattern = 'benefits_list';
        } else {
            $layout['card_layout'] = $layout['card_layout'] === 'even' ? 'featured_first' : 'even';
        }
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
        $links = [$options['cta_destination'], ...array_column($state['site_destinations'] ?? [], 'url')];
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
