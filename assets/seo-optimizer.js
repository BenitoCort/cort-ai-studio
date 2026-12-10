(() => {
    'use strict';

    const config = window.CortAIStudioSeo;
    const root = document.getElementById('cort-seo');
    if (!root || !config) return;

    const s = config.strings;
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

    const node = (tag, text) => {
        const item = document.createElement(tag);
        if (text !== undefined) item.textContent = text;
        return item;
    };

    function show(name, text) {
        const item = el(name);
        item.textContent = text;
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
            headers: {'X-WP-Nonce': config.nonce, 'Content-Type': 'application/json'},
            body: payload === undefined ? undefined : JSON.stringify(payload),
        });
        const body = await response.json().catch(() => null);
        if (!response.ok || !body) throw new Error(body?.message || s.network);
        return body;
    }

    function lock(value) {
        busy = value;
        el('results').setAttribute('aria-busy', String(busy));
        el('search').disabled = busy;
        el('search-form').querySelector('[type="submit"]').disabled = busy;
        el('post').disabled = busy || el('post').options.length < 2;
        el('previous').disabled = busy;
        el('next').disabled = busy;
        el('model').disabled = busy;
        el('image-filter').disabled = busy;
        seoFields.forEach((field) => {
            el(field).disabled = busy;
            el('apply-' + field).disabled = busy;
        });
        updateActions();
    }

    async function run(message, action) {
        if (busy) return;
        show('error', '');
        show('status', message);
        lock(true);
        try {
            await action();
        } catch (error) {
            show('status', '');
            show('error', error.name === 'TimeoutError' || error.name === 'TypeError' ? s.network : error.message || s.network);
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
        const amounts = [`${s.tokens} · ${counted}`, `${s.cost} · ${money(total.estimated_usd)}`];
        if (estimate !== undefined) amounts.push(`${s.estimate} · ${money(estimate)}`);
        if (total.usage_incomplete) amounts.push(s.partial);
        show('usage', amounts.join('  |  '));
    }

    function checkedImages() {
        if (!analysis) return [];
        return analysis.images.filter((image) => drafts.get(image.id)?.selected);
    }

    function visionImages() {
        return checkedImages().filter((image) => {
            const draft = drafts.get(image.id);
            return image.attachment_id && draft.suggestion?.status === 'needs_vision' &&
                draft.suggestion?.source === 'alt' && draft.model === el('model').value;
        });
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
        seoFields.forEach((field) => {
            const value = el(field).value.trim();
            show('count-' + field, counter(el(field), value, config.limits[field]));
            if (!el('apply-' + field).checked) return;
            if (value && validText(value, config.limits[field])) seo[field] = value;
            else incompleteSeo = true;
        });
        checkedImages().forEach((image) => {
            const draft = drafts.get(image.id);
            const alt = draft.decorative ? '' : draft.alt.trim();
            if (!draft.scope || (!draft.decorative && (!alt || !validText(alt, config.altLimit)))) return;
            images.push({id: image.id, version: image.version, scope: draft.scope, alt, decorative: draft.decorative});
        });
        return {seo, images, incompleteSeo};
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
        const vision = visionImages();
        const current = selections();
        const shared = current.images.some((row) => row.scope === 'attachment');
        const seoCount = Object.keys(current.seo).length;
        el('generate').disabled = busy || active;
        el('generate-images').disabled = busy || active || !selected.length || selected.length > config.altBatch;
        show('selection', `${s.selected} · ${selected.length} / ${config.altBatch}`);
        el('resume').hidden = !active;
        el('resume').disabled = busy;
        el('vision').hidden = !vision.length;
        el('allow-vision').disabled = busy || active;
        el('generate-vision').disabled = busy || active || !vision.length || vision.length > config.visionBatch || !el('allow-vision').checked;
        el('shared').hidden = !shared;
        el('confirm-shared').disabled = busy;
        el('approved').disabled = busy || !seoCount && !current.images.length;
        show('save-summary', `${s.review} · ${s.seoFields} ${seoCount} · ${s.imageChanges} ${current.images.length}`);
        el('save').disabled = busy || current.incompleteSeo || (!seoCount && !current.images.length) || !el('approved').checked ||
            (shared && !el('confirm-shared').checked);

        rowControls.forEach(({image, select, alt, scope, decorative, generate, count}) => {
            const draft = drafts.get(image.id);
            select.disabled = busy || !image.scopes.length;
            if (!alt) return;
            scope.disabled = busy;
            alt.disabled = busy || draft.decorative;
            if (decorative) decorative.disabled = busy || draft.scope !== 'placement';
            generate.disabled = busy || active || !draft.selected;
            count.textContent = counter(alt, draft.decorative ? '' : draft.alt, config.altLimit);
        });
    }

    function imageDraft(image) {
        if (!drafts.has(image.id)) {
            drafts.set(image.id, {selected: false, alt: '', scope: image.scopes.includes('placement') ? 'placement' : '',
                decorative: false, edited: false, suggestion: null, model: ''});
        }
        return drafts.get(image.id);
    }

    function imageCell(image, controls, draft, name) {
        const cell = node('td');
        if (!image.scopes.length) {
            cell.textContent = s.readOnly;
            return cell;
        }
        const altLabel = node('label', s.proposed);
        const alt = node('textarea');
        alt.dir = 'auto';
        alt.rows = 2;
        alt.value = draft.alt;
        alt.setAttribute('aria-label', `${s.proposed} · ${name}`);
        const count = node('p');
        count.id = `cort-seo-alt-count-${image.id}`;
        alt.setAttribute('aria-describedby', count.id);
        alt.addEventListener('input', () => {
            draft.alt = alt.value;
            draft.edited = true;
            resetApproval();
        });
        altLabel.append(alt, count);
        const scopeLabel = node('label', s.scope + ' ');
        const scope = node('select');
        scope.setAttribute('aria-label', `${s.scope} · ${name}`);
        scope.append(new Option(s.choose, ''));
        image.scopes.forEach((item) => scope.append(new Option(s[item], item)));
        scope.value = draft.scope;
        scope.addEventListener('change', () => {
            draft.scope = scope.value;
            if (scope.value !== 'placement') draft.decorative = false;
            renderImages();
            resetApproval();
        });
        scopeLabel.append(scope);
        cell.append(altLabel, scopeLabel);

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
                resetApproval();
            });
            label.append(decorative, document.createTextNode(' ' + s.mark));
            cell.append(label);
        }
        if (draft.scope === 'attachment') cell.append(node('p', image.alt_from_attachment ? s.shared : s.locked + ' ' + s.shared));
        if (draft.suggestion) {
            const result = draft.suggestion;
            let label = result.source === 'vision' ? s.visionSource : s.local;
            if (result.status === 'decorative') label = s.decorativeSuggestion;
            if (result.status === 'needs_vision') label = image.attachment_id && result.source === 'alt' ? s.vision : s.visionReview;
            cell.append(node('p', [label, result.reason].filter(Boolean).join(' · ')));
        }
        const actions = node('div');
        actions.className = 'cort-ai-actions';
        const generate = node('button', s.generate);
        generate.type = 'button';
        generate.className = 'button button-small';
        generate.setAttribute('aria-label', `${s.generate} · ${name}`);
        generate.addEventListener('click', () => generateSuggestions('alt', [image]));
        actions.append(generate);
        cell.append(actions);
        Object.assign(controls, {alt, scope, count, decorative, generate});
        return cell;
    }

    function imageRow(image) {
        const draft = imageDraft(image);
        const name = image.filename || s.imageLabel;
        const row = node('tr');
        row.dataset.image = image.id;
        const selection = node('td');
        const select = node('input');
        select.type = 'checkbox';
        select.checked = draft.selected;
        select.setAttribute('aria-label', `${s.selectImage} · ${name} · ${image.heading || image.location}`);
        select.addEventListener('change', () => {
            draft.selected = select.checked;
            el('allow-vision').checked = false;
            resetApproval();
        });
        selection.append(select);
        const file = node('td');
        const thumbnail = safeUrl(image.thumbnail, safeUrl(analysis.url) || window.location.href);
        if (thumbnail) {
            const img = node('img');
            img.src = thumbnail;
            img.alt = '';
            img.loading = 'lazy';
            img.referrerPolicy = 'no-referrer';
            file.append(img);
        }
        file.append(node('strong', name));
        if (image.attachment_id) file.append(node('p', s.mediaId + ' ' + image.attachment_id));
        const location = node('td');
        location.append(node('p', image.location));
        if (image.heading) location.append(node('strong', image.heading));
        const current = node('td');
        current.append(node('p', image.alt || s.empty));
        if (image.background || image.decorative || image.missing) {
            current.append(node('p', image.background ? s.background : (image.decorative ? s.decorative : s.missing)));
        }
        if (image.attachment_id && !image.alt_from_attachment && image.attachment_alt !== image.alt) {
            current.append(node('p', `${s.libraryAlt} · ${image.attachment_alt || s.empty}`));
        }
        const controls = {image, select};
        row.append(selection, file, location, current, imageCell(image, controls, draft, name));
        rowControls.set(image.id, controls);
        return row;
    }

    function renderImages() {
        if (!analysis) return;
        const all = el('image-filter').value === 'all';
        const images = all ? analysis.images : analysis.images.filter((image) => image.missing);
        rowControls.clear();
        el('images').replaceChildren(...images.map(imageRow));
        el('image-table').hidden = !images.length;
        show('image-empty', images.length ? '' : (all ? s.noImages : s.noneMissing));
        updateActions();
    }

    function showSuggestions(suggestions, model, replaceSeo = false) {
        if (!suggestions || !analysis) return;
        if (suggestions.seo) {
            seoFields.forEach((field) => {
                if (replaceSeo || !el(field).value) el(field).value = suggestions.seo[field];
                el('apply-' + field).checked = false;
            });
            show('intent', suggestions.seo.intent ? `${s.intent} · ${suggestions.seo.intent}` : '');
            show('duplicate', suggestions.seo.duplicate ? s.duplicate : '');
        }
        analysis.images.forEach((image) => {
            const suggestion = suggestions.images[image.id];
            if (!suggestion) return;
            const draft = imageDraft(image);
            draft.suggestion = suggestion;
            draft.model = model;
            if (!draft.edited && !draft.decorative && suggestion.status === 'descriptive') draft.alt = suggestion.alt;
        });
        renderImages();
        resetApproval();
    }

    async function analyze() {
        await run(s.analyzing, async () => {
            const data = await api('posts/' + el('post').value, {model: el('model').value});
            analysis = data.analysis;
            job = data.job;
            drafts.clear();
            seoFields.forEach((field) => {
                el(field).value = '';
                el('apply-' + field).checked = false;
            });
            el('image-filter').value = 'missing';
            el('allow-vision').checked = false;
            show('intent', '');
            show('duplicate', '');
            renderAnalysis();
            showSuggestions(data.suggestions, data.model);
            usage(data.usage, job?.estimate);
            show('status', job ? s.pending : s.analyzed);
        });
    }

    async function follow(data) {
        for (let attempt = 0; attempt <= 32; attempt += 1) {
            const next = data.job;
            usage(data.usage, next.estimate);
            const finished = ['complete', 'failed'].includes(next.phase);
            job = finished ? null : next;
            if (next.phase === 'complete') {
                showSuggestions(data.suggestions, next.model, next.kind === 'seo');
                show('status', next.cached ? s.cached : s.ready);
                return;
            }
            if (next.phase === 'failed') throw new Error(next.error || s.network);
            if (attempt === 32) break;
            await new Promise((resolve) => window.setTimeout(resolve, 2200));
            data = await api(`posts/${analysis.id}/advance`, {}, {job: next.id});
        }
        show('status', s.pending);
    }

    async function generateSuggestions(kind, images = []) {
        if (!analysis) return;
        await run(s.generating, async () => {
            const body = {kind, model: el('model').value, revision: analysis.revision};
            if (kind !== 'seo') body.images = images.map(({id, version}) => ({id, version}));
            if (kind === 'vision') {
                body.allow_vision = el('allow-vision').checked;
                el('allow-vision').checked = false;
            }
            await follow(await api(`posts/${analysis.id}/generate`, {}, body));
        });
    }

    async function resume() {
        if (!analysis || !job) return;
        await run(s.generating, async () => follow(await api(`posts/${analysis.id}/advance`, {}, {job: job.id})));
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
            data.images.forEach(({id}) => drafts.delete(id));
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
            renderAnalysis();
        }
        updateActions();
    });
    el('model').addEventListener('change', () => {
        el('allow-vision').checked = false;
        updateActions();
    });
    el('image-filter').addEventListener('change', () => {
        if (el('image-filter').value === 'missing') {
            checkedImages().filter((image) => !image.missing).forEach((image) => { drafts.get(image.id).selected = false; });
        }
        el('allow-vision').checked = false;
        renderImages();
        resetApproval();
    });
    seoFields.forEach((field) => {
        el(field).addEventListener('input', () => {
            if (field === 'title') show('duplicate', '');
            resetApproval();
        });
        el('apply-' + field).addEventListener('change', resetApproval);
    });
    el('allow-vision').addEventListener('change', updateActions);
    el('approved').addEventListener('change', updateActions);
    el('confirm-shared').addEventListener('change', updateActions);
    el('analyze').addEventListener('click', analyze);
    el('generate').addEventListener('click', () => generateSuggestions('seo'));
    el('generate-images').addEventListener('click', () => generateSuggestions('alt', checkedImages()));
    el('generate-vision').addEventListener('click', () => generateSuggestions('vision', visionImages()));
    el('resume').addEventListener('click', resume);
    el('save').addEventListener('click', save);

    void browse(1, '');
})();
