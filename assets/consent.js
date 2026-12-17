(function () {
    'use strict';
    const config = window.BiscletConfig;
    if (!config || window.Bisclet) return;
    const root = document.getElementById('bisclet');
    if (!root) return;
    const key = config.storageKey, queueKey = key + ':pending';
    const notice = config.metricaNotice === true && !config.readerRequired
        && document.getElementById('bisclet-notice');
    const noticeKey = key + ':notice-until';
    let dismissed = false;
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
    const categoryAllowed = category => category === 'analytics' || (category === 'marketing' && config.documentsReady);
    const grantAllowed = cats => (!cats.analytics || used.has('analytics'))
        && (!cats.marketing || (used.has('marketing') && config.documentsReady));
    const adapters = new Map(), running = new Map(), failures = new Map();
    let choice = null, categories = none(), generation = 0, timer, lastFocus;
    let memoryOnly = false, reloadSafe = true, reloadNeeded = false, reloadTimer, pendingGrant = 0;
    const blockCookie = encodeURIComponent(key) + '-withdrawn';
    let queue = config.preview ? [] : read(queueKey);
    queue = Array.isArray(queue) ? queue.filter(x => x && x.event && uuidPattern.test(x.event.event_id) && Number.isInteger(x.attempts) && x.attempts < 3).slice(-10) : [];
    let retryTimer, flushing = false;
    function status(text) { root.querySelector('.bisclet-status').textContent = text; }
    function updateNotice() {
        if (!notice) return;
        const decided = choice && !choice.pending && choice.recorded !== false;
        notice.hidden = !!decided || !root.hidden || dismissed || read(noticeKey) > Date.now();
    }
    function dismissNotice() {
        notice.hidden = true;
        dismissed = true;
        if (!config.preview) write(noticeKey, Date.now() + config.days * 86400000);
    }
    if (notice) notice.querySelector('[data-bisclet-dismiss]').addEventListener('click', dismissNotice);
    function readerReceipt() {
        if (!config.choiceCookie) return '';
        try {
            const prefix = config.choiceCookie + '=';
            const cookie = document.cookie.split(';').map(item => item.trim()).find(item => item.startsWith(prefix));
            return cookie ? cookie.slice(prefix.length) : '';
        } catch (_) { return ''; }
    }
    function readerPermits(saved) {
        if (!config.choiceCookie || !(saved.analytics || saved.marketing)) return true;
        const token = readerReceipt();
        if (!token) return !config.readerRequired;
        const limit = /\.r([01])([01])$/.exec(token);
        return !limit || ((!saved.analytics || limit[1] === '1') && (!saved.marketing || limit[2] === '1'));
    }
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
        if (notice && !next.categories.analytics) {
            setBlockCookie(config.days * 86400);
            reloadSafe = blockedByCookie() === true;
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
            && (!(c.categories.analytics || c.categories.marketing) || (c.recorded === true && grantAllowed(c.categories))));
    }
    function updateSaveButton() {
        const save = root.querySelector('[data-bisclet-save]');
        if (!save) return;
        const needsChoice = choice ? choice.pending || choice.recorded === false : !notice;
        const changed = needsChoice || Array.from(root.querySelectorAll('[data-bisclet-category]')).some(input => {
            return !input.disabled && input.checked !== !!categories[input.dataset.biscletCategory];
        });
        save.hidden = !changed;
    }
    function renderCheckmarks() {
        root.querySelectorAll('[data-bisclet-category]').forEach(input => {
            const category = input.dataset.biscletCategory;
            const allowed = categoryAllowed(category);
            input.disabled = !allowed;
            input.checked = allowed && ((!choice && !notice) || categories[category]);
        });
        root.querySelector('[data-bisclet-revoke]').hidden = !(categories.analytics || categories.marketing || pendingGrant);
        root.querySelector('.bisclet-actions').hidden = !root.querySelector('#bisclet-details').hidden;
        updateSaveButton();
    }
    function choiceSummary() {
        if (!categories.analytics && !categories.marketing) return config.messages.essentialOnly || config.messages.saved;
        const names = Array.from(root.querySelectorAll('.bisclet-category input[type=checkbox]'))
            .filter(input => categories[input.dataset.biscletCategory || 'necessary'])
            .map(input => input.labels[0].textContent.trim());
        return (config.messages.allowedCategories || config.messages.saved).replace('%s', () => names.join(', '));
    }
    function open(details) {
        if (notice) notice.hidden = true;
        lastFocus = document.activeElement; root.hidden = false;
        root.querySelector('#bisclet-details').hidden = !details;
        root.querySelector('[data-bisclet-customize]').setAttribute('aria-expanded', String(!!details));
        renderCheckmarks();
        if (choice && !choice.pending && !queue.some(item => item.event.event_id === choice.event_id)) {
            status(memoryOnly ? config.messages.pageOnly : choiceSummary());
        }
        root.querySelector('[data-bisclet-close]').focus({ preventScroll: true });
    }
    function close() { root.hidden = true; updateNotice(); if (lastFocus && lastFocus.isConnected) lastFocus.focus({ preventScroll: true }); }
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
        const previous = categories;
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
                } else if (previous[service.category] && service.stop === 'reload' && !adapter) {
                    needsReload = true;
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
            // A site default is not an explicit grant for other plugins.
            const statistics = categories.analytics && (!notice || choice?.recorded === true);
            for (const [name, value] of Object.entries({ functional: true, preferences: false, statistics, 'statistics-anonymous': statistics, marketing: categories.marketing })) {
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
        if (config.preview) {
            choice = null; categories = none();
            if (notice) notice.hidden = dismissed || !root.hidden;
            else root.hidden = false;
            return;
        }
        const blocked = blockedByCookie();
        const saved = memoryOnly ? choice : (blocked === false ? read(key) : null);
        if (valid(saved) && (memoryOnly || readerPermits(saved.categories))) {
            const changed = !choice || choice.event_id !== saved.event_id || choice.pending !== saved.pending || choice.recorded !== saved.recorded
                || categories.analytics !== saved.categories.analytics || categories.marketing !== saved.categories.marketing;
            const editing = !root.hidden && !root.querySelector('#bisclet-details').hidden;
            choice = saved; sync(saved.categories); armExpiry();
            // Preserve a draft on focus or history navigation unless the saved choice actually changed.
            if (changed) renderCheckmarks();
            if (!notice && (saved.pending || saved.recorded === false) && !pendingGrant) {
                root.hidden = false;
                status(config.messages.unconfirmed);
            } else if (changed && editing) {
                status(memoryOnly ? config.messages.pageOnly : choiceSummary());
            } else if (external && !editing && !saved.pending) { root.hidden = true; }
            updateNotice();
            return;
        }
        const hadChoice = !!choice; choice = null; generation++; clearTimeout(timer);
        const defaults = none();
        if (notice) {
            // Preserve a previous refusal even when the version of the notice changes.
            defaults.analytics = blocked === false && !saved?.pending && saved?.recorded !== false
                && saved?.categories?.analytics !== false
                && readerPermits({ analytics: true });
            updateNotice();
        }
        sync(defaults);
        if (hadChoice) { renderCheckmarks(); status(''); }
        if (hadChoice || saved) emit('consent_expired', { categories: { ...defaults } });
        if (!notice) root.hidden = false;
    }
    async function send(event) {
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), 8000);
        try {
            const response = await fetch(config.endpoint, {
                method: 'POST', credentials: 'omit', cache: 'no-store', keepalive: true,
                headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(event), signal: controller.signal
            });
            if (!response.ok) { const error = new Error(response.status === 409 ? config.messages.changed : config.messages.recordFailed); error.permanent = [400, 403, 409].includes(response.status); throw error; }
            const receipt = await response.json();
            if (receipt.recorded !== true || receipt.event_id !== event.event_id || receipt.revision !== event.revision
                || !Number.isInteger(receipt.expires_at) || receipt.expires_at <= Date.now() / 1000
                || receipt.expires_at > Date.now() / 1000 + config.days * 86400 + 300) throw new Error(config.messages.noReceipt);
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
            try {
                const receipt = await send(item.event);
                if (config.choiceCookie && receipt.choice_token && choice && choice.event_id === item.event.event_id) {
                    rememberReceipt(receipt.choice_token, receipt.expires_at);
                }
                queue = queue.filter(x => x !== item);
            }
            catch (error) { if (error.permanent || item.attempts >= 3) queue = queue.filter(x => x !== item); }
            write(queueKey, queue);
        } finally { flushing = false; scheduleRetry(); }
    }
    async function decide(requested, action) {
        if (config.preview) { status(config.messages.preview); return; }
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
        const interim = choice && (reduced.analytics || reduced.marketing) ? { ...choice, categories: reduced } : { ...base, categories: reduced };
        if (grants) interim.pending = true;
        if ((previous.analytics && !next.analytics) || (previous.marketing && !next.marketing) || action === 'revoke') {
            const token = readerReceipt().replace(/\.r[01][01]$/, '');
            if (token) rememberReceipt(token + '.r' + Number(reduced.analytics) + Number(reduced.marketing), Number(token.split('.')[0]));
        }
        pendingGrant = grants ? turn : 0;
        saveChoice(interim);
        scheduleReload();
        // A stop may reload this document before fetch resolves. Persist the
        // refusal retry first, so an interrupted request can be replayed safely.
        if (!grants) enqueue(event);
        sync(reduced); armExpiry();
        if (!grants) renderCheckmarks();
        emit('consent_changed', { categories: { ...reduced }, pending: true, action });
        if ((previous.analytics && !next.analytics) || (previous.marketing && !next.marketing) || action === 'revoke') emit('consent_revoked', { categories: { ...reduced } });
        try {
            if (next.marketing && !config.documentsReady) { status(config.messages.documentsMissing); return; }
            status(grants ? config.messages.saving : config.messages.savingRefusal);
            const receipt = await send(event);
            if (!grants) { queue = queue.filter(item => item.event.event_id !== event.event_id); write(queueKey, queue); }
            if (turn !== generation) return;
            const confirmed = { ...base, categories: next, expires_at: receipt.expires_at };
            // A refusal needs no grant flag. Keep it as small as the interim refusal at the storage quota.
            if (grants) confirmed.recorded = true;
            if (config.choiceCookie && receipt.choice_token) rememberReceipt(receipt.choice_token, receipt.expires_at);
            const persisted = saveChoice(confirmed);
            sync(next); armExpiry(); renderCheckmarks();
            status(persisted ? choiceSummary() : config.messages.pageOnly);
            emit('consent_changed', { categories: { ...next }, pending: false, action });
            if (persisted) close();
        } catch (error) {
            if (turn !== generation) return;
            root.hidden = false;
            const message = grants ? config.messages.grantFailed : config.messages.refusalActive;
            status(message.replace('%s', () => error.message));
        } finally {
            if (pendingGrant === turn) { pendingGrant = 0; scheduleReload(); }
        }
    }
    const metrica = { script: null, started: false,
        start(service, context) {
            if (window.ym || document.querySelector('script[src*="mc.yandex."]')) throw new Error(config.messages.externalCounter);
            return new Promise((resolve, reject) => {
                const script = document.createElement('script'); this.script = script;
                window.ym = function () { (window.ym.a = window.ym.a || []).push(arguments); };
                window.ym.l = Date.now();
                script.async = true; script.src = 'https://mc.yandex.ru/metrika/tag.js'; script.dataset.biscletService = service.id;
                let timeout;
                const stopped = () => { clearTimeout(timeout); script.remove(); resolve(); };
                context.signal.addEventListener('abort', stopped, { once: true });
                timeout = setTimeout(() => { script.remove(); reject(new Error(config.messages.timeout)); }, 10000);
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
                script.onerror = () => { clearTimeout(timeout); script.remove(); reject(new Error(config.messages.loadFailed)); };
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
        if (button.hasAttribute('data-bisclet-open')) { event.preventDefault(); open(true); }
        else if (button.hasAttribute('data-bisclet-close')) close();
        else if (button.hasAttribute('data-bisclet-customize')) open(true);
        else if (button.hasAttribute('data-bisclet-deny')) decide(none(), 'deny');
        else if (button.hasAttribute('data-bisclet-revoke')) decide(none(), 'revoke');
        else if (button.hasAttribute('data-bisclet-allow')) {
            const allowMarketing = used.has('marketing') && (config.documentsReady || !used.has('analytics'));
            decide({ analytics: used.has('analytics'), marketing: allowMarketing }, choice ? 'change' : 'accept');
        }
        else if (button.hasAttribute('data-bisclet-save')) {
            const next = none(); root.querySelectorAll('[data-bisclet-category]').forEach(input => { next[input.dataset.biscletCategory] = input.checked; });
            decide(next, choice ? 'change' : next.analytics || next.marketing ? 'accept' : 'deny');
        }
    });
    root.addEventListener('change', event => { if (event.target.matches('[data-bisclet-category]')) updateSaveButton(); });
    root.addEventListener('keydown', event => { if (event.key === 'Escape') { event.preventDefault(); close(); } });
    window.addEventListener('storage', event => {
        if (notice && event.key === noticeKey && read(noticeKey) > Date.now()) notice.hidden = true;
        if (event.key === key || event.key === null) {
            generation++; pendingGrant = 0; memoryOnly = false; refresh(true); scheduleReload();
        }
    });
    document.addEventListener('visibilitychange', () => { if (!document.hidden) { refresh(); scheduleRetry(); } });
    window.addEventListener('pageshow', event => { if (event.persisted) refresh(); });
    window.addEventListener('online', scheduleRetry);
    function rememberReceipt(token, expiry) {
        try {
            document.cookie = config.choiceCookie + '=' + token + '; Path=/; SameSite=Lax; Expires=' + new Date(expiry * 1000).toUTCString() + (location.protocol === 'https:' ? '; Secure' : '');
        } catch (_) { /* Optional services still follow the normal storage and withdrawal rules. */ }
    }
    const reader = config.readerChoice;
    if (!config.preview && reader && valid(reader.choice)) {
        // Never import a stale response or a different browser's cached preferences.
        try {
            if (document.cookie.split(';').some(item => item.trim() === config.choiceCookie + '=' + reader.cookie)) {
                saveChoice(reader.choice);
                rememberReceipt(reader.ack, reader.choice.expires_at);
            }
        } catch (_) { /* The unconfirmed browser stays on essential services. */ }
    }
    refresh(); renderCheckmarks(); scheduleRetry();
    emit('consent_ready', { categories: { ...categories } });
}());
