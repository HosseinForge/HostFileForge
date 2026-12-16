'use strict';

const benchmarkForm = document.querySelector('#benchmark-form');
const cancelForm = document.querySelector('#benchmark-cancel');
const benchmarkState = document.querySelector('#benchmark-state');
const optimizerMessage = document.querySelector('#optimizer-message');

if (benchmarkForm && cancelForm && benchmarkState && optimizerMessage) {
    const startButton = benchmarkForm.querySelector('button[type="submit"]');
    const cancelButton = cancelForm.querySelector('button[type="submit"]');
    const mode = benchmarkForm.elements.namedItem('mode');
    const confirmation = benchmarkForm.elements.namedItem('confirmed');
    const states = {
        idle: FilmBaz.t("آزمونی ثبت نشده است"), pending: FilmBaz.t("در صف"), running: FilmBaz.t("در حال اجرا"), completed: FilmBaz.t("تکمیل شد"),
        cancelled: FilmBaz.t("لغو شد"), interrupted: FilmBaz.t("قطع شد"), failed: FilmBaz.t("ناموفق"), insufficient_data: 'INSUFFICIENT DATA',
    };
    let active = ['running', 'pending'].includes(cancelForm.dataset.state);
    let currentId = cancelForm.dataset.id || '';
    let timer;

    function updateLimits() {
        const limits = mode.selectedOptions[0].dataset;
        for (const [field, key] of Object.entries({ traffic_mib: 'traffic', disk_mib: 'disk', duration_seconds: 'duration' })) {
            const input = benchmarkForm.elements.namedItem(field);
            input.max = limits[key];
            input.placeholder = limits[key];
        }
        confirmation.required = limits.confirm === 'yes';
    }

    function updateState(state) {
        benchmarkState.textContent = states[state] || state;
        cancelButton.disabled = !['running', 'pending'].includes(state);
    }

    function showError(message) {
        optimizerMessage.textContent = message;
        optimizerMessage.hidden = false;
    }

    async function request(url, data) {
        const response = await fetch(url, {
            method: data ? 'POST' : 'GET', body: data,
            headers: { 'X-FilmBaz-JSON': '1' }, cache: 'no-store',
        });
        const result = await response.json();
        if (!response.ok || result.status !== 'ok') {
            throw new Error(result.msg || FilmBaz.t("درخواست کامل نشد."));
        }
        return result;
    }

    function poll() {
        window.clearTimeout(timer);
        if (!active) return;
        timer = window.setTimeout(async () => {
            try {
                const result = await request('optimizer.php?action=benchmark_status');
                updateState(result.state);
                const sameRunFinished = currentId && result.id === currentId && !['pending', 'running'].includes(result.state);
                if (sameRunFinished) {
                    window.location.replace('optimizer.php?done=benchmark');
                    return;
                }
                if (['pending', 'running'].includes(result.state)) currentId = result.id || '';
            } catch {
                // A shared host can defer concurrent requests during a running benchmark.
            }
            poll();
        }, 1800);
    }

    mode.addEventListener('change', updateLimits);
    updateLimits();
    updateState(cancelForm.dataset.state);
    startButton.disabled = active;
    poll();

    benchmarkForm.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (active) return;
        const data = new FormData(benchmarkForm);
        active = true;
        currentId = '';
        startButton.disabled = true;
        optimizerMessage.hidden = true;
        updateState('pending');
        cancelButton.disabled = true;
        poll();
        try {
            const result = await request('optimizer.php', data);
            window.location.replace('optimizer.php?done=' + encodeURIComponent(result.done));
        } catch (error) {
            active = false;
            window.clearTimeout(timer);
            updateState('idle');
            startButton.disabled = false;
            showError(error instanceof SyntaxError ? FilmBaz.t("پاسخ آزمون در دسترس نبود. وضعیت را با تازه‌سازی صفحه بررسی کنید.") : error.message);
        }
    });

    cancelForm.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (!currentId) return;
        const data = new FormData(cancelForm);
        data.set('benchmark_id', currentId);
        cancelButton.disabled = true;
        try {
            await request('optimizer.php', data);
            benchmarkState.textContent = FilmBaz.t("درخواست توقف ثبت شد.");
        } catch (error) {
            showError(error.message);
            cancelButton.disabled = false;
        }
    });
}
