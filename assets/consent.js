(function () {
    'use strict';
    const config = window.BiscletConfig;
    if (!config || window.Bisclet) return;
    const root = document.getElementById('bisclet');
    if (!root) return;
    const key = config.storageKey, queueKey = key + ':pending';
    const uuidPattern = /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/;
    const none = () => ({ necessary: true, analytics: false, marketing: false });
    const uuid = () => {
        if (window.crypto && crypto.randomUUID) return crypto.randomUUID();
        const bytes = crypto.getRandomValues(new Uint8Array(16));
        bytes[6] = (bytes[6] & 15) | 64; bytes[8] = (bytes[8] & 63) | 128;
        const s = Array.from(bytes, x => x.toString(16).padStart(2, '0')).join('');
        return `${s.slice(0, 8)}-${s.slice(8, 12)}-${s.slice(12, 16)}-${s.slice(16, 20)}-${s.slice(20)}`;
    };
    const read = k => { try { return JSON.parse(localStorage.getItem(k)); } catch (_) { return null; } };
    const write = (k, value) => { try { localStorage.setItem(k, JSON.stringify(value)); return true; } catch (_) { return false; } };
    const emit = (name, detail) => window.dispatchEvent(new CustomEvent('bisclet:' + name, { detail }));
    const used = new Set(config.services.map(s => s.category));
    const adapters = new Map(), running = new Map(), failures = new Map();
    let choice = null, categories = none(), generation = 0, timer, lastFocus;
    let memoryOnly = false, reloadSafe = true, reloadNeeded = false, reloadTimer, pendingGrant = 0;
    const blockCookie = encodeURIComponent(key) + '-withdrawn';
    let queue = config.preview ? [] : read(queueKey);
    queue = Array.isArray(queue) ? queue.filter(x => x && x.event && uuidPattern.test(x.event.event_id) && Number.isInteger(x.attempts) && x.attempts < 3).slice(-10) : [];
    let retryTimer, flushing = false;
    function status(text) { root.querySelector('.bisclet-status').textContent = text; }
    function blockedByCookie() {
        try { return document.cookie.split(';').some(item => item.trim() === blockCookie + '=1'); }
        catch (_) { return null; }
    }
    function setBlockCookie(seconds) {
        try { document.cookie = blockCookie + '=1; Path=/; SameSite=Lax; Max-Age=' + seconds + (location.protocol === 'https:' ? '; Secure' : ''); }
        catch (_) { /* Browser may also disallow cookies. */ }
    }
    function saveChoice(next) {
        choice = next;
        memoryOnly = !write(key, next);
        reloadSafe = true;
        if (!memoryOnly) {
            if (blockedByCookie()) setBlockCookie(0);
            return true;
        }
        // setItem can fail while a previous grant is still perfectly readable.
        // Remove that grant before a stop can navigate away from this page.
        try { localStorage.removeItem(key); }
        catch (_) {
            setBlockCookie(config.days * 86400);
            reloadSafe = blockedByCookie() || !valid(read(key));
        }
        return false;
    }
    function valid(c) {
        return !!(c && c.schema === 1 && uuidPattern.test(c.consent_id) && uuidPattern.test(c.event_id)
            && c.consent_revision === config.consentRevision && typeof c.revision === 'string' && /^[a-f0-9]{64}$/.test(c.revision)
            && Number.isInteger(c.expires_at) && c.expires_at > Date.now() / 1000
            && c.expires_at <= Date.now() / 1000 + config.days * 86400 + 300
            && c.categories && c.categories.necessary === true
            && typeof c.categories.analytics === 'boolean' && typeof c.categories.marketing === 'boolean'
            && (!c.categories.analytics || used.has('analytics')) && (!c.categories.marketing || used.has('marketing'))
            && (!(c.categories.analytics || c.categories.marketing) || (c.recorded === true && config.documentsReady)));
    }
    function open(details) {
        lastFocus = document.activeElement; root.hidden = false;
        root.querySelector('#bisclet-details').hidden = !details;
        root.querySelector('[data-bisclet-customize]').setAttribute('aria-expanded', String(!!details));
        root.querySelectorAll('[data-bisclet-category]').forEach(input => { input.checked = categories[input.dataset.biscletCategory]; });
        root.querySelector('[data-bisclet-close]').focus({ preventScroll: true });
    }
    function close() { root.hidden = true; if (lastFocus && lastFocus.isConnected) lastFocus.focus({ preventScroll: true }); }
    function cleanup(service) {
        const match = (name, pattern) => pattern.endsWith('*') ? name.startsWith(pattern.slice(0, -1)) : name === pattern;
        const paths = new Set(['/']);
        const parts = location.pathname.split('/');
        while (parts.length > 1) { paths.add(parts.join('/') || '/'); parts.pop(); paths.add(parts.join('/') + '/'); }
        const hosts = location.hostname.split('.');
        const domains = [''];
        // Domain cookies on parent hosts and host-only cookies are separate.
        while (hosts.length > 1) { domains.push(hosts.join('.')); hosts.shift(); }
        let cookies = '';
        try { cookies = document.cookie; } catch (_) { /* Cookie access may be disabled. */ }
        cookies.split(';').forEach(cookie => {
            const name = cookie.split('=')[0].trim();
            if (!(service.cookies || []).some(p => match(name, p))) return;
            paths.forEach(path => domains.forEach(domain => {
                document.cookie = `${name}=; Max-Age=0; path=${path}; SameSite=Lax${domain ? '; domain=' + domain : ''}${location.protocol === 'https:' ? '; Secure' : ''}`;
            }));
        });
        ['localStorage', 'sessionStorage'].forEach(storageName => {
            try {
                const store = window[storageName];
                for (let i = store.length - 1; i >= 0; i--) {
                    const name = store.key(i);
                    if ((service.storage || []).some(p => match(name, p))) store.removeItem(name);
                }
            } catch (_) { /* inaccessible storage cannot be cleared */ }
        });
    }
    function scheduleReload() {
        clearTimeout(reloadTimer);
        if (reloadNeeded && reloadSafe && !pendingGrant) reloadTimer = setTimeout(() => location.reload(), 100);
    }
    function sync(next) {
        if (config.preview) return;
        categories = { ...next };
        let needsReload = false;
        for (const service of config.services) {
            const id = service.id, adapter = adapters.get(id), active = running.get(id);
            if (!categories[service.category]) {
                if (active) {
                    active.controller.abort(); running.delete(id);
                    try {
                        const result = adapter && adapter.stop ? adapter.stop(service) : true;
                        // Async stops are conservatively followed by a reload.
                        needsReload = !!result || needsReload;
                    } catch (error) { needsReload = true; emit('service_failed', { id, phase: 'stop', message: String(error) }); }
                }
                cleanup(service);
            } else if (!active && adapter && !failures.has(id) && !(reloadNeeded && reloadSafe && !memoryOnly)) {
                const entry = { controller: new AbortController() }; running.set(id, entry);
                // Adapters must check signal before any delayed initialization.
                Promise.resolve().then(() => {
                    if (entry.controller.signal.aborted) return;
                    return adapter.start(service, { signal: entry.controller.signal, allowed: () => !entry.controller.signal.aborted && categories[service.category] });
                }).then(() => {
                    if (!entry.controller.signal.aborted) emit('service_started', { id });
                }).catch(error => {
                    if (!entry.controller.signal.aborted) {
                        running.delete(id); failures.set(id, String(error));
                        emit('service_failed', { id, phase: 'start', message: String(error) });
                    }
                });
            }
        }
        if (typeof window.wp_set_consent === 'function') {
            for (const [name, value] of Object.entries({ functional: true, preferences: false, statistics: categories.analytics, 'statistics-anonymous': categories.analytics, marketing: categories.marketing })) {
                window.wp_set_consent(name, value ? 'allow' : 'deny');
            }
        }
        if (needsReload) { reloadNeeded = true; scheduleReload(); }
    }
    function armExpiry() {
        clearTimeout(timer);
        if (!choice) return;
        timer = setTimeout(() => refresh(), Math.min(2147483647, Math.max(1, choice.expires_at * 1000 - Date.now())));
    }
    function refresh(external = false) {
        if (config.preview) { choice = null; categories = none(); root.hidden = false; return; }
        const saved = memoryOnly ? choice : (blockedByCookie() === false ? read(key) : null);
        if (valid(saved)) {
            choice = saved; sync(saved.categories); armExpiry();
            if ((saved.pending || saved.recorded === false) && !pendingGrant) {
                root.hidden = false;
                status('Новый выбор ещё не подтверждён. Проверьте категории и повторите сохранение.');
            } else if (external && !saved.pending) { root.hidden = true; }
            return;
        }
        const hadChoice = !!choice; choice = null; generation++; sync(none()); clearTimeout(timer);
        if (hadChoice || saved) emit('consent_expired', { categories: none() });
        root.hidden = false;
    }
    async function send(event) {
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), 8000);
        try {
            const response = await fetch(config.endpoint, {
                method: 'POST', credentials: 'omit', cache: 'no-store', keepalive: true,
                headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(event), signal: controller.signal
            });
            if (!response.ok) { const error = new Error(response.status === 409 ? 'Условия изменились. Обновите страницу.' : 'Не удалось записать выбор.'); error.permanent = [400, 403, 409].includes(response.status); throw error; }
            const receipt = await response.json();
            if (receipt.recorded !== true || receipt.event_id !== event.event_id || receipt.revision !== event.revision
                || !Number.isInteger(receipt.expires_at) || receipt.expires_at <= Date.now() / 1000
                || receipt.expires_at > Date.now() / 1000 + config.days * 86400 + 300) throw new Error('Сервер не подтвердил запись.');
            return receipt;
        } finally { clearTimeout(timeout); }
    }
    function enqueue(event) {
        queue.push({ event, attempts: 1 }); queue = queue.slice(-10); write(queueKey, queue); scheduleRetry();
    }
    function scheduleRetry() {
        if (config.preview) return;
        clearTimeout(retryTimer);
        if (queue.length) retryTimer = setTimeout(flushQueue, 5000);
    }
    async function flushQueue() {
        if (flushing) return;
        flushing = true;
        try {
            const item = queue[0];
            if (!item) return;
            item.attempts++; write(queueKey, queue);
            try { await send(item.event); queue = queue.filter(x => x !== item); }
            catch (error) { if (error.permanent || item.attempts >= 3) queue = queue.filter(x => x !== item); }
            write(queueKey, queue);
        } finally { flushing = false; scheduleRetry(); }
    }
    async function decide(requested, action) {
        if (config.preview) { status('Предпросмотр: выбор не сохраняется, сервисы не запускаются.'); return; }
        const turn = ++generation, previous = { ...categories };
        const next = none();
        for (const category of used) next[category] = requested[category] === true;
        const reduced = none();
        for (const category of used) reduced[category] = previous[category] && next[category];
        const event = {
            event_id: uuid(), consent_id: choice && uuidPattern.test(choice.consent_id) ? choice.consent_id : uuid(),
            action, categories: next, revision: config.revision, locale: config.locale, decided_at: new Date().toISOString()
        };
        const base = { schema: 1, consent_id: event.consent_id, event_id: event.event_id,
            revision: config.revision, consent_revision: config.consentRevision,
            expires_at: Math.floor(Date.now() / 1000) + config.days * 86400 };
        const grants = next.analytics || next.marketing;
        // Persist the restriction BEFORE adapter stop/reload and BEFORE the network.
        // Keep only previously acknowledged permissions and their original
        // expiry while the newly requested choice waits for its own receipt.
        const interim = reduced.analytics || reduced.marketing ? { ...choice, categories: reduced } : { ...base, categories: reduced };
        if (grants) interim.pending = true;
        pendingGrant = grants ? turn : 0;
        saveChoice(interim);
        scheduleReload();
        // A stop may reload this document before fetch resolves. Persist the
        // refusal retry first, so an interrupted request can be replayed safely.
        if (!grants) enqueue(event);
        sync(reduced); armExpiry();
        emit('consent_changed', { categories: { ...reduced }, pending: true, action });
        if ((previous.analytics && !next.analytics) || (previous.marketing && !next.marketing) || action === 'revoke') emit('consent_revoked', { categories: { ...reduced } });
        try {
            if (grants && !config.documentsReady) { status('Документы ещё не настроены. Дополнительные сервисы выключены.'); return; }
            status(grants ? 'Сохраняем ваш выбор…' : 'Дополнительные сервисы выключены. Сохраняем выбор…');
            const receipt = await send(event);
            if (!grants) { queue = queue.filter(item => item.event.event_id !== event.event_id); write(queueKey, queue); }
            if (turn !== generation) return;
            const confirmed = { ...base, categories: next, expires_at: receipt.expires_at };
            // A refusal needs no grant flag. Keep it as small as the interim refusal at the storage quota.
            if (grants) confirmed.recorded = true;
            const persisted = saveChoice(confirmed);
            sync(next); armExpiry();
            status(persisted ? 'Выбор сохранён.' : 'Выбор действует на этой странице: браузер запретил сохранение.');
            emit('consent_changed', { categories: { ...next }, pending: false, action });
            if (persisted) close();
        } catch (error) {
            if (turn !== generation) return;
            root.hidden = false;
            status(`${grants ? 'Новое разрешение не применено.' : 'Отказ действует.'} ${error.message} ${grants ? 'Повторите выбор после восстановления связи.' : 'Запись будет повторена до двух раз.'}`);
        } finally {
            if (pendingGrant === turn) { pendingGrant = 0; scheduleReload(); }
        }
    }
    const metrica = { script: null, started: false,
        start(service, context) {
            if (window.ym || document.querySelector('script[src*="mc.yandex."]')) throw new Error('Обнаружено подключение Метрики вне управления Печенек.');
            return new Promise((resolve, reject) => {
                const script = document.createElement('script'); this.script = script;
                window.ym = function () { (window.ym.a = window.ym.a || []).push(arguments); };
                window.ym.l = Date.now();
                script.async = true; script.src = 'https://mc.yandex.ru/metrika/tag.js'; script.dataset.biscletService = service.id;
                let timeout;
                const stopped = () => { clearTimeout(timeout); script.remove(); resolve(); };
                context.signal.addEventListener('abort', stopped, { once: true });
                timeout = setTimeout(() => { script.remove(); reject(new Error('Метрика не ответила.')); }, 10000);
                script.onload = () => {
                    clearTimeout(timeout); context.signal.removeEventListener('abort', stopped);
                    if (!context.allowed()) { resolve(); return; }
                    // tag.js uses the same command queue as the official loader.
                    window.ym = window.ym || function () { (window.ym.a = window.ym.a || []).push(arguments); };
                    window.ym.l = window.ym.l || Date.now();
                    window.ym(Number(service.config.counter), 'init', {
                        clickmap: service.config.clickmap === true, trackLinks: service.config.trackLinks === true,
                        webvisor: false, ecommerce: false, accurateTrackBounce: false, disableYtm: true
                    });
                    this.started = true; resolve();
                };
                script.onerror = () => { clearTimeout(timeout); script.remove(); reject(new Error('Не удалось загрузить Метрику.')); };
                if (context.allowed()) document.head.appendChild(script); else stopped();
            });
        },
        stop(service) {
            if (this.started && typeof window.ym === 'function') window.ym(Number(service.config.counter), 'destruct');
            if (this.script) this.script.remove();
            return true;
        }
    };
    adapters.set('metrica', metrica);
    window.Bisclet = {
        open: () => open(true), revoke: () => decide(none(), 'revoke'),
        getState: () => ({ categories: { ...categories }, expires_at: choice ? choice.expires_at : null }),
        registerAdapter(id, adapter) {
            if (!config.services.some(s => s.id === id) || adapters.has(id) || !adapter || typeof adapter.start !== 'function') return false;
            adapters.set(id, adapter); sync(categories); return true;
        },
        diagnostics: () => config.services.map(s => ({ id: s.id, name: s.name, category: s.category,
            status: failures.get(s.id) || (running.has(s.id) ? 'active-or-starting' : adapters.has(s.id) ? 'blocked' : 'adapter-missing') }))
    };
    document.addEventListener('click', event => {
        const button = event.target.closest('button'); if (!button) return;
        if (button.hasAttribute('data-bisclet-open')) open(true);
        else if (button.hasAttribute('data-bisclet-close')) close();
        else if (button.hasAttribute('data-bisclet-customize')) open(true);
        else if (button.hasAttribute('data-bisclet-deny')) decide(none(), 'deny');
        else if (button.hasAttribute('data-bisclet-revoke')) decide(none(), 'revoke');
        else if (button.hasAttribute('data-bisclet-allow')) decide({ analytics: used.has('analytics'), marketing: used.has('marketing') }, choice ? 'change' : 'accept');
        else if (button.hasAttribute('data-bisclet-save')) {
            const next = none(); root.querySelectorAll('[data-bisclet-category]').forEach(input => { next[input.dataset.biscletCategory] = input.checked; });
            decide(next, choice ? 'change' : next.analytics || next.marketing ? 'accept' : 'deny');
        }
    });
    root.addEventListener('keydown', event => { if (event.key === 'Escape') { event.preventDefault(); close(); } });
    window.addEventListener('storage', event => {
        if (event.key === key || event.key === null) {
            generation++; pendingGrant = 0; memoryOnly = false; refresh(true); scheduleReload();
        }
    });
    document.addEventListener('visibilitychange', () => { if (!document.hidden) { refresh(); scheduleRetry(); } });
    window.addEventListener('pageshow', event => { if (event.persisted) refresh(); });
    window.addEventListener('online', scheduleRetry);
    refresh(); scheduleRetry();
    emit('consent_ready', { categories: { ...categories } });
}());
