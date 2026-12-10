// Run after integration.php and http-preview.mjs against the same disposable WordPress instance.
import assert from 'node:assert/strict';
import {pathToFileURL} from 'node:url';

const base = process.env.CORT_AI_TEST_HTTP;
const playwright = process.env.CORT_AI_TEST_PLAYWRIGHT;
if (!base || !['127.0.0.1', 'localhost', '[::1]'].includes(new URL(base).hostname) || !playwright) {
    throw new Error('Set CORT_AI_TEST_HTTP to the disposable loopback server and CORT_AI_TEST_PLAYWRIGHT to the local Playwright entry point.');
}
const {chromium} = await import(pathToFileURL(playwright).href);
const browser = await chromium.launch({headless: true, executablePath: process.env.CORT_AI_TEST_CHROME || undefined});
const origin = new URL(base).origin;
const heroImage = '.cort-ai-pattern-hero_split .cort-ai-image-slot';

try {
    const context = await browser.newContext({viewport: {width: 1440, height: 1000}});
    await context.route('**/*', route => new URL(route.request().url()).origin === origin ? route.continue() : route.abort());
    const page = await context.newPage();
    page.setDefaultTimeout(45000);
    const response = await page.goto(new URL('/__cort_test_session', base).href);
    assert.equal(response.status(), 200);
    assert.ok(response.url().includes('page=cort-ai-studio-page-builder'), 'The disposable login did not open Page Builder.');
    const error = page.locator('[data-error]');
    const summary = page.locator('[data-image-placeholders]');
    // The preceding HTTP suite may have started an operation within the eight-second cooldown.
    await new Promise(resolve => setTimeout(resolve, 8100));
    await page.locator('#pb-title').fill('Browser image slot homepage');
    await page.locator('#pb-instructions').fill('Draft a five-section studio homepage with an image-led hero and three service cards.');
    await page.locator('#pb-layout').selectOption('elementor_canvas');
    await page.locator('#pb-image-count').selectOption('0');
    await page.locator('input[name="reuse_media"]').uncheck();
    await page.locator('[data-generate]').click();
    await page.locator('[data-image-placeholders]:visible, [data-error]:visible').first().waitFor();
    assert.equal(await error.isVisible(), false, await error.textContent());
    assert.match(await summary.innerText(), /5 image placeholders are ready/);
    assert.deepEqual(await summary.locator('li').allTextContents(), ['Hero · 1', 'About · 1', 'Services · 3']);

    const previewUrl = await page.locator('[data-preview-link]').getAttribute('href');
    await page.locator('[data-load-preview]').click();
    await page.frameLocator('[data-preview-frame]').locator(heroImage).waitFor({state: 'visible'});
    const preview = await context.newPage();
    assert.equal((await preview.goto(previewUrl)).status(), 200);
    const heroId = await preview.locator(heroImage).getAttribute('data-id');
    for (const {width, cardsPerRow} of [{width: 1440, cardsPerRow: 3}, {width: 820, cardsPerRow: 2}, {width: 390, cardsPerRow: 1}]) {
        await preview.setViewportSize({width, height: 1000});
        const measurements = await preview.evaluate(() => {
            const bounds = element => {
                const {x, y, width, height} = element.getBoundingClientRect();
                return {x, y, width, height};
            };
            const all = selector => [...document.querySelectorAll(selector)].map(bounds);
            const slots = [...document.querySelectorAll('[data-cort-ai-image-label]')];
            return {
                heroText: bounds(document.querySelector('.cort-ai-pattern-hero_split h1')),
                heroImage: bounds(slots[0]),
                portrait: bounds(slots[1]),
                cards: all('.cort-ai-pattern-service_showcase .cort-ai-image-slot'),
                slotCount: slots.length,
                loadedPhotos: document.querySelectorAll('.cort-ai-designed img').length,
                label: getComputedStyle(slots[0], '::before').content,
                overflow: document.documentElement.scrollWidth - innerWidth,
            };
        });
        assert.equal(measurements.slotCount, 5);
        assert.equal(measurements.loadedPhotos, 0);
        assert.match(measurements.label, /Choose an image in Elementor/);
        assert.ok(measurements.portrait.height > measurements.portrait.width);
        assert.ok(measurements.overflow <= 1, `Horizontal overflow at ${width}px`);
        assert.equal(measurements.cards.filter(card => Math.abs(card.y - measurements.cards[0].y) < 3).length, cardsPerRow);
        for (const slot of [measurements.heroImage, ...measurements.cards]) assert.ok(slot.height > 0 && Math.abs(slot.width / slot.height - 1.5) < 0.08);
        if (width === 1440) assert.ok(measurements.heroImage.x > measurements.heroText.x + measurements.heroText.width - 2);
        else assert.ok(measurements.heroImage.y > measurements.heroText.y + measurements.heroText.height);
    }
    await preview.close();

    await page.locator('[data-approval]').check();
    await page.locator('[data-apply]').click();
    const editLink = page.locator('[data-edit]');
    await editLink.waitFor({state: 'visible'});
    const editorUrl = await editLink.getAttribute('href');
    const normalPreview = new URL('/', base);
    normalPreview.searchParams.set('page_id', new URL(editorUrl).searchParams.get('post'));
    normalPreview.searchParams.set('preview', 'true');
    await page.goto(editorUrl, {waitUntil: 'domcontentloaded'});
    const editor = page.frameLocator('#elementor-preview-iframe');
    const widget = editor.locator(`[data-id="${heroId}"]`);
    await widget.waitFor({state: 'visible'});
    await page.waitForFunction(id => Boolean(window.elementor?.getContainer?.(id)), heroId);
    const empty = await page.evaluate(id => elementor.getContainer(id).settings.get('image'), heroId);
    assert.equal(empty.id, '');
    assert.equal(empty.url, '');
    await page.evaluate(id => $e.run('document/elements/select', {container: elementor.getContainer(id)}), heroId);
    await page.locator('.elementor-control-image .elementor-control-media__content').click();
    const library = page.locator('.media-modal:visible');
    await library.getByRole('tab', {name: 'Media Library'}).click();
    await library.locator('input[type="search"]').fill('Bicycle workbench');
    const photo = library.locator('.attachment[aria-label="Bicycle workbench"]').first();
    const selectedId = Number(await photo.getAttribute('data-id'));
    assert.ok(selectedId > 0);
    await photo.click();
    await library.locator('.media-button-select').click();
    await widget.locator('img').waitFor({state: 'visible'});
    assert.equal(Number(await page.evaluate(id => elementor.getContainer(id).settings.get('image').id, heroId)), selectedId);
    await page.evaluate(() => $e.run('document/save/draft'));

    await page.reload({waitUntil: 'domcontentloaded'});
    await widget.locator('img').waitFor({state: 'visible'});
    assert.equal(Number(await page.evaluate(id => elementor.getContainer(id).settings.get('image').id, heroId)), selectedId);
    assert.equal((await page.goto(normalPreview.href)).status(), 200);
    assert.equal(await page.locator('[data-cort-ai-image-label]').count(), 0);
    assert.equal(await page.locator('.cort-ai-image-slot').count(), 5);
    const filled = page.locator(`${heroImage} img`);
    await filled.waitFor({state: 'visible'});
    assert.ok(await filled.evaluate(async img => {
        await img.decode();
        return img.naturalWidth > 0;
    }), 'The selected image did not load on the saved draft.');
    console.log('PASS Chrome at 1440/820/390 px, native Image selection from Media Library, draft save and editor reload.');
} finally {
    await browser.close();
}
