window.startParticipantPolling = ({url, rows, parameter, rowKey, update}) => {
    const interval = 30000;
    let lastRequest = Date.now();
    let loading = false;

    const refresh = async () => {
        if (loading || document.hidden || Date.now() - lastRequest < interval) return;
        loading = true;
        lastRequest = Date.now();
        const controller = typeof AbortController === 'undefined' ? null : new AbortController();
        const timeout = controller ? setTimeout(() => controller.abort(), 12000) : null;

        try {
            const requestUrl = new URL(url, window.location.origin);
            let visibleRows = rows;
            if (rows.length > 50) {
                const firstVisible = rows.findIndex((row) => row.getBoundingClientRect().bottom > 0);
                const start = Math.max(0, Math.min(firstVisible, rows.length - 50));
                visibleRows = rows.slice(start, start + 50);
            }
            visibleRows.forEach((row) => requestUrl.searchParams.append(parameter + '[]', row.dataset[rowKey]));
            const response = await fetch(requestUrl, {
                headers: {'Accept': 'application/json'},
                cache: 'no-store',
                signal: controller?.signal,
            });
            if (response.ok) update(await response.json(), visibleRows);
        } catch (_) {
            // Pertahankan data terakhir ketika koneksi terputus.
        } finally {
            clearTimeout(timeout);
            loading = false;
        }
    };

    setInterval(refresh, interval);
    document.addEventListener('visibilitychange', refresh);
};
