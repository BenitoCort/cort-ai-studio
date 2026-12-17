<?php
namespace CortAIStudioTests;

use CortAIStudio\PageBuilder\CreatePagePlan;
use CortAIStudio\PageBuilder\ImagePlaceholder;
use CortAIStudio\PageBuilder\Models;

if (PHP_SAPI !== 'cli' || !defined('CORT_AI_PB_TEST_INSTALLATION') || CORT_AI_PB_TEST_INSTALLATION !== true || !function_exists(__NAMESPACE__ . '\\test')) exit;

function design_fixture_media(string $name, string $description, bool $withAlt = true): int
{
    $jpeg = getenv('CORT_AI_TEST_JPEG');
    check($jpeg && is_file($jpeg), 'A local JPEG fixture is required for the design acceptance cases.');
    $upload = wp_upload_bits(sanitize_title($name) . '.jpg', null, file_get_contents($jpeg));
    check(empty($upload['error']), 'Could not upload the isolated design fixture.');
    $id = usable(wp_insert_attachment([
        'post_title' => $name, 'post_mime_type' => 'image/jpeg', 'post_status' => 'inherit',
        'post_content' => $description,
    ], $upload['file'], 0, true));
    if ($withAlt) update_post_meta($id, '_wp_attachment_image_alt', $description);
    return $id;
}

function design_fixture_photo(int $id, string $description, string $crop = 'landscape'): array
{
    return ['media_ref' => 'media_' . $id, 'image_subject' => $description, 'image_treatment' => $crop];
}

function design_fixture_layout(string $title, string $pattern, string $intro, array $fields = [], array $layout = []): array
{
    $section = create_section($title, $pattern, $intro, $fields);
    $section['layout'] = $layout + ['card_layout' => 'even'] + $section['layout'];
    return $section;
}

function design_fixture_lead(array $snapshot): array
{
    foreach (flatten($snapshot['elements']) as $node) {
        if (($node['widgetType'] ?? '') === 'heading' && ($node['settings']['header_size'] ?? '') === 'h1') return $node['settings'];
    }
    throw new \RuntimeException('No editable H1 was saved.');
}

test('Real estate design saves an editorial introduction, distinct services, benefits, process, team and actions', function () use ($service, $repo, $adapter, $blueprint, &$nextPlan) {
    $coverId = design_fixture_media('Central district block', 'Tree-lined block with limestone townhouses');
    $buyId = design_fixture_media('Townhouse walk-through', 'Sunlit townhouse entry with oak stairs', false);
    $sellId = design_fixture_media('Listing preparation', 'Bright living room prepared for a listing');
    $memberId = design_fixture_media('Alex Rivera', 'Portrait of consultant Alex Rivera');
    $otherMemberId = design_fixture_media('Sam Reyes', 'Portrait of route coordinator Sam Reyes');
    $visitId = usable(wp_insert_post([
        'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Schedule a property visit', 'menu_order' => -1000,
        'post_name' => 'schedule-property-visit', 'post_content' => 'Choose a time and neighborhood for a Cauce property visit.',
    ], true));
    $visitLink = get_permalink($visitId);
    $buy = create_item('Buy with context', 'Compare the neighborhood and the home before choosing which properties to visit.');
    $buy['media'] = design_fixture_photo($buyId, 'Sunlit townhouse entry with oak stairs');
    $buy['cta'] = ['label' => 'See how visits work', 'link' => '#cauce-process'];
    $sell = create_item('List with a plan', 'Prepare the property and choose a schedule before inviting prospective buyers.');
    $sell['media'] = design_fixture_photo($sellId, 'Bright living room prepared for a listing');
    $sell['cta'] = ['label' => 'Ask about a listing', 'link' => ''];
    $alex = create_item('Alex Rivera', 'Coordinates seller preparation and explains each listing step.');
    $alex['media'] = design_fixture_photo($memberId, 'Portrait of consultant Alex Rivera', 'portrait');
    $alex['detail'] = 'Listing consultant';
    $sam = create_item('Sam Reyes', 'Plans visits across the central districts and prepares a shortlist.');
    $sam['media'] = design_fixture_photo($otherMemberId, 'Portrait of route coordinator Sam Reyes', 'portrait');
    $sam['detail'] = 'Visit coordinator';
    $nextPlan = create_plan([
        design_fixture_layout('Find your place in the central districts', 'hero_cover', 'Cauce helps buyers visit and compare homes and helps owners prepare to list.', [
            'eyebrow' => 'Cauce Real Estate',
            'media' => design_fixture_photo($coverId, 'Tree-lined block with limestone townhouses'),
            'cta' => ['label' => 'Explore our services', 'link' => '#cauce-services'],
        ], ['spacing' => 'spacious']),
        design_fixture_layout('A local agency with a clear process', 'editorial_columns', 'We organize property visits and prepare listings in the central districts.', [
            'anchor' => 'cauce-intro', 'eyebrow' => 'Who we are',
            'components' => [widget('text-editor', 'Our work starts with one conversation about the neighborhood, the property and what matters to you.')],
        ], ['spacing' => 'compact']),
        design_fixture_layout('Property services', 'service_showcase', 'A practical next step for buyers and sellers.', [
            'anchor' => 'cauce-services', 'items' => [$buy, $sell], 'tone' => 'surface',
        ], ['grid_columns' => 2, 'card_layout' => 'featured_first']),
        design_fixture_layout('What you can expect', 'benefits_list', 'Know what we will prepare before the first call.', [
            'items' => [
                create_item('A short comparison', 'Review relevant properties with the same set of questions.', 'check-circle'),
                create_item('A shared checklist', 'Track documents or preparation tasks in one place.', 'check-circle'),
                create_item('A visit plan', 'Make the most of the time set aside for visiting neighborhoods.', 'check-circle'),
            ],
        ]),
        design_fixture_layout('Plan your visit in three steps', 'timeline', 'Each step helps you make a practical decision.', [
            'anchor' => 'cauce-process', 'tone' => 'dark', 'items' => [
                create_item('Tell us what matters', 'Share the neighborhoods and conditions you want to compare.'),
                create_item('Review the shortlist', 'Discuss relevant properties and choose where to start.'),
                create_item('Visit the properties', 'Tour the homes and go over your questions together.'),
            ],
        ]),
        design_fixture_layout('Meet the people behind Cauce', 'team', 'Two roles help clients prepare and compare their options.', [
            'tone' => 'surface', 'items' => [$alex, $sam],
        ], ['grid_columns' => 2]),
        design_fixture_layout('Make a plan for your property', 'cta_band', 'Tell us whether you want to buy or list and where you are looking.', [
            'tone' => 'accent', 'background_style' => 'gradient', 'cta' => ['label' => 'Schedule a property visit', 'link' => $visitLink],
        ], ['align' => 'center']),
    ], [], ['visual_style' => 'elegant']);
    release_cooldown();
    $row = usable($service->start(options('create', 0, [
        'title' => 'Cauce Real Estate', 'slug' => 'cauce-real-estate', 'model' => Models::TERRA,
        'instructions' => 'Create an informational page for Cauce Real Estate. We organize buyer visits and owner listings in the central districts. Listing consultant Alex Rivera prepares sellers for listing. Visit coordinator Sam Reyes plans tours and prepares shortlists. Include services, benefits, process and these profiles. Let buyers explore services and schedule a visit using the published contact page.',
        'visual_style' => 'elegant', 'reuse_media' => false, 'motion' => 'none',
        'media_ids' => [$coverId, $buyId, $sellId, $memberId, $otherMemberId],
    ])));
    $state = $repo->find($row['id'])['state'];
    $request = $blueprint->request($state);
    check($state['options']['visual_style'] === 'elegant' && str_contains($request['input'], 'elegant'), 'Style selection was lost before the model request.');
    $input = json_decode($request['input'], true, 64, JSON_THROW_ON_ERROR);
    check(in_array($visitLink, array_column($input['public_site_destinations'] ?? [], 'url'), true), 'The published visit page was not discoverable as a site CTA.');
    $row = finish($service, $repo, $row);
    check($row['status'] === 'preview', wp_json_encode($row['warnings']));
    check(($row['design_summary']['visual_style'] ?? '') === 'elegant', 'The preview did not report Elegant.');
    check($row['design_quality']['patterns'] === ['hero_cover', 'editorial_columns', 'service_showcase', 'benefits_list', 'timeline', 'team', 'cta_band'],
        'The real estate layouts did not survive compilation: ' . wp_json_encode($row['design_quality']['patterns']));
    $snapshot = usable($adapter->snapshot($row['preview_id']));
    $html = usable($adapter->render($row['preview_id']));
    check(($snapshot['elements'][0]['settings']['background_image']['id'] ?? 0) === $coverId, 'Hero lost its real image.');
    check(str_contains($html, 'Listing consultant') && str_contains($html, 'Visit coordinator'), 'Confirmed team roles did not render.');
    check(str_contains($html, 'alt="Portrait of consultant Alex Rivera"') && str_contains($html, 'alt="Sunlit townhouse entry with oak stairs"'), 'Image widgets lost the supplied or contextual ALT.');
    check(get_post_meta($buyId, '_wp_attachment_image_alt', true) === '', 'A page-local ALT overwrote shared media metadata.');
    check(str_contains($html, 'href="#cauce-services"') && str_contains($html, 'href="#cauce-process"') && str_contains($html, esc_attr($visitLink)), 'Useful CTA destinations did not survive rendering.');
    $buttons = array_values(array_filter(flatten($snapshot['elements']), static fn(array $node): bool => ($node['widgetType'] ?? '') === 'button'));
    $unlinked = array_values(array_filter($buttons, static fn(array $node): bool => ($node['settings']['text'] ?? '') === 'Ask about a listing'));
    check(count($unlinked) === 1 && empty($unlinked[0]['settings']['link']['url']), 'The CTA with a missing destination is not an editable, unlinked button.');
    check(($buttons[0]['settings']['border_radius']['top'] ?? '') === '3', 'The Elegant preset did not affect a native button setting.');
    $row = approve($service, $row);
    check($row['status'] === 'applied' && get_post_status($row['page_id']) === 'draft', 'Real estate draft did not stay editable.');
    echo '  Design fixture drafts: Real estate=' . $row['page_id'] . "\n";
});

test('Bicycle workshop uses a distinct Bold composition and keeps editing after an image failure', function () use ($service, $repo, $adapter, &$nextPlan, &$calls, &$imageFailure) {
    $photoId = design_fixture_media('Bicycle workbench', 'Mechanic adjusting a bicycle on a workshop stand');
    $nextPlan = create_plan([
        design_fixture_layout('A workshop for everyday bicycles', 'hero_split', 'Brújula tunes commuter bicycles and teaches practical maintenance.', [
            'eyebrow' => 'Brújula Bike Workshop', 'tone' => 'dark', 'media' => design_fixture_photo($photoId, 'Mechanic adjusting a bicycle on a workshop stand'),
            'cta' => ['label' => 'Explore workshop services', 'link' => '#workshop-services'],
        ], ['split_ratio' => 'media_wide', 'media_side' => 'right', 'spacing' => 'spacious']),
        design_fixture_layout('Learn to inspect your bicycle', 'image_feature', 'Bring the bicycle you normally ride. We will show you which checks to do before departure.', [
            'anchor' => 'workshop-services', 'tone' => 'surface',
            'media' => ['media_ref' => 'generated_1', 'image_subject' => 'Close-up of hands checking a bicycle brake lever', 'image_treatment' => 'landscape'],
            'cta' => ['label' => 'Get the equipment checklist', 'link' => ''],
        ], ['media_side' => 'left', 'split_ratio' => 'media_wide']),
        design_fixture_layout('How a workshop visit works', 'process_alternating', 'Book a time and bring the bike you ride.', ['items' => [
            create_item('Tell us about the bike', 'We ask what you want to improve and how you ride.'),
            create_item('Work through the checks', 'We check the brakes and shifting with you.'),
            create_item('Leave with a practical list', 'Use the checklist to repeat the same checks at home.'),
        ]]),
        design_fixture_layout('Make time for a safer ride', 'cta_band', 'Choose a service that fits your bike and your schedule.', [
            'tone' => 'accent', 'cta' => ['label' => 'See the service details', 'link' => '#workshop-services'],
        ]),
    ], [['ref' => 'generated_1', 'title' => 'Brake lever inspection', 'alt' => 'Hands inspecting a bicycle brake lever', 'prompt' => 'Close-up of hands checking a bicycle brake lever in a working bike shop']], ['visual_style' => 'bold']);
    $imageFailure = true;
    $imageCalls = count(array_filter($calls, static fn(array $call): bool => str_ends_with($call[1], '/images/generations')));
    release_cooldown();
    $row = finish($service, $repo, usable($service->start(options('create', 0, [
        'title' => 'Brújula Bicycle Workshop', 'slug' => 'brujula-bicycle-workshop', 'model' => Models::SOL,
        'instructions' => 'Create a services page for Brújula bicycle workshop. Our mechanics tune commuter bikes and teach riders how to check brakes and shifting. Use the workbench photo and generate one close-up of a brake lever inspection. Add the steps of a visit and a CTA to the native services section.',
        'visual_style' => 'auto', 'reuse_media' => false, 'motion' => 'none', 'image_count' => 1, 'media_ids' => [$photoId],
    ]))));
    check($row['can_skip'], 'The proposal did not keep its plan after the image failure.');
    $row = finish($service, $repo, usable($service->advance($row['id'], 'skip', false, $row['recovery_id'])));
    check($row['status'] === 'preview', wp_json_encode($row['warnings']));
    check(($row['design_summary']['visual_style'] ?? '') === 'bold', 'Auto did not adopt the selected Bold proposal.');
    check($row['design_quality']['patterns'] === ['hero_split', 'image_feature', 'process_alternating', 'cta_band'], 'Workshop layout did not preserve the distinct design.');
    check(count(array_filter($calls, static fn(array $call): bool => str_ends_with($call[1], '/images/generations'))) === $imageCalls + 1, 'Expected a single authorized image attempt.');
    check($row['usage']['images'] === 0 && !empty($row['warnings']), 'The failed image was charged as a successful image or silently dropped.');
    $snapshot = usable($adapter->snapshot($row['preview_id']));
    $html = usable($adapter->render($row['preview_id']));
    check(str_contains($html, 'Mechanic adjusting a bicycle on a workshop stand') && !str_contains($html, 'Close-up of hands checking a bicycle brake lever'), 'The selected photo did not render or a pending caption was published.');
    $images = array_values(array_filter(flatten($snapshot['elements']), static fn(array $node): bool => ($node['widgetType'] ?? '') === 'image'));
    check($row['image_placeholders']['count'] === 1 && $images[1]['settings']['image'] === ImagePlaceholder::EMPTY_MEDIA
        && str_contains($images[1]['settings']['_title'], 'checking a bicycle brake lever'), 'A failed image needs a native empty widget with an editor title.');
    check(str_contains($html, 'href="#workshop-services"') && str_contains($html, 'Leave with a practical list'), 'The image failure lost content or a CTA.');
    $lead = design_fixture_lead($snapshot);
    check(($lead['typography_font_size']['size'] ?? 0) >= 68, 'Bold did not affect the editable display size.');
    $row = approve($service, $row);
    check($row['status'] === 'applied' && get_post_status($row['page_id']) === 'draft', 'Workshop draft was not saved as an editable draft.');
    echo '  Design fixture drafts: Workshop=' . $row['page_id'] . "\n";
});

test('Create Page degrades an optional Image widget removed after the request starts', function () use ($service, $repo, $adapter, &$nextPlan) {
    $manager = \Elementor\Plugin::$instance->widgets_manager;
    $image = $manager->get_widget_types('image');
    check(is_object($image), 'The Image widget required for the fallback case is not installed.');
    $nextPlan = create_plan([
        design_fixture_layout('Workshop with a basic layout', 'hero_split', 'The introductory content stays useful without a photo.', [
            'media' => create_media('Workshop interior'),
        ]),
        design_fixture_layout('A visit with the mechanic', 'image_feature', 'A mechanic walks through the check with you.', [
            'media' => create_media('Bicycle workbench'),
        ]),
    ], [], ['visual_style' => 'modern']);
    release_cooldown();
    $row = usable($service->start(options('create', 0, ['visual_style' => 'modern', 'reuse_media' => false])));
    check($manager->unregister('image'), 'The optional widget could not be removed in the fixture.');
    try {
        $row = finish($service, $repo, $row);
        check($row['status'] === 'preview' && count($row['warnings']) > 0, wp_json_encode($row['warnings']));
        $content = usable($adapter->render($row['preview_id']));
        check(str_contains($content, 'introductory content') && str_contains($content, 'mechanic walks') && !str_contains($content, 'elementor-widget-image'), 'The native fallback lost the copy.');
    } finally {
        $manager->register($image);
    }
});

test('Create Page varies repeated grids and bases an explicit style on the configured kit', function () use ($adapter) {
    $items = [
        create_item('Compare options', 'See the available plans and decide what suits your business.'),
        create_item('Share a checklist', 'Review the work with your own team.'),
    ];
    $plan = create_plan([
        design_fixture_layout('Agency overview', 'hero_centered', 'Compare confirmed plans for your business.'),
        design_fixture_layout('Main services', 'cards', 'Two ways to get started.', ['items' => $items]),
        design_fixture_layout('Benefits', 'features', 'What you can expect.', ['anchor' => 'benefits', 'items' => $items]),
    ], [], ['visual_style' => 'bold']);
    $design = $adapter->design();
    $design['colors']['accent'] = ['title' => 'Brand Accent', 'color' => '#123C59'];
    $state = [
        'create_design_version' => 2, 'analysis' => ['design' => $design], 'profile' => [], 'media' => [],
        'options' => options('create', 0, ['visual_style' => 'classic', 'cta_destination' => '', 'motion' => 'none']),
    ];
    $resolved = usable((new CreatePagePlan())->normalize($plan, $state));
    check($resolved['direction']['visual_style'] === 'classic' && $resolved['direction']['spacing']['radius'] === 4, 'The form style was replaced by the model selection.');
    check(($resolved['direction']['color_refs']['#123C59'] ?? '') === 'accent', 'The preset lost the configured brand accent reference.');
    check(array_column($resolved['sections'], 'pattern') === ['hero_centered', 'cards', 'benefits_list'], 'A repeated grid kept the same composition.');
    check(count($resolved['sections'][2]['columns']) === 3, 'The varied list lost its introduction or items.');
});
