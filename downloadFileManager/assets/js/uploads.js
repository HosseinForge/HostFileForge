'use strict';

(() => {
    const mib = 1048576;
    const ui = id => document.getElementById(id);
    const csrf = document.querySelector('meta[name=csrf-token]').content;
    const entries = [];
    let limits = { chunk_bytes: 4 * mib, max_chunk_bytes: 8 * mib, max_bytes: 0 };
    let busy = false;
    let hideCompleted = false;
    let folders = { path: '', page: 1, pages: 1 };
    const url = id => 'uploadAction.php' + (id ? '?id=' + encodeURIComponent(id) : '');
    const pause = ms => new Promise(resolve => setTimeout(resolve, ms));
    const bytes = n => !Number.isFinite(n) ? '—' : (n < mib ? Math.round(n / 1024) + ' KiB' : (n / mib).toFixed(2) + ' MiB');
    const seconds = n => Number.isFinite(n) ? Math.round(n) + FilmBaz.t(" ثانیه") : '—';
    const statuses = {
        initializing: FilmBaz.t("آماده‌سازی"), waiting_for_source: FilmBaz.t("در انتظار انتخاب فایل"), queued: FilmBaz.t("در صف"),
        uploading: FilmBaz.t("در حال آپلود"), paused: FilmBaz.t("توقف موقت"), interrupted: FilmBaz.t("ارتباط قطع شد"),
        uploaded: FilmBaz.t("داده کامل است، در انتظار بررسی"), verifying: FilmBaz.t("در حال بررسی سلامت فایل"),
        finalizing: FilmBaz.t("در حال انتشار"), published: FilmBaz.t("در حال تکمیل انتشار"), completed: FilmBaz.t("تکمیل‌شده"),
        cancelling: FilmBaz.t("در حال لغو"), cancelled: FilmBaz.t("لغوشده"), failed: FilmBaz.t("ناموفق"), recovery_required: FilmBaz.t("نیازمند بازیابی"),
    };

    async function request(id, body) {
        const options = body ? {
            method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
            body: JSON.stringify(body),
        } : {};
        const response = await fetch(url(id), options);
        const data = await response.json().catch(() => ({}));
        if (!response.ok) throw Object.assign(new Error(data.message || FilmBaz.t("درخواست آپلود انجام نشد.")), { status: response.status, reason: data.reason });
        return data;
    }

    function uploadChunk(entry, blob, sha, offset) {
        return new Promise((resolve, reject) => {
            const xhr = new XMLHttpRequest();
            xhr.open('PUT', url(entry.job.id));
            xhr.timeout = 90000;
            xhr.setRequestHeader('Content-Type', 'application/octet-stream');
            xhr.setRequestHeader('X-CSRF-Token', csrf);
            xhr.setRequestHeader('Upload-Offset', String(offset));
            xhr.setRequestHeader('Upload-Sha256', sha);
            xhr.upload.onprogress = event => {
                entry.sent = offset + event.loaded;
                showProgress(entry);
            };
            const interrupted = () => reject(new Error(FilmBaz.t("ارتباط قطع شد. نقطهٔ ثبت‌شده دوباره بررسی می‌شود.")));
            xhr.onerror = xhr.onabort = xhr.ontimeout = interrupted;
            xhr.onload = () => {
                let data;
                try { data = JSON.parse(xhr.responseText); } catch { data = {}; }
                if (xhr.status < 200 || xhr.status >= 300) {
                    reject(Object.assign(new Error(data.message || FilmBaz.t("این قطعه دریافت نشد.")), {
                        status: xhr.status, reason: data.reason, delay: Number(xhr.getResponseHeader('Retry-After')),
                    }));
                } else resolve(data);
            };
            xhr.send(blob);
        });
    }

    function element(tag, text, parent) {
        const node = document.createElement(tag);
        node.textContent = text;
        if (parent) parent.append(node);
        return node;
    }

    function button(label, parent, click) {
        const result = element('button', label, parent);
        result.type = 'button';
        result.addEventListener('click', click);
        return result;
    }

    function showProgress(entry) {
        if (!entry.progress || !entry.progress.isConnected) return;
        const offset = entry.job?.offset || 0;
        const size = entry.job?.size || entry.file?.size || 0;
        const elapsed = entry.started ? (performance.now() - entry.started) / 1000 : NaN;
        const mean = elapsed > 0 ? (offset - entry.firstOffset) / elapsed : NaN;
        entry.progress.value = size > 0 ? Math.min(entry.job?.state === 'completed' ? 100 : 99, offset / size * 100) : 0;
        entry.metrics.textContent = [
            FilmBaz.t("اندازه ") + bytes(size), FilmBaz.t("ارسال‌شده ") + bytes(entry.sent ?? offset),
            FilmBaz.t("ثبت‌شده ") + bytes(offset), FilmBaz.t("راستی‌آزمایی‌شده ") + bytes(entry.job?.verified ?? 0),
            FilmBaz.t("سرعت لحظه‌ای ") + bytes(entry.speed) + '/s', FilmBaz.t("سرعت متوسط ") + bytes(mean) + '/s',
            FilmBaz.t("زمان سپری‌شده ") + seconds(elapsed), FilmBaz.t("زمان باقی‌ماندهٔ تقریبی ") + seconds(mean > 0 ? (size - offset) / mean : NaN),
            FilmBaz.t("اندازهٔ قطعه ") + bytes(entry.chunk), FilmBaz.t("تلاش مجدد ") + ((entry.retries || 0) + (entry.job?.retries || 0)),
        ].join(' · ');
    }

    function render() {
        ui('upload-rows').replaceChildren();
        const total = entries.reduce((sum, item) => sum + (item.job?.size || item.file?.size || 0), 0);
        const committed = entries.reduce((sum, item) => sum + (item.job?.offset || 0), 0);
        if (entries.length) element('p', FilmBaz.t("حجم ثبت‌شدهٔ صف ") + bytes(committed) + FilmBaz.t(" از ") + bytes(total), ui('upload-rows'));
        for (const entry of entries) {
            if (hideCompleted && entry.job?.state === 'completed') continue;
            const card = element('article', '', ui('upload-rows'));
            card.className = 'upload-card';
            card.dataset.uploadId = entry.job?.id || '';
            card.dataset.state = entry.job?.state || 'queued';
            element('h2', entry.job?.filename || entry.filename, card);
            const path = element('p', entry.job?.destination || ((entry.folder ? entry.folder + '/' : '') + entry.filename), card);
            path.className = 'upload-path';
            element('p', entry.note || statuses[entry.job?.state || 'queued'] || '', card);
            entry.progress = element('progress', '', card);
            entry.progress.max = 100;
            entry.progress.setAttribute('aria-label', FilmBaz.t("پیشرفت بایت‌های ثبت‌شده"));
            entry.metrics = element('p', '', card);
            showProgress(entry);
            if (entry.error || entry.job?.reason) element('p', entry.error || entry.job.reason, card).className = 'upload-error';
            const actions = element('div', '', card);
            actions.className = 'upload-toolbar';
            if (entry.job?.url) {
                const link = element('a', FilmBaz.t("دانلود فایل"), actions);
                link.href = entry.job.url;
                button(FilmBaz.t("کپی لینک"), actions, async () => {
                    try {
                        await navigator.clipboard.writeText(new URL(entry.job.url, location.href).href);
                        ui('upload-notice').textContent = FilmBaz.t("لینک کپی شد.");
                    } catch { ui('upload-notice').textContent = link.href; }
                });
            }
            if (!entry.job) {
                const label = element('label', FilmBaz.t("نام مقصد "), actions);
                const name = element('input', '', label);
                name.value = entry.filename;
                name.maxLength = 200;
                name.addEventListener('change', () => { entry.filename = name.value; entry.request = null; });
                button(FilmBaz.t("استفاده از پوشهٔ انتخابی"), actions, () => { entry.folder = ui('upload-folder').value; entry.request = null; render(); });
                button(FilmBaz.t("رد کردن"), actions, () => { entry.skip = true; entries.splice(entries.indexOf(entry), 1); render(); });
            }
            if (['paused', 'waiting_for_source', 'uploading', 'interrupted'].includes(entry.job?.state) && !entry.file) {
                const label = element('label', FilmBaz.t("انتخاب دوبارهٔ همان فایل "), actions);
                const picker = element('input', '', label);
                picker.type = 'file';
                picker.addEventListener('change', () => {
                    if (!picker.files[0]) return;
                    entry.file = picker.files[0];
                    entry.hash = null;
                    start(entry);
                });
            }
            if (entry.active || !entry.job || ['uploading', 'waiting_for_source', 'interrupted'].includes(entry.job.state)) {
                button(FilmBaz.t("توقف"), actions, () => control(entry, 'pause'));
            }
            if (entry.file && !entry.active && (!entry.job || ['paused', 'waiting_for_source', 'interrupted', 'uploading'].includes(entry.job.state))) {
                button(FilmBaz.t("ادامه"), actions, () => start(entry));
            }
            if (entry.job?.state === 'recovery_required') button(FilmBaz.t("تلاش مجدد"), actions, () => control(entry, 'retry'));
            if (['uploaded', 'verifying', 'finalizing', 'published'].includes(entry.job?.state) && !entry.active) {
                button(FilmBaz.t("اجرای یک گام بررسی"), actions, () => control(entry, 'step'));
            }
            if (entry.job && ['initializing', 'waiting_for_source', 'uploading', 'interrupted', 'paused', 'uploaded', 'verifying', 'failed'].includes(entry.job.state)) {
                button(FilmBaz.t("لغو"), actions, () => { if (window.confirm(FilmBaz.t("این آپلود لغو شود؟"))) control(entry, 'cancel'); });
            }
            if (entry.job) {
                const details = element('details', '', card);
                element('summary', FilmBaz.t("جزئیات"), details);
                element('p', FilmBaz.t("شناسه ") + entry.job.id + FilmBaz.t(" · هش مبدأ ") + entry.job.sha256, details).className = 'upload-path';
            }
        }
    }

    async function refresh() {
        try {
            const data = await request();
            limits = data.limits;
            for (const job of data.jobs) {
                const found = entries.find(entry => entry.job?.id === job.id);
                if (!found) entries.push({ job });
                else if (!found.active) found.job = job;
            }
            render();
        } catch (error) { ui('upload-notice').textContent = error.message; }
    }

    async function hashFile(entry) {
        const hash = new UploadSHA256();
        for (let offset = 0; offset < entry.file.size; offset += 4 * mib) {
            if (entry.command || entry.skip) return null;
            hash.update(new Uint8Array(await entry.file.slice(offset, offset + 4 * mib).arrayBuffer()));
            entry.note = FilmBaz.t("در حال خواندن فایل برای SHA-256 · ") + bytes(Math.min(offset + 4 * mib, entry.file.size));
            render();
            await pause(0);
        }
        return hash.hex();
    }

    async function chunkHash(blob) {
        const input = new Uint8Array(await blob.arrayBuffer());
        if (globalThis.crypto?.subtle) {
            return Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256', input)),
                value => value.toString(16).padStart(2, '0')).join('');
        }
        const hash = new UploadSHA256();
        hash.update(input);
        return hash.hex();
    }

    async function transmit(entry) {
        entry.note = FilmBaz.t("در حال خواندن فایل برای SHA-256");
        render();
        entry.hash ||= await hashFile(entry);
        if (!entry.hash || entry.command) return;
        if (entry.job) {
            if (entry.job.sha256 !== entry.hash || entry.job.size !== entry.file.size) {
                entry.file = null;
                entry.hash = null;
                throw new Error(FilmBaz.t("فایل انتخاب‌شده با SHA-256 فایل اصلی مطابقت ندارد."));
            }
            entry.job = await request(entry.job.id, { action: 'resume', sha256: entry.hash });
        } else {
            if (entry.folderSelection) await ensureFolder(entry.folder);
            entry.request ||= Array.from(crypto.getRandomValues(new Uint8Array(16)),
                n => n.toString(16).padStart(2, '0')).join('');
            entry.job = await request(null, { action: 'create', filename: entry.filename, folder: entry.folder,
                size: entry.file.size, sha256: entry.hash, request: entry.request });
        }
        entry.note = '';
        entry.started = performance.now();
        entry.firstOffset = entry.job.offset;
        entry.chunk = limits.chunk_bytes;
        let failures = 0;
        while (!entry.command && entry.job.offset < entry.job.size) {
            const offset = entry.job.offset;
            const part = entry.file.slice(offset, offset + entry.chunk);
            const sha = await chunkHash(part);
            const started = performance.now();
            try {
                entry.job = await uploadChunk(entry, part, sha, offset);
                const elapsed = Math.max(100, performance.now() - started);
                entry.speed = part.size * 1000 / elapsed;
                if (elapsed < 1000) entry.chunk = Math.min(limits.max_chunk_bytes, entry.chunk + mib);
                if (elapsed > 5000) entry.chunk = Math.max(65536, Math.floor(entry.chunk / 2));
                failures = 0;
            } catch (error) {
                if (error.status === 401 || error.status === 403 || error.status === 422 || error.status === 507
                    || ++failures > 5 || (error.status === 413 && entry.chunk <= 65536)) throw error;
                entry.retries = (entry.retries || 0) + 1;
                if (!error.status || error.status === 413) entry.chunk = Math.max(65536, Math.floor(entry.chunk / 2));
                entry.note = FilmBaz.t("بررسی نقطهٔ ادامه پیش از تلاش مجدد");
                render();
                await pause(Math.min(8000, Math.max((error.delay || 0) * 1000, 300 * 2 ** failures)));
                entry.job = await request(entry.job.id);
                entry.note = '';
                if (!['uploading', 'interrupted', 'waiting_for_source'].includes(entry.job.state)) break;
            }
            render();
        }
        if (!entry.command && entry.job.state === 'uploaded') {
            entry.file = null;
            entry.job = await request(entry.job.id, { action: 'step' });
        }
    }

    async function control(entry, command) {
        if (entry.active) {
            entry.command = command;
            return;
        }
        entry.queued = false;
        if (!entry.job) {
            if (command === 'cancel') entries.splice(entries.indexOf(entry), 1);
            else entry.note = FilmBaz.t("توقف موقت");
            render();
            return;
        }
        try {
            entry.job = await request(entry.job.id, { action: command });
            entry.error = '';
            if (entry.job.state === 'cancelled') entry.file = null;
        } catch (error) { entry.error = error.message; }
        render();
    }

    async function pump() {
        if (busy) return;
        busy = true;
        try {
            for (const entry of entries) {
                if (!entry.queued || !entry.file || entry.skip) continue;
                entry.queued = false;
                entry.active = true;
                entry.error = '';
                try { await transmit(entry); }
                catch (error) { entry.error = error.message; }
                finally {
                    entry.active = false;
                    entry.note = '';
                    const command = entry.command;
                    entry.command = null;
                    if (command) await control(entry, command);
                    render();
                }
            }
        } finally { busy = false; }
    }

    function start(entry) {
        if (!entry.file || entry.active) return;
        entry.queued = true;
        pump();
    }

    function add(files, withFolders = false) {
        for (const file of files) {
            if (entries.filter(entry => !entry.job).length >= 32) break;
            const relative = withFolders ? (file.webkitRelativePath || '').split('/').slice(0, -1).join('/') : '';
            const folder = [ui('upload-folder').value, relative].filter(Boolean).join('/');
            entries.push({ file, filename: file.name, folder, folderSelection: Boolean(relative), chunk: limits.chunk_bytes });
        }
        render();
    }

    async function ensureFolder(path) {
        if (!path) return;
        const existing = await fetch('downloadFileManager.php?' + new URLSearchParams({ view: 'picker', path }));
        if (existing.ok) return;
        const response = await fetch('actions.php', { method: 'POST', headers: { 'X-CSRF-Token': csrf, Accept: 'application/json' },
            body: new URLSearchParams({ action: 'mkdir', new_name: path, csrf }) });
        const result = await response.json().catch(() => ({}));
        if (!response.ok) throw new Error(result.message || FilmBaz.t("ساخت پوشهٔ مقصد ممکن نشد."));
    }

    async function showFolders(path, page = 1) {
        try {
            const query = new URLSearchParams({ view: 'picker', path, page });
            const response = await fetch('downloadFileManager.php?' + query);
            folders = await response.json();
            if (!response.ok) throw new Error(FilmBaz.t("فهرست پوشه‌ها در دسترس نیست."));
            ui('upload-picker-path').textContent = folders.path || 'ریشهٔ دانلود';
            ui('upload-picker-list').replaceChildren();
            folders.folders.forEach(folder => button(folder.name, ui('upload-picker-list'), () => showFolders(folder.path)));
            ui('upload-picker-next').disabled = folders.page >= folders.pages;
            if (!ui('upload-folders').open) ui('upload-folders').showModal();
        } catch { ui('upload-notice').textContent = FilmBaz.t("پوشهٔ مقصد قابل نمایش نیست."); }
    }

    ui('upload-files').addEventListener('change', event => { add(event.target.files); event.target.value = ''; });
    if ('webkitdirectory' in ui('upload-directory')) {
        ui('upload-directory-option').hidden = false;
        ui('upload-directory').addEventListener('change', event => { add(event.target.files, true); event.target.value = ''; });
    }
    ui('upload-drop').addEventListener('dragover', event => { event.preventDefault(); ui('upload-drop').dataset.active = 'true'; });
    ui('upload-drop').addEventListener('dragleave', () => { delete ui('upload-drop').dataset.active; });
    ui('upload-drop').addEventListener('drop', event => { event.preventDefault(); delete ui('upload-drop').dataset.active; add(event.dataTransfer.files); });
    ui('upload-start').addEventListener('click', () => {
        entries.filter(entry => entry.file && !entry.active
            && (!entry.job || ['paused', 'interrupted', 'waiting_for_source', 'uploading'].includes(entry.job.state)))
            .forEach(entry => { entry.queued = true; });
        pump();
    });
    ui('upload-pause-all').addEventListener('click', async () => {
        entries.forEach(entry => { entry.queued = false; });
        for (const entry of entries) if (entry.active || entry.job?.state === 'uploading') await control(entry, 'pause');
    });
    ui('upload-cancel-all').addEventListener('click', async () => {
        if (!window.confirm(FilmBaz.t("همهٔ آپلودهای ناتمام لغو شوند؟"))) return;
        for (const entry of [...entries]) {
            entry.queued = false;
            if (entry.active) entry.command = 'cancel';
            else if (!entry.job) entries.splice(entries.indexOf(entry), 1);
            else if (['initializing', 'waiting_for_source', 'uploading', 'interrupted', 'paused', 'uploaded', 'verifying', 'failed'].includes(entry.job.state)) await control(entry, 'cancel');
        }
        render();
    });
    ui('upload-hide-completed').addEventListener('click', () => { hideCompleted = !hideCompleted; render(); });
    ui('upload-refresh').addEventListener('click', refresh);
    ui('upload-picker').addEventListener('click', () => showFolders(ui('upload-folder').value));
    ui('upload-picker-up').addEventListener('click', () => showFolders(folders.path.split('/').slice(0, -1).join('/')));
    ui('upload-picker-next').addEventListener('click', () => showFolders(folders.path, folders.page + 1));
    ui('upload-picker-select').addEventListener('click', () => { ui('upload-folder').value = folders.path; ui('upload-folders').close(); });
    ui('upload-mkdir').addEventListener('click', async () => {
        const path = ui('upload-folder').value;
        if (!path) return;
        const response = await fetch('actions.php', { method: 'POST', headers: { 'X-CSRF-Token': csrf, Accept: 'application/json' },
            body: new URLSearchParams({ action: 'mkdir', new_name: path, csrf }) });
        const result = await response.json().catch(() => ({}));
        ui('upload-notice').textContent = result.message || (response.ok ? FilmBaz.t("پوشه ساخته شد.") : FilmBaz.t("ساخت پوشه ممکن نشد."));
    });
    setInterval(() => { if (!busy && entries.some(entry => ['uploaded', 'verifying', 'finalizing', 'published'].includes(entry.job?.state))) refresh(); }, 6000);
    refresh();
})();
