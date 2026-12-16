'use strict';

const benchmarkForm = document.querySelector('#benchmark-form');
const cancelForm = document.querySelector('#benchmark-cancel');
const benchmarkState = document.querySelector('#benchmark-state');
const optimizerMessage = document.querySelector('#optimizer-message');

async function optimizerRequest(url, data) {
    const response = await fetch(url, {
        method: data ? 'POST' : 'GET', body: data,
        headers: {'X-FilmBaz-JSON': '1'}, cache: 'no-store',
    });
    const result = await response.json();
    if (!response.ok || result.status !== 'ok') {
        throw new Error(result.msg || FilmBaz.t("درخواست کامل نشد."));
    }
    return result;
}

function optimizerNavigate(target) {
    const next = new URL(target, window.location.href);
    if (next.href === window.location.href) window.location.reload();
    else window.location.replace(next);
}

function optimizerError(message) {
    optimizerMessage.textContent = message;
    optimizerMessage.hidden = false;
}

if (benchmarkForm && cancelForm && benchmarkState && optimizerMessage) {
    const startButton = benchmarkForm.querySelector('button[type="submit"]');
    const cancelButton = cancelForm.querySelector('button[type="submit"]');
    const mode = benchmarkForm.elements.namedItem('mode');
    const confirmation = benchmarkForm.elements.namedItem('confirmed');
    const states = {
        idle: FilmBaz.t("آزمونی ثبت نشده است"), pending: FilmBaz.t("در صف"), running: FilmBaz.t("در حال اجرا"), completed: FilmBaz.t("تکمیل شد"),
        cancelled: FilmBaz.t("لغو شد"), interrupted: FilmBaz.t("قطع شد"), failed: FilmBaz.t("ناموفق"), insufficient_data: FilmBaz.t("optimizer.insufficient_data"),
        starting: FilmBaz.t("optimizer.starting"), cancelling: FilmBaz.t("optimizer.cancelling"),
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
        updateBudget();
    }

    function updateBudget() {
        for (const [field, key] of Object.entries({traffic_mib: 'traffic', disk_mib: 'disk', duration_seconds: 'duration'})) {
            const input = benchmarkForm.elements.namedItem(field);
            const unusedNetwork = key === 'traffic' && benchmarkForm.elements.namedItem('urls').value.trim() === '';
            const value = unusedNetwork ? 0 : (input.value === '' ? Number(input.max) : input.valueAsNumber);
            document.querySelector('[data-budget="' + key + '"] bdi').textContent =
                Number.isFinite(value) ? FilmBaz.number(value) : FilmBaz.t("common.unknown");
        }
    }

    function updateProgress(result) {
        const panel = document.querySelector('#benchmark-live');
        panel.hidden = !['starting', 'pending', 'running'].includes(result.state);
        for (const node of panel.querySelectorAll('[data-live]')) {
            const key = node.dataset.live;
            const value = result[key];
            node.textContent = typeof value === 'number' ? FilmBaz.number(value)
                : value && key === 'phase' ? FilmBaz.t('optimizer.phase_' + value) : FilmBaz.t("common.unknown");
        }
    }

    function updateState(state) {
        benchmarkState.textContent = states[state] || FilmBaz.t("common.unknown");
        cancelButton.disabled = !['running', 'pending'].includes(state);
    }

    function poll() {
        window.clearTimeout(timer);
        if (!active || document.hidden) return;
        timer = window.setTimeout(async () => {
            try {
                const result = await optimizerRequest('optimizer.php?action=benchmark_status');
                if (currentId || result.state === 'running') {
                    updateState(result.cancelling ? 'cancelling' : result.state);
                    updateProgress(result);
                }
                const sameRunFinished = currentId && result.id === currentId && !['pending', 'running'].includes(result.state);
                if (sameRunFinished) {
                    optimizerNavigate('optimizer.php?done=benchmark#optimizer-measurements');
                    return;
                }
                if (['pending', 'running'].includes(result.state)) currentId = result.id || '';
            } catch {
                // A shared host can defer concurrent requests during a running benchmark.
            }
            poll();
        }, 1800);
    }

    document.addEventListener('visibilitychange', poll);
    benchmarkForm.addEventListener('input', updateBudget);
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
        updateState('starting');
        updateProgress({state: 'starting'});
        cancelButton.disabled = true;
        poll();
        try {
            const result = await optimizerRequest('optimizer.php', data);
            optimizerNavigate('optimizer.php?done=' + encodeURIComponent(result.done) + '#optimizer-measurements');
        } catch (error) {
            active = false;
            window.clearTimeout(timer);
            benchmarkState.textContent = FilmBaz.t("common.unknown");
            updateProgress({});
            startButton.disabled = false;
            optimizerError(error instanceof SyntaxError ? FilmBaz.t("پاسخ آزمون در دسترس نبود. وضعیت را با تازه‌سازی صفحه بررسی کنید.") : error.message);
        }
    });

    cancelForm.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (!currentId) return;
        const data = new FormData(cancelForm);
        data.set('benchmark_id', currentId);
        cancelButton.disabled = true;
        try {
            await optimizerRequest('optimizer.php', data);
            const progress = await optimizerRequest('optimizer.php?action=benchmark_status');
            updateState(progress.cancelling ? 'cancelling' : progress.state);
            updateProgress(progress);
        } catch (error) {
            optimizerError(error.message);
            cancelButton.disabled = false;
        }
    });
}

const reviewDialog = document.querySelector('#optimizer-review');
if (reviewDialog) {
    const confirmButton = document.querySelector('#optimizer-confirm-review');
    const reviewStatus = document.querySelector('#optimizer-review-status');
    const parameterLabels = new Map(Array.from(document.querySelectorAll('#effective-config tr[data-parameter]'),
        row => [row.dataset.parameter, row.querySelector('th').textContent]));
    let proposal = null;
    let pending = false;

    function displayReview(rows) {
        const table = reviewDialog.querySelector('tbody');
        table.replaceChildren();
        for (const row of rows) {
            const tr = table.insertRow();
            const header = document.createElement('th');
            header.scope = 'row';
            header.textContent = parameterLabels.get(row.name) || row.name;
            tr.append(header);
            for (const value of [row.current, row.proposed]) {
                const bdi = document.createElement('bdi');
                bdi.textContent = typeof value === 'number' ? FilmBaz.number(value) : FilmBaz.t("common.unknown");
                tr.insertCell().append(bdi);
            }
            const status = tr.insertCell();
            status.textContent = FilmBaz.t(row.manual ? "optimizer.manualLocked"
                : row.changed ? "optimizer.changedValue" : "optimizer.noChange");
        }
    }

    for (const form of document.querySelectorAll('form[data-review-configuration]')) {
        form.addEventListener('submit', async event => {
            event.preventDefault();
            if (pending || !event.submitter) return;
            pending = true;
            const data = new FormData(form);
            const action = event.submitter.value;
            data.set('action', 'preview_configuration');
            data.set('operation', action);
            optimizerMessage.hidden = true;
            try {
                const result = await optimizerRequest('optimizer.php', data);
                displayReview(result.rows);
                reviewStatus.textContent = FilmBaz.t("optimizer.reviewValid");
                data.set('action', action);
                data.set('review', result.review);
                data.set('confirmed', 'yes');
                proposal = data;
                confirmButton.disabled = false;
                reviewDialog.showModal();
            } catch (error) {
                optimizerError(error.message);
                optimizerMessage.tabIndex = -1;
                optimizerMessage.focus();
            } finally {
                pending = false;
            }
        });
    }

    reviewDialog.addEventListener('close', () => { proposal = null; });
    reviewDialog.addEventListener('cancel', event => { if (pending) event.preventDefault(); });
    confirmButton.addEventListener('click', async () => {
        if (!proposal || pending) return;
        pending = true;
        confirmButton.disabled = true;
        try {
            await optimizerRequest('optimizer.php', proposal);
            confirmButton.closest('form').querySelector('[type=submit]').disabled = true;
            optimizerNavigate('optimizer.php?done=configuration#optimizer-configuration');
        } catch (error) {
            reviewStatus.textContent = error.message;
            proposal = null;
        } finally {
            pending = false;
        }
    });
}
