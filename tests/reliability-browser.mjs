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
    await page.goto(admin('writer'));
    await page.locator('[name="topic"]').fill('Browser reliability fixture');
    await page.locator('[name="featured"]').check();
    await page.locator('[name="seo"]').uncheck();
    const inBackground = page.waitForResponse(async (response) => {
        const url = new URL(response.url());
        if (!(url.searchParams.get('rest_route') || url.pathname).endsWith('/advance') || response.status() !== 200) return false;
        const job = await response.json();
        return job.progress?.some((step) => step.id === 'text' && step.status === 'running');
    });
    await page.getByRole('button', {name: 'Generate Article'}).click();
    const first = await (await inBackground).json();
    assert.ok(first.id);
    const current = page.waitForResponse((response) => new URL(response.url()).pathname.endsWith('/jobs/current') ||
        new URL(response.url()).searchParams.get('rest_route')?.endsWith('/jobs/current'));
    await page.reload();
    assert.equal((await (await current).json()).job.id, first.id, 'Reload started another job.');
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
    console.log('PASS browser reload preserves background job, partial draft recovery, copyable diagnostics, connection checks and filtered history');
} finally {
    await browser.close();
}
