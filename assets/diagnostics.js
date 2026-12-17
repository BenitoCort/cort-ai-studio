(() => {
    'use strict';

    const cache = new WeakMap();
    const tones = {
        info: ['info', 'info-outline', 'Information'], warning: ['warning', 'warning', 'Warning'],
        error: ['danger', 'dismiss', 'Error'], critical: ['critical', 'shield-alt', 'Critical error'],
        success: ['success', 'yes-alt', 'Successful recovery'],
    };
    const states = {
        pending: 'Pending', running: 'Running', completed: 'Completed', failed: 'Failed',
        skipped: 'Skipped', cancelled: 'Cancelled', needs_review: 'Needs review', recovered: 'Recovered',
        retry_scheduled: 'Retry scheduled',
    };
    const stages = {
        prepare: 'Prepare context', research_start: 'Start web research', research_wait: 'Retrieve web research',
        text_start: 'Start article generation', text_wait: 'Retrieve article', validate: 'Validate output',
        save: 'Save WordPress draft', metadata: 'Save metadata', image: 'Generate or save image', finish: 'Finalize draft',
        design_submit: 'Plan visual direction', submit: 'Generate page proposal', poll: 'Retrieve page proposal',
        prepare_preview: 'Create preview draft', images: 'Generate or save images', save_preview: 'Validate and save preview',
        apply: 'Apply proposal', restore: 'Restore backup', cancel: 'Cancel operation', seo_generation: 'Generate SEO suggestions',
        image_analysis: 'Analyze images', test_connection: 'Test connection', list_models: 'Check available models', rest_request: 'WordPress REST request',
    };
    const moduleNames = {writer: 'AI Blog Writer', page_builder: 'AI Page Builder', seo_optimizer: 'AI SEO Optimizer', settings: 'Settings'};
    const categories = {openai: 'OpenAI API', connection: 'Connection', hosting: 'Hosting and environment', generation: 'Generation', wordpress: 'WordPress'};
    const usageStates = {measured: 'Measured usage', unknown: 'Unknown usage', not_applicable: 'No generation usage expected', pending: 'Usage pending'};
    const retryStates = {safe: 'May be retried', confirm: 'Requires confirmation', intervention: 'Requires review'};

    function node(tag, text, className) {
        const element = document.createElement(tag);
        if (text !== undefined) element.textContent = text;
        if (className) element.className = className;
        return element;
    }

    function details(report, title = 'Technical Details') {
        const section = node('details', undefined, 'cort-ai-diagnostic-details');
        section.append(node('summary', title));
        const list = node('dl', undefined, 'cort-ai-diagnostic-fields');
        const fields = [
            ['Diagnostic ID', report.id], ['Category', categories[report.category]], ['Error code', report.code],
            ['Technical message', report.message], ['Module', moduleNames[report.module]], ['Operation ID', report.operation_id],
            ['Stage', stages[report.stage] ?? report.stage], ['Recovery', states[report.recovery] ?? report.recovery],
            ['HTTP status', report.http_status], ['WordPress code', report.wordpress_code], ['PHP exception', report.exception],
            ['Transport cURL number', report.curl_error], ['OpenAI error code', report.provider_code],
            ['OpenAI request ID', report.request_id], ['Client request ID', report.client_request_id], ['OpenAI response ID', report.response_id],
            ['Parameter', report.parameter], ['Incomplete response reason', report.incomplete_reason],
            ['Model', report.model], ['Reasoning', report.reasoning], ['Timestamp (UTC)', report.timestamp],
            ['Elapsed (ms)', report.elapsed_ms], ['Configured HTTP timeout (s)', report.timeout_seconds],
            ['Retry after (s)', report.retry_after], ['Retry availability', retryStates[report.retry]], ['Usage', usageStates[report.usage_status]],
            ['Suggested resolution', report.resolution],
        ].filter(([, value]) => value !== null && value !== undefined && value !== '');
        fields.forEach(([label, value]) => list.append(node('dt', label), node('dd', String(value))));
        const copy = node('button', 'Copy Diagnostics', 'button');
        copy.type = 'button';
        const status = node('span', '', 'cort-ai-copy-status');
        status.setAttribute('role', 'status');
        copy.addEventListener('click', async () => {
            const text = fields.map(([label, value]) => `${label}: ${value}`).join('\n');
            try {
                await navigator.clipboard.writeText(text);
                status.textContent = 'Copied';
            } catch {
                const printable = node('textarea', undefined, 'cort-ai-diagnostic-copy');
                printable.readOnly = true;
                printable.value = text;
                printable.setAttribute('aria-label', 'Diagnostics report');
                section.querySelector('textarea')?.remove();
                section.append(printable);
                printable.select();
                status.textContent = 'Select and copy the report.';
            }
        });
        section.append(list, copy, status);
        return section;
    }

    function notice(report) {
        const recovered = report.recovery === 'recovered';
        const severity = recovered ? 'success' : report.recovery === 'retry_scheduled' ? 'info' : report.severity;
        const [tone, icon, label] = tones[severity] || tones.error;
        const card = node('article', undefined, 'cort-ai-notice cort-ai-diagnostic');
        card.dataset.tone = tone;
        const title = node('div', undefined, 'cort-ai-diagnostic-heading');
        const glyph = node('span', '', `dashicons dashicons-${icon}`);
        glyph.setAttribute('aria-hidden', 'true');
        title.append(glyph, node('strong', recovered ? 'Step recovered' : (report.title || label)));
        card.append(title);
        const metadata = [label, stages[report.stage], states[report.recovery]].filter(Boolean);
        const status = node('p', metadata.join(' · '), 'cort-ai-diagnostic-state');
        card.append(status);
        if (recovered) card.append(node('p', `Processing continued after: ${report.title}.`));
        else {
            if (report.description) card.append(node('p', report.description));
            if (report.resolution) card.append(node('p', report.resolution));
            if (report.usage_status === 'unknown') card.append(node('p', 'OpenAI may have processed this request. The recorded usage is a subtotal.'));
            if (report.retry === 'confirm') card.append(node('p', 'A new submission can incur an additional charge.'));
            if (report.retry_after > 0) card.append(node('p', `The server asked WordPress to wait ${report.retry_after} seconds before retrying.`));
            if (window.CortAIDiagnosticsSettings && (report.category === 'connection' || report.category === 'openai')) {
                const link = node('a', 'Check API connection');
                link.href = window.CortAIDiagnosticsSettings;
                card.append(link);
            }
        }
        if (report.id || report.http_status) card.append(details(report));
        return card;
    }

    function render(container, reports = []) {
        if (!container) return;
        const key = JSON.stringify(reports);
        if (cache.get(container) === key) return;
        cache.set(container, key);
        container.hidden = reports.length === 0;
        container.replaceChildren(...reports.slice().reverse().map(notice));
    }

    function error(container, value) {
        const fallback = typeof value === 'string' ? value : value?.message;
        const report = value?.diagnostic;
        render(container, report ? [report.category === 'wordpress' && report.code === 'rest' && fallback ? {...report, description: fallback} : report]
            : fallback ? [{title: 'Request interrupted', description: fallback, http_status: value?.httpStatus}] : []);
    }

    function progress(container, steps = []) {
        if (!container) return;
        const key = JSON.stringify(steps);
        if (cache.get(container) === key) return;
        cache.set(container, key);
        container.hidden = steps.length === 0;
        container.replaceChildren(...steps.map(({label, status}) => {
            const row = node('li');
            const badge = node('span', states[status] || status, 'cort-ai-pill');
            badge.dataset.tone = {running: 'info', completed: 'success', failed: 'danger', needs_review: 'warning'}[status] || 'neutral';
            row.append(node('span', label), badge);
            return row;
        }));
    }

    function actions(container, state, busy, action) {
        if (!container) return;
        const key = JSON.stringify([state?.recovery_id, state?.can_retry, state?.can_skip, state?.confirmation_required, busy]);
        if (cache.get(container) === key) return;
        cache.set(container, key);
        container.replaceChildren();
        container.hidden = !state || !(state.can_retry || state.can_skip);
        if (container.hidden) return;
        const controls = node('div', undefined, 'cort-ai-actions');
        if (state.can_retry) {
            const retry = node('button', 'Retry Failed Step', 'button button-primary');
            retry.type = 'button';
            let confirmed = false;
            const available = (state.retry_available_at || 0) * 1000;
            const update = () => {
                retry.disabled = busy || available > Date.now() || (state.confirmation_required && !confirmed);
            };
            if (state.confirmation_required) {
                const label = node('label', undefined, 'cort-ai-checkbox');
                const input = node('input');
                input.type = 'checkbox';
                input.disabled = busy;
                input.addEventListener('change', () => { confirmed = input.checked; update(); });
                label.append(input, document.createTextNode(' I understand that submitting again may incur an additional OpenAI charge.'));
                container.append(label);
            }
            retry.addEventListener('click', () => action('retry', confirmed));
            update();
            if (available > Date.now()) window.setTimeout(update, Math.min(2147483647, available - Date.now() + 50));
            controls.append(retry);
        }
        if (state.can_skip) {
            const skip = node('button', 'Skip Failed Step and Continue', 'button');
            skip.type = 'button';
            skip.disabled = busy;
            skip.addEventListener('click', () => action('skip', false));
            controls.append(skip);
        }
        if (state.retry_available_at * 1000 > Date.now()) {
            container.append(node('p', `Retry available at ${new Date(state.retry_available_at * 1000).toLocaleTimeString()}.`, 'description'));
        }
        container.append(controls);
    }

    window.CortAIStudioDiagnostics = {details, error, progress, render, actions, states, usageStates};
})();
