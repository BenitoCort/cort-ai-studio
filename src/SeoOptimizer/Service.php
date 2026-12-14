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
    private const CACHE_LIMIT = 1300;
    private const SUBMIT_WINDOW = 50;
    private const POLL_WINDOW = 590;
    private const RETRY_WINDOW = 90;

    private Analyzer $analyzer;
    private Generator $generator;
    private ImageVision $vision;
    private RequestStore $store;

    public function __construct(private Settings $settings, private OpenAI $api)
    {
        $this->analyzer = new Analyzer();
        $this->generator = new Generator();
        $this->vision = new ImageVision();
        $this->store = new RequestStore();
    }

    public function post(int $id): \WP_Post|WP_Error
    {
        return $this->analyzer->post($id);
    }

    public function analyze(int $id, mixed $requested_model, mixed $requested_image_model = null): array|WP_Error
    {
        $analysis = $this->analyzer->read($id);
        if (is_wp_error($analysis)) return $analysis;
        $record = $this->store->read($id);
        if (is_wp_error($record)) return $record;
        $state = $record['state'];
        $settings = $this->settings->read();
        $model = Text::choice($requested_model, Settings::models(), $settings['model']);
        $image_model = Text::choice($requested_image_model, ImageVision::models(), ImageVision::DEFAULT_MODEL);
        $review = $state['reviews'][$image_model] ?? [];
        $images = [];
        if (($review['revision'] ?? '') === $analysis['revision']) {
            foreach ($analysis['images'] as $image) {
                $key = $image['id'];
                if ($image['version'] === ($review['versions'][$key] ?? '')) $images[$key] = $review['results'][$key];
            }
        }
        return ['analysis' => $this->client_analysis($analysis), 'model' => $model, 'image_model' => $image_model,
            'suggestions' => [
                'seo' => $this->generator->suggestion($analysis, $model, $settings, $state['cache']),
                'images' => (object) $images,
            ],
            'usage' => $state['usage'], 'job' => $this->active($state['job']) ? $this->public_job($state['job']) : null];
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
        $kind = $input['kind'] ?? '';
        if ($kind === 'vision' && ($input['allow_vision'] ?? false) !== true) {
            return Fields::error('consent', __('Authorize sending the selected files to OpenAI.', 'cort-ai-studio'));
        }
        $images = in_array($kind, ['alt', 'vision'], true);
        $model = $images ? Text::choice($input['model'] ?? ImageVision::DEFAULT_MODEL, ImageVision::models(), '')
            : Text::choice($input['model'] ?? null, Settings::models(), '');
        if ((!$images && $kind !== 'seo') || $model === '') {
            return Fields::error('generation', __('Choose an available model and suggestion type.', 'cort-ai-studio'));
        }

        $job = ['id' => wp_generate_uuid4(), 'phase' => 'pending', 'kind' => $images ? 'alt' : 'seo', 'model' => $model,
            'time' => time(), 'rates' => $settings['rates'], 'provider' => '', 'poll_after' => 0];
        if ($images) {
            $selection = $this->vision->selection($analysis, $input['images'] ?? null);
            if (is_wp_error($selection)) return $selection;
            $job += $selection + ['revision' => $analysis['revision'], 'detail' => 'low', 'results' => [],
                'budget' => $settings['budget'], 'spent' => 0.0];
        } else {
            $task = $this->generator->task($analysis, $model, $settings);
            $job['pending'] = $job['keys'] = ['seo' => $task['key']];
            if (isset($state['cache'][$task['key']])) {
                $job['id'] = '';
                $job['cached'] = true;
                $job['phase'] = 'complete';
                return $this->reply($id, $state, $job);
            }
        }

        $previous = $state['job'];
        if ($this->active($previous)) {
            if ($this->expired($previous)) return $this->expire($id, $record);
            if ($previous['model'] === $model && $previous['kind'] === $job['kind'] && ($images
                ? (($previous['revision'] ?? '') === $job['revision'] && $previous['versions'] == $job['versions'])
                : $previous['keys'] === $job['keys'])) {
                return $this->reply($id, $state, $previous);
            }
            return Fields::error('busy', __('A suggestion request is running for this document. Resume it before starting another.', 'cort-ai-studio'), 409);
        }
        if (time() < ($previous['retry_after'] ?? 0)) {
            return Fields::error('retry', __('The last submission could not be confirmed. Wait briefly before trying again to avoid duplicate requests.', 'cort-ai-studio'), 409);
        }
        if ($images) return $this->record($id, $record['raw'], $state, $job);
        if ($this->settings->api_key() === '') return $this->missing_key();
        $request = $this->generator->request($task, $settings);
        return is_wp_error($request) ? $request : $this->submit($id, $record, $job, $request);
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
        if ($job['phase'] === 'pending') return $this->next_image($id, $record);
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

    private function next_image(int $id, array $record): array|WP_Error
    {
        $state = $record['state'];
        $job = $state['job'];
        $targets = $job['queue'][0];
        $analysis = $this->analyzer->read($id);
        if (is_wp_error($analysis)) return $analysis;
        if ($analysis['revision'] !== $job['revision']) {
            return $this->finish_images($id, $record, $job, $this->outcomes(array_merge(...$job['queue']), 'failed',
                __('The document changed during generation. Analyze it again before retrying.', 'cort-ai-studio')), [], true);
        }

        $task = $this->vision->prepare($analysis, $job, $this->settings->read(), $state['cache']);
        if (is_wp_error($task)) {
            $status = $job['detail'] === 'high' ? 'needs_review' : 'failed';
            return $this->finish_images($id, $record, $job, $this->outcomes($targets, $status, $task->get_error_message()));
        }
        $job['results'] = array_replace($job['results'], $task['results']);
        $job['pending'] = $task['pending'];
        if (!$task['pending']) return $this->finish_images($id, $record, $job, $task['results']);
        $error = $task['error'] ?? null;
        if (!$error && $this->settings->api_key() === '') $error = $this->missing_key();
        foreach (array_keys($task['pending']) as $target) {
            if (time() < ($state['uncertain_images'][$target] ?? 0)) {
                $error = Fields::error('retry', __('The previous image request could still have completed. Wait briefly before retrying.', 'cort-ai-studio'), 409);
                break;
            }
        }
        if ($error) {
            $status = $job['detail'] === 'high' ? 'needs_review' : 'failed';
            $results = $task['results'] + $this->outcomes(array_keys($task['pending']), $status, $error->get_error_message());
            return $this->finish_images($id, $record, $job, $results);
        }
        return $this->submit($id, $record, array_replace($job, array_intersect_key($task, array_flip(['fingerprint', 'visual_key', 'has_pixels']))), $task);
    }

    private function submit(int $id, array $record, array $job, array $request): array|WP_Error
    {
        $state = $record['state'];
        $job['phase'] = 'submitting';
        $job['time'] = time();
        $job['estimate'] = $request['estimate'];
        $state['job'] = $job;
        // Claim the step before dispatch. Concurrent requests can only observe or resume this submission.
        $claim = $this->store->replace($id, $record['raw'], $state);
        if ($claim === false) return $this->latest($id, $job['id']);
        if (is_wp_error($claim)) return $claim;
        return $this->receive($id, ['raw' => $claim, 'state' => $state], $this->api->start($request['payload']));
    }

    private function receive(int $id, array $record, array|WP_Error $response): array|WP_Error
    {
        $job = $record['state']['job'];
        if (is_wp_error($response)) {
            $uncertain = !empty($response->get_error_data()['uncertain']);
            if ($job['phase'] === 'waiting' && $uncertain) {
                $job['poll_after'] = time() + 6;
                return $this->record($id, $record['raw'], $record['state'], $job);
            }
            return $this->failure($id, $record, $job, $response->get_error_message(), $uncertain || $job['provider'] !== '');
        }
        if (in_array($response['status'] ?? '', ['queued', 'in_progress'], true)) {
            $provider = $response['id'] ?? '';
            if (!is_string($provider) || !preg_match('/^resp_[A-Za-z0-9_-]{1,150}$/D', $provider) || ($job['provider'] && $job['provider'] !== $provider)) {
                return $this->failure($id, $record, $job, __('OpenAI returned an unreadable request ID.', 'cort-ai-studio'), true);
            }
            $job['phase'] = 'waiting';
            $job['provider'] = $provider;
            $job['poll_after'] = time() + 2;
            return $this->record($id, $record['raw'], $record['state'], $job);
        }

        $usage = Usage::from_response($response, $job['model'], $job['rates'], false);
        $state = &$record['state'];
        $state['usage'] = Usage::add($state['usage'], $usage);
        if (isset($job['queue'])) {
            $job['spent'] += $usage['usage_incomplete'] ? max($job['estimate'], $usage['estimated_usd']) : $usage['estimated_usd'];
            if (($response['status'] ?? '') !== 'completed') {
                return $this->failure($id, $record, $job, $this->image_response_error($response));
            }
            $result = $this->vision->decode($response, $job['pending'], $job['detail']);
            if ($job['has_pixels'] && $result['visual'] !== '') $state['cache'][$job['visual_key']] = ['visual' => $result['visual']];
            foreach ($result['results'] as $target => $outcome) {
                if ($outcome['status'] !== 'failed') $state['cache'][$job['pending'][$target]] = $outcome;
            }
            return $this->finish_images($id, $record, $job, $result['results'], $result['retry']);
        }
        if (($response['status'] ?? '') !== 'completed') return $this->failure($id, $record, $job, $this->api->response_error($response)->get_error_message());
        if ($job['kind'] === 'seo') {
            $result = $this->generator->decode($response);
            if (is_wp_error($result)) return $this->failure($id, $record, $job, $result->get_error_message());
            $state['cache'][$job['pending']['seo']] = $result;
        }
        // A pre-upgrade image request can still be polled for usage. Its metadata-only suggestions are superseded by vision.
        $job['phase'] = 'complete';
        return $this->record($id, $record['raw'], $state, $job);
    }

    private function finish_images(int $id, array $record, array $job, array $results, array $retry = [], bool $stop = false): array|WP_Error
    {
        $state = $record['state'];
        $job['results'] = array_replace($job['results'], $results);
        array_shift($job['queue']);
        if ($stop) $job['queue'] = [];
        if ($retry) array_unshift($job['queue'], $retry);
        $job['detail'] = $retry ? 'high' : 'low';
        $job['phase'] = $job['queue'] ? 'pending' : 'complete';
        $job['provider'] = '';
        unset($job['pending'], $job['visual_key'], $job['has_pixels']);
        $review = $state['reviews'][$job['model']] ?? [];
        if (($review['revision'] ?? '') !== $job['revision']) $review = ['revision' => $job['revision'], 'versions' => [], 'results' => []];
        $review['results'] = array_replace($review['results'], $job['results']);
        $review['versions'] = array_replace($review['versions'], array_intersect_key($job['versions'], $job['results']));
        $state['reviews'][$job['model']] = $review;
        return $this->record($id, $record['raw'], $state, $job);
    }

    private function outcomes(array $ids, string $status, string $message): array
    {
        return array_fill_keys($ids, $this->vision->result($status, $message));
    }

    private function failure(int $id, array $record, array $job, string $message, bool $uncertain = false): array|WP_Error
    {
        $state = &$record['state'];
        if ($uncertain) $state['usage']['usage_incomplete'] = 1;
        if (isset($job['queue'])) {
            if ($uncertain) {
                $job['spent'] += $job['estimate'];
                $state['uncertain_images'] = array_filter($state['uncertain_images'] ?? [], static fn(int $expires): bool => $expires > time());
                foreach (array_keys($job['pending']) as $target) $state['uncertain_images'][$target] = time() + self::RETRY_WINDOW;
            }
            $results = $this->outcomes(array_keys($job['pending']), 'failed', $message);
            return $this->finish_images($id, $record, $job, $results);
        }
        $job['phase'] = 'failed';
        $job['error'] = $message;
        if ($uncertain) $job['retry_after'] = time() + self::RETRY_WINDOW;
        return $this->record($id, $record['raw'], $state, $job);
    }

    private function expire(int $id, array $record): array|WP_Error
    {
        return $this->failure($id, $record, $record['state']['job'],
            __('OpenAI did not confirm the request in time. Wait briefly before retrying.', 'cort-ai-studio'), true);
    }

    private function image_response_error(array $response): string
    {
        return match ($response['incomplete_details']['reason'] ?? '') {
            'max_output_tokens' => __('OpenAI reached the alt text response limit. Retry this image.', 'cort-ai-studio'),
            'content_filter' => __('OpenAI filtered this image response. Enter the alt text manually.', 'cort-ai-studio'),
            default => $this->api->response_error($response)->get_error_message(),
        };
    }

    private function record(int $id, ?string $raw, array $state, array $job): array|WP_Error
    {
        $state['job'] = $job;
        $state['cache'] = array_slice($state['cache'], -self::CACHE_LIMIT, null, true);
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
        if ($job['phase'] !== 'complete' || $job['kind'] !== 'seo') return $reply;
        $analysis = $this->analyzer->read($id);
        if (is_wp_error($analysis)) return $analysis;
        $reply['suggestions'] = ['seo' => $this->generator->suggestion($analysis, $job['model'], $this->settings->read(), $state['cache']), 'images' => (object) []];
        return $reply;
    }

    private function active(?array $job): bool
    {
        return in_array($job['phase'] ?? '', ['pending', 'submitting', 'waiting'], true);
    }

    private function expired(array $job): bool
    {
        return $job['phase'] !== 'pending' && time() >= $job['time'] + ($job['phase'] === 'submitting' ? self::SUBMIT_WINDOW : self::POLL_WINDOW);
    }

    private function missing(): WP_Error
    {
        return Fields::error('request', __('That request is no longer available. Analyze the document again to load saved suggestions.', 'cort-ai-studio'), 409);
    }

    private function missing_key(): WP_Error
    {
        return Fields::error('key', __('Add an OpenAI API key in Cort AI Studio Settings to generate SEO suggestions.', 'cort-ai-studio'));
    }

    private function public_job(array $job): array
    {
        $reply = array_intersect_key($job, array_flip(['id', 'kind', 'model', 'phase', 'estimate', 'error', 'cached']));
        if (isset($job['queue'])) {
            $reply += ['revision' => $job['revision'], 'ids' => array_keys($job['versions']), 'targets' => $job['queue'][0] ?? [],
                'image_results' => (object) $job['results']];
        }
        return $reply;
    }

    private function client_analysis(array $analysis): array
    {
        unset($analysis['seo']['raw'], $analysis['seo']['keys']);
        foreach ($analysis['images'] as &$image) {
            unset($image['url'], $image['placement'], $image['attachment_title'], $image['attachment_description'],
                $image['caption'], $image['nearby'], $image['purpose'], $image['link_label']);
        }
        unset($image);
        return $analysis;
    }
}
