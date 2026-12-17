(() => {
    'use strict';

    const config = window.CortAIStudioAdmin;
    if (!config) {
        return;
    }
    const labels = config.strings;
    const diagnostics = window.CortAIStudioDiagnostics;
    let nonce = config.nonce;

    function endpoint(path) {
        const url = new URL(config.root, window.location.href);
        if (url.searchParams.has('rest_route')) {
            const route = url.searchParams.get('rest_route').replace(/\/$/, '');
            url.searchParams.set('rest_route', route + '/' + path);
        } else {
            url.pathname = url.pathname.replace(/\/$/, '') + '/' + path;
        }
        return url;
    }

    async function request(path, method = 'GET', payload) {
        const options = {
            method,
            credentials: 'same-origin',
            cache: 'no-store',
            signal: AbortSignal.timeout(path.endsWith('/advance') ? 135000 : 30000),
            headers: {'Accept': 'application/json', 'X-WP-Nonce': nonce},
        };
        if (payload !== undefined) {
            options.headers['Content-Type'] = 'application/json';
            options.body = JSON.stringify(payload);
        }

        let response;
        try {
            response = await fetch(endpoint(path), options);
        } catch {
            const error = new Error(labels.network);
            error.retryable = true;
            throw error;
        }
        nonce = response.headers.get('X-WP-Nonce') || nonce;
        const result = await response.json().catch(() => null);
        if (!response.ok || !result) {
            const expired = ['rest_cookie_invalid_nonce', 'cort_ai_nonce'].includes(result?.code);
            const error = new Error(expired ? labels.session : result?.message || labels.network);
            error.retryable = response.status >= 500 || (response.ok && !result);
            error.code = result?.code;
            error.diagnostic = result?.data?.diagnostic;
            error.httpStatus = response.status;
            error.checks = result?.data?.checks;
            throw error;
        }
        return result;
    }

    const model = document.getElementById('cort-model');
    const effort = document.getElementById('cort-effort');
    model?.addEventListener('change', () => {
        const previous = effort.value;
        const levels = config.efforts[model.value];
        effort.replaceChildren(...Object.entries(levels).map(([value, label]) => new Option(label, value)));
        effort.value = levels[previous] ? previous : 'medium';
    });

    function initTonePicker(group) {
        const inputs = Array.from(group.querySelectorAll('input[type="checkbox"]'));
        const names = new Map(inputs.map((input) => [input.value, input.labels[0].querySelector('[data-tone-label]').textContent]));
        const defaults = JSON.parse(group.dataset.toneDefaults);
        const count = group.querySelector('[data-tone-count]');
        const voice = group.querySelector('[data-tone-voice]');
        const fallback = group.dataset.toneFallback;

        function update(inherited = defaults) {
            const selected = inputs.filter((input) => input.checked).map((input) => names.get(input.value));
            const countLabel = selected.length === 1 ? count.dataset.toneSingular : count.dataset.tonePlural;
            const inheritedVoice = inherited.map((tone) => names.get(tone)).filter(Boolean).join(' + ');
            count.textContent = countLabel.replace('%d', selected.length);
            voice.textContent = selected.join(' + ') || (fallback && inheritedVoice ? fallback.replace('%s', inheritedVoice) : group.dataset.toneEmpty);
        }

        function set(selection, inherited) {
            for (const input of inputs) input.checked = selection.includes(input.value);
            update(inherited);
        }

        group.addEventListener('change', () => update());
        group.querySelector('[data-tone-clear]').addEventListener('click', () => set([]));
        group.querySelector('[data-tone-restore]').addEventListener('click', () => set(defaults));
        group.querySelector('[data-tone-actions]').hidden = false;
        update();
        return {set, update};
    }

    const toneGroup = document.querySelector('[data-writing-tones]');
    const tonePicker = toneGroup && initTonePicker(toneGroup);

    const settings = document.querySelector('[data-cort-ai-settings]');
    if (settings) {
        const button = settings.querySelector('[data-test]');
        const status = settings.querySelector('[data-connection]');
        const checks = settings.querySelector('[data-connection-checks]');
        const alerts = settings.querySelector('[data-connection-errors]');
        const checked = (value, yes, no) => value === true ? yes : value === false ? no : 'Unverified';
        function showChecks(data) {
            checks.replaceChildren();
            checks.hidden = !data;
            if (!data) return;
            const rows = [
                ['API key', checked(data.key_configured, 'Configured', 'Missing')],
                ['OpenAI endpoint', checked(data.endpoint_reached, 'Reached', 'Unreachable')],
                ['OpenAI authentication', checked(data.authenticated, 'Verified', 'Rejected')],
                ['Request round trip', Number.isFinite(data.openai_elapsed_ms) ? `${data.openai_elapsed_ms} ms` : 'Unavailable'],
                ['WordPress REST API', 'Responded to this authenticated request'],
                ['PHP version', data.php_version], ['PHP execution limit', data.php_execution_seconds === 0 ? 'Unlimited' : data.php_execution_seconds == null ? 'Unavailable' : `${data.php_execution_seconds} seconds`],
                ['PHP memory limit', data.php_memory_limit === '-1' ? 'Unlimited' : (data.php_memory_limit ?? 'Unavailable')],
                ['PHP cURL', checked(data.curl_available, 'Available', 'Unavailable')],
                ['SSL', checked(data.ssl_error, 'Certificate verification error observed', 'Verified for this request')],
                ['WordPress outbound policy', checked(data.wordpress_outbound_restricted, 'Outbound restrictions configured', 'Outbound restrictions disabled in WordPress')],
                ['Hosting restrictions', 'Proxy limits and generation requests require separate verification.'],
            ];
            const modelStatuses = {verified: 'Model lookup verified', listed: 'Listed for this API key', not_listed: 'Missing from this key’s model catalog', unverified: 'Unverified'};
            for (const [id, item] of Object.entries(data.model_catalog ?? {})) rows.push([item.label || id, modelStatuses[item.status]]);
            for (const [label, value] of rows) checks.append(make('dt', label), make('dd', value));
        }
        button.addEventListener('click', async () => {
            button.disabled = true;
            status.dataset.state = 'ready';
            status.textContent = labels.testing;
            showChecks(null);
            diagnostics.render(alerts);
            try {
                const result = await request('connection', 'POST');
                status.dataset.state = result.ok ? 'ok' : 'error';
                status.textContent = result.message;
                showChecks(result.checks);
                diagnostics.render(alerts, result.diagnostics);
            } catch (error) {
                status.dataset.state = 'error';
                status.textContent = error.message;
                showChecks(error.checks);
                diagnostics.error(alerts, error);
            } finally {
                button.disabled = false;
            }
        });
    }

    const history = document.querySelector('[data-error-history]');
    if (history) {
        const find = (name) => history.querySelector(`[data-${name}]`);
        const status = find('history-status');
        const list = find('history-list');
        const module = find('module');
        const category = find('category');
        let records;
        function filter() {
            const matching = records.entries.filter((entry) => (!module.value || entry.module === module.value) && (!category.value || entry.category === category.value));
            status.textContent = matching.length ? `${matching.length} ${matching.length === 1 ? 'report' : 'reports'}` : 'No matching reports.';
            list.replaceChildren(...matching.map((report) => {
                const card = make('article', '', 'cort-ai-inset cort-ai-history-entry');
                const when = new Date(report.timestamp).toLocaleString();
                card.append(make('strong', report.title), make('p', [when, records.modules[report.module], records.categories[report.category], report.code,
                    report.model, diagnostics.states[report.recovery] || report.recovery].filter(Boolean).join(' · ')), diagnostics.details(report, 'View Details'));
                return card;
            }));
            find('history-clear').disabled = records.entries.length === 0;
        }
        async function load() {
            status.textContent = 'Loading reports…';
            try {
                records = await request('diagnostics');
                for (const [select, items] of [[module, records.modules], [category, records.categories]]) {
                    const selected = select.value;
                    select.replaceChildren(new Option('All', ''), ...Object.entries(items).map(([value, label]) => new Option(label, value)));
                    select.value = Object.hasOwn(items, selected) ? selected : '';
                }
                find('history-filters').hidden = false;
                filter();
            } catch (error) {
                status.textContent = error.message;
            }
        }
        history.addEventListener('toggle', () => { if (history.open && !records) load(); });
        find('history-refresh').addEventListener('click', load);
        module.addEventListener('change', filter);
        category.addEventListener('change', filter);
        find('history-clear').addEventListener('click', () => { find('history-confirm').hidden = false; });
        find('history-keep').addEventListener('click', () => { find('history-confirm').hidden = true; });
        find('history-remove').addEventListener('click', async () => {
            const remove = find('history-remove');
            remove.disabled = true;
            try {
                await request('diagnostics/clear', 'POST', {approved: true});
                find('history-confirm').hidden = true;
                await load();
            } catch (error) {
                status.textContent = error.message;
            } finally {
                remove.disabled = false;
            }
        });
    }

    const writer = document.querySelector('[data-cort-ai-writer]');
    if (!writer) {
        return;
    }

    const form = writer.querySelector('[data-writer-form]');
    const fields = form.elements;
    const generate = form.querySelector('[data-generate]');
    const run = writer.querySelector('[data-run]');
    const stage = run.querySelector('[data-stage]');
    const spinner = run.querySelector('[data-spinner]');
    const progress = run.querySelector('[data-progress]');
    const resume = run.querySelector('[data-resume]');
    const stop = run.querySelector('[data-stop]');
    const runMessage = run.querySelector('[data-run-message]');
    const errorNotice = run.querySelector('[data-error]');
    const resultPanel = run.querySelector('[data-result]');
    let job = null;
    let toneJob = null;
    let requestId = null;
    let submitting = true;
    let stopping = false;
    let loop = null;

    const number = new Intl.NumberFormat(document.documentElement.lang || 'en');
    const usd = new Intl.NumberFormat(document.documentElement.lang || 'en', {
        style: 'currency', currency: 'USD', minimumFractionDigits: 4, maximumFractionDigits: 6,
    });
    const wait = (ms) => new Promise((resolve) => window.setTimeout(resolve, ms));

    function updateFields() {
        form.querySelector('[data-require-sources]').hidden = !fields.external.checked;
        const custom = fields.namedItem('length').value === 'custom';
        const content = fields.namedItem('content_images').checked;
        const imagesEnabled = fields.namedItem('featured').checked || (content && Number(fields.namedItem('image_count').value) > 0);
        form.querySelector('[data-custom-field]').hidden = !custom;
        fields.namedItem('custom_words').required = custom;
        form.querySelector('[data-count-field]').hidden = !content;
        form.querySelector('[data-image-fields]').hidden = !imagesEnabled;
    }

    form.addEventListener('change', updateFields);
    updateFields();

    function make(tag, value = '', className = '') {
        const node = document.createElement(tag);
        node.textContent = value;
        if (className) {
            node.className = className;
        }
        return node;
    }

    function newRequestId() {
        const bytes = crypto.getRandomValues(new Uint8Array(16));
        bytes[6] = (bytes[6] & 15) | 64;
        bytes[8] = (bytes[8] & 63) | 128;
        const hex = Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('');
        return [hex.slice(0, 8), hex.slice(8, 12), hex.slice(12, 16), hex.slice(16, 20), hex.slice(20)].join('-');
    }

    function choices() {
        const values = new FormData(form);
        const data = Object.fromEntries(values);
        data.tones = values.getAll('tones');
        for (const option of ['seo', 'internal', 'external', 'require_sources', 'featured', 'content_images']) {
            data[option] = Object.hasOwn(data, option);
        }
        return {...data, request_id: requestId};
    }

    function lockForm() {
        const active = job?.status === 'running';
        if (active && toneJob !== job.id) {
            tonePicker.set(job.tones ?? [], job.default_tones);
        } else if (!active && toneJob !== null) {
            tonePicker.update();
        }
        toneGroup.disabled = active;
        toneJob = active ? job.id : null;
        generate.disabled = submitting || stopping || active || form.dataset.configured !== 'yes';
        resume.hidden = !active || !job.can_resume || Boolean(loop) || stopping;
        resume.disabled = submitting || Boolean(job?.busy);
        stop.hidden = !active || !job.can_stop;
        stop.disabled = stopping || (!loop && Boolean(job?.busy));
        if (active) {
            stop.textContent = job.draft_saved ? labels.skip_images : labels.cancel;
        }
    }

    function showError(message) {
        run.hidden = false;
        diagnostics.error(errorNotice, message);
    }

    function setMessage(value) {
        runMessage.hidden = !value;
        runMessage.textContent = value;
    }

    function showStage(text, tone, working = false) {
        stage.textContent = text;
        stage.dataset.tone = tone;
        spinner.hidden = !working;
        progress.hidden = !working;
    }

    function postLink(url, label, primary) {
        const link = make('a', label, primary ? 'button button-primary' : 'button');
        const parsed = new URL(url, window.location.href);
        if (!['http:', 'https:'].includes(parsed.protocol)) {
            return null;
        }
        link.href = parsed.href;
        if (!primary) {
            link.target = '_blank';
            link.rel = 'noopener noreferrer';
        }
        return link;
    }

    function addDetails(items, metrics = false) {
        const list = make('dl', '', metrics ? 'cort-ai-result-details cort-ai-result-stats' : 'cort-ai-result-details');
        items.forEach(([label, value, icon]) => {
            const group = make('div', '', metrics ? 'cort-ai-card cort-ai-stat-card' : '');
            const title = make('dt', label);
            if (icon) {
                const glyph = make('span', '', 'cort-ai-icon dashicons dashicons-' + icon);
                glyph.setAttribute('aria-hidden', 'true');
                title.prepend(glyph);
            }
            group.append(title, make('dd', value, metrics ? 'cort-ai-stat-value' : ''));
            list.append(group);
        });
        resultPanel.append(list);
    }

    function drawResult() {
        resultPanel.replaceChildren();
        if (job.post) {
            const article = make('div', '', 'cort-ai-inset cort-ai-draft-result');
            article.append(make('h3', job.post.title), make('p', labels.draft_with_status + ' · ' + job.post.status));
            const links = make('div', '', 'cort-ai-actions cort-ai-post-links');
            if (job.post.edit_url) {
                const edit = postLink(job.post.edit_url, labels.edit, true);
                if (edit) links.append(edit);
            }
            if (job.post.preview_url) {
                const preview = postLink(job.post.preview_url, labels.preview, false);
                if (preview) links.append(preview);
            }
            article.append(links);
            resultPanel.append(article);
        } else if (job.draft_saved) {
            resultPanel.append(make('p', labels.draft_unavailable));
        }

        const usage = job.usage;
        const uncertain = Boolean(usage.usage_incomplete);
        addDetails([
            [uncertain ? 'Recorded input tokens' : labels.tokens_in, number.format(usage.input_tokens), 'performance'],
            [uncertain ? 'Recorded output tokens' : labels.tokens_out, number.format(usage.output_tokens), 'performance'],
            [labels.images, number.format(usage.images), 'images-alt2'],
            [labels.web, number.format(usage.web_calls), 'admin-site'],
            [uncertain ? 'Estimated subtotal (USD)' : labels.cost, usd.format(usage.estimated_usd), 'money-alt'],
        ], true);

        if (usage.usage_incomplete) {
            const note = make('p', 'Unknown usage may add charges beyond the recorded subtotal.', 'cort-ai-notice');
            note.dataset.tone = 'warning';
            resultPanel.append(note);
        }
        if (job.warnings.length) {
            const list = make('ul', '', 'cort-ai-warnings');
            job.warnings.forEach((warning) => list.append(make('li', warning)));
            resultPanel.append(list);
        }

        if (job.post) {
            const editorial = [];
            if (job.seo?.title) editorial.push([labels.seo_title, job.seo.title]);
            if (job.seo?.description) editorial.push([labels.seo_description, job.seo.description]);
            if (job.keyword_usage) {
                const density = new Intl.NumberFormat(undefined, {style: 'percent', maximumFractionDigits: 2});
                const {matches, words} = job.keyword_usage;
                editorial.push([labels.keyword_density, density.format(job.keyword_usage.density / 100)
                    + ' (' + number.format(matches) + ' / ' + number.format(words) + ')']);
            }
            if (job.categories.length) editorial.push([labels.category_suggestions, job.categories.join(', ')]);
            if (job.tags.length) editorial.push([labels.tag_suggestions, job.tags.join(', ')]);
            if (editorial.length) addDetails(editorial);
        }
        resultPanel.hidden = false;
    }

    function draw() {
        lockForm();
        if (!job) {
            return;
        }
        run.hidden = false;
        const active = job.status === 'running';
        diagnostics.progress(run.querySelector('[data-steps]'), job.progress);
        diagnostics.render(run.querySelector('[data-diagnostics]'), job.diagnostics);
        diagnostics.actions(run.querySelector('[data-recovery]'), job, submitting || stopping || Boolean(loop) || job.busy, recover);
        const tone = {running: 'info', complete: 'success', partial: 'warning', failed: 'danger'};
        showStage(active ? job.stage : (labels[job.status] || labels.failed), tone[job.status] || 'neutral', active && Boolean(loop));
        if (active) {
            if (job.post && job.pause) drawResult();
            else resultPanel.hidden = true;
            setMessage((job.pause && !job.diagnostics?.length ? job.pause : '') || (job.draft_saved ? labels.draft_saved : '') || (!loop && !job.pause ? labels.resume_available : ''));
        } else {
            setMessage('');
            drawResult();
        }
    }

    async function drive() {
        let retries = 0;
        while (!stopping && job?.status === 'running') {
            await wait(job.retry_ms || 150);
            if (stopping) {
                break;
            }
            try {
                job = await request('jobs/' + job.id + '/advance', 'POST');
                retries = 0;
                showError('');
                draw();
                if (job.pause) {
                    break;
                }
            } catch (error) {
                if (!error.retryable || retries >= 3) {
                    showError(error);
                    break;
                }
                setMessage(labels.retrying);
                retries++;
                await wait(retries * 2300);
            }
        }
    }

    function begin() {
        if (loop || !job || job.status !== 'running' || job.pause) {
            return;
        }
        showError('');
        loop = drive().finally(() => {
            loop = null;
            draw();
        });
        draw();
    }

    async function recover(action, confirmed = false) {
        if (!job || submitting || stopping || loop) return;
        if (!job.pause && action === 'resume') { begin(); return; }
        const previous = job.recovery_id;
        submitting = true;
        showError('');
        draw();
        try {
            job = await request(`jobs/${job.id}/advance`, 'POST', {action, confirmed, diagnostic_id: previous});
        } catch (error) {
            showError(error);
        } finally {
            submitting = false;
            draw();
        }
        if (!job.pause) begin();
    }

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (generate.disabled) {
            return;
        }
        submitting = true;
        lockForm();
        run.hidden = false;
        resultPanel.hidden = true;
        showError('');
        setMessage('');
        showStage(labels.request, 'info', true);
        run.scrollIntoView({block: 'nearest'});
        try {
            requestId ||= newRequestId();
            job = await request('jobs', 'POST', choices());
            requestId = null;
            draw();
            if (!job.pause) begin();
        } catch (error) {
            showStage(labels.failed, 'danger');
            showError(error);
            if (!error.retryable) requestId = null;
        } finally {
            submitting = false;
            draw();
        }
    });

    resume.addEventListener('click', () => recover('resume'));
    stop.addEventListener('click', async () => {
        stopping = true;
        lockForm();
        setMessage(labels.stop_wait);
        try {
            if (loop) await loop;
            job = await request('jobs/' + job.id + '/stop', 'POST');
            showError('');
        } catch (error) {
            showError(error);
        } finally {
            stopping = false;
            draw();
        }
    });

    lockForm();
    request('jobs/current').then((current) => {
        job = current.job;
        draw();
    }).catch((error) => {
        showStage(labels.failed, 'danger');
        showError(error);
    }).finally(() => {
        submitting = false;
        lockForm();
    });
})();
