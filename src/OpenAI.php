<?php
namespace CortAIStudio;

use WP_Error;

defined('ABSPATH') || exit;

final class OpenAI
{
    private const ROOT = 'https://api.openai.com/v1';
    private const QUOTA = ['insufficient_quota', 'billing_hard_limit_reached', 'credit_balance_exhausted', 'billing_not_active',
        'api_key_spend_limit_exceeded', 'project_spend_limit_exceeded', 'organization_spend_limit_exceeded',
        'organization_usage_limit_exceeded', 'usage_limit_exceeded'];
    private const IMAGE_INPUT = ['invalid_image', 'invalid_image_format', 'image_parse_error', 'invalid_image_mode',
        'image_too_large', 'image_too_small', 'unsupported_image_media_type'];
    private const REFUSAL = ['content_policy_violation', 'moderation_blocked', 'safety_violations', 'content_filter'];

    public function __construct(private Settings $settings)
    {
    }

    public function test(string $model): array|WP_Error
    {
        $context = ['module' => 'settings', 'stage' => 'test_connection', 'model' => $model];
        $body = $this->request('GET', '/models/' . rawurlencode($model), $context, null, 8);
        if (is_array($body) && ($body['id'] ?? '') !== $model) {
            return Diagnostics::make('format', $context, $body['_cort_http']);
        }
        return $body;
    }

    public function models(): array|WP_Error
    {
        return $this->request('GET', '/models', ['module' => 'settings', 'stage' => 'list_models'], null, 8);
    }

    public function start(array $payload, array $context = []): array|WP_Error
    {
        $context = array_filter([
            'model' => $payload['model'] ?? null,
            'reasoning' => $payload['reasoning']['effort'] ?? null,
        ]) + $context;
        $stage = $context['stage'] ?? '';
        $timeout = match ($stage) {
            'research_start', 'design_submit' => 20,
            'seo_generation', 'image_analysis' => 15,
            default => 15,
        };
        if (in_array($context['reasoning'] ?? '', ['high', 'xhigh', 'max'], true)) $timeout += 5;
        return $this->request('POST', '/responses', $context, $payload, $timeout, chargeable: true);
    }

    public function retrieve(string $id, array $context = []): array|WP_Error
    {
        return $this->response_request('GET', $id, $context);
    }

    public function cancel(string $id, array $context = []): array|WP_Error
    {
        return $this->response_request('POST', $id, $context);
    }

    public function image(string $prompt, string $size, string $quality, array $context = []): array|WP_Error
    {
        unset($context['reasoning']);
        $timeout = match ($quality) { 'low' => 65, 'high' => 110, default => 90 };
        return $this->request('POST', '/images/generations', ['model' => Settings::IMAGE_MODEL] + $context, [
            'model' => Settings::IMAGE_MODEL, 'prompt' => $prompt, 'n' => 1, 'size' => $size, 'quality' => $quality,
            'output_format' => 'jpeg', 'output_compression' => 86,
        ], $timeout, 24 * MB_IN_BYTES, true);
    }

    public function response_error(array $body, array $context = []): WP_Error
    {
        $evidence = self::evidence($body);
        $reason = $body['incomplete_details']['reason'] ?? '';
        $status = $body['status'] ?? '';
        if ($reason === 'content_filter') return Diagnostics::make('refusal', $context, $evidence + ['provider_code' => 'content_filter'], 'cort_ai_filtered');
        if ($status === 'incomplete') {
            $reason = in_array($reason, ['max_output_tokens', 'max_messages', 'steered', 'reasoning_deadline_exceeded'], true) ? $reason : null;
            return Diagnostics::make('incomplete', $context, $evidence + ['incomplete_reason' => $reason]);
        }
        if ($status === 'cancelled') return Diagnostics::make('cancelled', $context, $evidence);
        if (is_array($body['error'] ?? null)) return $this->provider_error($body['error'], $context, $evidence + ['retry' => 'intervention'], false, false);
        return Diagnostics::make($status === 'failed' ? 'content' : 'format', $context, $evidence);
    }

    public static function evidence(array $response): array
    {
        return ($response['_cort_http'] ?? []) + [
            'response_id' => self::response_id($response['id'] ?? null),
            'usage_status' => Usage::has_tokens($response) ? 'measured' : 'unknown',
        ];
    }

    public static function response_id(mixed $id): ?string
    {
        return is_string($id) && preg_match('/^resp_[A-Za-z0-9_-]{1,240}$/D', $id) ? $id : null;
    }

    public static function structured(array $response): array|WP_Error
    {
        $text = '';
        $evidence = self::evidence($response);
        foreach (is_array($response['output'] ?? null) ? $response['output'] : [] as $item) {
            if (($item['type'] ?? '') !== 'message' || ($item['role'] ?? '') !== 'assistant') continue;
            foreach (is_array($item['content'] ?? null) ? $item['content'] : [] as $part) {
                if (($part['type'] ?? '') === 'refusal') return Diagnostics::make('refusal', [], $evidence);
                if (($part['type'] ?? '') === 'output_text' && is_string($part['text'] ?? null)) $text .= $part['text'];
            }
        }
        if ($text === '') return Diagnostics::make('format', [], $evidence);
        $decoded = json_decode($text, true, 32);
        if (json_last_error() !== JSON_ERROR_NONE) return Diagnostics::make('json', [], $evidence);
        return is_array($decoded) ? $decoded : Diagnostics::make('structured', [], $evidence);
    }

    private function response_request(string $method, string $id, array $context): array|WP_Error
    {
        if (self::response_id($id) === null) return Diagnostics::make('response_id', $context);
        $result = $this->request($method, '/responses/' . rawurlencode($id) . ($method === 'POST' ? '/cancel' : ''), $context, response_id: $id);
        if (is_array($result) && self::response_id($result['id'] ?? null) !== $id) {
            return Diagnostics::make('response_id', $context, ($result['_cort_http'] ?? []) + ['response_id' => $id, 'retry' => 'safe']);
        }
        return $result;
    }

    private function request(
        string $method, string $path, array $context, ?array $payload = null, int $timeout = 12,
        int $max_bytes = 2 * MB_IN_BYTES, bool $chargeable = false, ?string $response_id = null
    ): array|WP_Error {
        $key = $this->settings->api_key();
        if ($key === '' || !preg_match('/^[A-Za-z0-9_.-]{12,512}$/D', $key)) {
            return Diagnostics::make($key === '' ? 'missing_key' : 'invalid_key', $context, ['usage_status' => 'not_applicable', 'response_id' => $response_id]);
        }
        $client_id = wp_generate_uuid4();
        $args = [
            'method' => $method, 'timeout' => $timeout, 'redirection' => 0, 'sslverify' => true,
            'limit_response_size' => $max_bytes, 'headers' => ['Authorization' => 'Bearer ' . $key, 'Accept' => 'application/json', 'X-Client-Request-Id' => $client_id],
        ];
        if ($payload !== null) {
            $encoded = wp_json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (!is_string($encoded)) return Diagnostics::make('invalid_request', $context, ['usage_status' => 'not_applicable']);
            $args['headers']['Content-Type'] = 'application/json';
            $args['body'] = $encoded;
        }
        $started = microtime(true);
        $http = wp_remote_request(self::ROOT . $path, $args);
        $evidence = ['client_request_id' => $client_id, 'elapsed_ms' => (int) round((microtime(true) - $started) * 1000), 'timeout_seconds' => $timeout];
        if ($response_id !== null) $evidence['response_id'] = $response_id;
        if (is_wp_error($http)) return Diagnostics::transport($http, $context, $evidence, $chargeable);

        $status = (int) wp_remote_retrieve_response_code($http);
        $raw = wp_remote_retrieve_body($http);
        $body = json_decode($raw, true, 48);
        $request_id = wp_remote_retrieve_header($http, 'x-request-id');
        $evidence += [
            'http_status' => $status > 0 ? $status : null,
            'request_id' => is_string($request_id) && !str_contains($request_id, $key) && preg_match('/^req[-_][A-Za-z0-9_-]{1,100}$/D', $request_id) ? $request_id : null,
            'retry_after' => Retry::header(wp_remote_retrieve_header($http, 'retry-after'), time()),
        ];
        if (is_array($body) && self::response_id($body['id'] ?? null) !== null) $evidence += ['response_id' => $body['id']];
        if ($status < 200 || $status >= 300) {
            $error = is_array($body['error'] ?? null) ? $body['error'] : [];
            if ($status === 403 && !$error && (wp_remote_retrieve_header($http, 'cf-mitigated') === 'challenge' ||
                preg_match('/\b(?:mod_security|modsecurity|web application firewall)\b/i', substr($raw, 0, 16000)))) {
                return Diagnostics::make('firewall', $context, $evidence + ['usage_status' => $chargeable ? 'unknown' : 'not_applicable']);
            }
            return $this->provider_error($error, $context, $evidence, $chargeable, str_starts_with($path, '/models/'));
        }
        if (!is_array($body) || array_is_list($body)) {
            return Diagnostics::make('json', $context, $evidence + [
                'usage_status' => $chargeable ? 'unknown' : 'not_applicable', 'retry' => $chargeable ? 'confirm' : 'safe',
            ]);
        }
        $body['_cort_http'] = $evidence;
        return $body;
    }

    private function provider_error(array $error, array $context, array $evidence, bool $chargeable, bool $model_endpoint): WP_Error
    {
        $status = $evidence['http_status'] ?? null;
        $code = is_string($error['code'] ?? null) ? $error['code'] : ($error['type'] ?? '');
        $message = is_string($error['message'] ?? null) ? substr($error['message'], 0, 4096) : '';
        $type = match (true) {
            $code === 'invalid_api_key' => 'invalid_key',
            $status === 401, $code === 'authentication_error' => 'authentication',
            in_array($code, self::QUOTA, true), $status === 402 => 'quota',
            in_array($code, self::REFUSAL, true) => 'refusal',
            in_array($code, self::IMAGE_INPUT, true) => 'image_input',
            $code === 'model_not_found', $code === 'model_not_available', ($status === 404 && $model_endpoint) => 'model',
            $code === 'permission_denied', $status === 403 && ($error || !empty($evidence['request_id'])) => 'openai_permission',
            $status === 404 && isset($evidence['response_id']) => 'response_missing',
            in_array($code, ['rate_limit_exceeded', 'slow_down'], true) => 'rate',
            $status === 429 => 'throttled',
            $code === 'context_length_exceeded' => 'context',
            in_array($code, ['unsupported_parameter', 'unsupported_value', 'invalid_parameter'], true),
                in_array($status, [400, 422], true) && (bool) preg_match('/\b(?:unsupported parameter|parameter .* is not supported|does not support (?:this |the )?parameter)\b/i', $message) => 'parameters',
            $status === 413 => 'request_size',
            $status === 504 => 'gateway',
            $status === 408, $code === 'request_timeout' => 'timeout',
            $status === 503, $code === 'server_overloaded' => 'unavailable',
            $status >= 500, in_array($code, ['server_error', 'internal_error'], true) => 'server',
            in_array($status, [400, 404, 405, 422], true), $code === 'invalid_request_error' => 'invalid_request',
            default => 'openai_unknown',
        };
        $possibly_sent = in_array($type, ['timeout', 'server', 'unavailable', 'gateway', 'throttled', 'openai_unknown'], true);
        $retry = match (true) {
            $type === 'rate', !$chargeable && in_array($type, ['timeout', 'server', 'unavailable', 'gateway'], true) => 'safe',
            $chargeable && $possibly_sent && $type !== 'throttled' => 'confirm',
            default => 'intervention',
        };
        $known = array_merge(self::QUOTA, self::REFUSAL, self::IMAGE_INPUT, ['invalid_api_key', 'authentication_error', 'permission_denied', 'model_not_found',
            'model_not_available', 'rate_limit_exceeded', 'slow_down', 'context_length_exceeded', 'unsupported_parameter', 'unsupported_value', 'invalid_parameter',
            'request_timeout', 'server_overloaded', 'server_error', 'internal_error', 'invalid_request_error', 'rate_limit_error', 'not_found', 'response_not_found']);
        $param = $error['param'] ?? null;
        return Diagnostics::make($type, $context, $evidence + [
            'provider_code' => in_array($code, $known, true) ? $code : null,
            'parameter' => in_array($param, ['model', 'reasoning', 'reasoning.effort', 'background', 'store', 'tools', 'text.format', 'max_output_tokens', 'size', 'quality'], true) ? $param : null,
            'usage_status' => $chargeable && $possibly_sent ? 'unknown' : 'not_applicable', 'retry' => $retry,
        ], match ($type) {
            'authentication' => 'cort_ai_auth', 'openai_permission' => 'cort_ai_permission',
            'server', 'gateway' => 'cort_ai_unavailable', 'response_missing' => 'cort_ai_not_found',
            'refusal' => 'cort_ai_filtered', default => null,
        });
    }
}
