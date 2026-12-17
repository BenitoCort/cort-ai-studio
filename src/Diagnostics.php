<?php
namespace CortAIStudio;

use Throwable;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

defined('ABSPATH') || exit;

final class Diagnostics
{
    public const MODULES = ['writer' => 'AI Blog Writer', 'page_builder' => 'AI Page Builder', 'seo_optimizer' => 'AI SEO Optimizer', 'settings' => 'Settings'];
    public const CATEGORIES = ['connection' => 'Connection', 'openai' => 'OpenAI API', 'generation' => 'Generation', 'wordpress' => 'WordPress', 'hosting' => 'Hosting and environment'];

    // Diagnostic reports are constructed from fixed explanations and typed evidence. External messages
    // may echo arbitrary site content, even when credentials and apparent paths have been redacted.
    private const PROFILES = [
        'timeout' => ['connection', 'OpenAI connection timed out', 'The HTTP transport stopped waiting for OpenAI.', 'Check outbound time limits with your host and review OpenAI usage before retrying.'],
        'dns' => ['connection', 'OpenAI hostname could not be resolved', 'The HTTP transport reported a DNS resolution failure.', 'Ask your host to check DNS resolution from the WordPress server.'],
        'ssl' => ['connection', 'Secure connection verification failed', 'The HTTP transport reported a certificate verification failure.', 'Ask your host to update its trusted CA certificates and check the certificate chain.'],
        'endpoint_unreachable' => ['connection', 'The OpenAI endpoint is unreachable', 'The HTTP transport could not establish a connection to the endpoint.', 'Ask your host to check outbound HTTPS access to api.openai.com.'],
        'network' => ['connection', 'The connection to OpenAI was interrupted', 'The HTTP transport reported a network interruption.', 'Check the connection from Settings and share the diagnostic ID with your host if it recurs.'],
        'connection_unknown' => ['connection', 'WordPress could not reach OpenAI', 'The HTTP transport failed and did not identify the cause.', 'Run Test Connection and share the diagnostic ID with your host for further diagnosis.'],
        'missing_key' => ['openai', 'OpenAI API key required', 'WordPress has no saved OpenAI API key.', 'Configure the project API key in Settings and run Test Connection.'],
        'invalid_key' => ['openai', 'OpenAI API key is invalid', 'The key format was invalid or OpenAI reported an invalid API key.', 'Replace the key with an active API key from the intended OpenAI project.'],
        'authentication' => ['openai', 'OpenAI authentication failed', 'OpenAI rejected the authentication credentials.', 'Check that the API key is active and belongs to the intended project.'],
        'openai_permission' => ['openai', 'OpenAI denied access', 'OpenAI reported that the request lacks access.', 'Check project key permissions, model access, and any organization verification requirements.'],
        'quota' => ['openai', 'OpenAI quota or credits are insufficient', 'The API reported a billing, credit, or spending limit.', 'Review credits, billing, and spending limits in the OpenAI project.'],
        'rate' => ['openai', 'OpenAI rate limit reached', 'OpenAI identified a temporary rate limit.', 'Wait for the retry window and review project request and token limits if it recurs.'],
        'throttled' => ['openai', 'Request throttled', 'HTTP 429 did not identify a temporary rate limit or a quota issue.', 'Check OpenAI usage and project limits and share the request ID if the cause remains unclear.'],
        'model' => ['openai', 'OpenAI model unavailable', 'The model endpoint or API error identified a model access problem.', 'Verify access to the selected model with Test Connection or select an available model.'],
        'parameters' => ['openai', 'OpenAI rejected a model parameter', 'The API identified an invalid or unsupported parameter.', 'Check that the model supports the selected reasoning level and response features.'],
        'invalid_request' => ['openai', 'OpenAI rejected the request', 'The API returned a client error for the submitted request.', 'Review the feature settings and share the request ID if the error recurs.'],
        'context' => ['openai', 'The generation context is too large', 'The request exceeded a context limit.', 'Use a shorter brief or select a smaller portion of the document.'],
        'server' => ['openai', 'OpenAI returned a server error', 'The HTTP status or provider code indicates a server error.', 'Check OpenAI service status and review usage before sending another generation request.'],
        'unavailable' => ['openai', 'The service is temporarily unavailable', 'The request received a service-unavailable response.', 'Check service status and respect any displayed retry time.'],
        'openai_unknown' => ['openai', 'The OpenAI request failed', 'The available API evidence does not identify the cause.', 'Share the request ID and HTTP status with support for further diagnosis.'],
        'response_missing' => ['generation', 'The saved OpenAI response is unavailable', 'OpenAI could not retrieve the stored response ID.', 'Check the OpenAI project, response age, and usage before authorizing another generation.'],
        'response_window' => ['generation', 'The response exceeded its waiting window', 'The local polling window ended before the result could be recovered.', 'Check the OpenAI usage dashboard. Continue from saved work when available.'],
        'response_id' => ['generation', 'OpenAI did not return a recoverable response ID', 'WordPress could not associate the reply with a valid background response.', 'Check OpenAI usage and share the request ID with support.'],
        'incomplete' => ['generation', 'OpenAI returned an incomplete response', 'The response finished with an incomplete status.', 'Review the output limit, brief length, and reasoning setting before trying again.'],
        'json' => ['generation', 'The response contained invalid JSON', 'The expected JSON could not be decoded.', 'Share the response ID and affected stage for investigation.'],
        'structured' => ['generation', 'The generated result failed validation', 'The generated JSON did not meet the expected schema or content constraints.', 'Review the generation settings or share the response ID for investigation.'],
        'content' => ['generation', 'Content generation did not complete', 'The response did not contain usable content or a confirmed result.', 'Check OpenAI usage and review the affected step.'],
        'image' => ['generation', 'Image generation did not produce a usable image', 'The image response was missing a supported JPEG within the size limits.', 'Review image settings and continue with the saved draft or proposal.'],
        'image_input' => ['generation', 'OpenAI could not read the source image', 'The provider reported an unsupported or invalid image input.', 'Check the image format and dimensions, or enter the alternative text manually.'],
        'research' => ['generation', 'Web research did not produce usable sources', 'The result contained no verified search citations.', 'Review the topic or proceed without external sources when appropriate.'],
        'format' => ['generation', 'OpenAI returned an unsupported response format', 'The response lacked the expected output items or declared an unexpected status.', 'Check model and tool compatibility and share the response ID if available.'],
        'refusal' => ['generation', 'OpenAI declined the requested content', 'The response or API reported a refusal or content restriction.', 'Review the topic and instructions before starting a new generation.'],
        'cancelled' => ['generation', 'The OpenAI response was cancelled', 'The provider returned a cancelled status.', 'Review saved progress and check reported usage before starting additional work.'],
        'budget' => ['generation', 'The spending limit prevents this step', 'The planned cost plus recorded and reserved usage reaches the configured limit.', 'Review the spending limit in Settings or reduce the amount of requested work.'],
        'permission' => ['wordpress', 'WordPress permission required', 'The WordPress capability check rejected this action.', 'Ask a site administrator to review the account permissions.'],
        'nonce' => ['wordpress', 'Your WordPress session expired', 'WordPress rejected the REST session nonce.', 'Reload the admin page and resume the saved operation.'],
        'rest' => ['wordpress', 'WordPress could not complete this request', 'The plugin or WordPress REST API rejected or interrupted the action.', 'Reload the screen to recover saved progress. Share the diagnostic ID if the issue persists.'],
        'database' => ['wordpress', 'WordPress could not persist this step', 'A database read, write, or operation checkpoint failed.', 'Check database health and permissions, then resume the saved step.'],
        'post' => ['wordpress', 'WordPress could not save the draft', 'WordPress failed to create or recover the expected post.', 'Check post permissions and database health, then retry saving the existing result.'],
        'metadata' => ['wordpress', 'WordPress could not verify the saved metadata', 'The saved metadata differs from the expected values or the write failed.', 'Review the stored fields in the editor and check database or plugin restrictions.'],
        'media' => ['wordpress', 'WordPress could not save the image', 'A temporary file or Media Library save or verification failed.', 'Check the uploads directory, available space, permissions, and PHP image support.'],
        'media_source' => ['wordpress', 'WordPress could not read the attachment', 'The Media Library attachment could not be loaded locally or through its allowed media URL.', 'Check the attachment file, server access, and Media Library settings.'],
        'elementor' => ['wordpress', 'Elementor validation failed', 'The proposed or saved Elementor document could not be validated.', 'Review Elementor compatibility and the affected document before applying changes.'],
        'preview' => ['wordpress', 'WordPress could not prepare the preview', 'The draft preview could not be created, saved, or rendered.', 'Check Elementor and draft permissions, then resume the saved proposal.'],
        'php_timeout' => ['hosting', 'PHP reached its execution time limit', 'PHP reported a maximum execution time fatal error.', 'Ask your host to review the PHP limit for the affected operation.'],
        'php_memory' => ['hosting', 'PHP reached its memory limit', 'PHP reported an allowed memory size fatal error.', 'Ask your host to review the memory limit and image processing settings.'],
        'request_size' => ['hosting', 'The request exceeds a size limit', 'The plugin or HTTP server rejected the request size.', 'Reduce request size and check any PHP, server, or proxy request limits.'],
        'host_policy' => ['hosting', 'Hosting policy blocked the request', 'WordPress or the transport explicitly reported an outbound request restriction.', 'Ask your host to allow outbound HTTPS to the OpenAI API.'],
        'gateway' => ['hosting', 'An upstream gateway timed out', 'The HTTP response reported a gateway timeout.', 'Ask your host to check proxy and gateway limits and review OpenAI usage.'],
        'firewall' => ['hosting', 'A firewall blocked the request', 'The response identified a web application firewall block.', 'Ask your host to inspect the firewall logs at the diagnostic timestamp.'],
    ];

    public static function make(string $code, array $context = [], array $evidence = [], ?string $wp_code = null): WP_Error
    {
        [$category, $title, $technical, $resolution] = self::PROFILES[$code];
        $diagnostic = [
            'id' => wp_generate_uuid4(), 'category' => $category, 'code' => $code, 'title' => $title,
            'description' => $technical, 'message' => $technical, 'resolution' => $resolution, 'timestamp' => gmdate('c'),
            'severity' => in_array($code, ['database', 'php_memory', 'php_timeout'], true) ? 'critical' : 'error',
            'retry' => 'intervention', 'usage_status' => null, 'recovery' => 'failed',
        ];
        $diagnostic = array_replace($diagnostic, $evidence, self::context($context));
        return new WP_Error($wp_code ?? 'cort_ai_' . $code, $title . '. ' . $resolution, [
            'diagnostic' => $diagnostic,
            'uncertain' => $diagnostic['usage_status'] === 'unknown',
        ]);
    }

    public static function operation(array $row, string $module, ?string $stage = null): array
    {
        $state = $row['state'] ?? [];
        $stage ??= $state['phase'] ?? $state['stage'] ?? null;
        $image = in_array($stage, ['image', 'images'], true);
        return [
            'module' => $module, 'operation_id' => $row['request_id'] ?? $row['id'] ?? null,
            'stage' => $stage, 'model' => $image ? Settings::IMAGE_MODEL : ($row['model'] ?? null),
            'reasoning' => $image ? null : (in_array($stage, ['research_start', 'research_wait'], true) ? 'medium' : ($state['options']['effort'] ?? null)),
        ];
    }

    public static function capture(WP_Error $error, array $context, ?string $code = null, array $evidence = []): array
    {
        $data = $error->get_error_data();
        $existing = $data['diagnostic'] ?? null;
        if (!is_array($existing)) {
            $wp_code = $error->get_error_code();
            $code ??= self::wordpress_code((string) $wp_code);
            $existing = self::make($code, $context, ['wordpress_code' => self::wordpress_identifier($wp_code)])->get_error_data()['diagnostic'];
        }
        $report = array_replace(self::context($context), $existing, $evidence);
        ErrorHistory::record($report);
        return $report;
    }

    public static function transport(WP_Error $error, array $context, array $evidence, bool $chargeable): WP_Error
    {
        $wp_code = $error->get_error_code();
        $message = substr($error->get_error_message(), 0, 4096);
        $curl = preg_match('/\bcURL error (\d{1,3})\b/i', $message, $matches) ? (int) $matches[1] : null;
        $code = match (true) {
            $wp_code === 'http_request_not_executed', $wp_code === 'http_request_rejected', (bool) preg_match('/request blocked by (?:wordpress|host(?:ing)? policy)/i', $message) => 'host_policy',
            in_array($curl, [5, 6], true), (bool) preg_match('/could not resolve (?:host|proxy)|getaddrinfo failed|name resolution failed/i', $message) => 'dns',
            in_array($curl, [51, 60, 77], true), (bool) preg_match('/certificate (?:verification|verify) failed|unable to get local issuer certificate|self.signed certificate/i', $message) => 'ssl',
            $curl === 28, (bool) preg_match('/\btimed out\b|\bconnection timeout\b/i', $message) => 'timeout',
            $curl === 7, (bool) preg_match('/network is unreachable|connection refused/i', $message) => 'endpoint_unreachable',
            in_array($curl, [52, 55, 56], true), (bool) preg_match('/connection reset|broken pipe/i', $message) => 'network',
            default => 'connection_unknown',
        };
        $before_send = in_array($code, ['dns', 'ssl', 'host_policy', 'endpoint_unreachable'], true);
        $retry = match ($code) {
            'ssl', 'host_policy' => 'intervention',
            'dns', 'endpoint_unreachable' => 'safe',
            default => $chargeable ? 'confirm' : 'safe',
        };
        return self::make($code, $context, $evidence + [
            'wordpress_code' => self::wordpress_identifier($wp_code), 'curl_error' => $curl,
            'retry' => $retry, 'usage_status' => $chargeable && !$before_send ? 'unknown' : 'not_applicable',
        ], 'cort_ai_network');
    }

    public static function throwable(Throwable $error, array $context): WP_Error
    {
        return self::make('rest', $context, ['exception' => self::wordpress_identifier(get_class($error))], 'cort_ai_server');
    }

    public static function run(callable $callback, WP_REST_Request $request): mixed
    {
        try {
            return $callback($request);
        } catch (Throwable $error) {
            $result = self::throwable($error, self::route($request));
            $result->add_data($result->get_error_data() + ['status' => 500]);
            return $result;
        }
    }

    public static function rest(WP_REST_Response $response, mixed $server, WP_REST_Request $request): WP_REST_Response
    {
        if ($response->get_status() < 400 || !str_starts_with($request->get_route(), '/' . Rest::ROUTE . '/')) {
            return $response;
        }
        $data = $response->get_data();
        $code = $data['code'] ?? 'rest_error';
        $context = self::route($request);
        $details = $data['data']['diagnostic'] ?? null;
        $status = $response->get_status();
        $type = self::wordpress_code($code);
        // Authentication, authorization and normal form conflicts can be displayed without filling history.
        if (!is_array($details)) {
            $details = self::make($type, $context, ['wordpress_code' => self::wordpress_identifier($code)])->get_error_data()['diagnostic'];
            if (!str_starts_with($code, 'cort_ai_') && $type !== 'nonce' && $type !== 'permission') {
                $data['message'] = $details['title'] . '. ' . $details['resolution'];
            }
        }
        if (is_user_logged_in() && $status !== 401 && $status !== 403 && ($status >= 500 || !in_array($type, ['rest', 'nonce', 'permission'], true))) {
            ErrorHistory::record($details);
        }
        $data['data'] = array_replace((array) ($data['data'] ?? []), ['diagnostic' => $details]);
        $response->set_data($data);
        return $response;
    }

    public static function watch(array $context): void
    {
        $reserve = str_repeat(' ', 256 * 1024);
        register_shutdown_function(static function () use ($context, &$reserve): void {
            $reserve = '';
            $last = error_get_last();
            if (($last['type'] ?? 0) !== E_ERROR) return;
            $message = $last['message'] ?? '';
            $code = str_starts_with($message, 'Allowed memory size of ') ? 'php_memory' : (str_starts_with($message, 'Maximum execution time of ') ? 'php_timeout' : null);
            if ($code) {
                $error = self::make($code, $context);
                ErrorHistory::record($error->get_error_data()['diagnostic']);
            }
        });
    }

    public static function wordpress_code(string $code): string
    {
        return match (true) {
            in_array($code, ['rest_cookie_invalid_nonce', 'cort_ai_nonce', 'cort_ai_pb_nonce', 'cort_ai_seo_nonce'], true) => 'nonce',
            in_array($code, ['cort_ai_forbidden', 'cort_ai_pb_permission', 'cort_ai_pb_create_permission', 'cort_ai_upload_permission', 'cort_ai_seo_permission', 'rest_forbidden', 'rest_not_logged_in'], true) => 'permission',
            str_ends_with($code, '_storage'), str_ends_with($code, '_schema'), in_array($code, ['db_insert_error', 'db_update_error', 'cort_ai_seo_database', 'cort_ai_pb_transaction', 'cort_ai_seo_transaction'], true) => 'database',
            in_array($code, ['cort_ai_save', 'cort_ai_pb_draft'], true) => 'post',
            in_array($code, ['cort_ai_pb_metadata', 'cort_ai_seo_metadata', 'cort_ai_metadata', 'cort_ai_seo_verify', 'cort_ai_seo_backup'], true) => 'metadata',
            in_array($code, ['cort_ai_image_media', 'upload_error'], true) => 'media',
            in_array($code, ['cort_ai_seo_vision_file', 'cort_ai_seo_vision_format', 'cort_ai_seo_vision_dimensions'], true) => 'media_source',
            in_array($code, ['cort_ai_pb_validation', 'cort_ai_pb_unsupported', 'cort_ai_pb_save', 'cort_ai_pb_roundtrip', 'cort_ai_pb_template', 'cort_ai_pb_widget_content', 'cort_ai_pb_structure'], true) => 'elementor',
            str_starts_with($code, 'cort_ai_pb_preview'), $code === 'cort_ai_pb_render' => 'preview',
            in_array($code, ['cort_ai_image_invalid'], true) => 'image',
            str_ends_with($code, '_refusal') => 'refusal',
            in_array($code, ['cort_ai_decode', 'cort_ai_pb_json', 'cort_ai_seo_json'], true) => 'json',
            in_array($code, ['cort_ai_output', 'cort_ai_response', 'cort_ai_pb_plan', 'cort_ai_seo_response'], true) => 'structured',
            str_ends_with($code, '_format') => 'format',
            in_array($code, ['cort_ai_missing_key', 'cort_ai_seo_key', 'cort_ai_pb_key'], true) => 'missing_key',
            str_ends_with($code, '_budget') => 'budget',
            $code === 'cort_ai_request_size' => 'request_size',
            default => 'rest',
        };
    }

    public static function wordpress_identifier(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^(?:cort_ai_[a-z_]+|rest_[a-z_]+|http_request_[a-z_]+|db_(?:insert|update)_error|upload_error|(?:Type|Value|Runtime|Logic|ArgumentCount|UnexpectedValue)Error|RuntimeException|Error)$/D', $value) ? $value : null;
    }

    private static function route(WP_REST_Request $request): array
    {
        $path = substr($request->get_route(), strlen('/' . Rest::ROUTE . '/'));
        $module = match (true) {
            str_starts_with($path, 'page-builder/') => 'page_builder',
            str_starts_with($path, 'seo-optimizer/') => 'seo_optimizer',
            str_starts_with($path, 'jobs') => 'writer',
            default => 'settings',
        };
        $stage = match (true) {
            $path === 'connection' => 'test_connection', str_ends_with($path, '/approve') => 'apply',
            str_ends_with($path, '/restore') => 'restore', str_ends_with($path, '/save') => 'metadata',
            str_ends_with($path, '/stop'), str_ends_with($path, '/discard') => 'cancel', default => 'rest_request',
        };
        return ['module' => $module, 'stage' => $stage,
            'operation_id' => in_array($module, ['writer', 'page_builder'], true) ? ($request->get_url_params()['id'] ?? null) : null];
    }

    private static function context(array $context): array
    {
        $safe = [];
        foreach (['module', 'operation_id', 'stage', 'model', 'reasoning'] as $key) {
            $value = $context[$key] ?? null;
            $pattern = $key === 'model' ? '/^[a-zA-Z0-9_.-]{1,64}$/D' : '/^[a-zA-Z0-9_-]{1,64}$/D';
            if ((is_string($value) || is_int($value)) && preg_match($pattern, (string) $value)) {
                $safe[$key] = $value;
            }
        }
        return $safe;
    }
}
