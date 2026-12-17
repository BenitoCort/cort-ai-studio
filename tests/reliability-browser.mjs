import assert from 'node:assert/strict';
import {pathToFileURL} from 'node:url';

const base = new URL(process.env.CORT_AI_TEST_HTTP || 'http://invalid.test');
assert.ok(['127.0.0.1', 'localhost', '[::1]'].includes(base.hostname), 'Use the disposable loopback test server.');
assert.ok(process.env.CORT_AI_TEST_PLAYWRIGHT && process.env.CORT_AI_TEST_CHROME, 'Set isolated Playwright and Chromium paths.');
const {chromium} = await import(pathToFileURL(process.env.CORT_AI_TEST_PLAYWRIGHT));
const browser = await chromium.launch({executablePath: process.env.CORT_AI_TEST_CHROME, headless: true});
const context = await browser.newContext({viewport: {width: 400, height: 900}, permissions: ['clipboard-read', 'clipboard-write']});
const page = await context.newPage();
page.setDefaultTimeout(35000);

function admin(screen) {
    return new URL('/wp-admin/admin.php?page=cort-ai-studio-' + screen, base).href;
}

try {
    await page.goto(new URL('/__cort_test_session', base).href);
    await page.goto(admin('settings'));
    const defaultPicker = page.getByRole('group', {name: 'Default writing tones for AI Blog Writer'});
    await defaultPicker.getByRole('button', {name: 'Clear selection'}).click();
    await defaultPicker.getByText('Professional', {exact: true}).click();
    await defaultPicker.getByText('Informative', {exact: true}).click();
    assert.equal((await defaultPicker.locator('[data-tone-count]').textContent()).trim(), '2 tones selected');
    await page.getByRole('button', {name: 'Save settings'}).click();
    await page.getByText('Settings saved.', {exact: true}).waitFor();
    await defaultPicker.getByRole('button', {name: 'Clear selection'}).click();
    await defaultPicker.getByRole('button', {name: 'Restore saved tones'}).click();
    assert.equal(await defaultPicker.getByRole('checkbox', {checked: true}).count(), 2);

    await page.goto(admin('writer'));
    const picker = page.getByRole('group', {name: 'Writing tones', exact: true});
    const voice = picker.locator('[data-tone-voice]');
    const count = picker.locator('[data-tone-count]');
    assert.equal(await picker.getByRole('checkbox').count(), 14);
    assert.equal((await voice.textContent()).trim(), 'Professional + Informative (default)');
    const professional = picker.getByRole('checkbox', {name: 'Professional'});
    const informative = picker.getByRole('checkbox', {name: 'Informative'});
    await professional.focus();
    await page.keyboard.press('Space');
    assert.equal((await count.textContent()).trim(), '1 tone selected');
    await page.keyboard.press('Tab');
    assert.equal(await informative.evaluate((input) => input === document.activeElement &&
        getComputedStyle(input.nextElementSibling).outlineStyle === 'solid'), true, 'Keyboard focus is not visible on the next chip.');
    await page.keyboard.press('Space');
    assert.equal((await voice.textContent()).trim(), 'Professional + Informative');
    await page.keyboard.press('Space');
    assert.equal(await informative.isChecked(), false, 'Keyboard did not remove an individual tone.');
    await picker.getByRole('button', {name: 'Clear selection'}).click();
    assert.equal((await count.textContent()).trim(), '0 tones selected');
    assert.equal((await voice.textContent()).trim(), 'Professional + Informative (default)');
    await picker.getByRole('button', {name: 'Restore defaults'}).click();
    await picker.getByText('Conversational', {exact: true}).click();
    assert.equal((await count.textContent()).trim(), '3 tones selected');
    assert.equal((await voice.textContent()).trim(), 'Professional + Informative + Conversational');
    for (const width of [320, 400, 1280]) {
        await page.setViewportSize({width, height: 900});
        assert.ok(await picker.evaluate((element) => element.scrollWidth <= element.clientWidth + 1), `Tone chips overflow at ${width}px.`);
    }
    await page.setViewportSize({width: 400, height: 900});
    await page.locator('[name="topic"]').fill('Browser reliability fixture');
    const diversity = page.getByLabel('Visual Diversity', {exact: true});
    assert.equal(await diversity.isVisible(), false, 'The visual control should be hidden without image slots.');
    await page.locator('[name="featured"]').check();
    assert.equal(await diversity.inputValue(), 'enhanced');
    assert.equal(await diversity.getAttribute('aria-describedby'), 'cort-visual-diversity-help');
    assert.ok(await page.locator('#cort-visual-diversity-help').isVisible());
    await diversity.selectOption('standard');
    await page.locator('[name="seo"]').uncheck();
    const start = page.waitForRequest((request) => {
        const url = new URL(request.url());
        return request.method() === 'POST' && (url.searchParams.get('rest_route') || url.pathname).endsWith('/jobs');
    });
    const inBackground = page.waitForResponse(async (response) => {
        const url = new URL(response.url());
        if (!(url.searchParams.get('rest_route') || url.pathname).endsWith('/advance') || response.status() !== 200) return false;
        const job = await response.json();
        return job.progress?.some((step) => step.id === 'text' && step.status === 'running');
    });
    await page.getByRole('button', {name: 'Generate Article'}).click();
    assert.equal((await start).postDataJSON().visual_diversity, 'standard');
    const first = await (await inBackground).json();
    assert.ok(first.id);
    const current = page.waitForResponse((response) => new URL(response.url()).pathname.endsWith('/jobs/current') ||
        new URL(response.url()).searchParams.get('rest_route')?.endsWith('/jobs/current'));
    await page.reload();
    assert.equal((await (await current).json()).job.id, first.id, 'Reload started another job.');
    await page.waitForFunction(() => document.querySelector('[data-tone-count]').textContent.trim() === '3 tones selected');
    assert.equal((await voice.textContent()).trim(), 'Professional + Informative + Conversational');
    assert.equal(await informative.isDisabled(), true, 'A running article allowed tone changes.');
    await page.getByRole('button', {name: 'Resume Operation'}).click();
    await page.getByText('The service is temporarily unavailable', {exact: true}).waitFor();
    const retry = page.getByRole('button', {name: 'Retry Failed Step'});
    assert.equal(await retry.isEnabled(), false, 'The browser allowed retry without charge confirmation.');
    const error = page.locator('[data-diagnostics]');
    await error.locator('summary').filter({hasText: 'Technical Details'}).click();
    await error.getByRole('button', {name: 'Copy Diagnostics'}).click();
    const copied = await page.evaluate(() => navigator.clipboard.readText());
    assert.ok(copied.includes('req_browser_image') && copied.includes('503') && !copied.includes('Authorization'));
    assert.ok(await page.locator('[data-diagnostics]').evaluate((element) => element.scrollWidth <= element.clientWidth + 1));
    await page.getByRole('button', {name: 'Skip Failed Step and Continue'}).click();
    await page.getByText('Draft ready with notices', {exact: true}).waitFor();
    await page.getByRole('link', {name: 'Edit Post'}).waitFor();
    await page.getByText('Estimated subtotal (USD)', {exact: true}).waitFor();

    await page.goto(admin('settings'));
    await page.getByRole('button', {name: 'Test Connection'}).click();
    await page.getByText('Connection verified for the saved text model.', {exact: true}).waitFor();
    await page.getByText('Responded to this authenticated request').waitFor();
    const history = page.locator('[data-error-history]');
    await history.locator('summary').filter({hasText: 'Error History'}).click();
    await history.locator('[data-module]').selectOption('writer');
    await history.locator('[data-category]').selectOption('openai');
    await history.getByText('The service is temporarily unavailable', {exact: true}).first().waitFor();
    await history.getByRole('button', {name: 'Clear Error History'}).click();
    await history.getByRole('button', {name: 'Clear reports'}).click();
    await history.getByText('No matching reports.').waitFor();
    console.log('PASS responsive tone chips, visual diversity control, keyboard, saved defaults, persisted blend on reload, partial draft recovery and diagnostics');
} finally {
    await browser.close();
}
