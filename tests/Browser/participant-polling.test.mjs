import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import test from 'node:test';
import {runInNewContext} from 'node:vm';

const pollingScript = readFileSync(new URL('../../public/js/participant-polling.js', import.meta.url), 'utf8');

test('participant polling pauses when hidden, avoids overlaps, and limits the request to 50 rows', async () => {
    const window = {location: {origin: 'https://cbt.example'}};
    const document = {hidden: false, addEventListener: (_, handler) => { document.changeVisibility = handler; }};
    let time = 0;
    let tick;
    let finishRequest;
    const requests = [];
    const updates = [];
    const rows = Array.from({length: 80}, (_, i) => ({
        dataset: {assignment: String(i + 1)},
        getBoundingClientRect: () => ({bottom: i < 25 ? -1 : 100}),
    }));

    runInNewContext(pollingScript, {
        window, document, URL, AbortController,
        Date: {now: () => time},
        setInterval: (handler, interval) => {
            assert.equal(interval, 30000);
            tick = handler;
        },
        setTimeout: () => 1,
        clearTimeout: () => {},
        fetch: (url, options) => {
            requests.push({url, options});
            return new Promise((resolve) => { finishRequest = resolve; });
        },
    });

    window.startParticipantPolling({
        url: '/progress?class=all', rows, parameter: 'assignment_ids', rowKey: 'assignment',
        update: (data, visible) => updates.push({data, visible}),
    });
    time = 29999;
    await tick();
    assert.equal(requests.length, 0);

    document.hidden = true;
    time = 60000;
    await tick();
    assert.equal(requests.length, 0);

    document.hidden = false;
    const refresh = document.changeVisibility();
    assert.equal(requests.length, 1);
    assert.equal(requests[0].url.searchParams.get('class'), 'all');
    assert.deepEqual(requests[0].url.searchParams.getAll('assignment_ids[]'), rows.slice(25, 75).map((row) => row.dataset.assignment));
    assert.equal(requests[0].options.cache, 'no-store');

    time = 90000;
    await tick();
    assert.equal(requests.length, 1);
    finishRequest({ok: true, json: async () => ({statistics: {total: 80}})});
    await refresh;
    assert.equal(updates[0].data.statistics.total, 80);
    assert.equal(updates[0].visible.length, 50);
});

test('activity polling supports 60 seconds and keeps the selected day, class, and page', async () => {
    const window = {location: {origin: 'https://cbt.example'}};
    const document = {hidden: false, addEventListener: () => {}};
    let time = 0;
    let tick;
    let requestedUrl;
    let updatedHtml;

    runInNewContext(pollingScript, {
        window, document, URL, AbortController,
        Date: {now: () => time},
        setInterval: (handler, interval) => {
            assert.equal(interval, 60000);
            tick = handler;
        },
        setTimeout: () => 1,
        clearTimeout: () => {},
        fetch: async (url) => {
            requestedUrl = url;
            return {ok: true, json: async () => ({html: '<table></table>'})};
        },
    });
    window.startParticipantPolling({
        url: '/operations/activity?weekday=1&activity_class_id=3&attempts_page=2',
        interval: 60000,
        update: (data) => { updatedHtml = data.html; },
    });

    time = 30000;
    await tick();
    assert.equal(requestedUrl, undefined);
    time = 60000;
    await tick();
    assert.equal(requestedUrl.search, '?weekday=1&activity_class_id=3&attempts_page=2');
    assert.equal(updatedHtml, '<table></table>');
});
