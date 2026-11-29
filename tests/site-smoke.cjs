const { chromium } = require('@playwright/test');
const dns = require('node:dns').promises;
(async () => {
    const url = process.env.BISCLET_SITE_URL;
    if (!url) throw new Error('Set BISCLET_SITE_URL to a local site.');
    const hostname = new URL(url).hostname;
    const resolved = await dns.lookup(hostname);
    const browser = await chromium.launch({ args: ['--no-proxy-server', `--host-resolver-rules=MAP ${hostname} ${resolved.address}`] });
    try {
        const page = await browser.newPage(); const errors = [], managedRequests = [];
        page.on('pageerror', error => errors.push(error.message));
        await page.route(/https?:\/\/([^/]*yandex\.|[^/]*google-analytics\.|[^/]*googletagmanager\.)/, async route => {
            managedRequests.push(route.request().url()); await route.abort();
        });
        await page.goto(url, { waitUntil: 'networkidle' });
        // Existing local test access gate; pass through its normal UI.
        if (new URL(page.url()).pathname === '/consent-test.html') {
            await page.getByRole('button', { name: 'Войти в логово (тест)', exact: true }).click();
            await page.waitForLoadState('networkidle');
        }
        if (await page.locator('.consent-gate-page').count()) throw new Error('Existing theme consent gate omits wp_head/wp_footer; resolve integration separately before site acceptance.');
        await page.waitForFunction(() => !!window.Bisclet, null, { timeout: 5000 }).catch(async () => {
            throw new Error(JSON.stringify(await page.evaluate(() => ({ url: location.href, title: document.title, scripts: Array.from(document.scripts, s => s.src).filter(Boolean), banner: !!document.querySelector('#bisclet'), config: !!window.BiscletConfig, body: document.body.innerText.slice(0, 250) }))));
        });
        if (!await page.locator('#bisclet').isVisible()) throw new Error('Banner is not visible for a new visitor.');
        const config = await page.evaluate(() => ({ services: BiscletConfig.services.length, documentsReady: BiscletConfig.documentsReady, state: Bisclet.getState() }));
        if (config.state.categories.analytics || config.state.categories.marketing || managedRequests.length) throw new Error('Unexpected analytics before consent: ' + JSON.stringify(managedRequests));
        await page.screenshot({ path: 'test-results/local-site.png', fullPage: true });
        await page.getByRole('button', { name: 'Настроить', exact: true }).click();
        await page.getByRole('button', { name: 'Закрыть настройки', exact: true }).click();
        await page.getByRole('button', { name: 'Настройки cookie', exact: true }).click();
        if (!await page.locator('#bisclet').isVisible()) throw new Error('Cannot reopen settings.');
        if (errors.length) throw new Error('Browser errors: ' + errors.join('; '));
        console.log(JSON.stringify({ result: 'PASS local WordPress page', ...config, managedRequests, errors }));
    } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
