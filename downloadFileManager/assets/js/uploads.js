'use strict';

(() => {
    const mib = 1048576;
    const ui = id => document.getElementById(id);
    const csrf = document.querySelector('meta[name=csrf-token]').content;
    const entries = [];
    let limits = { chunk_bytes: 4 * mib, max_chunk_bytes: 8 * mib, max_bytes: 0 };
    let busy = false;
    let revision = 0;
    let refreshRequest;
    let refreshTimer;
    let refreshFailures = 0;
    let sessionExpired = false;
    const url = id => 'uploadAction.php' + (id ? '?id=' + encodeURIComponent(id) : '');
    const pause = ms => new Promise(resolve => setTimeout(resolve, ms));
    const {bytes,seconds,text,element,button} = TransferConsole;
    const canSource = new Set(['paused','waiting_for_source','uploading','interrupted']);
    const canCancel = new Set(['initializing','waiting_for_source','uploading','interrupted','paused','uploaded','verifying','failed','cancelling']);
    const hasServerWork = new Set(['uploaded','verifying','finalizing','published','cancelling']);
    const statuses = {
        initializing: FilmBaz.t("آماده‌سازی"), waiting_for_source: FilmBaz.t("در انتظار انتخاب فایل"), queued: FilmBaz.t("در صف"),
        uploading: FilmBaz.t("در حال آپلود"), paused: FilmBaz.t("توقف موقت"), interrupted: FilmBaz.t("ارتباط قطع شد"),
        uploaded: FilmBaz.t("داده کامل است، در انتظار بررسی"), verifying: FilmBaz.t("در حال بررسی سلامت فایل"),
        finalizing: FilmBaz.t("در حال انتشار"), published: FilmBaz.t("در حال تکمیل انتشار"), completed: FilmBaz.t("تکمیل‌شده"),
        cancelling: FilmBaz.t("در حال لغو"), cancelled: FilmBaz.t("لغوشده"), failed: FilmBaz.t("ناموفق"), recovery_required: FilmBaz.t("نیازمند بازیابی"),
        pending: FilmBaz.t("transfer.localPending"), hashing: FilmBaz.t("transfer.localHashing"),
    };

    async function request(id, body, controller = new AbortController()) {
        const options = body ? {
            method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
            body: JSON.stringify(body),
        } : {};
        const timeout = setTimeout(() => controller.abort('timeout'),body ? 20000 : 10000);
        try {
            const response = await fetch(url(id),{...options,signal:controller.signal,cache:'no-store'});
            const data = await response.json().catch(() => null);
            if (response.status === 401 || response.redirected) sessionExpired = true;
            if (!response.ok || response.redirected || !data || typeof data !== 'object') {
                throw Object.assign(new Error(data?.message || FilmBaz.t("درخواست آپلود انجام نشد.")),{status:response.status,reason:data?.reason});
            }
            return data;
        } finally { clearTimeout(timeout); }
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
                    if (xhr.status === 401) sessionExpired = true;
                    reject(Object.assign(new Error(data.message || FilmBaz.t("این قطعه دریافت نشد.")), {
                        status: xhr.status, reason: data.reason, delay: Number(xhr.getResponseHeader('Retry-After')),
                    }));
                } else if (data.id === entry.job.id && Number.isSafeInteger(data.offset) && data.offset >= offset &&
                    data.offset <= entry.job.size && data.offset >= offset + blob.size) resolve(data);
                else reject(new Error(FilmBaz.t("پاسخ سرور معتبر نیست.")));
            };
            xhr.send(blob);
        });
    }

    function showProgress(entry) {
        if (!entry.progress || !entry.progress.isConnected) return;
        const offset = entry.job?.offset || 0;
        const size = entry.job?.size || entry.file?.size || 0;
        const sending = entry.active && entry.job?.state === 'uploading' && !entry.command;
        const elapsed = sending && entry.started ? (performance.now() - entry.started) / 1000 : NaN;
        const mean = elapsed > 0 ? (offset - entry.firstOffset) / elapsed : NaN;
        const rate = value => Number.isFinite(value) && value > 0 ? bytes(value) + '/s' : '—';
        const value = size > 0 ? Math.min(entry.job?.state === 'completed' ? 100 : 99, offset / size * 100) : 0;
        if (entry.progress.value !== value) entry.progress.value = value;
        const values = {
            size:bytes(size), sent:bytes(entry.sent), received:bytes(entry.job?.received),
            offset:bytes(offset), verified:entry.job ? bytes(entry.job.verified) : '—', rate:sending ? rate(entry.speed) : '—',
            mean:sending ? rate(mean) : '—', elapsed:seconds(elapsed),
            eta:seconds(mean > 0 && size > offset ? (size - offset) / mean : NaN),
            chunk:bytes(entry.chunk), retries:FilmBaz.number(Math.max(entry.retries || 0,entry.job?.retries || 0)),
        };
        for (const [key,label] of Object.entries(values)) text(entry.metrics[key],label);
    }

    function destination(entry) {
        return entry.job?.destination || [entry.folder,entry.filename].filter(Boolean).join('/');
    }

    function createCard(entry) {
        const card = element('article','');
        card.className = 'upload-card transfer-record';
        const header = element('header','',card);
        header.className = 'transfer-record-heading';
        const name = element('bdi','',element('h3','',header));
        const state = element('span','',header);
        state.className = 'transfer-badge';
        const path = element('bdi','',element('p','',card));
        path.dir = 'ltr';
        path.parentElement.className = 'transfer-location';
        const note = element('p','',card);
        note.className = 'transfer-quiet';
        entry.progress = element('progress','',card);
        entry.progress.max = 100;
        entry.progress.value = 0;
        entry.progress.setAttribute('aria-label', FilmBaz.t("پیشرفت بایت‌های ثبت‌شده"));
        const metricsList = element('dl','',card);
        metricsList.className = 'transfer-metrics';
        const more = element('details','',card);
        element('summary',FilmBaz.t("جزئیات"),more);
        const info = element('p','',more);
        info.className = 'transfer-location';
        const extra = element('dl','',more);
        extra.className = 'transfer-metrics';
        const labels = {
            size:"حجم کل",sent:"transfer.sentBrowser",received:"transfer.received",offset:"حجم ثبت‌شده",verified:"حجم راستی‌آزمایی‌شده",
            rate:"سرعت فعلی",mean:"سرعت متوسط",elapsed:"زمان سپری‌شده",eta:"زمان باقی‌ماندهٔ تقریبی",
            chunk:"اندازهٔ قطعه ",retries:"تعداد تلاش مجدد",
        };
        entry.metrics = {};
        for (const [key,label] of Object.entries(labels)) {
            const term = element('div','',['size','sent','offset','verified'].includes(key) ? metricsList : extra);
            element('dt',FilmBaz.t(label),term);
            entry.metrics[key] = element('bdi','',element('dd','',term));
        }
        const error = element('p','',card);
        error.className = 'upload-error';
        error.setAttribute('role','status');
        const actions = element('div','',card);
        actions.className = 'upload-toolbar transfer-controls';
        entry.view = {card,name,state,path,note,more,info,error,actions};
        return entry.view;
    }

    function updateActions(entry,view) {
        const state = entry.job?.state;
        const published = state === 'completed' ? TransferConsole.publicUrl(entry.job.url) : null;
        const {actions} = view;
        const key = JSON.stringify([state,Boolean(entry.file),Boolean(entry.active),entry.pendingControl,entry.command,published?.href,sessionExpired]);
        if (actions.dataset.key === key) return;
        actions.dataset.key = key;
        const active = actions.contains(document.activeElement);
        const prior = active ? document.activeElement.getAttribute('data-upload-action') : '';
        actions.replaceChildren();
        const controlButton = (label,key,handler) => {
            const control = button(FilmBaz.t(label),actions,handler);
            control.dataset.uploadAction = key;
            control.disabled = Boolean(entry.pendingControl || entry.command || sessionExpired);
            return control;
        };
        if (published) {
            const link = element('a',FilmBaz.t("دانلود فایل"),actions);
            link.href = published.href;
            link.className = 'transfer-button';
            const folder = element('a',FilmBaz.t("transfer.openDestination"),actions);
            folder.href = 'downloadFileManager.php?' + new URLSearchParams({path:destination(entry).split('/').slice(0,-1).join('/')});
            folder.className = 'transfer-button';
            controlButton("کپی لینک",'copy',async () => {
                try {
                    const latest = await request(entry.job.id);
                    entry.job = latest;
                    render();
                    if (!latest.url) throw new Error(FilmBaz.t("transfer.publicationMissing"));
                    await TransferConsole.copy(latest.url,ui('upload-notice'));
                } catch (error) { text(ui('upload-notice'),error.message); }
            });
        }
        if (!entry.active && !entry.job) {
            const label = element('label', FilmBaz.t("نام مقصد "), actions);
            const name = element('input', '', label);
            name.value = entry.filename;
            name.maxLength = 200;
            name.dir = 'auto';
            name.dataset.uploadAction = 'name';
            name.addEventListener('change', () => { entry.filename = name.value; entry.request = null; text(view.path,destination(entry)); });
            controlButton("استفاده از پوشهٔ انتخابی",'destination',() => { entry.folder = ui('upload-folder').value; entry.request = null; render(); });
            controlButton("رد کردن",'remove',() => removeEntry(entry));
        }
        if (canSource.has(state) && !entry.file && !entry.active) {
            const label = element('label',FilmBaz.t("انتخاب دوبارهٔ همان فایل "),actions);
            const picker = element('input','',label);
            picker.type = 'file';
            picker.dataset.uploadAction = 'reselect';
            picker.disabled = Boolean(entry.pendingControl || sessionExpired);
            picker.addEventListener('change', () => {
                if (!picker.files[0]) return;
                entry.file = picker.files[0];
                entry.hash = null;
                start(entry);
            });
        }
        if ((entry.active && (!state || canSource.has(state))) || entry.queued || ['uploading','waiting_for_source','interrupted'].includes(state)) {
            controlButton("توقف",'pause',() => control(entry,'pause'));
        }
        if (entry.file && !entry.active && !entry.queued && (!entry.job || canSource.has(state))) {
            controlButton(entry.job ? "ادامه" : "شروع صف",'resume',() => start(entry));
        }
        if (state === 'recovery_required') controlButton("تلاش مجدد",'retry',() => control(entry,'retry'));
        if (hasServerWork.has(state) && !entry.active) controlButton("اجرای یک گام بررسی",'step',() => control(entry,'step'));
        if (canCancel.has(state) || (entry.active && !state)) {
            controlButton("لغو",'cancel',async () => {
                if (await TransferConsole.confirm({title:FilmBaz.t("لغو"),action:FilmBaz.t("لغو"),
                    subject:destination(entry),message:FilmBaz.t("transfer.cancelUpload")})) control(entry,'cancel');
            });
        }
        if (active) {
            const replacement = [...actions.querySelectorAll('[data-upload-action]')].find(item => item.dataset.uploadAction === prior && !item.disabled);
            (replacement || actions.querySelector('button:not(:disabled),input:not(:disabled)') || view.more.querySelector('summary'))?.focus({preventScroll:true});
        }
    }

    function removeEntry(entry,update = true) {
        entry.skip = true;
        entry.view?.card.remove();
        const position = entries.indexOf(entry);
        if (position >= 0) entries.splice(position,1);
        if (update) render();
    }

    function render() {
        const hideCompleted = ui('upload-hide-completed').checked;
        let pending = 0;
        let server = 0;
        let shown = 0;
        for (const entry of entries) {
            const view = entry.view || createCard(entry);
            const {card,name,state,path,note,info,error} = view;
            const value = entry.job?.state || (entry.active ? 'hashing' : entry.queued ? 'queued' : 'pending');
            const visible = !hideCompleted || value !== 'completed';
            card.hidden = !visible;
            const group = ui(entry.job ? 'upload-persistent' : 'upload-local');
            if (card.parentNode !== group) group.append(card);
            if (entry.job) { server++; shown += Number(visible); }
            else pending++;
            card.dataset.state = value;
            card.dataset.uploadId = entry.job?.id || '';
            text(name,entry.job?.filename || entry.filename);
            text(path,destination(entry));
            state.dataset.state = value;
            text(state,statuses[value] || FilmBaz.t("نامشخص"));
            const noteText = entry.command ? FilmBaz.t(entry.command === 'pause' ? "transfer.pausePending" : "transfer.cancelPending")
                : entry.note || '';
            note.hidden = !noteText;
            text(note,noteText);
            text(info,entry.job ? FilmBaz.t("شناسه ") + entry.job.id + FilmBaz.t(" · هش مبدأ ") + entry.job.sha256 : '');
            info.dir = 'ltr';
            info.hidden = !entry.job;
            error.hidden = !entry.error && value !== 'recovery_required';
            text(error,entry.error || (value === 'recovery_required' ? FilmBaz.t("transfer.recoveryUpload") : ''));
            if (entry.job?.reason) info.title = entry.job.reason;
            else info.removeAttribute('title');
            showProgress(entry);
            updateActions(entry,view);
        }
        text(ui('upload-local-count'),FilmBaz.number(pending));
        text(ui('upload-persistent-count'),FilmBaz.number(shown) + ' / ' + FilmBaz.number(server));
        ui('upload-local-empty').hidden = pending > 0;
        ui('upload-persistent-empty').hidden = shown > 0;
        ui('upload-start').disabled = sessionExpired || !entries.some(entry => entry.file && !entry.active && !entry.queued && (!entry.job || canSource.has(entry.job.state)));
        ui('upload-pause-all').disabled = sessionExpired || !entries.some(entry => entry.active || entry.queued || entry.job?.state === 'uploading');
        ui('upload-cancel-all').disabled = sessionExpired || !entries.some(entry => !entry.job || canCancel.has(entry.job.state));
    }

    async function refresh(manual = false) {
        if (refreshRequest || (document.hidden && !manual) || (sessionExpired && !manual)) return;
        const controller = new AbortController();
        refreshRequest = controller;
        const version = revision;
        ui('upload-refresh').disabled = true;
        try {
            const data = await request(null,null,controller);
            if (version !== revision || controller.signal.aborted || entries.some(entry => entry.active && !entry.job)) return;
            if (!Array.isArray(data.jobs) || !data.limits) throw new Error(FilmBaz.t("پاسخ سرور معتبر نیست."));
            sessionExpired = false;
            refreshFailures = 0;
            limits = data.limits;
            const existing = new Map(entries.filter(entry => entry.job).map(entry => [entry.job.id,entry]));
            const incoming = new Set();
            for (const job of data.jobs) {
                const found = existing.get(job.id);
                incoming.add(job.id);
                if (!found) entries.push({ job });
                else if (!found.active && !found.pendingControl) found.job = job;
            }
            for (const [id,entry] of existing) {
                if (!incoming.has(id) && !entry.active && !entry.pendingControl && !entry.file) removeEntry(entry,false);
            }
            text(ui('upload-notice'),'');
            render();
        } catch (error) {
            if (!controller.signal.aborted || controller.signal.reason === 'timeout') {
                refreshFailures++;
                text(ui('upload-notice'),sessionExpired ? FilmBaz.t("نشست به پایان رسیده است. دوباره وارد شوید.") : FilmBaz.t("transfer.stale"));
                render();
            }
        } finally {
            refreshRequest = null;
            ui('upload-refresh').disabled = false;
            scheduleRefresh();
        }
    }

    async function hashFile(entry) {
        const hash = new UploadSHA256();
        for (let offset = 0; offset < entry.file.size; offset += 4 * mib) {
            if (entry.command || entry.skip) return null;
            hash.update(new Uint8Array(await entry.file.slice(offset, offset + 4 * mib).arrayBuffer()));
            entry.note = FilmBaz.t("در حال خواندن فایل برای SHA-256 · ") + bytes(Math.min(offset + 4 * mib, entry.file.size));
            text(entry.view.note,entry.note);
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
        entry.sent = entry.job.offset;
        entry.speed = null;
        entry.chunk = limits.chunk_bytes;
        render();
        let failures = 0;
        while (!entry.command && entry.job.offset < entry.job.size) {
            const offset = entry.job.offset;
            const part = entry.file.slice(offset, offset + entry.chunk);
            const sha = await chunkHash(part);
            if (entry.command) break;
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
        if (entry.pendingControl || sessionExpired) return;
        if (entry.active) {
            entry.command = command;
            render();
            return;
        }
        entry.queued = false;
        if (!entry.job) {
            if (command === 'cancel') removeEntry(entry,false);
            else entry.note = FilmBaz.t("توقف موقت");
            render();
            return;
        }
        if (command === 'cancel' && !canCancel.has(entry.job.state)) return;
        entry.pendingControl = command;
        revision++;
        render();
        try {
            entry.job = await request(entry.job.id, { action: command });
            entry.error = '';
            if (entry.job.state === 'cancelled') entry.file = null;
        } catch (error) { entry.error = error.message; }
        finally {
            entry.pendingControl = '';
            revision++;
            render();
            scheduleRefresh();
        }
    }

    async function pump() {
        if (busy || sessionExpired) return;
        busy = true;
        try {
            let entry;
            while (!sessionExpired && (entry = entries.find(item => item.queued && item.file && !item.skip && !item.pendingControl))) {
                entry.queued = false;
                entry.active = true;
                entry.error = '';
                revision++;
                try { await transmit(entry); }
                catch (error) { entry.error = error.message; }
                finally {
                    entry.active = false;
                    entry.note = '';
                    const command = entry.command;
                    entry.command = null;
                    if (command) await control(entry, command);
                    revision++;
                    render();
                }
            }
        } finally { busy = false; scheduleRefresh(); }
    }

    function start(entry) {
        if (!entry.file || entry.active || entry.pendingControl || sessionExpired) return;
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
        if (existing.ok && !existing.redirected) return;
        if (existing.status !== 404 || existing.redirected) throw new Error(FilmBaz.t("پوشهٔ مقصد قابل نمایش نیست."));
        const response = await fetch('actions.php', { method: 'POST', headers: { 'X-CSRF-Token': csrf, Accept: 'application/json' },
            body: new URLSearchParams({ action: 'mkdir', new_name: path, csrf }) });
        const result = await response.json().catch(() => ({}));
        if (!response.ok) throw new Error(result.message || FilmBaz.t("ساخت پوشهٔ مقصد ممکن نشد."));
    }

    function scheduleRefresh() {
        clearTimeout(refreshTimer);
        if (!document.hidden && !sessionExpired && entries.some(entry => hasServerWork.has(entry.job?.state) || entry.job?.state === 'uploading')) {
            refreshTimer = setTimeout(refresh,Math.min(45000,6000 * 2 ** Math.min(refreshFailures,3)));
        }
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
            && (!entry.job || canSource.has(entry.job.state)))
            .forEach(entry => { entry.queued = true; });
        render();
        pump();
    });
    ui('upload-pause-all').addEventListener('click', async () => {
        entries.forEach(entry => { entry.queued = false; });
        for (const entry of entries) if (entry.active || entry.job?.state === 'uploading') await control(entry, 'pause');
        render();
    });
    ui('upload-cancel-all').addEventListener('click', async () => {
        const candidates = entries.filter(entry => !entry.job || canCancel.has(entry.job.state));
        if (!await TransferConsole.confirm({title:FilmBaz.t("لغو همه"),action:FilmBaz.t("لغو همه"),
            message:FilmBaz.t("transfer.cancelUpload"),subject:FilmBaz.t("transfer.selectedCount",{count:FilmBaz.number(candidates.length)})})) return;
        for (const entry of candidates) {
            entry.queued = false;
            await control(entry,'cancel');
        }
        render();
    });
    ui('upload-hide-completed').addEventListener('change',render);
    ui('upload-refresh').addEventListener('click',() => refresh(true));
    ui('upload-picker').addEventListener('click',() => TransferConsole.folders(ui('upload-folder')));
    ui('upload-folder').addEventListener('change',() => {
        ui('upload-open-folder').href = 'downloadFileManager.php?' + new URLSearchParams({path:ui('upload-folder').value});
    });
    ui('upload-mkdir').addEventListener('click', async () => {
        const path = ui('upload-folder').value;
        if (!path) return;
        ui('upload-mkdir').disabled = true;
        try {
            await ensureFolder(path);
            text(ui('upload-notice'),FilmBaz.t("transfer.folderReady"));
        } catch (failure) { text(ui('upload-notice'),failure.message); }
        finally { ui('upload-mkdir').disabled = false; }
    });
    document.addEventListener('visibilitychange',() => {
        if (document.hidden) refreshRequest?.abort();
        scheduleRefresh();
    });
    render();
    refresh();
})();
