'use strict';

const benchmarkForm = document.querySelector('#benchmark-form');
const cancelForm = document.querySelector('#benchmark-cancel');
const benchmarkState = document.querySelector('#benchmark-state');
const optimizerMessage = document.querySelector('#optimizer-message');

async function optimizerRequest(url, data, signal) {
    const response = await fetch(url, {
        method: data ? 'POST' : 'GET', body: data, signal,
        headers: {'X-FilmBaz-JSON': '1'}, cache: 'no-store',
    });
    if (response.status === 401 || (response.redirected && new URL(response.url).pathname.endsWith('/login.php'))) {
        throw new DOMException(FilmBaz.t("نشست به پایان رسیده است. دوباره وارد شوید."), 'NotAllowedError');
    }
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
    let statusRequest;
    let statusFailures = 0;
    let changingRun = false;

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
            const text = typeof value === 'number' ? FilmBaz.number(value)
                : value && key === 'phase' ? FilmBaz.t('optimizer.phase_' + value) : FilmBaz.t("common.unknown");
            if (node.textContent !== text) node.textContent = text;
        }
    }

    function updateState(state) {
        const text = states[state] || FilmBaz.t("common.unknown");
        if (benchmarkState.textContent !== text) benchmarkState.textContent = text;
        cancelButton.disabled = !['running', 'pending'].includes(state);
    }

    function poll() {
        window.clearTimeout(timer);
        if (!active || document.hidden || statusRequest || changingRun) return;
        timer = window.setTimeout(readStatus, 1800 * 2 ** Math.min(statusFailures, 4));
    }

    async function readStatus() {
        if (!active || document.hidden || statusRequest || changingRun) return;
        const request = new AbortController();
        statusRequest = request;
        const deadline = window.setTimeout(() => request.abort('timeout'), 10000);
        try {
            const result = await optimizerRequest('optimizer.php?action=benchmark_status', undefined, request.signal);
            if (request.signal.aborted || !active) return;
            statusFailures = 0;
            if (currentId || result.state === 'running') {
                updateState(result.cancelling ? 'cancelling' : result.state);
                updateProgress(result);
            }
            if (currentId && result.id === currentId && !['pending', 'running'].includes(result.state)) {
                active = false;
                optimizerNavigate('optimizer.php?done=benchmark#optimizer-measurements');
            } else if (['pending', 'running'].includes(result.state)) {
                currentId = result.id || '';
            }
        } catch (error) {
            if (error?.name === 'NotAllowedError') {
                active = false;
                cancelButton.disabled = true;
                optimizerError(error.message);
            } else if (!request.signal.aborted || request.signal.reason === 'timeout') {
                statusFailures++;
            }
        } finally {
            window.clearTimeout(deadline);
            statusRequest = undefined;
            poll();
        }
    }

    document.addEventListener('visibilitychange', () => {
        if (document.hidden) statusRequest?.abort();
        poll();
    });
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
        statusFailures = 0;
        startButton.disabled = true;
        optimizerMessage.hidden = true;
        updateState('starting');
        updateProgress({state: 'starting'});
        cancelButton.disabled = true;
        poll();
        try {
            const result = await optimizerRequest('optimizer.php', data);
            active = false;
            statusRequest?.abort();
            optimizerNavigate('optimizer.php?done=' + encodeURIComponent(result.done) + '#optimizer-measurements');
        } catch (error) {
            active = false;
            statusRequest?.abort();
            window.clearTimeout(timer);
            benchmarkState.textContent = FilmBaz.t("common.unknown");
            updateProgress({});
            startButton.disabled = false;
            optimizerError(error instanceof SyntaxError ? FilmBaz.t("پاسخ آزمون در دسترس نبود. وضعیت را با تازه‌سازی صفحه بررسی کنید.") : error.message);
        }
    });

    cancelForm.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (!currentId || changingRun) return;
        changingRun = true;
        statusRequest?.abort();
        const data = new FormData(cancelForm);
        data.set('benchmark_id', currentId);
        cancelButton.disabled = true;
        try {
            await optimizerRequest('optimizer.php', data);
            updateState('cancelling');
        } catch (error) {
            optimizerError(error.message);
            cancelButton.disabled = false;
        } finally {
            changingRun = false;
            poll();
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
