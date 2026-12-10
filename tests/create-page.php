<?php
namespace CortAIStudioTests;

use CortAIStudio\PageBuilder\CreatePagePlan;
use CortAIStudio\PageBuilder\ImagePlaceholder;
use CortAIStudio\PageBuilder\Models;
use CortAIStudio\Settings;

if (PHP_SAPI !== 'cli' || !defined('CORT_AI_PB_TEST_INSTALLATION') || CORT_AI_PB_TEST_INSTALLATION !== true || !function_exists(__NAMESPACE__ . '\\test')) exit;

test('Create Page selects compatible Terra and Sol reasoning and estimates each model', function () use ($service, $repo, $blueprint, &$sourceId, &$nextPlan, &$modelUnavailable) {
    release_cooldown();
    check(!isset(Settings::models()[Models::SOL]) && !isset(Models::efforts(Models::SOL, 'create')['none']), 'Sol escaped its scope or allows none.');
    $invalid = $service->start(options('create', 0, ['model' => Models::SOL, 'effort' => 'none']));
    check(is_wp_error($invalid) && $invalid->get_error_code() === 'cort_ai_pb_reasoning', 'Sol sent unsupported reasoning.');
    $invalid = $service->start(options('add', $sourceId, ['model' => Models::SOL]));
    check(is_wp_error($invalid) && $invalid->get_error_code() === 'cort_ai_pb_model', 'Sol leaked into Add Section.');

    $nextPlan = plan();
    $requests = [];
    foreach ([Models::TERRA => .001091, Models::SOL => .002181] as $model => $price) {
        release_cooldown();
        $row = usable($service->start(options('create', 0, ['model' => $model, 'effort' => 'medium'])));
        $request = $blueprint->request($repo->find($row['id'])['state']);
        check($request['model'] === $model && $request['reasoning']['effort'] === 'medium', 'Model or effort did not reach Responses.');
        unset($request['model']);
        $requests[] = $request;
        $row = finish($service, $repo, $row);
        check($row['status'] === 'preview' && abs($row['usage']['estimated_usd'] - $price) < .0000001, 'Wrong estimated cost: ' . wp_json_encode($row['usage']));
        usable($service->discard($row['id']));
    }
    check($requests[0] === $requests[1], 'Matched comparison changed the brief, schema, resources or reasoning.');

    release_cooldown();
    $modelUnavailable = true;
    try {
        $row = finish($service, $repo, usable($service->start(options('create', 0, ['model' => Models::SOL]))));
        check($row['status'] === 'failed' && str_contains(implode(' ', $row['warnings']), 'Select GPT-6.1 Terra'), 'Missing Sol access did not explain the fallback.');
    } finally { $modelUnavailable = false; }
    release_cooldown();
    $terra = usable($service->start(options('create', 0, ['model' => Models::TERRA, 'effort' => 'none'])));
    check($blueprint->request($repo->find($terra['id'])['state'])['reasoning']['effort'] === 'none', 'Terra lost its supported none level.');
    usable($service->discard($terra['id']));
});

test('About and services compile with independent compositions, native kit references and safe actions', function () use ($service, $repo, $adapter, &$nextPlan, &$cafeMedia, &$sourceId) {
    $kit = \Elementor\Plugin::$instance->kits_manager->get_active_kit()->get_id();
    $before = get_post_meta($kit, '_elementor_page_settings', true);
    $brand = array_replace(is_array($before) ? $before : [], [
        'custom_colors' => [['_id' => 'cortfixture', 'title' => 'Studio Green', 'color' => '#166353']],
        'custom_typography' => [['_id' => 'cortfixture', 'title' => 'Editorial', 'typography_typography' => 'custom', 'typography_font_family' => 'Georgia']],
    ]);
    update_post_meta($kit, '_elementor_page_settings', $brand);
    \Elementor\Plugin::$instance->documents->get($kit, false);
    $style = direction();
    $style['palette']['accent'] = 'global:cortfixture';
    $style['typography']['heading_font'] = $style['typography']['body_font'] = 'cortfixture';
    $hero = create_section('Design shaped by real work', 'hero_centered', 'Northline Studio works with regional teams on research and design.', ['cta' => ['label' => 'Read our story', 'link' => '#our-story']]);
    $story = create_section('Our Story', 'editorial', 'Northline started as a two-person studio working with neighborhood makers.', ['anchor' => 'our-story', 'media' => create_media('cafe atmosphere interior warm light')]);
    $story['layout']['media_side'] = 'left';
    $story['layout']['entrance'] = 'secondary';
    $nextPlan = create_plan([$hero, $story, create_section('Our first project', 'content', '', ['missing_information' => ['Provide the name and year of the first commissioned project.']])], [], $style);
    try {
        release_cooldown();
        $about = finish($service, $repo, usable($service->start(options('create', 0, ['title' => 'About Northline', 'model' => Models::TERRA]))));
        check($about['status'] === 'preview', wp_json_encode($about['warnings']));
        check($about['design_quality']['patterns'] === ['hero_centered', 'editorial', 'content'], 'About composition was lost.');
        check($about['design_summary']['sections'][2]['missing_information'] === ['Provide the name and year of the first commissioned project.'], 'Missing information was lost.');
        $snapshot = usable($adapter->snapshot($about['preview_id']));
        $html = usable($adapter->render($about['preview_id']));
        $css = \Elementor\Core\Files\CSS\Post::create($about['preview_id'])->get_content();
        check(str_contains($html, 'two-person studio') && str_contains($html, 'Provide the name and year') && str_contains($html, 'href="#our-story"') && str_contains($html, 'id="our-story"'), 'Story copy, missing facts or working anchor missing.');
        check(str_contains($css, 'row-reverse') && str_contains($css, '--e-global-color-cortfixture') && str_contains($css, '--e-global-typography-cortfixture-font-family'), 'Expected responsive media order and live kit references in generated CSS.');
        check($snapshot['meta']['_elementor_page_settings'][0]['hide_title'] === 'yes', 'Theme title was not hidden for the generated H1.');
        $about = approve($service, $about);
        check($about['status'] === 'applied' && get_post_status($about['page_id']) === 'draft', 'About did not become an editable draft.');

        $items = [
            create_item('Research', 'Interviews turn unknowns into a usable brief.', 'users'),
            create_item('Web design', 'Editable page systems match the brand.', 'briefcase'),
            create_item('Launch', 'A prelaunch handoff shows your team how to update its site.', 'check-circle'),
        ];
        $items[0]['cta'] = ['label' => 'Fictitious link', 'link' => '/invented'];
        $cards = create_section('Services', 'cards', 'Three ways to work with us.', ['items' => $items]);
        $cards['layout']['entrance'] = 'secondary';
        $features = create_section('Good fit for growing teams', 'features', 'Tools that keep working for your team.', ['items' => [
            create_item('Editable pages', 'Update headings and images directly in Elementor.', 'cog'),
            create_item('Consistent styles', 'Reuse the site’s colors and fonts across pages.', 'check-circle'),
            create_item('Handoff walkthrough', 'Learn where to edit sections and calls to action.', 'users'),
        ]]);
        $features['layout']['item_style'] = 'open';
        $nextPlan = create_plan([
            create_section('Web design and research', 'hero_cover', 'A considered process from discovery to handoff.',
                ['media' => create_media('barista preparing artisan coffee', array_keys($cafeMedia)[1]), 'cta' => ['label' => 'Get in touch', 'link' => '/wrong']]),
            $cards,
            create_section('How we work', 'steps', 'A shared understanding of what comes next.', ['items' => $items]),
            $features,
            create_section('Start a conversation', 'cta_band', 'Tell us what you need to improve.', ['tone' => 'accent', 'background_style' => 'gradient', 'cta' => ['label' => 'Book an intro', 'link' => '/wrong']]),
        ], [], $style);
        release_cooldown();
        $services = finish($service, $repo, usable($service->start(options('create', 0, [
            'title' => 'Northline Services', 'model' => Models::SOL, 'motion' => 'none', 'cta_destination' => '/?page_id=' . $sourceId,
            'media_ids' => [(int) $cafeMedia[array_keys($cafeMedia)[1]]['image']['id']],
        ]))));
        check($services['status'] === 'preview', wp_json_encode($services['warnings']));
        check($services['design_quality']['patterns'] === ['hero_cover', 'cards', 'steps', 'features', 'cta_band'], 'Services composition was lost.');
        $html = usable($adapter->render($services['preview_id']));
        $css = \Elementor\Core\Files\CSS\Post::create($services['preview_id'])->get_content();
        check(str_contains($html, 'How we work') && str_contains($html, '>01</') && !str_contains($html, '/invented'), 'Steps or confirmed-link validation failed.');
        check(str_contains($html, 'href="/?page_id=' . $sourceId . '"') && str_contains($html, 'cort-ai-pattern-cta_band e-no-lazyload')
            && preg_match('/linear-gradient\([^,]+,\s*#166353/i', $css) && str_contains($css, 'opacity:0.76'), 'CTA destination, gradient or photographic overlay failed.');
        check(!str_contains($html, 'elementor-invisible'), 'Content was hidden despite disabled motion.');
        check(get_post_meta($kit, '_elementor_page_settings', true) === $brand, 'Create Page modified the global kit.');
        $services = approve($service, $services);
        check($services['status'] === 'applied' && get_post_status($services['page_id']) === 'draft', 'Services did not become an editable draft.');
        echo '  Isolated drafts: About=' . $about['page_id'] . '; Services=' . $services['page_id'] . ".\n";
    } finally {
        update_post_meta($kit, '_elementor_page_settings', $before);
        \Elementor\Plugin::$instance->documents->get($kit, false);
    }
});

test('Missing photo and effect controls leave an editable composition', function () use ($service, $repo, $adapter, &$nextPlan) {
    $nextPlan = create_plan([create_section('A studio for local teams', 'hero_cover', 'We make site updates straightforward.', ['media' => create_media('distinct nonexistent astronomical photograph')])]);
    release_cooldown();
    $row = usable($service->start(options('create', 0, ['reuse_media' => false])));
    $state = $repo->find($row['id'])['state'];
    $state['create_capabilities'] = ['photo_overlay' => false, 'gradient' => false, 'entrance' => false];
    $schema = (new CreatePagePlan())->request($state)['text']['format']['schema'];
    $fields = $schema['properties']['sections']['items']['properties'];
    check(!in_array('hero_cover', $fields['pattern']['enum'], true) && $fields['background_style']['enum'] === ['solid'], 'The model was offered unregistered effects.');
    $row = finish($service, $repo, $row);
    check($row['status'] === 'preview' && $row['image_placeholders']['count'] === 1, wp_json_encode($row['warnings']));
    $snapshot = usable($adapter->snapshot($row['preview_id']));
    check(!isset($snapshot['elements'][0]['settings']['background_image']) && str_contains(usable($adapter->render($row['preview_id'])), 'site updates'), 'Cover fallback lost its copy or retained a placeholder background.');
    check($row['design_quality']['patterns'] === ['hero_split'], 'The image-less cover did not become a split layout.');
});

test('Five-section homepage keeps empty hero, editorial and service Image widgets with AI and library search disabled', function () use ($service, $repo, $blueprint, $adapter, &$nextPlan, &$calls) {
    $nextPlan = image_slot_homepage();
    release_cooldown();
    $before = count($calls);
    $row = usable($service->start(options('create', 0, ['title' => 'Image slots homepage', 'reuse_media' => false, 'motion' => 'none'])));
    $request = $blueprint->request($repo->find($row['id'])['state']);
    $input = json_decode($request['input'], true, 32, JSON_THROW_ON_ERROR);
    check($input['available_media'] === [] && $input['requested_image_slots'] === [], 'The disabled mode supplied an image or an AI generation slot.');
    $row = finish($service, $repo, $row);
    check(array_slice($calls, $before) === [['POST', 'https://api.openai.com/v1/responses']] && $row['usage']['images'] === 0, 'The homepage made an unexpected image request.');
    check($row['status'] === 'preview', wp_json_encode($row['warnings']));
    $expected = ['Hero' => 1, 'About' => 1, 'Services' => 3];
    check($row['image_placeholders']['count'] === 5 && array_column($row['image_placeholders']['sections'], 'count', 'name') === $expected, 'Pending counts or section labels are incorrect.');
    $sections = usable($adapter->snapshot($row['preview_id']))['elements'];
    check(count($sections) === 5 && $adapter->validate($sections) === true, 'Expected five valid native sections and unique element IDs.');
    foreach ($sections as $section) {
        $images = array_filter(flatten([$section]), static fn(array $node): bool => ($node['widgetType'] ?? '') === 'image');
        check(count($images) === ($expected[$section['settings']['_title']] ?? 0), 'Wrong number of native Image slots in the section.');
        foreach ($images as $image) {
            $settings = $image['settings'];
            check($settings['image'] === ImagePlaceholder::EMPTY_MEDIA && !isset($settings['caption']) && !isset($settings['caption_source']), 'The widget contains an assigned image or a caption.');
            check(isset($settings['height_mobile'], $settings['object-fit'], $settings['image_border_radius']), 'Image treatment was lost.');
        }
    }
    $html = usable($adapter->render($row['preview_id']));
    check(substr_count($html, 'data-widget_type="image.default"') === 5 && !str_contains($html, '<img') && !str_contains($html, 'data-cort-ai-image-label'), 'Native rendering lost the empty space or emitted preview content.');
    $row = approve($service, $row);
    check($row['status'] === 'applied' && get_post_status($row['page_id']) === 'draft' && $row['image_placeholders']['count'] === 5, 'Approval did not leave the draft and summary intact.');
});

test('Standalone section and numbered step photo subjects retain their native Image placements', function () use ($service, $repo, &$nextPlan) {
    $nextPlan = create_plan([
        create_section('Studio introduction', 'content', 'Meet the team that plans each site.', ['media' => create_media('Studio layout')]),
        create_section('The process', 'steps', 'Two steps make up a session.', ['media' => create_media('Overall workshop layout'), 'items' => [
            create_item('Record the brief', 'Write down the main goal.', '', 'Planning notebook'),
            create_item('Review the result', 'Confirm the direction.'),
        ]]),
    ]);
    release_cooldown();
    $row = finish($service, $repo, usable($service->start(options('create', 0, ['reuse_media' => false]))));
    check($row['status'] === 'preview' && array_column($row['image_placeholders']['sections'], 'count', 'name') === ['Studio introduction' => 1, 'The process' => 2], 'Declared section or step photos were lost.');
});
