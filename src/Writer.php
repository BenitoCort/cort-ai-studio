<?php
namespace CortAIStudio;

use RuntimeException;
use Throwable;
use WP_Error;

defined('ABSPATH') || exit;

final class Writer
{
    private const SEARCH_ALLOWANCE = 16000;
    private const RESEARCH_CONTEXT_ALLOWANCE = 14500;
    private const RESPONSE_WAIT = 1800;

    public function __construct(
        private Settings $settings,
        private Jobs $jobs,
        private OpenAI $api,
        private Sources $sources,
        private Article $article,
        private Drafts $drafts,
        private Images $images
    ) {
    }

    public function start(array $input): array|WP_Error
    {
        $request = $input['request_id'] ?? '';
        if (!is_string($request) || !wp_is_uuid($request, 4)) {
            return $this->error('request', __('The request could not be identified. Reload the writer and try again.', 'cort-ai-studio'), 400);
        }
        $request = strtolower($request);
        $user = get_current_user_id();
        $existing = $this->jobs->by_request($user, $request);
        if ($existing) {
            return $this->view($existing);
        }
        if ($this->jobs->active()) {
            return $this->active_error();
        }
        $last = $this->jobs->latest($user);
        if ($last && time() - (int) strtotime($last['created_at'] . ' UTC') < 8) {
            return $this->error('cooldown', __('Wait a few seconds before starting another generation.', 'cort-ai-studio'), 429);
        }
        if ($this->settings->api_key() === '') {
            return $this->error('missing_key', __('Configure an OpenAI API key in Settings to generate articles.', 'cort-ai-studio'), 400);
        }

        $settings = $this->settings->read();
        $options = $this->article->options($input, $settings);
        if (is_wp_error($options)) {
            return new WP_Error($options->get_error_code(), $options->get_error_message(), ['status' => 400]);
        }
        if (Article::slots($options) && !current_user_can('upload_files')) {
            return $this->error('upload_permission', __('Your WordPress account needs media upload permission to generate images.', 'cort-ai-studio'), 403);
        }

        $job = $this->jobs->create($user, $request, $options['model'], [
            'phase' => 'prepare',
            'options' => $options,
            'profile' => $settings['profile'],
            'style' => $settings['style'],
            'rates' => $settings['rates'],
            'budget' => $settings['budget'],
            'warnings' => [],
            'unconfirmed_reserve' => 0.0,
        ]);
        if (!$job) {
            $job = $this->jobs->by_request($user, $request);
            if (!$job) {
                return $this->jobs->active() ? $this->active_error() : $this->storage_error();
            }
        }
        return $this->view($job);
    }

    public function current(): array|WP_Error
    {
        $job = $this->jobs->active();
        if ($job) {
            return $this->can_access($job) ? ['job' => $this->view($job)] : $this->active_error();
        }
        $job = $this->jobs->latest(get_current_user_id());
        return ['job' => $job ? $this->view($job) : null];
    }

    public function advance(int $id, string $action = '', bool $confirmed = false, string $error_id = ''): array|WP_Error
    {
        $job = $this->allowed($id);
        if (is_wp_error($job)) {
            return $job;
        }
        if ($job['status'] !== 'running' || ($job['state']['retry_at'] ?? 0) > time()) {
            return $this->view($job);
        }
        $claimed = $this->jobs->claim($id);
        if (!$claimed) {
            return $this->view($this->jobs->find($id) ?? $job);
        }
        $job = $claimed;
        if (($job['state']['retry_at'] ?? 0) > time()) {
            return $this->commit($job);
        }
        $state = &$job['state'];
        if (!$this->authorize_recovery($job, $action, $confirmed, $error_id)) return $this->commit($job);
        $lease = $job['lease_token'];
        ignore_user_abort(true);
        Diagnostics::watch(Diagnostics::operation($job, 'writer'));

        try {
            unset($state['paused'], $state['retry_at'], $state['failure']);
            $previous = $state['phase'];
            if ($action === 'skip') {
                $this->skip_step($job);
            } elseif (!empty($job['state']['dispatch'])) {
                $this->recover($job);
            } else {
                switch ($job['state']['phase']) {
                    case 'prepare':
                        $this->prepare($job);
                        break;
                    case 'research_start':
                        $this->submit($job, true);
                        break;
                    case 'text_start':
                        $this->submit($job, false);
                        break;
                    case 'research_wait':
                        $this->poll($job, true);
                        break;
                    case 'text_wait':
                        $this->poll($job, false);
                        break;
                    case 'save':
                        $this->save($job);
                        break;
                    case 'metadata':
                        $this->metadata($job);
                        break;
                    case 'image':
                        $this->image($job);
                        break;
                    case 'finish':
                        $this->finish($job);
                        break;
                    default:
                        $this->fail($job, __('The saved generation stage could not be read. Start a new article.', 'cort-ai-studio'));
                }
            }
            if ($previous !== ($state['phase'] ?? '') && $job['status'] === 'running' && empty($state['paused'])) {
                unset($state['retry_attempt']);
                Progress::mark($state, $previous, 'recovered');
            }
        } catch (Throwable $error) {
            $durable = $this->jobs->find($id);
            if (!$durable || $durable['lease_token'] !== $lease) {
                return $this->storage_error();
            }
            $job = $durable;
            $context = Diagnostics::operation($job, 'writer');
            $report = $error instanceof RuntimeException && $error->getMessage() === 'Could not checkpoint the generation.'
                ? Diagnostics::make('database', $context) : Diagnostics::throwable($error, $context);
            $this->pause_step($job, $report, 'resume');
        }

        return $this->commit($job);
    }

    public function stop(int $id): array|WP_Error
    {
        $job = $this->allowed($id);
        if (is_wp_error($job) || $job['status'] !== 'running') {
            return is_wp_error($job) ? $job : $this->view($job);
        }
        if (!$this->can_stop($job)) {
            return $this->error('draft_pending', __('Save the generated draft before ending this operation.', 'cort-ai-studio'), 409);
        }
        $job = $this->jobs->claim($id);
        if (!$job) {
            return $this->error('busy', __('This stage is still running. Wait for it to finish before ending the operation.', 'cort-ai-studio'), 409);
        }
        // Check again after the claim in case the previous worker has just stored the article.
        if (!$this->can_stop($job)) {
            $this->jobs->store($job, true);
            return $this->error('draft_pending', __('Save the generated draft before ending this operation.', 'cort-ai-studio'), 409);
        }
        ignore_user_abort(true);

        if (!empty($job['state']['dispatch'])) {
            $this->recover($job);
        }
        if (!empty($job['state']['response_id'])) {
            $response = $this->api->cancel($job['state']['response_id'], Diagnostics::operation($job, 'writer'));
            if (is_wp_error($response) || !in_array($response['status'] ?? '', ['completed', 'incomplete', 'failed', 'cancelled'], true)) {
                $this->uncertain($job, (float) ($job['state']['response_quote'] ?? 0));
                $error = is_wp_error($response) ? $response : Diagnostics::make('response_window', [], OpenAI::evidence($response));
                Progress::report($job['state'], $error, Diagnostics::operation($job, 'writer'), 'cancelled', null, ['usage_status' => 'unknown']);
                $this->warn($job, __('Local processing stopped. OpenAI did not confirm cancellation, so the request may still run and incur charges.', 'cort-ai-studio'));
            } else {
                $research = $job['state']['phase'] === 'research_wait';
                if (!$research && ($response['status'] ?? '') === 'completed') {
                    $this->finish_response($job, false, $response);
                    if ($job['status'] === 'running') {
                        $job['state']['paused'] = __('The article finished before cancellation. Resume to save the draft.', 'cort-ai-studio');
                    }
                    return $this->commit($job);
                }
                $this->measure_response($job, $response, $research);
            }
        }
        if ($job['post_id']) {
            $this->warn($job, __('Remaining image steps were skipped.', 'cort-ai-studio'));
            foreach (array_keys($job['state']['images'] ?? []) as $slot) $this->images->release($job['request_id'], $slot);
            $job['state']['steps']['image'] = 'cancelled';
            Progress::mark($job['state'], 'image', 'cancelled');
            $this->finish($job);
        } else {
            $job['state']['steps'][$this->step($job['state']['phase'] ?? 'prepare')] = 'cancelled';
            Progress::mark($job['state'], $job['state']['phase'] ?? '', 'cancelled');
            $this->close($job, 'cancelled');
        }
        return $this->commit($job);
    }

    private function prepare(array &$job): void
    {
        $state = &$job['state'];
        $options = $state['options'];
        $state['category_context'] = $this->drafts->category_context($options['category_id']);
        $state['internal'] = $options['internal'] ? $this->sources->internal($options['topic'], $options['keyword']) : [];
        if (Article::slots($options) && VisualPlanning::enhanced($options)) {
            $state['visual_history'] = VisualHistory::recent($options, $state['profile']);
        }

        $quote = Usage::quote(
            $this->article->request($state),
            $state['rates'],
            $options['external'] ? self::RESEARCH_CONTEXT_ALLOWANCE : 0
        );
        if ($options['external']) {
            $quote += Usage::quote($this->sources->research_request($options, $state['profile']), $state['rates'], self::SEARCH_ALLOWANCE, true);
        }
        $quote += count(Article::slots($options)) * Usage::image_estimate($state['rates'], $options['quality']);
        if ($this->over_budget($job, $quote)) {
            Progress::report($state, Diagnostics::make('budget'), Diagnostics::operation($job, 'writer'), 'failed');
            $this->fail($job, sprintf(
                /* translators: 1: estimated USD cost, 2: USD budget limit. */
                __('Planned cost %1$s exceeds the %2$s generation limit. Choose fewer images, lower image quality, or update the limit in Settings.', 'cort-ai-studio'),
                Usage::dollars($quote), Usage::dollars((float) $state['budget'])
            ));
            return;
        }
        if (!$options['external']) $state['steps']['research'] = 'skipped';
        $state['phase'] = $options['external'] ? 'research_start' : 'text_start';
    }

    private function submit(array &$job, bool $research): void
    {
        $state = &$job['state'];
        $payload = $research
            ? $this->sources->research_request($state['options'], $state['profile'])
            : $this->article->request($state);
        $quote = Usage::quote($payload, $state['rates'], $research ? self::SEARCH_ALLOWANCE : 0, $research);
        if ($this->over_budget($job, $quote)) {
            $this->response_problem($job, $research, Diagnostics::make('budget', Diagnostics::operation($job, 'writer')));
            return;
        }

        $state['response_quote'] = $quote;
        $this->checkpoint($job, $research ? 'research_submit' : 'text_submit');
        $context = Diagnostics::operation($job, 'writer');
        $response = $this->api->start($payload, $context);
        if (is_wp_error($response)) {
            $state['dispatch'] = '';
            if (!empty($response->get_error_data()['uncertain'])) $this->uncertain($job, $quote);
            $this->submission_problem($job, $response, $research);
            return;
        }
        $id = OpenAI::response_id($response['id'] ?? null);
        if ($id === null) {
            $this->measure_response($job, $response, $research);
            $state['dispatch'] = '';
            $this->submission_problem($job, Diagnostics::make('response_id', $context, OpenAI::evidence($response) + ['retry' => 'confirm']), $research);
            return;
        }

        $state['dispatch'] = '';
        $state['response_id'] = $id;
        $state['deadline'] = time() + self::RESPONSE_WAIT;
        $state['retry_at'] = time() + 2;
        $state['phase'] = $research ? 'research_wait' : 'text_wait';
        unset($state['retry_attempt']);
        Progress::mark($state, $research ? 'research_start' : 'text_start', 'recovered');
        $this->checkpoint($job, '');
        if (!in_array($response['status'] ?? '', ['queued', 'in_progress'], true)) {
            $this->finish_response($job, $research, $response);
        }
    }

    private function poll(array &$job, bool $research): void
    {
        $state = &$job['state'];
        $context = Diagnostics::operation($job, 'writer');
        $response = $this->api->retrieve($state['response_id'], $context);
        $expired = time() >= $state['deadline'];
        if (is_wp_error($response)) {
            $report = $response->get_error_data()['diagnostic'];
            if ($report['code'] !== 'response_missing' && !$expired) {
                if (Retry::schedule($state, $response, 'deadline')) {
                    Progress::report($state, $response, $context, 'retry_scheduled', null, ['usage_status' => 'pending']);
                } else {
                    $this->pause_step($job, $response, 'resume', ['usage_status' => 'pending']);
                }
                return;
            }
            $this->lost_response($job, $research, $response);
            return;
        }

        unset($state['retry_attempt']);
        Progress::mark($state, $state['phase'], 'recovered');

        $status = $response['status'] ?? '';
        if (in_array($status, ['queued', 'in_progress'], true)) {
            if (!$expired) {
                $state['retry_at'] = time() + 4;
                return;
            }
            $cancelled = $this->api->cancel($state['response_id'], $context);
            if (!is_wp_error($cancelled) && ($cancelled['status'] ?? '') === 'completed') {
                $this->finish_response($job, $research, $cancelled);
                return;
            }
            if (!is_wp_error($cancelled) && ($cancelled['status'] ?? '') === 'cancelled') {
                $this->measure_response($job, $cancelled, $research);
                $error = Diagnostics::make('response_window', $context, OpenAI::evidence($cancelled));
                $this->response_problem($job, $research, $error);
            } else {
                $this->lost_response($job, $research, is_wp_error($cancelled) ? $cancelled : Diagnostics::make('response_window', $context, OpenAI::evidence($response)));
            }
            return;
        }
        $this->finish_response($job, $research, $response);
    }

    private function finish_response(array &$job, bool $research, array $response): void
    {
        $state = &$job['state'];
        $this->measure_response($job, $response, $research);
        $this->clear_response($state);
        if (($response['status'] ?? '') !== 'completed') {
            $this->response_problem($job, $research, $this->api->response_error($response, Diagnostics::operation($job, 'writer')));
            return;
        }

        if ($research) {
            $result = $this->sources->from_research($response);
            if (!$result['links'] || !$job['usage']['web_calls']) {
                $this->response_problem($job, true, Diagnostics::make('research', Diagnostics::operation($job, 'writer'), OpenAI::evidence($response)));
                return;
            }
            $state['external'] = $result['links'];
            $state['research_notes'] = $result['notes'];
            Progress::mark($state, 'research_wait', 'recovered');
            $state['phase'] = 'text_start';
            return;
        }

        $article = $this->article->decode($response, $state['options'], $state['visual_history'] ?? []);
        unset($state['visual_history']);
        if (is_wp_error($article)) {
            $state['steps']['text'] = 'completed';
            $state['phase'] = 'validate';
            Progress::report($state, $article, Diagnostics::operation($job, 'writer'), 'failed', null, OpenAI::evidence($response));
            $this->fail($job, $article->get_error_message());
            return;
        }
        $state['article'] = $article;
        Progress::mark($state, 'text_wait', 'recovered');
        $state['phase'] = 'save';
    }

    private function save(array &$job): void
    {
        $state = &$job['state'];
        $article = $state['article'];
        $options = $state['options'];
        $external = $options['external'] ? ($state['external'] ?? []) : [];
        $allowlist = $this->sources->refresh($options['internal'] ? $state['internal'] : [], $external);
        if (!$job['post_id']) {
            $render = $this->article->render($article, $options, $allowlist, $job['request_id'], $external);
            $post_id = $this->drafts->create($job, $article, $render['content']);
            if (is_wp_error($post_id)) {
                $this->pause_step($job, $post_id, 'resume');
                return;
            }
            $job['post_id'] = $post_id;
            $this->checkpoint($job, '');
        }
        $state['allowed_links'] = $allowlist;
        $state['has_research_sources'] = (bool) $external;
        $state['phase'] = 'metadata';
    }

    private function metadata(array &$job, bool $skip = false): void
    {
        $state = &$job['state'];
        $article = $state['article'];
        $issue = null;
        $warnings = $skip ? [] : $this->drafts->classify($job['post_id'], $article, $state['options'], $job['request_id'], $issue);
        foreach ($warnings as $warning) {
            $this->warn($job, $warning);
        }
        if ($issue) {
            $this->pause_step($job, $issue, 'resume');
            return;
        }

        $state['categories'] = $article['categories'];
        $state['tags'] = $article['tags'];
        $state['images'] = $article['images'];
        $state['attachments'] = [];
        $state['phase'] = $state['images'] ? 'image' : 'finish';
        $state['steps']['metadata'] = $skip ? 'skipped' : 'completed';
        if (!$state['images']) $state['steps']['image'] = 'skipped';
        unset($state['article'], $state['profile'], $state['internal'], $state['external'], $state['research_notes'], $state['category_context']);
    }

    private function image(array &$job): void
    {
        $state = &$job['state'];
        $slot = array_key_first($state['images']);
        if ($slot === null) {
            $state['phase'] = 'finish';
            return;
        }
        $plan = $state['images'][$slot];
        $options = $state['options'];
        if (!current_user_can('upload_files') || !current_user_can('edit_post', $job['post_id']) ||
            get_post_status($job['post_id']) !== 'draft') {
            $this->warn($job, __('The draft or permissions changed. Remaining images were skipped.', 'cort-ai-studio'));
            $state['steps']['image'] = 'skipped';
            $state['phase'] = 'finish';
            return;
        }
        $existing = $this->saved_image($job, $slot);
        if ($existing) {
            $this->images->ensure_alt($existing, $plan['alt']);
            $this->next_image($job, $slot, $existing);
            return;
        }
        $quote = Usage::image_estimate($state['rates'], $options['quality']);
        if ($this->over_budget($job, $quote)) {
            $this->warn($job, __('The remaining generation budget was too low for additional images.', 'cort-ai-studio'));
            Progress::report($state, Diagnostics::make('budget'), Diagnostics::operation($job, 'writer'), 'skipped', null, ['severity' => 'warning']);
            $state['steps']['image'] = 'skipped';
            $state['phase'] = 'finish';
            return;
        }

        $prompt = $plan['generation_prompt'] ?? $this->images->prompt($plan, $state['style'], $options['size']);
        $state['images'][$slot]['generation_prompt'] = $prompt;
        $this->checkpoint($job, 'image_request');
        $context = Diagnostics::operation($job, 'writer');
        $response = $this->api->image($prompt, $options['size'], $options['quality'], $context);
        if (is_wp_error($response)) {
            $state['dispatch'] = '';
            if (!empty($response->get_error_data()['uncertain'])) $this->uncertain($job, $quote);
            if (Retry::schedule($state, $response)) {
                Progress::report($state, $response, $context, 'retry_scheduled');
                return;
            }
            $retry = $response->get_error_data()['diagnostic']['retry'];
            $this->pause_step($job, $response, in_array($retry, ['safe', 'confirm'], true) ? $retry : 'skip');
            return;
        }

        $part = Usage::from_image($response, $state['rates']);
        $state['usage_records'] ??= [];
        if (Usage::record($job['usage'], $state['usage_records'], $part, $response['_cort_http']['request_id'] ?? 'image_' . $slot) && $part['usage_incomplete']) {
            $this->uncertain($job, max(0.0, $quote - $part['estimated_usd']));
        }
        $this->checkpoint($job, 'image_media');
        $encoded = $response['data'][0]['b64_json'] ?? null;
        $held = $this->images->hold($job['request_id'], $slot, $encoded);
        $this->store_image($job, $slot, $encoded, $held, OpenAI::evidence($response));
    }

    private function recover(array &$job): void
    {
        $state = &$job['state'];
        if (in_array($state['dispatch'], ['text_submit', 'research_submit'], true)) {
            $this->uncertain($job, (float) ($state['response_quote'] ?? 0));
            $state['dispatch'] = '';
            $this->pause_step($job, Diagnostics::make('content', Diagnostics::operation($job, 'writer'), ['usage_status' => 'unknown', 'retry' => 'confirm']), 'confirm');
            return;
        }

        $slot = array_key_first($state['images'] ?? []);
        if ($slot === null) {
            $state['dispatch'] = '';
            $state['phase'] = 'finish';
            return;
        }
        $attachment = $this->saved_image($job, $slot);
        if ($attachment) {
            $this->images->ensure_alt($attachment, $state['images'][$slot]['alt']);
            $this->next_image($job, $slot, $attachment);
            return;
        }
        $encoded = $this->images->held($job['request_id'], $slot);
        if ($state['dispatch'] === 'image_media' && $encoded !== null) {
            $this->store_image($job, $slot, $encoded, true);
            return;
        }
        if ($state['dispatch'] === 'image_request') {
            $this->uncertain($job, Usage::image_estimate($state['rates'], $state['options']['quality']));
            $state['dispatch'] = '';
            $this->pause_step($job, Diagnostics::make('content', Diagnostics::operation($job, 'writer'), ['usage_status' => 'unknown', 'retry' => 'confirm']), 'confirm');
            return;
        }
        $this->image_warning($job, $slot, __('The temporary image could not be recovered. The draft is preserved.', 'cort-ai-studio'));
        $this->next_image($job, $slot);
    }

    private function saved_image(array $job, string $slot): int
    {
        $attachment = $job['state']['attachments'][$slot] ?? 0;
        return $attachment && get_post_type($attachment) === 'attachment'
            ? $attachment : $this->images->existing($job['post_id'], $job['request_id'], $slot);
    }

    private function store_image(array &$job, string $slot, mixed $encoded, bool $held, array $evidence = []): void
    {
        $state = &$job['state'];
        $attachment = $this->images->save($job['post_id'], $job['request_id'], $slot, $state['images'][$slot], $encoded);
        if (is_wp_error($attachment)) {
            if ($held) {
                $this->pause_step($job, $attachment, 'resume', $evidence);
                return;
            }
            Progress::report($state, $attachment, Diagnostics::operation($job, 'writer'), 'skipped', null, ['severity' => 'warning'] + $evidence);
            $this->image_warning($job, $slot, $attachment->get_error_message());
            $attachment = 0;
        }
        $this->next_image($job, $slot, $attachment);
    }

    private function next_image(array &$job, string $slot, int $attachment = 0): void
    {
        $state = &$job['state'];
        if ($attachment) {
            $state['attachments'][$slot] = $attachment;
            if (!VisualHistory::record($attachment, $job['post_id'], $slot, $state['options']['topic'], $state['images'][$slot])) {
                $this->pause_step($job, Diagnostics::make('database'), 'resume');
                return;
            }
            Progress::mark($state, 'image', 'recovered');
        } else {
            $state['steps']['image'] = 'needs_review';
        }
        $this->images->release($job['request_id'], $slot);
        unset($state['images'][$slot]);
        unset($state['retry_attempt']);
        $state['dispatch'] = '';
        $state['phase'] = $state['images'] ? 'image' : 'finish';
    }

    private function finish(array &$job): void
    {
        $attachments = $job['state']['attachments'] ?? [];
        foreach ($this->drafts->apply_images($job['post_id'], $job['request_id'], $attachments) as $warning) {
            $this->warn($job, $warning);
            Progress::report($job['state'], Diagnostics::make('post'), Diagnostics::operation($job, 'writer'), 'needs_review', null, ['severity' => 'warning']);
        }
        $this->inspect_draft($job, $attachments);
        if ($job['usage']['usage_incomplete']) {
            $this->warn($job, __('The estimated subtotal covers recorded usage. OpenAI may have billed additional usage for steps without complete measurements.', 'cort-ai-studio'));
        }
        $job['state']['steps']['finish'] = 'completed';
        $this->close($job, $job['state']['warnings'] ? 'partial' : 'complete');
    }

    private function inspect_draft(array &$job, array $attachments): void
    {
        $state = &$job['state'];
        $options = $state['options'];
        $id = $job['post_id'];
        $content = (string) get_post_field('post_content', $id, 'raw');

        if (isset($state['allowed_links'])) {
            $links = Sources::linked_counts($content, $state['allowed_links']);
            if ($options['internal'] && !$links['internal_count']) {
                $this->warn($job, __('No suitable published internal link was used in the article.', 'cort-ai-studio'));
            }
            if ($state['has_research_sources'] && !$links['external_count']) {
                $this->warn($job, __('No verified web citation was found in the saved draft.', 'cort-ai-studio'));
            }
        }

        $keyword = $options['keyword'];
        $usage = ArticleSeo::keyword_usage($content, $keyword);
        if ($usage['words'] < $options['words'][0] * 0.75 || $usage['words'] > $options['words'][1] * 1.25) {
            $this->warn($job, sprintf(
                /* translators: %s: number of saved words. */
                __('The draft has about %s words and may need an editorial length adjustment.', 'cort-ai-studio'),
                number_format_i18n($usage['words'])
            ));
        }
        if ($keyword !== '') {
            $state['keyword_usage'] = $usage;
            if (!ArticleSeo::has_keyword_heading($content, $keyword)) {
                $this->warn($job, __('Review the subheadings. No H2 in the saved draft contains the full focus keyword.', 'cort-ai-studio'));
            }
            if ($attachments && !$this->drafts->has_keyword_image($id, $content, $attachments, $keyword)) {
                $this->warn($job, __('Review the image alt text. Include the focus keyword when it accurately describes the image.', 'cort-ai-studio'));
            }
        }
        if ($options['seo']) {
            $state['seo'] = $this->drafts->stored_seo($id);
            if (Drafts::rank_math_active() && !ArticleSeo::has_power_word($state['seo']['title'], $options['language'])) {
                $this->warn($job, __('Review the saved Rank Math SEO title for a power word in the article language.', 'cort-ai-studio'));
            }
        }
    }

    private function commit(array $job): array|WP_Error
    {
        $updates = $job['state']['history_updates'] ?? [];
        unset($job['state']['history_updates']);
        if (!$this->jobs->store($job, true)) {
            return $this->storage_error();
        }
        Progress::sync($updates);
        $job['lease_until'] = 0;
        return $this->view($job);
    }

    private function checkpoint(array &$job, string $dispatch): void
    {
        $job['state']['dispatch'] = $dispatch;
        if (!$this->jobs->store($job, false)) {
            // Never send a chargeable request if its recovery marker is not durably stored.
            throw new RuntimeException('Could not checkpoint the generation.');
        }
    }

    private function measure_response(array &$job, array $response, bool $research): void
    {
        $state = &$job['state'];
        $usage = Usage::from_response($response, $job['model'], $state['rates'], $research);
        $state['usage_records'] ??= [];
        $id = OpenAI::response_id($response['id'] ?? null);
        if (Usage::record($job['usage'], $state['usage_records'], $usage, $id) && $usage['usage_incomplete']) {
            $this->uncertain($job, max(0.0, (float) ($state['response_quote'] ?? 0) - $usage['estimated_usd']));
        }
    }

    private function response_problem(array &$job, bool $research, WP_Error $error): void
    {
        $this->clear_response($job['state']);
        if ($research && empty($job['state']['options']['require_sources'])) {
            Progress::report($job['state'], $error, Diagnostics::operation($job, 'writer'), 'skipped', null, ['severity' => 'warning']);
            $this->warn($job, sprintf(
                /* translators: %s: explanation of the web research failure. */
                __('Web research was skipped. %s', 'cort-ai-studio'), $error->get_error_message()
            ));
            $job['state']['steps']['research'] = 'skipped';
            $job['state']['phase'] = 'text_start';
        } else {
            Progress::report($job['state'], $error, Diagnostics::operation($job, 'writer'), 'failed');
            $this->fail($job, $error->get_error_message());
        }
    }

    private function submission_problem(array &$job, WP_Error $error, bool $research): void
    {
        $state = &$job['state'];
        $retry = $error->get_error_data()['diagnostic']['retry'] ?? 'intervention';
        if (Retry::schedule($state, $error)) {
            Progress::report($state, $error, Diagnostics::operation($job, 'writer'), 'retry_scheduled');
        } elseif (in_array($retry, ['safe', 'confirm'], true)) {
            $this->pause_step($job, $error, $retry);
        } else {
            $this->response_problem($job, $research, $error);
        }
    }

    private function lost_response(array &$job, bool $research, WP_Error $error): void
    {
        $state = &$job['state'];
        $this->uncertain($job, (float) ($state['response_quote'] ?? 0));
        $this->pause_step($job, $error, 'confirm', ['usage_status' => 'unknown', 'retry' => 'confirm', 'response_id' => $state['response_id']]);
        $this->clear_response($state);
        $state['phase'] = $research ? 'research_start' : 'text_start';
    }

    private function pause_step(array &$job, WP_Error $error, string $mode, array $evidence = []): void
    {
        $state = &$job['state'];
        $report = Progress::report($state, $error, Diagnostics::operation($job, 'writer'), 'pending', null, $evidence);
        $state['failure'] = ['id' => $report['id'], 'mode' => $mode, 'retry_at' => Retry::time($report)];
        $state['paused'] = $report['title'] . '. ' . $report['resolution'];
    }

    private function authorize_recovery(array &$job, string $action, bool $confirmed, string $error_id): bool
    {
        $state = $job['state'];
        if ($action === 'skip') return $error_id === ($state['failure']['id'] ?? null) && $this->skippable($state);
        return Progress::permits($state, $action, $confirmed, $error_id);
    }

    private function skippable(array $state): bool
    {
        $phase = $state['phase'] ?? '';
        return in_array($phase, ['image', 'metadata'], true) || ($phase === 'research_start' && empty($state['options']['require_sources']));
    }

    private function skip_step(array &$job): void
    {
        $state = &$job['state'];
        Progress::mark($state, $state['phase'], 'skipped');
        switch ($state['phase']) {
            case 'image':
                $slot = array_key_first($state['images']);
                $this->image_warning($job, $slot, isset($state['attachments'][$slot])
                    ? __('The image was saved. Visual history needs review.', 'cort-ai-studio')
                    : __('The operation continued without this image.', 'cort-ai-studio'));
                $this->next_image($job, $slot);
                break;
            case 'metadata':
                $this->warn($job, __('The operation continued without verifying the draft metadata. Review the fields in WordPress.', 'cort-ai-studio'));
                $this->metadata($job, true);
                break;
            case 'research_start':
                Progress::mark($state, 'research_wait', 'skipped');
                $this->warn($job, __('The operation continued without external sources.', 'cort-ai-studio'));
                $state['steps']['research'] = 'skipped';
                $state['phase'] = 'text_start';
                $this->clear_response($state);
                break;
        }
    }

    private function clear_response(array &$state): void
    {
        unset($state['response_id'], $state['response_quote'], $state['deadline'], $state['retry_at'], $state['retry_attempt']);
        $state['dispatch'] = '';
    }

    private function over_budget(array $job, float $quote): bool
    {
        $budget = (float) $job['state']['budget'];
        return $budget > 0 && $job['usage']['estimated_usd'] + $job['state']['unconfirmed_reserve'] + $quote > $budget + 0.000001;
    }

    private function uncertain(array &$job, float $quote): void
    {
        $job['usage']['usage_incomplete'] = 1;
        $job['state']['unconfirmed_reserve'] += $quote;
    }

    private function warn(array &$job, string $message): void
    {
        if (!in_array($message, $job['state']['warnings'], true)) {
            $job['state']['warnings'][] = $message;
        }
    }

    private function image_warning(array &$job, string $slot, string $message): void
    {
        $label = match ($slot) {
            'featured' => __('Featured image', 'cort-ai-studio'),
            'content_1' => __('Content image 1', 'cort-ai-studio'),
            default => __('Content image 2', 'cort-ai-studio'),
        };
        $this->warn($job, $label . ' — ' . $message);
    }

    private function fail(array &$job, string $message): void
    {
        $job['state']['steps'][$this->step($job['state']['phase'] ?? 'prepare')] = 'failed';
        $this->warn($job, $message);
        $this->close($job, 'failed');
    }

    private function close(array &$job, string $status): void
    {
        $job['status'] = $status;
        $job['state'] = array_intersect_key($job['state'], array_flip(['phase', 'steps', 'diagnostics', 'history_updates', 'usage_records', 'warnings', 'seo', 'categories', 'tags', 'attachments', 'keyword_usage']));
    }

    private function view(array $job): array
    {
        $state = $job['state'];
        $active = $job['status'] === 'running';
        $phase = $state['phase'] ?? '';
        $slot = array_key_first($state['images'] ?? []);
        $stage = match ($phase) {
            'prepare' => __('Preparing the article and checking internal links…', 'cort-ai-studio'),
            'research_start', 'research_wait' => __('Researching external sources…', 'cort-ai-studio'),
            'text_start', 'text_wait' => __('Generating the article…', 'cort-ai-studio'),
            'save' => __('Saving the WordPress draft…', 'cort-ai-studio'),
            'metadata' => __('Saving draft and SEO metadata…', 'cort-ai-studio'),
            'image' => match ($slot) {
                'featured' => __('Generating the featured image…', 'cort-ai-studio'),
                'content_1' => __('Generating content image 1…', 'cort-ai-studio'),
                default => __('Generating content image 2…', 'cort-ai-studio'),
            },
            'finish' => __('Finishing the draft…', 'cort-ai-studio'),
            default => '',
        };

        $delay = max(0, (int) ($state['retry_at'] ?? 0) - time());
        $busy = $active && $job['lease_until'] > time();
        $failure = $state['failure'] ?? [];
        $mode = $failure['mode'] ?? '';
        $steps = $state['steps'] ?? [];
        if (isset($state['options']) && empty($state['options']['external'])) $steps['research'] = 'skipped';
        $step = $this->step($phase);
        if ($step === 'image' && $active) unset($steps['image']);
        $progress = Progress::steps([
            'prepare' => 'Prepare context', 'research' => 'Web research', 'text' => 'Generate article', 'validate' => 'Validate article',
            'save' => 'Save WordPress draft', 'metadata' => 'Save draft metadata', 'image' => 'Generate and save images', 'finish' => 'Finalize draft',
        ], $step, !empty($state['paused']) ? 'needs_review' : ($active && ($busy || $delay || str_ends_with($phase, '_wait')) ? 'running' : 'pending'), $steps);
        return [
            'id' => $job['id'],
            'status' => $job['status'],
            'stage' => $stage,
            ...($active ? Article::tone_selection($state['options'] ?? [], $state['profile'] ?? []) : []),
            'busy' => $busy,
            'pause' => $state['paused'] ?? '',
            'retry_ms' => max(150, min(10000, $delay * 1000), $busy ? 2500 : 0),
            'can_stop' => $active && $this->can_stop($job),
            'can_resume' => $active && ($mode === '' || $mode === 'resume'),
            'can_retry' => $active && in_array($mode, ['safe', 'confirm'], true),
            'can_skip' => $active && $failure && $this->skippable($state),
            'confirmation_required' => $mode === 'confirm',
            'recovery_id' => $failure['id'] ?? '',
            'retry_available_at' => $failure['retry_at'] ?? null,
            'progress' => $phase === '' ? [] : $progress,
            'diagnostics' => array_values($state['diagnostics'] ?? []),
            'draft_saved' => $job['post_id'] > 0,
            'post' => $job['post_id'] ? $this->drafts->result($job['post_id']) : null,
            'warnings' => $state['warnings'] ?? [],
            'usage' => $job['usage'],
            'keyword_usage' => $state['keyword_usage'] ?? null,
            'seo' => $state['seo'] ?? null,
            'categories' => $state['categories'] ?? [],
            'tags' => $state['tags'] ?? [],
        ];
    }

    private function step(string $phase): string
    {
        return match ($phase) {
            'research_start', 'research_wait' => 'research',
            'text_start', 'text_wait' => 'text',
            default => $phase,
        };
    }

    private function can_stop(array $job): bool
    {
        return empty($job['state']['article']) && ($job['state']['phase'] ?? '') !== 'finish';
    }

    private function allowed(int $id): array|WP_Error
    {
        $job = $this->jobs->find($id);
        return $job && $this->can_access($job) ? $job : $this->error(
            'not_found', __('This generation could not be found.', 'cort-ai-studio'), 404
        );
    }

    private function can_access(array $job): bool
    {
        return $job['user_id'] === get_current_user_id() || current_user_can('manage_options');
    }

    private function active_error(): WP_Error
    {
        return $this->error('active', __('One generation is already active on this site. Resume it in the writer or ask a site administrator to review it.', 'cort-ai-studio'), 409);
    }

    private function storage_error(): WP_Error
    {
        return $this->error('storage', __('WordPress could not record the generation stage. Reload the writer to recover its saved state.', 'cort-ai-studio'), 503);
    }

    private function error(string $code, string $message, int $status): WP_Error
    {
        return new WP_Error('cort_ai_' . $code, $message, ['status' => $status]);
    }
}
