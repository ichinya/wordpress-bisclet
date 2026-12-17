const { test, expect } = require('@playwright/test');
const url = 'http://127.0.0.1:9087';
async function visit(page, options = {}) {
    const calls = [];
    await page.route('https://mc.yandex.ru/**', async route => {
        calls.push(route.request().url());
        if (options.loader) return options.loader(route);
        await route.fulfill({ contentType: 'text/javascript', body: 'window.metricCommands=[];window.ym=function(){window.metricCommands.push(Array.from(arguments));};' });
    });
    if (options.before) await page.addInitScript(options.before);
    await page.goto(url + (options.query || ''));
    await page.waitForFunction(() => !!window.Bisclet);
    await page.evaluate(() => {
        window.adsStarts = 0; window.adsStops = 0;
        Bisclet.registerAdapter('ads', { start() { window.adsStarts++; }, stop() { window.adsStops++; return false; } });
    });
    return calls;
}
async function allowAnalytics(page) {
    await page.getByRole('button', { name: 'Настроить', exact: true }).click();
    await page.locator('[data-bisclet-category=analytics]').check();
    await page.locator('[data-bisclet-category=marketing]').uncheck();
    await page.getByRole('button', { name: 'Сохранить выбор', exact: true }).click();
}
test('Metrica notice starts the counter without recording consent and allows withdrawal', async ({ page }) => {
    let posts = 0;
    page.on('request', request => { if (request.url().endsWith('/decision')) posts++; });
    const calls = await visit(page, { query: '?single&notice&nodocs', before: () => {
        window.bridge = {};
        window.wp_set_consent = (key, value) => { window.bridge[key] = value; };
    } });
    const notice = page.locator('#bisclet-notice');
    await expect(notice).toBeVisible();
    await expect(notice).toContainText('Мы используем печеньки.');
    await expect(page.locator('#bisclet')).toBeHidden();
    await expect.poll(() => calls.length).toBe(1);
    expect(await page.evaluate(() => bridge.statistics)).toBe('deny');
    await notice.getByRole('button', { name: 'Понятно' }).click();
    await expect(notice).toBeHidden();
    await page.reload();
    await expect.poll(() => calls.length).toBe(2);
    await expect(notice).toBeHidden();
    expect(await page.evaluate(() => localStorage.getItem('bisclet-test'))).toBeNull();
    expect(posts).toBe(0);
    await page.locator('[data-bisclet-open]').click();
    await expect(page.locator('[data-bisclet-category=analytics]')).toBeChecked();
    await page.locator('[data-bisclet-category=analytics]').uncheck();
    await Promise.all([page.waitForEvent('load'), page.locator('[data-bisclet-save]').click()]);
    await expect.poll(() => page.evaluate(() => Bisclet.getState().categories.analytics)).toBe(false);
    await expect(notice).toBeHidden();
    expect(posts).toBe(1);
    expect(calls).toHaveLength(2);
});

test('notice mode preserves old refusals even after a revision change', async ({ page }) => {
    const calls = await visit(page, { query: '?single' });
    await page.locator('[data-bisclet-deny]').click();
    await expect(page.locator('#bisclet')).toBeHidden();
    await page.evaluate(() => {
        const saved = JSON.parse(localStorage.getItem('bisclet-test'));
        saved.consent_revision = 'c'.repeat(64);
        localStorage.setItem('bisclet-test', JSON.stringify(saved));
    });
    await page.goto(url + '?single&notice');
    await expect(page.locator('#bisclet-notice')).toBeVisible();
    await page.locator('[data-bisclet-open]').click();
    await expect(page.locator('[data-bisclet-category=analytics]')).not.toBeChecked();
    expect(calls).toHaveLength(0);
});

test('notice preview, pending choices, other services and reader forms never start Metrica automatically', async ({ page }) => {
    const calls = await visit(page, { query: '?notice&single&preview' });
    await page.locator('[data-bisclet-dismiss]').click();
    expect(await page.evaluate(() => localStorage.length)).toBe(0);
    for (const query of ['?notice', '?notice&otheranalytics', '?notice&single&reader']) {
        await page.goto(url + query);
        await expect(page.locator('#bisclet')).toBeVisible();
        await expect(page.locator('#bisclet-notice')).toHaveCount(0);
    }
    await page.evaluate(() => localStorage.setItem('bisclet-test', JSON.stringify({ pending: true })));
    await page.goto(url + '?notice&single');
    await expect(page.locator('#bisclet-notice')).toBeVisible();
    await expect(page.locator('#bisclet')).toBeHidden();
    expect(calls).toHaveLength(0);
});

test('new visit, close, scroll, refusal and navigation never load services', async ({ page }) => {
    const calls = await visit(page);
    await expect(page.locator('#bisclet')).toBeVisible();
    await page.screenshot({ path: 'test-results/banner-desktop.png', fullPage: true });
    expect(calls).toHaveLength(0);
    await page.getByRole('button', { name: 'Закрыть настройки' }).click();
    await page.mouse.wheel(0, 500);
    expect(await page.evaluate(() => Bisclet.getState().categories.analytics)).toBe(false);
    await page.getByRole('button', { name: 'Настройки cookie', exact: true }).click();
    const options = page.locator('[data-bisclet-category]');
    await expect(options).toHaveCount(2);
    await expect(page.locator('#bisclet-details ul')).toHaveCount(0);
    await expect(page.locator('#bisclet-details')).not.toContainText('Яндекс Метрика');
    await expect(page.locator('#bisclet-details')).toContainText('Статистика посещений сайта');
    await expect(page.locator('[data-bisclet-category]:checked')).toHaveCount(2);
    await expect(page.locator('.bisclet-actions')).toBeHidden();
    await expect(page.locator('[data-bisclet-save]')).toBeVisible();
    expect(await page.evaluate(() => Bisclet.getState().categories)).toEqual({ necessary: true, analytics: false, marketing: false });
    expect(await page.evaluate(() => adsStarts)).toBe(0);
    await page.locator('[data-bisclet-category=analytics]').uncheck();
    await page.locator('[data-bisclet-category=marketing]').uncheck();
    await page.getByRole('button', { name: 'Сохранить выбор', exact: true }).click();
    await expect(page.locator('#bisclet')).toBeHidden();
    await page.getByRole('button', { name: 'Настройки cookie', exact: true }).click();
    await expect(page.locator('[data-bisclet-category]:checked')).toHaveCount(0);
    await page.getByRole('button', { name: 'Закрыть настройки' }).click();
    await page.getByRole('link', { name: 'Другая страница' }).click();
    await expect(page.locator('#bisclet')).toBeHidden();
    expect(calls).toHaveLength(0);
});
test('allow all reflects the receipt on the controls and a panel already open in another tab', async ({ page, context }) => {
    await visit(page);
    await page.locator('[data-bisclet-deny]').click();
    await expect(page.locator('#bisclet')).toBeHidden();
    await page.locator('[data-bisclet-open]').click();
    await expect(page.locator('.bisclet-actions')).toBeHidden();
    await expect(page.locator('[data-bisclet-save]')).toBeHidden();
    const other = await context.newPage();
    await visit(other);
    await other.locator('[data-bisclet-open]').click();
    await expect(other.locator('[data-bisclet-category]:checked')).toHaveCount(0);

    await page.locator('[data-bisclet-category=analytics]').check();
    await page.locator('[data-bisclet-category=marketing]').check();
    await expect(page.locator('[data-bisclet-save]')).toBeVisible();
    await page.locator('[data-bisclet-save]').click();
    await expect(page.locator('#bisclet')).toBeHidden();
    await expect(page.locator('[data-bisclet-category]:checked')).toHaveCount(2);
    await expect(other.locator('#bisclet-details')).toBeVisible();
    await expect(other.locator('[data-bisclet-category]:checked')).toHaveCount(2);
    await expect(other.locator('.bisclet-status')).toContainText('Необходимые, Аналитика, Маркетинг');

    await page.reload();
    await page.locator('[data-bisclet-open]').click();
    await expect(page.locator('[data-bisclet-category]:checked')).toHaveCount(2);
    await page.locator('[data-bisclet-category=marketing]').uncheck();
    await page.evaluate(() => window.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: true })));
    await expect(page.locator('[data-bisclet-category=marketing]')).not.toBeChecked();
});

test('partial permission waits for journal, loads once and persists', async ({ page }) => {
    const calls = await visit(page);
    let release;
    await page.route('**/decision', route => new Promise(resolve => { release = async () => { await route.continue(); resolve(); }; }));
    await allowAnalytics(page);
    await expect(page.locator('.bisclet-status')).toContainText('Сохраняем');
    expect(calls).toHaveLength(0);
    await expect.poll(() => typeof release).toBe('function'); await release();
    await expect.poll(() => calls.length).toBe(1);
    expect(await page.evaluate(() => adsStarts)).toBe(0);
    const commands = await page.evaluate(() => metricCommands);
    expect(commands[0][1]).toBe('init'); expect(commands[0][2].disableYtm).toBe(true); expect(commands[0][2].webvisor).toBe(false);
    await page.unroute('**/decision');
    await page.reload(); await page.waitForFunction(() => !!window.Bisclet);
    await expect.poll(() => calls.length).toBe(2);
    await expect(page.locator('#bisclet')).toBeHidden();
    await page.getByRole('button', { name: 'Настройки cookie', exact: true }).click();
    await expect(page.locator('[data-bisclet-category=analytics]')).toBeChecked();
    await expect(page.locator('[data-bisclet-category=marketing]')).not.toBeChecked();
});
test('offline grant stays blocked; offline refusal persists immediately and retries at most twice', async ({ page }) => {
    await page.clock.install();
    let attempts = 0;
    const calls = await visit(page);
    await page.route('**/decision', route => { attempts++; return route.fulfill({ status: 503, body: '{}' }); });
    await page.getByRole('button', { name: 'Разрешить все', exact: true }).click();
    await expect(page.locator('.bisclet-status')).toContainText('Новое разрешение не применено');
    expect(calls).toHaveLength(0); expect(await page.evaluate(() => adsStarts)).toBe(0);
    await page.getByRole('button', { name: 'Только необходимые', exact: true }).click();
    await expect(page.locator('.bisclet-status')).toContainText('Отказ действует');
    const saved = await page.evaluate(() => JSON.parse(localStorage.getItem('bisclet-test')));
    expect(saved.categories).toEqual({ necessary: true, analytics: false, marketing: false });
    await page.clock.fastForward(5001);
    await expect.poll(() => attempts).toBe(3);
    await page.clock.fastForward(5001); await expect.poll(() => attempts).toBe(4);
    await page.clock.fastForward(15000); expect(attempts).toBe(4);
    await page.reload(); await expect(page.locator('#bisclet')).toBeHidden(); expect(calls).toHaveLength(0);
});
for (const bad of ['broken', 'expired', 'unknown-revision', 'string-boolean', 'unacknowledged']) {
    test(`invalid stored decision is blocked: ${bad}`, async ({ page }) => {
        await page.addInitScript(kind => {
            const saved = { schema: 1, consent_id: '11111111-1111-4111-8111-111111111111', event_id: '22222222-2222-4222-8222-222222222222', revision: 'a'.repeat(64), consent_revision: 'b'.repeat(64), expires_at: Math.floor(Date.now() / 1000) + 1000, recorded: true, categories: { necessary: true, analytics: true, marketing: false } };
            if (kind === 'expired') saved.expires_at = 1;
            if (kind === 'unknown-revision') saved.consent_revision = 'c'.repeat(64);
            if (kind === 'string-boolean') saved.categories.analytics = 'true';
            if (kind === 'unacknowledged') saved.recorded = false;
            localStorage.setItem('bisclet-test', kind === 'broken' ? '{' : JSON.stringify(saved));
        }, bad);
        const calls = await visit(page); await expect(page.locator('#bisclet')).toBeVisible(); expect(calls).toHaveLength(0);
    });
}
test('revocation clears accessible Metrica storage, calls destruct and reloads blocked', async ({ page }) => {
    const calls = await visit(page);
    await allowAnalytics(page); await expect.poll(() => calls.length).toBe(1);
    await page.evaluate(() => { document.cookie = '_ym_uid=123; path=/'; localStorage.setItem('_ym_uid', '123'); });
    await page.getByRole('button', { name: 'Настройки cookie', exact: true }).click();
    await page.getByRole('button', { name: 'Отозвать разрешение', exact: true }).click();
    await page.waitForEvent('load'); await page.waitForFunction(() => !!window.Bisclet);
    expect(await page.evaluate(() => Bisclet.getState().categories.analytics)).toBe(false);
    expect(await page.evaluate(() => localStorage.getItem('_ym_uid'))).toBeNull();
    expect(await page.evaluate(() => document.cookie)).not.toContain('_ym_uid'); expect(calls).toHaveLength(1);
});
test('revoke during delayed tag download never initializes the counter', async ({ page }) => {
    let pending;
    const calls = await visit(page, { loader: route => new Promise(resolve => { pending = async () => { await route.fulfill({ contentType: 'text/javascript', body: 'window.lateLoaded=true;' }).catch(() => {}); resolve(); }; }) });
    await allowAnalytics(page); await expect.poll(() => calls.length).toBe(1);
    await page.evaluate(() => Bisclet.revoke());
    await pending(); await page.waitForLoadState('load');
    await expect.poll(async () => page.evaluate(() => Bisclet.getState().categories.analytics)).toBe(false);
    expect(calls).toHaveLength(1);
});
test('revoke supersedes an in-flight journal permission', async ({ page }) => {
    const calls = await visit(page); let held;
    await page.route('**/decision', route => {
        if (route.request().postDataJSON().categories.analytics) return new Promise(resolve => { held = async () => { await route.continue(); resolve(); }; });
        return route.continue();
    });
    await page.getByRole('button', { name: 'Разрешить все', exact: true }).click();
    await expect.poll(() => typeof held).toBe('function');
    await page.evaluate(() => Bisclet.revoke()); await held();
    await expect(page.locator('#bisclet')).toBeHidden();
    expect(calls).toHaveLength(0); expect(await page.evaluate(() => adsStarts)).toBe(0);
});
test('refusal retry survives a reload while the journal request is pending', async ({ page }) => {
    await visit(page);
    await allowAnalytics(page); await expect(page.locator('#bisclet')).toBeHidden();
    let pending;
    await page.route('**/decision', route => new Promise(resolve => { pending = async () => { await route.fulfill({ status: 503, body: '{}' }).catch(() => {}); resolve(); }; }));
    await Promise.all([page.waitForEvent('load'), page.evaluate(() => { void Bisclet.revoke(); })]);
    await page.waitForFunction(() => !!window.Bisclet);
    const queued = await page.evaluate(() => JSON.parse(localStorage.getItem('bisclet-test:pending')));
    expect(queued).toHaveLength(1); expect(queued[0].event.action).toBe('revoke');
    expect(await page.evaluate(() => Bisclet.getState().categories.analytics)).toBe(false);
    if (pending) await pending();
});
test('revocation propagates between tabs', async ({ page, context }) => {
    await visit(page);
    await page.getByRole('button', { name: 'Разрешить все', exact: true }).click();
    await expect(page.locator('#bisclet')).toBeHidden();
    const other = await context.newPage(); const calls = await visit(other);
    await expect.poll(() => calls.length).toBe(1);
    await page.evaluate(() => Bisclet.revoke());
    await expect.poll(async () => other.evaluate(() => window.Bisclet && Bisclet.getState().categories.analytics)).toBe(false);
    expect(calls).toHaveLength(1);
});
test('expiration stops an already running service', async ({ page }) => {
    await visit(page);
    await page.route('**/decision', async route => {
        const event = route.request().postDataJSON();
        await route.fulfill({ json: { event_id: event.event_id, revision: event.revision, recorded: true, expires_at: Math.floor(Date.now() / 1000) + 2 } });
    });
    await allowAnalytics(page); await expect(page.locator('#bisclet')).toBeHidden();
    await expect.poll(async () => page.evaluate(() => window.Bisclet && Bisclet.getState().categories.analytics), { timeout: 10000 }).toBe(false);
});
test('disabled JavaScript has readable content and no managed noscript pixel', async ({ browser }) => {
    const context = await browser.newContext({ javaScriptEnabled: false }); const page = await context.newPage();
    const external = []; page.on('request', req => { if (!req.url().startsWith(url)) external.push(req.url()); });
    await page.goto(url); await expect(page.getByRole('heading', { name: 'Сайт работает без аналитики' })).toBeVisible();
    expect(external).toHaveLength(0); expect(await page.locator('noscript img').count()).toBe(0); await context.close();
});
test('blocked storage fails closed and controls remain usable', async ({ page }) => {
    const calls = await visit(page, { before: () => { Object.defineProperty(window, 'localStorage', { get() { throw new Error('blocked'); } }); } });
    await page.getByRole('button', { name: 'Только необходимые', exact: true }).click();
    await expect(page.locator('.bisclet-status')).toContainText('браузер запретил сохранение'); expect(calls).toHaveLength(0);
});
test('mobile controls fit the viewport and keyboard opens and closes settings', async ({ page }) => {
    await page.setViewportSize({ width: 360, height: 740 }); await visit(page);
    await page.getByRole('button', { name: 'Настроить', exact: true }).click();
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
    await page.screenshot({ path: 'test-results/banner-mobile.png', fullPage: true });
    await page.keyboard.press('Escape'); await expect(page.locator('#bisclet')).toBeHidden();
    await page.getByRole('button', { name: 'Настройки cookie', exact: true }).focus(); await page.keyboard.press('Enter');
    await expect(page.locator('#bisclet')).toBeVisible();
});
test('unconfigured documents allow analytics from banner and still block marketing', async ({ page }) => {
    const calls = await visit(page, { query: '?nodocs=1' });
    await page.getByRole('button', { name: 'Настроить', exact: true }).click();
    await expect(page.locator('[data-bisclet-category=analytics]')).toBeEnabled();
    await expect(page.locator('[data-bisclet-category=analytics]')).toBeChecked();
    await expect(page.locator('[data-bisclet-category=marketing]')).toBeDisabled();
    await expect(page.locator('[data-bisclet-category=marketing]')).not.toBeChecked();
    await page.getByRole('button', { name: 'Сохранить выбор', exact: true }).click();
    await expect(page.locator('#bisclet')).toBeHidden();
    await expect.poll(() => calls.length).toBe(1);
    expect(await page.evaluate(() => Bisclet.getState().categories)).toEqual({ necessary: true, analytics: true, marketing: false });
    expect(await page.evaluate(() => adsStarts)).toBe(0);
});
test('unconfigured documents block marketing-only permission without a journal request', async ({ page }) => {
    const calls = await visit(page, { query: '?nodocs=1&onlymarketing=1' }); let journalCalls = 0;
    await page.route('**/decision', route => { journalCalls++; return route.continue(); });
    await page.getByRole('button', { name: 'Разрешить все', exact: true }).click();
    await expect(page.locator('.bisclet-status')).toContainText('Сейчас можно сохранить только необходимые cookie.');
    expect(journalCalls).toBe(0); expect(calls).toHaveLength(0); expect(await page.evaluate(() => adsStarts)).toBe(0);
});
test('other analytics category works without Metrica counter or vendor list', async ({ page }) => {
    const calls = await visit(page, {
        query: '?otheranalytics=1&nodocs=1',
        before: () => { window.bridge = {}; window.wp_set_consent = (key, value) => { window.bridge[key] = value; }; }
    });
    await page.getByRole('button', { name: 'Настроить', exact: true }).click();
    await expect(page.locator('[data-bisclet-category]')).toHaveCount(1);
    await expect(page.locator('[data-bisclet-category=analytics]')).toBeEnabled();
    await expect(page.locator('#bisclet-details ul')).toHaveCount(0);
    await expect(page.locator('#bisclet-details')).not.toContainText('Яндекс Метрика');
    await page.getByRole('button', { name: 'Сохранить выбор', exact: true }).click();
    await expect(page.locator('#bisclet')).toBeHidden();
    expect(calls).toHaveLength(0);
    expect(await page.evaluate(() => Bisclet.getState().categories.analytics)).toBe(true);
    expect(await page.evaluate(() => bridge.statistics)).toBe('allow');
    await page.getByRole('button', { name: 'Настройки cookie', exact: true }).click();
    await expect(page.locator('.bisclet-actions')).toBeHidden();
    await expect(page.locator('[data-bisclet-save]')).toBeHidden();
    await expect(page.locator('[data-bisclet-revoke]')).toBeVisible();
    await page.locator('[data-bisclet-category=analytics]').uncheck();
    await expect(page.locator('[data-bisclet-save]')).toBeVisible();
    await page.locator('[data-bisclet-category=analytics]').check();
    await expect(page.locator('[data-bisclet-save]')).toBeHidden();
    await expect(page.locator('.bisclet-status')).not.toContainText('Дополнительные сервисы выключены');
    await Promise.all([page.waitForEvent('load'), page.getByRole('button', { name: 'Отозвать разрешение', exact: true }).click()]);
    expect(await page.evaluate(() => Bisclet.getState().categories.analytics)).toBe(false);
});
test('preview controls never change storage or load services', async ({ page }) => {
    const calls = await visit(page, { query: '?preview=1' }); let journalCalls = 0;
    await page.route('**/decision', route => { journalCalls++; return route.continue(); });
    await page.getByRole('button', { name: 'Разрешить все', exact: true }).click();
    await expect(page.locator('.bisclet-status')).toContainText('Предпросмотр');
    expect(await page.evaluate(() => localStorage.getItem('bisclet-test'))).toBeNull();
    expect(journalCalls).toBe(0); expect(calls).toHaveLength(0); expect(await page.evaluate(() => adsStarts)).toBe(0);
});
test('mismatched acknowledgement cannot enable services', async ({ page }) => {
    const calls = await visit(page);
    await page.route('**/decision', route => route.fulfill({ json: { recorded: true, event_id: 'bad', revision: 'a'.repeat(64), expires_at: Math.floor(Date.now() / 1000) + 1000 } }));
    await page.getByRole('button', { name: 'Разрешить все', exact: true }).click();
    await expect(page.locator('.bisclet-status')).toContainText('Сервер не подтвердил запись');
    expect(calls).toHaveLength(0); expect(await page.evaluate(() => adsStarts)).toBe(0);
});

test('withdrawal at the real storage quota survives the automatic reload', async ({ page }) => {
    const calls = await visit(page);
    await page.locator('[data-bisclet-allow]').click();
    await expect.poll(() => calls.length).toBe(1);
    await page.evaluate(() => {
        let fits = 0, tooLarge = 8 * 1024 * 1024;
        while (tooLarge - fits > 1) {
            const size = Math.floor((fits + tooLarge) / 2);
            try { localStorage.setItem('fixture-fill', 'x'.repeat(size)); fits = size; }
            catch (error) { if (error.name !== 'QuotaExceededError') throw error; tooLarge = size; }
        }
    });
    const response = page.waitForResponse(r => r.url().endsWith('/decision') && r.request().postDataJSON().action === 'revoke');
    await Promise.all([page.waitForEvent('load'), page.evaluate(() => Bisclet.revoke())]);
    expect((await response).ok()).toBe(true);
    await page.waitForFunction(() => window.Bisclet);
    expect(await page.evaluate(() => Bisclet.getState().categories)).toEqual({necessary: true, analytics: false, marketing: false});
    expect(calls).toHaveLength(1);
});

test('a readable but immutable old grant is blocked across navigation', async ({ page }) => {
    const calls = await visit(page);
    await page.locator('[data-bisclet-allow]').click();
    await expect.poll(() => calls.length).toBe(1);
    await page.evaluate(() => {
        const fail = () => { throw new DOMException('storage is read-only', 'SecurityError'); };
        Storage.prototype.setItem = fail; Storage.prototype.removeItem = fail;
    });
    await Promise.all([page.waitForEvent('load'), page.evaluate(() => Bisclet.revoke())]);
    expect(await page.evaluate(() => JSON.parse(localStorage.getItem('bisclet-test')).categories.analytics)).toBe(true);
    expect(await page.evaluate(() => Bisclet.getState().categories.analytics)).toBe(false);
    expect(calls).toHaveLength(1);
});

test('failed grant shows a retry after navigation', async ({ page }) => {
    const calls = await visit(page);
    await page.route('**/decision', route => route.fulfill({status: 503, body: '{}'}));
    await page.locator('[data-bisclet-allow]').click();
    await expect(page.locator('.bisclet-status')).toContainText('Новое разрешение не применено');
    await page.reload();
    await expect(page.locator('#bisclet')).toBeVisible();
    await expect(page.locator('.bisclet-status')).toContainText('не подтверждён');
    expect(calls).toHaveLength(0);
    await page.unroute('**/decision');
    await page.locator('[data-bisclet-allow]').click();
    await expect(page.locator('#bisclet')).toBeHidden();
    await expect.poll(() => calls.length).toBe(1);
});

test('switching from Metrica to marketing waits for the new receipt before reload', async ({ page }) => {
    const calls = await visit(page, {before: () => {
        window.addEventListener('bisclet:consent_ready', () => {
            Bisclet.registerAdapter('ads', { start() {
                sessionStorage.setItem('marketing-starts', String(Number(sessionStorage.getItem('marketing-starts')) + 1));
            } });
        });
    }});
    await allowAnalytics(page);
    await expect(page.locator('#bisclet')).toBeHidden();
    await page.clock.install();
    await page.locator('[data-bisclet-open]').click();
    await page.locator('[data-bisclet-category=analytics]').uncheck();
    await page.locator('[data-bisclet-category=marketing]').check();
    let pending;
    await page.route('**/decision', route => { pending = route; });
    await page.locator('[data-bisclet-save]').click();
    await expect.poll(() => Boolean(pending)).toBe(true);
    await page.clock.runFor(250);
    expect(await page.evaluate(() => metricCommands.at(-1)[1])).toBe('destruct');
    expect(await page.evaluate(() => Bisclet.getState().categories.marketing)).toBe(false);
    await Promise.all([page.waitForEvent('load'), pending.continue()]);
    expect(await page.evaluate(() => Bisclet.getState().categories)).toEqual({necessary: true, analytics: false, marketing: true});
    expect(await page.evaluate(() => sessionStorage.getItem('marketing-starts'))).toBe('1');
    expect(calls).toHaveLength(1);
});

test('queued refusal retains its original decision time after a newer grant', async ({ page }) => {
    await visit(page);
    await page.clock.install();
    const events = [];
    await page.route('**/decision', route => {
        events.push(route.request().postDataJSON());
        return events.length === 1 ? route.fulfill({status: 503, body: '{}'}) : route.continue();
    });
    await page.locator('[data-bisclet-deny]').click();
    await expect(page.locator('.bisclet-status')).toContainText('Отказ действует');
    await page.clock.runFor(100);
    await page.locator('[data-bisclet-allow]').click();
    await expect(page.locator('#bisclet')).toBeHidden();
    await page.clock.fastForward(5000);
    await expect.poll(() => events.length).toBe(3);
    expect(events[2]).toEqual(events[0]);
    expect(events[1].consent_id).toBe(events[0].consent_id);
    expect(Date.parse(events[0].decided_at)).toBeLessThan(Date.parse(events[1].decided_at));
});

test('preview with a queued event and an adapter leaves visitor storage alone', async ({ page }) => {
    await page.clock.install();
    await visit(page);
    await page.route('**/decision', route => route.fulfill({status: 503, body: '{}'}));
    await page.locator('[data-bisclet-deny]').click();
    await expect(page.locator('.bisclet-status')).toContainText('Отказ действует');
    const queue = await page.evaluate(() => localStorage.getItem('bisclet-test:pending'));
    expect(JSON.parse(queue)).toHaveLength(1);
    await page.evaluate(() => localStorage.setItem('_ym_fixture', 'keep'));
    const requests = [];
    page.on('request', r => { if (r.url().endsWith('/decision')) requests.push(r); });
    await visit(page, {query: '?preview=1'});
    await page.clock.fastForward(15000);
    expect(requests).toHaveLength(0);
    expect(await page.evaluate(() => localStorage.getItem('bisclet-test:pending'))).toBe(queue);
    expect(await page.evaluate(() => localStorage.getItem('_ym_fixture'))).toBe('keep');
});

test('the consent bridge only allows categories supported by the visitor choice', async ({ page }) => {
    await visit(page, {before: () => {
        window.bridge = {}; window.wp_set_consent = (key, value) => { window.bridge[key] = value; };
    }});
    const denied = {functional: 'allow', preferences: 'deny', statistics: 'deny', 'statistics-anonymous': 'deny', marketing: 'deny'};
    expect(await page.evaluate(() => bridge)).toEqual(denied);
    await page.locator('[data-bisclet-deny]').click();
    await expect(page.locator('#bisclet')).toBeHidden();
    expect(await page.evaluate(() => bridge)).toEqual(denied);
    await page.locator('[data-bisclet-open]').click();
    await page.locator('[data-bisclet-category=analytics]').check();
    await page.locator('[data-bisclet-category=marketing]').check();
    await page.locator('[data-bisclet-save]').click();
    await expect(page.locator('#bisclet')).toBeHidden();
    expect(await page.evaluate(() => bridge)).toEqual({...denied, statistics: 'allow', 'statistics-anonymous': 'allow', marketing: 'allow'});
});
