'use strict';

(() => {
    const app = document.querySelector('.media-library');
    const result = document.getElementById('media-result');
    const status = document.getElementById('media-status');
    const pathInput = document.getElementById('media-paths');
    const rulesForm = document.getElementById('media-rules');
    const csrf = document.querySelector('meta[name=csrf-token]').content;
    const folder = app.dataset.folder;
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
        node.addEventListener('click', () => perform(activate, node));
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
        if (button) button.disabled = true;
        try {
            await fn();
            if (status.textContent === FilmBaz.t("در حال بررسی…")) status.textContent = '';
        } catch (error) {
            status.textContent = error.message || FilmBaz.t("ارتباط با کتابخانه کامل نشد.");
            status.dataset.error = '1';
        } finally {
            if (button) button.disabled = false;
        }
    }

    function selected() {
        return Array.from(new Set(pathInput.value.split(/\r?\n/).map(path => path.trim()).filter(Boolean)));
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

    function rows(parent, records, keys) {
        if (!records.length) return;
        const wrapper = element('div', '', parent);
        wrapper.className = 'media-table';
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
                    for (const path of value) element('div', display(path), cell);
                } else {
                    const text = element('bdi', display(value), cell);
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

    async function fileInformation() {
        const path = single();
        const data = await request('info', {path});
        result.replaceChildren();
        facts(result, {...data, modified: FilmBaz.date(new Date(data.modified * 1000), {dateStyle: 'medium', timeStyle: 'short'})});
        const stream = 'downloadAction.php?' + new URLSearchParams({file: path});
        anchor(FilmBaz.t("دریافت فایل"), stream, result);
        if (['video', 'audio', 'image'].includes(data.kind)) {
            const player = element(data.kind === 'image' ? 'img' : data.kind, '', result);
            player.src = stream + '&preview=1';
            if (data.kind === 'image') {
                player.alt = data.name;
            } else {
                player.controls = true;
                player.preload = 'metadata';
                player.addEventListener('loadedmetadata', () => {
                    const metadata = {};
                    if (Number.isFinite(player.duration)) metadata[FilmBaz.t("مدت پخش (ثانیه)")] = Math.round(player.duration);
                    if (player.videoWidth) metadata[FilmBaz.t("وضوح قابل پخش")] = `${player.videoWidth} × ${player.videoHeight}`;
                    facts(result, metadata);
                }, {once: true});
            }
            player.addEventListener('error', () => {
                status.textContent = FilmBaz.t("این فایل در مرورگر قابل پیش‌نمایش نیست. می‌توانید آن را دریافت کنید.");
            });
        }
        if (data.kind === 'text') {
            const preview = await request('text', {path});
            element('p', `${preview.encoding} · ${preview.cues ?? '—'} Cue${preview.truncated ? FilmBaz.t(" · پیش‌نمایش محدود") : ''}`, result);
            const field = element('input', '', result);
            field.type = 'search';
            field.placeholder = FilmBaz.t("جستجو در متن");
            field.setAttribute('aria-label', FilmBaz.t("جستجو در متن"));
            const text = element('pre', preview.text, result);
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
        const plan = await request('plan', {}, {paths, rules});
        result.replaceChildren();
        rows(result, plan.rows.map(row => ({...row, reason: row.reason ? display(row.reason) : FilmBaz.t("آماده")})), ['source', 'target', 'reason']);
        const conflicts = plan.rows.filter(row => row.reason && row.reason !== 'unchanged');
        if (conflicts.length) {
            action(FilmBaz.t("خارج کردن موارد دارای تعارض و بازبینی"), result, async () => {
                const drop = new Set(conflicts.map(row => row.source));
                pathInput.value = paths.filter(path => !drop.has(path)).join('\n');
                if (selected().length) await planRename();
            });
        } else if (plan.rows.some(row => row.reason === null)) {
            action(FilmBaz.t("تأیید و ثبت تغییر نام"), result, () => enqueue('media-rename', {paths, rules, approval: plan.approval}));
        }
    }

    async function enqueue(type, body = {}) {
        const data = await request('enqueue', {}, {type, request: token(), ...body});
        history.replaceState(null, '', 'library.php?' + new URLSearchParams({path: folder, id: data.id}));
        await showJob(data.id);
    }

    async function showJob(id, page = 1) {
        const data = await request('result', {id, page});
        result.replaceChildren();
        const job = data.job;
        status.textContent = `${display(job.state)}${job.reason ? ' · ' + display(job.reason) : ''}`;
        const toolbar = element('div', '', result);
        toolbar.className = 'toolbar';
        anchor(FilmBaz.t("مرکز عملیات"), 'operations.php', toolbar);
        action(FilmBaz.t("به‌روزرسانی نتیجه"), toolbar, () => showJob(id, page));
        const control = command => async () => {
            await request('control', {id}, {command});
            await showJob(id, page);
        };
        if (['queued', 'running', 'retry_wait'].includes(job.state)) {
            action(FilmBaz.t("اجرای یک گام"), toolbar, async () => {
                await request('advance', {id}, {});
                await showJob(id, page);
            });
            action(FilmBaz.t("مکث"), toolbar, control('pause'));
        }
        if (job.state === 'paused') action(FilmBaz.t("ادامه"), toolbar, control('resume'));
        if (job.state === 'recovery_required') action(FilmBaz.t("بازیابی"), toolbar, control('retry'));
        if (!terminal.includes(job.state) && !['publishing', 'published'].includes(job.phase)) {
            action(FilmBaz.t("لغو"), toolbar, control('cancel'));
        }
        if (['completed', 'partially_completed'].includes(job.state) && job.type === 'media-rename') {
            action(FilmBaz.t("بازگردانی موارد قابل بازیابی"), toolbar, () => confirmUndo(id));
        }
        if (job.state === 'completed' && ['media-export', 'media-hash'].includes(job.type)) {
            for (const format of ['txt', 'csv', 'json', 'md', 'html']) {
                anchor(format.toUpperCase(), endpoint('export', {id, format}), toolbar);
            }
        }
        facts(result, {entries: job.processed_files ?? null, bytes: job.verified_bytes || job.committed_bytes || job.processed_bytes || 0, ...data.summary});
        if (data.rows.length) rows(result, data.rows, Object.keys(data.rows[0]));
        if (job.state === 'completed' && job.type === 'media-duplicates') {
            for (const group of data.rows.filter(row => row.type === 'verified_duplicate')) {
                action(FilmBaz.t("انتخاب نسخه‌های اضافی برای سطل زباله"), result, () => chooseDuplicates(id, group));
            }
        }
        if (data.page > 1) action(FilmBaz.t("صفحهٔ قبل"), toolbar, () => showJob(id, data.page - 1));
        if (data.page < data.pages) action(FilmBaz.t("صفحهٔ بعد"), toolbar, () => showJob(id, data.page + 1));
    }

    function confirmUndo(id) {
        result.replaceChildren();
        element('p', FilmBaz.t("فایل‌های عادی فقط با هویت ثبت‌شده و در صورت خالی بودن مسیر قبلی بازمی‌گردند."), result);
        action(FilmBaz.t("تأیید بازگردانی"), result, () => enqueue('media-undo', {original: id}));
    }

    function chooseDuplicates(id, group) {
        result.replaceChildren();
        element('p', FilmBaz.t("نسخه‌هایی را که باید به سطل زباله منتقل شوند انتخاب کنید. دست‌کم یک نسخه باید باقی بماند."), result);
        const checks = group.paths.map(path => {
            const label = element('label', '', result);
            const input = element('input', '', label);
            input.type = 'checkbox';
            input.value = path;
            element('bdi', path, label);
            return input;
        });
        action(FilmBaz.t("تأیید انتقال به سطل زباله"), result, async () => {
            const paths = checks.filter(input => input.checked).map(input => input.value);
            const keep = checks.find(input => !input.checked)?.value;
            if (!paths.length || !keep) throw new Error(FilmBaz.t("موارد انتقال و دست‌کم یک نسخهٔ باقی‌مانده را مشخص کنید."));
            const data = await request('trash-duplicates', {id}, {paths, keep, sha256: group.sha256, confirmed: true, request: token()});
            result.replaceChildren();
            rows(result, data.rows, ['path', 'job', 'reason']);
            anchor(FilmBaz.t("مرکز عملیات"), 'operations.php', result);
        });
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
