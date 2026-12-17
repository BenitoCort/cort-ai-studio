<?php
/** Disposable WordPress integration. The provider returns a JPEG fixture for each requested image. */
namespace CortAIStudioTests\VisualDiversity;

use CortAIStudio\{Article, Drafts, Images, Jobs, OpenAI, Settings, Sources, Usage, VisualHistory, VisualPlanning, VisualSimilarity, Writer};
use WP_Error;

const VISUAL_META = '_cort_ai_studio_visual';

$root = rtrim((string) getenv('CORT_AI_TEST_WP_ROOT'), '/\\');
$marker = $root . '/.cort-ai-studio-test';
if (PHP_SAPI !== 'cli' || !$root || !is_file($marker) || trim(file_get_contents($marker)) !== 'CORT_AI_STUDIO_ISOLATED_TEST') exit(1);
require $root . '/wp-load.php';
if (!defined('CORT_AI_PB_TEST_INSTALLATION') || CORT_AI_PB_TEST_INSTALLATION !== true || wp_get_environment_type() !== 'local') exit(1);

function check(bool $condition, string $message): void
{
    if (!$condition) throw new \RuntimeException($message);
}

function ok(mixed $value): mixed
{
    check(!is_wp_error($value), is_wp_error($value) ? $value->get_error_message() : '');
    return $value;
}

function form(string $topic, array $overrides = []): array
{
    return $overrides + [
        'request_id' => wp_generate_uuid4(), 'topic' => $topic, 'model' => Settings::DEFAULT_MODEL, 'effort' => 'medium',
        'length' => 'short', 'language' => 'en', 'internal' => false, 'seo' => false, 'featured' => true,
    ];
}

function line(string $text): array
{
    return ['text' => $text, 'links' => []];
}

function slot(string $slot, int $section, array $direction, array $alternative = []): array
{
    return ['slot' => $slot, 'after_section' => $section, 'direction' => $direction, 'alternatives' => $alternative ? [$alternative] : []];
}

function article(string $topic, array $sections, array $images): array
{
    return [
        'title' => $topic, 'slug' => sanitize_title($topic), 'seo_title' => '', 'seo_title_short' => '', 'meta_description' => '',
        'introduction' => [line('Review the process and the materials needed before starting.')],
        'sections' => array_map(static fn(string $heading): array => ['heading' => $heading, 'blocks' => [
            ['kind' => 'paragraph', 'lines' => [line('Prepare the materials and inspect the work at each handoff.')]],
        ]], $sections),
        'conclusion' => [line('Record what was completed.')], 'call_to_action' => line('Review the next handoff.'),
        'categories' => [], 'tags' => [], 'images' => $images,
    ];
}

function direction(array $scene): array
{
    [$archetype, $subject, $activity, $environment, $angle, $framing, $composition, $people, $elements, $alt] = $scene;
    return compact('archetype', 'subject', 'activity', 'environment', 'angle', 'framing', 'composition', 'people', 'elements', 'alt') + [
        'purpose' => 'Explain the work shown', 'concept' => $activity, 'style' => 'restrained business editorial photography',
        'subject_label' => $subject, 'title' => ucfirst($subject),
    ];
}

function advance(Writer $writer, array $view, ?string $stage = null): array
{
    for ($step = 0; $step < 15 && $view['status'] === 'running' && !$view['pause'] && $view['stage'] !== $stage; ++$step) {
        $view = ok($writer->advance($view['id']));
    }
    return $view;
}

function start(Writer $writer, array $options): array
{
    global $wpdb;
    $wpdb->query($wpdb->prepare(
        "UPDATE {$wpdb->prefix}cort_ai_studio_jobs SET created_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 30 SECOND) WHERE user_id = %d",
        get_current_user_id()
    ));
    return ok($writer->start($options));
}

function saved(Jobs $jobs, array $view): array
{
    check(in_array($view['status'], ['complete', 'partial'], true) && $view['draft_saved'], 'The draft should finish.');
    $records = [];
    foreach ($jobs->find($view['id'])['state']['attachments'] as $slot => $attachment) {
        $rows = get_post_meta($attachment, VISUAL_META, false);
        check(count($rows) === 1 && $rows[0]['attachment_id'] === $attachment && $rows[0]['slot'] === $slot, 'Expected one history record per saved slot.');
        check(get_post_meta($attachment, '_wp_attachment_image_alt', true) === $rows[0]['description'], 'The saved alt differs from the selected direction.');
        $records[$slot] = $rows[0];
    }
    return $records;
}

$admin = get_user_by('login', 'cort_test_admin');
$fixture = (string) getenv('CORT_AI_TEST_JPEG');
check($admin && is_file($fixture) && (getimagesize($fixture)['mime'] ?? '') === 'image/jpeg', 'An isolated admin and a valid JPEG fixture are required.');
wp_set_current_user($admin->ID);
$settings = new Settings();
$settings->save_key('sk-cort-ai-isolated-test-key', false);
$profile = [
    'business_name' => 'Trade Production Studio', 'main_services' => 'Commercial printing, promotional products, branded apparel, inventory management and fulfillment solutions',
    'business_description' => 'Business print production and logistics', 'target_audience' => 'Procurement managers', 'preferred_language' => 'en',
];
$style = 'Restrained corporate editorial photography in natural color';
$settings->save(array_replace($settings->read(), ['budget' => 25, 'style' => $style, 'profile' => $profile]));
$jobs = new Jobs();
check($jobs->ready() && !$jobs->active(), 'Use a disposable installation without an active job.');
$make_writer = static fn(): Writer => new Writer($settings, $jobs, new OpenAI($settings), new Sources(), new Article(), new Drafts(), new Images());
$writer = $make_writer();
$body = [];
$calls = [];
$fail_image = false;
$jpeg = base64_encode(file_get_contents($fixture));
add_filter('pre_http_request', static function ($pre, array $args, string $url) use (&$body, &$calls, &$fail_image, $jpeg) {
    $path = parse_url($url, PHP_URL_PATH);
    if (!in_array($path, ['/v1/responses', '/v1/images/generations'], true)) return new WP_Error('fixture_network', 'Unexpected test network request.');
    $calls[] = [$path, json_decode($args['body'], true)];
    $id = count($calls);
    $response = $path === '/v1/responses' ? [
        'id' => 'resp_visual_' . $id, 'status' => 'completed', 'usage' => ['input_tokens' => 120, 'output_tokens' => 250],
        'output' => [['type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => wp_json_encode($body)]]]],
    ] : ['data' => [['b64_json' => $jpeg]], 'usage' => ['input_tokens' => 38, 'output_tokens' => 77, 'input_tokens_details' => ['image_tokens' => 0]]];
    if ($path === '/v1/images/generations' && $fail_image) {
        $fail_image = false;
        return ['response' => ['code' => 503], 'headers' => ['x-request-id' => 'req_visual_failed'], 'body' => '{"error":{"code":"server_overloaded"}}'];
    }
    return ['response' => ['code' => 200], 'headers' => ['x-request-id' => 'req_visual_' . $id], 'body' => wp_json_encode($response)];
}, 10, 3);

$warehouse = direction(['wide workplace documentary', 'a warehouse worker', 'checks inventory with a clipboard', 'warehouse aisle', 'eye level',
    'wide shot', 'centered aisle and shelving', 1, ['clipboard', 'cartons'], 'A warehouse worker checks cartons with a clipboard']);
$paraphrase = direction(['wide-angle workplace documentary', 'a stockroom associate', 'counts merchandise using a checklist', 'storage room aisle',
    'at eye height', 'wide angle', 'centred aisle and shelving', 1, ['checklist', 'cartons'], 'A stockroom associate counts cartons using a checklist']);
$scanner = direction(['close-up detail', 'a handheld barcode scanner', 'reads a barcode on a carton', 'receiving station', 'low oblique',
    'tight crop', 'scanner and barcode on a diagonal', 1, ['scanner', 'barcode'], 'A hand holds a scanner over a carton barcode']);
$planning = direction(['team collaboration', 'two distribution planners', 'review samples on a table', 'planning room', 'side profile',
    'medium two shot', 'samples in foreground and team behind', 2, ['product samples'], 'Two planners review product samples across a table']);
$packing = direction(['process photography', 'a kraft carton', 'is sealed on a packing bench', 'packing station', 'direct overhead',
    'medium overhead', 'diagonal carton between paper and tape', 1, ['packing tape', 'kraft filler'], 'Hands seal a carton beside kraft filler on a packing bench']);

$cases = [
    ['Commercial Printing', ['Proofing on an offset press'], [slot('featured', 0, direction(['industrial photography', 'an offset printing press',
        'feeds a color proof', 'pressroom', 'three-quarter angle', 'medium wide', 'press rollers guide the eye into the frame', 0,
        ['press rollers', 'color proof'], 'An offset printing press feeds a color proof between rollers']))], 'offset printing press'],
    ['Promotional Products', ['Assembling a promotional sample kit'], [slot('featured', 0, direction(['flat lay', 'unbranded totes and pens',
        'are arranged as a sample kit', 'studio sample table', 'top-down', 'full tabletop', 'even grid with ample spacing', 0,
        ['canvas tote', 'pens'], 'Unbranded totes and pens arranged in a grid']))], 'unbranded totes and pens'],
    ['Branded Apparel', ['Embroidery inspection'], [slot('featured', 0, direction(['close-up detail', 'an embroidery needle and polo fabric',
        'stitches a sample', 'apparel workshop', 'fabric level', 'extreme closeup', 'needle and thread in shallow depth of field', 0,
        ['embroidery thread', 'polo fabric'], 'An embroidery needle stitches thread into polo fabric']))], 'embroidery needle'],
    ['Inventory Management', ['Barcode verification at receiving', 'Replenishment and distribution planning'], [slot('featured', 0, $warehouse),
        slot('content_1', 1, $paraphrase, $scanner), slot('content_2', 2, $planning)], 'warehouse worker'],
    ['Fulfillment Solutions', ['Sealing the shipment'], [slot('featured', 0, $paraphrase, $packing)], 'kraft carton'],
];

$featured = [];
foreach ($cases as $index => [$topic, $sections, $images, $expected_subject]) {
    $body = article($topic, $sections, $images);
    $before = count($calls);
    $options = form($topic, ['content_images' => count($images) > 1, 'image_count' => count($images) - 1]);
    $view = advance($writer, start($writer, $options));
    $requests = array_slice($calls, $before);
    $text = $requests[0][1];
    $input = json_decode($text['input'], true);
    check(count($requests) === 1 + count($images) && $view['usage']['images'] === count($images), 'Extra generation request or image count mismatch.');
    check($input['image_slots'] === array_column($images, 'slot') && $input['visual_style'] === $style, 'Slots or visual style did not reach the planner.');
    check($input['website_profile']['target_audience'] === 'Procurement managers' && isset($text['text']['format']['schema']['properties']['images']['items']['properties']['direction']), 'The profile or enhanced schema was lost.');
    $context = $input['recent_visual_concepts'];
    check($index === 0 ? $context === [] : count($context) > 0 && count($context) <= 4, 'Expected bounded historical context for the related series.');
    check(strlen(wp_json_encode($context)) <= 1400 && !str_contains($text['input'], 'generation_prompt'), 'The planner received unnecessary history.');
    $records = saved($jobs, $view);
    foreach (array_values($records) as $i => $record) {
        check($requests[$i + 1][0] === '/v1/images/generations' && $requests[$i + 1][1]['n'] === 1 &&
            $record['prompt'] === $requests[$i + 1][1]['prompt'] && str_contains($record['prompt'], $style), 'Incorrect image request or stored prompt.');
        check($record['article_topic'] === $topic && $record['post_id'] === $view['post']['id'] && !empty($record['generated_at']), 'History lost post provenance.');
        check(wp_attachment_is_image($record['attachment_id']) && str_ends_with(get_attached_file($record['attachment_id']), '.jpg'), 'The generated JPEG is missing from Media Library.');
    }
    check(str_contains($records['featured']['visual']['subject'], $expected_subject), 'Unexpected featured concept for ' . $topic);
    check((int) get_post_thumbnail_id($view['post']['id']) === $records['featured']['attachment_id'], 'The featured image was not assigned.');
    if (isset($records['content_1'])) {
        $content = get_post($view['post']['id'])->post_content;
        foreach (['content_1' => [$scanner, $sections[0]], 'content_2' => [$planning, $sections[1]]] as $slot => [$direction, $heading]) {
            $record = $records[$slot];
            $position = strpos($content, 'wp-image-' . $record['attachment_id']);
            $after = $slot === 'content_1' ? strpos($content, $sections[1]) : strlen($content);
            check($record['visual']['subject'] === $direction['subject'] && $record['section'] === $heading && str_contains($record['prompt'], $heading) &&
                $position !== false && strpos($content, $heading) < $position && $position < $after, 'Content image landed outside its selected H2 or reused another scene.');
            check(get_the_title($record['attachment_id']) === $direction['title'] && str_contains($content, 'alt="' . esc_attr($direction['alt']) . '"'),
                'The selected direction did not supply the attachment title and block alt.');
            check(!VisualSimilarity::repeats($record, $records['featured']), 'The featured and content directions repeat.');
        }
        check(!VisualSimilarity::repeats($records['content_1'], $records['content_2']), 'The content directions repeat.');
    }
    if ($index === 0) ok(wp_update_post(['ID' => $view['post']['id'], 'post_status' => 'publish'], true));
    $featured[] = $records['featured'];
    echo 'PASS related article ' . $topic . ' featured with ' . $records['featured']['visual']['archetype'] . "\n";
}

foreach (['subject', 'activity', 'environment', 'angle', 'composition'] as $dimension) {
    check(count(array_unique(array_map(static fn(array $record): string => $record['visual'][$dimension], $featured))) === 5, 'The test series repeated ' . $dimension);
}
check(VisualSimilarity::repeats(['visual' => $warehouse], ['visual' => $paraphrase]), 'A paraphrased warehouse scene must be recognized without exact prompts.');
check(!VisualSimilarity::repeats($featured[3], $featured[4]), 'The cross-post alternate was not selected.');

$topic = 'Inventory Management at Receiving';
$body = article($topic, ['Inventory Management at Receiving'], [slot('featured', 0, $warehouse)]);
$before = count($calls);
$view = advance($writer, start($writer, form($topic, ['keyword' => 'Inventory Management'])));
$reframed = saved($jobs, $view)['featured'];
check(count($calls) === $before + 2 && $reframed['visual']['subject'] === $warehouse['subject'] && $reframed['visual']['environment'] === $warehouse['environment'] &&
    $reframed['visual']['composition'] !== $warehouse['composition'] && !VisualSimilarity::repeats($reframed, $featured[3]), 'Local reframing failed when the warehouse remained relevant.');
check(!str_contains($reframed['description'], 'Inventory Management') && $reframed['description'] !== $warehouse['alt'], 'The old caption or irrelevant SEO phrase was kept after reframing.');
echo "PASS near-identical topics, local reframing, and alt accuracy against the requested scene\n";

$topic = 'Inventory Management for Returns';
$body = article($topic, ['Barcode verification for returns'], [slot('featured', 0, $warehouse), slot('content_1', 1, $scanner)]);
$before = count($calls);
$view = advance($writer, start($writer, form($topic, ['content_images' => true, 'image_count' => 1])), 'Generating content image 1…');
check(count($calls) === $before + 2 && $view['draft_saved'], 'The featured file and draft should exist before the content request.');
$feature_id = $jobs->find($view['id'])['state']['attachments']['featured'];
$fail_image = true;
$view = ok($writer->advance($view['id']));
$failed_prompt = $calls[$before + 2][1]['prompt'];
$pending = $jobs->find($view['id'])['state']['images']['content_1'];
check($view['confirmation_required'] && $pending['generation_prompt'] === $failed_prompt, 'The awaiting retry did not preserve the exact prompt.');
$view = ok($writer->advance($view['id'], 'retry', false, $view['recovery_id']));
check(count($calls) === $before + 3, 'The unconfirmed retry reached the provider.');

$unavailable_upload = static fn(bool $empty, array $post): bool => ($post['post_type'] ?? '') === 'attachment' || $empty;
add_filter('wp_insert_post_empty_content', $unavailable_upload, 10, 2);
try {
    $writer = $make_writer();
    $view = ok($writer->advance($view['id'], 'retry', true, $view['recovery_id']));
} finally {
    remove_filter('wp_insert_post_empty_content', $unavailable_upload, 10);
}
check($view['can_resume'] && $view['pause'] && count($calls) === $before + 4 && $calls[$before + 3][1]['prompt'] === $failed_prompt, 'The retry changed the plan or media recovery was lost.');

$reject_history = static fn($check, $id, $key) => $key === VISUAL_META ? false : $check;
add_filter('add_post_metadata', $reject_history, 10, 3);
try {
    $view = ok($writer->advance($view['id'], 'resume', false, $view['recovery_id']));
} finally {
    remove_filter('add_post_metadata', $reject_history, 10);
}
$content_id = $jobs->find($view['id'])['state']['attachments']['content_1'];
check($view['can_resume'] && $view['pause'] && wp_attachment_is_image($content_id) && !metadata_exists('post', $content_id, VISUAL_META) &&
    count($calls) === $before + 4, 'Recovering a held JPEG or a metadata failure triggered another image call.');
ok(wp_update_post(['ID' => $content_id, 'post_name' => 'renamed-while-recovering-visual-history'], true));
$view = advance($writer, ok($writer->advance($view['id'], 'resume', false, $view['recovery_id'])));
$records = saved($jobs, $view);
check($records['featured']['attachment_id'] === $feature_id && $records['content_1']['attachment_id'] === $content_id &&
    $records['content_1']['prompt'] === $failed_prompt && $view['usage']['images'] === 2 && $view['usage']['usage_incomplete'] &&
    count($calls) === $before + 4, 'Resume recreated an attachment, changed the plan, or lost usage evidence.');
check(VisualHistory::record($content_id, $view['post']['id'], 'content_1', $topic, $pending) &&
    count(get_post_meta($content_id, VISUAL_META, false)) === 1, 'Replaying history recovery created a duplicate.');
echo "PASS interruption, confirmed retry, held media recovery, and idempotent history recovery\n";

$legacy_request = wp_generate_uuid4();
$legacy_post = ok(wp_insert_post([
    'post_title' => 'Laminated wayfinding signage', 'post_type' => 'post', 'post_status' => 'draft',
    'meta_input' => ['_cort_ai_studio_job' => $legacy_request],
], true));
$media = new Images();
$legacy_plan = ['title' => 'Wayfinding sign sample', 'alt' => 'A laminated directional sign on a test bench', 'prompt' => 'Old unsaved image prompt'];
$legacy_id = ok($media->save($legacy_post, $legacy_request, 'featured', $legacy_plan, $jpeg));
$manual_id = ok($media->save($legacy_post, wp_generate_uuid4(), 'content_1', ['alt' => 'A manual image not generated for the draft'] + $legacy_plan, $jpeg));
$related = VisualHistory::recent(['topic' => 'Laminated wayfinding signage', 'keyword' => ''], []);
check(count($related) === 1 && $related[0]['attachment_id'] === $legacy_id && $related[0]['description'] === $legacy_plan['alt'] &&
    !isset($related[0]['prompt'], $related[0]['visual']) && !metadata_exists('post', $manual_id, VISUAL_META), 'Legacy recovery inferred unavailable fields or accepted an unmatched attachment.');
echo "PASS provenance and available legacy metadata\n";

$body = article('Laminated wayfinding signage', ['Laminating a directional sign'], [
    ['slot' => 'featured', 'after_section' => 0] + $legacy_plan,
]);
$before = count($calls);
$options = form($body['title'], ['keyword' => 'Search phrase unrelated to a sign', 'visual_diversity' => 'standard']);
$view = advance($writer, start($writer, $options));
$standard_record = saved($jobs, $view)['featured'];
$standard = $calls[$before][1];
check(!isset(json_decode($standard['input'], true)['recent_visual_concepts']) && count($calls) === $before + 2 &&
    $standard_record['visual'] === [] && $standard_record['description'] === $legacy_plan['alt'] &&
    str_contains($standard_record['prompt'], $legacy_plan['prompt']) && !str_contains($standard_record['prompt'], $options['keyword']), 'Standard changed the scene or forced an unrelated keyword.');
echo "PASS Standard plan and caption without history in the text request\n";

$before = count($calls);
$view = start($writer, form($body['title']));
$old_job = $jobs->claim($view['id']);
unset($old_job['state']['options']['visual_diversity']);
check($jobs->store($old_job, true), 'Could not simulate a saved job from 1.3.9.');
$view = advance($make_writer(), $view);
check(count($calls) === $before + 2 && !isset(json_decode($calls[$before][1]['input'], true)['recent_visual_concepts']) &&
    saved($jobs, $view)['featured']['description'] === $legacy_plan['alt'], 'The saved job did not resume with its original schema.');

$before = count($calls);
$view = advance($writer, start($writer, form($body['title'], ['featured' => false, 'content_images' => true, 'image_count' => 0])));
$input = json_decode($calls[$before][1]['input'], true);
check($view['draft_saved'] && count($calls) === $before + 1 && $input['image_slots'] === [] && $input['visual_style'] === '' &&
    !isset($input['recent_visual_concepts']) && empty($jobs->find($view['id'])['state']['attachments']), 'Disabled images triggered history context or an image request.');
check(is_wp_error((new Article())->options(form('Invalid mode', ['visual_diversity' => 'unknown']), $settings->read())), 'An invalid image mode was accepted.');
echo "PASS saved legacy operation, disabled images, and validation\n";

$article_planner = new Article();
$options = ok($article_planner->options(form('Inventory Management', ['content_images' => true, 'image_count' => 2]), $settings->read()));
$history = VisualHistory::recent($options, $profile);
$state = ['options' => $options, 'profile' => $profile, 'style' => $style, 'visual_history' => $history];
$enhanced = $article_planner->request($state);
$state['options']['visual_diversity'] = 'standard';
$standard = $article_planner->request($state);
$extra_bytes = strlen(wp_json_encode($enhanced)) - strlen(wp_json_encode($standard));
$extra_quote = Usage::quote($enhanced, Usage::defaults()) - Usage::quote($standard, Usage::defaults());
check($enhanced['max_output_tokens'] === $standard['max_output_tokens'] && count($history) <= 4 && $extra_bytes < 6500, 'Enhanced planning exceeded the extra context allowance.');
echo 'PASS budget inputs, ' . $extra_bytes . ' extra request bytes, ' . count($history) . ' historical concepts and a ' . Usage::dollars($extra_quote) . " change in the Luna planning quote\n";

$style = 'Luz natural y una estética clínica sobria';
$settings->save(array_replace($settings->read(), ['style' => $style, 'profile' => [
    'business_name' => 'Clínica de rehabilitación canina', 'main_services' => 'Rehabilitación canina y fisioterapia veterinaria',
    'target_audience' => 'Familias con perros', 'preferred_language' => 'es',
]]));
$topic = 'Evaluación de movilidad canina';
$canine = array_replace(direction(['hands-on editorial', 'a dog on a veterinary ramp', 'walks toward a handler', 'rehabilitation room', 'low profile',
    'medium side view', 'dog in profile against a neutral background', 1, ['rehabilitation ramp'], 'Un perro sube por una rampa de rehabilitación']), [
    'title' => 'Perro en rampa veterinaria', 'subject_label' => 'un perro sobre una rampa veterinaria',
]);
$body = article($topic, ['Observación de la marcha'], [slot('featured', 0, $canine)]);
$before = count($calls);
$view = advance($writer, start($writer, form($topic, ['language' => 'es'])));
$input = json_decode($calls[$before][1]['input'], true);
$record = saved($jobs, $view)['featured'];
check($input['recent_visual_concepts'] === [] && $input['visual_style'] === $style && $input['website_profile']['target_audience'] === 'Familias con perros' &&
    $record['description'] === $canine['alt'] && str_contains($record['prompt'], $style), 'An unrelated history or mismatched profile reached the Spanish generation.');
echo "PASS Spanish descriptions and a different business profile\n";

if (is_multisite()) {
    $network = get_network();
    $site = ok(wp_insert_site(['domain' => $network->domain, 'path' => '/visual-' . wp_generate_uuid4() . '/', 'network_id' => $network->id]));
    switch_to_blog($site);
    try {
        check(VisualHistory::recent(['topic' => 'Inventory Management', 'keyword' => ''], $profile) === [], 'The history exposed records from another site.');
    } finally {
        restore_current_blog();
    }
    echo "PASS per-site history on a WordPress network\n";
}
