<?php
namespace CortAIStudio;

use WP_Error;
use WP_REST_Request;

defined('ABSPATH') || exit;

final class Rest
{
    public const ROUTE = 'cort-ai-studio/v1';

    public function __construct(
        private Writer $writer,
        private Settings $settings,
        private OpenAI $api,
        private Jobs $jobs
    ) {
    }

    public function register(): void
    {
        foreach ([
            ['/jobs', 'POST', 'start', 'writer_access'], ['/jobs/current', 'GET', 'current', 'writer_access'],
            ['/jobs/(?P<id>\d+)/advance', 'POST', 'advance', 'writer_access'], ['/jobs/(?P<id>\d+)/stop', 'POST', 'stop', 'writer_access'],
            ['/connection', 'POST', 'test', 'settings_access'], ['/diagnostics', 'GET', 'history', 'settings_access'],
            ['/diagnostics/clear', 'POST', 'clear_history', 'settings_access'],
        ] as [$path, $method, $callback, $access]) {
            register_rest_route(self::ROUTE, $path, [
                'methods' => $method, 'callback' => fn(WP_REST_Request $request) => Diagnostics::run([$this, $callback], $request),
                'permission_callback' => [$this, $access],
            ]);
        }
    }

    public function writer_access(WP_REST_Request $request): bool|WP_Error
    {
        $allowed = $this->permission($request, Plugin::can_write());
        if (is_wp_error($allowed)) {
            return $allowed;
        }
        return $this->jobs->ready() ? true : new WP_Error(
            'cort_ai_schema', __('The generation table is unavailable. Check the site database permissions.', 'cort-ai-studio'),
            ['status' => 503]
        );
    }

    public function settings_access(WP_REST_Request $request): bool|WP_Error
    {
        return $this->permission($request, current_user_can('manage_options'));
    }

    public function start(WP_REST_Request $request): array|WP_Error
    {
        $input = $request->get_json_params();
        if (strlen($request->get_body()) > 44000) {
            return new WP_Error('cort_ai_request_size', __('Reduce the article form size and try again.', 'cort-ai-studio'), ['status' => 413]);
        }
        if (!is_array($input)) {
            return new WP_Error('cort_ai_input', __('Send a valid article form within the allowed size.', 'cort-ai-studio'), ['status' => 400]);
        }
        return $this->writer->start($input);
    }

    public function current(): array|WP_Error
    {
        return $this->writer->current();
    }

    public function advance(WP_REST_Request $request): array|WP_Error
    {
        $input = self::recovery($request);
        return $this->writer->advance((int) $request['id'], ...$input);
    }

    public static function recovery(WP_REST_Request $request): array
    {
        $input = $request->get_json_params() ?: [];
        return [is_string($input['action'] ?? null) ? $input['action'] : '', ($input['confirmed'] ?? false) === true,
            is_string($input['diagnostic_id'] ?? null) ? $input['diagnostic_id'] : ''];
    }

    public function stop(WP_REST_Request $request): array|WP_Error
    {
        return $this->writer->stop((int) $request['id']);
    }

    public function test(): array|WP_Error
    {
        $limit = 'cort_ai_studio_test_' . get_current_user_id();
        if (get_transient($limit)) {
            return new WP_Error('cort_ai_test_limit', __('Wait a few seconds before testing again.', 'cort-ai-studio'), ['status' => 429]);
        }
        set_transient($limit, 1, 4);
        $model = $this->settings->read()['model'];
        $fingerprint = $this->settings->key_fingerprint();
        $result = $this->api->test($model);
        $this->settings->record_connection($model, !is_wp_error($result), $fingerprint);

        $limit = ini_get('max_execution_time');
        $memory = ini_get('memory_limit');
        $checks = [
            'key_configured' => $this->settings->api_key() !== '', 'wordpress_rest' => true,
            'php_version' => PHP_VERSION, 'php_execution_seconds' => is_numeric($limit) ? (int) $limit : null,
            'php_memory_limit' => $memory !== false ? $memory : null, 'curl_available' => extension_loaded('curl'),
            'wordpress_outbound_restricted' => defined('WP_HTTP_BLOCK_EXTERNAL') && WP_HTTP_BLOCK_EXTERNAL,
            'tested_model' => $model, 'ssl_error' => null, 'model_catalog' => [],
        ];
        $labels = PageBuilder\Models::for_operation('create') + [Settings::IMAGE_MODEL => 'GPT Image 2.6 Flare'];
        $warnings = [];
        if (is_wp_error($result)) {
            $diagnostic = $result->get_error_data()['diagnostic'];
            $checks['openai_elapsed_ms'] = $diagnostic['elapsed_ms'] ?? null;
            $checks['endpoint_reached'] = !empty($diagnostic['request_id']) ? true : null;
            $checks['authenticated'] = in_array($diagnostic['code'], ['authentication', 'invalid_key'], true) ? false : null;
            $checks['ssl_error'] = $diagnostic['code'] === 'ssl' ? true : null;
            if ($diagnostic['code'] !== 'model') {
                $result->add_data($result->get_error_data() + ['status' => 400, 'checks' => $checks]);
                return $result;
            }
            $warnings[] = Diagnostics::capture($result, [], evidence: ['severity' => 'warning']);
        } else {
            $checks['openai_elapsed_ms'] = $result['_cort_http']['elapsed_ms'];
            $checks['endpoint_reached'] = $checks['authenticated'] = true;
            $checks['ssl_error'] = false;
        }
        $catalog = $this->api->models();
        $listed = null;
        if (is_wp_error($catalog)) {
            $warnings[] = Diagnostics::capture($catalog, [], evidence: ['severity' => 'warning']);
        } elseif (is_array($catalog['data'] ?? null)) {
            $listed = array_column(array_filter($catalog['data'], 'is_array'), 'id');
            $checks['endpoint_reached'] = $checks['authenticated'] = true;
        }
        foreach ($labels as $id => $label) {
            $checks['model_catalog'][$id] = ['label' => $label, 'status' => $id === $model && !is_wp_error($result) ? 'verified' :
                ($listed === null ? 'unverified' : (in_array($id, $listed, true) ? 'listed' : 'not_listed'))];
        }
        return ['message' => is_wp_error($result) ? __('The saved model did not pass its access check.', 'cort-ai-studio') : __('Connection verified for the saved text model.', 'cort-ai-studio'),
            'ok' => !is_wp_error($result), 'checks' => $checks, 'diagnostics' => $warnings];
    }

    public function history(): array
    {
        return ['entries' => ErrorHistory::recent(), 'modules' => Diagnostics::MODULES, 'categories' => Diagnostics::CATEGORIES];
    }

    public function clear_history(WP_REST_Request $request): array|WP_Error
    {
        if (($request->get_json_params()['approved'] ?? null) !== true) {
            return new WP_Error('cort_ai_confirm', __('Confirm that you want to clear Error History.', 'cort-ai-studio'), ['status' => 400]);
        }
        return ErrorHistory::clear() ? ['cleared' => true] : new WP_Error('cort_ai_storage', __('Could not clear Error History.', 'cort-ai-studio'), ['status' => 503]);
    }

    private function permission(WP_REST_Request $request, bool $capable): bool|WP_Error
    {
        if (!$capable) {
            return new WP_Error('cort_ai_forbidden', __('You do not have permission to access Cort AI Studio.', 'cort-ai-studio'), ['status' => rest_authorization_required_code()]);
        }
        if (!wp_verify_nonce($request->get_header('X-WP-Nonce'), 'wp_rest')) {
            return new WP_Error('cort_ai_nonce', __('Your admin session expired. Reload this page and try again.', 'cort-ai-studio'), ['status' => 403]);
        }
        return true;
    }
}
