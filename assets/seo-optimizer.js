(() => {
    'use strict';

    const config = window.CortAIStudioSeo;
    const root = document.getElementById('cort-seo');
    if (!root || !config) return;

    const s = config.strings;
    const diagnostics = window.CortAIStudioDiagnostics;
    const imageTones = {analyzing: 'info', generated: 'success', saved: 'success', review: 'warning', failed: 'danger'};
    const el = (name) => document.getElementById('cort-seo-' + name);
    const seoFields = Object.keys(config.limits);
    const drafts = new Map();
    const rowControls = new Map();
    let analysis = null;
    let job = null;
    let busy = false;
    let listPage = 1;
    let listSearch = '';
    let pageHasMore = false;
    const modelPreference = config.root + ':' + config.imageModelKey;
    const documentPreference = config.root + ':document';
    let confirmation = null;
    let nonce = config.nonce;

    const node = (tag, text) => {
        const item = document.createElement(tag);
        if (text !== undefined) item.textContent = text;
        return item;
    };

    function show(name, text) {
        const item = el(name);
        if (item.textContent !== text) item.textContent = text;
        item.hidden = !text;
    }

    function safeUrl(value, base = window.location.href) {
        if (!value) return '';
        try {
            const url = new URL(value, base);
            return ['http:', 'https:'].includes(url.protocol) ? url.href : '';
        } catch {
            return '';
        }
    }

    function link(name, value) {
        const item = el(name);
        const url = safeUrl(value);
        item.hidden = !url;
        if (url) item.href = url;
    }

    async function api(path, parameters = {}, payload) {
        const url = new URL(config.root);
        if (url.searchParams.has('rest_route')) {
            url.searchParams.set('rest_route', url.searchParams.get('rest_route') + path);
        } else {
            url.pathname += path;
        }
        Object.entries(parameters).forEach(([name, value]) => url.searchParams.set(name, value));
        const response = await fetch(url, {
            method: payload === undefined ? 'GET' : 'POST',
            credentials: 'same-origin',
            signal: AbortSignal.timeout(32000),
            headers: {'X-WP-Nonce': nonce, 'Content-Type': 'application/json'},
            body: payload === undefined ? undefined : JSON.stringify(payload),
        });
        nonce = response.headers.get('X-WP-Nonce') || nonce;
        const body = await response.json().catch(() => null);
        if (!response.ok || !body) {
            const error = new Error(body?.message || s.network);
            error.diagnostic = body?.data?.diagnostic;
            error.httpStatus = response.status;
            error.code = body?.code;
            throw error;
        }
        return body;
    }

    function lock(value) {
        busy = value;
        el('search').disabled = busy;
        el('search-form').querySelector('[type="submit"]').disabled = busy;
        el('post').disabled = busy || el('post').options.length < 2;
        el('previous').disabled = busy;
        el('next').disabled = busy;
        el('model').disabled = busy;
        el('image-model').disabled = busy || Boolean(job);
        el('image-filter').disabled = busy;
        seoFields.forEach((field) => {
            el(field).disabled = busy;
            el('apply-' + field).disabled = busy;
        });
        updateActions();
    }

    async function run(message, action) {
        if (busy) return;
        diagnostics.error(el('error'));
        show('status', message);
        lock(true);
        try {
            await action();
        } catch (error) {
            show('status', '');
            diagnostics.error(el('error'), error.name === 'TimeoutError' || error.name === 'TypeError' ? s.network : error);
        } finally {
            lock(false);
        }
    }

    async function browse(page, search) {
        await run(s.searching, async () => {
            const data = await api('posts', {page, search});
            const choice = el('post');
            const selected = choice.selectedOptions[0];
            choice.replaceChildren(new Option(data.items.length ? s.select : s.noPosts, ''));
            data.items.forEach((post) => {
                choice.add(new Option(`${post.title || s.untitled} · ${post.type} · ${post.status} (#${post.id})`, post.id));
            });
            if (selected?.value && !Array.from(choice.options).some((option) => option.value === selected.value)) {
                choice.add(new Option(selected.text, selected.value));
            }
            if (selected?.value) choice.value = selected.value;
            listPage = data.page;
            listSearch = search;
            pageHasMore = data.more;
            el('previous').hidden = listPage < 2;
            el('next').hidden = !pageHasMore;
            show('status', '');
        });
    }

    function renderAnalysis() {
        el('results').hidden = !analysis;
        if (!analysis) return;
        show('document', analysis.title || s.untitled);
        show('document-details', [s[analysis.editor], analysis.slug || '#' + analysis.id].filter(Boolean).join(' · '));
        link('edit', analysis.edit_url);
        link('elementor', analysis.elementor_url);
        link('preview', analysis.preview_url);
        ['url', 'slug', 'excerpt'].forEach((key) => show(key, analysis[key] || s.empty));
        show('keyword', analysis.seo.keyword || s.empty);
        el('headings').replaceChildren(...analysis.headings.map((heading) => node('li', `H${heading.level} · ${heading.text}`)));
        el('headings').hidden = !analysis.headings.length;
        el('notices').replaceChildren(...analysis.notices.map((notice) => node('li', notice)));
        el('notices').hidden = !analysis.notices.length;
        const provider = s[analysis.seo.provider === 'local' ? 'localProvider' : analysis.seo.provider];
        show('provider', [provider, analysis.seo.both_active ? s.both : ''].filter(Boolean).join(' · '));
        seoFields.forEach((name) => show('current-' + name, analysis.seo[name] || s.empty));
        renderImages();
    }

    function money(value) {
        return '$' + Number(value || 0).toFixed(6);
    }

    function usage(total, estimate) {
        const IntlNumber = new Intl.NumberFormat();
        const counted = [IntlNumber.format(total.input_tokens), IntlNumber.format(total.output_tokens)].join(' + ');
        const amounts = [[total.usage_incomplete ? 'Recorded tokens' : s.tokens, counted], [total.usage_incomplete ? 'Estimated subtotal' : s.cost, money(total.estimated_usd)]];
        if (estimate !== undefined) amounts.push([s.estimate, money(estimate)]);
        const list = el('usage');
        list.replaceChildren(...amounts.map(([label, amount]) => {
            const card = node('div');
            card.className = 'cort-ai-card cort-ai-stat-card';
            const metric = node('dd', amount);
            metric.className = 'cort-ai-stat-value';
            card.append(node('dt', label), metric);
            return card;
        }));
        list.hidden = false;
        show('usage-note', total.usage_incomplete ? 'Unknown usage may add charges beyond the recorded subtotal.' : '');
    }

    function filteredImages() {
        if (!analysis) return [];
        return el('image-filter').value === 'all' ? analysis.images : analysis.images.filter((image) => image.missing);
    }

    function checkedImages() {
        return filteredImages().filter((image) => image.scopes.length && drafts.get(image.id)?.selected);
    }

    function bulkImages() {
        const all = el('image-filter').value === 'all';
        return filteredImages().filter((image) => image.scopes.length &&
            (all || (!image.alt && !image.decorative && !drafts.get(image.id)?.decorative)));
    }

    function failedImages() {
        return filteredImages().filter((image) => drafts.get(image.id)?.state === 'failed');
    }

    function changeSelection(select) {
        (select ? bulkImages() : checkedImages()).forEach((image) => { imageDraft(image).selected = select; });
        updateActions();
    }

    function replacementNeeded(image, draft) {
        if (!draft.scope) return false;
        const existing = draft.scope === 'attachment' ? image.attachment_alt : image.alt;
        return Boolean(existing && existing !== (draft.decorative ? '' : draft.alt.trim()));
    }

    function validText(value, limit) {
        return !/[\r\n\t]/.test(value) && Array.from(value).length <= limit;
    }

    function counter(item, text, limit) {
        const value = text.trim();
        item.setAttribute('aria-invalid', String(!validText(value, limit)));
        return `${Array.from(value).length} / ${limit} ${s.characters}`;
    }

    function selections() {
        const seo = {};
        const images = [];
        let incompleteSeo = false;
        let incompleteImage = false;
        let shared = false;
        seoFields.forEach((field) => {
            const value = el(field).value.trim();
            show('count-' + field, counter(el(field), value, config.limits[field]));
            if (!el('apply-' + field).checked) return;
            if (value && validText(value, config.limits[field])) seo[field] = value;
            else incompleteSeo = true;
        });
        analysis.images.forEach((image) => {
            const draft = drafts.get(image.id);
            if (!draft?.apply) return;
            const alt = draft.decorative ? '' : draft.alt.trim();
            shared ||= draft.scope === 'attachment';
            if (!image.scopes.includes(draft.scope) || (!draft.decorative && (!alt || !validText(alt, config.altLimit))) ||
                (replacementNeeded(image, draft) && !draft.replace)) {
                incompleteImage = true;
                return;
            }
            images.push({id: image.id, version: image.version, scope: draft.scope, alt, decorative: draft.decorative, replace_existing: draft.replace});
        });
        return {seo, images, incompleteSeo, incompleteImage, shared};
    }

    function resetApproval() {
        el('approved').checked = false;
        el('confirm-shared').checked = false;
        show('save-result', '');
        updateActions();
    }

    function updateActions() {
        const active = Boolean(job);
        const post = el('post').value;
        el('analyze').disabled = busy || !post;
        if (!analysis) return;
        const selected = checkedImages();
        const bulk = bulkImages();
        const bulkSelected = bulk.filter((image) => drafts.get(image.id)?.selected).length;
        const failed = failedImages();
        const current = selections();
        const seoCount = Object.keys(current.seo).length;
        el('generate').disabled = busy || active;
        el('image-model').disabled = busy || active;
        el('select-all').disabled = busy || !bulk.length;
        el('select-all').checked = Boolean(bulk.length && bulkSelected === bulk.length);
        el('select-all').indeterminate = selected.length > 0 && (bulkSelected < bulk.length || !bulk.length);
        el('deselect-all').disabled = busy || !selected.length;
        el('generate-images').disabled = busy || active || !selected.length;
        el('retry-images').hidden = !failed.length;
        el('retry-images').disabled = busy || active || !failed.length;
        show('selection', s.selected + ' · ' + selected.length);
        el('resume').hidden = !job?.can_resume;
        el('resume').disabled = busy;
        el('cancel').hidden = !job?.can_cancel;
        el('cancel').disabled = busy;
        diagnostics.actions(el('recovery'), job, busy, recover);
        diagnostics.actions(el('confirm-retry'), confirmation && {can_retry: true, confirmation_required: true, recovery_id: 'new-request'}, busy,
            (_, confirmed) => submitSuggestions(confirmation, confirmed));
        el('shared').hidden = !current.shared;
        el('confirm-shared').disabled = busy;
        el('approved').disabled = busy || !seoCount && !current.images.length;
        show('save-summary', `${s.review} · ${s.seoFields} ${seoCount} · ${s.imageChanges} ${current.images.length}`);
        show('image-save-help', current.incompleteImage ? s.completeAlt : '');
        el('save').disabled = busy || active || current.incompleteSeo || current.incompleteImage || (!seoCount && !current.images.length) ||
            !el('approved').checked || (current.shared && !el('confirm-shared').checked);

        rowControls.forEach(({image, name, select, alt, scope, decorative, generate, count, state, reason, apply, replace, shared}) => {
            const draft = drafts.get(image.id);
            select.disabled = busy || !image.scopes.length;
            select.checked = draft.selected;
            if (!alt) return;
            scope.disabled = busy;
            alt.disabled = busy || draft.decorative;
            if (decorative) decorative.disabled = busy || draft.scope !== 'placement';
            apply.disabled = busy;
            apply.checked = draft.apply;
            replace.hidden = !replacementNeeded(image, draft);
            const authorization = replace.querySelector('input');
            authorization.disabled = busy || replace.hidden;
            authorization.checked = draft.replace;
            shared.hidden = draft.scope !== 'attachment';
            const label = draft.state === 'failed' ? s.retry : s.generate;
            generate.disabled = busy || active;
            generate.textContent = label;
            generate.setAttribute('aria-label', label + ' · ' + name);
            state.dataset.state = draft.state;
            state.dataset.tone = imageTones[draft.state] || 'neutral';
            state.textContent = s['image' + draft.state[0].toUpperCase() + draft.state.slice(1)];
            reason.textContent = draft.reason;
            reason.hidden = !draft.reason;
            count.textContent = counter(alt, draft.decorative ? '' : draft.alt, config.altLimit);
        });
    }

    function imageDraft(image) {
        if (!drafts.has(image.id)) {
            drafts.set(image.id, {selected: false, alt: '', scope: image.scopes.includes('placement') ? 'placement' : '',
                decorative: false, edited: false, apply: false, replace: false, state: 'pending', reason: ''});
        }
        return drafts.get(image.id);
    }

    function imageCell(image, controls, draft, name) {
        const cell = node('td');
        cell.className = 'cort-seo-image-editor';
        if (!image.scopes.length) {
            cell.textContent = s.readOnly;
            return cell;
        }
        const state = node('p');
        state.className = 'cort-seo-image-state cort-ai-pill cort-ai-pill--state';
        const reason = node('p');
        cell.append(state, reason);
        const altLabel = node('label', s.proposed);
        altLabel.className = 'cort-ai-field';
        const alt = node('textarea');
        alt.dir = 'auto';
        alt.rows = 2;
        alt.value = draft.alt;
        alt.setAttribute('aria-label', `${s.proposed} · ${name}`);
        const count = node('p');
        count.className = 'cort-ai-field-count';
        count.id = `cort-seo-alt-count-${image.id}`;
        alt.setAttribute('aria-describedby', count.id);
        alt.addEventListener('input', () => {
            draft.alt = alt.value;
            draft.edited = true;
            draft.replace = false;
            resetApproval();
        });
        altLabel.append(alt, count);
        const scopeLabel = node('label', s.scope + ' ');
        scopeLabel.className = 'cort-ai-field';
        const scope = node('select');
        scope.setAttribute('aria-label', `${s.scope} · ${name}`);
        scope.append(new Option(s.choose, ''));
        image.scopes.forEach((item) => scope.append(new Option(s[item], item)));
        scope.value = draft.scope;
        scope.addEventListener('change', () => {
            draft.scope = scope.value;
            draft.replace = false;
            if (scope.value !== 'placement') draft.decorative = false;
            if (decorative) decorative.checked = draft.decorative;
            resetApproval();
        });
        scopeLabel.append(scope);
        cell.append(altLabel, scopeLabel);

        const options = node('div');
        options.className = 'cort-seo-image-options';
        let decorative = null;
        if (image.scopes.includes('placement')) {
            const label = node('label');
            decorative = node('input');
            decorative.type = 'checkbox';
            decorative.checked = draft.decorative;
            decorative.setAttribute('aria-label', `${s.mark} · ${name}`);
            decorative.addEventListener('change', () => {
                draft.decorative = decorative.checked;
                draft.edited = true;
                draft.replace = false;
                resetApproval();
            });
            label.append(decorative, document.createTextNode(' ' + s.mark));
            options.append(label);
        }
        const shared = node('p', image.alt_from_attachment ? s.shared : s.locked + ' ' + s.shared);
        shared.className = 'cort-ai-notice';
        shared.dataset.tone = 'warning';
        cell.append(shared);
        const replace = node('label');
        const authorization = node('input');
        authorization.type = 'checkbox';
        authorization.addEventListener('change', () => {
            draft.replace = authorization.checked;
            resetApproval();
        });
        replace.append(authorization, document.createTextNode(' ' + s.replaceAlt));
        const applyLabel = node('label');
        const apply = node('input');
        apply.type = 'checkbox';
        apply.setAttribute('aria-label', s.applyImage + ' · ' + name);
        apply.addEventListener('change', () => {
            draft.apply = apply.checked;
            resetApproval();
        });
        applyLabel.append(apply, document.createTextNode(' ' + s.applyImage));
        options.append(replace, applyLabel);
        const generate = node('button', s.generate);
        generate.type = 'button';
        generate.className = 'button button-small';
        generate.setAttribute('aria-label', `${s.generate} · ${name}`);
        generate.setAttribute('aria-describedby', 'cort-seo-image-disclosure');
        generate.addEventListener('click', () => generateSuggestions('alt', [image]));
        options.append(generate);
        cell.append(options);
        Object.assign(controls, {name, alt, scope, count, decorative, generate, state, reason, apply, replace, shared});
        return cell;
    }

    function imageRow(image) {
        const draft = imageDraft(image);
        const name = image.filename || s.imageLabel;
        const row = node('tr');
        row.dataset.image = image.id;
        row.setAttribute('role', 'row');
        const selection = node('td');
        selection.className = 'cort-seo-image-select';
        const select = node('input');
        select.type = 'checkbox';
        select.checked = draft.selected;
        select.setAttribute('aria-label', `${s.selectImage} · ${name} · ${image.heading || image.location}`);
        select.addEventListener('change', () => {
            draft.selected = select.checked;
            updateActions();
        });
        selection.append(select);
        const file = node('td');
        file.className = 'cort-seo-image-file';
        const media = node('div');
        media.className = 'cort-seo-image-media';
        const thumbnail = safeUrl(image.thumbnail, safeUrl(analysis.url) || window.location.href);
        if (thumbnail) {
            const img = node('img');
            img.src = thumbnail;
            img.alt = '';
            img.loading = 'lazy';
            img.referrerPolicy = 'no-referrer';
            media.append(img);
        }
        const info = node('div');
        info.append(node('strong', name));
        if (image.attachment_id) info.append(node('p', s.mediaId + ' ' + image.attachment_id));
        media.append(info);
        file.append(media);
        const location = node('td');
        location.className = 'cort-seo-image-location';
        const where = node('span', s.location);
        where.className = 'cort-seo-cell-label';
        location.append(where);
        location.append(node('p', image.location));
        if (image.heading) location.append(node('strong', image.heading));
        const current = node('td');
        current.className = 'cort-seo-image-current';
        const currentLabel = node('span', s.current);
        currentLabel.className = 'cort-seo-cell-label';
        current.append(currentLabel);
        current.append(node('p', image.alt || s.empty));
        if (image.background || image.decorative || image.missing) {
            const kind = node('span', image.background ? s.background : (image.decorative ? s.decorative : s.missing));
            kind.className = 'cort-ai-pill';
            kind.dataset.tone = image.missing ? 'warning' : 'neutral';
            current.append(kind);
        }
        if (image.attachment_id && !image.alt_from_attachment && image.attachment_alt !== image.alt) {
            current.append(node('p', `${s.libraryAlt} · ${image.attachment_alt || s.empty}`));
        }
        const controls = {image, select};
        const cells = [selection, file, location, current, imageCell(image, controls, draft, name)];
        cells.forEach((cell) => cell.setAttribute('role', 'cell'));
        row.append(...cells);
        rowControls.set(image.id, controls);
        return row;
    }

    function renderImages() {
        if (!analysis) return;
        const all = el('image-filter').value === 'all';
        const images = filteredImages();
        rowControls.clear();
        el('images').replaceChildren(...images.map(imageRow));
        el('image-table').hidden = !images.length;
        show('image-empty', images.length ? '' : (all ? s.noImages : s.noneMissing));
        updateActions();
    }

    function showSuggestions(suggestions, replaceSeo = false) {
        if (!suggestions || !analysis) return;
        if (suggestions.seo) {
            seoFields.forEach((field) => {
                if (replaceSeo || !el(field).value) el(field).value = suggestions.seo[field];
                el('apply-' + field).checked = false;
            });
            show('intent', suggestions.seo.intent ? `${s.intent} · ${suggestions.seo.intent}` : '');
            show('duplicate', suggestions.seo.duplicate ? s.duplicate : '');
        }
        imageResults(suggestions.images);
        resetApproval();
    }

    function imageResults(results) {
        analysis.images.forEach((image) => {
            const result = results?.[image.id];
            if (!result || !image.scopes.length) return;
            const draft = imageDraft(image);
            draft.state = result.status === 'descriptive' ? 'generated' : (result.status === 'failed' ? 'failed' : 'review');
            draft.reason = result.status === 'decorative' ? [s.decorativeSuggestion, result.reason].filter(Boolean).join(' · ') : result.reason;
            if (!draft.edited && !draft.decorative && result.status === 'descriptive' && draft.alt !== result.alt) {
                draft.alt = result.alt;
                draft.replace = false;
                const alt = rowControls.get(image.id)?.alt;
                if (alt) alt.value = draft.alt;
            }
        });
    }

    function format(message, ...values) {
        return message.replace(/%(\d+)\$d/g, (_, index) => String(values[Number(index) - 1]));
    }

    function imageProgress(next) {
        const results = next.image_results;
        const finished = Object.values(results);
        const failed = finished.filter((result) => result.status === 'failed').length;
        const remaining = next.ids.length - finished.length;
        const targets = next.targets.filter((id) => !results[id]);
        if (next.revision === analysis.revision) {
            imageResults(results);
            for (const id of next.ids) {
                if (results[id]) continue;
                const draft = drafts.get(id);
                if (!draft) continue;
                draft.state = targets.includes(id) ? 'analyzing' : 'pending';
                draft.reason = '';
            }
        }
        const first = finished.length + 1;
        const step = targets.length > 1 ? format(s.analyzingImages, first, first + targets.length - 1, next.ids.length)
            : format(s.analyzingImage, first, next.ids.length);
        const counts = format(s.imageProgress, finished.length - failed, failed, remaining);
        show('image-progress', targets.length ? step + ' ' + counts : counts);
        const meter = el('image-meter');
        meter.max = next.ids.length || 1;
        meter.value = finished.length;
        meter.hidden = !next.ids.length;
        updateActions();
    }

    async function analyze(post = el('post').value) {
        await run(s.analyzing, async () => {
            const data = await api('posts/' + post, {model: el('model').value, image_model: el('image-model').value});
            analysis = data.analysis;
            job = data.job;
            confirmation = null;
            const select = el('post');
            if (!Array.from(select.options).some((option) => option.value === String(analysis.id))) select.add(new Option(analysis.title, analysis.id));
            select.value = String(analysis.id);
            try { sessionStorage.setItem(documentPreference, select.value); } catch {}
            diagnostics.progress(el('steps'), job?.progress);
            diagnostics.render(el('diagnostics'), data.diagnostics);
            drafts.clear();
            seoFields.forEach((field) => {
                el(field).value = '';
                el('apply-' + field).checked = false;
            });
            el('image-filter').value = 'missing';
            show('image-progress', '');
            el('image-meter').hidden = true;
            show('intent', '');
            show('duplicate', '');
            renderAnalysis();
            showSuggestions(data.suggestions);
            if (job?.image_results) imageProgress(job);
            usage(data.usage, job?.estimate);
            show('status', job ? job.paused || s.pending : s.analyzed);
        });
    }

    async function follow(data) {
        const deadline = Date.now() + 480000;
        while (true) {
            const next = data.job;
            usage(data.usage, next.estimate);
            const finished = ['complete', 'failed', 'cancelled'].includes(next.phase);
            job = finished ? null : next;
            diagnostics.progress(el('steps'), next.progress);
            diagnostics.render(el('diagnostics'), next.diagnostics);
            if (next.image_results) imageProgress(next);
            if (next.phase === 'complete') {
                if (next.image_results && next.revision !== analysis.revision) {
                    throw new Error(s.generationChanged);
                }
                showSuggestions(data.suggestions, next.kind === 'seo');
                show('status', next.image_results ? '' : (next.cached ? s.cached : s.ready));
                return;
            }
            if (next.phase === 'failed' || next.phase === 'cancelled' || next.phase === 'paused') {
                show('status', next.phase === 'cancelled' ? next.error || 'Operation cancelled.' : (next.diagnostics?.length ? '' : next.error || next.paused));
                return;
            }
            if (Date.now() >= deadline) break;
            await new Promise((resolve) => window.setTimeout(resolve, next.retry_ms || 2200));
            data = await api(`posts/${analysis.id}/advance`, {}, {job: next.id});
        }
        show('status', s.pending);
    }

    async function generateSuggestions(kind, images = []) {
        if (!analysis || job) return;
        const body = {kind, revision: analysis.revision, model: el(kind === 'seo' ? 'model' : 'image-model').value};
        if (kind !== 'seo') {
            body.images = images.map(({id, version}) => ({id, version}));
            resetApproval();
        }
        await submitSuggestions(body);
    }

    async function submitSuggestions(body, confirmed = false) {
        if (!analysis || job || !body) return;
        await run(s.generating, async () => {
            try {
                const data = await api(`posts/${analysis.id}/generate`, {}, {...body, confirm_uncertain: confirmed});
                confirmation = null;
                await follow(data);
            } catch (error) {
                if (error.code === 'cort_ai_seo_confirm_retry') confirmation = body;
                throw error;
            }
        });
    }

    async function recover(action, confirmed = false) {
        if (!analysis || !job) return;
        const body = {job: job.id, action: action === 'resume' && !job.paused ? '' : action, confirmed, diagnostic_id: job.recovery_id};
        await run(action === 'cancel' ? 'Cancelling operation…' : s.generating, async () => follow(await api(`posts/${analysis.id}/advance`, {}, body)));
    }

    async function save() {
        const changes = selections();
        await run(s.saving, async () => {
            const data = await api(`posts/${analysis.id}/save`, {}, {
                revision: analysis.revision, approved: el('approved').checked, confirm_shared: el('confirm-shared').checked,
                images: changes.images, seo: changes.seo,
            });
            analysis = data.analysis;
            Object.keys(data.seo).forEach((field) => { el('apply-' + field).checked = false; });
            data.images.forEach(({id}) => {
                const draft = drafts.get(id);
                if (!draft) return;
                Object.assign(draft, {selected: false, apply: false, replace: false, state: 'saved', reason: ''});
            });
            renderAnalysis();
            resetApproval();
            if (data.duplicate) show('duplicate', s.duplicate);
            const message = data.backup ? `${s.saved} ${s.backup} ${data.backup}` : s.unchanged;
            show('status', '');
            show('save-result', message);
            el('save-result').focus();
        });
    }

    el('search-form').addEventListener('submit', (event) => {
        event.preventDefault();
        void browse(1, el('search').value.trim());
    });
    el('previous').addEventListener('click', () => void browse(listPage - 1, listSearch));
    el('next').addEventListener('click', () => { if (pageHasMore) void browse(listPage + 1, listSearch); });
    el('post').addEventListener('change', () => {
        if (analysis && String(analysis.id) !== el('post').value) {
            analysis = null;
            job = null;
            confirmation = null;
            renderAnalysis();
        }
        updateActions();
    });
    el('image-model').addEventListener('change', () => {
        try { window.localStorage.setItem(modelPreference, el('image-model').value); } catch {}
    });
    el('image-filter').addEventListener('change', () => {
        if (el('image-filter').value === 'missing') {
            analysis.images.filter((image) => !image.missing && drafts.has(image.id)).forEach((image) => { drafts.get(image.id).selected = false; });
        }
        renderImages();
    });
    seoFields.forEach((field) => {
        el(field).addEventListener('input', () => {
            if (field === 'title') show('duplicate', '');
            resetApproval();
        });
        el('apply-' + field).addEventListener('change', resetApproval);
    });
    el('select-all').addEventListener('change', () => changeSelection(el('select-all').checked));
    el('deselect-all').addEventListener('click', () => changeSelection(false));
    el('approved').addEventListener('change', updateActions);
    el('confirm-shared').addEventListener('change', updateActions);
    el('analyze').addEventListener('click', () => analyze());
    el('generate').addEventListener('click', () => generateSuggestions('seo'));
    el('generate-images').addEventListener('click', () => generateSuggestions('alt', checkedImages()));
    el('retry-images').addEventListener('click', () => generateSuggestions('alt', failedImages()));
    el('resume').addEventListener('click', () => recover('resume'));
    el('cancel').addEventListener('click', () => recover('cancel'));
    el('save').addEventListener('click', save);

    try {
        const preferred = window.localStorage.getItem(modelPreference);
        if (Array.from(el('image-model').options).some((option) => option.value === preferred)) el('image-model').value = preferred;
    } catch {}
    void browse(1, '').then(() => {
        try {
            const saved = sessionStorage.getItem(documentPreference);
            if (/^[1-9]\d*$/.test(saved || '')) return analyze(saved);
        } catch {}
    });
})();
