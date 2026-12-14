import assert from 'node:assert/strict';

const base = new URL(process.env.CORT_AI_TEST_HTTP || 'http://invalid.test');
assert.ok(['127.0.0.1', 'localhost', '[::1]'].includes(base.hostname), 'Use the disposable loopback test server.');
const fixture = JSON.parse(process.env.CORT_AI_TEST_SEO_FIXTURE || '{}');
assert.ok(fixture.gutenberg && fixture.flex && fixture.classic && fixture.blog, 'Run the isolated SEO fixture first.');

const login = await fetch(new URL('/__cort_test_session', base), {redirect: 'manual'});
assert.equal(login.status, 302);
const cookie = login.headers.getSetCookie().map((entry) => entry.split(';')[0]).join('; ');
assert.ok(cookie.includes('wordpress_logged_in_'));

async function read(path, authenticated = false) {
    const url = new URL(path, base);
    assert.equal(url.origin, base.origin, 'The fixture must use loopback URLs.');
    const response = await fetch(url, {headers: authenticated ? {Cookie: cookie} : {}});
    assert.equal(response.status, 200, url.toString());
    return response.text();
}

const admin = await read('/wp-admin/admin.php?page=cort-ai-studio-seo-optimizer', true);
assert.ok(admin.includes('seo-optimizer.js') && admin.includes('id="cort-seo-generate-images"'));
assert.ok(['image-model', 'select-all', 'deselect-all', 'image-progress'].every((id) => admin.includes('id="cort-seo-' + id + '"')));
assert.ok(!admin.includes('sk-cort-ai-isolated-test-key'));
const menu = admin.slice(admin.indexOf('id="toplevel_page_cort-ai-studio"'));
const names = ['Dashboard', 'AI Blog Writer', 'AI Page Builder', 'AI SEO Optimizer', 'Coming Soon', 'Settings'];
const positions = names.map((name) => menu.indexOf('>' + name + '</a>'));
assert.ok(positions.every((index, i) => index !== -1 && (!i || index > positions[i - 1])), String(positions));
const config = JSON.parse(admin.match(/window\.CortAIStudioSeo = (\{.*?\});/s)?.[1] || '{}');
assert.ok(config.root && config.nonce, 'REST configuration was not loaded.');

async function request(path, body, nonce = true) {
    const url = new URL(config.root);
    assert.equal(url.origin, base.origin);
    if (url.searchParams.has('rest_route')) url.searchParams.set('rest_route', url.searchParams.get('rest_route') + path);
    else url.pathname += path;
    const response = await fetch(url, {
        method: body ? 'POST' : 'GET',
        headers: {Cookie: cookie, ...(nonce ? {'X-WP-Nonce': config.nonce} : {}), 'Content-Type': 'application/json'},
        ...(body ? {body: JSON.stringify(body)} : {}),
    });
    return {status: response.status, data: await response.json()};
}

const root = 'posts/' + fixture.gutenberg;
assert.equal((await request(root, null, false)).status, 403);
const current = await request(root);
assert.equal(current.status, 200);
assert.equal(current.data.image_model, 'gpt-6-luna');
assert.equal(current.data.analysis.seo.provider, fixture.provider);
assert.equal(current.data.analysis.seo.title, fixture.title);
assert.equal(current.data.analysis.seo.description, fixture.description);
assert.ok(current.data.analysis.images.some((image) => image.alt === fixture.gutenberg_alt));
const wordpressEditor = await read(current.data.analysis.edit_url, true);
assert.ok(wordpressEditor.includes('SEO 135 Gutenberg'));
assert.ok(!wordpressEditor.includes('sk-cort-ai-isolated-test-key'));

const head = (html) => html.match(/<head[^>]*>([\s\S]*?)<\/head>/i)?.[1] || '';
const tags = (html) => Array.from(html.matchAll(/<img\b[^>]*>/gi), ([img]) => img);
const includesAlt = (html, alt) => tags(html).some((img) => img.includes(`alt="${alt}"`));
const wp = await read(current.data.analysis.preview_url);
if (fixture.provider === 'local') {
    assert.ok(!head(wp).includes(fixture.description) && !head(wp).includes('<title>' + fixture.title + '</title>'));
} else {
    assert.ok(head(wp).includes('<title>' + fixture.title + '</title>'), 'Approved title missing from native SEO head.');
    const descriptions = head(wp).match(/<meta\s+[^>]*name=["']description["'][^>]*>/gi) || [];
    assert.equal(descriptions.length, 1, String(descriptions));
    assert.ok(descriptions[0].includes(fixture.description), 'Approved description missing from native SEO head.');
}
assert.ok(includesAlt(wp, fixture.gutenberg_alt) && includesAlt(wp, 'Existing in-page alternative'));
assert.ok(tags(wp).some((img) => /image-99/.test(img) && img.includes('alt=""')));

for (const [kind, expected] of [['flex', fixture.flex_alt], ['classic', fixture.classic_alt]]) {
    const view = await request('posts/' + fixture[kind]);
    assert.equal(view.status, 200);
    assert.equal(view.data.analysis.editor, 'elementor');
    assert.ok(view.data.analysis.elementor_url);
    const page = await read(view.data.analysis.preview_url);
    assert.ok(includesAlt(page, expected), `Page-specific alt missing from Elementor ${kind} frontend.`);
    const again = await read(view.data.analysis.preview_url);
    assert.ok(includesAlt(again, expected), `Page-specific alt missing after Elementor ${kind} cache.`);
}

const blog = await request('posts/' + fixture.blog);
assert.equal(blog.data.analysis.type, 'post');
assert.ok(includesAlt(await read(blog.data.analysis.preview_url), 'Independent blog alternative'));
const manual = await request(root + '/save', {seo: {title: 'Unapproved'}, revision: current.data.analysis.revision});
assert.equal(manual.status, 400);
assert.equal(manual.data.code, 'cort_ai_seo_approval');
console.log(`PASS ${fixture.provider} menu, editor, SEO head, unchanged shared uses and Gutenberg / Elementor alt HTML`);
