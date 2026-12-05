import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const source = readFileSync(new URL('../../public/js/exam-submission.js', import.meta.url), 'utf8');

function setup({ remainingMs = () => 60_000, fetchAnswer } = {}) {
    const requests = [];
    const timers = new Map();
    const input = Object.assign(new EventTarget(), {
        dataset: { saveUrl: '/answers/1' }, tagName: 'INPUT', type: 'radio', value: 'A',
    });
    const window = new EventTarget();
    const retryButton = Object.assign(new EventTarget(), { hidden: true });
    const status = { classList: { add() {}, remove() {} } };
    let timerId = 0;

    runInNewContext(source, {
        window,
        document: { addEventListener() {}, querySelector: () => ({ content: 'token' }) },
        setTimeout(callback, delay) {
            timers.set(++timerId, { callback, delay });
            return timerId;
        },
        clearTimeout: id => timers.delete(id),
        fetch: async (url, { body }) => {
            requests.push(JSON.parse(body).answer);
            if (fetchAnswer) return fetchAnswer(requests.at(-1));
            return { ok: true, json: async () => ({ saved: true, saved_at: '09:00:00' }) };
        },
    });

    const edit = (value, event = 'change') => {
        input.value = value;
        input.dispatchEvent(new Event(event));
    };
    const runTimer = delay => {
        const scheduled = [...timers].find(([, timer]) => timer.delay === delay);
        assert.ok(scheduled, 'Expected a scheduled save');
        timers.delete(scheduled[0]);
        scheduled[1].callback();
    };

    return {
        input, edit, runTimer, requests, retryButton,
        ...window.bindExamAutosave({ inputs: [input], status, retryButton, remainingMs }),
    };
}

test('rapid edits to one question save only the latest value and skip acknowledged duplicates', async () => {
    const exam = setup();

    exam.edit('A');
    exam.edit('B');
    assert.deepEqual(exam.requests, []);

    exam.runTimer(180);
    await exam.flushAnswers();
    assert.deepEqual(exam.requests, ['B']);

    exam.edit('B');
    await exam.flushAnswers();
    assert.deepEqual(exam.requests, ['B']);
    assert.equal(exam.pending.size, 0);
});

test('a newer answer survives acknowledgement of an earlier request', async () => {
    let acknowledge;
    const exam = setup({
        fetchAnswer: answer => answer === 'A'
            ? new Promise(resolve => { acknowledge = resolve; })
            : { ok: true, json: async () => ({ saved: true }) },
    });

    exam.edit('A');
    exam.runTimer(180);
    exam.edit('B');
    acknowledge({ ok: true, json: async () => ({ saved: true }) });
    await exam.flushAnswers();

    assert.deepEqual(exam.requests, ['A', 'B']);
    assert.equal(exam.pending.size, 0);
});

test('the final seconds save immediately and a retry waits for explicit server confirmation', async () => {
    let first = true;
    const exam = setup({
        remainingMs: () => 1500,
        fetchAnswer: () => {
            const saved = !first;
            first = false;
            return { ok: true, json: async () => ({ saved }) };
        },
    });

    exam.edit('A');
    assert.deepEqual(exam.requests, ['A']);
    await exam.flushAnswers();
    assert.equal(exam.pending.size, 1);
    assert.equal(exam.retryButton.hidden, false);

    await exam.flushAnswers();
    assert.deepEqual(exam.requests, ['A', 'A']);
    assert.equal(exam.pending.size, 0);
    assert.equal(exam.retryButton.hidden, true);
});
