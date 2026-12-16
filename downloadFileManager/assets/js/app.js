'use strict';

const modal = document.getElementById('modal');
const modalForm = document.getElementById('modal-form');
const clipboardStatus = document.getElementById('clipboard-status');

if (modal && modalForm) {
    const newName = modalForm.elements.namedItem('new_name');
    const target = modalForm.elements.namedItem('target_path');
    const titles = { rename: FilmBaz.t("تغییر نام"), copy: FilmBaz.t("کپی"), move: FilmBaz.t("انتقال") };
    let activeButton = null;

    function openModal(action, opener) {
        activeButton = opener;
        const rename = action === 'rename';
        const row = opener.closest('tr');
        modalForm.reset();
        document.getElementById('modal-title').textContent = titles[action];
        modalForm.elements.namedItem('action').value = action;
        modalForm.elements.namedItem('item_path').value = row.dataset.path;
        modalForm.elements.namedItem('item_guard').value = row.dataset.guard;
        newName.value = rename ? row.dataset.name : '';
        newName.required = rename;
        newName.disabled = !rename;
        target.disabled = rename;
        document.getElementById('name-group').hidden = !rename;
        document.getElementById('target-group').hidden = rename;
        modal.classList.remove('hidden');
        (rename ? newName : target).focus();
    }

    function closeModal() {
        if (modalForm.dataset.submitted) return;
        modal.classList.add('hidden');
        activeButton?.focus();
    }

    document.addEventListener('click', event => {
        const button = event.target.closest('.rename-btn');
        if (button) openModal('rename', button);
    });
    document.getElementById('modal-close').addEventListener('click', closeModal);
    modal.addEventListener('click', event => { if (event.target === modal) closeModal(); });
    window.addEventListener('keydown', event => { if (event.key === 'Escape' && !modal.classList.contains('hidden')) closeModal(); });
    newName.addEventListener('input', () => newName.setCustomValidity(''));
    modalForm.addEventListener('submit', event => {
        if (!newName.disabled && (newName.value.trim() !== newName.value || /[\\/]/u.test(newName.value))) {
            event.preventDefault();
            newName.setCustomValidity(FilmBaz.t("نام باید یک جزء معتبر مسیر باشد."));
            newName.reportValidity();
        }
    });
}

const actionForms = 'form[action="actions.php"]';
document.addEventListener('submit', event => {
        const form = event.target;
        if (!form.matches(actionForms)) return;
        if (event.defaultPrevented) return;
        if (form.dataset.submitted || (form.dataset.confirm && !window.confirm(form.dataset.confirm))) {
            event.preventDefault();
            return;
        }
        form.dataset.submitted = 'yes';
        form.setAttribute('aria-busy', 'true');
        const button = form.querySelector('button[type="submit"]');
        button.disabled = true;
        button.dataset.originalLabel = button.textContent;
        button.textContent = FilmBaz.t("در حال پردازش…");
});

window.addEventListener('pageshow', event => {
    if (!event.persisted) return;
    for (const form of document.querySelectorAll(actionForms)) {
        if (!form.dataset.submitted) continue;
        delete form.dataset.submitted;
        form.removeAttribute('aria-busy');
        const button = form.querySelector('button[type="submit"]');
        button.disabled = false;
        button.textContent = button.dataset.originalLabel;
    }
});

function fallbackCopy(text) {
    const priorFocus = document.activeElement;
    const textarea = document.createElement('textarea');
    textarea.value = text;
    textarea.className = 'clipboard-input';
    textarea.readOnly = true;
    document.body.appendChild(textarea);
    try {
        textarea.select();
        return document.execCommand('copy') === true;
    } catch {
        return false;
    } finally {
        textarea.remove();
        priorFocus?.focus();
    }
}

async function copyText(text) {
    let copied = false;
    if (window.isSecureContext && navigator.clipboard) {
        try {
            await navigator.clipboard.writeText(text);
            copied = true;
        } catch {
            copied = fallbackCopy(text);
        }
    } else {
        copied = fallbackCopy(text);
    }
    clipboardStatus.textContent = copied ? FilmBaz.t("کپی شد.") : FilmBaz.t("کپی به حافظهٔ موقت انجام نشد.");
    clipboardStatus.hidden = false;
}

const view = document.getElementById('file-view');
const filters = document.getElementById('file-filters');
const current = document.getElementById('current-path');
const dialog = document.getElementById('operation-dialog');
const operationContent = document.getElementById('operation-content');
const operationStatus = document.getElementById('operation-status');
const confirmButton = document.getElementById('operation-confirm');
const viewStatus = document.getElementById('view-status');
const csrf = modalForm.elements.namedItem('csrf').value;
const selected = new Set();
let lastSelected = null;
let fileClipboard = null;
let request;
let folderRequest;
let busy = false;
let operation = null;

function node(tag, label, parent) {
    const element = document.createElement(tag);
    if (label) element.textContent = label;
    if (parent) parent.append(element);
    return element;
}

function button(label, parent, click) {
    const control = node('button', label, parent);
    control.type = 'button';
    control.addEventListener('click', click);
    return control;
}

function rows() { return [...view.querySelectorAll('tr[data-path]')]; }
function selectedRows() { return rows().filter(row => selected.has(row.dataset.path)); }
function publicLink(relative) { return new URL(relative, window.location.origin).href; }
function itemsFrom(list) { return list.map(row => ({ path: row.dataset.path, guard: row.dataset.guard })); }

function refreshSelection() {
    const list = rows();
    for (const row of list) row.querySelector('.item-select').checked = selected.has(row.dataset.path);
    const all = document.getElementById('page-select');
    if (all) {
        all.checked = list.length > 0 && list.length === selected.size;
        all.indeterminate = selected.size > 0 && selected.size !== list.length;
    }
    const picked = selectedRows();
    const count = picked.filter(row => row.dataset.folder === '0').length;
    const size = picked.reduce((sum,row) => sum + BigInt(row.dataset.size || '0'), 0n);
    document.getElementById('selection-status').textContent = FilmBaz.t("{p0} انتخاب در این صفحه · {p1} بایت فایل", {p0: FilmBaz.number(picked.length), p1: FilmBaz.number(size)}) +
        (picked.length > count ? FilmBaz.t(" · حجم پوشه‌ها نامشخص") : '') + (fileClipboard ? FilmBaz.t(" · {p0} مورد در حافظهٔ عملیات", {p0: (fileClipboard.items.length)}) : '');
    document.querySelectorAll('[data-selection]').forEach(control => { control.disabled = picked.length === 0; });
    document.querySelectorAll('[data-single]').forEach(control => { control.disabled = picked.length !== 1; });
    document.getElementById('paste-files').disabled = !fileClipboard;
    document.getElementById('clear-clipboard').disabled = !fileClipboard;
}

view.addEventListener('click', event => {
    if (!event.target.matches('.item-select, #page-select')) return;
    const list = rows();
    const toggle = row => event.target.checked ? selected.add(row.dataset.path) : selected.delete(row.dataset.path);
    if (event.target.id === 'page-select') {
        list.forEach(toggle);
    } else {
        const index = list.indexOf(event.target.closest('tr'));
        if (event.shiftKey && lastSelected !== null) {
            list.slice(Math.min(index,lastSelected), Math.max(index,lastSelected) + 1).forEach(toggle);
        } else toggle(list[index]);
        lastSelected = index;
    }
    refreshSelection();
});

async function json(url, options = {}) {
    const response = await fetch(url, { cache: 'no-store', ...options });
    if (response.redirected) throw new Error(FilmBaz.t("نشست به پایان رسیده است. دوباره وارد شوید."));
    const data = await response.json();
    if (!response.ok && !data.results && data.status !== 'partial') throw new Error(data.message || FilmBaz.t("درخواست کامل نشد."));
    return data;
}

function pageUrl(path, page = 1) {
    const url = new URL(location.pathname, location.origin);
    for (const [key,value] of new FormData(filters)) url.searchParams.set(key,value);
    url.searchParams.set('path',path);
    url.searchParams.set('page',String(page));
    return url;
}

async function navigate(url, historyMode = '') {
    request?.abort();
    request = new AbortController();
    const signal = request.signal;
    view.setAttribute('aria-busy','true');
    viewStatus.hidden = false;
    viewStatus.textContent = FilmBaz.t("در حال خواندن فایل‌ها…");
    const endpoint = new URL(url);
    endpoint.searchParams.set('view','listing');
    try {
        const data = await json(endpoint,{signal});
        if (signal.aborted) return;
        const template = document.createElement('template');
        template.innerHTML = data.html;
        view.replaceChildren(template.content);
        const previousPath = current.dataset.path;
        current.dataset.path = data.path;
        if (previousPath !== data.path) recordFolderVisit();
        modalForm.elements.namedItem('current_path').value = data.path;
        filters.elements.namedItem('path').value = data.path;
        const defaults = { scope:'folder', match:'contains', type:'all', sort:'name', order:'asc', limit:'50' };
        for (const field of filters.elements) {
            if (field.name && field.name !== 'path') field.value = url.searchParams.get(field.name) || defaults[field.name] || '';
        }
        url.searchParams.set('page', String(data.page));
        if (historyMode) history[historyMode + 'State'](null, '', url);
        selected.clear();
        lastSelected = null;
        refreshSelection();
        viewStatus.hidden = true;
    } catch (error) {
        if (!signal.aborted) viewStatus.textContent = error.message || FilmBaz.t("خواندن فهرست ممکن نشد.");
    } finally {
        if (!signal.aborted) view.removeAttribute('aria-busy');
    }
}

filters.addEventListener('submit', event => { event.preventDefault(); navigate(pageUrl(current.dataset.path), 'push'); });
let searchTimer;
filters.elements.namedItem('q').addEventListener('input', () => {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(() => navigate(pageUrl(current.dataset.path), 'replace'), 400);
});
window.addEventListener('popstate', () => navigate(new URL(location.href)));
view.addEventListener('click', event => {
    const link = event.target.closest('a[href^="?"]');
    if (!link || event.ctrlKey || event.metaKey || event.shiftKey) return;
    event.preventDefault();
    clearTimeout(searchTimer);
    const url = new URL(link.href);
    const target = url.searchParams.get('path') || '';
    if (!url.searchParams.has('page')) {
        const next = pageUrl(target);
        for (const key of ['q','type','ext','min','max','after','before','scope','match']) next.searchParams.delete(key);
        navigate(next, 'push');
    } else navigate(url, 'push');
});

async function folders(path, output, choose, page = 1, signal) {
    output.replaceChildren(node('p',FilmBaz.t("در حال خواندن پوشه‌ها…")));
    try {
        const url = new URL(location.pathname,location.origin);
        url.search = new URLSearchParams({ view:'picker', path, page:String(page) }).toString();
        const data = await json(url,{signal});
        if (signal?.aborted) return;
        output.replaceChildren();
        node('p', '/' + data.path, output);
        if (data.path) button(FilmBaz.t("↑ والد"),output,() => folders(path.split('/').slice(0,-1).join('/'),output,choose,1,signal));
        if (choose) button(FilmBaz.t("انتخاب این پوشه"),output,() => choose(data.path));
        const list = node('ul','',output);
        for (const folder of data.folders) button('📁 ' + folder.name,node('li','',list),() => folders(folder.path,output,choose,1,signal));
        if (data.truncated) node('p',FilmBaz.t("فهرست پوشه‌ها محدود شده است."),output);
        if (data.page > 1) button(FilmBaz.t("قبلی"),output,() => folders(path,output,choose,data.page - 1,signal));
        if (data.page < data.pages) button(FilmBaz.t("بعدی"),output,() => folders(path,output,choose,data.page + 1,signal));
    } catch (error) {
        if (!signal?.aborted) output.textContent = error.message || FilmBaz.t("خواندن پوشه‌ها ممکن نشد.");
    }
}

document.getElementById('show-folders').addEventListener('click', () => {
    folderRequest?.abort();
    folderRequest = new AbortController();
    folders('',document.getElementById('folder-tree'), path => navigate(pageUrl(path),'push'), 1, folderRequest.signal);
});

const labels = { mkdir:FilmBaz.t("پوشهٔ جدید"), copy:FilmBaz.t("کپی فایل‌ها"), move:FilmBaz.t("انتقال فایل‌ها"), delete:FilmBaz.t("انتقال به سطل زباله") };
function openOperation(action, items, fromClipboard = false) {
    if (busy) return;
    if (items.length > 8) { report(FilmBaz.t("برای هر عملیات حداکثر هشت مورد انتخاب کنید.")); return; }
    operation = {action,items,fromClipboard};
    document.getElementById('operation-title').textContent = labels[action];
    operationContent.replaceChildren();
    operationStatus.textContent = '';
    confirmButton.hidden = false;
    confirmButton.disabled = false;
    if (items.length) {
        const list = node('ul','',operationContent);
        for (const item of items) node('li',item.path,list);
    }
    if (action === 'delete') {
        node('p',FilmBaz.t("درخواست انتقال در صف ثبت می‌شود. موارد پس از انجام عملیات از سطل زباله قابل بازیابی هستند."),operationContent);
    } else {
        const target = node('input','',node('label',FilmBaz.t("پوشهٔ مقصد"),operationContent));
        target.name = 'target_path';
        target.value = current.dataset.path;
        target.maxLength = 1000;
        target.dir = 'auto';
        const preview = node('ul','',operationContent);
        const update = () => {
            preview.replaceChildren();
            const supplied = operationContent.querySelector('[name=new_name]')?.value;
            const names = items.length ? items.map(item => supplied || item.path.split('/').pop()) : [supplied];
            for (const name of names) node('li',FilmBaz.t("مقصد /") + [target.value,name].filter(Boolean).join('/'),preview);
        };
        target.addEventListener('input',update);
        update();
        const picker = node('div','',operationContent);
        button(FilmBaz.t("انتخاب پوشه"),operationContent,() => folders(target.value,picker,path => { target.value = path; update(); picker.replaceChildren(); }));
        if (action === 'mkdir') {
            const name = node('input','',node('label',FilmBaz.t("نام یا مسیر چندسطحی"),operationContent));
            name.name = 'new_name';
            name.required = true;
            name.maxLength = 1000;
            name.addEventListener('input',update);
        } else {
            const mode = node('select','',node('label',FilmBaz.t("روش اجرا"),operationContent));
            mode.name = 'run_mode';
            node('option',FilmBaz.t("ثبت در صف (مناسب فایل‌های حجیم)"),mode).value = 'background';
            node('option',FilmBaz.t("اجرای مستقیم (برای موارد کوچک)"),mode).value = 'direct';
            const policy = node('select','',node('label',FilmBaz.t("سیاست تعارض"),operationContent));
            policy.name = 'conflict_policy';
            node('option',FilmBaz.t("توقف در تعارض"),policy).value = 'abort';
            node('option',FilmBaz.t("ادغام پوشه‌ها و جایگزینی فایل‌های هم‌نام"),policy).value = 'merge_overwrite';
            node('option',FilmBaz.t("ادغام پوشه‌ها و عبور از فایل‌های هم‌نام"),policy).value = 'merge_skip';
            node('option',FilmBaz.t("جایگزینی فقط با فایل جدیدتر"),policy).value = 'merge_newer';
            node('option',FilmBaz.t("ادغام پوشه‌ها و نگهداری هر دو فایل"),policy).value = 'merge_keep_both';
            button(FilmBaz.t("ساخت زیرپوشهٔ مقصد"),operationContent,() => {
                picker.replaceChildren();
                const name = node('input','',node('label',FilmBaz.t("نام یا مسیر زیرپوشه"),picker));
                name.maxLength = 1000;
                const create = button(FilmBaz.t("ایجاد و انتخاب"),picker,async () => {
                    if (busy || !name.value) return;
                    busy = true;
                    create.disabled = confirmButton.disabled = true;
                    try {
                        const destination = [target.value,name.value].filter(Boolean).join('/');
                        const result = await json('actions.php',{method:'POST',headers:{Accept:'application/json'},
                            body:requestBody({action:'mkdir',target_path:target.value,new_name:name.value})});
                        operationStatus.textContent = result.message;
                        if (result.status === 'success') {
                            target.value = destination;
                            update();
                            picker.replaceChildren();
                        } else {
                            const list = node('ul','',picker);
                            for (const path of result.created || []) node('li', path, list);
                        }
                    } catch (error) { operationStatus.textContent = error.message; }
                    finally { busy = false; create.disabled = confirmButton.disabled = false; }
                });
                name.focus();
            });
            if (items.length === 1) {
                const name = node('input','',node('label',FilmBaz.t("نام جایگزین در صورت تعارض"),operationContent));
                name.name = 'new_name';
                name.maxLength = 235;
                name.addEventListener('input',update);
            }
        }
    }
    if (!dialog.open) dialog.showModal();
}

function report(message) { viewStatus.hidden = false; viewStatus.textContent = message; }

function requestBody(fields) {
    return new URLSearchParams({csrf, current_path:current.dataset.path,
        request_id:[...crypto.getRandomValues(new Uint8Array(16))].map(byte => byte.toString(16).padStart(2,'0')).join(''), ...fields});
}

document.getElementById('advanced-form').addEventListener('submit', async event => {
    event.preventDefault();
    if (busy || !operation) return;
    const {action,items,fromClipboard} = operation;
    const fields = new FormData(event.target);
    const policy = fields.get('conflict_policy') || 'abort';
    const itemFields = items.map(item => fields.get('new_name') ? {...item,name:fields.get('new_name')} : item);
    const payload = requestBody({ action: action === 'mkdir' ? action : 'bulk_' + action, target_path:fields.get('target_path') || '' });
    if (action === 'mkdir') payload.set('new_name',fields.get('new_name'));
    else payload.set('items',JSON.stringify(itemFields));
    if (fields.has('run_mode')) payload.set('run_mode',fields.get('run_mode'));
    let previewOnly = false;
    let approvalKey = '';
    if (policy !== 'abort') {
        payload.set('conflict_policy',policy);
        payload.set('run_mode','background');
        const approvalFields = new URLSearchParams(payload);
        approvalFields.delete('request_id');
        approvalKey = approvalFields.toString();
        previewOnly = operation.approval?.key !== approvalKey;
        if (previewOnly) {
            payload.set('merge_preview','1');
        } else {
            payload.set('items',JSON.stringify(itemFields.map(item => ({...item,
                preview_token:operation.approval.tokens.get(item.path) || ''}))));
        }
    }
    const queued = action === 'delete' || fields.get('run_mode') === 'background' || policy !== 'abort';
    if (queued) {
        const values = new URLSearchParams(payload);
        values.delete('request_id');
        const inputs = values.toString();
        if (operation.submission?.inputs === inputs) payload.set('request_id', operation.submission.id);
        else operation.submission = {inputs, id: payload.get('request_id')};
    }
    busy = true;
    confirmButton.disabled = true;
    operationStatus.textContent = FilmBaz.t("در حال پردازش…");
    try {
        const result = await json('actions.php',{method:'POST',body:payload,headers:{ Accept:'application/json' }});
        if (previewOnly) {
            const tokens = new Map();
            const preview = node('ul','');
            for (const row of result.previews || []) {
                if (row.preview_token) tokens.set(row.source,row.preview_token);
                const summary = row.summary;
                let detail = row.message || FilmBaz.t("نام مقصد آزاد است.");
                if (summary) {
                    detail = FilmBaz.t("فایل تازه {p0} · جایگزینی {p1} · عبور {p2} · نام تازه {p3} · تعارض نوع {p4} · بایت کپی {p5}",
                        {p0:summary.add,p1:summary.replace,p2:summary.skip,p3:summary.keep,p4:summary.conflict,p5:summary.copy_bytes});
                }
                node('li',`${row.source} — ${detail}`,preview);
            }
            operationStatus.replaceChildren(node('p',FilmBaz.t("پیش‌نمایش تعارض. برای ثبت کار دوباره تأیید کنید.")),preview);
            operation.approval = {key:approvalKey,tokens};
            return;
        }
        const outcomes = {success:FilmBaz.t("موفق"), queued:FilmBaz.t("ثبت در صف"), failed:FilmBaz.t("ناموفق"), rejected:FilmBaz.t("رد شد"), conflict:FilmBaz.t("تعارض"), busy:FilmBaz.t("مشغول"), recovery_required:FilmBaz.t("نیازمند بازیابی"), not_run:FilmBaz.t("اجرا نشد")};
        operationStatus.textContent = result.message;
        if (result.results) {
            operationContent.replaceChildren();
            const totals = Object.entries(result.counts).filter(([,count]) => count).map(([key,count]) => `${outcomes[key]} ${count}`).join(' · ');
            node('p',totals,operationContent);
            const list = node('ul','',operationContent);
            for (const row of result.results) {
                const line = node('li',`${row.source} — ${outcomes[row.status]} — ${row.message}`,list);
                if (row.operation_id && row.status === 'queued') {
                    node('a',FilmBaz.t(" وضعیت عملیات"),line).href = 'operations.php?job=' + encodeURIComponent(row.operation_id);
                }
                if (row.occupant) node('p',`${row.destination} · ${row.occupant.size || FilmBaz.t("پوشه")} · ${row.occupant.mtime}`,line);
                if (row.reason === 'fm_exists' && action !== 'delete') {
                    const item = items.find(candidate => candidate.path === row.source);
                    button(FilmBaz.t("نام دیگر"),line,() => {
                        openOperation(action,[item]);
                        const target = document.querySelector('#advanced-form [name=target_path]');
                        target.value = fields.get('target_path') || '';
                        document.querySelector('#advanced-form [name=run_mode]').value = fields.get('run_mode') || 'background';
                        target.dispatchEvent(new Event('input'));
                        document.querySelector('#advanced-form [name=new_name]').focus();
                    });
                }
            }
        }
        if (result.created) {
            operationContent.replaceChildren();
            const list = node('ul','',operationContent);
            for (const path of result.created) node('li',path,list);
        }
        if (fromClipboard) {
            const unaccepted = (result.results || []).filter(row => !['success','queued'].includes(row.status));
            const retryItems = items.filter(item => unaccepted.some(row => row.source === item.path));
            fileClipboard = retryItems.length ? {action, items: retryItems} : null;
            refreshSelection();
        }
        operation = null;
        confirmButton.hidden = true;
        if (result.recovery_required) {
            button(FilmBaz.t("بازکردن وضعیت بازیابی"),operationContent,() => location.reload());
        } else if (result.counts?.queued) {
            node('a',FilmBaz.t("باز کردن مرکز عملیات فایل"),operationContent).href = 'operations.php';
        } else await navigate(new URL(location.href));
    } catch (error) {
        operationStatus.textContent = error.message || FilmBaz.t("نتیجه مشخص نیست. وضعیت بازیابی را بررسی کنید.");
        if (error instanceof TypeError || error instanceof SyntaxError) {
            if (queued) {
                operationStatus.textContent = FilmBaz.t("پاسخ سرور دریافت نشد. تأیید دوباره همان درخواست را بررسی می‌کند.");
            } else {
                operation = null;
                button(FilmBaz.t("بازخوانی وضعیت"), operationContent, () => location.reload());
            }
        }
    } finally {
        busy = false;
        confirmButton.disabled = !operation;
    }
});

document.getElementById('operation-close').addEventListener('click', () => { if (!busy) dialog.close(); });
dialog.addEventListener('cancel', event => { if (busy) event.preventDefault(); });

function command(action) {
    if (busy || dialog.open || !modal.classList.contains('hidden')) return;
    const list = selectedRows();
    if (action === 'mkdir') openOperation(action,[]);
    if (action === 'refresh') navigate(new URL(location.href));
    if (action === 'clear') selected.clear();
    if (action === 'all') rows().forEach(row => selected.add(row.dataset.path));
    if (action === 'invert') rows().forEach(row => selected.has(row.dataset.path) ? selected.delete(row.dataset.path) : selected.add(row.dataset.path));
    if (action === 'open' && list.length === 1) list[0].querySelector('.folder, a[href^="downloadAction.php"]')?.click();
    if (action === 'rename' && list.length === 1) list[0].querySelector('.rename-btn').click();
    if (['copy','move','delete'].includes(action) && list.length) openOperation(action,itemsFrom(list));
    if (['cut','stash'].includes(action) && list.length) {
        if (list.length <= 8) fileClipboard = {action:action === 'cut' ? 'move' : 'copy',items:itemsFrom(list)};
        else report(FilmBaz.t("حافظهٔ عملیات حداکثر هشت مورد دارد."));
    }
    if (action === 'clear-clipboard') fileClipboard = null;
    if (action === 'paste' && fileClipboard) openOperation(fileClipboard.action,fileClipboard.items,true);
    if (action === 'paths' && list.length) copyText(list.map(row => row.dataset.path).join('\n'));
    if (action === 'library' && list.length) {
        const url = new URL('library.php', location.href);
        url.searchParams.set('path', current.dataset.path);
        list.forEach(row => url.searchParams.append('selected[]', row.dataset.path));
        if (url.href.length <= 8000) location.assign(url);
        else report(FilmBaz.t("برای انتقال به ابزارهای رسانه تعداد کمتری انتخاب کنید."));
    }
    if (action === 'links') {
        const links = list.filter(row => row.dataset.link).map(row => `${row.dataset.name}\t${publicLink(row.dataset.link)}`);
        if (links.length) copyText(links.join('\n'));
        else report(FilmBaz.t("برای کپی لینک، دست‌کم یک فایل انتخاب کنید."));
    }
    refreshSelection();
}

function recordFolderVisit() {
    const token = document.querySelector('meta[name=csrf-token]')?.content;
    if (!token) return;
    fetch('mediaAction.php?action=folders', {
        method: 'POST', headers: {'Content-Type': 'application/json', 'X-CSRF-Token': token},
        body: JSON.stringify({command: 'visit', path: current.dataset.path}),
    }).catch(() => {});
}

recordFolderVisit();

document.addEventListener('click', event => {
    const control = event.target.closest('button');
    if (!control) return;
    if (control.dataset.command) command(control.dataset.command);
    if (control.id === 'copy-current-path') copyText(current.dataset.path || '/');
    if (control.matches('.copy-file-path')) copyText(control.closest('tr').dataset.path);
    if (control.matches('.copy-download-link')) copyText(publicLink(control.closest('tr').dataset.link));
    if (control.matches('.copy-btn,.move-btn,.delete-btn')) {
        const action = control.matches('.copy-btn') ? 'copy' : control.matches('.move-btn') ? 'move' : 'delete';
        openOperation(action,itemsFrom([control.closest('tr')]));
    }
    if (control.matches('.item-info')) showInfo(control.closest('tr'));
});

async function showInfo(row) {
    if (dialog.open) return;
    operation = null;
    document.getElementById('operation-title').textContent = row.dataset.name;
    confirmButton.hidden = true;
    operationStatus.textContent = '';
    operationContent.replaceChildren();
    node('p',row.dataset.path,operationContent);
    node('p',row.dataset.folder === '1' ? FilmBaz.t("پوشه · حجم نامشخص") : FilmBaz.t("فایل · {p0} بایت", {p0: (row.dataset.size)}),operationContent);
    node('p',row.dataset.modified,operationContent);
    const info = node('p',FilmBaz.t("در حال بررسی رزرو…"),operationContent);
    dialog.showModal();
    const url = new URL(location.pathname,location.origin);
    url.search = new URLSearchParams({view:'info',item:row.dataset.path}).toString();
    try {
        const data = await json(url);
        info.textContent = FilmBaz.t("{p0} {p1} · وضعیت Job {p2} · {p3}", {
            p0: data.extension || '', p1: data.size || '', p2: data.job || FilmBaz.t("نامشخص"),
            p3: FilmBaz.t(data.reserved ? "رزرو مشاهده شد" : "رزرو تأیید نشد"),
        });
        if (data.link) {
            const link = node('a',FilmBaz.t("بازکردن لینک عمومی"),operationContent);
            link.href = publicLink(data.link);
            link.target = '_blank';
            link.rel = 'noopener noreferrer';
        }
    } catch (error) { info.textContent = error.message; }
}

document.addEventListener('keydown', event => {
    if (event.defaultPrevented || event.target.closest('input:not([type=checkbox]),textarea,select,[contenteditable]')
        || (event.key === 'Enter' && event.target.closest('a,button,input,summary')) || dialog.open || !modal.classList.contains('hidden')) return;
    const shortcuts = {a:'all',c:'stash',x:'cut',v:'paste'};
    const action = event.ctrlKey || event.metaKey ? shortcuts[event.key.toLowerCase()] : {F2:'rename',Delete:'delete',Escape:'clear',Enter:'open'}[event.key];
    if (action) { event.preventDefault(); command(action); }
});
refreshSelection();
