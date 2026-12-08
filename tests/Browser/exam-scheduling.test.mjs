import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const script = readFileSync(new URL('../../public/js/exam-scheduling.js', import.meta.url), 'utf8');

function timeInput(value = '') {
    return {
        value,
        get valueAsNumber() { return this.value ? Date.parse(this.value + 'Z') : NaN; },
        addEventListener(event, listener) { this[event] = listener; },
        setCustomValidity(message) { this.message = message; },
        change(value) { this.value = value; this.input(); },
    };
}

function schedule(start, end) {
    const fields = {
        '[name="starts_at"]': timeInput(start),
        '[name="ends_at"]': timeInput(end),
        '[data-session-duration]': { textContent: '' },
    };
    return {
        start: fields['[name="starts_at"]'],
        end: fields['[name="ends_at"]'],
        duration: fields['[data-session-duration]'],
        dataset: {minDuration: '10', maxDuration: '600'},
        querySelector: selector => fields[selector],
    };
}

test('each schedule previews its own duration and rejects invalid end times', () => {
    const editable = schedule('2026-11-25T08:00', '2026-11-25T09:15');
    const other = schedule('2026-11-25T13:00', '2026-11-25T14:00');
    vm.runInNewContext(script, {document: {querySelectorAll: selector => selector === '[data-session-window]' ? [editable, other] : []}});

    assert.equal(editable.duration.textContent, '75 menit');
    editable.start.change('2026-11-25T08:30');
    assert.equal(editable.duration.textContent, '45 menit');
    editable.end.change('2026-11-25T08:00');
    assert.match(editable.end.message, /setelah waktu mulai/);
    editable.end.change('2026-11-26T01:00');
    assert.match(editable.end.message, /sama dengan tanggal mulai/);
    editable.end.change('2026-11-25T08:40:30');
    assert.match(editable.end.message, /10–600 menit penuh/);
    editable.end.change('');
    assert.equal(editable.duration.textContent, '—');
    editable.end.change('2026-11-25T09:20');
    assert.equal(editable.duration.textContent, '50 menit');
    assert.equal(editable.end.message, '');
    assert.equal(other.duration.textContent, '60 menit');
});

test('makeup destinations follow the participant component and exclude their current session', () => {
    const choice = (value, component, currentSession = '') => ({value, dataset: {component, currentSession}});
    let participantChoice = choice('51', '2', '12');
    const events = {};
    const attendee = {get selectedOptions() { return [participantChoice]; }, addEventListener(_, fn) { events.participant = fn; }};
    const destination = {
        options: [choice('', ''), choice('10', '1'), choice('11', '2'), choice('12', '2')],
        value: '11',
        replaceChildren(...options) { this.options = options; },
        addEventListener(_, fn) { events.destination = fn; },
    };
    const move = {};
    const feedback = {};
    const fields = {
        '[name="assignment_id"]': attendee, '[name="makeup_session_id"]': destination,
        '[type="submit"]': move, '[data-makeup-move-feedback]': feedback,
    };
    const form = {querySelector: selector => fields[selector]};
    vm.runInNewContext(script, {document: {querySelectorAll: selector => selector === '[data-makeup-move]' ? [form] : []}});

    assert.deepEqual(destination.options.map(option => option.value), ['', '11']);
    assert.equal(destination.value, '11');
    assert.equal(move.disabled, false);

    participantChoice = choice('52', '1');
    events.participant();
    assert.deepEqual(destination.options.map(option => option.value), ['', '10']);
    assert.equal(destination.value, '');
    assert.equal(move.disabled, true);
    destination.value = '10';
    events.destination();
    assert.equal(move.disabled, false);

    participantChoice = choice('53', '3');
    events.participant();
    assert.deepEqual(destination.options.map(option => option.value), ['']);
    assert.equal(destination.disabled, true);
    assert.match(feedback.textContent, /Belum ada sesi susulan/);
});
