<?php
/** Integration tests for a marked, disposable local WordPress installation. */
namespace CortAIStudioTests\SeoOptimizer;

use CortAIStudio\OpenAI;
use CortAIStudio\PageBuilder\ElementorAdapter;
use CortAIStudio\SeoOptimizer\Analyzer;
use CortAIStudio\SeoOptimizer\Changes;
use CortAIStudio\SeoOptimizer\Fields;
use CortAIStudio\SeoOptimizer\Module;
use CortAIStudio\SeoOptimizer\Placements;
use CortAIStudio\SeoOptimizer\RequestStore;
use CortAIStudio\SeoOptimizer\Service;
use CortAIStudio\Settings;
use WP_REST_Request;

$root = rtrim((string) getenv('CORT_AI_TEST_WP_ROOT'), '/\\');
$marker = $root . '/.cort-ai-studio-test';
if (PHP_SAPI !== 'cli' || !$root || !is_file($marker) || trim(file_get_contents($marker)) !== 'CORT_AI_STUDIO_ISOLATED_TEST') {
    exit("Run only on an explicitly isolated local WordPress test installation.\n");
}
require $root . '/wp-load.php';
if (!defined('CORT_AI_PB_TEST_INSTALLATION') || CORT_AI_PB_TEST_INSTALLATION !== true || wp_get_environment_type() !== 'local') {
    exit("An isolated WordPress test configuration is required.\n");
}

function expect(bool $condition, string $message): void
{
    if (!$condition) throw new \RuntimeException($message);
}

function usable(mixed $value): mixed
{
    if (is_wp_error($value)) throw new \RuntimeException($value->get_error_code() . ' ' . $value->get_error_message());
    return $value;
}

function verify_error(mixed $value, string $code): void
{
    expect(is_wp_error($value) && $value->get_error_code() === 'cort_ai_seo_' . $code, 'Expected error ' . $code . '.');
}

function rest(string $path, string $method = 'GET', array $data = [], bool $nonce = true): \WP_REST_Response
{
    $request = new WP_REST_Request($method, '/' . Module::ROUTE . $path);
    if ($nonce) $request->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
    if ($method === 'GET') {
        $request->set_query_params($data);
    } else {
        $request->set_header('Content-Type', 'application/json');
        $request->set_body(wp_json_encode($data));
    }
    return rest_do_request($request);
}

function attachment(string $name, string $title, string $alt = '', string $caption = ''): array
{
    $file = wp_upload_bits($name, null, file_get_contents(getenv('CORT_AI_TEST_JPEG')));
    expect(empty($file['error']), 'Could not upload image fixture.');
    $id = usable(wp_insert_attachment(['post_title' => $title, 'post_excerpt' => $caption, 'post_mime_type' => 'image/jpeg',
        'post_status' => 'inherit'], $file['file'], 0, true));
    if ($alt !== '') update_post_meta($id, Changes::ALT_META, $alt);
    return ['id' => $id, 'url' => $file['url']];
}

function image_block(array $image, string $alt, string $caption = '', string $attribute = ''): string
{
    $id = $image['id'];
    return '<!-- wp:image {"id":' . $id . ',"sizeSlug":"full"} --><figure class="wp-block-image size-full"><img src="' .
        esc_url($image['url']) . '" alt="' . esc_attr($alt) . '" class="wp-image-' . $id . '"' . $attribute . '/>' .
        ($caption ? '<figcaption class="wp-element-caption">' . esc_html($caption) . '</figcaption>' : '') . '</figure><!-- /wp:image -->';
}

function fixture_post(string $title, string $content = '', string $type = 'page'): int
{
    return usable(wp_insert_post(wp_slash(['post_title' => $title, 'post_content' => $content, 'post_status' => 'publish',
        'post_type' => $type]), true));
}

function image_change(array $image, string $alt, string $scope = 'placement', bool $decorative = false): array
{
    return ['id' => $image['id'], 'version' => $image['version'], 'alt' => $alt, 'scope' => $scope, 'decorative' => $decorative];
}

function for_generation(array $image): array
{
    return array_intersect_key($image, array_flip(['id', 'version']));
}

function widget(string $id, string $type, array $settings): array
{
    return ['id' => $id, 'elType' => 'widget', 'widgetType' => $type, 'settings' => $settings, 'elements' => []];
}

$admin = get_user_by('login', 'cort_test_admin');
expect($admin && user_can($admin, 'manage_options') && is_readable(getenv('CORT_AI_TEST_JPEG')), 'Missing isolated account or image.');
wp_set_current_user($admin->ID);
$settings = new Settings();
$settings->save_key('sk-cort-ai-isolated-test-key', false);
$original_settings = $settings->read();
$config = $original_settings;
$config['budget'] = 0.75;
$config['profile']['business_name'] = 'Confirmed Studio';
$settings->save($config);
$service = new Service($settings, new OpenAI($settings));
$analyzer = new Analyzer();
$provider = getenv('CORT_AI_TEST_SEO_PROVIDER') ?: 'local';
$suffix = strtolower(wp_generate_password(8, false, false));
$unique_title = 'Design Workshop Guide ' . $suffix;

$calls = [];
$queued_response = null;
$queue = true;
$return_error = false;
add_filter('pre_http_request', function ($pre, $args, $url) use (&$calls, &$queued_response, &$queue, &$return_error, $unique_title) {
    if (!str_starts_with($url, 'https://api.openai.com/v1/responses')) return new \WP_Error('test_network_blocked', 'Only mocked Responses API requests are allowed.');
    $calls[] = [$args['method'], $url, json_decode($args['body'] ?? '{}', true)];
    if ($return_error) return ['response' => ['code' => 429], 'body' => '{"error":{"code":"rate_limit_exceeded","message":"secret diagnostics"}}', 'headers' => []];
    if ($args['method'] === 'GET') return $queued_response;
    $payload = end($calls)[2];
    $name = $payload['text']['format']['name'];
    $model = $payload['model'];
    $input = json_decode($payload['input'][0]['content'][0]['text'], true);
    if ($name === 'cort_ai_seo_seo') {
        $result = ['title' => 'Published Duplicate SEO Title', 'alternative_title' => $unique_title,
            'description' => 'Explore our design workshop, see the prototypes and review the agenda before booking.',
            'intent' => 'Compare design workshops'];
    } else {
        $result = ['images' => array_map(static fn($image) => ['id' => $image['id'], 'status' => 'descriptive',
            'alt' => $name === 'cort_ai_seo_vision' ? 'Blue notebook beside a ceramic mug' : 'Design team reviewing printed prototypes',
            'reason' => ''], $input['selected_images'])];
    }
    $response = ['response' => ['code' => 200], 'headers' => [], 'body' => wp_json_encode([
        'id' => 'resp_seo_test', 'status' => 'completed', 'model' => $model, 'usage' => ['input_tokens' => 91, 'output_tokens' => 57],
        'output' => [['type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => wp_json_encode($result)]]]],
    ])];
    if (!$queue) return $response;
    $queue = false;
    $queued_response = $response;
    return ['response' => ['code' => 200], 'headers' => [], 'body' => '{"id":"resp_seo_test","status":"queued"}'];
}, 10, 3);

try {
    $photo = attachment('prototype-design-team.jpg', 'Team reviewing printed design prototypes', 'Original library alternative', 'Design work in printed prototypes');
    $generic = attachment('image-99.jpg', 'img');
    $decor = attachment('decorative-pattern.jpg', 'Decorative pattern');
    $content = '<!-- wp:group --><div class="wp-block-group"><!-- wp:heading {"level":1} --><h1 class="wp-block-heading">Design Workshops</h1><!-- /wp:heading -->' .
        '<!-- wp:paragraph --><p>We review printed prototypes in practical workshops.</p><!-- /wp:paragraph -->' .
        '<!-- wp:heading --><h2 class="wp-block-heading">Meet the Team</h2><!-- /wp:heading -->' .
        image_block($photo, '', 'Selected usage') .
        '<!-- wp:heading {"level":3} --><h3 class="wp-block-heading">Examples</h3><!-- /wp:heading -->' .
        image_block($photo, 'Existing in-page alternative', 'Shared usage') .
        '<!-- wp:heading {"level":4} --><h4 class="wp-block-heading">Agenda</h4><!-- /wp:heading -->' .
        image_block($generic, '') . image_block($decor, '', '', ' role="presentation"') .
        '<!-- wp:html --><script type="application/json">DO_NOT_TRANSMIT_STYLES</script><!-- /wp:html --></div><!-- /wp:group -->';
    $gutenberg = fixture_post('SEO 135 Gutenberg ' . $suffix, $content);
    $blog = fixture_post('SEO 135 Blog ' . $suffix, image_block($photo, 'Independent blog alternative'), 'post');
    $repeated_markup = image_block($photo, '', 'Identical block source');
    $duplicates = fixture_post('SEO 135 Repeated ' . $suffix, $repeated_markup . $repeated_markup);
    fixture_post('Published Duplicate SEO Title', '', 'post');
    foreach ([$gutenberg, $blog] as $id) {
        foreach (['rank_math_title' => 'Old Rank Title', 'rank_math_description' => 'Old Rank Description',
            'rank_math_focus_keyword' => 'design workshops, second word', '_yoast_wpseo_title' => 'Old Yoast Title',
            '_yoast_wpseo_metadesc' => 'Old Yoast Description', '_yoast_wpseo_focuskw' => 'design workshops',
            '_cort_ai_studio_seo_title' => 'Old Local Title', '_cort_ai_studio_seo_description' => 'Old Local Description'] as $key => $value) {
            update_post_meta($id, $key, $value);
        }
    }

    $adapter = new ElementorAdapter();
    $image = widget('d100003', 'image', ['image' => $photo, 'image_size' => 'full', 'link_to' => 'none']);
    $widgets = [
        widget('d100001', 'heading', ['title' => 'Elementor Design Workshops', 'header_size' => 'h1', 'animation' => 'DO_NOT_SEND_ANIMATION']),
        widget('d100002', 'text-editor', ['editor' => '<h4>Flexible Agenda</h4><p>Review the measured workshop schedule.</p>']),
        $image,
    ];
    $flex = fixture_post('SEO 135 Flexbox ' . $suffix);
    $classic = fixture_post('SEO 135 Classic ' . $suffix);
    usable($adapter->save($flex, [['id' => 'd100005', 'elType' => 'container', 'isInner' => false, 'settings' =>
        ['background_background' => 'classic', 'background_image' => $decor, 'padding' => ['unit' => 'px', 'top' => '52']],
        'elements' => $widgets]]));
    usable($adapter->save($classic, [['id' => 'd100006', 'elType' => 'section', 'isInner' => false, 'settings' => [],
        'elements' => [['id' => 'd100007', 'elType' => 'column', 'isInner' => false, 'settings' => ['_column_size' => 100], 'elements' => $widgets]]]]));
    $elementor_raw = get_post_meta($flex, '_elementor_data', true);
    $classic_raw = get_post_meta($classic, '_elementor_data', true);

    $initial = usable($analyzer->read($gutenberg));
    $flex_data = usable($analyzer->read($flex));
    $classic_data = usable($analyzer->read($classic));
    expect(Fields::read($gutenberg)['provider'] === $provider, 'Unexpected SEO provider.');
    expect($initial['seo']['title'] !== '' && $initial['seo']['description'] !== '' && $initial['slug'] && $initial['url'], 'Existing metadata missing.');
    expect(array_column($initial['headings'], 'level') === [1, 2, 3, 4], 'Gutenberg heading order or levels.');
    expect(str_contains($initial['body'], 'review printed prototypes') && !str_contains($initial['body'], 'DO_NOT_TRANSMIT'), 'Body must be plain semantic content.');
    expect(count($initial['images']) === 4 && array_column($initial['images'], 'missing') === [true, false, true, false], 'Image inventory and missing classification.');
    expect(count($flex_data['images']) === 2 && $flex_data['images'][0]['background'] && !$flex_data['images'][0]['scopes'], 'Elementor CSS background classification.');
    expect(array_column($flex_data['headings'], 'level') === [1, 4] && $classic_data['editor'] === 'elementor', 'Flexbox / Classic headings.');
    expect(usable($analyzer->read($blog))['type'] === 'post', 'Blog post analysis failed.');
    expect(array_column(usable($analyzer->read($duplicates))['images'], 'scopes') === [['attachment'], ['attachment']], 'Ambiguous blocks gained placement scope.');
    echo "PASS Gutenberg, blog, Elementor Classic and Flexbox semantic analysis and image inventory\n";

    expect(rest('/posts', 'GET', [], false)->get_status() === 403, 'Missing nonce accepted.');
    expect(rest('/posts', 'GET', ['search' => 'SEO 135 Gutenberg ' . $suffix])->get_data()['items'][0]['id'] === $gutenberg, 'Search did not find the editable fixture.');
    $deny = static fn($caps, $cap, $user, $args) => $cap === 'edit_post' && (int) ($args[0] ?? 0) === $gutenberg ? ['do_not_allow'] : $caps;
    add_filter('map_meta_cap', $deny, 10, 4);
    expect(rest('/posts/' . $gutenberg)->get_status() === 403, 'Post-specific restrictions ignored.');
    remove_filter('map_meta_cap', $deny, 10);
    expect(rest('/posts/' . $gutenberg)->get_status() === 200, 'Authorized analysis failed.');
    expect(rest('/posts/' . $gutenberg, 'GET', ['id' => $blog])->get_data()['analysis']['id'] === $gutenberg, 'The query string overrode the authorized document.');
    echo "PASS REST search, nonce and per-document authorization\n";

    [$first, $existing, $unknown, $decoration] = $initial['images'];
    $start = ['revision' => $initial['revision'], 'model' => Settings::DEFAULT_MODEL];
    $requests = new RequestStore();
    $empty = usable($requests->read($duplicates));
    expect(is_string(usable($requests->replace($duplicates, $empty['raw'], $empty['state']))), 'Could not claim a generation record.');
    expect(usable($requests->replace($duplicates, $empty['raw'], $empty['state'])) === false, 'Two requests obtained the same dispatch claim.');
    $seo_request = $start + ['kind' => 'seo'];
    $response = usable($service->start($gutenberg, $seo_request));
    expect($response['job']['phase'] === 'waiting', 'Background generation did not queue.');
    expect(usable($service->start($gutenberg, $seo_request))['job']['id'] === $response['job']['id'] && count($calls) === 1, 'Duplicate request dispatched.');
    usleep(2100000);
    $done = usable($service->advance($gutenberg, $response['job']['id']));
    expect($done['suggestions']['seo']['title'] === $unique_title, 'Duplicate title alternative was not selected.');
    expect($done['usage']['input_tokens'] === 91 && usable($service->advance($gutenberg, $response['job']['id']))['usage']['input_tokens'] === 91, 'Usage counted more than once.');
    expect(usable($service->start($gutenberg, $seo_request))['job']['cached'] && count($calls) === 2, 'SEO suggestions were not cached.');
    $payload = $calls[0][2];
    $semantic = $payload['input'][0]['content'][0]['text'];
    expect(!isset($payload['tools']) && $payload['reasoning']['effort'] === 'low' && strlen($semantic) < 8000 && !str_contains($semantic, '<h')
        && !str_contains($semantic, 'DO_NOT_TRANSMIT') && str_contains($semantic, 'Confirmed Studio'), 'SEO request is not compact and text-only.');
    $terra = $seo_request;
    $terra['model'] = 'gpt-6.1-terra';
    expect(usable($service->start($gutenberg, $terra))['job']['model'] === 'gpt-6.1-terra', 'Existing Terra model unavailable.');
    $flex_request = ['revision' => $flex_data['revision'], 'model' => Settings::DEFAULT_MODEL, 'kind' => 'seo'];
    expect(usable($service->start($flex, $flex_request))['job']['phase'] === 'complete', 'Elementor SEO generation failed.');
    $payload = end($calls)[2];
    $semantic = $payload['input'][0]['content'][0]['text'];
    expect(str_contains($semantic, 'Flexible Agenda') && !str_contains($semantic, 'DO_NOT_SEND_ANIMATION')
        && !str_contains($semantic, 'elType') && !str_contains($semantic, 'background_image'), 'Elementor layout or styles leaked.');
    echo "PASS One SEO text request, duplicate title handling, background resume, cache, usage and both models\n";

    $count = count($calls);
    $one = usable($service->start($gutenberg, $start + ['kind' => 'alt', 'images' => [for_generation($first)]]));
    expect(count((array) $one['suggestions']['images']) === 1 && count($calls) === $count + 1, 'Individual alt generation failed.');
    $batch = $start + ['kind' => 'alt', 'images' => [for_generation($first), for_generation($unknown)]];
    $alt_results = (array) usable($service->start($gutenberg, $batch))['suggestions']['images'];
    $payload = end($calls)[2];
    $targets = json_decode($payload['input'][0]['content'][0]['text'], true)['selected_images'];
    expect(count($targets) === 1 && $targets[0]['id'] === $unknown['id'] && count($payload['input'][0]['content']) === 1, 'Batch resent a cached or unselected image.');
    expect($alt_results[$unknown['id']]['status'] === 'needs_vision' && $alt_results[$unknown['id']]['alt'] === '', 'Unsupported visual details were presented.');
    expect(count($alt_results) === 2 && $alt_results[$first['id']]['status'] === 'descriptive', 'Missing selected metadata alt.');
    $vision = $start + ['kind' => 'vision', 'images' => [for_generation($unknown)]];
    verify_error($service->start($gutenberg, $vision), 'consent');
    verify_error($service->start($gutenberg, array_replace($vision, ['allow_vision' => true, 'images' => [for_generation($first)]])), 'vision');
    $vision_response = usable($service->start($gutenberg, $vision + ['allow_vision' => true]));
    $payload = end($calls)[2];
    $inputs = $payload['input'][0]['content'];
    expect(count($inputs) === 3 && $inputs[2]['type'] === 'input_image' && str_starts_with($inputs[2]['image_url'], 'data:image/jpeg;base64,')
        && !isset($payload['tools']), 'Vision must send only the approved local image.');
    expect(((array) $vision_response['suggestions']['images'])[$unknown['id']]['source'] === 'vision', 'Vision provenance missing.');
    expect(count(array_filter($calls, static fn(array $call): bool => !str_contains($call[1], '/responses'))) === 0, 'An image generation or web endpoint was called.');
    echo "PASS Individual and multi-selected alt requests, overlap deduplication and opt-in vision\n";

    $keys = $initial['seo']['keys'];
    $metadata = ['title' => $unique_title, 'description' => 'Explore the workshop agenda and see confirmed design examples.'];
    $mutation = ['revision' => $initial['revision'], 'seo' => $metadata];
    verify_error($service->save($gutenberg, $mutation), 'approval');
    $saved = usable($service->save($gutenberg, $mutation + ['approved' => true]));
    $backup = get_post_meta($gutenberg, Changes::BACKUP_PREFIX . $saved['backup'], true);
    expect($saved['analysis']['seo']['title'] === $metadata['title'] && get_post_meta($gutenberg, $keys['description'], true) === $metadata['description'], 'SEO persistence failed.');
    expect($backup['values'][$gutenberg][$keys['title']][0] === $initial['seo']['title'], 'Missing backup.');
    foreach (['rank_math_title' => 'Old Rank Title', '_yoast_wpseo_title' => 'Old Yoast Title', '_cort_ai_studio_seo_title' => 'Old Local Title'] as $key => $previous) {
        if ($key !== $keys['title']) expect(get_post_meta($gutenberg, $key, true) === $previous, 'An inactive SEO provider was overwritten.');
    }
    $article = get_post($gutenberg);
    expect($article->post_content === $content && $article->post_status === 'publish' && $article->post_title === 'SEO 135 Gutenberg ' . $suffix, 'Visible content or publication was modified.');
    expect(!Placements::read($gutenberg), 'Saving SEO modified images.');
    verify_error($service->save($gutenberg, $mutation + ['approved' => true]), 'conflict');
    echo "PASS Approved SEO-only save, backup, exact provider isolation and stale revision rejection\n";

    $current = usable($analyzer->read($gutenberg));
    $place_alt = 'Printed prototypes on the workshop table';
    $change = ['approved' => true, 'revision' => $current['revision'], 'images' => [
        image_change($current['images'][0], $place_alt), image_change($current['images'][2], '', 'placement', true),
    ]];
    $result = usable($service->save($gutenberg, $change));
    expect($result['analysis']['images'][0]['alt'] === $place_alt && $result['analysis']['images'][2]['decorative'], 'Individual placement changes not verified.');
    expect($result['analysis']['images'][1]['alt'] === 'Existing in-page alternative' && get_post_meta($photo['id'], Changes::ALT_META, true) === 'Original library alternative', 'Shared image alt overwritten.');
    expect($result['analysis']['seo']['title'] === $metadata['title'] && get_post($gutenberg)->post_content === $content, 'Alt-only changes modified other fields.');
    $latest = usable($analyzer->read($gutenberg));
    $shared = ['approved' => true, 'revision' => $latest['revision'], 'images' => [image_change($latest['images'][0], 'Updated shared library alt', 'attachment')]];
    verify_error($service->save($gutenberg, $shared), 'shared');
    usable($service->save($gutenberg, $shared + ['confirm_shared' => true]));
    expect(get_post_meta($photo['id'], Changes::ALT_META, true) === 'Updated shared library alt' &&
        usable($analyzer->read($blog))['images'][0]['alt'] === 'Independent blog alternative', 'Attachment alt did not persist independently.');
    $flex_current = usable($analyzer->read($flex));
    $classic_current = usable($analyzer->read($classic));
    $flex_alt = 'Prototypes shown in the Flexbox workshop';
    $classic_alt = 'Prototypes shown in the classic workshop';
    foreach ([[$flex_current, $flex_alt, $elementor_raw], [$classic_current, $classic_alt, $classic_raw]] as [$document, $alt, $raw]) {
        $id = $document['id'];
        usable($service->save($id, ['approved' => true, 'revision' => $document['revision'],
            'images' => [image_change(end($document['images']), $alt)]]));
        expect(get_post_meta($id, '_elementor_data', true) === $raw && get_post_status($id) === 'publish', 'Elementor widget JSON or post status changed.');
    }
    echo "PASS Safe Gutenberg and Elementor image placement, decoration and shared attachment scopes\n";

    $latest = usable($analyzer->read($gutenberg));
    $stale_image = image_change($latest['images'][0], 'Stale alternative', 'attachment');
    update_post_meta($photo['id'], Changes::ALT_META, 'Concurrent library edit');
    verify_error($service->save($gutenberg, ['approved' => true, 'confirm_shared' => true,
        'revision' => $latest['revision'], 'images' => [$stale_image]]), 'conflict');
    $latest = usable($analyzer->read($gutenberg));
    update_post_meta($gutenberg, '_edit_lock', time() . ':' . ($admin->ID + 10000));
    $atomic = ['approved' => true, 'revision' => $latest['revision'], 'seo' => ['title' => 'Rollback', 'description' => 'Rollback description']];
    verify_error($service->save($gutenberg, $atomic), 'locked');
    delete_post_meta($gutenberg, '_edit_lock');
    $fail_write = static fn($check, $target, $key) => $target === $gutenberg && $key === $keys['description'] ? false : $check;
    add_filter('update_post_metadata', $fail_write, 20, 3);
    verify_error($service->save($gutenberg, $atomic), 'verify');
    remove_filter('update_post_metadata', $fail_write, 20);
    expect(get_post_meta($gutenberg, $keys['title'], true) === $metadata['title'], 'Transaction did not roll back the first field.');
    $tiny = $config;
    $tiny['budget'] = 0.000001;
    $settings->save($tiny);
    $last = count($calls);
    $new_request = ['revision' => usable($analyzer->read($blog))['revision'], 'kind' => 'seo', 'model' => Settings::DEFAULT_MODEL];
    verify_error($service->start($blog, $new_request), 'budget');
    expect(count($calls) === $last, 'Over-budget request dispatched.');
    $settings->save($config);
    $return_error = true;
    $failed = usable($service->start($blog, $new_request));
    expect($failed['job']['phase'] === 'failed' && !str_contains($failed['job']['error'], 'secret diagnostics'), 'HTTP errors leaked provider details.');
    echo "PASS Conflicting attachment edits, other-editor lock, rollback, budget and safe HTTP errors\n";
    echo 'FIXTURE ' . wp_json_encode(['provider' => $provider, 'gutenberg' => $gutenberg, 'flex' => $flex, 'classic' => $classic,
        'blog' => $blog, 'photo' => $photo['id'], 'title' => $metadata['title'], 'description' => $metadata['description'],
        'gutenberg_alt' => $place_alt, 'flex_alt' => $flex_alt, 'classic_alt' => $classic_alt]) . "\n";
} finally {
    $settings->save($original_settings);
}
