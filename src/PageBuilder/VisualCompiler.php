<?php
namespace CortAIStudio\PageBuilder;

use CortAIStudio\Text;
use WP_Error;

defined('ABSPATH') || exit;

/** Compile bounded visual roles into controls declared by the installed Elementor runtime. */
final class VisualCompiler
{
    private ElementorCapabilities $caps;
    private MediaSelection $media;
    public array $warnings = [];
    private array $patterns = [];
    private array $anchors = [];
    private bool $primary_heading = false;
    private bool $create_plan;
    private array $effects;
    private array $style;

    public function __construct(private array $direction, array $media, private array $kit, private array $options, private string $layout)
    {
        $this->caps = new ElementorCapabilities();
        $this->media = new MediaSelection($media, !empty($options['allow_image_reuse']), !empty($direction['visual_style']));
        $this->create_plan = !empty($direction['create_plan']);
        $this->effects = $this->create_plan ? $this->caps->composition($layout) : [];
        $this->style = $this->create_plan ? ($direction['style_tokens'] ?? []) : [];
    }

    public function section(array $section, int $index): array|WP_Error
    {
        try {
            $planned = $this->direction['sections'][$index] ?? [];
            $pattern = $section['pattern'] ?? $planned['pattern'] ?? 'content';
            $tone = $section['tone'] ?? $planned['tone'] ?? 'light';
            $geometry = $this->create_plan ? $section['layout'] : [];
            $grid = $this->create_plan && in_array($pattern, CreatePagePlan::GRIDS, true);
            $stacked = $this->create_plan && in_array($pattern, CreatePagePlan::STACKS, true);
            $split = $this->create_plan && in_array($pattern, [...CreatePagePlan::SPLITS, 'editorial_columns', 'cta_band'], true);
            if (!in_array($pattern, $this->create_plan ? CreatePagePlan::PATTERNS : DesignDirection::PATTERNS, true)
                || !in_array($tone, $this->create_plan ? ['light', 'surface', 'dark', 'accent'] : ['light', 'dark', 'accent'], true)) return $this->error();
            $columns = $section['columns'] ?? [];
            if (!is_array($columns) || !array_is_list($columns) || count($columns) < 1 || count($columns) > ($stacked ? 9 : ($grid ? 8 : 4))) return $this->error();
            if ($this->create_plan && in_array($pattern, CreatePagePlan::SPLITS, true) && count($columns) === 2 && !$this->caps->status('image')['authoring']) {
                array_pop($columns);
                $this->warnings[] = __('A split composition keeps its editable copy because the native Image widget is unavailable.', 'cort-ai-studio');
            }
            $palette = $this->direction['palette'];
            $bg = match ($tone) { 'surface' => $palette['surface'], 'dark' => $palette['dark'], 'accent' => $palette['accent'], default => $palette['background'] };
            $fg = match ($tone) { 'dark' => $palette['on_dark'], 'accent' => $palette['accent_ink'], default => $palette['ink'] };
            $title = Blueprint::plain($section['title'] ?? '', 180);
            $intro = Blueprint::plain($section['intro'] ?? '', 1500);
            $hero = $index === 0 && $this->options['operation'] === 'create';
            $label = Blueprint::plain($section['label'] ?? $planned['name'] ?? '', 100) ?: 'Content section';
            if (!$this->create_plan && $title === '' && in_array($pattern, ['features', 'cards', 'gallery', 'highlight', 'cta', 'centered', 'background', 'overlay'], true)) $title = $label;
            $rootType = $this->layout === 'flexbox' ? 'container' : 'section';
            $root = ['_title' => $label];
            if ($this->create_plan) $this->put($root, $rootType, 'html_tag', 'section');
            $anchor = $section['anchor'] ?? '';
            if ($anchor !== '') {
                if (!is_string($anchor) || !preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,59}$/D', $anchor) || isset($this->anchors[$anchor])) return $this->error();
                $this->anchors[$anchor] = true;
                $this->put($root, $rootType, '_element_id', $anchor, true);
            }
            $spacing = $this->direction['spacing'];
            if ($pattern === 'hero_cover') {
                $bg = $palette['dark'];
                $fg = $palette['on_dark'];
            }
            $this->background($root, $rootType, $bg);
            $pad = match ($geometry['spacing'] ?? '') {
                'compact' => (int) round($spacing['section'] * .67),
                'spacious' => min(144, $spacing['section'] + 20),
                default => $spacing['section'],
            };
            $this->responsive($root, $rootType, 'padding', [self::edges($pad, 28), self::edges((int) round($pad * .75), 24), self::edges((int) round($pad * .55), 20)], true);
            $this->responsive($root, $rootType, 'margin', [self::edges(0), self::edges(0), self::edges(0)]);
            $ref = is_string($section['media_ref'] ?? null) ? $section['media_ref'] : '';
            $subject = Blueprint::plain($section['image_subject'] ?? '', 180) ?: ($planned['image_subject'] ?? '');
            if ($pattern === 'hero_cover' || (!$this->create_plan && ($ref !== '' || ($subject !== '' && in_array($pattern, ['background', 'overlay'], true))))) {
                $role = $hero ? 'hero' : 'background';
                $image = !$this->create_plan || $this->effects['photo_overlay']
                    ? $this->media->choose($ref, $subject, $role, true)
                    : null;
                if ($image && !$image['placeholder']) {
                    unset($image['placeholder']);
                    $overlay = '#101916';
                    if ($this->style && DesignDirection::contrast('#FFFFFF', $this->mix($palette['dark'], '#FFFFFF', .24)) >= 4.5) {
                        $overlay = $palette['dark'];
                    }
                    $this->photo_background($root, $rootType, $image, $overlay);
                    $fg = '#FFFFFF';
                    $bg = $overlay;
                } elseif ($this->caps->status('image')['authoring']) {
                    $widget = ['type' => 'image', 'media_ref' => $ref, 'image_subject' => $subject,
                        'image_treatment' => $section['image_treatment'] ?? 'landscape', 'image_role' => $role];
                    if ($pattern === 'hero_cover') {
                        $pattern = 'hero_split';
                        $split = true;
                        $columns[] = ['widgets' => [$widget], 'surface' => 'none'];
                    } else {
                        if (!is_array($columns[0]['widgets'] ?? null)) return $this->error();
                        array_unshift($columns[0]['widgets'], $widget);
                    }

                    $this->warnings[] = sprintf(__('“%s” uses an editable inline Image widget for its planned background photo.', 'cort-ai-studio'), $label);
                } else {
                    $this->warnings[] = sprintf(__('“%s” uses a solid background. Its photo or overlay controls were unavailable.', 'cort-ai-studio'), $label);
                }
            } elseif ($this->create_plan && $section['background_style'] === 'gradient') {
                if ($this->effects['gradient']) $this->gradient($root, $rootType, $bg, $fg, $palette);
                else $this->warnings[] = sprintf(__('“%s” uses a solid background because gradient controls are unavailable.', 'cort-ai-studio'), $label);
            } elseif (!$this->create_plan && $pattern === 'highlight') {
                $this->put($root, $rootType, 'background_background', 'gradient', true);
                $this->put($root, $rootType, 'background_color', $bg, true);
                $this->put($root, $rootType, 'background_color_b', $tone === 'light' ? $palette['surface'] : $bg, true);
                $this->put($root, $rootType, 'background_gradient_angle', self::slider(135, 'deg'));
            }
            $this->patterns[] = $pattern;
            $classes = 'cort-ai-designed cort-ai-pattern-' . $pattern;
            if ($this->create_plan && ($section['background_style'] === 'gradient' || ($hero && $pattern === 'hero_cover'))) {
                // Elementor's native lazy loader also hides CSS gradients until intersection.
                $classes .= ' e-no-lazyload';
            }
            $this->put($root, $rootType, 'css_classes', $classes, true);
            if ($this->create_plan && DesignDirection::contrast($fg, $bg) < 4.5) $fg = $this->readable($bg);
            $header = [];
            $align = in_array($section['heading_align'] ?? '', ['left', 'center', 'right'], true) ? $section['heading_align'] : (in_array($pattern, ['centered', 'background', 'overlay', 'cta'], true) ? 'center' : 'left');
            $eyebrow = Blueprint::plain($section['eyebrow'] ?? '', 140);
            $alignment = ['align' => $align, 'mobile_align' => $geometry['mobile_align'] ?? $align];
            if ($eyebrow !== '') $header[] = $this->widget(['type' => 'heading', 'text' => $eyebrow, 'role' => 'eyebrow', 'heading_tag' => 'h3'] + $alignment, $fg, $bg, $hero, $index);
            if ($title !== '') $header[] = $this->widget(['type' => 'heading', 'text' => $title, 'role' => $hero ? 'display' : 'title', 'heading_tag' => $hero ? 'h1' : 'h2'] + $alignment, $fg, $bg, $hero, $index);
            if ($intro !== '') $header[] = $this->widget(['type' => 'text-editor', 'text' => $intro, 'role' => 'body'] + $alignment, $fg, $bg, false, $index);
            if ($this->create_plan && !empty($section['header_image']) && $this->caps->status('image')['authoring']) {
                $header[] = $this->widget($section['header_image'] + $alignment, $fg, $bg, $hero, $index);
            }
            $footer = [];
            foreach ($section['footer'] ?? [] as $action) {
                $footer[] = $this->widget($action + ['align' => $align, 'mobile_align' => $geometry['mobile_align']], $fg, $bg, $hero, $index);
            }
            foreach (array_merge($header, $footer) as $item) if (is_wp_error($item)) return $item;
            $per_row = $stacked ? 1 : ($grid ? min(count($columns), $geometry['grid_columns']) : count($columns));
            $stack_tablet = $stacked || ($split && ($pattern === 'cta_band' || $geometry['tablet'] === 'stack'));
            $reverse = $split && in_array($pattern, CreatePagePlan::SPLITS, true) && $geometry['media_side'] === 'left';
            $geometry += ['per_row' => $per_row, 'stack_tablet' => $stack_tablet];
            if ($this->layout === 'flexbox') {
                $this->put($root, 'container', 'content_width', 'boxed', true);
                $this->put($root, 'container', 'boxed_width', self::slider($spacing['content_width']), true);
                $this->put($root, 'container', 'container_type', 'flex');
                $this->put($root, 'container', 'flex_direction', 'column', true);
                if ($hero && $pattern === 'hero_cover' && $this->style) {
                    $this->responsive($root, 'container', 'min_height', [self::slider(570), self::slider(490), self::slider(390)]);
                    $this->put($root, 'container', 'flex_justify_content', 'center');
                }
                $root_gap = $this->create_plan ? max(22, $spacing['gap']) : 36;
                $this->responsive($root, 'container', 'flex_gap', [self::gap($root_gap), self::gap(min($root_gap, 28)), self::gap(min($root_gap, 24))], true);
                $body = ['_title' => $label . ' · composition'];
                $this->put($body, 'container', 'content_width', 'full', true);
                $this->put($body, 'container', 'width', self::slider(100, '%'), true);
                if ($this->create_plan) {
                    $row = $reverse ? 'row-reverse' : 'row';
                    $this->responsive($body, 'container', 'flex_direction', [$row, $stack_tablet ? 'column' : $row, 'column'], true);
                } else $this->put($body, 'container', 'flex_direction', 'row', true);
                $this->put($body, 'container', 'flex_wrap', 'wrap', true);
                $body_align = $split && $pattern !== 'editorial_columns' || in_array($pattern, ['split', 'asymmetric', 'content'], true);
                $this->put($body, 'container', 'flex_align_items', $body_align ? 'center' : 'stretch');
                $align_left = $this->create_plan && ($grid || ($align === 'left' && $pattern !== 'hero_centered'));
                $this->put($body, 'container', 'flex_justify_content', $align_left ? 'flex-start' : 'center');
                $this->responsive($body, 'container', 'flex_gap', [self::gap($spacing['gap']), self::gap(24), self::gap(20)], true);
                $compiledColumns = $this->columns($columns, $pattern, $fg, $bg, $hero && !$this->primary_heading, $index, $geometry);
                if (is_wp_error($compiledColumns)) return $compiledColumns;
                if ($stacked) {
                    $body = $this->stacked_body($body, $compiledColumns, $pattern, $bg, $index);
                    if (is_wp_error($body)) return $body;
                } else {
                    $body = $this->node('container', $body, $compiledColumns, true);
                }
                $children = [];
                if ($header) $children[] = $this->group($label . ' · heading', $header, $align, $alignment['mobile_align']);
                $children[] = $body;
                if ($footer) $children[] = $this->group($label . ' · action', $footer, $align, $alignment['mobile_align']);
                return $this->node('container', $root, $children);
            }
            // Classic sections retain the documented section -> column -> inner section hierarchy.
            $this->put($root, 'section', 'layout', 'boxed');
            $this->put($root, 'section', 'content_width', self::slider($spacing['content_width']));
            $this->put($root, 'section', 'gap', 'no');
            $compiledColumns = $this->columns($columns, $pattern, $fg, $bg, $hero && !$this->primary_heading, $index, $geometry);
            if (is_wp_error($compiledColumns)) return $compiledColumns;
            $innerSettings = [];
            $this->put($innerSettings, 'section', 'layout', 'full_width');
            $this->put($innerSettings, 'section', 'gap', 'no');
            if ($reverse && count($compiledColumns) === 2 && $this->caps->control('section', 'reverse_order_mobile')) {
                $compiledColumns = array_reverse($compiledColumns);
                $this->put($innerSettings, 'section', 'reverse_order_mobile', 'reverse-mobile');
                if ($stack_tablet) $this->put($innerSettings, 'section', 'reverse_order_tablet', 'reverse-tablet');
            }
            $rows = [];
            foreach (array_chunk($compiledColumns, $per_row) as $row) $rows[] = $this->node('section', $innerSettings, $row, true);
            $wrapper = ['_column_size' => 100, '_inline_size' => null];
            $this->put($wrapper, 'column', 'padding', self::edges(0));
            $this->responsive($wrapper, 'column', 'space_between_widgets', [18, 16, 14]);
            return $this->node('section', $root, [$this->node('column', $wrapper, array_merge($header, $rows, $footer))]);
        } catch (\DomainException $error) {
            error_log('Cort AI Page Builder visual control: ' . $error->getMessage());
            return Support::error('visual_control', __('The installed Elementor does not expose a required layout control. This proposal was not saved.', 'cort-ai-studio'));
        }
    }

    private function columns(array $columns, string $pattern, string $foreground, string $background, bool $hero, int $sectionIndex, array $geometry): array|WP_Error
    {
        $count = count($columns); $out = [];
        foreach ($columns as $column) if (!is_array($column) || !is_array($column['widgets'] ?? null) || !array_is_list($column['widgets']) || !$column['widgets'] || count($column['widgets']) > 12) return $this->error();
        $weights = array_map(static fn(array $c): float => is_int($c['width'] ?? null) && $c['width'] >= 20 && $c['width'] <= 80 ? (float) $c['width'] : 100 / $count, $columns);
        if ($pattern === 'asymmetric' && $count === 2 && empty($columns[0]['width']) && empty($columns[1]['width'])) $weights = [58, 42];
        $per_row = $geometry['per_row'];
        $grid = $this->create_plan && in_array($pattern, CreatePagePlan::GRIDS, true);
        $split = $this->create_plan && in_array($pattern, CreatePagePlan::SPLITS, true);
        if (($split || $pattern === 'editorial_columns') && $count === 2) {
            $weights = match ($geometry['split_ratio'] ?? 'balanced') {
                'media_wide' => $pattern === 'image_feature' ? [36, 64] : [42, 58],
                'text_wide' => [62, 38],
                default => in_array($pattern, ['editorial_columns', 'image_feature'], true) ? [39, 61] : [50, 50],
            };
        }
        if ($pattern === 'cta_band' && $count === 2) $weights = [68, 32];
        $weightTotal = $grid ? $weights[0] * $per_row : array_sum($weights);
        $featured = $grid && in_array($pattern, ['cards', 'features', 'service_showcase'], true) && ($geometry['card_layout'] ?? '') === 'featured_first';
        foreach ($columns as $i => $column) {
            $scope = $this->layout === 'flexbox' ? 'container' : 'column';
            $settings = ['_title' => 'Composition ' . ($i + 1)];
            $surface = $column['surface'] ?? (in_array($pattern, ['cards', 'features'], true) ? 'card' : 'none');
            if (!in_array($surface, $this->create_plan ? ['none', 'filled', 'outlined', 'open', 'step'] : ['none', 'card', 'image-overlay'], true)) return $this->error();
            if ($i > 0) $surface = match ($pattern) {
                'benefits_list' => 'divided',
                'timeline' => 'timeline_item',
                'process_alternating' => $this->layout === 'flexbox' ? 'none' : 'step',
                default => $surface,
            };
            $bg = in_array($surface, ['card', 'filled'], true) ? $this->direction['palette']['surface'] : $background;
            $fg = DesignDirection::contrast($foreground, $bg) >= 4.5 ? $foreground : $this->readable($bg);
            if ($this->layout === 'flexbox') {
                $this->put($settings, $scope, 'content_width', 'full', true);
                $this->put($settings, $scope, 'flex_direction', 'column', true);
                $this->put($settings, $scope, 'flex_justify_content', $split || in_array($pattern, ['split', 'asymmetric'], true) ? 'center' : 'flex-start');
                $component_gap = $this->style ? (int) round($this->direction['spacing']['gap'] * .62) : 18;
                $this->responsive($settings, $scope, 'flex_gap', [self::gap($component_gap), self::gap(min(16, $component_gap)), self::gap(min(14, $component_gap))], true);
                $gap = $this->direction['spacing']['gap'];
                $fraction = $weights[$i] / $weightTotal;
                $capacity = $per_row;
                if ($featured) {
                    $capacity = $i < 2 ? 2 : min($per_row, max(1, $count - 2));
                    $fraction = $i === 0 ? .59 : ($i === 1 ? .41 : 1 / $capacity);
                }
                $width = $this->fraction_width($capacity, $fraction, $gap);
                $tablet = $count === 1 || $geometry['stack_tablet'] ? self::slider(100, '%') : self::slider('calc((100% - 24px) / 2)', 'custom');
                if ($this->create_plan && $count === 1 && in_array($pattern, ['hero_cover', 'hero_centered', 'content', 'highlight', 'editorial_columns', 'image_feature'], true)) {
                    $width = self::slider('min(100%, 760px)', 'custom');
                }
                $this->responsive($settings, $scope, 'width', [$width, $tablet, self::slider(100, '%')], true);
            } else {
                $settings += ['_column_size' => (int) floor(100 / $per_row), '_inline_size' => null];
                $this->put($settings, $scope, '_inline_size', $per_row === 1 ? 100 : round($weights[$i] / $weightTotal * 100, 3));
                $this->put($settings, $scope, '_inline_size_tablet', $geometry['stack_tablet'] ? 100 : ($count > 2 ? 50 : 100 / $count));
                $this->put($settings, $scope, '_inline_size_mobile', 100);
                $this->responsive($settings, $scope, 'space_between_widgets', [18, 16, 14]);
                $gutter = (int) round($this->direction['spacing']['gap'] / 2);
                $this->responsive($settings, $scope, 'margin', [self::edges(0, $gutter), array_replace(self::edges(0, 12), ['bottom' => $count > 2 ? '24' : '0', 'isLinked' => false]), array_replace(self::edges(0), ['bottom' => '20', 'isLinked' => false])]);
                $this->put($settings, $scope, 'content_position', in_array($pattern, ['split', 'asymmetric'], true) ? 'center' : 'top');
            }
            if ($this->create_plan) {
                $this->item_surface($settings, $scope, $surface, $bg, $column);
            } elseif ($surface !== 'none') {
                $this->background($settings, $scope, $bg);
                $this->responsive($settings, $scope, 'padding', [self::edges(30), self::edges(24), self::edges(22)], true);
                $this->put($settings, $scope, 'border_radius', self::edges($this->direction['spacing']['radius']), true);
                $this->put($settings, $scope, 'border_border', 'solid');
                $this->put($settings, $scope, 'border_width', self::edges(1));
                $this->put($settings, $scope, 'border_color', '#DDE3DF');
                $this->shadow($settings, $scope, 'box_shadow', 18, 42, .09);
                $this->shadow($settings, $scope, 'box_shadow_hover', 24, 54, .16);
                if ($surface === 'image-overlay') {
                    $ref = (string) ($column['media_ref'] ?? '');
                    $subject = (string) ($column['image_subject'] ?? '');
                    $image = $this->media->choose($ref, $subject, 'card background', true);
                    if (!$image['placeholder']) {
                        unset($image['placeholder']);
                        $this->put($settings, $scope, 'background_image', $image, true);
                        $this->put($settings, $scope, 'background_size', 'cover');
                        $this->put($settings, $scope, 'background_overlay_background', 'classic');
                        $this->put($settings, $scope, 'background_overlay_color', '#101916');
                        $this->put($settings, $scope, 'background_overlay_opacity', self::slider(.78));
                        $fg = '#FFFFFF';
                        $bg = '#101916';
                    } elseif ($this->caps->status('image')['authoring']) {
                        array_unshift($column['widgets'], ['type' => 'image', 'media_ref' => $ref, 'image_subject' => $subject, 'image_role' => 'card background']);
                    }
                }
                if ($this->direction['motion'] === 'subtle') $this->hover($settings, $scope, 'lift');
            } else $this->put($settings, $scope, 'padding', self::edges(0));
            $align = in_array($column['align'] ?? '', ['left', 'center', 'right'], true) ? $column['align'] : (in_array($pattern, ['centered', 'background', 'overlay', 'cta'], true) ? 'center' : 'left');
            if ($this->create_plan) $align = $pattern === 'cta_band' && $i === 1 ? 'right' : $geometry['align'];
            $mobile_align = $geometry['mobile_align'] ?? $align;
            $this->alignment($settings, $scope, $align, $mobile_align, $geometry['stack_tablet']);
            $widgets = [];
            foreach ($column['widgets'] as $w => $input) {
                if (!is_array($input)) return $this->error();
                if (empty($input['align'])) $input['align'] = $align;
                if ($this->create_plan) {
                    $input['mobile_align'] = $mobile_align;
                    if ($geometry['stack_tablet']) $input['tablet_align'] = $mobile_align;
                    $input['secondary_entrance'] = $geometry['entrance'] === 'secondary' && $i < 4;
                    if (in_array($input['type'] ?? '', ['image', 'image-box'], true)) $input['image_context'] = $featured && $i === 0 ? 'featured_card' : $pattern;
                }
                $inputs = $this->compatible_inputs($input);
                if (is_wp_error($inputs)) return $inputs;
                foreach ($inputs as $part) {
                    $compiled = $this->widget($part, $fg, $bg, $hero, $sectionIndex, $w);
                    if (is_wp_error($compiled)) return $compiled;
                    $widgets[] = $compiled;
                    if (count($widgets) > 48) return $this->error();
                }
            }
            if (!$this->create_plan && $this->direction['motion'] === 'subtle') $this->entrance($settings, $scope, $i * 90);
            $out[] = $this->node($scope, $settings, $widgets, $scope === 'container');
        }
        return $out;
    }

    private function fraction_width(int $columns, float $fraction, int $gap): array
    {
        if ($columns === 1) return self::slider(100, '%');
        $reserved = ($columns - 1) * $gap;
        return self::slider('calc((100% - ' . $reserved . 'px) * ' . round($fraction, $this->create_plan ? 6 : 4) . ')', 'custom');
    }

    private function stacked_body(array $settings, array $columns, string $pattern, string $bg, int $section_index): array|WP_Error
    {
        $lead = array_shift($columns);
        $gap = $this->direction['spacing']['gap'];
        if ($pattern !== 'process_alternating') {
            $this->responsive($settings, 'container', 'flex_direction', ['row', 'column', 'column'], true);
            $this->put($settings, 'container', 'flex_align_items', 'flex-start');
            $this->put($settings, 'container', 'flex_justify_content', 'flex-start');
            $lead['settings']['_title'] = __('Introduction', 'cort-ai-studio');
            $list = ['_title' => $pattern === 'timeline' ? __('Timeline', 'cort-ai-studio') : __('Benefits', 'cort-ai-studio')];
            $this->put($list, 'container', 'content_width', 'full', true);
            $this->put($list, 'container', 'flex_direction', 'column', true);
            $this->put($list, 'container', 'flex_gap', self::gap(0), true);
            $this->responsive($lead['settings'], 'container', 'width', [$this->fraction_width(2, .37, $gap), self::slider(100, '%'), self::slider(100, '%')], true);
            $this->responsive($list, 'container', 'width', [$this->fraction_width(2, .63, $gap), self::slider(100, '%'), self::slider(100, '%')], true);
            return $this->node('container', $settings, [$lead, $this->node('container', $list, $columns, true)], true);
        }

        $this->responsive($settings, 'container', 'flex_direction', ['column', 'column', 'column'], true);
        $this->put($settings, 'container', 'flex_justify_content', 'flex-start');
        $lead['settings']['_title'] = __('Process introduction', 'cort-ai-studio');
        $rows = [$lead];
        foreach ($columns as $i => $column) {
            $row = $this->process_row($column, $i, $bg, $gap, $section_index);
            if (is_wp_error($row)) return $row;
            $rows[] = $row;
        }
        return $this->node('container', $settings, $rows, true);
    }

    private function process_row(array $copy, int $index, string $bg, int $gap, int $section_index): array|WP_Error
    {
        $visual = null;
        foreach ($copy['elements'] as $i => $widget) {
            if (($widget['widgetType'] ?? '') !== 'image') continue;
            $visual = $widget;
            array_splice($copy['elements'], $i, 1);
            break;
        }

        $visual_settings = ['_title' => $visual ? __('Step image', 'cort-ai-studio') : __('Step number', 'cort-ai-studio')];
        $this->put($visual_settings, 'container', 'content_width', 'full', true);
        $this->put($visual_settings, 'container', 'flex_direction', 'column', true);
        $this->put($visual_settings, 'container', 'flex_justify_content', 'center');
        if (!$visual) {
            foreach ($copy['elements'] as $i => $widget) {
                if (($widget['widgetType'] ?? '') !== 'heading' || ($widget['settings']['header_size'] ?? '') !== 'p') continue;
                if (ctype_digit($widget['settings']['title'] ?? '')) array_splice($copy['elements'], $i, 1);
                break;
            }
            $accent = $this->direction['palette']['accent'];
            $tint = $this->mix($bg, $accent, .14);
            $number_color = DesignDirection::contrast($accent, $tint) >= 4.5 ? $accent : $this->readable($tint);
            $visual = $this->widget(['type' => 'heading', 'text' => sprintf('%02d', $index + 1), 'role' => 'step_number', 'align' => 'center'], $number_color, $tint, false, $section_index);
            if (is_wp_error($visual)) return $visual;
            $this->background($visual_settings, 'container', $tint);
            $this->put($visual_settings, 'container', 'border_radius', self::edges($this->direction['spacing']['radius']));
            $this->put($visual_settings, 'container', 'flex_align_items', 'center');
            $this->responsive($visual_settings, 'container', 'padding', [self::edges(24), self::edges(16), self::edges(12)]);
        }

        $row = ['_title' => sprintf(__('Step %d', 'cort-ai-studio'), $index + 1)];
        $this->put($row, 'container', 'content_width', 'full', true);
        $this->put($row, 'container', 'width', self::slider(100, '%'), true);
        $this->responsive($row, 'container', 'flex_direction', [$index % 2 === 0 ? 'row' : 'row-reverse', 'column', 'column'], true);
        $this->put($row, 'container', 'flex_align_items', 'stretch');
        $this->responsive($row, 'container', 'flex_gap', [self::gap($gap), self::gap(20), self::gap(14)], true);
        $visual_width = $visual['widgetType'] === 'image' ? .42 : .23;
        $this->responsive($visual_settings, 'container', 'width', [$this->fraction_width(2, $visual_width, $gap), self::slider(100, '%'), self::slider(100, '%')], true);
        $this->responsive($copy['settings'], 'container', 'width', [$this->fraction_width(2, 1 - $visual_width, $gap), self::slider(100, '%'), self::slider(100, '%')], true);
        $this->put($copy['settings'], 'container', 'flex_justify_content', 'center');
        $pane = $this->node('container', $visual_settings, [$visual], true);
        return $this->node('container', $row, $visual['widgetType'] === 'image' ? [$copy, $pane] : [$pane, $copy], true);
    }

    private function group(string $title, array $widgets, string $align, string $mobile_align): array
    {
        $settings = ['_title' => $title];
        $this->put($settings, 'container', 'content_width', 'full');
        $this->put($settings, 'container', 'width', self::slider(100, '%'));
        $this->put($settings, 'container', 'flex_direction', 'column');
        $this->put($settings, 'container', 'flex_gap', self::gap(14));
        if ($this->create_plan) $this->alignment($settings, 'container', $align, $mobile_align);
        else $this->put($settings, 'container', 'flex_align_items', $align === 'center' ? 'center' : 'flex-start');
        return $this->node('container', $settings, $widgets, true);
    }

    private function alignment(array &$settings, string $type, string $align, string $mobile, bool $stack_tablet = false): void
    {
        $key = $type === 'container' ? 'flex_align_items' : 'align';
        $value = static fn(string $align): string => match ($align) { 'center' => 'center', 'right' => 'flex-end', default => 'flex-start' };
        if ($this->create_plan) $this->responsive($settings, $type, $key, [$value($align), $value($stack_tablet ? $mobile : $align), $value($mobile)]);
        else $this->put($settings, $type, $key, $value($align));
    }

    private function item_surface(array &$settings, string $type, string $surface, string $bg, array $column): void
    {
        if ($surface === 'none' || $surface === 'open') {
            $this->put($settings, $type, 'padding', self::edges(0));
            return;
        }
        $palette = $this->direction['palette'];
        $rule = match ($surface) { 'step' => 'top', 'divided' => 'bottom', 'timeline_item' => 'left', default => '' };
        $padding = match ($surface) {
            'step', 'divided' => [self::edges(20, 0), self::edges(18, 0), self::edges(16, 0)],
            'timeline_item' => [self::edges(22, 26), self::edges(18, 22), self::edges(16, 18)],
            default => [self::edges(28), self::edges(22), self::edges(20)],
        };
        if (!$this->style && $surface === 'step') $padding = [self::edges(18, 0), self::edges(16, 0), self::edges(14, 0)];
        $this->responsive($settings, $type, 'padding', $padding);
        $weight = $this->style['border_weight'] ?? 1;
        $width = $rule === '' ? self::edges($weight) : array_replace(self::edges(0), [$rule => (string) ($surface === 'divided' ? $weight : max(2, $weight)), 'isLinked' => false]);
        $this->put($settings, $type, 'border_border', 'solid');
        $this->put($settings, $type, 'border_width', $width);
        $accent_rule = in_array($surface, ['step', 'timeline_item'], true);
        $border = $accent_rule && DesignDirection::contrast($palette['accent'], $bg) >= 3
            ? $palette['accent'] : $this->mix($bg, $this->readable($bg), $accent_rule ? .55 : .22);
        $this->color($settings, $type, 'border_color', $border);
        if ($rule !== '') return;
        $this->put($settings, $type, 'border_radius', self::edges($this->direction['spacing']['radius']));
        $shadow = $this->style['shadow_opacity'] ?? .11;
        if ($surface === 'filled') {
            $this->background($settings, $type, $bg);
            if ($shadow > 0) $this->shadow($settings, $type, 'box_shadow', 14, 36, $shadow);
        }
        if ($this->direction['motion'] !== 'subtle') return;
        foreach ($column['widgets'] as $widget) {
            if (empty($widget['link'])) continue;
            if ($shadow > 0) $this->shadow($settings, $type, 'box_shadow_hover', 16, 38, min(.22, $shadow + .04));
            $this->hover($settings, $type, 'lift');
            break;
        }
    }

    private function photo_background(array &$settings, string $type, array $image, string $overlay): void
    {
        $this->put($settings, $type, 'background_image', $image, true);
        $this->put($settings, $type, 'background_position', 'center center');
        $this->put($settings, $type, 'background_size', 'cover');
        $this->put($settings, $type, 'background_repeat', 'no-repeat');
        $this->put($settings, $type, 'background_overlay_background', 'classic', true);
        $this->put($settings, $type, 'background_overlay_color', $overlay, true);
        $this->put($settings, $type, 'background_overlay_opacity', self::slider($this->create_plan ? .76 : .72), true);
        $this->warnings[] = __('Text over photography uses a dark overlay. Verify contrast against the actual photo in the preview.', 'cort-ai-studio');
    }

    private function gradient(array &$settings, string $type, string $bg, string $fg, array $palette): void
    {
        $candidates = [$palette['surface'], $palette['accent'], $palette['dark']];
        foreach ($candidates as $candidate) {
            $stop = $this->mix($bg, $candidate, $this->style['gradient_mix'] ?? .22);
            if ($stop !== $bg && DesignDirection::contrast($fg, $stop) >= 4.5) break;
            $stop = $bg;
        }
        $this->put($settings, $type, 'background_background', 'gradient');
        // Elementor interpolates both colors inside the angle control's gradient declaration.
        // Literal stops keep that composite declaration valid in the frontend and editor.
        unset($settings['__globals__']['background_color']);
        if (empty($settings['__globals__'])) unset($settings['__globals__']);
        $this->put($settings, $type, 'background_color_b', $stop);
        $this->put($settings, $type, 'background_gradient_angle', self::slider(135, 'deg'));
    }

    private function mix(string $start, string $end, float $amount): string
    {
        $first = sscanf($start, '#%02x%02x%02x');
        $last = sscanf($end, '#%02x%02x%02x');
        $channels = array_map(static fn(int $a, int $b): int => (int) round($a + ($b - $a) * $amount), $first, $last);
        return sprintf('#%02X%02X%02X', ...$channels);
    }

    private function compatible_inputs(array $input): array|WP_Error
    {
        $type = $input['type'] ?? '';
        if (!is_string($type) || !isset(WidgetContracts::all()[$type])) return Support::error('widget', __('This widget has no reviewed classic authoring contract. Atomic and arbitrary widgets cannot be generated.', 'cort-ai-studio'));
        $status = $this->caps->status($type);
        if ($this->create_plan && !$status['authoring'] && in_array($type, ['image', 'icon'], true)) {
            $this->warnings[] = __('A secondary visual was omitted because its native widget is unavailable.', 'cort-ai-studio');
            return [];
        }
        $fallback = !$status['authoring'] || ($this->direction['motion'] === 'none' && in_array($type, ['animated-headline', 'flip-box'], true));
        $entries = ClassicWidgets::entries($input);
        if (is_wp_error($entries)) return $entries;
        $photo = ['media_ref' => Blueprint::plain($input['media_ref'] ?? '', 100),
            'image_subject' => Blueprint::plain($input['image_subject'] ?? '', 180)];
        $photo_role = 'content';
        if (in_array($type, ['gallery', 'image-gallery', 'image-carousel'], true)) {
            $photo_role = 'gallery';
            $photos = array_values(array_filter($entries, [self::class, 'has_photo']));
            $refs = $input['items'] ?? [];
            if (!is_array($refs) || !array_is_list($refs) || count($refs) > 8 || count(array_filter($refs, 'is_string')) !== count($refs)) return $this->error();
            if ($refs) {
                $subject = $photo['image_subject'] ?: Blueprint::plain($input['text'] ?? '', 180);
                $entries = array_map(static fn(string $ref): array => ['media_ref' => $ref, 'image_subject' => $subject], $refs);
                foreach ($photos as $placement) {
                    if ($placement['media_ref'] === '' || !in_array($placement['media_ref'], $refs, true)) $entries[] = $placement;
                }
                if (count($entries) > 8) return $this->error();
                $only_refs = count($entries) === count($refs);
                $missing = $this->missing_photos($entries, $photo_role);
                $fallback = $fallback || $missing || !$only_refs;
                if (!$missing && $only_refs && $fallback && $type !== 'image-carousel' && $this->caps->status('image-carousel')['authoring']) {
                    $this->warnings[] = __('The gallery uses the available native Image Carousel widget.', 'cort-ai-studio');
                    return [array_replace($input, ['type' => 'image-carousel'])];
                }
            } else {
                $entries = $photos ?: [$photo];
                $fallback = true;
            }
        } elseif ($type === 'slides') {
            $photo_role = 'slide';
            $photos = array_filter($entries, [self::class, 'has_photo']);
            if ($photos) $fallback = $fallback || !$this->caps->field($type, 'slides', 'background_image') || $this->missing_photos($photos, $photo_role);
        } elseif ($type === 'image-box' || ($type === 'call-to-action' && self::has_photo($photo))) {
            $photo_role = $type === 'image-box' ? 'content' : 'call to action';
            $fallback = $fallback || $this->missing_photos([$photo], $photo_role);
        } elseif ($type === 'flip-box' && (self::has_photo($photo) || array_filter($entries, [self::class, 'has_photo']))) {
            $fallback = true;
        }
        if (!$fallback) return [$input];
        if (!isset(WidgetContracts::fallbacks()[$type])) return Support::error('widget_capability', sprintf(__('Widget %1$s cannot be generated: %2$s Configure a compatible component in Elementor.', 'cort-ai-studio'), $type, $status['reason']));
        $this->warnings[] = sprintf(__('Widget %1$s uses an editable classic alternative (%2$s): native controls, media or the selected motion style require it.', 'cort-ai-studio'), $type, WidgetContracts::fallbacks()[$type]);
        if ($type === 'animated-headline') return [array_replace($input, ['type' => 'heading'])];
        if (in_array($type, ['image-box', 'call-to-action', 'flip-box'], true)) {
            $entries = [
                $photo + ['title' => Blueprint::plain($input['text'] ?? '', 180), 'text' => Blueprint::plain($input['description'] ?? '', 3500)],
                ...($type === 'flip-box' ? array_slice($entries, 0, 1) : []),
            ];
            $last = count($entries) - 1;
            if ($type !== 'image-box') $entries[$last]['button_text'] = Blueprint::plain($input['button_text'] ?? '', 100);
            $entries[$last]['link'] = Blueprint::url($input['link'] ?? '');
            if ($entries[$last]['link'] === false) return $this->error();
        } elseif ($type === 'counter') {
            $value = $input['counter_value'] ?? null;
            if (!is_int($value) || $value < 0 || $value > 10000000) return $this->error();
            $entries = [['title' => Blueprint::plain($input['counter_prefix'] ?? '', 30) . $value . Blueprint::plain($input['counter_suffix'] ?? '', 30), 'text' => Blueprint::plain($input['text'] ?? '', 180)]];
        }
        if (!$entries) return $this->error();
        $out = [];
        $use_image = $this->caps->status('image')['authoring'];
        foreach ($entries as $entry) {
            $base = array_intersect_key($input, array_flip(['align', 'tablet_align', 'mobile_align']))
                + ['link' => '', 'heading_tag' => 'h3', 'role' => 'card_title', 'animation' => 'none'];
            if ($use_image && ($type === 'image-box' || $photo_role === 'gallery' || self::has_photo($entry))) {
                $out[] = array_replace($base, [
                    'type' => 'image', 'media_ref' => $entry['media_ref'], 'image_subject' => $entry['image_subject'], 'image_role' => $photo_role,
                    'image_treatment' => $input['image_treatment'] ?? 'landscape', 'image_context' => $input['image_context'] ?? '',
                    'link' => $type === 'image-box' ? $entry['link'] : '',
                ]);
            }
            if (($entry['title'] ?? '') !== '') $out[] = array_replace($base, ['type' => 'heading', 'text' => $entry['title'], 'link' => $entry['link'] ?? '']);
            if (($entry['text'] ?? '') !== '') $out[] = array_replace($base, ['type' => 'text-editor', 'text' => $entry['text'], 'role' => 'body']);
            if (($entry['button_text'] ?? '') !== '') $out[] = array_replace($base, ['type' => 'button', 'text' => $entry['button_text'], 'link' => $entry['link'], 'role' => 'primary_button']);
        }
        return $out ?: $this->error();
    }

    private static function has_photo(array $input): bool
    {
        return !empty($input['media_ref']) || !empty($input['image_subject']);
    }

    private function missing_photos(array $slots, string $role): bool
    {
        // Test all placements without consuming the original selector's attachments or billable references.
        $media = clone $this->media;
        foreach ($slots as $slot) {
            if ($media->choose($slot['media_ref'], $slot['image_subject'], $role)['placeholder']) return true;
        }
        return false;
    }

    private function widget(array $input, string $fg, string $bg, bool $hero, int $sectionIndex, int $index = 0): array|WP_Error
    {
        $type = $input['type'] ?? '';
        if (!is_string($type) || !in_array($type, $this->caps->widgets(), true)) return Support::error('widget', __('The design requested a widget not supported by the installed Elementor capabilities.', 'cort-ai-studio'));
        $text = Blueprint::plain($input['text'] ?? '', 7000);
        $description = Blueprint::plain($input['description'] ?? '', 3500);
        $role = $input['role'] ?? ($type === 'heading' ? ($hero && $index === 0 ? 'display' : 'title') : ($type === 'button' ? 'primary_button' : 'body'));
        if (!in_array($role, ['display', 'title', 'card_title', 'body', 'eyebrow', 'caption', 'primary_button', 'secondary_button', 'step_number'], true)) return $this->error();
        $settings = [];
        $tag = $input['heading_tag'] ?? ($role === 'display' && $hero ? 'h1' : 'h2');
        if (!in_array($tag, ['h1', 'h2', 'h3', 'h4'], true)) return $this->error();
        if ($hero && $role === 'display') $tag = 'h1';
        if ($tag === 'h1' && (!$hero || $role === 'eyebrow' || $this->primary_heading)) { $tag = 'h2'; $this->warnings[] = __('An extra H1 was normalized to H2 to preserve the heading hierarchy.', 'cort-ai-studio'); }
        if (in_array($role, ['eyebrow', 'caption', 'step_number'], true)) $tag = 'p';
        if (in_array($type, ['heading', 'animated-headline'], true) && $tag === 'h1') $this->primary_heading = true;
        $link = Blueprint::url($input['link'] ?? '');
        if ($link === false) return $this->error();
        $image = null;
        $placeholder = false;
        if (in_array($type, ['image', 'image-box'], true)) {
            $image = $this->media->choose((string) ($input['media_ref'] ?? ''), (string) ($input['image_subject'] ?? $text), $input['image_role'] ?? ($hero && $type === 'image' ? 'hero' : 'content'));
        }
        switch ($type) {
            case 'heading': $settings += ['title' => esc_html($text), 'header_size' => $tag]; break;
            case 'text-editor': $settings['editor'] = implode('', array_map(static fn(string $line): string => '<p>' . esc_html($line) . '</p>', preg_split('/\r?\n+/', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [])); break;
            case 'button':
                $settings['text'] = $text;
                if (!empty($input['pending_cta']) && $link === '') $settings['_title'] = sprintf(__('Button awaiting destination · %s', 'cort-ai-studio'), $text);
                break;
            case 'image': case 'image-box':
                $placeholder = $image['placeholder']; unset($image['placeholder']);
                $settings['image'] = $image; $settings['image_size'] = 'large';
                if ($type === 'image-box') $settings += ['title_text' => esc_html($text), 'description_text' => esc_html($description), 'title_size' => 'h3'];
                else {
                    $this->put($settings, $type, 'width', self::slider(100, '%'), !$this->style);
                    $treatment = $input['image_treatment'] ?? 'landscape';
                    if (!in_array($treatment, ['landscape', 'portrait', 'square', 'natural'], true)) return $this->error();
                    if ($treatment !== 'natural' && (!$this->create_plan || $this->caps->supports('image', ['height' => self::slider(360), 'object-fit' => 'cover']))) {
                        $height = match ($treatment) { 'portrait' => 540, 'square' => 350, default => $hero ? 470 : 360 };
                        $heights = match ($input['image_context'] ?? '') {
                            'team' => [360, 320, 350],
                            'service_showcase' => $treatment === 'portrait' ? [340, 290, 310] : [230, 215, 230],
                            'featured_card' => [300, 230, 250],
                            'process_alternating' => [285, 265, 240],
                            'image_feature' => [$treatment === 'portrait' ? 540 : 460, 360, 290],
                            default => [$height, min($height, 370), $treatment === 'square' ? 300 : 280],
                        };
                        $this->responsive($settings, $type, 'height', array_map(self::slider(...), $heights), !$this->create_plan);
                        $this->put($settings, $type, 'object-fit', 'cover', true);
                    }
                    $this->put($settings, $type, 'image_border_radius', self::edges($this->direction['spacing']['radius']), !$this->create_plan);
                    if ($placeholder) $settings += ImagePlaceholder::settings(Text::plain($input['image_subject'] ?? $text, 120), $treatment);
                }
                break;
            case 'icon': case 'icon-box':
                $icon = in_array($input['icon'] ?? '', Blueprint::ICONS, true) ? $input['icon'] : 'check-circle';
                $settings['selected_icon'] = ['value' => 'fas fa-' . $icon, 'library' => 'fa-solid'];
                if ($type === 'icon-box') $settings += ['title_text' => esc_html($text), 'description_text' => esc_html($description), 'title_size' => 'h3'];
                $this->color($settings, $type, 'primary_color', DesignDirection::contrast($this->direction['palette']['accent'], $bg) >= 3 ? $this->direction['palette']['accent'] : $fg);
                if ($this->create_plan && $type === 'icon') $this->put($settings, $type, 'size', self::slider(25));
                break;
            case 'image-carousel':
                $images = [];
                $subject = Blueprint::plain($input['image_subject'] ?? '', 180) ?: $text;
                foreach (array_slice(is_array($input['items'] ?? null) ? $input['items'] : [], 0, 8) as $ref) {
                    if (!is_string($ref)) return $this->error();
                    $item = $this->media->choose($ref, $subject, 'gallery');
                    unset($item['placeholder']); $images[] = $item;
                }
                if (!$images) return Support::error('gallery', __('A gallery needs image references. Use image widgets with placeholders when media is missing.', 'cort-ai-studio'));
                $settings['carousel'] = $images; $this->put($settings, $type, 'autoplay', ($this->caps->control($type, 'autoplay')['type'] ?? '') === 'switcher' ? '' : 'no', true);
                $this->put($settings, $type, 'thumbnail_size', 'large');
                $this->put($settings, $type, 'slides_to_show', '3'); $this->put($settings, $type, 'slides_to_show_tablet', '2'); $this->put($settings, $type, 'slides_to_show_mobile', '1');
                $this->put($settings, $type, 'navigation', 'both');
                $this->put($settings, $type, 'image_spacing', 'custom');
                $this->responsive($settings, $type, 'image_spacing_custom', [self::slider(24), self::slider(20), self::slider(16)]);
                $this->put($settings, $type, 'image_border_radius', self::edges($this->direction['spacing']['radius']));
                break;
            default:
                $classic = new ClassicWidgets($this->caps, $this->media, $this->direction);
                $settings = $classic->compile($input, $fg, $bg, $tag);
                if (is_wp_error($settings)) return $settings;
                $this->warnings = array_merge($this->warnings, $classic->warnings);
        }
        if ($link !== '' && in_array($type, ['heading', 'button', 'image', 'image-box', 'icon-box'], true)) {
            $settings['link'] = ['url' => $link, 'is_external' => '', 'nofollow' => ''];
            if ($type === 'image') $this->put($settings, $type, 'link_to', 'custom');
        }
        $align = in_array($input['align'] ?? '', ['left', 'center', 'right'], true) ? $input['align'] : 'left';
        $this->responsive($settings, $type, 'align', [$align, $input['tablet_align'] ?? $align, $input['mobile_align'] ?? $align]);
        $size = match ($role) {
            'display' => $this->direction['typography']['display'],
            'title' => $tag === 'h3' ? 26 : $this->direction['typography']['heading'],
            'card_title' => $this->style ? max(22, min(30, (int) round($this->direction['typography']['heading'] * .62))) : 26,
            'eyebrow', 'caption' => 14,
            'step_number' => 54,
            default => $this->direction['typography']['body'],
        };
        $this->typography($settings, $type, $role, $size);
        $key = match ($type) { 'heading' => 'title_color', 'button' => 'button_text_color', 'icon', 'icon-box' => 'primary_color', 'image-box' => 'title_color', default => 'text_color' };
        if (!in_array($type, ['icon', 'icon-box'], true)) $this->color($settings, $type, $key, DesignDirection::contrast($fg, $bg) >= 4.5 ? $fg : $this->readable($bg));
        if (in_array($type, ['icon-box', 'image-box'], true)) {
            $this->color($settings, $type, 'title_color', $fg);
            $this->color($settings, $type, 'description_color', $fg);
            $this->typography($settings, $type, 'title', 25, 'title_typography');
            $this->typography($settings, $type, 'body', 17, 'description_typography');
        }
        if ($type === 'call-to-action') {
            $this->typography($settings, $type, 'title', 32, 'title_typography');
            $this->typography($settings, $type, 'body', 18, 'description_typography');
        }
        foreach (match ($type) {
            'icon-list' => [['body', 18, 'icon_typography']],
            'accordion', 'toggle' => [['card_title', 22, 'title_typography'], ['body', 18, 'content_typography']],
            'tabs' => [['card_title', 22, 'tab_typography'], ['body', 18, 'content_typography']],
            'counter' => [['display', 48, 'number_typography'], ['body', 18, 'title_typography']],
            'slides' => [['title', 36, 'heading_typography'], ['body', 18, 'description_typography']],
            'form' => [['body', 18, 'field_typography'], ['body', 16, 'label_typography']],
            'flip-box' => [['card_title', 26, 'title_typography_a'], ['card_title', 26, 'title_typography_b'], ['body', 18, 'description_typography_a'], ['body', 18, 'description_typography_b']],
            'animated-headline' => [[$role, $size, 'title_typography'], [$role, $size, 'words_typography']],
            default => [],
        } as [$visualRole, $visualSize, $group]) $this->typography($settings, $type, $visualRole, $visualSize, $group);
        if ($type === 'button') {
            $secondary = $role === 'secondary_button';
            $buttonBg = $secondary ? $bg : $this->direction['palette']['accent'];
            if (!$secondary && DesignDirection::contrast($buttonBg, $bg) < 3) $buttonBg = DesignDirection::contrast($this->direction['palette']['surface'], $bg) >= 3 ? $this->direction['palette']['surface'] : $this->readable($bg);
            $ink = $this->direction['palette']['accent_ink'];
            $buttonFg = $secondary ? $fg : (($this->create_plan && $buttonBg === $this->direction['palette']['accent'] && DesignDirection::contrast($ink, $buttonBg) >= 4.5) ? $ink : $this->readable($buttonBg));
            $this->color($settings, $type, 'background_color', $buttonBg, true);
            $this->color($settings, $type, 'button_text_color', $buttonFg, true);
            $this->put($settings, $type, 'border_border', 'solid'); $this->put($settings, $type, 'border_width', self::edges(1)); $this->color($settings, $type, 'border_color', $secondary ? $fg : $buttonBg);
            $this->put($settings, $type, 'border_radius', self::edges($this->style['button_radius'] ?? match ($this->direction['button_style']) { 'pill' => 50, 'square' => 0, default => 10 }), true);
            $this->responsive($settings, $type, 'text_padding', [self::edges(16, 28), self::edges(15, 24), self::edges(15, 22)], true);
            if (empty($input['pending_cta']) || $link !== '') {
                $hoverBg = $this->create_plan ? $this->mix($buttonBg, $buttonFg, .12) : $this->direction['palette']['dark'];
                $this->put($settings, $type, 'button_background_hover_background', 'classic');
                $this->color($settings, $type, 'button_background_hover_color', $hoverBg, !$this->create_plan);
                $this->color($settings, $type, 'hover_color', $this->readable($hoverBg), !$this->create_plan);
                $this->put($settings, $type, 'button_hover_border_color', $hoverBg);
                $duration_key = $this->style && $this->caps->control($type, 'button_hover_transition_duration')
                    ? 'button_hover_transition_duration' : 'hover_transition_duration';
                $this->put($settings, $type, $duration_key, self::slider($this->create_plan && $this->direction['motion'] === 'none' ? 0 : .2, 's'));
            }
            if (!$this->create_plan) $this->put($settings, $type, 'align_mobile', 'justify');
        }
        if ($type === 'image' && $this->direction['motion'] === 'subtle' && ($input['hover'] ?? 'none') === 'zoom') $this->put($settings, $type, 'hover_animation', 'grow');
        $animate = $this->create_plan
            ? $sectionIndex > 0 && !empty($input['secondary_entrance']) && $link === '' && in_array($type, ['image', 'icon'], true)
            : ($input['animation'] ?? 'none') !== 'none' && !in_array($type, ['image-carousel', 'animated-headline'], true);
        if ($this->direction['motion'] === 'subtle' && $animate && !$placeholder) $this->entrance($settings, $type, $this->create_plan ? min(180, $index * 60) : min(240, $index * 70));
        if ($this->layout === 'flexbox') $this->put($settings, $type, '_margin', self::edges(0));
        $node = $this->node('widget', $settings, []); unset($node['isInner']); $node['widgetType'] = $type;
        return $node;
    }

    private function typography(array &$settings, string $type, string $role, int $size, string $group = 'typography'): void
    {
        if (!$this->caps->control($type, $group . '_typography')) return;
        $heading = in_array($role, ['display', 'title', 'card_title', 'eyebrow', 'step_number'], true);
        $font = $this->direction['typography'][$heading ? 'heading_font' : 'body_font'];
        $use_global_group = $role === 'body' || (!$this->style && $role === 'title');
        if ($this->create_plan && $font !== '' && $use_global_group && !empty($this->caps->control($type, $group . '_typography')['global']['active'])) {
            $settings['__globals__'][$group . '_typography'] = 'globals/typography?id=' . $font;
            return;
        }
        $this->put($settings, $type, $group . '_typography', 'custom');
        $family = ($this->kit['fonts'][$font]['family'] ?? '') ?: ($this->style[$heading ? 'heading_font_family' : 'body_font_family'] ?? '');
        if ($family !== '') $this->put($settings, $type, $group . '_font_family', $family);
        $weight = $this->kit['fonts'][$font]['weight'] ?? '';
        $button = in_array($role, ['primary_button', 'secondary_button'], true);
        $weight = match (true) {
            $button && $this->style !== [] => '600',
            $role === 'display' && isset($this->style['display_weight']) => $this->style['display_weight'],
            $heading && isset($this->style['heading_weight']) => $this->style['heading_weight'],
            isset($this->style['body_weight']) => $this->style['body_weight'],
            default => $weight ?: ($heading ? '700' : ($button ? '600' : '400')),
        };
        $this->put($settings, $type, $group . '_font_weight', $weight);
        $tablet = $role === 'display' ? 48 : 34;
        $mobile = $role === 'display' ? 38 : ($role === 'title' ? 29 : 18);
        if ($this->style) {
            [$tablet, $mobile] = match ($role) {
                'display' => [(int) round($size * .75), min(42, (int) round($size * .59))],
                'title' => [(int) round($size * .86), min(34, (int) round($size * .74))],
                'card_title' => [min(26, $size), min(24, $size)],
                'step_number' => [40, 34],
                default => [min(20, $size), min(18, $size)],
            };
        }
        if ($this->caps->control($type, $group . '_font_size')) $this->responsive($settings, $type, $group . '_font_size', [self::slider($size), self::slider(min($size, $tablet)), self::slider(min($size, $mobile))]);
        $line_height = match ($role) {
            'display' => $this->style['display_line_height'] ?? 1.18,
            'body' => $this->style['body_line_height'] ?? 1.65,
            default => $heading ? ($this->style['heading_line_height'] ?? 1.18) : ($button ? 1.18 : 1.65),
        };
        $tracking = match ($role) {
            'display' => $this->style['display_tracking'] ?? -.8,
            'eyebrow' => $this->style['eyebrow_tracking'] ?? 1.8,
            default => $heading ? ($this->style['heading_tracking'] ?? -.35) : 0,
        };
        $this->put($settings, $type, $group . '_line_height', self::slider($line_height, 'em'));
        $this->put($settings, $type, $group . '_letter_spacing', self::slider($tracking));
    }

    private function background(array &$settings, string $type, string $color): void
    {
        $this->put($settings, $type, 'background_background', 'classic', true);
        $this->color($settings, $type, 'background_color', $color, true);
    }

    private function readable(string $background): string
    {
        return DesignDirection::readable($background, $this->create_plan);
    }

    private function color(array &$settings, string $type, string $key, string $color, bool $required = false): void
    {
        $this->put($settings, $type, $key, $color, $required);
        if (!$this->create_plan) return;
        unset($settings['__globals__'][$key]);
        $ref = $this->direction['color_refs'][$color] ?? '';
        $control = $this->caps->control($type, $key);
        // Color controls inherit global support from the control class unless they override it.
        if ($ref !== '' && ($control['type'] ?? '') === 'color' && ($control['global']['active'] ?? true)) {
            $settings['__globals__'][$key] = 'globals/colors?id=' . $ref;
        }
    }

    private function shadow(array &$settings, string $type, string $prefix, int $vertical, int $blur, float $opacity): void
    {
        $this->put($settings, $type, $prefix . '_box_shadow_type', 'yes');
        $this->put($settings, $type, $prefix . '_box_shadow', ['horizontal' => 0, 'vertical' => $vertical, 'blur' => $blur, 'spread' => -12, 'color' => 'rgba(17,35,28,' . $opacity . ')']);
    }

    private function hover(array &$settings, string $type, string $effect): void
    {
        if ($type !== 'container' || !$this->caps->control($type, '_transform_translateY_effect_hover')) return;
        $toggle = $this->caps->control($type, '_transform_translate_popover_hover')['return_value'] ?? '';
        if (!is_string($toggle) || $toggle === '') return;
        $this->put($settings, $type, '_transform_translate_popover_hover', $toggle);
        $this->put($settings, $type, '_transform_translateY_effect_hover', self::slider(-4));
        $this->put($settings, $type, '_transform_translateY_effect_hover_mobile', self::slider(0));
        $this->put($settings, $type, '_transform_transition_hover', self::slider(220));
    }

    private function entrance(array &$settings, string $type, int $delay): void
    {
        $element = in_array($type, ['container', 'section', 'column'], true);
        $this->put($settings, $type, $element ? 'animation' : '_animation', 'fadeInUp');
        $this->put($settings, $type, $element ? 'animation_duration' : '_animation_duration', 'fast');
        $this->put($settings, $type, $element ? 'animation_delay' : '_animation_delay', min(240, $delay));
    }

    private function responsive(array &$settings, string $type, string $key, array $values, bool $required = false): void
    {
        foreach (['', '_tablet', '_mobile'] as $i => $suffix) $this->put($settings, $type, $key . $suffix, $values[$i], $required);
    }

    private function put(array &$settings, string $type, string $key, mixed $value, bool $required = false): void
    {
        $this->caps->set($settings, $type, $key, $value, $required);
    }

    public static function slider(int|float|string $size, string $unit = 'px'): array { return ['unit' => $unit, 'size' => $size, 'sizes' => []]; }
    public static function gap(int $gap): array { return ['column' => (string) $gap, 'row' => (string) $gap, 'unit' => 'px', 'isLinked' => true]; }
    public static function edges(int $vertical, ?int $horizontal = null): array { return ['unit' => 'px', 'top' => (string) $vertical, 'right' => (string) ($horizontal ?? $vertical), 'bottom' => (string) $vertical, 'left' => (string) ($horizontal ?? $vertical), 'isLinked' => $horizontal === null || $horizontal === $vertical]; }
    private function node(string $type, array $settings, array $elements, bool $inner = false): array { return ['id' => bin2hex(random_bytes(4)), 'elType' => $type, 'settings' => $settings, 'elements' => $elements, 'isInner' => $inner]; }
    public function report(): array { return ['patterns' => $this->patterns, 'image_assignments' => $this->media->assignments, 'warnings' => array_values(array_unique(array_merge($this->warnings, $this->media->warnings, $this->direction['warnings'] ?? [])))]; }
    private function error(): WP_Error { return Support::error('visual_plan', __('The visual composition contains unsupported roles, settings or limits.', 'cort-ai-studio')); }
}
