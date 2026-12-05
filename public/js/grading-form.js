(() => {
    const form = document.querySelector('[data-grading-form]');
    if (!form || !window.fetch || !window.FormData) return;

    const button = form.querySelector('button[type="submit"]');
    const feedback = form.querySelector('[data-grading-feedback]');
    const inputs = form.querySelectorAll('input[type="number"]');
    const total = document.querySelector('[data-grading-total]');
    const totalContainer = document.querySelector('[data-grading-total-container]');
    const gradingStatus = document.querySelector('[data-grading-status]');
    const components = document.querySelectorAll('[data-grading-component]');
    const numberFormat = new Intl.NumberFormat('id-ID', {minimumFractionDigits: 2, maximumFractionDigits: 2});
    const formatScore = (score) => score === null ? 'Menunggu koreksi' : numberFormat.format(score);
    let saving = false;

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (saving) return;

        saving = true;
        const body = new FormData(form);
        button.setAttribute('aria-disabled', 'true');
        inputs.forEach((input) => { input.readOnly = true; });
        feedback.dataset.state = 'saving';
        feedback.classList.remove('text-rose-300', 'text-emerald-300');
        feedback.textContent = 'Menyimpan koreksi…';

        try {
            const response = await fetch(form.action, {
                method: form.method,
                body,
                headers: {Accept: 'application/json'},
            });
            const data = await response.json().catch(() => null);

            if (!response.ok || typeof data?.message !== 'string' || !('score' in data)) {
                if (response.status === 401 || response.status === 419 || response.redirected) {
                    throw new Error('Sesi login sudah berakhir. Masuk kembali sebelum menyimpan koreksi.');
                }
                if (response.status === 422) {
                    throw new Error(Object.values(data?.errors ?? {})[0]?.[0] ?? data?.message ?? 'Periksa nilai yang diisi, lalu coba lagi.');
                }
                if (response.status === 403 || response.status === 404) {
                    throw new Error('Koreksi ini sudah tidak tersedia atau akses Anda telah berubah.');
                }
                throw new Error('Penyimpanan belum terkonfirmasi. Silakan coba lagi.');
            }

            total.textContent = formatScore(data.score);
            if (totalContainer) totalContainer.hidden = data.score === null;
            if (gradingStatus) gradingStatus.textContent = data.grading_status;
            for (const component of components) {
                const type = component.dataset.gradingComponent;
                component.hidden = !(type in data.components);
                component.querySelector('[data-grading-score]').textContent = formatScore(data.components[type] ?? null);
            }
            feedback.dataset.state = 'saved';
            feedback.classList.add('text-emerald-300');
            feedback.textContent = data.message;
        } catch (error) {
            feedback.dataset.state = 'error';
            feedback.classList.add('text-rose-300');
            feedback.textContent = error instanceof TypeError ? 'Koneksi terputus. Pastikan internet tersambung, lalu coba simpan lagi.' : error.message;
        } finally {
            saving = false;
            inputs.forEach((input) => { input.readOnly = false; });
            button.removeAttribute('aria-disabled');
        }
    });
})();
