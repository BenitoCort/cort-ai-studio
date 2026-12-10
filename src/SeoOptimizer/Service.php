<?php
namespace CortAIStudio\SeoOptimizer;

use CortAIStudio\OpenAI;
use CortAIStudio\Settings;
use CortAIStudio\Text;
use CortAIStudio\Usage;
use WP_Error;

defined('ABSPATH') || exit;

final class Service
{
    private const CACHE_LIMIT = 850;
    private const SUBMIT_WINDOW = 50;
    private const POLL_WINDOW = 590;
    private const RETRY_WINDOW = 90;

    private Analyzer $analyzer;
    private Generator $generator;
    private RequestStore $store;

    public function __construct(private Settings $settings, private OpenAI $api)
    {
        $this->analyzer = new Analyzer();
        $this->generator = new Generator();
        $this->store = new RequestStore();
    }

    public function post(int $id): \WP_Post|WP_Error
    {
        return $this->analyzer->post($id);
    }

    public function analyze(int $id, mixed $requested_model): array|WP_Error
    {
        $analysis = $this->analyzer->read($id);
        if (is_wp_error($analysis)) return $analysis;
        $record = $this->store->read($id);
        if (is_wp_error($record)) return $record;
        $settings = $this->settings->read();
        $model = Text::choice($requested_model, Settings::models(), $settings['model']);
        return ['analysis' => $this->client_analysis($analysis), 'model' => $model,
            'suggestions' => $this->generator->suggestions($analysis, $model, $this->generator->profile($settings), $record['state']['cache']),
            'usage' => $record['state']['usage'], 'job' => $this->active($record['state']['job']) ? $this->public_job($record['state']['job']) : null];
    }

    public function save(int $id, array $input): array|WP_Error
    {
        $result = (new Changes($this->analyzer))->apply($id, $input);
        if (!is_wp_error($result)) $result['analysis'] = $this->client_analysis($result['analysis']);
        return $result;
    }

    public function start(int $id, array $input): array|WP_Error
    {
        $analysis = $this->analyzer->read($id);
        if (is_wp_error($analysis)) return $analysis;
        if (!is_string($input['revision'] ?? null) || !hash_equals($analysis['revision'], $input['revision'])) {
            return Fields::error('conflict', __('The document changed after analysis. Analyze it again before generating suggestions.', 'cort-ai-studio'), 409);
        }
        $record = $this->store->read($id);
        if (is_wp_error($record)) return $record;
        $state = $record['state'];
        $settings = $this->settings->read();
        $task = $this->generator->task($analysis, $input, $settings, $state['cache']);
        if (is_wp_error($task)) return $task;
        if (!$task['pending']) return $this->cached($analysis, $settings, $state, $task);
        $previous = $state['job'];
        if ($this->active($previous)) {
            if ($this->expired($previous)) return $this->expire($id, $record);
            if ($previous['model'] === $task['model'] && $previous['kind'] === $task['kind'] && $previous['keys'] === $task['keys']) {
                return $this->reply($id, $state, $previous);
            }
            return Fields::error('busy', __('A suggestion request is running for this document. Resume it before starting another.', 'cort-ai-studio'), 409);
        }
        if (time() < ($previous['retry_after'] ?? 0)) {
            return Fields::error('retry', __('The last submission could not be confirmed. Wait briefly before trying again to avoid duplicate requests.', 'cort-ai-studio'), 409);
        }
        if ($this->settings->api_key() === '') {
            return Fields::error('key', __('Add an OpenAI API key in Cort AI Studio Settings to generate SEO suggestions.', 'cort-ai-studio'));
        }
        $request = $this->generator->request($task, $settings);
        if (is_wp_error($request)) return $request;
        $state['job'] = [
            'id' => wp_generate_uuid4(), 'phase' => 'submitting', 'time' => time(), 'model' => $task['model'], 'kind' => $task['kind'],
            'keys' => $task['keys'], 'pending' => $task['pending'], 'evidence' => $task['evidence'], 'rates' => $settings['rates'],
            'estimate' => $request['estimate'], 'provider' => '', 'poll_after' => 0,
        ];
        // Claim the request before the first HTTP call.
        $claim = $this->store->replace($id, $record['raw'], $state);
        if ($claim === false) return Fields::error('busy', __('Another request started. Analyze the document again to resume it.', 'cort-ai-studio'), 409);
        if (is_wp_error($claim)) return $claim;
        return $this->receive($id, ['raw' => $claim, 'state' => $state], $this->api->start($request['payload']));
    }

    public function advance(int $id, mixed $job_id): array|WP_Error
    {
        $post = $this->analyzer->post($id);
        if (is_wp_error($post)) return $post;
        $record = $this->store->read($id);
        if (is_wp_error($record)) return $record;
        $state = $record['state'];
        $job = $state['job'];
        if (!is_string($job_id) || $job_id !== ($job['id'] ?? null)) return $this->missing();
        if (!$this->active($job)) return $this->reply($id, $state, $job);
        if ($this->expired($job)) return $this->expire($id, $record);
        if ($job['phase'] === 'submitting' || $job['poll_after'] > time()) return $this->reply($id, $state, $job);
        $state['job']['poll_after'] = time() + 20;
        $claim = $this->store->replace($id, $record['raw'], $state);
        if ($claim === false) return $this->latest($id, $job['id']);
        if (is_wp_error($claim)) return $claim;
        return $this->receive($id, ['raw' => $claim, 'state' => $state], $this->api->retrieve($job['provider']));
    }

    public function deleted(int $id): void
    {
        $this->store->remove($id);
    }

    private function receive(int $id, array $record, array|WP_Error $response): array|WP_Error
    {
        $state = $record['state'];
        $job = $state['job'];
        if (is_wp_error($response)) {
            $uncertain = !empty($response->get_error_data()['uncertain']);
            if ($job['phase'] === 'waiting' && $uncertain) {
                $job['poll_after'] = time() + 6;
            } else {
                $job['phase'] = 'failed';
                $job['error'] = $response->get_error_message();
                if ($uncertain || $job['provider']) {
                    $job['retry_after'] = time() + self::RETRY_WINDOW;
                    $state['usage']['usage_incomplete'] = 1;
                }
            }
        } elseif (in_array($response['status'] ?? '', ['queued', 'in_progress'], true)) {
            $provider = $response['id'] ?? '';
            if (is_string($provider) && preg_match('/^resp_[A-Za-z0-9_-]{1,150}$/D', $provider) && (!$job['provider'] || $job['provider'] === $provider)) {
                $job['phase'] = 'waiting';
                $job['provider'] = $provider;
                $job['poll_after'] = time() + 2;
            } else {
                $job['phase'] = 'failed';
                $job['error'] = __('OpenAI returned an unreadable request ID.', 'cort-ai-studio');
                $job['retry_after'] = time() + self::RETRY_WINDOW;
                $state['usage']['usage_incomplete'] = 1;
            }
        } else {
            $usage = Usage::from_response($response, $job['model'], $job['rates'], false);
            $state['usage'] = Usage::add($state['usage'], $usage);
            $result = ($response['status'] ?? '') === 'completed'
                ? $this->generator->decode($response, $job) : $this->api->response_error($response);
            if (is_wp_error($result)) {
                $job['phase'] = 'failed';
                $job['error'] = $result->get_error_message();
            } else {
                $job['phase'] = 'complete';
                $state['cache'] = array_slice(array_replace($state['cache'], $result), -self::CACHE_LIMIT, null, true);
            }
        }
        $state['job'] = $job;
        return $this->record($id, $record['raw'], $state, $job);
    }

    private function expire(int $id, array $record): array|WP_Error
    {
        $state = $record['state'];
        $job = $state['job'];
        $job['phase'] = 'failed';
        $job['error'] = __('OpenAI did not confirm the request in time. Wait briefly before generating again.', 'cort-ai-studio');
        $job['retry_after'] = time() + self::RETRY_WINDOW;
        $state['job'] = $job;
        $state['usage']['usage_incomplete'] = 1;
        return $this->record($id, $record['raw'], $state, $job);
    }

    private function record(int $id, ?string $raw, array $state, array $job): array|WP_Error
    {
        $updated = $this->store->replace($id, $raw, $state);
        if ($updated === false) return $this->latest($id, $job['id']);
        return is_wp_error($updated) ? $updated : $this->reply($id, $state, $job);
    }

    private function latest(int $id, string $job_id): array|WP_Error
    {
        $record = $this->store->read($id);
        if (is_wp_error($record)) return $record;
        $state = $record['state'];
        return $job_id === ($state['job']['id'] ?? null) ? $this->reply($id, $state, $state['job']) : $this->missing();
    }

    private function reply(int $id, array $state, array $job): array|WP_Error
    {
        $reply = ['job' => $this->public_job($job), 'usage' => $state['usage']];
        if ($job['phase'] !== 'complete') return $reply;
        $analysis = $this->analyzer->read($id);
        if (is_wp_error($analysis)) return $analysis;
        $reply['suggestions'] = $this->generator->suggestions($analysis, $job['model'], $this->generator->profile($this->settings->read()), $state['cache'], $job);
        return $reply;
    }

    private function cached(array $analysis, array $settings, array $state, array $task): array
    {
        return [
            'job' => ['id' => '', 'phase' => 'complete', 'kind' => $task['kind'], 'model' => $task['model'], 'cached' => true],
            'usage' => $state['usage'], 'suggestions' => $this->generator->suggestions($analysis, $task['model'], $this->generator->profile($settings), $state['cache'], $task),
        ];
    }

    private function active(?array $job): bool
    {
        return in_array($job['phase'] ?? '', ['submitting', 'waiting'], true);
    }

    private function expired(array $job): bool
    {
        return time() >= $job['time'] + ($job['phase'] === 'submitting' ? self::SUBMIT_WINDOW : self::POLL_WINDOW);
    }

    private function missing(): WP_Error
    {
        return Fields::error('request', __('That request is no longer available. Analyze the document again to load saved suggestions.', 'cort-ai-studio'), 409);
    }

    private function public_job(array $job): array
    {
        return array_intersect_key($job, array_flip(['id', 'kind', 'model', 'phase', 'estimate', 'error']));
    }

    private function client_analysis(array $analysis): array
    {
        unset($analysis['seo']['raw'], $analysis['seo']['keys']);
        foreach ($analysis['images'] as &$image) {
            unset($image['url'], $image['placement'], $image['attachment_title'], $image['attachment_description'], $image['caption'], $image['nearby']);
        }
        unset($image);
        return $analysis;
    }
}
