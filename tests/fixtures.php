<?php
namespace CortAIStudioTests;

function widget(string $type = 'heading', string $text = 'Confirmed business content'): array
{
    return ['type' => $type, 'text' => $text, 'link' => '', 'media_ref' => '', 'icon' => 'check-circle', 'heading_tag' => 'h2', 'color' => '', 'background' => '', 'font' => '', 'size' => 0, 'align' => '', 'animation' => 'none'];
}

function plan(int $sections = 1): array
{
    $result = ['summary' => 'Add native editable content.', 'unsupported_reason' => '', 'sections' => [], 'updates' => [], 'images' => []];
    for ($i = 0; $i < $sections; ++$i) $result['sections'][] = ['label' => 'Services ' . ($i + 1), 'background' => '', 'padding' => 32, 'gap' => 24, 'columns' => [['widgets' => [widget(), widget('text-editor', 'A confirmed description.'), widget('button', 'Contact us')]]]];
    return $result;
}

function direction(int $sections = 1): array
{
    $patterns = ['split', 'content', 'cards', 'features', 'cta'];
    return ['art_direction' => 'Warm editorial compositions with clear hierarchy and balanced whitespace.',
        'palette' => ['background' => '#FAF7F0', 'surface' => '#FFFFFF', 'ink' => '#30251E', 'muted' => '#64564A', 'accent' => '#705039', 'accent_ink' => '#FFFFFF', 'dark' => '#30251E', 'on_dark' => '#FFFFFF'],
        'typography' => ['heading_font' => '', 'body_font' => '', 'display' => 64, 'heading' => 40, 'body' => 18],
        'spacing' => ['section' => 88, 'gap' => 28, 'content_width' => 1200, 'radius' => 18],
        'button_style' => 'rounded', 'motion' => 'subtle', 'document_layout' => 'default',
        'image_strategy' => 'Distinct relevant subjects for each component.', 'responsive_strategy' => 'Proportional desktop columns, two-column tablet cards, full-width stacked mobile content.',
        'sections' => array_map(static fn(int $i): array => ['name' => 'Section ' . ($i + 1), 'purpose' => 'Confirmed business content', 'pattern' => $patterns[$i % count($patterns)], 'tone' => 'light', 'image_subject' => ''], range(0, $sections - 1))];
}

function create_media(string $subject = '', string $ref = ''): array
{
    return ['media_ref' => $ref, 'image_subject' => $subject, 'image_treatment' => 'landscape'];
}

function create_section(string $title, string $pattern, string $intro, array $extra = []): array
{
    return $extra + ['label' => $title, 'title' => $title, 'purpose' => $intro ?: 'Explain the requested topic.', 'pattern' => $pattern,
        'eyebrow' => '', 'intro' => $intro, 'tone' => 'light', 'background_style' => $pattern === 'hero_cover' ? 'photo_overlay' : 'solid', 'anchor' => '',
        'layout' => ['align' => 'left', 'mobile_align' => 'left', 'spacing' => 'standard', 'media_side' => 'right',
            'split_ratio' => 'text_wide', 'tablet' => 'stack', 'grid_columns' => 3, 'item_style' => 'filled', 'entrance' => 'none'],
        'media' => create_media(), 'cta' => ['label' => '', 'link' => ''], 'items' => [], 'components' => [], 'missing_information' => []];
}

function create_item(string $title, string $text, string $icon = '', string $photo = ''): array
{
    return ['title' => $title, 'text' => $text, 'icon' => $icon, 'media' => create_media($photo), 'cta' => ['label' => '', 'link' => '']];
}

function create_plan(array $sections, array $images = [], array $style = []): array
{
    foreach ($sections as $i => &$section) $section['heading_level'] = $i === 0 ? 'h1' : 'h2';
    unset($section);
    $style += direction();
    unset($style['sections']);
    return ['summary' => 'Compose editable sections.', 'unsupported_reason' => '', 'direction' => $style, 'sections' => $sections, 'images' => $images];
}

function image_slot_homepage(): array
{
    $hero = create_section('Build your next chapter', 'hero_split', 'We help neighborhood businesses create practical, editable websites.', [
        'label' => 'Hero', 'media' => create_media('Design team reviewing a website layout'),
    ]);
    $about = create_section('About the studio', 'image_feature', 'We work with local teams on research, content and design.', [
        'label' => 'About', 'media' => array_replace(create_media('Designer at the studio'), ['image_treatment' => 'portrait']),
    ]);
    $about['layout']['media_side'] = 'left';
    $services = create_section('Our services', 'service_showcase', 'Choose the support that fits your project.', ['label' => 'Services', 'anchor' => 'studio-services', 'items' => [
        create_item('Discover', 'We clarify the brief together.', '', 'Notes from a research workshop'),
        create_item('Design', 'We build an editable website.', '', 'Website design on a monitor'),
        create_item('Review', 'We walk through the result with your team.', '', 'Team comparing printed prototypes'),
    ]]);
    $benefits = create_section('What you gain', 'benefits_list', 'Your team leaves with a site it can maintain.', ['label' => 'Benefits', 'items' => [
        create_item('Clarity', 'Keep important information easy to find.', 'check-circle'),
        create_item('Ownership', 'Update copy and photos while the layout stays intact.', 'users'),
    ]]);
    $cta = create_section('Plan your project', 'cta_band', 'Choose the service you need to get started.', [
        'label' => 'Call to action', 'tone' => 'dark', 'cta' => ['label' => 'Explore our services', 'link' => '#studio-services'],
    ]);
    return create_plan([$hero, $about, $services, $benefits, $cta]);
}

/** Reuse the basic lifecycle cases for the single-call Create Page path. */
function create_from_basic_plan(array $basic): array
{
    $sections = [];
    foreach ($basic['sections'] as $section) {
        $widgets = $section['columns'][0]['widgets'];
        $title = $widgets[0]['text'] ?: $section['label'];
        $components = array_values(array_filter(array_slice($widgets, 2), static fn(array $widget): bool => $widget['type'] !== 'button'));
        $sections[] = create_section($title, $sections ? 'content' : 'hero_centered', $widgets[1]['text'], ['label' => $section['label'], 'components' => $components]);
    }
    return create_plan($sections, $basic['images']);
}
