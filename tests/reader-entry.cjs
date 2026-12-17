// Run against a disposable WordPress site with the site-wide notice and a protected
// article enabled. Set BISCLET_READER_URL to that article and BISCLET_READER_TEXT to its full text.
const assert = require('node:assert/strict');
const { chromium } = require('@playwright/test');

(async () => {
    const article = new URL(process.env.BISCLET_READER_URL);
    if (!['localhost', '127.0.0.1'].includes(article.hostname) && !article.hostname.endsWith('.test') && !article.hostname.endsWith('.local')) throw Error('Use a local test site.');
    const secret = process.env.BISCLET_READER_TEXT;
    if (!secret) throw Error('Set BISCLET_READER_TEXT.');
    const browser = await chromium.launch({ args: ['--no-proxy-server'] });
    try {
        for (const [js, allow] of [[true, false], [true, true], [false, false], [false, true]]) {
            const context = await browser.newContext({ javaScriptEnabled: js });
            const page = await context.newPage();
            const errors = [], external = [];
            page.on('pageerror', e => errors.push(e.message));
            await context.route('**/*', route => {
                const url = new URL(route.request().url());
                if (url.origin === article.origin) return route.continue();
                external.push(url.hostname);
                return route.fulfill({ contentType: 'application/javascript', body: 'window.ym = function () {};' });
            });
            await page.goto(article.href);
            assert.equal(await page.locator('form').count(), 1);
            assert.equal((await context.cookies()).length, 0, 'First GET sets no cookies');
            assert.ok(!(await page.content()).includes(secret));
            if (process.env.BISCLET_READER_TEASER) assert.ok((await page.locator('body').innerText()).includes(process.env.BISCLET_READER_TEASER));
            const options = page.locator('[name="bisclet_categories[]"]:enabled');
            assert.ok(await options.count() > 0);
            assert.equal(await page.locator('[name="bisclet_categories[]"]:enabled:not(:checked)').count(), 0);
            assert.deepEqual(external, []);
            assert.equal(await page.locator('form').evaluate(form => form.checkValidity()), false);
            await page.check('[name=rwc_reader_confirm]');
            for (const option of await options.all()) {
                await option.setChecked(allow && await option.inputValue() === 'analytics');
            }
            await Promise.all([page.waitForNavigation(), page.click('button[type=submit]')]);
            const opened = await page.locator('body').innerText();
            assert.ok(opened.includes(secret), 'One submit opens the article: ' + opened.slice(0, 250));
            assert.equal(await page.locator('[name=rwc_reader_confirm]').count(), 0);
            assert.equal(await page.locator('script[data-consent-config], script#liliadna-consent-js').count(), 0);
            if (js) {
                await page.waitForFunction(() => window.Bisclet);
                assert.equal(await page.evaluate(() => Bisclet.getState().categories.analytics), allow);
                assert.equal(await page.locator('#bisclet').isHidden(), true, 'No second cookie banner');
                if (allow) await page.waitForFunction(() => document.querySelector('script[src*="mc.yandex."]'));
                assert.equal(external.includes('mc.yandex.ru'), allow);
            } else {
                assert.deepEqual(external, []);
            }
            await page.reload();
            if (js) await page.waitForFunction(() => window.Bisclet);
            assert.ok((await page.locator('body').innerText()).includes(secret));
            if (js && allow) {
                // A failed journal request must not bring back analytics in the server-side form.
                await context.route(/bisclet(?:%2F|\/)v1(?:%2F|\/)decision/, route => route.abort());
                await Promise.all([page.waitForNavigation(), page.evaluate(() => Bisclet.revoke())]);
                await page.waitForFunction(() => window.Bisclet && !Bisclet.getState().categories.analytics);
                await page.goto(article.href);
                await page.waitForFunction(() => window.Bisclet);
                assert.ok((await page.locator('body').innerText()).includes(secret));
                assert.equal(await page.evaluate(() => Bisclet.getState().categories.analytics), false);
                await page.goto(new URL('?rwc_cookie_settings=1', article).href);
                assert.equal(await page.locator('input[value=analytics]').isChecked(), false);
            }
            if (!js) {
                await page.goto(new URL('?rwc_cookie_settings=1', article).href);
                assert.equal(await page.locator('[name=rwc_reader_confirm]').count(), 0);
                assert.equal(await page.locator('input[value=analytics]').isChecked(), allow);
                await page.uncheck('input[value=analytics]');
                await Promise.all([page.waitForNavigation(), page.click('button[type=submit]')]);
                await page.goto(article.href);
                assert.ok((await page.locator('body').innerText()).includes(secret));
            }
            assert.deepEqual(errors, []);
            await context.close();
            console.log('PASS single submission, revisit, and preference handling', { js, allow });
        }
        if (process.env.BISCLET_READER_PUBLIC_URL) {
            const publicPage = new URL(process.env.BISCLET_READER_PUBLIC_URL);
            assert.equal(publicPage.origin, article.origin);
            const context = await browser.newContext();
            const page = await context.newPage();
            await page.goto(publicPage.href);
            assert.equal((await context.cookies()).length, 0, 'An unrestricted visit creates no reader cookies');
            await page.locator('[data-bisclet-deny]').click();
            await page.waitForFunction(() => document.getElementById('bisclet').hidden);
            await page.goto(article.href);
            assert.ok(!(await page.content()).includes(secret));
            assert.equal(await page.locator('#bisclet').isHidden(), true);
            assert.equal(await page.locator('[name="bisclet_categories[]"]').count(), 0);
            const confirm = page.locator('form.read-with-care-form').filter({ has: page.locator('[value="read_with_care_confirm"]') }).first();
            await Promise.all([page.waitForNavigation(), confirm.locator('button[type=submit]').click()]);
            assert.ok((await page.locator('body').innerText()).includes(secret));
            await context.close();
            console.log('PASS public landing, then only the outstanding article warning');
        }
    } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });

