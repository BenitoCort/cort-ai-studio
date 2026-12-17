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

function attachment(string $name, string $title, string $alt = '', string $caption = '', ?string $bytes = null): array
{
    $file = wp_upload_bits($name, null, $bytes ?? file_get_contents(getenv('CORT_AI_TEST_JPEG')));
    expect(empty($file['error']), 'Could not upload image fixture.');
    $id = usable(wp_insert_attachment(['post_title' => $title, 'post_excerpt' => $caption, 'post_mime_type' => wp_check_filetype($name)['type'],
        'post_status' => 'inherit'], $file['file'], 0, true));
    if ($alt !== '') update_post_meta($id, Changes::ALT_META, $alt);
    return ['id' => $id, 'url' => $file['url']];
}

function pixels(string $format, int $index, string $label = ''): string
{
    $image = imagecreatetruecolor(680, 360);
    $background = imagecolorallocate($image, 235, 240, 245);
    $color = imagecolorallocate($image, $index, 75, 150);
    imagefill($image, 0, 0, $background);
    imagefilledellipse($image, 340, 140, 210 + $index, 90, $color);
    imagestring($image, 5, 240, 230, $label, $color);
    ob_start();
    match ($format) {
        'png' => imagepng($image), 'webp' => imagewebp($image), default => imagejpeg($image),
    };
    return ob_get_clean();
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

function image_change(array $image, string $alt, string $scope = 'placement', bool $decorative = false, bool $replace = false): array
{
    return ['id' => $image['id'], 'version' => $image['version'], 'alt' => $alt, 'scope' => $scope,
        'decorative' => $decorative, 'replace_existing' => $replace];
}

function for_generation(array $image): array
{
    return array_intersect_key($image, array_flip(['id', 'version']));
}

function widget(string $id, string $type, array $settings): array
{
    return ['id' => $id, 'elType' => 'widget', 'widgetType' => $type, 'settings' => $settings, 'elements' => []];
}

function drain(Service $service, int $post, array $result): array
{
    $steps = 0;
    while (in_array($result['job']['phase'], ['pending', 'waiting', 'retry_submit'], true)) {
        expect(++$steps < 60, 'Image queue did not complete.');
        if ($result['job']['phase'] === 'waiting') usleep(2100000);
        if ($result['job']['phase'] === 'pending') expect($result['job']['retry_ms'] <= 500, 'A completed request delayed the next image.');
        if ($result['job']['phase'] === 'retry_submit') {
            $store = new RequestStore();
            $record = usable($store->read($post));
            $record['state']['job']['retry_at'] = 0;
            expect(is_string($store->replace($post, $record['raw'], $record['state'])), 'Could not advance the simulated backoff.');
        }
        $result = usable($service->advance($post, $result['job']['id']));
    }
    expect($result['job']['phase'] === 'complete', 'Image queue did not report completion.');
    return $result;
}

function alt_request(array $document, array $images, ?string $model = null): array
{
    $request = ['kind' => 'alt', 'revision' => $document['revision'], 'images' => array_map(__NAMESPACE__ . '\for_generation', $images)];
    return $model ? $request + ['model' => $model] : $request;
}

function image_inputs(array $payload): array
{
    return array_values(array_filter($payload['input'][0]['content'], static fn(array $part): bool => $part['type'] === 'input_image'));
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
$alt_behavior = null;
$tokens = ['input_tokens' => 91, 'output_tokens' => 57];
add_filter('pre_http_request', function ($pre, $args, $url) use (&$calls, &$queued_response, &$queue, &$return_error, &$alt_behavior, &$tokens, $unique_title) {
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
        $result = ['visual' => 'A circular design with an inscription and a light background.', 'images' => array_map(
            static fn($image) => ['id' => $image['id'], 'status' => 'descriptive',
                'alt' => match ($image['heading'] ?? '') {
                    'Examples' => 'Printed design prototypes shown during a workshop',
                    'Products' => 'Blue equipment displayed on a workbench',
                    'Servicios' => 'Equipo junto a un banco de trabajo',
                    default => 'Workshop team reviewing printed prototypes',
                }, 'reason' => ''],
            array_reverse($input['selected_images'])
        )];
        if ($alt_behavior) {
            $result = $alt_behavior($result, $input, image_inputs($payload));
            if (is_wp_error($result) || isset($result['response'])) return $result;
        }
    }
    $id = 'resp_seo_test_' . count($calls);
    $response = ['response' => ['code' => 200], 'headers' => [], 'body' => wp_json_encode([
        'id' => $id, 'status' => 'completed', 'model' => $model, 'usage' => $tokens,
        'output' => [['type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => wp_json_encode($result)]]]],
    ])];
    if (!$queue) return $response;
    $queue = false;
    $queued_response = $response;
    return ['response' => ['code' => 200], 'headers' => [], 'body' => wp_json_encode(['id' => $id, 'status' => 'queued'])];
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
    $one_request = alt_request($initial, [$first]);
    $queued = usable($service->start($gutenberg, $one_request));
    expect($queued['job']['phase'] === 'pending' && count($calls) === $count, 'Starting the queue made a billable call before advancing.');
    expect(usable($service->start($gutenberg, $one_request))['job']['id'] === $queued['job']['id'], 'Duplicate queue was created.');
    $queue = true;
    $one = drain($service, $gutenberg, $queued);
    $one_result = (array) $one['job']['image_results'];
    $payload = $calls[$count][2];
    $inputs = image_inputs($payload);
    $local = base64_decode(explode(',', $inputs[0]['image_url'], 2)[1], true);
    expect(count($inputs) === 1 && $inputs[0]['detail'] === 'low' && getimagesizefromstring($local)['mime'] === 'image/jpeg'
        && $payload['model'] === 'gpt-6-luna' && $payload['reasoning']['effort'] === 'none' && !isset($payload['tools']),
        'The first Generate did not send valid JPEG pixels to Luna in Responses.');
    expect($one_result[$first['id']]['alt'] === 'Workshop team reviewing printed prototypes'
        && $one['usage']['input_tokens'] === 273 && count($calls) === $count + 2, 'Individual generation, polling or usage failed.');
    $batch = alt_request($initial, [$first, $existing, $unknown]);
    $before_batch = count($calls);
    $alt_results = (array) drain($service, $gutenberg, usable($service->start($gutenberg, $batch)))['job']['image_results'];
    $reuse = $calls[$before_batch][2];
    $data = json_decode($reuse['input'][0]['content'][0]['text'], true);
    expect(count($alt_results) === 3 && !image_inputs($reuse) && isset($data['cached_visual_observations'])
        && array_column($data['selected_images'], 'id') === [$existing['id']]
        && $alt_results[$first['id']]['alt'] !== $alt_results[$existing['id']]['alt'], 'Repeated image pixels or a previous suggestion were not reused correctly.');
    expect(count($calls) === $before_batch + 2 && !image_inputs(end($calls)[2]), 'Identical image bytes were sent again for another placement.');
    $no_change = count($calls);
    drain($service, $gutenberg, usable($service->start($gutenberg, $batch)));
    expect(count($calls) === $no_change, 'Unchanged image and context were billed again.');
    $updated_bytes = pixels('jpg', 3);
    file_put_contents(get_attached_file($generic['id']), $updated_bytes);
    drain($service, $gutenberg, usable($service->start($gutenberg, alt_request($initial, [$unknown]))));
    expect(count($calls) === $no_change + 1 && count(image_inputs(end($calls)[2])) === 1, 'Replacing file bytes did not invalidate the vision cache.');
    expect(!Placements::read($gutenberg) && get_post_meta($photo['id'], Changes::ALT_META, true) === 'Original library alternative', 'Generate wrote an alt without approval.');
    echo "PASS First-click multimodal generation, individual polling, reused pixels, contextual alt, byte invalidation and manual save protection\n";

    $logo_bytes = pixels('png', 9, 'A & A Insulation');
    $private_chunk = 'tEXt' . "Comment\0CORT_PRIVATE_IMAGE_METADATA";
    $logo_bytes = substr($logo_bytes, 0, 33) . pack('N', strlen($private_chunk) - 4) . $private_chunk
        . pack('N', crc32($private_chunk)) . substr($logo_bytes, 33);
    $logo = attachment('image-701.png', 'img', '', '', $logo_bytes);
    require_once ABSPATH . 'wp-admin/includes/image.php';
    wp_update_attachment_metadata($logo['id'], wp_generate_attachment_metadata($logo['id'], get_attached_file($logo['id'])));
    $logo_post = fixture_post('A & A Insulation', image_block($logo, '', 'Official company logo'));
    $logo_document = usable($analyzer->read($logo_post));
    $alt_behavior = static function (array $result, array $data, array $inputs): array {
        expect(count($inputs) === 1 && str_starts_with($inputs[0]['image_url'], 'data:image/png;base64,'), 'Logo was not sent as PNG.');
        $bytes = base64_decode(explode(',', $inputs[0]['image_url'], 2)[1], true);
        expect(!str_contains($bytes, 'CORT_PRIVATE_IMAGE_METADATA'), 'Private image metadata was sent to OpenAI.');
        $width = getimagesizefromstring($bytes)[0];
        if ($inputs[0]['detail'] === 'low') {
            expect($width === 300, 'The WordPress medium image was not preferred.');
            $result['visual'] = '';
            $result['images'][0] = array_replace($result['images'][0], ['status' => 'needs_detail', 'alt' => '', 'reason' => 'Small logo lettering']);
        } else {
            expect($width === 680, 'Higher detail did not use the available larger image.');
            $result['images'][0]['alt'] = 'A & A Insulation logo';
        }
        return $result;
    };
    $logo_start = count($calls);
    $logo_response = drain($service, $logo_post, usable($service->start($logo_post, alt_request($logo_document, $logo_document['images']))));
    expect(count($calls) === $logo_start + 2 && $logo_response['job']['image_results']->{$logo_document['images'][0]['id']}['alt'] === 'A & A Insulation logo',
        'A detailed logo response did not reach the correct image.');
    expect($calls[$logo_start][2]['model'] === $calls[$logo_start + 1][2]['model'], 'Detail escalation changed models.');
    $alt_behavior = null;
    echo "PASS PNG logo, reduced WordPress variant, metadata stripping and one high-detail attempt on the chosen model\n";

    $linked_markup = '<!-- wp:html --><a href="/" aria-label="Inicio"><img src="' . esc_url($logo['url']) .
        '" class="wp-image-' . $logo['id'] . '" alt=""></a><!-- /wp:html -->';
    $linked_post = fixture_post('A & A Insulation en español', $linked_markup);
    $linked = usable($analyzer->read($linked_post));
    $alt_behavior = static function (array $result, array $data): array {
        expect($data['selected_images'][0]['purpose'] === 'home link' && $data['selected_images'][0]['link_label'] === 'Inicio',
            'The context of a linked image was lost.');
        $result['images'][0] = array_replace($result['images'][0], ['status' => 'decorative', 'alt' => '',
            'reason' => 'El enlace ya tiene un nombre accesible.']);
        return $result;
    };
    $functional = drain($service, $linked_post, usable($service->start($linked_post, alt_request($linked, $linked['images']))));
    expect($functional['job']['image_results']->{$linked['images'][0]['id']}['status'] === 'decorative'
        && !Placements::read($linked_post), 'A decorative suggestion was not returned for review or was saved automatically.');
    $alt_behavior = null;

    $bulk_markup = '';
    $mime_seen = [];
    $missing_upload = null;
    for ($index = 0; $index < 20; ++$index) {
        $format = ['jpg', 'png', 'webp'][$index % 3];
        $bytes = pixels($format, 30 + $index, $index % 2 ? 'Servicio' : 'Product');
        $fixture = attachment('img-20-' . $index . '.' . $format, 'img', '', '', $bytes);
        if ($index === 7) $missing_upload = [get_attached_file($fixture['id']), $bytes];
        $heading = $index === 11 ? 'Network failure' : ($index % 2 ? 'Servicios' : 'Products');
        $bulk_markup .= '<!-- wp:heading --><h2>' . $heading . '</h2><!-- /wp:heading -->' . image_block($fixture, '', 'Placement ' . $index);
    }
    $bulk_markup .= image_block($photo, 'Existing left alone') . image_block($decor, '', '', ' role="presentation"');
    unlink($missing_upload[0]);
    $bulk_post = fixture_post('Vision queue of twenty ' . $suffix, $bulk_markup, 'post');
    $bulk_document = usable($analyzer->read($bulk_post));
    $bulk_images = array_values(array_filter($bulk_document['images'], static fn(array $item): bool => $item['missing']));
    expect(count($bulk_images) === 20, 'The missing filter included an existing or decorative alternative.');
    $alt_behavior = static function (array $result, array $data, array $inputs) use (&$mime_seen): array {
        expect(count($inputs) === 1, 'The queue did not isolate a distinct attachment.');
        $bytes = base64_decode(explode(',', $inputs[0]['image_url'], 2)[1], true);
        $mime_seen[getimagesizefromstring($bytes)['mime']] = true;
        if ($data['selected_images'][0]['heading'] === 'Network failure') {
            return ['response' => ['code' => 429], 'body' => '{"error":{"code":"rate_limit_exceeded","message":"NEVER_SHOW_PROVIDER_BODY"}}', 'headers' => []];
        }
        return $result;
    };
    $before_bulk = count($calls);
    $bulk_request = alt_request($bulk_document, $bulk_images, 'gpt-6.1-terra');
    $bulk_result = drain($service, $bulk_post, usable($service->start($bulk_post, $bulk_request)));
    $bulk_results = (array) $bulk_result['job']['image_results'];
    $failures = array_filter($bulk_results, static fn(array $item): bool => $item['status'] === 'failed');
    expect(count($bulk_results) === 20 && count($failures) === 2 && count($calls) === $before_bulk + 22
        && !str_contains(wp_json_encode($failures), 'NEVER_SHOW_PROVIDER_BODY'), 'Bulk generation did not isolate file and API failures.');
    expect(count($mime_seen) === 3 && $calls[$before_bulk][2]['model'] === 'gpt-6.1-terra'
        && $bulk_results[$bulk_images[0]['id']]['alt'] === 'Blue equipment displayed on a workbench'
        && $bulk_results[$bulk_images[1]['id']]['alt'] === 'Equipo junto a un banco de trabajo', 'Format coverage or contextual placement mapping failed.');
    $alt_behavior = null;
    file_put_contents($missing_upload[0], $missing_upload[1]);
    $retry = alt_request($bulk_document, array_values(array_intersect_key(array_column($bulk_images, null, 'id'), $failures)), 'gpt-6.1-terra');
    $before_retry = count($calls);
    $retry_result = drain($service, $bulk_post, usable($service->start($bulk_post, $retry)));
    expect(count($calls) === $before_retry + 2 && count((array) $retry_result['job']['image_results']) === 2, 'Retry did not stay scoped to failed placements.');
    $review = usable($service->analyze($bulk_post, Settings::DEFAULT_MODEL, 'gpt-6.1-terra'));
    expect(count((array) $review['suggestions']['images']) === 20, 'Successful image results were lost after retry.');
    expect($review['model'] === 'gpt-6-luna' && $review['image_model'] === 'gpt-6.1-terra', 'The two model selectors were coupled.');
    echo "PASS Twenty placements, JPEG/PNG/WebP, Luna and Terra, per-row rate/file errors and limited retry with saved review results\n";

    $broken = attachment('broken.jpg', 'img', '', '', '<svg></svg>');
    $distinct = attachment('img-distinct.webp', 'img', '', '', pixels('webp', 84));
    $partial_post = fixture_post('Partial structured output ' . $suffix, image_block($distinct, '', 'First view') .
        image_block($distinct, '', 'Second view') . image_block($broken, '', 'Invalid image') . image_block($logo, '', 'Another logo usage'));
    $partial_doc = usable($analyzer->read($partial_post));
    $alt_behavior = static function (array $result, array $data): array {
        if (count($result['images']) === 2) {
            $result['images'][0]['alt'] = str_repeat('Long word ', 16);
        }
        return $result;
    };
    $partial = drain($service, $partial_post, usable($service->start($partial_post, alt_request($partial_doc, $partial_doc['images']))));
    $partial = (array) $partial['job']['image_results'];
    $partial_ids = array_column($partial_doc['images'], 'id');
    expect(array_map(static fn(string $id): string => $partial[$id]['status'], $partial_ids) === ['descriptive', 'failed', 'failed', 'descriptive']
        && str_contains($partial[$partial_doc['images'][2]['id']]['reason'], 'unsupported'), 'An invalid row or image erased the valid suggestions.');
    $alt_behavior = null;

    $short = $config;
    $short['budget'] = 0.010;
    $settings->save($short);
    $tokens = ['input_tokens' => 5000, 'output_tokens' => 100];
    $budget_post = fixture_post('Image generation budget ' . $suffix, image_block($photo, '') . image_block($distinct, ''));
    $budget_doc = usable($analyzer->read($budget_post));
    $before_budget = count($calls);
    $budget_result = drain($service, $budget_post, usable($service->start($budget_post, alt_request($budget_doc, $budget_doc['images'], 'gpt-6.1-terra'))));
    expect(count($calls) === $before_budget + 1 && $budget_result['usage']['estimated_usd'] === 0.0055
        && str_contains($budget_result['job']['image_results']->{$budget_doc['images'][1]['id']}['reason'], 'budget'), 'Cost limits were not enforced across the requested queue.');
    $settings->save($config);
    $tokens = ['input_tokens' => 91, 'output_tokens' => 57];
    $network_post = fixture_post('Network interruption ' . $suffix, image_block($distinct, '', 'Interrupted upload') . image_block($photo, '', 'Next image'));
    $network_doc = usable($analyzer->read($network_post));
    $alt_behavior = static function (array $result, array $data): array|\WP_Error {
        return $data['selected_images'][0]['caption'] === 'Interrupted upload'
            ? new \WP_Error('http_request_failed', 'PROVIDER_DEBUG redacted') : $result;
    };
    $network = drain($service, $network_post, usable($service->start($network_post, alt_request($network_doc, $network_doc['images']))));
    expect($network['usage']['usage_incomplete'] === 1 && $network['usage']['input_tokens'] === 91
        && $network['job']['image_results']->{$network_doc['images'][0]['id']}['status'] === 'failed'
        && $network['job']['image_results']->{$network_doc['images'][1]['id']}['status'] === 'descriptive'
        && !str_contains(wp_json_encode($network), 'PROVIDER_DEBUG'), 'A connection failure interrupted the queue, misstated usage or exposed HTTP details.');
    $alt_behavior = null;
    $before_cooldown = count($calls);
    verify_error($service->start($network_post, alt_request($network_doc, [$network_doc['images'][0]])), 'confirm_retry');
    expect(count($calls) === $before_cooldown, 'An uncertain submission was retransmitted immediately.');
    expect(count(array_filter($calls, static fn(array $call): bool => !str_contains($call[1], '/responses'))) === 0, 'An image generation or web endpoint was called.');
    echo "PASS Link context, decorative review, partial output, malformed file, budget and connection uncertainty\n";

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
    verify_error($service->save($gutenberg, $shared + ['confirm_shared' => true]), 'replace_alt');
    $shared['images'][0]['replace_existing'] = true;
    usable($service->save($gutenberg, $shared + ['confirm_shared' => true]));
    expect(get_post_meta($photo['id'], Changes::ALT_META, true) === 'Updated shared library alt' &&
        usable($analyzer->read($blog))['images'][0]['alt'] === 'Independent blog alternative', 'Attachment alt did not persist independently.');
    $native_image = new \WP_HTML_Tag_Processor(wp_get_attachment_image($photo['id'], 'full'));
    expect($native_image->next_tag('IMG') && $native_image->get_attribute('alt') === 'Updated shared library alt', 'WordPress did not render the approved Media Library alt.');
    $flex_current = usable($analyzer->read($flex));
    $classic_current = usable($analyzer->read($classic));
    $flex_alt = 'Prototypes shown in the Flexbox workshop';
    $classic_alt = 'Prototypes shown in the classic workshop';
    foreach ([[$flex_current, $flex_alt, $elementor_raw], [$classic_current, $classic_alt, $classic_raw]] as [$document, $alt, $raw]) {
        $id = $document['id'];
        usable($service->save($id, ['approved' => true, 'revision' => $document['revision'],
            'images' => [image_change(end($document['images']), $alt, 'placement', false, true)]]));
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
    expect($failed['job']['phase'] === 'retry_submit' && $failed['job']['diagnostics'][0]['code'] === 'rate'
        && !str_contains(wp_json_encode($failed), 'secret diagnostics'), 'HTTP errors leaked provider details or skipped controlled retry.');
    echo "PASS Conflicting attachment edits, other-editor lock, rollback, budget and safe HTTP errors\n";
    echo 'FIXTURE ' . wp_json_encode(['provider' => $provider, 'gutenberg' => $gutenberg, 'flex' => $flex, 'classic' => $classic,
        'blog' => $blog, 'bulk' => $bulk_post, 'logo' => $logo_post, 'photo' => $photo['id'], 'title' => $metadata['title'], 'description' => $metadata['description'],
        'gutenberg_alt' => $place_alt, 'flex_alt' => $flex_alt, 'classic_alt' => $classic_alt]) . "\n";
} finally {
    $settings->save($original_settings);
}
