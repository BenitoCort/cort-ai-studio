<?php
/** Copy to disposable WordPress wp-content/mu-plugins only for HTTP tests. */
defined('ABSPATH') || exit;
if (PHP_SAPI !== 'cli-server' || !defined('CORT_AI_PB_TEST_INSTALLATION') || CORT_AI_PB_TEST_INSTALLATION !== true || wp_get_environment_type() !== 'local' ||
    !is_file(ABSPATH . '.cort-ai-studio-test') || trim(file_get_contents(ABSPATH . '.cort-ai-studio-test')) !== 'CORT_AI_STUDIO_ISOLATED_TEST') return;
add_filter('pre_http_request', static function ($pre, $args, $url) {
    if (!str_starts_with($url, 'https://api.openai.com/v1')) return new WP_Error('test_network_blocked', 'External networking disabled in HTTP tests.');
    require_once dirname(CORT_AI_STUDIO_FILE) . '/tests/fixtures.php';
    if (str_contains($url, '/models/')) return ['response' => ['code' => 200], 'headers' => [], 'body' => wp_json_encode(['id' => basename($url)])];
    if (str_ends_with($url, '/models')) return ['response' => ['code' => 200], 'headers' => [], 'body' => wp_json_encode(['data' => [['id' => 'gpt-6-luna'], ['id' => 'gpt-6.1-terra'], ['id' => 'gpt-6.2-sol']]])];
    if (str_ends_with($url, '/images/generations')) {
        return ['response' => ['code' => 503], 'headers' => ['x-request-id' => 'req_browser_image'], 'body' => '{"error":{"code":"server_overloaded"}}'];
    }
    if (preg_match('~/responses/(resp_browser_[a-f0-9-]+)$~D', $url, $match)) {
        $stored = get_transient($match[1]);
        return ['response' => ['code' => $stored ? 200 : 404], 'headers' => ['x-request-id' => 'req_browser_poll'], 'body' => wp_json_encode($stored ?: ['error' => ['code' => 'response_not_found']])];
    }
    $payload = json_decode($args['body'] ?? '{}', true);
    $schema = $payload['text']['format']['name'] ?? '';
    if ($schema === 'cort_ai_blog_article') {
        $id = 'resp_browser_' . wp_generate_uuid4();
        $line = ['text' => 'This article was generated for a disposable browser test.', 'links' => []];
        $article = ['title' => 'Browser recovery draft', 'introduction' => [$line], 'sections' => [['heading' => 'First steps',
            'blocks' => [['kind' => 'paragraph', 'lines' => [$line]]]]], 'conclusion' => [$line], 'call_to_action' => $line,
            'images' => [['slot' => 'featured', 'after_section' => 0, 'title' => 'Test photo', 'alt' => 'Test photo', 'prompt' => 'An editorial image.']]];
        set_transient($id, ['id' => $id, 'status' => 'completed', 'usage' => ['input_tokens' => 40, 'output_tokens' => 90],
            'output' => [['type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => wp_json_encode($article)]]]]], 15 * MINUTE_IN_SECONDS);
        return ['response' => ['code' => 200], 'headers' => ['x-request-id' => 'req_browser_create'], 'body' => wp_json_encode(['id' => $id, 'status' => 'queued'])];
    }
    $plan = CortAIStudioTests\plan(2);
    $plan['sections'][0]['label'] = 'Hero';
    $plan['sections'][0]['columns'][0]['widgets'][0]['text'] = 'Build your next chapter';
    $plan['sections'][0]['columns'][0]['widgets'][0]['size'] = 48;
    $plan['sections'][0]['columns'][0]['widgets'][1]['text'] = 'An isolated test of native Elementor preview and approval.';
    $plan['sections'][1]['label'] = 'Our services';
    $plan['sections'][1]['columns'] = array_fill(0, 3, ['widgets' => [CortAIStudioTests\widget('icon'), CortAIStudioTests\widget('heading', 'A clear service'), CortAIStudioTests\widget('text-editor', 'Confirmed test information.')]]);
    if ($schema === 'cort_ai_design_direction') $plan = CortAIStudioTests\direction(2);
    if ($schema === 'cort_ai_create_page') $plan = CortAIStudioTests\image_slot_homepage();
    if ($schema === 'cort_ai_seo_seo') {
        $plan = ['title' => 'Design Workshop and Agenda', 'alternative_title' => 'Design Workshop Details',
            'description' => 'Review our workshop agenda and explore examples of design prototypes.', 'intent' => 'Find workshop details'];
    }
    if ($schema === 'cort_ai_seo_image_alt') {
        $context = json_decode($payload['input'][0]['content'][0]['text'] ?? '{}', true);
        $images = array_values(array_filter($payload['input'][0]['content'], static fn($part) => $part['type'] === 'input_image'));
        if (!$images && empty($context['cached_visual_observations'])) {
            return new WP_Error('missing_image', 'Expected image bytes or saved observations in the vision request.');
        }
        if (($context['selected_images'][0]['heading'] ?? '') === 'Network failure' && $payload['model'] === 'gpt-6-luna') {
            return ['response' => ['code' => 429], 'body' => '{"error":{"code":"rate_limit_exceeded"}}', 'headers' => []];
        }
        $plan = ['visual' => $images ? 'A circular design and an inscription.' : '', 'images' => array_map(
            static fn($image) => ['id' => $image['id'], 'status' => 'descriptive', 'reason' => '',
                'alt' => ($image['heading'] ?? '') === 'Servicios' ? 'Equipo junto a un banco de trabajo' : 'Workshop team reviewing printed prototypes'],
            array_reverse($context['selected_images'] ?? [])
        )];
    }
    return ['response' => ['code' => 200], 'headers' => [], 'body' => wp_json_encode([
        'id' => 'resp_http_' . wp_generate_uuid4(), 'status' => 'completed', 'usage' => ['input_tokens' => 120, 'output_tokens' => 220],
        'output' => [['type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => wp_json_encode($plan)]]]],
    ])];
}, 10, 3);
