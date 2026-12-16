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
const browserStep = byId('browserStepBtn');
const activeStates = new Set(['queued', 'retrying', 'interrupted', 'downloading', 'stalled', 'verifying', 'finalizing']);
const linkFailures = new Set(['source_denied_or_expired','source_expired','source_authentication']);
const stateLabels = {
    queued:'در صف', retrying:'در انتظار تلاش مجدد', interrupted:'متوقف‌شده', downloading:'transfer.downloading',
    stalled:'transfer.stalled', verifying:'در حال راستی‌آزمایی', finalizing:'در حال انتشار', paused:'مکث‌شده',
    cancelled:'لغوشده', completed:'تکمیل‌شده', deleted_partial:'transfer.partialRemoved',
    deleting_partial:'transfer.removingPartial', failed:'ناموفق',
};
const transferModes = {
    segmented: FilmBaz.t("انتقال مرحله‌ای"),
    open: FilmBaz.t("بازهٔ باز"),
    continuous: FilmBaz.t("انتقال پیوسته"),
    replaying: FilmBaz.t("اعتبارسنجی پیشوند و بازیابی"),
};
const jobs = new Map();
let selected = '';
let driver = '';
let generation = 0;
let sequence = 0;
const receivedOrder = new Map();
const stopRequests = new Map();
let publicationSelection = '';
let pollDriverNext = true;
let timer;
let pollRequest;
let listRequest;
let listTimer;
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
let listPage = 1;
let restoreSelection = true;
const pageSize = 12;

function stateKey(job) { return linkFailures.has(job.reason) ? 'source_expired' : job.status; }
function stateLabel(job) { return FilmBaz.t(linkFailures.has(job.reason) ? "transfer.sourceExpired" : (stateLabels[job.status] || "نامشخص")); }
function matchesFilter(job,value) {
    switch (value) {
        case 'active': return activeStates.has(job.status);
        case 'paused': return job.status === 'paused';
        case 'completed': return job.status === 'completed';
        case 'problem': return linkFailures.has(job.reason) || ['failed','cancelled','interrupted','stalled'].includes(job.status);
        default: return true;
    }
}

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
    TransferConsole.text(error,text);
    error.hidden = !text;
}

function showDetails() {
    byId('download-detail-loading').hidden = true;
    byId('download-details').hidden = false;
    byId('download-details').closest('section').removeAttribute('aria-busy');
}

function setDriver(uid) {
    if (driver === uid) return;
    driver = uid;
    stepFailures = stepRetryAt = 0;
    try { localStorage.setItem(location.pathname + ':transfer-driver',uid); } catch { /* Optional display state. */ }
    renderRecords();
}

function metric(parent,label,value) {
    const row = TransferConsole.element('div','',parent);
    TransferConsole.element('dt',FilmBaz.t(label),row);
    TransferConsole.element('bdi',value,TransferConsole.element('dd','',row));
}

function date(value) {
    if (!Number.isSafeInteger(value) || value <= 0) return '—';
    return FilmBaz.date(new Date(value * 1000),{dateStyle:'medium',timeStyle:'short'});
}

function render(job) {
    const editingUrl = !job || (job.can_replace_url ?? job.can_resume);
    const needsLink = job && linkFailures.has(job.reason);
    selector.disabled = busy;
    byId('newDownload').disabled = busy;
    refreshButton.disabled = busy || refreshing;
    url.disabled = !editingUrl || busy;
    url.required = !job;
    url.placeholder = job ? (needsLink ? FilmBaz.t("لینک تازهٔ همان فایل") : FilmBaz.t("لینک جایگزین (اختیاری)")) : 'https://example.com/file.zip';
    dir.readOnly = file.readOnly = Boolean(job) || busy;
    byId('downloadPicker').disabled = busy;
    byId('download-url-field').hidden = !editingUrl;
    byId('download-replacement-note').hidden = !job || !editingUrl;
    byId('download-destination-field').hidden = byId('download-filename-field').hidden = Boolean(job);
    byId('checksumOptions').hidden = Boolean(job);
    submit.disabled = busy || Boolean(job && !job.can_resume);
    submit.hidden = Boolean(job && !job.can_resume);
    submit.textContent = job ? FilmBaz.t("ادامه دانلود") : FilmBaz.t("شروع دانلود");
    const stopRequest = job && activeStates.has(job.status) ? stopRequests.get(job.uid) : '';
    if (job && !stopRequest) stopRequests.delete(job.uid);
    pause.disabled = busy || Boolean(stopRequest);
    cancel.disabled = busy || stopRequest === 'cancel';
    pause.hidden = !job?.can_pause;
    cancel.hidden = !job?.can_cancel;
    browserStep.hidden = !job || job.uid === driver || !activeStates.has(job.status) || job.worker_active || job.browser_can_step === false;
    browserStep.disabled = busy;
    removePart.disabled = busy;
    removePart.hidden = !(job?.can_delete_partial && !job.worker_active);
    forget.hidden = !job?.can_cleanup;
    forget.disabled = busy;
    byId('download-inspector').hidden = !job;
    const badge = byId('download-state');
    badge.hidden = !job;
    TransferConsole.text(byId('download-title'),job?.file || FilmBaz.t("دانلود جدید"));
    TransferConsole.text(sts,job?.msg || '');
    if (!job) return;
    badge.dataset.state = stateKey(job);
    TransferConsole.text(badge,stopRequest ? FilmBaz.t(stopRequest === 'pause' ? "transfer.pausePending" : "transfer.cancelPending") : stateLabel(job));
    TransferConsole.text(byId('download-path'),[job.published_dir ?? job.dir,job.published_file ?? job.file].filter(Boolean).join('/'));
    if (job.percent === null) bar.removeAttribute('value');
    else if (!bar.hasAttribute('value') || bar.value !== job.percent) bar.value = job.percent;
    TransferConsole.text(byId('download-percent'),job.percent === null ? FilmBaz.t("حجم نامشخص")
        : FilmBaz.number(job.percent / 100,{style:'percent'}) + (job.status === 'completed' ? '' : ' · ' + FilmBaz.t("transfer.committedProgress")));
    const facts = document.createDocumentFragment();
    const bytes = TransferConsole.bytes;
    metric(facts,"حجم ثبت‌شده",bytes(job.downloaded));
    metric(facts,"حجم کل",job.total === null ? FilmBaz.t("حجم نامشخص") : bytes(job.total));
    if (job.checked_bytes != null || job.integrity?.source_sha256 === 'verified') {
        metric(facts,"حجم راستی‌آزمایی‌شده",bytes(job.integrity?.source_sha256 === 'verified' ? job.downloaded : job.checked_bytes));
    }
    if (job.worker_active && job.status === 'downloading' && Number.isFinite(job.speed_bps) && job.speed_bps > 0) {
        metric(facts,"سرعت فعلی",bytes(job.speed_bps) + '/s');
        if (job.total !== null && Number.isFinite(job.eta_seconds) && job.eta_seconds > 0) {
            metric(facts,"زمان باقی‌ماندهٔ تقریبی",TransferConsole.seconds(job.eta_seconds));
        }
    }
    if (job.retry_count) metric(facts,"تعداد تلاش مجدد",FilmBaz.number(job.retry_count) + ' / ' + FilmBaz.number(job.max_attempts));
    if (job.status === 'retrying') {
        metric(facts,"تلاش مجدد بعدی",TransferConsole.seconds(Math.max(0,(job.next_attempt_at * 1000 - Date.now() - serverClockOffset) / 1000)));
    }
    const mode = transferModes[job.transfer_mode];
    if (typeof mode === 'string') metric(facts,"transfer.transferMode",mode);
    metric(facts,"آخرین به‌روزرسانی",date(job.updated_at));
    byId('download-metrics').replaceChildren(facts);
    const state = running?.uid === job.uid ? "transfer.browserRunning" : job.worker_active ? "transfer.workerActive"
        : driver === job.uid ? "transfer.browserDriver" : activeStates.has(job.status) ? "transfer.waiting" : '';
    TransferConsole.text(byId('browser-step-state'),[state ? FilmBaz.t(state) : '',
        job.continuous_required && job.status !== 'completed' ? FilmBaz.t("سرور مبدأ به اجرای پیوسته نیاز دارد.") : ''].filter(Boolean).join(' · '));
    const links = byId('download-links');
    const destination = job.published_dir ?? job.dir;
    const target = publicationSelection === job.uid && job.status === 'completed' && job.publication_available !== false
        ? TransferConsole.publicUrl(job.file_url) : null;
    const signature = JSON.stringify([job.uid,destination,target?.href,job.published_file]);
    if (links.dataset.signature !== signature) {
        links.dataset.signature = signature;
        links.replaceChildren();
        const folder = TransferConsole.element('a',FilmBaz.t("transfer.openDestination"),links);
        folder.className = 'transfer-button';
        folder.href = 'downloadFileManager/downloadFileManager.php?' + new URLSearchParams({path:destination});
        if (target) {
            const link = TransferConsole.element('a',FilmBaz.t("دانلود فایل"),links);
            link.className = 'result-link transfer-button';
            link.setAttribute('href',job.file_url);
            link.target = '_blank';
            link.rel = 'noopener noreferrer';
            TransferConsole.button(FilmBaz.t("کپی لینک"),links,() => {
                const version = generation;
                const order = ++sequence;
                TransferConsole.copy(null,sts,async () => {
                    const latest = await api('progress',{uid:job.uid},'GET');
                    if (version !== generation) throw new DOMException('Selection changed','AbortError');
                    if (!validJob(latest) || latest.uid !== job.uid) throw new Error(FilmBaz.t("پاسخ وضعیت دانلود معتبر نیست."));
                    if (!accept(latest,version,order,true) && jobs.get(job.uid)?.file_url !== latest.file_url) {
                        throw new DOMException('Status changed','AbortError');
                    }
                    return latest.file_url;
                });
            });
        }
    }
}

function renderRecords() {
    const {element,button,text,bytes} = TransferConsole;
    const list = byId('download-rows');
    const active = document.activeElement?.dataset.downloadId;
    const query = byId('download-query').value.toLocaleLowerCase().trim();
    const filter = byId('download-filter').value;
    const sort = byId('download-sort').value;
    const all = [...jobs.values()];
    const visible = all.filter(job => matchesFilter(job,filter) && (job.dir + '/' + job.file).toLocaleLowerCase().includes(query));
    visible.sort((a,b) => sort === 'name' ? a.file.localeCompare(b.file)
        : (sort === 'created' ? (b.created_at ?? b.updated_at) - (a.created_at ?? a.updated_at) : b.updated_at - a.updated_at));
    const pages = Math.max(1,Math.ceil(visible.length / pageSize));
    listPage = Math.min(listPage,pages);
    const records = visible.slice((listPage - 1) * pageSize,listPage * pageSize);
    const key = JSON.stringify([selected,driver,listPage,records.map(job => [job.uid,job.status,job.reason,job.downloaded,
        job.total,job.updated_at,job.worker_active,job.percent,job.speed_bps])]);
    if (list.dataset.key !== key) {
        list.dataset.key = key;
        list.replaceChildren();
        for (const job of records) {
            const record = element('article','',list);
            record.className = 'transfer-record';
            record.dataset.downloadRecord = job.uid;
            const heading = element('div','',record);
            heading.className = 'transfer-record-heading';
            const choose = button('',heading,() => {
                selectJob(job.uid);
                byId('download-title').tabIndex = -1;
                byId('download-title').focus();
            });
            choose.className = 'transfer-title-link';
            choose.dataset.downloadId = job.uid;
            choose.setAttribute('aria-pressed',String(selected === job.uid));
            element('bdi',job.file,choose);
            const badge = element('span',stateLabel(job),heading);
            badge.className = 'transfer-badge';
            badge.dataset.state = stateKey(job);
            const path = element('p','',record);
            path.className = 'transfer-quiet';
            element('bdi',job.dir || '/',path).dir = 'ltr';
            const metrics = element('p','',record);
            metrics.className = 'transfer-quiet';
            element('bdi',bytes(job.downloaded) + ' / ' + (job.total === null ? FilmBaz.t("حجم نامشخص") : bytes(job.total)),metrics);
            metrics.append(' · ',date(job.updated_at));
            if (job.worker_active && job.status === 'downloading' && job.speed_bps > 0) metrics.append(' · ',bytes(job.speed_bps),'/s');
            if (job.uid === driver || job.worker_active) metrics.append(' · ',FilmBaz.t(job.uid === driver ? "transfer.browserDriver" : "transfer.workerActive"));
            if (activeStates.has(job.status)) {
                const indicator = element('progress','',record);
                indicator.max = 100;
                indicator.setAttribute('aria-label',FilmBaz.t("transfer.committedProgress") + ' · ' + job.file);
                if (job.percent !== null) indicator.value = job.percent;
            }
        }
        if (active) [...list.querySelectorAll('button')].find(item => item.dataset.downloadId === active)?.focus({preventScroll:true});
    }
    text(byId('download-summary'),FilmBaz.t("transfer.jobSummary",{
        total:FilmBaz.number(all.length),active:FilmBaz.number(all.filter(job => activeStates.has(job.status)).length),
    }));
    const notice = byId('download-list-status');
    notice.hidden = visible.length > 0;
    text(notice,FilmBaz.t(all.length ? "موردی یافت نشد" : "transfer.emptyDownloads"));
    const pager = byId('download-pages');
    pager.hidden = pages === 1;
    if (pager.dataset.key !== listPage + '/' + pages) {
        pager.dataset.key = listPage + '/' + pages;
        const restore = pager.contains(document.activeElement);
        pager.replaceChildren();
        const prev = button(FilmBaz.t("قبلی"),pager,() => { listPage--; renderRecords(); });
        element('span',FilmBaz.number(listPage) + ' / ' + FilmBaz.number(pages),pager);
        const next = button(FilmBaz.t("بعدی"),pager,() => { listPage++; renderRecords(); });
        prev.disabled = listPage === 1;
        next.disabled = listPage === pages;
        if (restore) (next.disabled ? prev : next).focus({preventScroll:true});
    }
}

function redrawList() {
    const options = [new Option(FilmBaz.t("دانلود جدید"), '')];
    for (const job of jobs.values()) {
        options.push(new Option(job.dir ? job.dir + '/' + job.file : job.file, job.uid));
    }
    selector.replaceChildren(...options);
    selector.value = selected;
    renderRecords();
}

function selectJob(uid) {
    if (uid === selected) return;
    selected = uid;
    publicationSelection = '';
    generation++;
    failures = 0;
    pollHalted = false;
    cancelPoll();
    clearTimeout(filenameTimer);
    filenameRequest?.abort();
    url.value = file.value = sha256.value = '';
    dir.value = uid ? '' : dir.dataset.initialFolder || '';
    try {
        localStorage.setItem(location.pathname + ':filmbaz-job', uid);
    } catch (failure) {
        // Server-side job list works when storage is disabled.
    }
    selector.value = uid;
    message();
    render(jobs.get(uid));
    renderRecords();
    if (uid || driver) schedule(0);
}

async function refreshJobs(restore = false,quiet = false) {
    if (refreshing) return;
    const version = generation;
    const order = ++sequence;
    const request = new AbortController();
    listRequest = request;
    refreshing = true;
    refreshButton.disabled = true;
    try {
        const response = await api('jobs',{},'GET',10000,request);
        if (version !== generation || listRequest !== request) return;
        if (!Array.isArray(response.jobs) || !response.jobs.every(validJob)) {
            throw new Error(FilmBaz.t("پاسخ فهرست دانلود معتبر نیست."));
        }
        const incoming = new Set(response.jobs.map(job => job.uid));
        const wasSelected = selected;
        for (const job of response.jobs) {
            if ((receivedOrder.get(job.uid) ?? 0) <= order) {
                receivedOrder.set(job.uid,order);
                jobs.set(job.uid,job);
            }
        }
        for (const uid of jobs.keys()) {
            if (!incoming.has(uid) && (receivedOrder.get(uid) ?? 0) <= order) jobs.delete(uid);
        }
        redrawList();
        if (restore) {
            let last = '';
            let lastDriver = null;
            try {
                last = localStorage.getItem(location.pathname + ':filmbaz-job') ?? localStorage.getItem('filmbaz-job');
                lastDriver = localStorage.getItem(location.pathname + ':transfer-driver');
            } catch (failure) {
                // The account's latest available job is used below.
            }
            const restored = jobs.get(lastDriver ?? last);
            if (restored && activeStates.has(restored.status)) setDriver(restored.uid);
            if (restoreSelection && !dir.dataset.initialFolder && jobs.has(last)) selectJob(last);
            if (driver && !selected) schedule(0);
        } else if (wasSelected && !jobs.has(wasSelected)) {
            selectJob('');
        } else if (selected) {
            render(jobs.get(selected));
        }
        if (response.unreadable_jobs) message(FilmBaz.t("خواندن وضعیت برخی دانلودها ممکن نبود."));
    } catch (failure) {
        if (!quiet || !request.signal.aborted) throw failure;
    } finally {
        if (listRequest === request) listRequest = null;
        refreshing = false;
        refreshButton.disabled = busy;
        if (restore) showDetails();
        scheduleList();
    }
}

function scheduleList() {
    clearTimeout(listTimer);
    if (!document.hidden && !pollHalted && [...jobs.values()].some(job => activeStates.has(job.status))) {
        listTimer = setTimeout(async () => {
            try { await refreshJobs(false,true); }
            catch (failure) {
                if ([401,403].includes(failure.code)) connectionError(failure);
                else {
                    const notice = byId('download-list-status');
                    notice.hidden = false;
                    TransferConsole.text(notice,FilmBaz.t("transfer.stale"));
                    clearTimeout(listTimer);
                    listTimer = setTimeout(scheduleList,15000);
                }
            }
        },15000);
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
    if ((driver || (selected && !document.hidden)) && !pollRequest && !pollHalted) timer = setTimeout(poll, delay);
}

function accept(job, version, order, fromProgress = false) {
    if (version !== generation || order < (receivedOrder.get(job.uid) ?? 0)) return false;
    receivedOrder.set(job.uid,order);
    jobs.set(job.uid, job);
    if (job.uid === selected) {
        if (fromProgress) publicationSelection = job.status === 'completed' ? job.uid : '';
        render(job);
    }
    renderRecords();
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
    if ((!selected && !driver) || pollRequest || pollHalted || busy || (document.hidden && !driver)) return;
    const drive = driver && (!selected || selected === driver || document.hidden || pollDriverNext);
    const uid = drive ? driver : selected;
    pollDriverNext = !drive;
    const version = generation;
    const order = ++sequence;
    const controller = new AbortController();
    pollRequest = controller;
    let delay;
    try {
        const job = await api('progress', {uid}, 'GET', 10000, controller);
        if (version !== generation || pollRequest !== controller) return;
        if (!validJob(job) || job.uid !== uid) throw new Error(FilmBaz.t("پاسخ وضعیت دانلود معتبر نیست."));
        if (!accept(job, version, order,true)) {
            if (driver || selected === uid) delay = 1200;
            return;
        }
        if (failures) message();
        failures = 0;
        if (!activeStates.has(job.status)) {
            if (uid === driver) setDriver('');
            if (driver || (uid !== selected && activeStates.has(jobs.get(selected)?.status))) delay = 1200;
            return;
        }
        delay = 1200;
        const retryWait = job.next_attempt_at * 1000 - Date.now() - serverClockOffset;
        if (retryWait > 0) delay = Math.min(8000, Math.max(delay, retryWait));
        if (uid === driver && !running && !busy && !job.worker_active && stepFailures < 6
            && retryWait <= 0 && Date.now() >= stepRetryAt && job.browser_can_step !== false) {
            const ticket = {uid};
            running = ticket;
            if (uid === selected) render(job);
            const requestedBudget = job.step_budget_seconds ?? Number(progress.dataset.stepBudget);
            const stepTimeout = Number.isSafeInteger(requestedBudget) && requestedBudget > 0
                ? (Math.min(86400, requestedBudget) + 30) * 1000 : 45000;
            api('step', {uid}, 'POST', stepTimeout)
                .then(() => {
                    if (uid === driver && stepFailures) {
                        stepFailures = stepRetryAt = 0;
                        message();
                    }
                })
                .catch(failure => {
                    if (uid !== driver || failure.reason === 'busy') return;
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
                    schedule();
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
            receivedOrder.set(result.uid,++sequence);
            jobs.set(result.uid, result);
            if (activeStates.has(result.status)) setDriver(result.uid);
            redrawList();
            selectJob(result.uid);
        } else if (action === 'cleanup') {
            if (driver === selected) setDriver('');
            jobs.delete(selected);
            selectJob('');
            redrawList();
        } else if (action === 'cancel' || action === 'pause') {
            if (result.status !== 'ok') throw new Error(FilmBaz.t("درخواست توقف تأیید نشد."));
            stopRequests.set(selected,action);
            message(action === 'pause' ? FilmBaz.t("درخواست مکث ثبت شد.") : FilmBaz.t("درخواست لغو ثبت شد."));
        } else {
            if (!validJob(result) || result.uid !== fields.uid) throw new Error(FilmBaz.t("پاسخ تغییر وضعیت معتبر نیست."));
            if (action === 'resume') {
                url.value = '';
                if (activeStates.has(result.status)) setDriver(result.uid);
            }
            accept(result, version, ++sequence);
            failures = 0;
        }
    } catch (failure) {
        if (version === generation) message(failure.code ? failure.message : FilmBaz.t("پاسخ سرور دریافت نشد. دوباره تلاش کنید."));
    } finally {
        busy = false;
        render(jobs.get(selected));
        schedule(0);
        scheduleList();
    }
}

selector.addEventListener('change', () => selectJob(selector.value));
byId('newDownload').addEventListener('click', () => {
    restoreSelection = false;
    selectJob('');
    showDetails();
    url.focus();
});
byId('downloadPicker').addEventListener('click', () => TransferConsole.folders(dir));
for (const id of ['download-query','download-filter','download-sort']) {
    byId(id).addEventListener(id === 'download-query' ? 'input' : 'change', () => { listPage = 1; renderRecords(); });
}
browserStep.addEventListener('click', () => {
    if (!selected || browserStep.disabled || browserStep.hidden) return;
    setDriver(selected);
    cancelPoll();
    render(jobs.get(selected));
    schedule(0);
});
document.addEventListener('visibilitychange', () => {
    if (document.hidden) {
        listRequest?.abort();
        if (!driver) cancelPoll();
    } else {
        schedule(0);
    }
    scheduleList();
});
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
function confirmDownload(control,commandName,help) {
    control.addEventListener('click',async () => {
        const job = jobs.get(selected);
        if (!job || busy) return;
        if (await TransferConsole.confirm({title:control.textContent,action:control.textContent,message:FilmBaz.t(help),
            subject:[job.dir,job.file].filter(Boolean).join('/')}) && job.uid === selected && !control.hidden) {
            command(commandName,{uid:job.uid});
        }
    });
}
confirmDownload(cancel,'cancel',"transfer.cancelDownload");
confirmDownload(removePart,'delete_partial',"transfer.deletePartial");
confirmDownload(forget,'cleanup',"transfer.removeHistory");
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
render();
refreshJobs(true).catch(failure => {
    message(failure.code ? failure.message : FilmBaz.t("بارگیری فهرست دانلودها ممکن نبود."));
    TransferConsole.text(byId('download-list-status'),FilmBaz.t("transfer.stale"));
});
