import { readFileSync } from 'node:fs';
import vm from 'node:vm';
import assert from 'node:assert/strict';
import test from 'node:test';

const script = readFileSync(new URL('../../public/js/exam-security.js', import.meta.url), 'utf8');
function element(extra = {}) {
    return { listeners: {}, style: {}, hidden: false, disabled: false, textContent: '',
        addEventListener(name, listener) { this.listeners[name] = listener; }, ...extra };
}
const settle = () => new Promise(resolve => setImmediate(resolve));
function setup({ supported = true, denied = false, initiallyLocked = false, storage = new Map(), prepared = true, oldBrowser = false, memory = 8, fakeTimeouts = false, native = false, limit = 2 } = {}) {
    let focused = true;
    const root = element({ dataset: { stateUrl: '/state', eventUrl: '/events', indexUrl: '/exams', attemptId: '1', locked: initiallyLocked ? '1' : '0', violationLimit: String(limit) } });
    const nodes = Object.fromEntries(['security-panel', 'security-title', 'security-message', 'security-network', 'security-continue', 'security-count'].map(id => [id, element()]));
    nodes['security-gesture-notice'] = element({hidden: true});
    nodes['exam-security'] = root;
    nodes['exam-device-ready'] = element({checked: prepared, focus() { this.focused = true; }});
    nodes['exam-lite-mode'] = element({checked: false});
    nodes['exam-content'] = initiallyLocked ? null : element({ hidden: true, disabled: true, contains: () => true });
    const doc = { ...element(), hidden: false, fullscreenEnabled: supported, fullscreenElement: null,
        activeElement: null, hasFocus: () => focused,
        dispatchEvent(event) { this.listeners[event.type]?.(event); },
        getElementById: id => nodes[id], querySelector: () => ({ content: 'csrf' }) };
    const win = { ...element(), dispatched: [], innerWidth: 1080, innerHeight: 1920, devicePixelRatio: 2,
        screen: { width: 1080, height: 1920, availWidth: 1080, availHeight: 1920 },
        visualViewport: element({ width: 1080, height: 1920 }),
        history: { pushes: 0, pushState() { this.pushes++; } },
        location: { href: '/attempts/1', reloads: 0, reload() { this.reloads++; }, replace(url) { this.replaced = url; } },
        dispatchEvent(event) { this.dispatched.push(event.type); } };
    doc.documentElement = { requestFullscreen: async () => {
        if (denied) throw Error('denied');
        doc.fullscreenElement = doc.documentElement;
        doc.listeners.fullscreenchange();
    }, style: {}, dataset: {} };
    const navigator = { userAgent: native ? 'Android SISMobile/1.4.0 SISExamNative/1' : 'Browser', deviceMemory: memory, hardwareConcurrency: 8, onLine: true };
    const page = { nodes, doc, win, navigator, posts: [], requests: [], fail: false, hang: false, storage, state: {
        status: 'in_progress', locked: initiallyLocked, enabled: true, violations: initiallyLocked ? limit : 0, limit,
        deadline: '2026-09-04T11:00:00Z', server_time: '2026-09-04T10:00:00Z',
    } };
    let sequence = 0;
    const processed = new Set();
    const timeouts = new Map();
    win.crypto = oldBrowser ? {getRandomValues(bytes) { bytes.fill(1); bytes[0] = ++sequence; return bytes; }}
        : {randomUUID: () => `00000000-0000-4000-8000-${String(++sequence).padStart(12, '0')}`};
    const math = Object.create(Math);
    math.random = () => 0;
    vm.runInNewContext(script, { document: doc, window: win, navigator, Math: math, Uint8Array, performance: { now: () => 0 },
        localStorage: { getItem: key => storage.get(key), setItem: (key, value) => storage.set(key, value) },
        crypto: { randomUUID: () => `00000000-0000-4000-8000-${String(++sequence).padStart(12, '0')}` },
        Event: class { constructor(type) { this.type = type; } },
        setInterval: () => {},
        setTimeout: fakeTimeouts ? (callback, ms) => { const id = Symbol(); timeouts.set(id, {callback, ms}); return id; }
            : (callback, ms) => setTimeout(callback, ms).unref(),
        clearTimeout: fakeTimeouts ? id => timeouts.delete(id) : clearTimeout,
        AbortController: oldBrowser ? undefined : AbortController,
        fetch: async (url, options) => {
            page.requests.push(url);
            if (page.hang) return new Promise(() => {});
            if (url === '/events') page.posts.push(JSON.parse(options.body));
            if (page.fail) throw Error('offline');
            if (page.httpError) return { ok: false, status: page.httpError, headers: { get: () => page.retryAfter } };
            if (page.redirected) return { ok: true, redirected: true };
            if (url === '/events') {
                const event = JSON.parse(options.body);
                if (!processed.has(event.event_id)) {
                    processed.add(event.event_id);
                    if (event.category !== 'gesture_warning') {
                        page.state.violations = Math.min(limit, page.state.violations + 1);
                        page.state.locked = page.state.violations >= limit;
                    }
                }
            }
            return { ok: true, json: async () => page.invalidState ? {} : ({ ...page.state }) };
        },
    });
    page.timers = () => [...timeouts.values()].map(timer => timer.ms);
    page.fireTimeout = ms => { for (const [id, timeout] of timeouts) { if (timeout.ms === ms) { timeouts.delete(id); timeout.callback(); } } };
    page.enter = () => nodes['security-continue'].listeners.click();
    page.setFocus = value => { focused = value; };
    return page;
}

test('Android exam mode reports supported native events once through the CBT queue', async () => {
    const page = setup({ native: true });
    await page.enter();
    assert.equal(page.doc.fullscreenElement, null);
    assert.equal(page.win.examSecurity.isBlocked(), false);

    page.win.examSecurity.reportNative('unknown');
    page.win.examSecurity.pause();
    page.win.examSecurity.reportNative('window_blur');
    page.win.examSecurity.returnToExam();
    assert.equal(page.posts.length, 0);

    page.win.examSecurity.reportNative('system_gesture');
    page.doc.hidden = true;
    page.doc.listeners.visibilitychange();
    await settle();
    assert.equal(page.posts.length, 1);
    assert.equal(page.posts[0].category, 'system_gesture');
    assert.equal(page.state.violations, 1);

    page.doc.hidden = false;
    await page.enter();
    page.win.examSecurity.reportNative('navigation_attempt');
    await settle();
    assert.equal(page.posts.length, 2);
    assert.equal(page.state.locked, true);
});

test('the Android report entry point is inactive in a normal browser', async () => {
    const page = setup();
    await page.enter();
    page.win.examSecurity.reportNative('navigation_attempt');
    await settle();
    assert.equal(page.posts.length, 0);
});

test('fullscreen and hidden signals from one departure are only sent once', async () => {
    const page = setup();
    await page.enter();
    assert.equal(page.win.examSecurity.isBlocked(), false);
    page.doc.hidden = true;
    page.doc.listeners.visibilitychange();
    page.doc.fullscreenElement = null;
    page.doc.listeners.fullscreenchange();
    await settle();
    assert.equal(page.posts.length, 1);
    assert.deepEqual(page.requests, ['/state', '/events']);
    assert.equal(page.state.violations, 1);
    assert.equal(page.win.examSecurity.isBlocked(), true);
});

test('second departure locks and a confirmation cannot unlock the server state', async () => {
    const page = setup();
    await page.enter();
    page.doc.fullscreenElement = null;
    page.doc.listeners.fullscreenchange();
    await settle();
    await page.enter();
    page.doc.fullscreenElement = null;
    page.doc.listeners.fullscreenchange();
    await settle();
    assert.equal(page.state.locked, true);
    await page.enter();
    assert.equal(page.nodes['exam-content'].hidden, true);
    assert.equal(page.nodes['exam-content'].disabled, true);
    assert.equal(page.win.examSecurity.isBlocked(), true);
});

test('offline event retains its ID for retry without adding connection violations', async () => {
    const page = setup();
    await page.enter();
    page.fail = true;
    page.doc.hidden = true;
    page.doc.listeners.visibilitychange();
    await settle();
    const eventId = page.posts[0].event_id;
    assert.equal(page.state.violations, 0);
    assert.equal(page.win.examSecurity.isBlocked(), true);
    assert.equal(JSON.parse(page.storage.get('exam-security:1'))[0].event_id, eventId);
    page.fail = false;
    page.doc.hidden = false;
    await page.enter();
    assert.equal(page.posts[1].event_id, eventId);
    assert.equal(page.state.violations, 1);
    assert.equal(page.win.examSecurity.isBlocked(), false);
});

test('reloading restores an undelivered event with the same ID', async () => {
    const id = '00000000-0000-4000-8000-000000000009';
    const page = setup({ storage: new Map([['exam-security:1', JSON.stringify([{ event_id: id, category: 'tab_hidden' }])]]) });
    await settle();
    assert.equal(page.posts[0].event_id, id);
    assert.equal(page.state.violations, 1);
});

test('at a limit of one, a queued gesture warning does not displace a recorded departure', async () => {
    const events = [
        { event_id: '00000000-0000-4000-8000-000000000008', category: 'gesture_warning' },
        { event_id: '00000000-0000-4000-8000-000000000009', category: 'tab_hidden' },
    ];
    const page = setup({ limit: 1, storage: new Map([['exam-security:1', JSON.stringify(events)]]) });
    await settle();
    assert.equal(page.posts[0].category, 'tab_hidden');
    assert.equal(page.state.violations, 1);
    assert.equal(page.state.locked, true);
});

test('unsupported fullscreen falls back to visibility; rejected permission is not a violation', async () => {
    const unsupported = setup({ supported: false });
    await unsupported.enter();
    assert.equal(unsupported.win.examSecurity.isBlocked(), false);
    assert.equal(unsupported.state.violations, 0);
    const denied = setup({ denied: true });
    await denied.enter();
    assert.equal(denied.win.examSecurity.isBlocked(), true);
    assert.equal(denied.posts.length, 0);
});

test('intentional submission confirmation does not count a fullscreen exit', async () => {
    const page = setup();
    await page.enter();
    page.win.examSecurity.pause();
    page.doc.fullscreenElement = null;
    page.doc.listeners.fullscreenchange();
    page.win.examSecurity.returnToExam();
    assert.equal(page.posts.length, 0);
    assert.equal(page.win.examSecurity.isBlocked(), true);
});

test('sustained loss of window focus is still reported', async () => {
    const page = setup({fakeTimeouts: true});
    await page.enter();
    page.setFocus(false);
    page.win.listeners.blur();
    page.fireTimeout(600);
    assert.equal(page.posts.length, 0);
    page.fireTimeout(1200);
    await settle();
    assert.equal(page.posts[0].category, 'window_blur');
    assert.equal(page.state.violations, 1);
});

test('a large viewport reduction is reported as possible split screen', async () => {
    const page = setup();
    await page.enter();
    page.win.innerWidth = 600;
    page.win.listeners.resize();
    await new Promise(resolve => setTimeout(resolve, 700));
    await settle();
    assert.equal(page.posts[0].category, 'viewport_change');
    assert.equal(page.posts[0].context.viewport_width, 600);
    assert.equal(page.state.violations, 1);
});

test('locked page reloads only when a supervisor releases it and redirects when finalized', async () => {
    const page = setup({ initiallyLocked: true });
    await settle();
    page.state.locked = false;
    await page.win.examSecurity.check();
    assert.equal(page.win.location.reloads, 1);
    page.state.status = 'submitted';
    await page.win.examSecurity.check();
    assert.equal(page.win.location.replaced, '/exams');
});

test('device preparation must be confirmed before entering exam mode', async () => {
    const page = setup({prepared: false});
    await page.enter();
    assert.equal(page.win.examSecurity.isBlocked(), true);
    assert.equal(page.doc.fullscreenElement, null);
    assert.equal(page.posts.length, 0);
    assert.ok(page.nodes['security-network'].textContent.includes('Centang kesiapan'));
    page.nodes['exam-device-ready'].checked = true;
    await page.enter();
    assert.equal(page.win.examSecurity.isBlocked(), false);
});

test('older browsers send valid persistent event IDs without randomUUID or AbortController', async () => {
    const page = setup({oldBrowser: true});
    await page.enter();
    page.fail = true;
    page.doc.hidden = true;
    page.doc.listeners.visibilitychange();
    await settle();
    const id = page.posts[0].event_id;
    assert.match(id, /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/);
    page.fail = false;
    page.doc.hidden = false;
    await page.enter();
    assert.equal(page.posts[1].event_id, id);
    assert.equal(page.state.violations, 1);
    assert.equal(page.win.examSecurity.isBlocked(), false);
});

test('light mode reduces effects automatically and can be selected manually', async () => {
    const page = setup({memory: 2});
    assert.equal(page.doc.documentElement.dataset.examLite, '1');
    assert.equal(page.nodes['exam-lite-mode'].checked, true);
    page.nodes['exam-lite-mode'].checked = false;
    page.nodes['exam-lite-mode'].listeners.change();
    assert.equal(page.doc.documentElement.dataset.examLite, '0');
    await page.enter();
    page.doc.hidden = true;
    page.doc.listeners.visibilitychange();
    await settle();
    assert.equal(page.state.violations, 1);
});

test('typing and keyboard closure do not count as split screen but width reduction still does', async () => {
    const page = setup();
    await page.enter();
    page.doc.activeElement = {tagName: 'TEXTAREA'};
    page.doc.listeners.focusin();
    page.win.innerHeight = 950;
    page.win.listeners.resize();
    await new Promise(resolve => setTimeout(resolve, 700));
    assert.equal(page.posts.length, 0);
    page.doc.activeElement = null;
    page.doc.listeners.focusout();
    page.win.listeners.resize();
    await new Promise(resolve => setTimeout(resolve, 700));
    assert.equal(page.posts.length, 0);
    page.doc.activeElement = {tagName: 'TEXTAREA'};
    page.win.innerWidth = 600;
    page.win.listeners.resize();
    await new Promise(resolve => setTimeout(resolve, 700));
    await settle();
    assert.equal(page.posts[0].category, 'viewport_change');
});

test('brief focus loss, ordinary scrolling and multi-touch do not generate warnings', async () => {
    const page = setup({fakeTimeouts: true});
    await page.enter();
    page.setFocus(false);
    page.win.listeners.blur();
    page.setFocus(true);
    page.win.listeners.focus();
    page.fireTimeout(1200);

    const touch = (type, ...positions) => page.doc.dispatchEvent({
        type, touches: positions.map(clientY => ({clientX: 100, clientY})),
    });
    touch('touchstart', 95);
    touch('touchmove', 20);
    touch('touchcancel');
    touch('touchstart', 8, 32);
    touch('touchend');

    await settle();
    assert.equal(page.posts.length, 0);
    assert.equal(page.win.examSecurity.isBlocked(), false);
});

test('a swipe from a screen edge warns first while leaving exam answers available', async () => {
    const page = setup({fakeTimeouts: true});
    await page.enter();
    page.fail = true;
    page.doc.dispatchEvent({type: 'touchstart', touches: [{clientX: 100, clientY: 8}]});
    page.doc.dispatchEvent({type: 'touchmove', touches: [{clientX: 102, clientY: 58}]});
    await settle();
    assert.equal(page.posts[0].category, 'gesture_warning');
    assert.match(page.nodes['security-gesture-notice'].textContent, /Tetap di layar ujian/);
    assert.equal(page.nodes['security-gesture-notice'].hidden, false);
    assert.equal(page.win.examSecurity.isBlocked(), false);

    page.fail = false;
    await page.win.examSecurity.check();
    assert.equal(page.posts[1].event_id, page.posts[0].event_id);
    assert.equal(page.state.violations, 0);

    page.doc.hidden = true;
    page.doc.listeners.visibilitychange();
    await settle();
    assert.equal(page.posts[2].category, 'tab_hidden');
    assert.equal(page.state.violations, 1);
});

test('visual viewport changes and rotation avoid false positives while layout shrink still counts', async () => {
    const page = setup({fakeTimeouts: true});
    await page.enter();
    page.win.visualViewport.width = 540;
    page.win.visualViewport.height = 960;
    page.win.visualViewport.listeners.resize?.();
    page.win.listeners.resize();
    page.fireTimeout(650);
    assert.equal(page.posts.length, 0);

    page.win.listeners.orientationchange();
    page.win.innerWidth = 1920;
    page.win.innerHeight = 1080;
    page.win.listeners.resize();
    page.fireTimeout(650);
    page.fireTimeout(2000);
    page.win.listeners.resize();
    page.fireTimeout(650);
    assert.equal(page.posts.length, 0);

    page.win.innerWidth = 1000;
    page.win.listeners.resize();
    page.fireTimeout(650);
    await settle();
    assert.equal(page.posts[0].category, 'viewport_change');
    assert.equal(page.posts[0].context.viewport_width, 1000);
});

test('page departure is retained and a bfcache restore gates questions until confirmed', async () => {
    const page = setup();
    await page.enter();
    page.win.listeners.pagehide();
    await settle();
    assert.equal(page.posts[0].category, 'navigation_attempt');
    page.win.listeners.pageshow({persisted: true});
    await settle();
    assert.equal(page.nodes['exam-content'].hidden, true);
    assert.equal(page.win.examSecurity.isBlocked(), true);
    await page.enter();
    assert.equal(page.win.examSecurity.isBlocked(), false);
});

test('network timeouts on older browsers can be retried without counting a violation', async () => {
    const page = setup({oldBrowser: true, fakeTimeouts: true});
    page.hang = true;
    const entering = page.enter();
    await settle();
    page.fireTimeout(15000);
    await entering;
    assert.equal(page.win.examSecurity.isBlocked(), true);
    assert.equal(page.state.violations, 0);
    page.hang = false;
    await page.enter();
    assert.equal(page.win.examSecurity.isBlocked(), false);
});

test('a waiting student makes no periodic requests until they enter exam mode', async () => {
    const page = setup({ fakeTimeouts: true });
    page.win.listeners.online();
    page.doc.listeners.visibilitychange();
    assert.deepEqual(page.requests, []);
    assert.deepEqual(page.timers(), []);

    await page.enter();
    assert.deepEqual(page.requests, ['/state']);
    assert.deepEqual(page.timers(), [35000]);
    page.fireTimeout(35000);
    await settle();
    assert.deepEqual(page.requests, ['/state', '/state']);
});

test('server errors back off and confirmed recovery asks the student to resume', async () => {
    const page = setup({ fakeTimeouts: true });
    await page.enter();
    page.httpError = 502;
    page.fireTimeout(35000);
    await settle();
    assert.deepEqual(page.timers(), [8000]);
    assert.equal(page.win.examSecurity.isBlocked(), false);

    page.fireTimeout(8000);
    await settle();
    assert.match(page.nodes['security-network'].textContent, /memeriksa lagi secara otomatis/);
    assert.equal(page.win.examSecurity.isBlocked(), true);
    assert.deepEqual(page.timers(), [16000]);
    page.httpError = null;
    page.fireTimeout(16000);
    await settle();
    assert.match(page.nodes['security-title'].textContent, /Sambungan ke server pulih/);
    assert.equal(page.win.examSecurity.isBlocked(), true);
    assert.deepEqual(page.timers(), []);
    await page.enter();
    assert.equal(page.win.examSecurity.isBlocked(), false);
    assert.equal(page.state.violations, 0);
});

test('one failed background request recovers without interrupting an accepted exam', async () => {
    const page = setup({ fakeTimeouts: true });
    await page.enter();
    page.httpError = 503;
    page.fireTimeout(35000);
    await settle();
    assert.equal(page.nodes['exam-content'].hidden, false);
    page.httpError = null;
    page.fireTimeout(8000);
    await settle();
    assert.equal(page.win.examSecurity.isBlocked(), false);
    assert.equal(page.state.violations, 0);
    assert.deepEqual(page.timers(), [35000]);
});

test('background checks respect the retry delay sent by the rate limiter', async () => {
    const page = setup({ fakeTimeouts: true });
    page.httpError = 429;
    page.retryAfter = '45';
    await page.enter();
    page.win.listeners.online();
    assert.deepEqual(page.timers(), [45000]);
    assert.equal(page.requests.length, 1);
});

test('an expired login needs intervention instead of repeated background requests', async () => {
    const page = setup({ fakeTimeouts: true });
    page.redirected = true;
    await page.enter();
    page.win.listeners.online();
    assert.match(page.nodes['security-network'].textContent, /Panggil pengawas/);
    assert.deepEqual(page.timers(), []);
    assert.equal(page.win.examSecurity.isBlocked(), true);
    assert.equal(page.requests.length, 1);
});

test('offline mode waits for connectivity without unblocking questions or adding an incident', async () => {
    const page = setup({ fakeTimeouts: true });
    await page.enter();
    page.navigator.onLine = false;
    page.win.listeners.offline();
    assert.deepEqual(page.timers(), []);
    assert.equal(page.win.examSecurity.isBlocked(), true);
    assert.deepEqual(page.requests, ['/state']);
    assert.equal(page.posts.length, 0);

    page.navigator.onLine = true;
    page.win.listeners.online();
    assert.deepEqual(page.timers(), [1000]);
    page.fireTimeout(1000);
    await settle();
    assert.match(page.nodes['security-title'].textContent, /Sambungan ke server pulih/);
});

test('a malformed incident response retains the incident for idempotent delivery', async () => {
    const page = setup({ fakeTimeouts: true });
    await page.enter();
    page.invalidState = true;
    page.doc.fullscreenElement = null;
    page.doc.listeners.fullscreenchange();
    await settle();
    const event = JSON.parse(page.storage.get('exam-security:1'))[0];
    assert.equal(event.event_id, page.posts[0].event_id);
    assert.equal(page.win.examSecurity.isBlocked(), true);

    page.invalidState = false;
    page.fireTimeout(8000);
    await settle();
    assert.equal(page.posts[1].event_id, event.event_id);
    assert.equal(page.state.violations, 1);
    assert.equal(page.win.examSecurity.isBlocked(), true);
});
