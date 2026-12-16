'use strict';

const byId = id => document.getElementById(id);
const csrf = document.querySelector('meta[name="csrf-token"]').content;
const sts = byId('statusText');
const error = byId('errorMsg');
const selector = byId('jobSelect');
const url = byId('url');
const file = byId('file_name');
const dir = byId('save_dir');
const sha256 = byId('sha256');
const submit = byId('submitBtn');
const pause = byId('pauseBtn');
const cancel = byId('cancelBtn');
const removePart = byId('deletePartialBtn');
const forget = byId('forgetJob');
const progress = byId('progressContainer');
const bar = byId('progressBar');
const refreshButton = byId('refreshJobs');
const activeStates = new Set(['queued', 'retrying', 'interrupted', 'downloading', 'stalled', 'verifying', 'finalizing']);
const transferModes = {
    segmented: FilmBaz.t("انتقال مرحله‌ای"),
    open: FilmBaz.t("بازهٔ باز"),
    continuous: FilmBaz.t("انتقال پیوسته"),
    replaying: FilmBaz.t("اعتبارسنجی پیشوند و بازیابی"),
};
const jobs = new Map();
let selected = '';
let generation = 0;
let sequence = 0;
let appliedSequence = 0;
let timer;
let pollRequest;
let pollHalted = false;
let running;
let busy = false;
let refreshing = false;
let failures = 0;
let stepFailures = 0;
let stepRetryAt = 0;
let draft;
let filenameTimer;
let filenameRequest;
let serverClockOffset = 0;

async function api(action, fields = {}, method = 'POST', timeout = 10000, controller = new AbortController()) {
    const params = new URLSearchParams({action});
    const options = {method, signal: controller.signal, cache: 'no-store', credentials: 'same-origin'};
    if (method === 'GET') {
        Object.entries(fields).forEach(([key, value]) => params.append(key, value));
    } else {
        options.headers = {'X-CSRF-Token': csrf};
        options.body = new URLSearchParams(fields);
    }
    const deadline = setTimeout(() => controller.abort(), timeout);
    const sentAt = Date.now();
    try {
        const response = await fetch('api.php?' + params, options);
        const serverTime = response.headers.get('X-FilmBaz-Server-Time');
        if (method === 'GET' && serverTime && /^\d{10,12}$/.test(serverTime)) {
            serverClockOffset = Number(serverTime) * 1000 - (Date.now() + sentAt) / 2;
        }
        let data;
        try {
            data = await response.json();
        } catch (failure) {
            if (controller.signal.aborted) throw failure;
        }
        if (!response.ok || !data || typeof data !== 'object' || Array.isArray(data)) {
            const failure = new Error(data?.msg || FilmBaz.t("پاسخ سرور معتبر نیست."));
            failure.code = response.ok ? undefined : response.status;
            failure.reason = data?.reason;
            throw failure;
        }
        return data;
    } finally {
        clearTimeout(deadline);
    }
}

function validJob(job) {
    return job && typeof job.uid === 'string' && /^[A-Za-z0-9_-]{1,80}$/.test(job.uid)
        && ['status', 'file', 'dir', 'msg'].every(key => typeof job[key] === 'string')
        && Number.isSafeInteger(job.downloaded) && job.downloaded >= 0
        && (job.total === null || (Number.isSafeInteger(job.total) && job.total >= job.downloaded))
        && (job.percent === null || (Number.isFinite(job.percent) && job.percent >= 0 && job.percent <= 100))
        && Number.isSafeInteger(job.next_attempt_at) && job.next_attempt_at >= 0;
}

function message(text = '') {
    error.textContent = text;
    error.style.display = text ? 'block' : 'none';
}

function bytes(value) {
    const units = ['B', 'KiB', 'MiB', 'GiB', 'TiB'];
    let unit = 0;
    while (value >= 1024 && unit < units.length - 1) {
        value /= 1024;
        unit++;
    }
    return FilmBaz.number(value, {maximumFractionDigits: unit ? 2 : 0}) + ' ' + units[unit];
}

function render(job) {
    const active = job && activeStates.has(job.status);
    const editingUrl = !job || (job.can_replace_url ?? job.can_resume);
    const needsLink = job && ['source_denied_or_expired', 'source_expired', 'source_authentication'].includes(job.reason);
    selector.disabled = busy;
    refreshButton.disabled = busy || refreshing;
    url.disabled = !editingUrl;
    url.required = !job;
    url.placeholder = job ? (needsLink ? FilmBaz.t("لینک تازهٔ همان فایل") : FilmBaz.t("لینک جایگزین (اختیاری)")) : 'https://example.com/file.zip';
    dir.readOnly = file.readOnly = Boolean(job);
    byId('checksumOptions').hidden = Boolean(job);
    submit.disabled = busy || Boolean(job && !job.can_resume);
    submit.textContent = job ? FilmBaz.t("ادامه دانلود") : FilmBaz.t("شروع دانلود");
    pause.disabled = cancel.disabled = busy || !active;
    pause.hidden = cancel.hidden = !active;
    removePart.disabled = busy;
    removePart.hidden = !(job?.can_delete_partial && !job.worker_active);
    forget.hidden = !job?.can_cleanup;
    forget.disabled = busy;
    progress.style.display = job ? 'block' : 'none';
    sts.replaceChildren();
    if (!job) return;

    dir.value = job.dir;
    file.value = job.file;
    bar.style.width = job.percent === null ? '100%' : job.percent + '%';
    bar.classList.toggle('indeterminate', job.percent === null);
    if (job.percent === null) progress.removeAttribute('aria-valuenow');
    else progress.setAttribute('aria-valuenow', String(job.percent));
    bar.textContent = job.percent === null ? FilmBaz.t("حجم نامشخص") : FilmBaz.number(job.percent / 100, {style: 'percent'});
    bar.style.backgroundColor = job.status === 'completed' ? '#28a745' : '';
    const details = [job.msg, bytes(job.downloaded) + (job.total === null ? '' : ' / ' + bytes(job.total))];
    if (job.checked_bytes > 0) details.push(FilmBaz.t("بررسی SHA-256 ") + bytes(job.checked_bytes));
    if (job.speed_bps > 0) details.push(bytes(job.speed_bps) + '/s');
    if (Number.isFinite(job.eta_seconds)) details.push(FilmBaz.t("مانده تقریبی ") + Math.ceil(job.eta_seconds / 60) + FilmBaz.t(" دقیقه"));
    if (job.retry_count) details.push(FilmBaz.t("تلاش مجدد ") + job.retry_count + FilmBaz.t(" از ") + job.max_attempts);
    if (job.status === 'retrying') {
        const remaining = Math.max(0, Math.ceil((job.next_attempt_at * 1000 - Date.now() - serverClockOffset) / 1000));
        details.push(FilmBaz.t("تا تلاش بعدی ") + FilmBaz.number(remaining) + FilmBaz.t(" ثانیه"));
    }
    const mode = transferModes[job.transfer_mode];
    if (typeof mode === 'string') details.push(mode);
    if (job.continuous_required && job.status !== 'completed') details.push(FilmBaz.t("سرور مبدأ به اجرای پیوسته نیاز دارد."));
    if (needsLink && editingUrl) details.push(FilmBaz.t("در صورت انقضا، لینک معتبر همان فایل را وارد کنید."));
    sts.textContent = details.join(' | ');
    if (typeof job.file_url === 'string' && /^\/(?![\/\\])/.test(job.file_url) && !/[\x00-\x20\\]/.test(job.file_url)) {
        const target = new URL(job.file_url, location.href);
        if (target.origin !== location.origin) return;
        const link = document.createElement('a');
        link.className = 'result-link';
        link.href = job.file_url;
        link.target = '_blank';
        link.rel = 'noopener';
        link.textContent = job.file;
        sts.append(document.createElement('br'), link);
    }
}

function redrawList() {
    const options = [new Option(FilmBaz.t("دانلود جدید"), '')];
    for (const job of jobs.values()) {
        options.push(new Option(job.dir ? job.dir + '/' + job.file : job.file, job.uid));
    }
    selector.replaceChildren(...options);
    selector.value = selected;
}

function selectJob(uid) {
    if (uid === selected) return;
    selected = uid;
    generation++;
    failures = 0;
    stepFailures = stepRetryAt = 0;
    pollHalted = false;
    cancelPoll();
    clearTimeout(filenameTimer);
    filenameRequest?.abort();
    url.value = dir.value = file.value = sha256.value = '';
    try {
        localStorage.setItem(location.pathname + ':filmbaz-job', uid);
    } catch (failure) {
        // Server-side job list works when storage is disabled.
    }
    selector.value = uid;
    message();
    render(jobs.get(uid));
    if (uid) schedule(0);
}

async function refreshJobs(restore = false) {
    if (refreshing) return;
    const version = generation;
    const order = ++sequence;
    refreshing = true;
    refreshButton.disabled = true;
    try {
        const response = await api('jobs', {}, 'GET');
        if (version !== generation || order < appliedSequence) return;
        if (!Array.isArray(response.jobs) || !response.jobs.every(validJob)) {
            throw new Error(FilmBaz.t("پاسخ فهرست دانلود معتبر نیست."));
        }
        const incoming = new Set(response.jobs.map(job => job.uid));
        const wasSelected = selected;
        for (const job of response.jobs) jobs.set(job.uid, job);
        for (const uid of jobs.keys()) if (!incoming.has(uid)) jobs.delete(uid);
        redrawList();
        if (restore) {
            let last = '';
            try {
                last = localStorage.getItem(location.pathname + ':filmbaz-job') ?? localStorage.getItem('filmbaz-job');
            } catch (failure) {
                // The account's latest available job is used below.
            }
            selectJob(jobs.has(last) ? last : response.jobs.find(job => activeStates.has(job.status))?.uid
                || response.jobs[0]?.uid || '');
        } else if (wasSelected && !incoming.has(wasSelected)) {
            selectJob('');
        } else if (selected) {
            accept(jobs.get(selected), version, order);
        }
        if (response.unreadable_jobs) message(FilmBaz.t("خواندن وضعیت برخی دانلودها ممکن نبود."));
    } finally {
        refreshing = false;
        refreshButton.disabled = busy;
    }
}

function cancelPoll() {
    clearTimeout(timer);
    const request = pollRequest;
    pollRequest = null;
    request?.abort();
}

function schedule(delay = 1200) {
    clearTimeout(timer);
    if (selected && !pollRequest && !pollHalted) timer = setTimeout(poll, delay);
}

function accept(job, version, order) {
    if (version !== generation || order < appliedSequence || job.uid !== selected) return false;
    appliedSequence = order;
    jobs.set(job.uid, job);
    render(job);
    return true;
}

function connectionError(failure) {
    failures++;
    if (failure.code === 401 || failure.code === 403) {
        pollHalted = true;
        message(FilmBaz.t("نشست معتبر نیست. پس از ورود دوباره، دانلود ذخیره‌شده را باز کنید."));
    } else if (failure.code === 404) {
        pollHalted = true;
        message(FilmBaz.t("این دانلود در فهرست پیدا نشد. فهرست را به‌روزرسانی کنید."));
    } else if (failures >= 6) {
        pollHalted = true;
        message(FilmBaz.t("ارتباط با پنل قطع است. برای بررسی دوباره، فهرست را به‌روزرسانی کنید."));
    } else {
        message(FilmBaz.t("ارتباط با پنل موقتاً برقرار نیست. وضعیت انتقال از سرور بررسی خواهد شد."));
    }
}

async function poll() {
    if (!selected || pollRequest || pollHalted || busy) return;
    const uid = selected;
    const version = generation;
    const order = ++sequence;
    const controller = new AbortController();
    pollRequest = controller;
    let delay;
    try {
        const job = await api('progress', {uid}, 'GET', 10000, controller);
        if (version !== generation || pollRequest !== controller) return;
        if (!validJob(job) || job.uid !== uid) throw new Error(FilmBaz.t("پاسخ وضعیت دانلود معتبر نیست."));
        if (!accept(job, version, order)) return;
        if (failures) message();
        failures = 0;
        if (!activeStates.has(job.status)) return;
        delay = 1200;
        const retryWait = job.next_attempt_at * 1000 - Date.now() - serverClockOffset;
        if (retryWait > 0) delay = Math.min(8000, Math.max(delay, retryWait));
        if (!running && !busy && !job.worker_active && stepFailures < 6
            && retryWait <= 0 && Date.now() >= stepRetryAt && job.browser_can_step !== false) {
            const ticket = {uid, version};
            running = ticket;
            const requestedBudget = job.step_budget_seconds ?? Number(progress.dataset.stepBudget);
            const stepTimeout = Number.isSafeInteger(requestedBudget) && requestedBudget > 0
                ? (Math.min(86400, requestedBudget) + 30) * 1000 : 45000;
            api('step', {uid}, 'POST', stepTimeout)
                .then(() => {
                    if (version === generation && stepFailures) {
                        stepFailures = stepRetryAt = 0;
                        message();
                    }
                })
                .catch(failure => {
                    if (version !== generation || failure.reason === 'busy') return;
                    if (failure.code === 401 || failure.code === 403) {
                        connectionError(failure);
                        return;
                    }
                    stepFailures++;
                    stepRetryAt = Date.now() + Math.min(16000, 1000 * (2 ** stepFailures));
                    message(stepFailures >= 6 ? FilmBaz.t("پاسخ Worker دریافت نشد. فهرست را برای بررسی دوباره به‌روزرسانی کنید.")
                        : (failure.code ? failure.message : FilmBaz.t("پاسخ اجرای انتقال دریافت نشد. وضعیت سرور دوباره بررسی می‌شود.")));
                })
                .finally(() => {
                    if (running === ticket) running = null;
                    if (version === generation) schedule();
                });
        }
    } catch (failure) {
        if (version === generation && pollRequest === controller) {
            connectionError(failure);
            delay = Math.min(16000, 1000 * (2 ** failures));
        }
    } finally {
        if (pollRequest === controller) {
            pollRequest = null;
            if (version === generation && delay !== undefined) schedule(delay);
        }
    }
}

async function command(action, fields = {}) {
    if (busy) return;
    const version = generation;
    busy = true;
    cancelPoll();
    render(jobs.get(selected));
    message();
    try {
        const result = await api(action, fields);
        if (version !== generation) return;
        if (action === 'download') {
            if (!validJob(result) || result.uid !== fields.uid) throw new Error(FilmBaz.t("پاسخ ایجاد دانلود معتبر نیست."));
            draft = null;
            jobs.set(result.uid, result);
            redrawList();
            selectJob(result.uid);
        } else if (action === 'cleanup') {
            jobs.delete(selected);
            selectJob('');
            redrawList();
        } else if (action === 'cancel' || action === 'pause') {
            if (result.status !== 'ok') throw new Error(FilmBaz.t("درخواست توقف تأیید نشد."));
            message(action === 'pause' ? FilmBaz.t("درخواست مکث ثبت شد.") : FilmBaz.t("درخواست لغو ثبت شد."));
        } else {
            if (!validJob(result) || result.uid !== fields.uid) throw new Error(FilmBaz.t("پاسخ تغییر وضعیت معتبر نیست."));
            if (action === 'resume') url.value = '';
            accept(result, version, ++sequence);
            failures = 0;
        }
    } catch (failure) {
        if (version === generation) message(failure.code ? failure.message : FilmBaz.t("پاسخ سرور دریافت نشد. دوباره تلاش کنید."));
    } finally {
        busy = false;
        render(jobs.get(selected));
        schedule(0);
    }
}

selector.addEventListener('change', () => selectJob(selector.value));
refreshButton.addEventListener('click', async () => {
    try {
        cancelPoll();
        message();
        await refreshJobs();
        failures = 0;
        stepFailures = stepRetryAt = 0;
        pollHalted = false;
        schedule(0);
    } catch (failure) {
        message(failure.code ? failure.message : FilmBaz.t("اتصال به پنل برقرار نشد."));
    }
});
byId('downloadForm').addEventListener('submit', event => {
    event.preventDefault();
    filenameRequest?.abort();
    if (selected) {
        command('resume', {uid: selected, url: url.value.trim()});
    } else {
        const fields = {url: url.value.trim(), file_name: file.value.trim(), save_dir: dir.value.trim(), sha256: sha256.value.trim()};
        const key = JSON.stringify(fields);
        if (draft?.key !== key) {
            const uid = Array.from(crypto.getRandomValues(new Uint8Array(16)), value => value.toString(16).padStart(2, '0')).join('');
            draft = {key, uid};
        }
        command('download', {...fields, uid: draft.uid});
    }
});
pause.addEventListener('click', () => command('pause', {uid: selected}));
cancel.addEventListener('click', () => command('cancel', {uid: selected}));
removePart.addEventListener('click', () => {
    if (window.confirm(FilmBaz.t("فایل ناقص این دانلود حذف شود؟"))) command('delete_partial', {uid: selected});
});
forget.addEventListener('click', () => command('cleanup', {uid: selected}));
url.addEventListener('input', () => {
    clearTimeout(filenameTimer);
    filenameRequest?.abort();
    if (selected || file.value || !/^https?:\/\//i.test(url.value)) return;
    filenameTimer = setTimeout(async () => {
        const requested = url.value.trim();
        filenameRequest = new AbortController();
        try {
            const data = await api('get_filename', {url: requested}, 'POST', 8000, filenameRequest);
            if (!selected && !file.value && requested === url.value.trim() && data.filename) file.value = data.filename;
        } catch (failure) {
            // The filename can still be entered manually.
        }
    }, 500);
});
const menu = byId('popupMenu');
byId('menuBtn').addEventListener('click', () => menu.classList.toggle('show'));
document.addEventListener('click', event => {
    if (!menu.contains(event.target) && event.target !== byId('menuBtn')) menu.classList.remove('show');
});
document.addEventListener('keydown', event => {
    if (event.key === 'Escape') menu.classList.remove('show');
});
render();
refreshJobs(true).catch(failure => message(failure.code ? failure.message : FilmBaz.t("بارگیری فهرست دانلودها ممکن نبود.")));
