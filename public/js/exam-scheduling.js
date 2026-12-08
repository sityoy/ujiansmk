document.querySelectorAll('[data-session-window]').forEach(windowFields => {
    const start = windowFields.querySelector('[name="starts_at"]');
    const end = windowFields.querySelector('[name="ends_at"]');
    const output = windowFields.querySelector('[data-session-duration]');
    const kind = windowFields.querySelector('[name="kind"]');
    const makeupField = windowFields.querySelector('[data-makeup-field]');
    const min = Number(windowFields.dataset.minDuration);
    const max = Number(windowFields.dataset.maxDuration);

    function updateDuration() {
        const minutes = (end.valueAsNumber - start.valueAsNumber) / 60000;
        let message = '';
        if (start.value && end.value) {
            if (minutes <= 0) {
                message = 'Waktu selesai harus setelah waktu mulai.';
            } else if (start.value.slice(0, 10) !== end.value.slice(0, 10)) {
                message = 'Tanggal selesai harus sama dengan tanggal mulai.';
            } else if (!Number.isInteger(minutes) || minutes < min || minutes > max) {
                message = `Selisih waktu harus ${min}–${max} menit penuh.`;
            }
        }

        end.setCustomValidity(message);
        output.textContent = message || (Number.isFinite(minutes) ? `${minutes} menit` : '—');
    }

    function updateMakeupField() {
        makeupField.hidden = kind.value !== 'makeup';
        const mode = makeupField.querySelector('select');
        mode.disabled = makeupField.hidden;
        mode.required = !makeupField.hidden;
    }

    if (kind && makeupField) {
        kind.addEventListener('change', updateMakeupField);
        updateMakeupField();
    }

    start.addEventListener('input', updateDuration);
    end.addEventListener('input', updateDuration);
    updateDuration();
});

document.querySelectorAll('[data-makeup-move]').forEach(form => {
    const participant = form.querySelector('[name="assignment_id"]');
    const destination = form.querySelector('[name="makeup_session_id"]');
    const feedback = form.querySelector('[data-makeup-move-feedback]');
    const move = form.querySelector('[type="submit"]');
    const [placeholder, ...sessions] = destination.options;

    function updateDestinations(keepSelection = false) {
        const selected = participant.selectedOptions[0];
        const previous = keepSelection ? destination.value : '';
        const compatible = selected?.value
            ? sessions.filter(session => session.dataset.component === selected.dataset.component
                && session.value !== selected.dataset.currentSession)
            : [];

        destination.replaceChildren(placeholder, ...compatible);
        destination.value = compatible.some(session => session.value === previous) ? previous : '';
        destination.disabled = compatible.length === 0;
        move.disabled = destination.value === '';
        feedback.textContent = selected?.value
            ? (compatible.length === 0 ? 'Belum ada sesi susulan lain untuk kelas, mapel, dan periode peserta ini.' : '')
            : 'Pilih peserta untuk melihat sesi susulan yang sesuai.';
    }

    participant.addEventListener('change', () => updateDestinations());
    destination.addEventListener('change', () => { move.disabled = destination.value === ''; });
    updateDestinations(true);
});
