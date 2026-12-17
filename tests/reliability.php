<?php
/** Disposable WordPress integration. Every outgoing HTTP request is intercepted. */
namespace CortAIStudioTests\Reliability;

use CortAIStudio\{Article, Diagnostics, Drafts, ErrorHistory, Images, Jobs, OpenAI, Retry, Settings, Sources, Usage, Writer};
use WP_Error;
use WP_REST_Request;

$root = rtrim((string) getenv('CORT_AI_TEST_WP_ROOT'), '/\\');
if (PHP_SAPI !== 'cli' || !$root || !is_file($root . '/.cort-ai-studio-test') ||
    trim(file_get_contents($root . '/.cort-ai-studio-test')) !== 'CORT_AI_STUDIO_ISOLATED_TEST') exit(1);
require $root . '/wp-load.php';
if (!defined('CORT_AI_PB_TEST_INSTALLATION') || CORT_AI_PB_TEST_INSTALLATION !== true || wp_get_environment_type() !== 'local') exit(1);

function check(bool $condition, string $message): void
{
    if (!$condition) throw new \RuntimeException($message);
}

function ok(mixed $value): mixed
{
    if (is_wp_error($value)) throw new \RuntimeException($value->get_error_code() . ' ' . $value->get_error_message());
    return $value;
}

function http(int $status, mixed $body, array $headers = []): array
{
    return ['response' => ['code' => $status], 'headers' => $headers + ['x-request-id' => 'req_reliability'],
        'body' => is_string($body) ? $body : wp_json_encode($body)];
}

function response(string $id, array $article, ?array $usage): array
{
    return ['id' => $id, 'status' => 'completed', 'usage' => $usage, 'output' => [['type' => 'message', 'role' => 'assistant',
        'content' => [['type' => 'output_text', 'text' => wp_json_encode($article)]]]]];
}

function form(array $flags = []): array
{
    return $flags + ['request_id' => wp_generate_uuid4(), 'topic' => 'Reliability test article', 'length' => 'short', 'tone' => 'informative',
        'language' => 'en', 'model' => Settings::DEFAULT_MODEL, 'effort' => 'medium', 'internal' => false, 'seo' => false];
}

function reset_cooldown(): void
{
    global $wpdb;
    $wpdb->query("UPDATE {$wpdb->prefix}cort_ai_studio_jobs SET created_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 30 SECOND)");
}

function due(Jobs $jobs, int $id): void
{
    $claimed = $jobs->claim($id);
    check(is_array($claimed), 'The isolated job should be claimable.');
    $claimed['state']['retry_at'] = 0;
    check($jobs->store($claimed, true), 'Could not make the mocked poll due.');
}

$admin = get_user_by('login', 'cort_test_admin');
check($admin instanceof \WP_User, 'Create the disposable test admin.');
wp_set_current_user($admin->ID);
$settings = new Settings();
$settings->save_key('sk-cort-ai-isolated-test-key', false);
$settings->save(array_replace($settings->read(), ['budget' => 25]));
$api = new OpenAI($settings);
$jobs = new Jobs();
check($jobs->ready() && !$jobs->active(), 'Use a disposable site without another running Writer fixture.');
$make_writer = static fn() => new Writer($settings, $jobs, $api, new Sources(), new Article(), new Drafts(), new Images());
$writer = $make_writer();
$queue = [];
$calls = [];
add_filter('pre_http_request', static function ($pre, array $args, string $url) use (&$queue, &$calls) {
    if (!str_starts_with($url, 'https://api.openai.com/v1/')) return new WP_Error('test_blocked', 'Test networking is blocked.');
    $calls[] = [$args['method'], $url, $args['timeout'], $args['sslverify'], $args['body'] ?? ''];
    if (!$queue) throw new \RuntimeException('Unexpected provider request.');
    return array_shift($queue);
}, 10, 3);

$context = ['module' => 'writer', 'operation_id' => wp_generate_uuid4(), 'stage' => 'text_start'];
$payload = ['model' => Settings::DEFAULT_MODEL, 'background' => true, 'reasoning' => ['effort' => 'high']];
$secret = 'sk-cort-ai-isolated-test-key Authorization Bearer abc Cookies nonce private@example.test C:\\private\\wp-config.php data:image/jpeg;base64,ZmFrZV9waXhlbHM= confidential client brief';
$invalid = [
    [400, 'invalid_request_error', 'invalid_request', 'intervention'], [400, 'unsupported_parameter', 'parameters', 'intervention'],
    [400, 'context_length_exceeded', 'context', 'intervention'], [401, 'invalid_api_key', 'invalid_key', 'intervention'],
    [401, null, 'authentication', 'intervention'], [403, 'permission_denied', 'openai_permission', 'intervention'],
    [429, 'rate_limit_exceeded', 'rate', 'safe'], [429, 'insufficient_quota', 'quota', 'intervention'],
    [429, null, 'throttled', 'intervention'], [500, 'server_error', 'server', 'confirm'],
    [503, 'server_overloaded', 'unavailable', 'confirm'], [504, null, 'gateway', 'confirm'], [413, null, 'request_size', 'intervention'],
];
foreach ($invalid as [$status, $type, $classification, $retry]) {
    $queue[] = http($status, ['error' => ['code' => $type, 'message' => $secret]], ['retry-after' => '15']);
    $failure = $api->start($payload, $context);
    check(is_wp_error($failure), 'Expected a structured error.');
    $report = Diagnostics::capture($failure, $context);
    check($report['code'] === $classification && $report['retry'] === $retry && $report['http_status'] === $status, 'Incorrect classification for HTTP ' . $status . ' ' . $type);
    check($report['operation_id'] === $context['operation_id'] && $report['request_id'] === 'req_reliability' && $report['retry_after'] === 15, 'Missing HTTP evidence.');
    foreach (['sk-cort-ai', 'Bearer', 'private@example', 'wp-config.php', 'ZmFrZV', 'client brief'] as $unsafe) {
        check(!str_contains(wp_json_encode($report), $unsafe), 'Sensitive error content reached diagnostics.');
    }
    check($retry !== 'safe' || (Retry::delay($failure, 0) >= 15 && Retry::delay($failure, 3) === null), 'Retry-After or retry limit was ignored.');
}
foreach ([28 => 'timeout', 6 => 'dns', 60 => 'ssl', 7 => 'endpoint_unreachable', 56 => 'network'] as $curl => $classification) {
    $queue[] = new WP_Error('http_request_failed', 'cURL error ' . $curl . ': ' . $secret);
    $report = $api->start($payload, $context)->get_error_data()['diagnostic'];
    check($report['code'] === $classification && $report['curl_error'] === $curl && !isset($report['http_status']), 'Transport evidence was lost.');
    check($report['usage_status'] === (in_array($curl, [28, 56], true) ? 'unknown' : 'not_applicable'), 'Transport usage uncertainty was misclassified.');
}
check($calls[0][2] === 20 && $calls[0][3] === true && Retry::header(gmdate('D, d M Y H:i:s', 110) . ' GMT', 100) === 10, 'Unexpected timeout, SSL, or Retry-After parsing.');
$queue[] = http(200, '{bad json');
check($api->start($payload)->get_error_data()['diagnostic']['code'] === 'json', 'Invalid HTTP JSON was not detected.');
check($api->response_error(['status' => 'incomplete', 'id' => 'resp_incomplete', 'incomplete_details' => ['reason' => 'max_output_tokens']])->get_error_data()['diagnostic']['incomplete_reason'] === 'max_output_tokens', 'Incomplete reason was lost.');
check(OpenAI::structured(['output' => [['type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'refusal', 'refusal' => $secret]]]]])->get_error_code() === 'cort_ai_refusal', 'Refusal was not detected.');
check(Usage::has_tokens(['usage' => ['input_tokens' => 0, 'output_tokens' => 0]]) && !Usage::has_tokens(['usage' => ['input_tokens' => 0]]), 'Zero and missing usage were conflated.');
check(Usage::from_image([], Usage::defaults())['estimated_usd'] === 0.0, 'Unmeasured image usage was charged as an estimate.');
echo "PASS HTTP classification, transport evidence, privacy, timeouts, usage and retry policy\n";

$line = ['text' => 'The article is already safely generated.', 'links' => []];
$article = ['title' => 'Durable generated draft', 'introduction' => [$line], 'sections' => [['heading' => 'Section',
    'blocks' => [['kind' => 'paragraph', 'lines' => [$line]]]]], 'conclusion' => [$line], 'call_to_action' => $line,
    'images' => [['slot' => 'featured', 'after_section' => 0, 'title' => 'Editorial photo', 'alt' => 'Test photo', 'prompt' => 'A neutral editorial photo.']]];

reset_cooldown();
$input = form(['featured' => true, 'tones' => ['professional', 'informative', 'conversational']]);
$job = ok($writer->start($input));
check(ok($writer->start($input))['id'] === $job['id'], 'Duplicate submissions created different operations.');
ok($writer->advance($job['id']));
$queue[] = http(429, ['error' => ['code' => 'rate_limit_exceeded']], ['retry-after' => '120']);
$job = ok($writer->advance($job['id']));
$count = count($calls);
check($jobs->find($job['id'])['state']['retry_at'] >= time() + 119, 'Retry-After was not persisted.');
ok($writer->advance($job['id']));
check(count($calls) === $count, 'A request was retried before Retry-After.');
due($jobs, $job['id']);
$queue[] = http(200, ['id' => 'resp_durable_draft', 'status' => 'queued']);
ok($writer->advance($job['id']));
$reloaded = $make_writer();
$current = ok($reloaded->current())['job'];
check($current['id'] === $job['id'] && $jobs->find($job['id'])['state']['response_id'] === 'resp_durable_draft', 'Background ID did not survive reload.');
check($current['tones'] === $input['tones'], 'The saved tone blend did not survive reload.');
$lease = $jobs->claim($job['id']);
$count = count($calls);
ok($reloaded->advance($job['id']));
check(count($calls) === $count && $jobs->store($lease, true), 'A parallel request exceeded the operation lease.');
due($jobs, $job['id']);
$queue[] = http(200, response('resp_durable_draft', $article, ['input_tokens' => 25, 'output_tokens' => 50]));
ok($reloaded->advance($job['id']));
$count = count($calls);
$reject_save = static fn(bool $empty, array $post): bool => $empty || $post['post_title'] === 'Durable generated draft';
add_filter('wp_insert_post_empty_content', $reject_save, 10, 2);
$job = ok($reloaded->advance($job['id']));
remove_filter('wp_insert_post_empty_content', $reject_save, 10);
check($job['can_resume'] && !$job['draft_saved'] && !empty($jobs->find($job['id'])['state']['article']), 'Failed save lost the article workspace.');
$job = ok($reloaded->advance($job['id'], 'resume', false, $job['recovery_id']));
check($job['draft_saved'] && count($calls) === $count && $job['usage']['input_tokens'] === 25 && $job['tones'] === $input['tones'], 'Restoring the draft lost tones, sent another generation, or double counted usage.');
$post_id = $job['post']['id'];
ok($reloaded->advance($job['id']));
$queue[] = new WP_Error('http_request_failed', 'cURL error 28: read timed out');
$job = ok($reloaded->advance($job['id']));
$count = count($calls);
check($job['can_skip'] && $job['confirmation_required'] && $job['usage']['usage_incomplete'] === 1, 'The failed image did not retain recovery options.');
ok($reloaded->advance($job['id'], 'retry', false, $job['recovery_id']));
check(count($calls) === $count, 'Unconfirmed image retry sent another request.');
ok($reloaded->advance($job['id'], 'skip', false, $job['recovery_id']));
$job = ok($reloaded->advance($job['id']));
check($job['status'] === 'partial' && $job['post']['id'] === $post_id && count($calls) === $count, 'Partial draft recovery generated another article or image.');
echo "PASS durable poll across reload, duplicate requests and lease, WordPress save recovery, partial image failure\n";

reset_cooldown();
$job = ok($writer->start(form()));
$legacy = $jobs->claim($job['id']);
check(is_array($legacy), 'The legacy fixture should be claimable.');
unset($legacy['state']['options']['tones'], $legacy['state']['options']['default_tones']);
$legacy['state']['options']['tone'] = 'informative';
check($jobs->store($legacy, true) && ok($reloaded->current())['job']['tones'] === ['informative'], 'Legacy tone was lost when reopening the job.');
ok($writer->advance($job['id']));
$queue[] = http(200, ['id' => 'resp_expired_draft', 'status' => 'queued']);
ok($writer->advance($job['id']));
$sent = json_decode($calls[array_key_last($calls)][4], true);
check(json_decode($sent['input'], true)['brief']['selected_writing_tones'] === ['Informative'], 'The legacy saved tone did not reach OpenAI.');
due($jobs, $job['id']);
$queue[] = http(404, ['error' => ['code' => 'response_not_found', 'message' => $secret]]);
$job = ok($writer->advance($job['id']));
check($job['confirmation_required'] && $job['diagnostics'][0]['code'] === 'response_missing' && $job['diagnostics'][0]['response_id'] === 'resp_expired_draft', 'Expired response was lost or silently resubmitted.');
ok($writer->stop($job['id']));
check(!$queue, 'An expected provider call was not made.');
echo "PASS expired Background Mode response requires confirmation\n";

$jpeg = (string) getenv('CORT_AI_TEST_JPEG');
if (is_file($jpeg)) {
    reset_cooldown();
    $job = ok($writer->start(form(['featured' => true])));
    ok($writer->advance($job['id']));
    $queue[] = http(200, response('resp_media_checkpoint', $article, ['input_tokens' => 40, 'output_tokens' => 80]));
    for ($i = 0; $i < 3; ++$i) $job = ok($writer->advance($job['id']));
    $post_id = $job['post']['id'];
    $queue[] = http(200, ['data' => [['b64_json' => base64_encode(file_get_contents($jpeg))]], 'usage' => [
        'input_tokens' => 10, 'output_tokens' => 20, 'input_tokens_details' => ['image_tokens' => 0],
    ]]);
    $reject_attachment = static fn(bool $empty, array $post): bool => $empty || $post['post_type'] === 'attachment';
    add_filter('wp_insert_post_empty_content', $reject_attachment, 10, 2);
    $job = ok($writer->advance($job['id']));
    remove_filter('wp_insert_post_empty_content', $reject_attachment, 10);
    check($job['can_resume'] && $job['usage']['images'] === 1, 'Failed upload did not keep the image and measured usage.');
    $count = count($calls);
    ok($writer->advance($job['id'], 'resume', false, $job['recovery_id']));
    $job = ok($writer->advance($job['id']));
    $attachments = get_children(['post_parent' => $post_id, 'post_type' => 'attachment', 'post_status' => 'inherit']);
    check($job['usage']['input_tokens'] === 50 && count($attachments) === 1 && count($calls) === $count, 'Media recovery duplicated a file, request, or usage.');
    echo "PASS held image survives Media Library write failure without another provider request\n";
}

ErrorHistory::clear();
for ($i = 0; $i < 105; ++$i) Diagnostics::capture(Diagnostics::make('database'), $context);
check(count(ErrorHistory::recent()) === 100, 'Error History did not enforce retention.');
$request = new WP_REST_Request('GET', '/cort-ai-studio/v1/diagnostics');
wp_set_current_user(0);
check(rest_do_request($request)->get_status() >= 400, 'Error History was exposed publicly.');
wp_set_current_user($admin->ID);
check(rest_do_request($request)->get_status() === 403, 'Error History did not require a nonce.');
$request->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
check(count(rest_do_request($request)->get_data()['entries']) === 100, 'The administrator could not consult Error History.');
$queue[] = http(200, ['id' => Settings::DEFAULT_MODEL]);
$queue[] = http(200, ['data' => [['id' => Settings::DEFAULT_MODEL]]]);
$test = new WP_REST_Request('POST', '/cort-ai-studio/v1/connection');
$test->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
delete_transient('cort_ai_studio_test_' . $admin->ID);
$checked = rest_do_request($test);
check($checked->get_status() === 200 && $checked->get_data()['checks']['authenticated'] === true && !$queue, 'Connection diagnostics did not report the free checks.');
check(array_column(array_slice($calls, -2), 0) === ['GET', 'GET'], 'Connection test sent a generative request.');
$clear = new WP_REST_Request('POST', '/cort-ai-studio/v1/diagnostics/clear');
$clear->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
$clear->set_header('Content-Type', 'application/json');
$clear->set_body('{"approved":true}');
check(rest_do_request($clear)->get_status() === 200 && ErrorHistory::recent() === [], 'The confirmed clear action did not empty history.');
echo "PASS history retention, REST capabilities and token-free connection checks\n";
