'use strict';

const pollStatus = document.getElementById('queue-poll-status');
let queue = document.getElementById('queue-jobs');
let previous = new Map();
let pollTimer;
let polling = false;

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
    if (!document.hidden) pollTimer = window.setTimeout(pollQueue, 7000);
}

async function pollQueue() {
    if (document.hidden || polling) {
        pollLater();
        return;
    }
    polling = true;
    const url = new URL(location.href);
    url.searchParams.set('view', 'live');
    const request = new AbortController();
    const timeout = window.setTimeout(() => request.abort(), 6000);
    try {
        const response = await fetch(url, {cache: 'no-store', signal: request.signal});
        if (response.redirected) throw new Error(FilmBaz.t("نشست به پایان رسیده است. برای ورود دوباره، صفحه را بازخوانی کنید."));
        if (!response.ok) throw new Error(FilmBaz.t("وضعیت صف به‌روز نشد."));
        const snapshot = new DOMParser().parseFromString(await response.text(), 'text/html').getElementById('queue-jobs');
        if (!snapshot) throw new Error(FilmBaz.t("وضعیت صف به‌روز نشد."));
        if (!document.hidden) {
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
        }
    } catch (error) {
        pollStatus.textContent = error.name === 'AbortError' ? FilmBaz.t("زمان بازخوانی وضعیت صف به پایان رسید.")
            : error.message || FilmBaz.t("وضعیت صف به‌روز نشد.");
        pollStatus.hidden = false;
    } finally {
        window.clearTimeout(timeout);
        polling = false;
        pollLater();
    }
}

if (queue) {
    updateRates(queue);
    pollLater();
    document.addEventListener('visibilitychange', pollLater);
}

const selectAll = document.getElementById('trash-select-all');
if (selectAll) {
    const choices = [...document.querySelectorAll('#trash-selection [name="trash_ids[]"]:enabled')];
    selectAll.hidden = choices.length === 0;
    selectAll.addEventListener('change', () => choices.forEach(choice => { choice.checked = selectAll.checked; }));
    for (const choice of choices) {
        choice.addEventListener('change', () => {
            const count = choices.filter(item => item.checked).length;
            selectAll.checked = count === choices.length;
            selectAll.indeterminate = count > 0 && count < choices.length;
        });
    }
}

const picker = document.getElementById('restore-pick-folder');
if (picker) {
    const destination = document.getElementById('restore-target');
    const alternate = document.querySelector('#trash-selection [name=alternate_target]');
    const folderList = document.getElementById('restore-folder-list');
    let folderRequest;
    picker.hidden = false;

    function folderButton(text, handler, parent = folderList) {
        const button = document.createElement('button');
        button.type = 'button';
        button.textContent = text;
        button.addEventListener('click', handler);
        parent.append(button);
    }

    async function showFolders(path, page = 1) {
        folderRequest?.abort();
        folderRequest = new AbortController();
        const {signal} = folderRequest;
        const url = new URL('downloadFileManager.php', location.href);
        url.search = new URLSearchParams({view: 'picker', path, page});
        folderList.hidden = false;
        folderList.textContent = FilmBaz.t("در حال خواندن پوشه‌ها…");
        try {
            const response = await fetch(url, {signal, cache: 'no-store'});
            if (response.redirected) throw new Error(FilmBaz.t("نشست به پایان رسیده است. دوباره وارد شوید."));
            const data = await response.json();
            if (!response.ok) throw new Error(data.message || FilmBaz.t("پوشه‌ها در دسترس نیستند."));
            if (signal.aborted) return;
            const choices = document.createElement('ul');
            folderList.replaceChildren();
            if (data.path) folderButton(FilmBaz.t("پوشهٔ والد"), () => showFolders(data.path.split('/').slice(0, -1).join('/')));
            folderButton(FilmBaz.t("انتخاب /") + data.path, () => {
                destination.value = data.path;
                alternate.checked = true;
                folderList.hidden = true;
                destination.focus();
            });
            for (const folder of data.folders) {
                const row = document.createElement('li');
                folderButton(folder.name, () => showFolders(folder.path), row);
                choices.append(row);
            }
            folderList.append(choices);
            if (data.page > 1) folderButton(FilmBaz.t("قبلی"), () => showFolders(data.path, data.page - 1));
            if (data.page < data.pages) folderButton(FilmBaz.t("بعدی"), () => showFolders(data.path, data.page + 1));
        } catch (error) {
            if (!signal.aborted) folderList.textContent = error.message || FilmBaz.t("خواندن پوشه‌ها ممکن نشد.");
        }
    }

    picker.addEventListener('click', () => showFolders(destination.value));
}
