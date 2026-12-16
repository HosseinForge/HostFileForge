'use strict';

(() => {
    const app = document.querySelector('.media-library');
    const result = document.getElementById('media-result');
    const status = document.getElementById('media-status');
    const pathInput = document.getElementById('media-paths');
    const rulesForm = document.getElementById('media-rules');
    const csrf = document.querySelector('meta[name=csrf-token]').content;
    const folder = app.dataset.folder;
    const resultHeading = document.querySelector('#media-result-title');
    const picker = document.querySelector('#media-picker');
    const selectionList = document.querySelector('#media-selection-list');
    const selectionCount = document.querySelector('#media-selection-count');
    const choose = document.querySelector('#media-choose');
    const clearSelection = document.querySelector('#media-clear');
    const destinationForm = document.querySelector('#media-destination');
    const targetInput = document.querySelector('#media-zip-target');
    let selectionRevision = 0;
    let renameApproval = null;
    let browsePath = folder;
    let browsePage = 1;
    let pickDestination = false;
    let browsing = false;
    const terminal = ['completed', 'partially_completed', 'failed', 'cancelled'];
    const reasons = {
        unchanged: FilmBaz.t("بدون تغییر"), fm_invalid_name: FilmBaz.t("نام نامعتبر"), fm_case_only: FilmBaz.t("تغییر صرفاً بزرگی حروف"),
        media_selected_destination: FilmBaz.t("مقصد در انتخاب است، احتمال چرخه"), fm_overlap: FilmBaz.t("تداخل والد و فرزند"),
        media_exists: FilmBaz.t("مقصد موجود"), media_duplicate_name: FilmBaz.t("مقصد تکراری"), destination_busy: FilmBaz.t("مسیر رزرو شده"),
        fm_job_conflict: FilmBaz.t("دانلود فعال"), media_changed: FilmBaz.t("مسیر یا محتوا تغییر کرده"), fm_protected: FilmBaz.t("مسیر محافظت‌شده"),
        media_zip_budget: FilmBaz.t("عملیات در بودجهٔ این گام کامل نشد"), fm_directory_noreplace: FilmBaz.t("انتشار امن پوشه در دسترس نیست"),
    };
    const labels = {
        queued: FilmBaz.t("در صف"), running: FilmBaz.t("در حال اجرا"), paused: FilmBaz.t("مکث‌شده"), completed: FilmBaz.t("تکمیل‌شده"),
        partially_completed: FilmBaz.t("تکمیل جزئی"), failed: FilmBaz.t("ناموفق"), cancelled: FilmBaz.t("لغوشده"), recovery_required: FilmBaz.t("نیازمند بازیابی"),
        name: FilmBaz.t("نام"), path: FilmBaz.t("مسیر"), source: FilmBaz.t("مبدأ"), target: FilmBaz.t("مقصد"), bytes: FilmBaz.t("بایت منطقی"), size: FilmBaz.t("بایت"),
        compressed: FilmBaz.t("بایت فشرده"), modified: FilmBaz.t("زمان آخرین تغییر"), extension: FilmBaz.t("پسوند"), health: FilmBaz.t("وضعیت محلی"),
        media_metadata: FilmBaz.t("فرادادهٔ رسانه"), name_hint: FilmBaz.t("پیشنهاد از نام"), sha256: 'SHA-256', matches: FilmBaz.t("تطابق با هش مورد انتظار"),
        reason: FilmBaz.t("علت"), type: FilmBaz.t("نوع"), paths: FilmBaz.t("مسیرهای فایل"), potential_logical_bytes: FilmBaz.t("صرفه‌جویی منطقی احتمالی"),
        local_file_exists: FilmBaz.t("فایل روی دیسک موجود است"), local_file_missing: FilmBaz.t("فایل روی دیسک پیدا نشد"),
        local_path_changed: FilmBaz.t("مسیر محلی تغییر کرده"), original: FilmBaz.t("مسیر تاریخی"), current: FilmBaz.t("مسیر فعلی"), state: FilmBaz.t("وضعیت"),
        verified_duplicate: FilmBaz.t("تکراری تأییدشده"), probable_duplicate: FilmBaz.t("تکراری احتمالی"), same_size: FilmBaz.t("هم‌اندازه"),
        hard_link_alias: FilmBaz.t("چند نام برای یک inode"), similar_name: FilmBaz.t("نام مشابه"), identity_changed: FilmBaz.t("هویت تغییر کرده"),
        public_http: FilmBaz.t("دسترسی HTTP عمومی"), unverified: FilmBaz.t("تأیید نشده"), completed_items: FilmBaz.t("تعداد موفق"),
        files: FilmBaz.t("فایل‌ها"), folders: FilmBaz.t("پوشه‌ها"), skipped: FilmBaz.t("ردشده‌ها"), examined: FilmBaz.t("اعضای بررسی‌شده"), partial: FilmBaz.t("اسکن ناقص"),
        largest_files: FilmBaz.t("بزرگ‌ترین فایل‌ها"), largest_folders: FilmBaz.t("بزرگ‌ترین پوشه‌ها"), empty: FilmBaz.t("پوشه‌های خالی"),
        volume_free: FilmBaz.t("فضای آزاد Volume"), volume_total: FilmBaz.t("ظرفیت Volume"), account_quota: FilmBaz.t("سهمیهٔ حساب"),
        physical_bytes: FilmBaz.t("فضای فیزیکی"), trash_recorded_bytes: FilmBaz.t("حجم ثبت‌شدهٔ سطل زباله"),
        upload_committed_bytes: FilmBaz.t("بایت ثبت‌شدهٔ آپلود ناقص"), staging_physical_bytes: FilmBaz.t("فضای فیزیکی موقت"),
        download_partial_bytes: FilmBaz.t("بایت دانلود ناقص"), orphan_candidates: FilmBaz.t("موارد ناقص نیازمند بررسی"),
        claim_present: FilmBaz.t("ادعای مالکیت موجود"), ownership_unverified: FilmBaz.t("مالکیت تأیید نشده"), types: FilmBaz.t("حجم بر اساس نوع"),
        entries: FilmBaz.t("تعداد اعضا"), compressed_bytes: FilmBaz.t("حجم فشردهٔ اعلام‌شده"), complete: FilmBaz.t("عملیات پایان یافته"),
        kind: FilmBaz.t("tools.previewType"), expected: FilmBaz.t("tools.expected"), verified_bytes: FilmBaz.t("tools.bytesVerified"),
        logical_bytes: FilmBaz.t("بایت منطقی"), id: FilmBaz.t("tools.jobId"),
        related_jobs: FilmBaz.t("عملیات مرتبط"), root_changed_since_scan: FilmBaz.t("تغییر ریشه پس از آغاز اسکن"),
    };

    function element(tag, value = '', parent = null) {
        const node = document.createElement(tag);
        if (value !== '') node.textContent = value;
        if (parent) parent.append(node);
        return node;
    }

    function action(text, parent, activate) {
        const node = element('button', text, parent);
        node.type = 'button';
        node.addEventListener('click', () => perform(() => activate(node), node));
        return node;
    }

    function anchor(text, href, parent) {
        const node = element('a', text, parent);
        node.href = href;
        return node;
    }

    function endpoint(operation, query = {}) {
        return 'mediaAction.php?' + new URLSearchParams({action: operation, ...query});
    }

    async function request(operation, query = {}, body = null) {
        const headers = {Accept: 'application/json'};
        if (body !== null) {
            headers['Content-Type'] = 'application/json';
            headers['X-CSRF-Token'] = csrf;
        }
        const response = await fetch(endpoint(operation, query), {
            method: body === null ? 'GET' : 'POST',
            headers, body: body === null ? undefined : JSON.stringify(body),
        });
        const data = await response.json();
        if (!response.ok) throw new Error(data.message || FilmBaz.t("درخواست ناموفق ({p0})", {p0: (response.status)}));
        return data;
    }

    async function perform(fn, button = null) {
        status.textContent = FilmBaz.t("در حال بررسی…");
        status.dataset.error = '0';
        const fromResult = button && result.contains(button);
        if (button) button.disabled = true;
        try {
            await fn();
            if ((fromResult && !button.isConnected) || (button?.closest('.media-workbench, .media-tools') && !picker.open)) {
                resultHeading.focus();
            }
            if (status.textContent === FilmBaz.t("در حال بررسی…")) status.textContent = '';
        } catch (error) {
            status.textContent = error.message || FilmBaz.t("ارتباط با کتابخانه کامل نشد.");
            status.dataset.error = '1';
        } finally {
            if (button && (!renameApproval || button !== renameApproval.button || renameApproval.revision === selectionRevision)) button.disabled = false;
        }
    }

    function selected() {
        return Array.from(new Set(pathInput.value.split(/\r?\n/).map(path => path.trim()).filter(Boolean)));
    }

    function invalidateApproval() {
        selectionRevision++;
        if (renameApproval?.button.isConnected) {
            renameApproval.button.remove();
            status.textContent = FilmBaz.t("tools.stalePlan");
        }
        renameApproval = null;
    }

    function selectionChanged() {
        invalidateApproval();
        const paths = selected();
        selectionList.replaceChildren();
        selectionCount.textContent = FilmBaz.t("tools.selectionCount", {count: FilmBaz.number(paths.length)});
        document.querySelector('#media-selection-empty').hidden = paths.length !== 0;
        clearSelection.hidden = paths.length === 0;
        for (const path of paths.slice(0, Number(app.dataset.selectionLimit))) {
            const item = element('li', '', selectionList);
            element('bdi', path, item).dir = 'auto';
            const remove = element('button', FilmBaz.t("tools.remove"), item);
            remove.type = 'button';
            remove.setAttribute('aria-label', FilmBaz.t("tools.remove") + ' ' + path);
            remove.addEventListener('click', () => {
                const index = paths.indexOf(path);
                setSelection(paths.filter(selectedPath => selectedPath !== path));
                (selectionList.querySelectorAll('button')[index] || selectionList.querySelector('button') || choose).focus();
            });
        }
    }

    function setSelection(paths) {
        pathInput.value = paths.join('\n');
        selectionChanged();
    }

    function mark(check, item) {
        const paths = selected();
        if (check.checked && paths.length >= Number(app.dataset.selectionLimit)) {
            check.checked = false;
            document.querySelector('#media-picker-status').textContent = FilmBaz.t("tools.selectionLimit", {
                count: FilmBaz.number(Number(app.dataset.selectionLimit)),
            });
            return;
        }
        setSelection(check.checked ? [...paths, item.relative] : paths.filter(path => path !== item.relative));
        document.querySelector('#media-picker-status').textContent = selectionCount.textContent;
    }

    async function browse(path, page = 1) {
        if (browsing) return;
        browsing = true;
        const feedback = document.querySelector('#media-picker-status');
        const content = document.querySelector('#media-picker-content');
        feedback.textContent = FilmBaz.t("در حال بررسی…");
        try {
            const data = await request('browse', {path, page});
            browsePath = path;
            browsePage = data.page;
            content.replaceChildren();
            const location = element('p', '', content);
            const directory = element('bdi', path || '/', location);
            directory.tabIndex = -1;
            if (path) pickerCommand(FilmBaz.t("tools.parent"), content, () => browse(parentPath(path)));
            if (data.truncated) element('p', FilmBaz.t("tools.browsePartial"), content);
            const list = element('ul', '', content);
            list.className = 'media-list';
            const paths = new Set(selected());
            for (const item of data.items) {
                if (pickDestination && !item.is_dir) continue;
                const line = element('li', '', list);
                if (!pickDestination) {
                    const label = element('label', '', line);
                    label.className = 'hff-check';
                    const check = element('input', '', label);
                    check.type = 'checkbox';
                    check.checked = paths.has(item.relative);
                    check.addEventListener('change', () => mark(check, item));
                    element('bdi', item.name, label).dir = 'auto';
                    if (!item.is_dir) element('small', FilmBaz.number(item.size) + ' B', label);
                }
                if (item.is_dir) pickerCommand((pickDestination ? '' : '↳ ') + item.name, line, () => browse(item.relative));
            }
            if (!list.children.length) element('p', FilmBaz.t("tools.emptyFolder"), content);
            const navigation = element('div', '', content);
            navigation.className = 'hff-tool-actions';
            if (browsePage > 1) pickerCommand(FilmBaz.t("صفحهٔ قبل"), navigation, () => browse(path, browsePage - 1));
            if (browsePage < data.pages) pickerCommand(FilmBaz.t("صفحهٔ بعد"), navigation, () => browse(path, browsePage + 1));
            feedback.textContent = FilmBaz.t("tools.page") + ' ' + FilmBaz.number(browsePage) + ' / ' + FilmBaz.number(data.pages);
            directory.focus();
        } catch (error) {
            feedback.textContent = error.message;
        } finally {
            browsing = false;
        }
    }

    function pickerCommand(label, parent, activate) {
        const button = element('button', label, parent);
        button.type = 'button';
        button.addEventListener('click', activate);
    }

    function parentPath(path) {
        return path.includes('/') ? path.slice(0, path.lastIndexOf('/')) : '';
    }

    function openPicker(destination) {
        pickDestination = destination;
        destinationForm.hidden = !destination;
        document.querySelector('#media-picker-content').replaceChildren();
        picker.showModal();
        browse(browsePath);
    }

    function single() {
        const paths = selected();
        if (paths.length !== 1) throw new Error(FilmBaz.t("یک فایل را انتخاب کنید."));
        return paths[0];
    }

    function token() {
        return Array.from(crypto.getRandomValues(new Uint8Array(16)), byte => byte.toString(16).padStart(2, '0')).join('');
    }

    function display(value) {
        if (value === null || value === undefined) return FilmBaz.t("نامشخص");
        if (typeof value === 'boolean') return value ? FilmBaz.t("بله") : FilmBaz.t("خیر");
        if (typeof value === 'number') return FilmBaz.number(value);
        return reasons[value] || labels[value] || value;
    }

    function storageDistribution(parent, values) {
        const types = Object.entries(values).filter(([, bytes]) => Number.isFinite(bytes) && bytes >= 0);
        const total = types.reduce((sum, [, bytes]) => sum + bytes, 0);
        if (!types.length || total <= 0) return;
        const table = element('table', '', element('div', '', parent));
        table.parentElement.className = 'hff-tool-table';
        element('caption', labels.types, table);
        const headers = element('tr', '', element('thead', '', table));
        element('th', labels.type, headers).scope = 'col';
        element('th', labels.bytes, headers).scope = 'col';
        const body = element('tbody', '', table);
        for (const [type, bytes] of types.sort((a, b) => b[1] - a[1])) {
            const row = element('tr', '', body);
            element('th', type, row).scope = 'row';
            const cell = element('td', FilmBaz.number(bytes), row);
            const bar = element('meter', '', cell);
            bar.min = 0;
            bar.max = total;
            bar.value = bytes;
            bar.setAttribute('aria-hidden', 'true');
        }
    }

    function rows(parent, records, keys) {
        if (!records.length) return;
        const wrapper = element('div', '', parent);
        wrapper.className = 'media-table hff-tool-table';
        const table = element('table', '', wrapper);
        const head = element('tr', '', element('thead', '', table));
        for (const key of keys) {
            const cell = element('th', labels[key] || key, head);
            cell.scope = 'col';
        }
        const tableBody = element('tbody', '', table);
        for (const record of records) {
            const row = element('tr', '', tableBody);
            for (const key of keys) {
                const cell = element('td', '', row);
                const value = record[key];
                if (Array.isArray(value)) {
                    const paths = value.length > 10 ? element('details', '', cell) : cell;
                    if (paths !== cell) element('summary', FilmBaz.number(value.length) + ' · ' + labels.paths, paths);
                    for (const path of value) element('bdi', display(path), element('div', '', paths)).dir = 'auto';
                } else if (key === 'path' && typeof value === 'string') {
                    anchor(value, 'downloadFileManager.php?' + new URLSearchParams({path: parentPath(value)}), cell).dir = 'auto';
                } else if (key === 'job' && typeof value === 'string') {
                    anchor(value, 'operations.php?' + new URLSearchParams({job: value}), cell).dir = 'ltr';
                } else {
                    const text = element('bdi', key === 'matches' && value !== null
                        ? FilmBaz.t(value ? "tools.hashMatch" : "tools.hashMismatch") : display(value), cell);
                    if (['url', 'sha256'].includes(key)) text.dir = 'ltr';
                    if (key === 'sha256' && value) {
                        action(FilmBaz.t("کپی هش"), cell, async () => {
                            await navigator.clipboard.writeText(text.textContent);
                            status.textContent = FilmBaz.t("هش کپی شد.");
                        });
                    }
                }
            }
        }
    }

    function facts(parent, values) {
        const list = element('dl', '', parent);
        for (const [key, value] of Object.entries(values)) {
            if (key === 'url' || key === 'started' || key === 'finished') continue;
            element('dt', labels[key] || key, list);
            const item = element('dd', '', list);
            if (Array.isArray(value)) {
                if (value.length && typeof value[0] === 'object') rows(item, value, Object.keys(value[0]));
                else value.forEach(entry => element('div', display(entry), item));
            } else if (value && typeof value === 'object') {
                facts(item, value);
            } else {
                element('bdi', display(value), item);
            }
        }
    }

    async function fileInformation(path = single(), related = true) {
        const revision = selectionRevision;
        const data = await request('info', {path});
        if (revision !== selectionRevision) return;
        result.replaceChildren();
        element('h3', data.name, result).dir = 'auto';
        const {modified, bytes, extension, kind, media_metadata, name_hint, health} = data;
        facts(result, {path, bytes, extension, kind: kind ?? FilmBaz.t("tools.noPreview"), media_metadata, name_hint, health,
            modified: FilmBaz.date(new Date(modified * 1000), {dateStyle: 'medium', timeStyle: 'short'})});
        if (data.url) {
            const urlLabel = element('p', FilmBaz.t("tools.publicUnchecked"), result);
            element('bdi', data.url, element('div', '', urlLabel)).dir = 'ltr';
        }
        for (const job of data.related_jobs || []) {
            const route = job.type === 'upload' ? 'uploads.php?job=' : '../remote-downloader.php?job=';
            anchor(display(job.type) + ' · ' + job.id, route + encodeURIComponent(job.id), element('div', '', result));
        }
        anchor(FilmBaz.t("tools.openFolder"), 'downloadFileManager.php?' + new URLSearchParams({path: parentPath(path)}), element('p', '', result));
        if (kind) action(FilmBaz.t("tools.openPreview"), result, button => openPreview(path, data, button));
        if (related && ['video', 'audio'].includes(kind)) {
            action(FilmBaz.t("tools.relatedSubtitles"), result, async button => {
                const entries = await request('related-subtitles', {path});
                if (!button.isConnected) return;
                const list = element('ul', '', result);
                for (const subtitle of entries.paths) action(subtitle, element('li', '', list), () => fileInformation(subtitle, false));
                if (!entries.paths.length) element('p', FilmBaz.t("tools.emptyFolder"), result);
                if (entries.partial) element('p', FilmBaz.t("tools.browsePartial"), result);
                button.remove();
            });
        }
    }

    async function openPreview(path, data, button) {
        const panel = element('section', '', result);
        panel.className = 'media-preview';
        const heading = element('h3', FilmBaz.t("tools.openPreview"), panel);
        heading.tabIndex = -1;
        panel.setAttribute('aria-label', heading.textContent);
        try {
            await renderPreview(path, data, panel);
            button.remove();
            heading.focus();
        } catch (error) {
            panel.remove();
            throw error;
        }
    }

    async function renderPreview(path, data, panel) {
        const stream = 'downloadAction.php?' + new URLSearchParams({file: path});
        anchor(FilmBaz.t("دریافت فایل"), stream, panel);
        if (['video', 'audio', 'image'].includes(data.kind)) {
            const player = element(data.kind === 'image' ? 'img' : data.kind, '', panel);
            player.src = stream + '&preview=1';
            if (data.kind === 'image') {
                player.alt = data.name;
            } else {
                player.controls = true;
                player.preload = 'metadata';
                element('p', FilmBaz.t("tools.previewMayVary"), panel);
                player.addEventListener('loadedmetadata', () => {
                    const metadata = {};
                    if (Number.isFinite(player.duration)) metadata[FilmBaz.t("مدت پخش (ثانیه)")] = Math.round(player.duration);
                    if (player.videoWidth) metadata[FilmBaz.t("وضوح قابل پخش")] = `${player.videoWidth} × ${player.videoHeight}`;
                    facts(panel, metadata);
                }, {once: true});
            }
            player.addEventListener('error', () => {
                status.textContent = FilmBaz.t("این فایل در مرورگر قابل پیش‌نمایش نیست. می‌توانید آن را دریافت کنید.");
            });
        }
        if (data.kind === 'text') {
            const preview = await request('text', {path});
            element('p', `${preview.encoding} · ${preview.cues ?? '—'} Cue${preview.truncated ? FilmBaz.t(" · پیش‌نمایش محدود") : ''}`, panel);
            const field = element('input', '', panel);
            field.type = 'search';
            field.placeholder = FilmBaz.t("جستجو در متن");
            field.setAttribute('aria-label', FilmBaz.t("جستجو در متن"));
            const text = element('pre', preview.text, panel);
            text.dir = 'auto';
            field.addEventListener('input', () => {
                const query = field.value.trim().toLocaleLowerCase();
                text.textContent = query ? preview.text.split('\n').filter(line => line.toLocaleLowerCase().includes(query)).join('\n') : preview.text;
            });
        }
    }

    function readRules() {
        const values = {};
        for (const field of rulesForm.elements) {
            if (!field.name) continue;
            if (field.type === 'checkbox') values[field.name] = field.checked;
            else if (field.type === 'number') {
                if (field.value !== '') values[field.name] = Number(field.value);
            } else values[field.name] = field.value;
        }
        return values;
    }

    async function planRename() {
        const paths = selected();
        const rules = readRules();
        invalidateApproval();
        const revision = selectionRevision;
        const plan = await request('plan', {}, {paths, rules});
        if (revision !== selectionRevision) {
            status.textContent = FilmBaz.t("tools.stalePlan");
            return;
        }
        result.replaceChildren();
        rows(result, plan.rows.map(row => ({...row, reason: row.reason ? display(row.reason) : FilmBaz.t("آماده")})), ['source', 'target', 'reason']);
        const conflicts = plan.rows.filter(row => row.reason && row.reason !== 'unchanged');
        if (conflicts.length) {
            action(FilmBaz.t("خارج کردن موارد دارای تعارض و بازبینی"), result, async () => {
                const drop = new Set(conflicts.map(row => row.source));
                setSelection(paths.filter(path => !drop.has(path)));
                if (selected().length) await planRename();
            });
        } else if (plan.rows.some(row => row.reason === null)) {
            const button = action(FilmBaz.t("تأیید و ثبت تغییر نام"), result, async () => {
                if (revision !== selectionRevision) throw new Error(FilmBaz.t("tools.stalePlan"));
                await enqueue('media-rename', {paths, rules, approval: plan.approval});
            });
            renameApproval = {revision, button};
        }
    }

    async function enqueue(type, body = {}) {
        const data = await request('enqueue', {}, {type, request: token(), ...body});
        history.replaceState(null, '', 'library.php?' + new URLSearchParams({path: folder, id: data.id}));
        await showJob(data.id);
    }

    async function showJob(id, page = 1) {
        const data = await request('result', {id, page});
        if (renameApproval?.button.isConnected) invalidateApproval();
        result.replaceChildren();
        const job = data.job;
        result.dataset.state = job.state;
        result.dataset.job = id;
        status.textContent = `${display(job.state)}${job.reason ? ' · ' + display(job.reason) : ''}`;
        const toolbar = element('div', '', result);
        toolbar.className = 'toolbar';
        anchor(FilmBaz.t("tools.openJob"), 'operations.php?' + new URLSearchParams({job: id}), toolbar);
        if (job.state === 'completed' && job.destination) {
            const path = job.type === 'media-extract' ? job.destination : parentPath(job.destination);
            anchor(FilmBaz.t("tools.openFolder"), 'downloadFileManager.php?' + new URLSearchParams({path}), toolbar);
        }
        action(FilmBaz.t("به‌روزرسانی نتیجه"), toolbar, () => showJob(id, page)).dataset.mediaRefresh = '';
        const control = command => async () => {
            await request('control', {id}, {command});
            await showJob(id, page);
        };
        if (['queued', 'running', 'retry_wait'].includes(job.state)) {
            action(FilmBaz.t("اجرای یک گام"), toolbar, async () => {
                await request('advance', {id}, {});
                await showJob(id, page);
            }).dataset.mediaAdvance = '';
            action(FilmBaz.t("مکث"), toolbar, control('pause'));
        }
        if (job.state === 'paused') action(FilmBaz.t("ادامه"), toolbar, control('resume'));
        if (job.state === 'recovery_required') action(FilmBaz.t("بازیابی"), toolbar, control('retry'));
        if (!terminal.includes(job.state) && !['publishing', 'published'].includes(job.phase)) {
            action(FilmBaz.t("لغو"), toolbar, control('cancel'));
        }
        if (data.undo_available) {
            action(FilmBaz.t("بازگردانی موارد قابل بازیابی"), toolbar, () => confirmUndo(id));
        }
        if (job.state === 'completed' && ['media-export', 'media-hash'].includes(job.type)) {
            for (const format of ['txt', 'csv', 'json', 'md', 'html']) {
                anchor(format.toUpperCase(), endpoint('export', {id, format}), toolbar);
            }
        }
        if (job.type === 'media-hash') {
            facts(result, {id, entries: job.processed_files, verified_bytes: job.verified_bytes, ...data.summary});
            if (job.total_bytes > 0) {
                const progress = element('progress', '', result);
                progress.setAttribute('aria-label', labels.verified_bytes);
                progress.max = job.total_bytes;
                if (typeof job.verified_bytes === 'number') progress.value = job.verified_bytes;
            }
        } else if (job.type === 'media-storage' && data.summary.types && typeof data.summary.types === 'object') {
            const {types, ...inventory} = data.summary;
            facts(result, {id, ...inventory});
            storageDistribution(result, types);
        } else {
            facts(result, {id, entries: job.processed_files ?? null, ...data.summary});
        }
        if (data.rows.length) {
            if (job.type === 'media-duplicates') showDuplicates(id, job, data);
            else rows(result, data.rows, Array.from(new Set(data.rows.flatMap(row => Object.keys(row)))));
        }
        if (job.type === 'media-export' && data.rows.some(row => row.url)) {
            action(FilmBaz.t("tools.copyLinks"), toolbar, async () => {
                await navigator.clipboard.writeText(data.rows.map(row => row.url).filter(Boolean).join('\n'));
                status.textContent = FilmBaz.t("tools.copiedLinks");
            });
        }
        if (data.page > 1) action(FilmBaz.t("صفحهٔ قبل"), toolbar, () => showJob(id, data.page - 1));
        if (data.page < data.pages) action(FilmBaz.t("صفحهٔ بعد"), toolbar, () => showJob(id, data.page + 1));
    }

    function confirmUndo(id) {
        result.replaceChildren();
        element('p', FilmBaz.t("فایل‌های عادی فقط با هویت ثبت‌شده و در صورت خالی بودن مسیر قبلی بازمی‌گردند."), result);
        action(FilmBaz.t("تأیید بازگردانی"), result, () => enqueue('media-undo', {original: id}));
    }

    function showDuplicates(id, job, data) {
        element('p', FilmBaz.t("tools.reclaimHelp"), result);
        const verified = data.rows.filter(row => row.type === 'verified_duplicate');
        for (const group of verified) {
            const detail = element('details', '', result);
            element('summary', FilmBaz.t("tools.duplicateGroup") + ' · ' + FilmBaz.number(group.paths.length), detail);
            rows(detail, [group], ['sha256', 'bytes', 'paths', 'potential_logical_bytes']);
            if (job.state === 'completed' && !data.summary.root_changed_since_scan && !data.summary.partial) {
                action(FilmBaz.t("انتخاب نسخه‌های اضافی برای سطل زباله"), detail, () => chooseDuplicates(id, group));
            }
        }
        rows(result, data.rows.filter(row => row.type !== 'verified_duplicate'), ['type', 'paths', 'bytes']);
    }

    function chooseDuplicates(id, group) {
        result.replaceChildren();
        element('p', FilmBaz.t("tools.keepDuplicate"), result);
        const field = element('fieldset', '', result);
        element('legend', FilmBaz.t("tools.duplicateGroup"), field);
        const choices = group.paths.map(path => {
            const label = element('label', '', field);
            label.className = 'hff-check';
            const input = element('input', '', label);
            input.type = 'radio';
            input.name = 'retained-copy';
            input.value = path;
            element('bdi', path, label).dir = 'auto';
            return input;
        });
        const move = element('fieldset', '', result);
        element('legend', FilmBaz.t("انتخاب نسخه‌های اضافی برای سطل زباله"), move);
        let selectedMoves = [];
        const submit = action(FilmBaz.t("تأیید انتقال به سطل زباله"), result, async () => {
            const keep = choices.find(input => input.checked)?.value;
            if (!keep) return;
            const paths = selectedMoves.filter(input => input.checked).map(input => input.value);
            if (paths.length > Number(app.dataset.selectionLimit)) {
                throw new Error(FilmBaz.t("tools.selectionLimit", {count: FilmBaz.number(Number(app.dataset.selectionLimit))}));
            }
            const data = await request('trash-duplicates', {id}, {paths, keep, sha256: group.sha256, confirmed: true, request: token()});
            result.replaceChildren();
            rows(result, data.rows, ['path', 'job', 'reason']);
            anchor(FilmBaz.t("مرکز عملیات"), 'operations.php', result);
        });
        submit.disabled = true;
        move.hidden = true;
        for (const choice of choices) choice.addEventListener('change', () => {
            move.querySelectorAll('label').forEach(label => label.remove());
            move.hidden = false;
            submit.disabled = true;
            selectedMoves = group.paths.filter(path => path !== choice.value).map(path => {
                const label = element('label', '', move);
                label.className = 'hff-check';
                const check = element('input', '', label);
                check.type = 'checkbox';
                check.value = path;
                check.addEventListener('change', () => {
                    submit.disabled = !selectedMoves.some(input => input.checked);
                });
                element('bdi', path, label).dir = 'auto';
                return check;
            });
        });
        action(FilmBaz.t("به‌روزرسانی نتیجه"), result, () => showJob(id));
    }

    async function folders() {
        const data = await request('folders');
        result.replaceChildren();
        for (const [key, name] of [['bookmarks', FilmBaz.t("نشانک‌ها")], ['recent', FilmBaz.t("پوشه‌های اخیر")]]) {
            element('h3', name, result);
            const list = element('ul', '', result);
            list.className = 'media-list';
            data[key].forEach((folder, index) => {
                const item = element('li', '', list);
                const title = folder.title || folder.path || 'ریشهٔ دانلود';
                if (folder.available) {
                    anchor(title, 'downloadFileManager.php?' + new URLSearchParams({path: folder.path}), item);
                } else element('span', title + FilmBaz.t(" · در دسترس نیست"), item);
                if (key === 'bookmarks') {
                    action(FilmBaz.t("حذف"), item, async () => {
                        await request('folders', {}, {command: 'delete', path: folder.path});
                        await folders();
                    });
                    if (folder.available) {
                        action(FilmBaz.t("ویرایش عنوان"), item, async () => {
                            const title = window.prompt(FilmBaz.t("عنوان نشانک"), folder.title);
                            if (title === null) return;
                            await request('folders', {}, {command: 'save', path: folder.path, title, position: index});
                            await folders();
                        });
                        if (index > 0) action(FilmBaz.t("بالا"), item, async () => {
                            await request('folders', {}, {command: 'save', path: folder.path, title: folder.title, position: index - 1});
                            await folders();
                        });
                    }
                }
            });
        }
        action(FilmBaz.t("پاک کردن پوشه‌های اخیر"), result, async () => {
            await request('folders', {}, {command: 'clear'});
            await folders();
        });
    }

    async function dispatch(tool) {
        if (tool === 'info') return fileInformation();
        if (tool === 'folders') return folders();
        if (tool === 'save-folder') {
            const title = document.getElementById('media-bookmark-title').value;
            await request('folders', {}, {command: 'save', path: folder, title});
            return folders();
        }
        if (tool === 'archive') {
            const archive = await request('archive', {path: single()});
            result.replaceChildren();
            facts(result, {entries: archive.members.length, bytes: archive.bytes, compressed_bytes: archive.compressed_bytes});
            return rows(result, archive.members, ['path', 'size', 'compressed']);
        }
        const target = document.getElementById('media-zip-target').value.trim();
        if (tool === 'media-extract') return enqueue(tool, {source: single(), target});
        if (tool === 'media-zip') return enqueue(tool, {paths: selected(), target});
        if (tool === 'media-history') return enqueue(tool);
        if (tool === 'media-hash') return enqueue(tool, {paths: selected(), expected: document.getElementById('media-expected').value.trim()});
        return enqueue(tool, {paths: selected().length ? selected() : [folder]});
    }

    choose.addEventListener('click', () => openPicker(false));
    document.querySelector('#media-choose-destination').addEventListener('click', () => openPicker(true));
    destinationForm.addEventListener('submit', event => {
        event.preventDefault();
        if (browsing) return;
        const name = document.querySelector('#media-target-name').value.trim();
        if (!name || /[\\/]/.test(name) || name === '.' || name === '..') return;
        targetInput.value = browsePath ? browsePath + '/' + name : name;
        picker.close();
    });
    pathInput.addEventListener('input', selectionChanged);
    rulesForm.addEventListener('input', invalidateApproval);
    clearSelection.addEventListener('click', () => {
        setSelection([]);
        choose.focus();
    });
    selectionChanged();

    for (const button of app.querySelectorAll('button[data-ui]')) {
        button.addEventListener('click', () => perform(() => dispatch(button.dataset.ui), button));
    }
    rulesForm.addEventListener('submit', event => {
        event.preventDefault();
        perform(planRename, event.submitter);
    });
    if (app.dataset.undo) confirmUndo(app.dataset.undo);
    else if (app.dataset.job) perform(() => showJob(app.dataset.job));
    request('folders', {}, {command: 'visit', path: folder}).catch(() => {});
})();
