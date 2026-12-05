(() => {
    const root = document.getElementById('exam-security');
    if (!root) return;
    const panel = document.getElementById('security-panel');
    const title = document.getElementById('security-title');
    const message = document.getElementById('security-message');
    const network = document.getElementById('security-network');
    const button = document.getElementById('security-continue');
    const content = document.getElementById('exam-content');
    const counter = document.getElementById('security-count');
    const gestureNotice = document.getElementById('security-gesture-notice');
    const preparation = document.getElementById('exam-device-ready');
    const liteMode = document.getElementById('exam-lite-mode');
    const setLiteMode = enabled => {
        document.documentElement.dataset.examLite = enabled ? '1' : '0';
        if (liteMode) liteMode.checked = enabled;
    };
    setLiteMode((navigator.deviceMemory && navigator.deviceMemory <= 2)
        || (navigator.hardwareConcurrency && navigator.hardwareConcurrency <= 4) || !!navigator.connection?.saveData);
    liteMode?.addEventListener('change', () => setLiteMode(liteMode.checked));
    const csrf = document.querySelector('meta[name="csrf-token"]').content;
    const storageKey = `exam-security:${root.dataset.attemptId}`;
    const gestureWarning = 'gesture_warning';
    const allowedCategories = [
        'tab_hidden', 'fullscreen_exit', 'window_blur', 'system_gesture',
        'viewport_change', 'restricted_action', 'navigation_attempt', gestureWarning,
    ];
    const fullscreenElement = () => document.fullscreenElement || document.webkitFullscreenElement || null;
    const fullscreenRequest = document.documentElement.requestFullscreen || document.documentElement.webkitRequestFullscreen;
    // SIS Mobile manages fullscreen in the Android window for native exam sessions.
    const nativeExam = (navigator.userAgent || '').includes(' SISExamNative/1');
    const nativeCategories = ['navigation_attempt', 'system_gesture', 'window_blur', 'viewport_change'];
    const fullscreenSupported = !nativeExam && typeof fullscreenRequest === 'function'
        && (document.fullscreenEnabled !== false || document.webkitFullscreenEnabled === true);
    const viewportSnapshot = () => ({
        // Browser chrome, pinch zoom, and most mobile keyboards can change only the visual viewport.
        viewport_width: document.documentElement.clientWidth || window.innerWidth || 0,
        viewport_height: document.documentElement.clientHeight || window.innerHeight || 0,
        screen_width: Math.round(window.screen?.availWidth ?? window.screen?.width ?? 0),
        screen_height: Math.round(window.screen?.availHeight ?? window.screen?.height ?? 0),
        pixel_ratio: Number((window.devicePixelRatio || 1).toFixed(3)),
    });
    let violationLimit = Number(root.dataset.violationLimit) || 3;
    let locked = root.dataset.locked === '1';
    let accepted = false;
    let armed = false;
    let paused = false;
    let busy = null;
    let checkTimer;
    let failedChecks = 0;
    let retryAfterMs = 0;
    let needsSupervisor = false;
    let deferredWarning = false;
    let queue = [];
    const hasPendingViolation = () => queue.some(item => item.category !== gestureWarning);
    const eventId = () => {
        if (window.crypto?.randomUUID) return window.crypto.randomUUID();
        const bytes = new Uint8Array(16);
        if (window.crypto?.getRandomValues) window.crypto.getRandomValues(bytes);
        else for (let i = 0; i < bytes.length; i++) bytes[i] = Math.floor(Math.random() * 256);
        bytes[6] = (bytes[6] & 15) | 64;
        bytes[8] = (bytes[8] & 63) | 128;
        const hex = Array.from(bytes, value => value.toString(16).padStart(2, '0')).join('');
        return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
    };
    try {
        const restored = JSON.parse(localStorage.getItem(storageKey) || '[]');
        if (Array.isArray(restored)) {
            const valid = restored.filter(item => item && /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i.test(item.event_id)
                && allowedCategories.includes(item.category));
            queue = valid.filter(item => item.category !== gestureWarning).slice(0, violationLimit);
            const warning = valid.find(item => item.category === gestureWarning);
            if (warning) queue.push(warning);
        }
    } catch (_) { /* Browser storage may be disabled. In-memory delivery remains available. */ }
    const persist = () => {
        try { localStorage.setItem(storageKey, JSON.stringify(queue)); } catch (_) {}
    };
    const gate = (heading, text) => {
        accepted = false;
        armed = false;
        panel.hidden = false;
        panel.style.display = 'block';
        if (content) { content.hidden = true; content.disabled = true; }
        title.textContent = heading;
        message.textContent = text;
        window.dispatchEvent(new Event('examsecurity:blocked'));
    };
    const applyState = state => {
        if (state.status !== 'in_progress') {
            window.examAutoSubmit = true;
            queue = [];
            persist();
            window.location.replace(root.dataset.indexUrl);
            return;
        }
        const remaining = Date.parse(state.deadline) - Date.parse(state.server_time);
        if (Number.isFinite(remaining)) window.examServerClock = { remainingMs: Math.max(0, remaining), at: performance.now() };
        if (Number.isInteger(state.limit) && state.limit > 0) violationLimit = state.limit;
        const wasLocked = locked;
        locked = !!state.locked;
        if (counter) counter.textContent = `Pelanggaran ${state.violations}/${violationLimit}`;
        if (locked) {
            gate('Ujian terkunci — hubungi pengawas', 'Jawaban yang sudah tersimpan tetap aman. Hubungi pengawas untuk pemeriksaan. Waktu tidak berhenti; saat habis jawaban dikumpulkan otomatis.');
            button.textContent = 'Periksa izin pengawas';
        } else if (wasLocked) {
            if (!content) { window.location.reload(); return; }
            gate('Pengawas mengizinkan lanjut', `Hitungan saat ini ${state.violations}/${violationLimit}. Tetap ikuti aturan ujian. Waktu dan jawaban tidak direset.`);
            button.textContent = 'Kembali ke mode ujian';
        } else if (!accepted && state.violations > 0 && !queue.length) {
            gate(`Peringatan ${state.violations}/${violationLimit}`, 'Sistem mendeteksi Anda keluar dari mode ujian. Tutup panel notifikasi atau aplikasi lain, lalu kembali ke layar ujian. Hubungi pengawas jika Anda memerlukan bantuan.');
            button.textContent = 'Saya paham, kembali ke ujian';
        }
    };
    const request = async (url, options = {}) => {
        const controller = typeof AbortController === 'function' ? new AbortController() : null;
        let timeout;
        const expired = new Promise((_, reject) => {
            timeout = setTimeout(() => { controller?.abort(); reject(new Error('Koneksi terlalu lambat.')); }, 15000);
        });
        try {
            const responseTask = async () => {
                const response = await fetch(url, { ...options, ...(controller ? {signal: controller.signal} : {}), cache: 'no-store',
                    headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf } });
                if (response.redirected || !response.ok) {
                    const error = new Error('Pemeriksaan status ujian gagal.');
                    error.status = response.redirected ? 401 : response.status;
                    const retryAfter = Number(response.headers?.get('Retry-After'));
                    error.retryAfterMs = retryAfter > 0 ? Math.min(3600000, retryAfter * 1000) : 0;
                    throw error;
                }
                const state = await response.json();
                if (!state || !['in_progress', 'submitted', 'terminated'].includes(state.status)
                    || typeof state.locked !== 'boolean') {
                    throw new Error('Status server tidak valid.');
                }
                return state;
            };
            return await Promise.race([responseTask(), expired]);
        } finally { clearTimeout(timeout); }
    };
    const isSessionError = error => error.status >= 400 && error.status < 500 && ![408, 429].includes(error.status);
    const showCheckFailure = (error = {}) => {
        needsSupervisor = isSessionError(error);
        failedChecks = needsSupervisor ? 0 : failedChecks + 1;
        retryAfterMs = error.retryAfterMs || 0;
        if (!locked) {
            gate(needsSupervisor ? 'Sesi ujian perlu diperiksa' : 'Sinkronisasi pengawasan tertunda',
                'Jawaban yang diterima server tetap tersimpan. Biarkan halaman ini terbuka. Waktu ujian tetap berjalan.');
            button.textContent = 'Periksa sambungan';
        }
        network.textContent = needsSupervisor
            ? 'Panggil pengawas untuk memeriksa akses sesi ujian.'
            : 'Sambungan terganggu. Sistem akan memeriksa lagi secara otomatis. Anda juga dapat menekan tombol.';
    };
    const shouldPoll = () => !needsSupervisor && !window.examAutoSubmit && !document.hidden && navigator.onLine !== false
        && (accepted || locked || queue.length > 0 || failedChecks > 0);
    const scheduleCheck = (reconnected = false) => {
        clearTimeout(checkTimer);
        if (busy || !shouldPoll()) return;
        let delay = locked || hasPendingViolation() ? 15000 : 35000;
        if (failedChecks) {
            const backoff = reconnected ? 1000 : Math.min(60000, 8000 * 2 ** (failedChecks - 1));
            delay = Math.max(backoff, retryAfterMs);
        }
        // Stagger retries and periodic checks across students on the same connection.
        checkTimer = setTimeout(() => { if (shouldPoll()) check(true); }, delay + Math.floor(Math.random() * 5000));
    };
    const check = (background = false) => {
        if (busy) return busy;
        clearTimeout(checkTimer);
        busy = (async () => {
            try {
                if (navigator.onLine === false) throw new Error('Perangkat sedang offline.');
                let state;
                while (queue.length) {
                    const item = queue.find(event => event.category !== gestureWarning) ?? queue[0];
                    try {
                        state = await request(root.dataset.eventUrl, { method: 'POST', body: JSON.stringify(item), keepalive: true });
                        deferredWarning = false;
                        queue = queue.filter(event => event !== item);
                        persist();
                        applyState(state);
                        if (window.examAutoSubmit) return false;
                    } catch (error) {
                        if (item.category !== gestureWarning || isSessionError(error)) throw error;
                        if (hasPendingViolation()) continue;
                        // An active exam can defer a failed reminder once before checking server state again.
                        if (!state && accepted && !locked && !deferredWarning) {
                            deferredWarning = true;
                            failedChecks++;
                            retryAfterMs = error.retryAfterMs || 0;
                            return true;
                        }
                        break;
                    }
                }
                // Incident responses already include the same authoritative state as a separate check.
                if (!state) {
                    state = await request(root.dataset.stateUrl);
                    applyState(state);
                }
                if (navigator.onLine === false) throw new Error('Perangkat sedang offline.');
                const recovered = failedChecks > 0 || needsSupervisor;
                failedChecks = 0;
                retryAfterMs = 0;
                needsSupervisor = false;
                const ready = !locked && !window.examAutoSubmit && !hasPendingViolation();
                network.textContent = '';
                if (recovered && ready && !accepted) {
                    if (state.violations === 0) {
                        title.textContent = 'Sambungan ke server pulih';
                        message.textContent = 'Jawaban yang diterima server tetap tersimpan. Waktu ujian tetap berjalan.';
                    }
                    button.textContent = 'Kembali ke mode ujian';
                    network.textContent = 'Klik tombol untuk melanjutkan.';
                }
                return ready;
            } catch (error) {
                // Give a previously confirmed exam one short retry while local monitoring stays active.
                const canRetryWhileAnswering = background && armed && !locked && !hasPendingViolation()
                    && navigator.onLine !== false && !failedChecks && !isSessionError(error)
                    && (error.retryAfterMs || 0) <= 8000;
                if (canRetryWhileAnswering) {
                    failedChecks = 1;
                    retryAfterMs = error.retryAfterMs || 0;
                } else {
                    showCheckFailure(error);
                }
                return false;
            }
        })().finally(() => { busy = null; scheduleCheck(); });
        return busy;
    };
    const report = category => {
        if (!armed || paused || window.examAutoSubmit || locked) return;
        // Disarm immediately: visibilitychange + fullscreenchange are one departure.
        gate('Perubahan mode ujian terdeteksi', 'Menyinkronkan catatan ke pengawas. Tunggu sampai pemeriksaan server selesai.');
        if (gestureNotice) gestureNotice.hidden = true;
        queue.push({ category, event_id: eventId(), context: viewportSnapshot() });
        persist();
        check();
    };
    const returnToExam = () => {
        paused = false;
        if (fullscreenSupported && !fullscreenElement()) {
            gate('Kembali ke layar penuh', 'Konfirmasi selesai. Tekan tombol untuk kembali ke mode ujian.');
        } else if (accepted && !locked) armed = true;
    };
    let baselineViewport = viewportSnapshot();
    let resizeTimer = null;
    let focusTimer = null;
    let orientationTimer = null;
    let keyboardGraceUntil = 0;
    let historyGuarded = false;
    let edgeTouch = null;
    let lastGestureWarning = -Infinity;
    const textEntryActive = () => {
        const active = document.activeElement;
        return active?.tagName === 'TEXTAREA' || (active?.tagName === 'INPUT'
            && ['text', 'search', 'email', 'number', 'tel', 'url', 'password'].includes(active.type));
    };
    const warnForGesture = () => {
        const now = performance.now();
        if (!armed || paused || locked || window.examAutoSubmit || now - lastGestureWarning < 6000) return;
        lastGestureWarning = now;
        if (gestureNotice) {
            gestureNotice.hidden = false;
            gestureNotice.textContent = 'Tetap di layar ujian, ya. Hindari membuka bilah notifikasi atau berpindah aplikasi. Jika perlu bantuan, panggil pengawas.';
            setTimeout(() => { gestureNotice.hidden = true; }, 5500);
        }
        if (!queue.some(item => item.category === gestureWarning)) {
            queue.push({ category: gestureWarning, event_id: eventId() });
            persist();
            check();
        }
    };
    const guardNavigation = () => {
        if (historyGuarded || !window.history?.pushState) return;
        window.history.pushState({ examGuard: true }, '', window.location.href);
        historyGuarded = true;
    };
    const markOrientationChange = () => {
        clearTimeout(resizeTimer);
        clearTimeout(orientationTimer);
        orientationTimer = setTimeout(() => {
            baselineViewport = viewportSnapshot();
            orientationTimer = null;
        }, 2000);
    };
    const inspectViewport = () => {
        if (orientationTimer !== null) return;
        clearTimeout(resizeTimer);
        resizeTimer = setTimeout(() => {
            if (!armed || paused || locked) return;
            const current = viewportSnapshot();
            const widthLoss = baselineViewport.viewport_width - current.viewport_width;
            const heightLoss = baselineViewport.viewport_height - current.viewport_height;
            const widthSuspicious = widthLoss >= Math.max(160, baselineViewport.viewport_width * 0.25);
            const heightSuspicious = heightLoss >= Math.max(220, baselineViewport.viewport_height * 0.35);
            // Keyboards normally reduce height, not width. Keep detecting split screen while typing.
            if (widthSuspicious || (heightSuspicious && !textEntryActive() && Date.now() >= keyboardGraceUntil)) report('viewport_change');
        }, 650);
    };
    window.examSecurity = {
        isBlocked: () => locked || !accepted || hasPendingViolation(),
        check,
        reportNative: category => {
            if (nativeExam && nativeCategories.includes(category)) report(category);
        },
        pause: () => { paused = true; armed = false; },
        returnToExam,
    };
    button.addEventListener('click', async () => {
        if (!locked && preparation && !preparation.checked) {
            network.textContent = 'Centang kesiapan perangkat setelah menyiapkan Jangan Ganggu dan menutup aplikasi mengambang.';
            preparation.focus();
            return;
        }
        button.disabled = true;
        try {
            // Request fullscreen during the click's user activation, before network awaits.
            if (!locked && fullscreenSupported && !fullscreenElement()) {
                try { await fullscreenRequest.call(document.documentElement); }
                catch (_) { network.textContent = 'Layar penuh belum diizinkan. Coba lagi atau hubungi pengawas.'; return; }
            }
            if (!await check() || !content || document.hidden) return;
            if (fullscreenSupported && !fullscreenElement()) {
                network.textContent = 'Klik sekali lagi untuk masuk layar penuh.';
                return;
            }
            accepted = true;
            armed = true;
            paused = false;
            baselineViewport = viewportSnapshot();
            guardNavigation();
            panel.hidden = true;
            panel.style.display = 'none';
            content.hidden = false;
            content.disabled = false;
            window.dispatchEvent(new Event('examsecurity:ready'));
            scheduleCheck();
        } finally { button.disabled = false; }
    });
    document.addEventListener('visibilitychange', () => {
        if (document.hidden) {
            clearTimeout(checkTimer);
            report('tab_hidden');
        } else {
            scheduleCheck();
        }
    });
    const handleFullscreenChange = () => {
        if (fullscreenSupported && !fullscreenElement()) report('fullscreen_exit');
    };
    document.addEventListener('fullscreenchange', handleFullscreenChange);
    document.addEventListener('webkitfullscreenchange', handleFullscreenChange);

    document.addEventListener('touchstart', event => {
        edgeTouch = null;
        if (!armed || paused || locked || textEntryActive() || event.touches.length !== 1) return;
        const { clientX, clientY } = event.touches[0];
        const viewportHeight = viewportSnapshot().viewport_height;
        if (clientY <= 20) edgeTouch = { clientX, clientY, direction: 1 };
        else if (clientY >= viewportHeight - 18) edgeTouch = { clientX, clientY, direction: -1 };
    }, { passive: true });
    document.addEventListener('touchmove', event => {
        if (!edgeTouch || event.touches.length !== 1) { edgeTouch = null; return; }
        const { clientX, clientY } = event.touches[0];
        const vertical = (clientY - edgeTouch.clientY) * edgeTouch.direction;
        if (Math.abs(clientX - edgeTouch.clientX) > 24 || vertical < -12) edgeTouch = null;
        else if (vertical >= 44) { edgeTouch = null; warnForGesture(); }
    }, { passive: true });
    ['touchend', 'touchcancel'].forEach(name => document.addEventListener(name, () => { edgeTouch = null; }, { passive: true }));

    // A native overlay can remove focus while the page stays visible. Give a brief
    // focus interruption time to recover instead of treating a touch gesture as proof of departure.
    window.addEventListener('blur', () => {
        if (!armed || paused || locked || document.hidden) return;
        clearTimeout(focusTimer);
        focusTimer = setTimeout(() => {
            const stillBlurred = typeof document.hasFocus !== 'function' || !document.hasFocus();
            if (stillBlurred && !document.hidden) report('window_blur');
        }, 1200);
    });
    window.addEventListener('focus', () => clearTimeout(focusTimer));
    document.addEventListener('focusin', () => { if (textEntryActive()) keyboardGraceUntil = Date.now() + 1800; });
    document.addEventListener('focusout', () => { keyboardGraceUntil = Date.now() + 1800; });

    window.addEventListener('resize', inspectViewport);
    window.addEventListener('orientationchange', markOrientationChange);
    window.screen?.orientation?.addEventListener('change', markOrientationChange);

    document.addEventListener('keydown', event => {
        const key = String(event.key || '').toLowerCase();
        const blocked = key === 'f12' || key === 'f5' || key === 'printscreen'
            || (event.ctrlKey && ['p', 's', 'u', 'r'].includes(key))
            || (event.ctrlKey && event.shiftKey && ['i', 'j', 'c'].includes(key));
        if (!blocked) return;
        event.preventDefault();
        report('restricted_action');
    });
    document.addEventListener('keyup', event => {
        if (String(event.key || '').toLowerCase() === 'printscreen') report('restricted_action');
    });
    window.addEventListener('popstate', () => {
        if (!armed || paused || window.examAutoSubmit) return;
        window.history?.pushState({ examGuard: true }, '', window.location.href);
        report('navigation_attempt');
    });
    window.addEventListener('beforeunload', event => {
        if (!accepted || paused || locked || window.examAutoSubmit) return;
        event.preventDefault();
        event.returnValue = '';
    });
    window.addEventListener('pagehide', () => report('navigation_attempt'));
    window.addEventListener('pageshow', event => {
        if (event.persisted && !window.examAutoSubmit) {
            gate('Memeriksa sesi ujian', 'Sinkronisasi pengawasan sebelum melanjutkan ujian.');
            check();
        }
    });

    if (document.documentElement.style) document.documentElement.style.overscrollBehavior = 'none';
    if (document.body) document.body.style.overscrollBehavior = 'none';
    // These are deterrents only, not proof of cheating or an OS-level device lock.
    ['copy', 'cut', 'paste', 'contextmenu'].forEach(name => document.addEventListener(name, event => {
        if (accepted && content?.contains(event.target)) event.preventDefault();
    }));
    window.addEventListener('offline', () => {
        clearTimeout(checkTimer);
        if (accepted && !window.examAutoSubmit) showCheckFailure();
    });
    window.addEventListener('online', () => scheduleCheck(true));
    if (!nativeExam && !fullscreenSupported && !locked) {
        message.textContent += ' Browser ini tidak mendukung fullscreen; pengawasan perpindahan halaman tetap aktif.';
    }
    if (locked || queue.length) check();
})();
