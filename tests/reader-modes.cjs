// Set BISCLET_ONLY_URL, READER_ONLY_URL and READER_BOTH_URL to the same test article
// in three local WordPress installations. Only Read With Care protects the article body.
const assert = require('node:assert/strict');
const { chromium } = require('@playwright/test');

(async () => {
    const browser = await chromium.launch({ args: ['--no-proxy-server'] });
    try {
        for (const [mode, withReader, withCookies] of [
            ['BISCLET_ONLY_URL', false, true], ['READER_ONLY_URL', true, false], ['READER_BOTH_URL', true, true]
        ]) {
            const url = new URL(process.env[mode]);
            assert.ok(['localhost', '127.0.0.1'].includes(url.hostname) || /\.(local|test)$/.test(url.hostname));
            for (const javascript of withReader ? [true, false] : [true]) {
                const session = await browser.newContext({ javaScriptEnabled: javascript });
                await session.route('**/*', route => new URL(route.request().url()).origin === url.origin ? route.continue() : route.abort());
                const page = await session.newPage();
                const response = await page.goto(url.href);
                assert.equal(response.status(), 200);
                assert.equal((await session.cookies()).length, 0);
                if (withReader) {
                    const form = page.locator('form');
                    assert.equal(await form.count(), 1);
                    assert.equal(await form.locator('[name=rwc_reader_confirm]').count(), 1);
                    assert.equal(await form.locator('[name="bisclet_categories[]"]').count() > 0, withCookies);
                    const options = form.locator('[name="bisclet_categories[]"]:enabled');
                    assert.equal(await form.locator('[name="bisclet_categories[]"]:enabled:not(:checked)').count(), 0);
                    if (withCookies && !javascript) await options.first().uncheck();
                    const selected = await form.locator('[name="bisclet_categories[]"]:checked').evaluateAll(inputs => inputs.map(input => input.value));
                    assert.equal(await form.locator('[name=rwc_reader_confirm]').isChecked(), false);
                    if (!withCookies) assert.doesNotMatch(await page.locator('body').innerText(), /аналитик|реклам|analytics|marketing/i);
                    await form.locator('[name=rwc_reader_confirm]').check();
                    await Promise.all([page.waitForNavigation(), form.locator('button[type=submit]').click()]);
                    const cookies = await session.cookies();
                    const entry = cookies.find(cookie => cookie.name === 'liliadna_access');
                    assert.ok(entry);
                    const record = JSON.parse(Buffer.from(decodeURIComponent(entry.value).split('.')[0], 'base64url'));
                    assert.equal(record.ageConfirmed, true);
                    assert.equal(record.analytics, false);
                    assert.equal(record.ads, false);
                    assert.equal(cookies.some(cookie => cookie.name.startsWith('bisclet_choice_')), withCookies);
                    await page.reload();
                    assert.equal(await page.locator('[name=rwc_reader_confirm], .read-with-care-form [value=read_with_care_confirm]').count(), 0);
                    assert.equal(await page.locator('#bisclet:visible').count(), 0);
                    const reset = page.locator('button[name=liliadna_consent_action][value=withdraw]');
                    if (withCookies) {
                        const opener = page.locator('.wp-block-button .wp-element-button[data-bisclet-open]');
                        assert.equal(await opener.count(), 1);
                        assert.equal(await reset.isVisible(), false, 'No second footer action');
                        if (javascript) {
                            await opener.click();
                            assert.equal(page.url(), url.href);
                            assert.ok(await page.locator('#bisclet-details').isVisible());
                        } else {
                            await Promise.all([page.waitForNavigation(), opener.click()]);
                            assert.equal(new URL(page.url()).searchParams.get('rwc_cookie_settings'), '1');
                        }
                        const restored = javascript
                            ? await page.locator('[data-bisclet-category]:checked').evaluateAll(inputs => inputs.map(input => input.dataset.biscletCategory))
                            : await page.locator('[name="bisclet_categories[]"]:checked').evaluateAll(inputs => inputs.map(input => input.value));
                        assert.deepEqual(restored, selected, 'Settings must preserve the visitor’s own selection');
                    } else {
                        assert.equal(await page.locator('[data-bisclet-open]').count(), 0);
                    }
                    assert.ok(await reset.isVisible());
                    await Promise.all([page.waitForNavigation(), reset.click()]);
                    assert.ok(!(await session.cookies()).some(cookie => cookie.name === 'liliadna_access'));
                    if (withCookies) {
                        assert.ok((await session.cookies()).some(cookie => cookie.name.startsWith('bisclet_choice_')));
                        assert.equal(await page.locator('[name="bisclet_categories[]"]').count(), 0, 'Resetting entry keeps cookie choices');
                    }
                } else {
                    assert.equal(await page.locator('[name=rwc_reader_confirm], .read-with-care-form').count(), 0);
                    await page.locator('[data-bisclet-customize]').click();
                    assert.ok(await page.locator('[data-bisclet-category]:checked').count() > 0);
                    assert.equal(await page.locator('[data-bisclet-category]:enabled:not(:checked)').count(), 0);
                    assert.equal(await page.locator('.bisclet-actions').isHidden(), true);
                    for (const checkbox of await page.locator('[data-bisclet-category]:enabled').all()) await checkbox.uncheck();
                    await page.locator('[data-bisclet-save]').click();
                    await page.waitForFunction(() => document.getElementById('bisclet').hidden);
                    const cookies = await session.cookies();
                    assert.ok(cookies.some(cookie => cookie.name.startsWith('bisclet_choice_')));
                    assert.ok(cookies.every(cookie => !cookie.name.startsWith('liliadna_') && !cookie.name.startsWith('read_with_care_')));
                    await page.reload();
                    assert.equal(await page.locator('#bisclet').isHidden(), true);
                    const opener = page.locator('.wp-block-button .wp-element-button[data-bisclet-open]');
                    assert.equal(await opener.count(), 1);
                    await opener.click();
                    assert.ok(await page.locator('#bisclet-details').isVisible());
                    assert.equal(await page.locator('button[value=withdraw]').count(), 0);
                }
                await session.close();
                console.log('PASS', mode, 'JavaScript', javascript);
            }
        }
    } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
