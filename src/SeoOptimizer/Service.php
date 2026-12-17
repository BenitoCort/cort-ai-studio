<?php
namespace CortAIStudio\SeoOptimizer;

use CortAIStudio\OpenAI;
use CortAIStudio\Diagnostics;
use CortAIStudio\Progress;
use CortAIStudio\Retry;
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
            'usage' => $state['usage'], 'job' => $this->active($state['job']) ? $this->public_job($state['job']) : null,
            'diagnostics' => array_values($state['job']['diagnostics'] ?? []),
            'uncertain_images' => array_keys($state['uncertain_images'] ?? [])];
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
            $reservations = [];
            foreach ($job['versions'] as $target => $version) {
                $previous_image = $state['uncertain_images'][$target] ?? null;
                if (is_array($previous_image) && $previous_image['version'] === $version) {
                    $reservations[$previous_image['job']] = (float) $previous_image['estimate'];
                }
            }
            if ($reservations && ($input['confirm_uncertain'] ?? false) !== true) {
                return Fields::error('confirm_retry', __('An earlier request for these images may have incurred charges. Acknowledge that usage before retrying.', 'cort-ai-studio'), 409);
            }
            $job['spent'] = array_sum($reservations);
        } else {
            $task = $this->generator->task($analysis, $model, $settings);
            $job['pending'] = $job['keys'] = ['seo' => $task['key']];
            if (isset($state['cache'][$task['key']])) {
                $job['id'] = '';
                $job['cached'] = true;
                $job['phase'] = 'complete';
                return $this->reply($id, $state, $job);
            }
            $job['reserve'] = (float) ($state['uncertain_seo'][$task['key']] ?? 0);
            if ($job['reserve'] > 0 && ($input['confirm_uncertain'] ?? false) !== true) {
                return Fields::error('confirm_retry', __('An earlier request for these suggestions may have incurred charges. Acknowledge that usage before retrying.', 'cort-ai-studio'), 409);
            }
        }

        $previous = $state['job'];
        if ($this->active($previous)) {
            if ($previous['phase'] === 'submitting' && $this->expired($previous)) return $this->expire($id, $record);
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
        if (is_wp_error($request)) return $request;
        if ($settings['budget'] > 0 && $request['estimate'] + $job['reserve'] > $settings['budget']) return Diagnostics::make('budget', $this->context($job));
        return $this->submit($id, $record, $job, $request);
    }

    public function advance(int $id, mixed $job_id, array $input = []): array|WP_Error
    {
        $post = $this->analyzer->post($id);
        if (is_wp_error($post)) return $post;
        $record = $this->store->read($id);
        if (is_wp_error($record)) return $record;
        $state = $record['state'];
        $job = $state['job'];
        if (!is_string($job_id) || $job_id !== ($job['id'] ?? null)) return $this->missing();
        if (!$this->active($job)) return $this->reply($id, $state, $job);
        $action = is_string($input['action'] ?? null) ? $input['action'] : '';
        if ($action === 'cancel') return $this->cancel($id, $record);
        if ($job['phase'] === 'paused') {
            $error_id = is_string($input['diagnostic_id'] ?? null) ? $input['diagnostic_id'] : '';
            if (!Progress::permits($job, $action, ($input['confirmed'] ?? false) === true, $error_id)) return $this->reply($id, $state, $job);
            $job['phase'] = $job['resume_phase'];
            unset($job['paused'], $job['failure'], $job['resume_phase'], $job['retry_at']);
            $record['state']['job'] = $job;
            if ($job['phase'] === 'waiting') $record['state']['job']['poll_after'] = 0;
        } elseif ($action !== '') return $this->reply($id, $state, $job);
        if (($job['retry_at'] ?? 0) > time()) return $this->reply($id, $state, $job);
        if (in_array($job['phase'], ['pending', 'retry_submit'], true)) {
            return $job['kind'] === 'alt' ? $this->next_image($id, $record) : $this->retry_seo($id, $record);
        }
        if ($job['phase'] === 'submitting' && $this->expired($job)) return $this->expire($id, $record);
        if ($job['phase'] === 'cancelling') {
            return ($job['poll_lease'] ?? 0) > time() ? $this->reply($id, $state, $job) : $this->cancel($id, $record);
        }
        if ($job['phase'] === 'submitting' || $record['state']['job']['poll_after'] > time()) return $this->reply($id, $state, $job);
        $state = $record['state'];
        $state['job']['poll_after'] = time() + 20;
        $state['job']['poll_lease'] = time() + 20;
        $claim = $this->store->replace($id, $record['raw'], $state);
        if ($claim === false) return $this->latest($id, $job['id']);
        if (is_wp_error($claim)) return $claim;
        $context = $this->context($job);
        ignore_user_abort(true);
        Diagnostics::watch($context);
        return $this->receive($id, ['raw' => $claim, 'state' => $state], $this->api->retrieve($job['provider'], $context));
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
            Progress::report($job, $task, $this->context($job), 'needs_review', null, ['severity' => 'warning']);
            return $this->finish_images($id, $record, $job, $this->outcomes($targets, $status, $task->get_error_message()));
        }
        $job['results'] = array_replace($job['results'], $task['results']);
        $job['pending'] = $task['pending'];
        if (!$task['pending']) return $this->finish_images($id, $record, $job, $task['results']);
        $error = $task['error'] ?? null;
        if (!$error && $this->settings->api_key() === '') $error = $this->missing_key();
        foreach (array_keys($task['pending']) as $target) {
            $previous = $state['uncertain_images'][$target] ?? null;
            if (is_int($previous) && time() < $previous) {
                $error = Fields::error('retry', __('The previous image request could still have completed. Wait briefly before retrying.', 'cort-ai-studio'), 409);
                break;
            }
        }
        if ($error) {
            $status = $job['detail'] === 'high' ? 'needs_review' : 'failed';
            Progress::report($job, $error, $this->context($job), 'needs_review', null, ['severity' => 'warning']);
            $results = $task['results'] + $this->outcomes(array_keys($task['pending']), $status, $error->get_error_message());
            return $this->finish_images($id, $record, $job, $results);
        }
        return $this->submit($id, $record, array_replace($job, array_intersect_key($task, array_flip(['fingerprint', 'visual_key', 'has_pixels']))), $task);
    }

    private function retry_seo(int $id, array $record): array|WP_Error
    {
        $job = $record['state']['job'];
        $analysis = $this->analyzer->read($id);
        if (is_wp_error($analysis)) return $analysis;
        $settings = $this->settings->read();
        $task = $this->generator->task($analysis, $job['model'], $settings);
        if ($task['key'] !== ($job['keys']['seo'] ?? null)) {
            return $this->failure($id, $record, $job, Fields::error('conflict', __('The document changed. Analyze it again before generating suggestions.', 'cort-ai-studio'), 409));
        }
        $request = $this->generator->request($task, $settings);
        if (is_wp_error($request)) return $this->failure($id, $record, $job, $request);
        if ($settings['budget'] > 0 && $request['estimate'] + ($job['reserve'] ?? 0) > $settings['budget']) {
            return $this->failure($id, $record, $job, Diagnostics::make('budget'));
        }
        return $this->submit($id, $record, $job, $request);
    }

    private function submit(int $id, array $record, array $job, array $request): array|WP_Error
    {
        $state = $record['state'];
        $job['phase'] = 'submitting';
        $job['time'] = time();
        $job['deadline'] = time() + self::POLL_WINDOW;
        $job['estimate'] = $request['estimate'];
        $job['reasoning'] = $request['payload']['reasoning']['effort'] ?? null;
        $job['poll_after'] = 0;
        unset($job['poll_lease']);
        ignore_user_abort(true);
        $state['job'] = $job;
        // Claim the step before dispatch. Concurrent requests can only observe or resume this submission.
        $claim = $this->store->replace($id, $record['raw'], $state);
        if ($claim === false) return $this->latest($id, $job['id']);
        if (is_wp_error($claim)) return $claim;
        $context = $this->context($job);
        Diagnostics::watch($context);
        $result = $this->api->start($request['payload'], $context);
        $provider = is_array($result) ? OpenAI::response_id($result['id'] ?? null) : null;
        if ($provider !== null) {
            $state['job']['provider'] = $provider;
            $state['job']['phase'] = 'waiting';
            $state['job']['poll_after'] = time() + 20;
            $checkpoint = $this->store->replace($id, $claim, $state);
            if ($checkpoint === false) return $this->latest($id, $job['id']);
            if (is_wp_error($checkpoint)) return $checkpoint;
            $claim = $checkpoint;
        }
        return $this->receive($id, ['raw' => $claim, 'state' => $state], $result);
    }

    private function receive(int $id, array $record, array|WP_Error $response): array|WP_Error
    {
        $job = $record['state']['job'];
        $context = $this->context($job);
        unset($job['poll_lease']);
        $job['deadline'] ??= $job['time'] + self::POLL_WINDOW;
        if (is_wp_error($response)) {
            $details = $response->get_error_data()['diagnostic'];
            $poll = $job['phase'] === 'waiting';
            if (Retry::schedule($job, $response, $poll ? 'deadline' : '')) {
                if (!$poll) $job['phase'] = 'retry_submit';
                Progress::report($job, $response, $context, 'retry_scheduled', null, $poll ? ['usage_status' => 'pending'] : []);
                return $this->record($id, $record['raw'], $record['state'], $job);
            }
            if ($poll && $details['code'] !== 'response_missing' && !$this->expired($job)) {
                return $this->pause($id, $record, $job, $response, 'resume', 'waiting', ['usage_status' => 'pending']);
            }
            $uncertain = !empty($response->get_error_data()['uncertain']) || $poll;
            if ($uncertain && $job['kind'] === 'seo') return $this->uncertain_seo($id, $record, $job, $response);
            if (!$uncertain && $details['retry'] === 'safe' && $job['kind'] === 'seo') return $this->pause($id, $record, $job, $response, 'safe', 'retry_submit');
            return $this->failure($id, $record, $job, $response, $uncertain);
        }
        if (in_array($response['status'] ?? '', ['queued', 'in_progress'], true)) {
            $provider = OpenAI::response_id($response['id'] ?? null);
            if ($provider === null || ($job['provider'] && $job['provider'] !== $provider)) {
                $error = Diagnostics::make('response_id', $context, OpenAI::evidence($response));
                return $job['kind'] === 'seo' ? $this->uncertain_seo($id, $record, $job, $error) : $this->failure($id, $record, $job, $error, true);
            }
            $job['phase'] = 'waiting';
            $job['provider'] = $provider;
            if ($this->expired($job)) {
                $error = Diagnostics::make('response_window', $context, OpenAI::evidence($response));
                return $this->pause($id, $record, $job, $error, 'resume', 'waiting', ['usage_status' => 'pending']);
            }
            $job['poll_after'] = time() + 2;
            unset($job['retry_attempt'], $job['retry_at']);
            Progress::mark($job, $context['stage'], 'recovered');
            return $this->record($id, $record['raw'], $record['state'], $job);
        }

        $usage = Usage::from_response($response, $job['model'], $job['rates'], false);
        $state = &$record['state'];
        $state['usage_records'] ??= [];
        $response_id = OpenAI::response_id($response['id'] ?? null);
        $added = Usage::record($state['usage'], $state['usage_records'], $usage, $response_id);
        $state['usage_records'] = array_slice($state['usage_records'], -self::CACHE_LIMIT, null, true);
        unset($job['retry_attempt'], $job['retry_at']);
        Progress::mark($job, $context['stage'], 'recovered');
        if (isset($job['queue'])) {
            if ($added) $job['spent'] += $usage['usage_incomplete'] ? max($job['estimate'], $usage['estimated_usd']) : $usage['estimated_usd'];
            if (($response['status'] ?? '') !== 'completed') {
                return $this->failure($id, $record, $job, $this->api->response_error($response, $context));
            }
            $result = $this->vision->decode($response, $job['pending'], $job['detail']);
            if ($job['has_pixels'] && $result['visual'] !== '') $state['cache'][$job['visual_key']] = ['visual' => $result['visual']];
            foreach ($result['results'] as $target => $outcome) {
                if ($outcome['status'] !== 'failed') $state['cache'][$job['pending'][$target]] = $outcome;
            }
            if (!empty($result['error'])) Progress::report($job, $result['error'], $context, 'needs_review', null, OpenAI::evidence($response) + ['severity' => 'warning']);
            return $this->finish_images($id, $record, $job, $result['results'], $result['retry']);
        }
        if (($response['status'] ?? '') !== 'completed') return $this->failure($id, $record, $job, $this->api->response_error($response, $context));
        if ($job['kind'] === 'seo') {
            $result = $this->generator->decode($response);
            if (is_wp_error($result)) return $this->failure($id, $record, $job, $result, false, OpenAI::evidence($response));
            $state['cache'][$job['pending']['seo']] = $result;
        }
        // A pre-upgrade image request can still be polled for usage. Its metadata-only suggestions are superseded by vision.
        $job['phase'] = 'complete';
        return $this->record($id, $record['raw'], $state, $job);
    }

    private function cancel(int $id, array $record): array|WP_Error
    {
        $state = $record['state'];
        $job = $state['job'];
        if ($job['phase'] === 'submitting' || ($job['poll_lease'] ?? 0) > time()) {
            return Fields::error('busy', __('Wait for the current HTTP request to finish before cancelling.', 'cort-ai-studio'), 409);
        }
        $job['phase'] = 'cancelling';
        $job['poll_lease'] = time() + 20;
        $state['job'] = $job;
        $claim = $this->store->replace($id, $record['raw'], $state);
        if ($claim === false) return $this->latest($id, $job['id']);
        if (is_wp_error($claim)) return $claim;
        ignore_user_abort(true);
        if ($job['provider'] !== '') {
            $context = $this->context($job);
            $response = $this->api->cancel($job['provider'], $context);
            if (is_wp_error($response) || !in_array($response['status'] ?? '', ['completed', 'incomplete', 'failed', 'cancelled'], true)) {
                $state['usage']['usage_incomplete'] = 1;
                $job['error'] = __('Local processing stopped. OpenAI did not confirm cancellation and may still charge for the request.', 'cort-ai-studio');
                $error = is_wp_error($response) ? $response : Diagnostics::make('response_window', $context, OpenAI::evidence($response));
                Progress::report($job, $error, $context, 'cancelled', null, ['usage_status' => 'unknown']);
                if (isset($job['keys']['seo'])) $state['uncertain_seo'][$job['keys']['seo']] = ($job['reserve'] ?? 0) + $job['estimate'];
                foreach (array_keys($job['pending'] ?? []) as $target) {
                    if (isset($job['versions'][$target])) {
                        $old = $state['uncertain_images'][$target]['estimate'] ?? 0;
                        $state['uncertain_images'][$target] = ['version' => $job['versions'][$target], 'job' => $job['id'], 'estimate' => $old + $job['estimate']];
                    }
                }
            } else {
                if (($response['status'] ?? '') === 'completed') {
                    $state['job']['cancel_requested'] = true;
                    return $this->receive($id, ['raw' => $claim, 'state' => $state], $response);
                }
                $state['usage_records'] ??= [];
                Usage::record($state['usage'], $state['usage_records'], Usage::from_response($response, $job['model'], $job['rates'], false), OpenAI::response_id($response['id'] ?? null));
            }
        }
        $job['phase'] = 'cancelled';
        $job['provider'] = '';
        if (isset($job['queue'])) $job['queue'] = [];
        unset($job['paused'], $job['failure'], $job['poll_lease']);
        Progress::mark($job, $this->context($job)['stage'], 'cancelled');
        return $this->record($id, $claim, $state, $job);
    }

    private function finish_images(int $id, array $record, array $job, array $results, array $retry = [], bool $stop = false): array|WP_Error
    {
        $state = $record['state'];
        $job['results'] = array_replace($job['results'], $results);
        array_shift($job['queue']);
        if (!empty($job['cancel_requested'])) { $stop = true; $retry = []; }
        if ($stop) $job['queue'] = [];
        if ($retry) array_unshift($job['queue'], $retry);
        $job['detail'] = $retry ? 'high' : 'low';
        $job['phase'] = $job['queue'] ? 'pending' : 'complete';
        $job['provider'] = '';
        $job['poll_after'] = 0;
        unset($job['pending'], $job['visual_key'], $job['has_pixels'], $job['retry_at'], $job['retry_attempt'], $job['poll_lease']);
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

    private function failure(int $id, array $record, array $job, WP_Error $error, bool $uncertain = false, array $evidence = []): array|WP_Error
    {
        $state = &$record['state'];
        if ($uncertain) $state['usage']['usage_incomplete'] = 1;
        if ($uncertain) $evidence = ['usage_status' => 'unknown'] + $evidence;
        $report = Progress::report($job, $error, $this->context($job), isset($job['queue']) ? 'needs_review' : 'failed', null, $evidence);
        $message = $report['title'] . '. ' . $report['resolution'];
        if (isset($job['queue'])) {
            if ($uncertain) {
                $job['spent'] += $job['estimate'];
                foreach (array_keys($job['pending'] ?? []) as $target) {
                    $previous = $state['uncertain_images'][$target] ?? [];
                    $state['uncertain_images'][$target] = ['version' => $job['versions'][$target], 'job' => $job['id'],
                        'estimate' => (float) ($previous['estimate'] ?? 0) + $job['estimate']];
                }
                $state['uncertain_images'] = array_slice($state['uncertain_images'] ?? [], -self::CACHE_LIMIT, null, true);
            }
            $results = $this->outcomes(array_keys($job['pending'] ?? []), 'failed', $message);
            return $this->finish_images($id, $record, $job, $results);
        }
        $job['phase'] = 'failed';
        $job['error'] = $message;
        if ($uncertain) $job['retry_after'] = time() + self::RETRY_WINDOW;
        return $this->record($id, $record['raw'], $state, $job);
    }

    private function expire(int $id, array $record): array|WP_Error
    {
        $job = $record['state']['job'];
        $error = Diagnostics::make('response_window', $this->context($job), ['response_id' => OpenAI::response_id($job['provider'])]);
        return $job['kind'] === 'seo' ? $this->uncertain_seo($id, $record, $job, $error) : $this->failure($id, $record, $job, $error, true);
    }

    private function uncertain_seo(int $id, array $record, array $job, WP_Error $error): array|WP_Error
    {
        $state = &$record['state'];
        $state['usage']['usage_incomplete'] = 1;
        $job['reserve'] = ($job['reserve'] ?? 0.0) + ($job['estimate'] ?? 0.0);
        $state['uncertain_seo'][$job['keys']['seo']] = $job['reserve'];
        $state['uncertain_seo'] = array_slice($state['uncertain_seo'], -40, null, true);
        $response_id = OpenAI::response_id($job['provider']);
        $job['provider'] = '';
        return $this->pause($id, $record, $job, $error, 'confirm', 'retry_submit', ['retry' => 'confirm', 'usage_status' => 'unknown', 'response_id' => $response_id]);
    }

    private function pause(int $id, array $record, array $job, WP_Error $error, string $mode, string $resume_phase, array $evidence = []): array|WP_Error
    {
        $report = Progress::report($job, $error, $this->context($job), 'pending', null, $evidence);
        $job['failure'] = ['id' => $report['id'], 'mode' => $mode, 'retry_at' => Retry::time($report)];
        $job['paused'] = $report['title'] . '. ' . $report['resolution'];
        $job['resume_phase'] = $resume_phase;
        $job['phase'] = 'paused';
        return $this->record($id, $record['raw'], $record['state'], $job);
    }

    private function context(array $job): array
    {
        return ['module' => 'seo_optimizer', 'operation_id' => $job['id'], 'model' => $job['model'],
            'reasoning' => $job['reasoning'] ?? null, 'stage' => $job['kind'] === 'seo' ? 'seo_generation' : 'image_analysis'];
    }

    private function record(int $id, ?string $raw, array $state, array $job): array|WP_Error
    {
        $updates = $job['history_updates'] ?? [];
        unset($job['history_updates']);
        $state['job'] = $job;
        $state['cache'] = array_slice($state['cache'], -self::CACHE_LIMIT, null, true);
        if (isset($state['uncertain_seo'])) $state['uncertain_seo'] = array_slice($state['uncertain_seo'], -40, null, true);
        if (isset($state['uncertain_images'])) $state['uncertain_images'] = array_slice($state['uncertain_images'], -self::CACHE_LIMIT, null, true);
        $updated = $this->store->replace($id, $raw, $state);
        if ($updated === false) return $this->latest($id, $job['id']);
        if (!is_wp_error($updated)) Progress::sync($updates);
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
        return in_array($job['phase'] ?? '', ['pending', 'submitting', 'waiting', 'retry_submit', 'paused', 'cancelling'], true);
    }

    private function expired(array $job): bool
    {
        return match ($job['phase']) {
            'submitting' => time() >= $job['time'] + self::SUBMIT_WINDOW,
            'waiting' => time() >= ($job['deadline'] ?? $job['time'] + self::POLL_WINDOW),
            default => false,
        };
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
        $reply = array_intersect_key($job, array_flip(['id', 'kind', 'model', 'phase', 'estimate', 'error', 'cached', 'paused']));
        $mode = $job['failure']['mode'] ?? '';
        $wake = max((int) ($job['retry_at'] ?? 0), match ($job['phase']) {
            'waiting' => (int) ($job['poll_after'] ?? 0),
            'cancelling' => (int) ($job['poll_lease'] ?? 0),
            'submitting' => time() + 2,
            default => 0,
        });
        $reply += ['diagnostics' => array_values($job['diagnostics'] ?? []),
            'can_resume' => $this->active($job) && in_array($mode, ['', 'resume'], true),
            'can_retry' => in_array($mode, ['safe', 'confirm'], true), 'confirmation_required' => $mode === 'confirm',
            'recovery_id' => $job['failure']['id'] ?? '', 'retry_available_at' => $job['failure']['retry_at'] ?? null,
            'can_cancel' => in_array($job['phase'], ['pending', 'waiting', 'retry_submit', 'paused'], true),
            'retry_ms' => max(100, min(10000, ($wake - time()) * 1000)),
            'progress' => Progress::steps(['prepare' => 'Prepare context', 'generate' => $job['kind'] === 'seo' ? 'Generate SEO suggestions' : 'Analyze selected images',
                'review' => 'Review suggestions'], in_array($job['phase'], ['pending', 'submitting'], true) ? 'prepare' : ($job['phase'] === 'complete' ? 'review' : 'generate'),
                match ($job['phase']) { 'complete', 'paused' => 'needs_review', 'failed' => 'failed', 'cancelled' => 'cancelled', 'pending' => 'pending', default => 'running' }, [])];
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
