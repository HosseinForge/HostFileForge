'use strict';

const pollStatus = document.getElementById('queue-poll-status');
let queue = document.getElementById('queue-jobs');
let previous = new Map();
let pollTimer;
let pollRequest;
let pollErrors = 0;
let pollHalted = false;
let queueMutation = false;

function bytesPerSecond(bytes) {
    const units = ['B', 'KiB', 'MiB', 'GiB', 'TiB'];
    let unit = 0;
    while (bytes >= 1024 && unit < units.length - 1) {
        bytes /= 1024;
        unit++;
    }
    return FilmBaz.number(bytes, {maximumFractionDigits: 1}) + ' ' + units[unit] + '/s';
}

function queueDuration(seconds) {
    const whole = Math.ceil(seconds);
    return [Math.floor(whole / 3600), Math.floor(whole / 60) % 60, whole % 60]
        .map(part => String(part).padStart(2, '0')).join(':');
}

function updateRates(section) {
    const now = performance.now();
    const current = new Map();
    for (const card of section.querySelectorAll('[data-queue-id]')) {
        const {queueId, state, phase, rateBytes, bytes, total} = card.dataset;
        const prior = previous.get(queueId);
        const value = Number(rateBytes);
        const committed = Number(bytes);
        const transferring = ['queued', 'running'].includes(state) && phase === 'transfer';
        current.set(queueId, {at: now, value, committed, transferring});
        if (!rateBytes || !prior?.transferring || !transferring
            || !Number.isFinite(value) || value <= prior.value || now <= prior.at) continue;
        const rate = (value - prior.value) * 1000 / (now - prior.at);
        const speed = document.createElement('bdi');
        speed.textContent = bytesPerSecond(rate);
        card.querySelector('[data-queue-speed]').replaceChildren(speed);
        const remaining = Number(total) - committed;
        if (total && bytes && remaining > 0 && committed > prior.committed) {
            const eta = document.createElement('bdi');
            eta.textContent = queueDuration(remaining * (now - prior.at) / (1000 * (committed - prior.committed)));
            card.querySelector('[data-queue-eta]').replaceChildren(eta);
        }
    }
    previous = current;
}

function pollLater() {
    window.clearTimeout(pollTimer);
    if (!queue || document.hidden || pollHalted || queueMutation) return;
    const active = queue.querySelector('[data-state=queued],[data-state=running],[data-state=retry_wait],[data-state=scanning],[data-state=verifying],[data-state=finalizing]');
    const delay = Math.min(60000,(active ? 7000 : 24000) * 2 ** Math.min(pollErrors,3));
    pollTimer = window.setTimeout(pollQueue,delay);
}

async function pollQueue() {
    if (document.hidden || pollRequest || queueMutation) {
        pollLater();
        return;
    }
    const url = new URL(location.href);
    url.searchParams.set('view', 'live');
    const request = new AbortController();
    pollRequest = request;
    const timeout = window.setTimeout(() => request.abort('timeout'),6000);
    try {
        const response = await fetch(url, {cache: 'no-store', signal: request.signal});
        if (response.redirected || response.status === 401 || response.status === 403) {
            pollHalted = true;
            throw new Error(FilmBaz.t("نشست به پایان رسیده است. برای ورود دوباره، صفحه را بازخوانی کنید."));
        }
        if (!response.ok || !response.headers.get('content-type')?.includes('text/html')) throw new Error(FilmBaz.t("وضعیت صف به‌روز نشد."));
        const snapshot = new DOMParser().parseFromString(await response.text(), 'text/html').getElementById('queue-jobs');
        if (!snapshot) throw new Error(FilmBaz.t("وضعیت صف به‌روز نشد."));
        if (!document.hidden && !queueMutation && !request.signal.aborted) {
            const open = new Map([...queue.querySelectorAll('[data-queue-id]')].map(card =>
                [card.dataset.queueId, new Map([...card.querySelectorAll('details')].map(detail => [detail.dataset.queueDetails, detail.open]))]));
            for (const card of snapshot.querySelectorAll('[data-queue-id]')) {
                const flags = open.get(card.dataset.queueId);
                if (flags) card.querySelectorAll('details').forEach(detail => { detail.open = flags.get(detail.dataset.queueDetails) ?? detail.open; });
            }
            const active = queue.contains(document.activeElement) ? document.activeElement : null;
            const activeCard = active?.closest('[data-queue-id]')?.dataset.queueId;
            const card = [...snapshot.querySelectorAll('[data-queue-id]')].find(item => item.dataset.queueId === activeCard);
            const focusKey = element => element.getAttribute('href') || element.getAttribute('value')
                || element.parentElement.dataset.queueDetails;
            const replacement = active && [...(card || snapshot).querySelectorAll('a,button,summary')].find(item =>
                item.tagName === active.tagName && focusKey(item) === focusKey(active));
            updateRates(snapshot);
            queue.replaceWith(snapshot);
            queue = snapshot;
            (replacement || (active ? card?.querySelector('h2 a,summary') : null))?.focus({preventScroll: true});
            pollStatus.hidden = true;
            pollErrors = 0;
        }
    } catch (error) {
        if (!request.signal.aborted || request.signal.reason === 'timeout') {
            pollErrors++;
            pollStatus.textContent = request.signal.aborted ? FilmBaz.t("زمان بازخوانی وضعیت صف به پایان رسید.")
                : error.message || FilmBaz.t("وضعیت صف به‌روز نشد.");
            pollStatus.hidden = false;
        }
    } finally {
        window.clearTimeout(timeout);
        pollRequest = null;
        pollLater();
    }
}

if (queue) {
    updateRates(queue);
    pollLater();
    document.addEventListener('visibilitychange', () => {
        if (document.hidden) pollRequest?.abort();
        pollLater();
    });
}

const selectAll = document.getElementById('trash-select-all');
if (selectAll) {
    const choices = [...document.querySelectorAll('#trash-selection [name="trash_ids[]"]:enabled')];
    selectAll.hidden = choices.length === 0;
    const refreshSelection = () => {
        const count = choices.filter(item => item.checked).length;
        selectAll.checked = count > 0 && count === choices.length;
        selectAll.indeterminate = count > 0 && count < choices.length;
        for (const button of document.querySelectorAll('#trash-selection [value=restore],#trash-selection [value=review_purge]')) {
            button.disabled = count === 0;
        }
        document.getElementById('trash-selection-status').textContent = FilmBaz.t("transfer.selectedCount",{count:FilmBaz.number(count)});
    };
    selectAll.addEventListener('change', () => {
        choices.forEach(choice => { choice.checked = selectAll.checked; });
        refreshSelection();
    });
    for (const choice of choices) {
        choice.addEventListener('change',refreshSelection);
    }
    window.addEventListener('pageshow',refreshSelection);
    refreshSelection();
}

const picker = document.getElementById('restore-pick-folder');
if (picker) {
    const destination = document.getElementById('restore-target');
    const alternate = document.querySelector('#trash-selection [name=alternate_target]');
    picker.hidden = false;
    picker.addEventListener('click',() => TransferConsole.folders(destination));
    destination.addEventListener('change',() => { alternate.checked = true; });
}

const review = document.getElementById('trash-purge-review');
if (review && typeof HTMLDialogElement === 'function') {
    const confirmation = document.createElement('dialog');
    confirmation.className = 'transfer-dialog';
    confirmation.id = 'trash-purge-dialog';
    confirmation.setAttribute('aria-labelledby','trash-confirm-title');
    review.replaceWith(confirmation);
    confirmation.append(review);
    const dismiss = review.querySelector('[data-trash-cancel]');
    dismiss.setAttribute('autofocus','');
    confirmation.addEventListener('cancel',event => {
        event.preventDefault();
        location.assign(dismiss.href);
    });
    confirmation.showModal();
}

document.addEventListener('submit',async event => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement) || form.method !== 'post') return;
    if (form.dataset.sending) {
        event.preventDefault();
        return;
    }
    if (form.hasAttribute('data-queue-confirm') && !form.dataset.approved) {
        event.preventDefault();
        if (queueMutation) return;
        queueMutation = true;
        pollRequest?.abort();
        const approved = await TransferConsole.confirm({title:FilmBaz.t("لغو"),action:FilmBaz.t("لغو"),
            subject:form.dataset.queueConfirm,message:FilmBaz.t("transfer.cancelOperation")});
        if (approved && form.isConnected) {
            form.dataset.approved = 'true';
            form.requestSubmit(event.submitter);
        } else {
            queueMutation = false;
            pollLater();
        }
        return;
    }
    form.dataset.sending = 'true';
    form.setAttribute('aria-busy','true');
    event.submitter?.setAttribute('aria-disabled','true');
    queueMutation = true;
    pollRequest?.abort();
});
window.addEventListener('pageshow',event => {
    if (!event.persisted) return;
    for (const form of document.querySelectorAll('form[data-sending]')) {
        delete form.dataset.sending;
        delete form.dataset.approved;
        form.removeAttribute('aria-busy');
        form.querySelector('[aria-disabled=true]')?.removeAttribute('aria-disabled');
    }
    queueMutation = false;
    pollLater();
});
