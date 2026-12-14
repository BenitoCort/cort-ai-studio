import assert from 'node:assert/strict';
import {pathToFileURL} from 'node:url';

const base = new URL(process.env.CORT_AI_TEST_HTTP || 'http://invalid.test');
assert.ok(['127.0.0.1', 'localhost', '[::1]'].includes(base.hostname), 'Use the isolated loopback test server.');
const fixture = JSON.parse(process.env.CORT_AI_TEST_SEO_FIXTURE || '{}');
assert.ok(fixture.bulk && process.env.CORT_AI_TEST_PLAYWRIGHT && process.env.CORT_AI_TEST_CHROME,
    'Set the isolated SEO fixture, Playwright and Chrome paths.');
const {chromium} = await import(pathToFileURL(process.env.CORT_AI_TEST_PLAYWRIGHT).href);
const browser = await chromium.launch({headless: true, executablePath: process.env.CORT_AI_TEST_CHROME});
const page = await browser.newPage({viewport: {width: 1440, height: 950}});
const errors = [];
const requests = [];
page.on('pageerror', (error) => errors.push(error.message));
page.on('request', (request) => {
    const url = new URL(request.url());
    const path = url.searchParams.get('rest_route') || url.pathname;
    if (request.method() === 'POST' && path.endsWith('/generate')) requests.push(request.postDataJSON());
});

try {
    await page.goto(new URL('/__cort_test_session', base).href);
    await page.goto(new URL('/wp-admin/admin.php?page=cort-ai-studio-seo-optimizer', base).href);
    const control = (name) => page.locator('#cort-seo-' + name);
    await control('search').fill('Vision queue of twenty');
    await page.getByRole('button', {name: 'Search', exact: true}).click();
    await page.waitForFunction((id) => Array.from(document.querySelector('#cort-seo-post').options).some((option) => option.value === id), String(fixture.bulk));
    await control('post').selectOption(String(fixture.bulk));
    await control('analyze').click();
    const rows = control('images').locator('tr');
    await rows.nth(19).waitFor();
    assert.equal(await rows.count(), 20);
    assert.equal(await control('image-model').inputValue(), 'gpt-6-luna');

    const first = rows.first();
    const firstId = await first.getAttribute('data-image');
    await first.getByRole('checkbox', {name: /^Select image/}).check();
    assert.equal(await control('select-all').evaluate((input) => input.indeterminate), true);
    await control('select-all').click();
    assert.match(await control('selection').textContent(), /20$/);
    await control('deselect-all').click();
    assert.equal(await first.getByRole('checkbox', {name: /^Select image/}).isChecked(), false);
    assert.match(await control('selection').textContent(), /0$/);
    assert.equal(requests.length, 0);

    await first.getByRole('button', {name: /^Generate/}).click();
    await first.locator('[data-state="generated"]').waitFor();
    assert.equal((await first.getByRole('textbox').inputValue()).trim(), 'Workshop team reviewing printed prototypes');
    assert.deepEqual(requests[0].images.map(({id}) => id), [firstId]);
    const preview = await control('preview').getAttribute('href');
    const publicBefore = await page.request.get(preview);
    assert.ok(!(await publicBefore.text()).includes('alt="Workshop team reviewing printed prototypes"'));

    await control('select-all').check();
    await control('generate-images').click();
    await page.getByText('19 completed · 1 failed · 0 pending', {exact: true}).waitFor({timeout: 90000});
    assert.equal(await control('generate-images').isEnabled(), true);
    assert.equal(requests[1].images.length, 20);
    assert.equal(await control('images').locator('[data-state="generated"]').count(), 19);
    assert.equal(await control('image-meter').isVisible(), true);
    assert.deepEqual(await control('image-meter').evaluate((meter) => [meter.value, meter.max]), [20, 20]);
    const failed = rows.filter({has: page.locator('[data-state="failed"]')});
    assert.equal(await failed.count(), 1);
    const failedId = await failed.getAttribute('data-image');
    assert.match(await failed.textContent(), /rate limit/i);
    assert.equal(await failed.getByRole('textbox').inputValue(), '');

    await control('image-model').selectOption('gpt-6.1-terra');
    assert.equal(await control('model').inputValue(), 'gpt-6-luna');
    await control('retry-images').click();
    await page.getByText('1 completed · 0 failed · 0 pending', {exact: true}).waitFor();
    assert.deepEqual(requests[2].images.map(({id}) => id), [failedId]);
    assert.equal(requests[2].model, 'gpt-6.1-terra');
    assert.equal(await control('images').locator('[data-state="generated"]').count(), 20);

    const alt = 'Reviewed equipment on the workshop table';
    await first.getByRole('textbox').fill(alt);
    await first.getByRole('checkbox', {name: /^Apply this alt text/}).check();
    assert.equal(await control('save').isEnabled(), false);
    await control('approved').check();
    await control('save').click();
    await control('save-result').waitFor();
    assert.equal(await rows.count(), 19);
    await control('image-filter').selectOption('all');
    const saved = rows.filter({has: page.locator('[data-state="saved"]')});
    assert.equal(await saved.getAttribute('data-image'), firstId);
    assert.equal(await rows.count(), 22);
    const publicAfter = await page.request.get(preview);
    const html = await publicAfter.text();
    assert.ok(html.includes('alt="' + alt + '"') && html.includes('alt="Existing left alone"'));
    assert.equal(requests.length, 3);

    await page.setViewportSize({width: 390, height: 844});
    assert.ok(await control('image-table').isVisible());
    assert.equal(await rows.first().evaluate((row) => getComputedStyle(row).display), 'grid');
    assert.ok(await rows.first().getByRole('combobox', {name: /^Save scope/}).isVisible());
    assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1), 'Image Manager causes horizontal page overflow.');
    assert.deepEqual(errors, []);
    console.log('PASS browser selection, standalone and twenty-image generation, per-row failure, retry, visual model independence and approved save');
} finally {
    await browser.close();
}
