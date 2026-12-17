'use strict';

const modal = document.getElementById('modal');
const modalForm = document.getElementById('modal-form');
const clipboardStatus = document.getElementById('clipboard-status');

if (modal && modalForm) {
    const newName = modalForm.elements.namedItem('new_name');
    const target = modalForm.elements.namedItem('target_path');
    const extensionWarning = document.getElementById('fm-extension-warning');
    const extensionApprove = document.getElementById('fm-extension-approve');
    const titles = { rename: FilmBaz.t("تغییر نام"), copy: FilmBaz.t("کپی"), move: FilmBaz.t("انتقال") };
    let activeButton = null;
    let originalName = '';
    let renameFile = false;
    const extension = name => name.lastIndexOf('.') > 0 ? name.slice(name.lastIndexOf('.')).toLowerCase() : '';

    function checkExtension() {
        extensionWarning.hidden = !renameFile || extension(originalName) === extension(newName.value);
        extensionApprove.required = !extensionWarning.hidden;
        extensionApprove.checked = false;
    }

    function openModal(action, opener) {
        activeButton = opener.closest('details')?.querySelector('summary') || opener;
        const rename = action === 'rename';
        const row = opener.closest('tr');
        modalForm.reset();
        document.getElementById('modal-title').textContent = titles[action];
        modalForm.elements.namedItem('action').value = action;
        modalForm.elements.namedItem('item_path').value = row.dataset.path;
        modalForm.elements.namedItem('item_guard').value = row.dataset.guard;
        newName.value = rename ? row.dataset.name : '';
        originalName = newName.value;
        renameFile = rename && row.dataset.folder === '0';
        newName.required = rename;
        newName.disabled = !rename;
        target.disabled = rename;
        document.getElementById('name-group').hidden = !rename;
        document.getElementById('target-group').hidden = rename;
        modal.classList.remove('hidden');
        checkExtension();
        modal.showModal();
        (rename ? newName : target).focus();
        if (rename) {
            const end = extension(newName.value) ? newName.value.lastIndexOf('.') : newName.value.length;
            newName.setSelectionRange(0,end);
        }
    }

    function closeModal() {
        if (modalForm.dataset.submitted) return;
        modal.close();
    }

    document.addEventListener('click', event => {
        const button = event.target.closest('.rename-btn');
        if (button) openModal('rename', button);
    });
    document.getElementById('modal-close').addEventListener('click', closeModal);
    modal.addEventListener('click', event => { if (event.target === modal) closeModal(); });
    modal.addEventListener('cancel', event => { if (modalForm.dataset.submitted) event.preventDefault(); });
    modal.addEventListener('close', () => {
        modal.classList.add('hidden');
        activeButton?.focus({preventScroll:true});
    });
    newName.addEventListener('input', () => { newName.setCustomValidity(''); checkExtension(); });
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
const selected = new Map();
const selectionLimit = 200;
const batchLimit = Number(document.getElementById('fm-selection').dataset.batchLimit);
const directLimit = Number(document.getElementById('fm-selection').dataset.directLimit);
const selectionFilters = ['q','match','scope','type','ext','min','max','after','before'];
let selectionScope = currentSelectionScope();
let lastSelected = null;
let fileClipboard = null;
let request;
let pickerRequest;
let busy = false;
let operation = null;
let operationTrigger = null;
let mobileInspection = false;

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
function currentSelectionScope() {
    return JSON.stringify([current.dataset.path, ...selectionFilters.map(name =>
        filters.elements.namedItem(name)?.value.trim() || '')]);
}

function selectRow(row, checked) {
    const {path} = row.dataset;
    if (!checked) {
        selected.delete(path);
    } else if (selected.size < selectionLimit || selected.has(path)) {
        selected.set(path, {dataset:{...row.dataset}});
    }
}

function reconcileSelection() {
    const scope = currentSelectionScope();
    if (selectionScope !== scope) selected.clear();
    selectionScope = scope;
    let stale = false;
    for (const row of rows()) {
        const previous = selected.get(row.dataset.path);
        if (previous && previous.dataset.guard !== row.dataset.guard) {
            selected.delete(row.dataset.path);
            stale = true;
        }
    }
    return stale;
}

function publicLink(relative) { return new URL(relative, window.location.origin).href; }
function itemsFrom(list) {
    return list.map(row => ({ path:row.dataset.path, guard:row.dataset.guard, folder:row.dataset.folder === '1' }));
}

function refreshSelection() {
    const list = rows();
    const visible = selectedRows().length;
    for (const row of list) row.querySelector('.item-select').checked = selected.has(row.dataset.path);
    const all = document.getElementById('page-select');
    if (all) {
        all.checked = list.length > 0 && list.length === visible;
        all.indeterminate = visible > 0 && visible !== list.length;
    }
    const picked = [...selected.values()];
    const count = picked.filter(row => row.dataset.folder === '0').length;
    const size = picked.reduce((sum,row) => sum + BigInt(row.dataset.size || '0'), 0n);
    const selectionStatus = document.getElementById('selection-status');
    document.getElementById('fm-selection').hidden = picked.length === 0;
    selectionStatus.textContent = FilmBaz.t("fm.selectionTotal", {total:FilmBaz.number(picked.length),
        offPage:FilmBaz.number(picked.length - visible), bytes:FilmBaz.number(size)}) +
        (picked.length > count ? FilmBaz.t(" · حجم پوشه‌ها نامشخص") : '') +
        (picked.length > batchLimit ? ' · ' + FilmBaz.t("برای هر عملیات حداکثر هشت مورد انتخاب کنید.") : '') +
        (picked.length === selectionLimit ? ' · ' + FilmBaz.t("fm.selectionMax", {count:FilmBaz.number(selectionLimit)}) : '');
    selectionStatus.title = FilmBaz.t("fm.selectionScope");
    document.querySelectorAll('[data-selection]').forEach(control => {
        control.disabled = picked.length === 0 || (control.hasAttribute('data-batch') && picked.length > batchLimit)
            || (control.dataset.command === 'links' && count === 0);
    });
    document.querySelectorAll('[data-single]').forEach(control => { control.disabled = picked.length !== 1 || visible !== 1; });
    document.getElementById('paste-files').disabled = !fileClipboard;
    document.getElementById('clear-clipboard').disabled = !fileClipboard;
    const fileStatus = document.getElementById('fm-file-clipboard');
    fileStatus.hidden = !fileClipboard;
    fileStatus.replaceChildren();
    if (fileClipboard) {
        const path = '\u2068' + (fileClipboard.source || '/') + '\u2069';
        fileStatus.textContent = FilmBaz.t(fileClipboard.action === 'move' ? "fm.clipboardMove" : "fm.clipboardCopy",
            {count:FilmBaz.number(fileClipboard.items.length),path});
    }
}

view.addEventListener('click', event => {
    if (!event.target.matches('.item-select, #page-select')) return;
    const list = rows();
    const toggle = row => selectRow(row, event.target.checked);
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
    if (!response.headers.get('content-type')?.includes('application/json')) {
        throw new SyntaxError(FilmBaz.t("درخواست کامل نشد."));
    }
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
    const endpoint = new URL(url);
    if (endpoint.origin !== location.origin || endpoint.pathname !== location.pathname) return;
    request?.abort();
    request = new AbortController();
    const signal = request.signal;
    closeRowMenu(true);
    view.setAttribute('aria-busy','true');
    viewStatus.hidden = false;
    viewStatus.textContent = FilmBaz.t("در حال خواندن فایل‌ها…");
    endpoint.searchParams.set('view','listing');
    try {
        const data = await json(endpoint,{signal});
        if (signal.aborted) return;
        if (typeof data.html !== 'string' || typeof data.path !== 'string') throw new SyntaxError(FilmBaz.t("درخواست کامل نشد."));
        const restoreListingFocus = view.contains(document.activeElement);
        closeRowMenu(false);
        closeInspector(false);
        const template = document.createElement('template');
        template.innerHTML = data.html;
        view.replaceChildren(template.content);
        const previousPath = current.dataset.path;
        current.dataset.path = data.path;
        if (previousPath !== data.path) recordFolderVisit().then(refreshFolderNavigation);
        for (const link of document.querySelectorAll('[data-folder-href]')) {
            link.href = link.dataset.folderHref + '?' + new URLSearchParams({path:data.path});
        }
        modalForm.elements.namedItem('current_path').value = data.path;
        filters.elements.namedItem('path').value = data.path;
        const defaults = { scope:'folder', match:'contains', type:'all', sort:'name', order:'asc', limit:'50' };
        for (const field of filters.elements) {
            if (field.name && field.name !== 'path') field.value = url.searchParams.get(field.name) || defaults[field.name] || '';
        }
        url.searchParams.set('page', String(data.page));
        const localeQuery = document.querySelector('.locale-selector [name=query]');
        if (localeQuery) localeQuery.value = url.searchParams.toString();
        if (historyMode) history[historyMode + 'State'](null, '', url);
        const stale = reconcileSelection();
        lastSelected = null;
        refreshSelection();
        viewStatus.hidden = !stale;
        if (stale) viewStatus.textContent = FilmBaz.t("fm.selectedIdentityChanged");
        if (restoreListingFocus) view.querySelector('[aria-current="location"]')?.focus();
    } catch (error) {
        if (!signal.aborted) viewStatus.textContent = error.message || FilmBaz.t("خواندن فهرست ممکن نشد.");
    } finally {
        if (!signal.aborted) view.removeAttribute('aria-busy');
    }
}

filters.addEventListener('submit', event => {
    event.preventDefault();
    clearTimeout(searchTimer);
    navigate(pageUrl(current.dataset.path), 'push');
});
let searchTimer;
filters.elements.namedItem('q').addEventListener('input', () => {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(() => navigate(pageUrl(current.dataset.path), 'replace'), 400);
});
window.addEventListener('popstate', () => navigate(new URL(location.href)));
view.addEventListener('click', event => {
    const link = event.target.closest('a[href^="?"]');
    if (!link || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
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

function pickerData(path, page, signal) {
    const url = new URL(location.pathname,location.origin);
    url.search = new URLSearchParams({ view:'picker', path, page:String(page) }).toString();
    return json(url,{signal});
}

function pathLabel(element, path) {
    const label = node('bdi', path || '/', element);
    label.dir = 'ltr';
    return label;
}

async function folders(path, output, choose, page = 1, restoreFocus = false) {
    pickerRequest?.abort();
    pickerRequest = new AbortController();
    const {signal} = pickerRequest;
    output.replaceChildren(node('p',FilmBaz.t("در حال خواندن پوشه‌ها…")));
    try {
        const data = await pickerData(path,page,signal);
        if (signal.aborted) return;
        output.replaceChildren();
        pathLabel(node('p','',output),data.path);
        const navigation = node('div','',output);
        navigation.className = 'fm-controls';
        if (data.path) {
            button(FilmBaz.t("پوشهٔ اصلی"),navigation,() => folders('',output,choose,1,true));
            button(FilmBaz.t("↑ والد"),navigation,() => folders(path.split('/').slice(0,-1).join('/'),output,choose,1,true));
        }
        const useFolder = button(FilmBaz.t("انتخاب این پوشه"),navigation,() => choose(data.path));
        if (restoreFocus) useFolder.focus();
        const list = node('ul','',output);
        list.className = 'fm-picker-list';
        for (const folder of data.folders) {
            const control = button('',node('li','',list),() => folders(folder.path,output,choose,1,true));
            node('bdi',folder.name,control);
        }
        if (!data.folders.length) node('p',FilmBaz.t("fm.directoryEmpty"),output);
        if (data.truncated) node('p',FilmBaz.t("فهرست پوشه‌ها محدود شده است."),output);
        if (data.page > 1) button(FilmBaz.t("قبلی"),navigation,() => folders(path,output,choose,data.page - 1,true));
        if (data.page < data.pages) button(FilmBaz.t("بعدی"),navigation,() => folders(path,output,choose,data.page + 1,true));
    } catch (error) {
        if (!signal.aborted) output.textContent = error.message || FilmBaz.t("خواندن پوشه‌ها ممکن نشد.");
    }
}

const folderContent = document.getElementById('fm-folder-content');
const folderDrawer = document.getElementById('fm-folder-dialog');
const folderTree = document.getElementById('folder-tree');
const folderDesktop = matchMedia('(min-width: 64rem)');
const star = document.getElementById('fm-star');
let treeLoaded = false;
let bookmarkRequest;

function folderLink(parent, path, title) {
    const link = node('a','',parent);
    link.className = 'fm-folder-link';
    link.href = '?' + new URLSearchParams({path});
    link.dataset.fmPath = path;
    node('bdi',title,link);
    return link;
}

function markFolder() {
    for (const link of folderContent.querySelectorAll('[data-fm-path]')) {
        if (link.dataset.fmPath === current.dataset.path) link.setAttribute('aria-current','location');
        else link.removeAttribute('aria-current');
    }
}

async function treePage(path, output, page = 1, signal, depth = 0) {
    output.setAttribute('aria-busy','true');
    try {
        const data = await pickerData(path,page,signal);
        if (signal?.aborted || !output.isConnected) return;
        output.replaceChildren();
        const list = node('ul','',output);
        list.className = 'fm-tree-list';
        for (const folder of data.folders) {
            const item = node('li','',list);
            const row = node('div','',item);
            row.className = 'fm-tree-row';
            const link = folderLink(row,folder.path,folder.name);
            if (depth >= 7) continue;
            const branch = node('div','',item);
            branch.hidden = true;
            let loading;
            const toggle = button('+',row,() => {
                branch.hidden = !branch.hidden;
                toggle.setAttribute('aria-expanded',String(!branch.hidden));
                toggle.textContent = branch.hidden ? '+' : '−';
                if (branch.hidden) loading?.abort();
                else {
                    loading = new AbortController();
                    treePage(folder.path,branch,1,loading.signal,depth + 1);
                }
            });
            toggle.setAttribute('aria-label', FilmBaz.t("مرور پوشه‌ها") + ' · ' + folder.name);
            toggle.setAttribute('aria-expanded','false');
            row.prepend(toggle);
            if (current.dataset.path.startsWith(folder.path + '/') && depth === 0 && !link.hasAttribute('aria-current')) {
                toggle.click();
            }
        }
        if (!data.folders.length) node('p',FilmBaz.t("fm.directoryEmpty"),output);
        const controls = node('div','',output);
        controls.className = 'fm-controls';
        const paginate = next => {
            treePage(path,output,next,signal,depth).then(() => output.querySelector('a,button')?.focus());
        };
        if (data.page > 1) button(FilmBaz.t("قبلی"),controls,() => paginate(data.page - 1));
        if (data.page < data.pages) button(FilmBaz.t("بعدی"),controls,() => paginate(data.page + 1));
        if (data.truncated) node('p',FilmBaz.t("فهرست پوشه‌ها محدود شده است."),output);
        markFolder();
    } catch (error) {
        if (!signal?.aborted) {
            output.replaceChildren(node('p',error.message));
            button(FilmBaz.t("fm.refreshFolder"),output,() => treePage(path,output,page,signal,depth));
        }
    } finally { if (!signal?.aborted) output.removeAttribute('aria-busy'); }
}

function bookmarkOptions(command, path) {
    return {method:'POST', headers:{'Content-Type':'application/json','X-CSRF-Token':csrf}, body:JSON.stringify({command,path})};
}

async function refreshFolderNavigation() {
    markFolder();
    if (!treeLoaded) return;
    bookmarkRequest?.abort();
    bookmarkRequest = new AbortController();
    const {signal} = bookmarkRequest;
    const output = document.getElementById('fm-favorites');
    star.disabled = true;
    try {
        const data = await json('mediaAction.php?action=folders',{signal});
        if (signal.aborted) return;
        output.replaceChildren();
        for (const folder of data.bookmarks) {
            const title = folder.title || folder.path || FilmBaz.t("پوشهٔ اصلی");
            if (folder.available) folderLink(output,folder.path,title);
            else node('p',title + FilmBaz.t(" · در دسترس نیست"),output);
        }
        if (!data.bookmarks.length) node('p',FilmBaz.t("fm.noFavorites"),output);
        const recent = document.getElementById('fm-recent');
        recent.replaceChildren();
        for (const folder of data.recent) {
            const title = folder.path || FilmBaz.t("پوشهٔ اصلی");
            if (folder.available) folderLink(recent,folder.path,title);
            else node('p',title + FilmBaz.t(" · در دسترس نیست"),recent);
        }
        const saved = data.bookmarks.some(folder => folder.path === current.dataset.path);
        star.dataset.mode = saved ? 'delete' : 'save';
        star.textContent = FilmBaz.t(saved ? "fm.unstar" : "fm.star");
        star.hidden = false;
        star.disabled = false;
        markFolder();
    } catch (error) {
        if (!signal.aborted) output.textContent = error.message;
    }
}

function showFolderTree() {
    if (treeLoaded) return;
    treeLoaded = true;
    treePage('',folderTree);
    refreshFolderNavigation();
}

star.addEventListener('click', async () => {
    star.disabled = true;
    try {
        await json('mediaAction.php?action=folders', bookmarkOptions(star.dataset.mode,current.dataset.path));
        await refreshFolderNavigation();
    } catch (error) {
        document.getElementById('fm-favorites').textContent = error.message;
        star.disabled = false;
    }
});

folderContent.addEventListener('click', event => {
    const link = event.target.closest('a[data-fm-path]');
    if (!link || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
    event.preventDefault();
    clearTimeout(searchTimer);
    if (folderDrawer.open) folderDrawer.close();
    navigate(new URL(link.href),'push');
});

document.getElementById('show-folders').addEventListener('click', () => {
    folderDrawer.append(folderContent);
    folderDrawer.showModal();
    showFolderTree();
});
folderDrawer.addEventListener('close', () => document.getElementById('fm-folders').append(folderContent));
folderDesktop.addEventListener('change', () => {
    if (!folderDesktop.matches) return;
    if (folderDrawer.open) folderDrawer.close();
    showFolderTree();
});
if (folderDesktop.matches) showFolderTree();

const labels = { mkdir:FilmBaz.t("پوشهٔ جدید"), copy:FilmBaz.t("کپی فایل‌ها"), move:FilmBaz.t("انتقال فایل‌ها"), delete:FilmBaz.t("انتقال به سطل زباله") };
const previewPanel = node('section','');
previewPanel.className = 'fm-conflict-preview';
previewPanel.setAttribute('aria-live','polite');

function resetApproval() {
    if (!operation) return;
    delete operation.approval;
    previewPanel.replaceChildren();
    const policy = operationContent.querySelector('[name=conflict_policy]');
    const mode = operationContent.querySelector('[name=run_mode]');
    const merging = policy && policy.value !== 'abort';
    const background = operationContent.querySelector('[name=background_preview]');
    if (background) {
        background.closest('label').hidden = !merging;
        background.disabled = !merging;
    }
    confirmButton.hidden = false;
    if (mode) {
        if (merging) mode.value = 'background';
        mode.disabled = merging;
    }
    confirmButton.textContent = FilmBaz.t(merging ? "fm.preview"
        : operation.action === 'delete' || mode?.value === 'background' ? "fm.queue" : "fm.submit");
    confirmButton.disabled = busy;
}

function openOperation(action, items, fromClipboard = false) {
    if (busy) return;
    if (items.length > batchLimit) { report(FilmBaz.t("برای هر عملیات حداکثر هشت مورد انتخاب کنید.")); return; }
    if (!dialog.open) {
        const opener = document.activeElement;
        const row = opener.closest('tr[data-path]');
        operationTrigger = {element:opener.closest('.item-menu')?.querySelector('summary') || opener,path:row?.dataset.path};
    }
    mobileInspection = false;
    const durable = items.length > directLimit;
    operation = {action,items,fromClipboard,durable};
    document.getElementById('operation-title').textContent = labels[action];
    operationContent.replaceChildren();
    operationStatus.textContent = '';
    confirmButton.hidden = false;
    confirmButton.disabled = false;
    if (items.length) {
        const paths = durable ? node('details','',operationContent) : operationContent;
        if (durable) node('summary',FilmBaz.t("fm.batchReview",{count:FilmBaz.number(items.length)}),paths);
        const list = node('ul','',paths);
        for (const item of items) pathLabel(node('li',FilmBaz.t("fm.source") + ' ',list),item.path);
        if (durable) node('p',FilmBaz.t("fm.batchNoReplace"),operationContent);
    }
    if (action === 'delete') {
        node('p',FilmBaz.t("درخواست انتقال در صف ثبت می‌شود. موارد پس از انجام عملیات از سطل زباله قابل بازیابی هستند."),operationContent);
    } else {
        const target = node('input','',node('label',FilmBaz.t("پوشهٔ مقصد"),operationContent));
        target.name = 'target_path';
        target.value = current.dataset.path;
        target.maxLength = 1000;
        target.dir = 'auto';
        const destinations = durable ? node('details','',operationContent) : operationContent;
        if (durable) node('summary',FilmBaz.t("fm.destination"),destinations);
        const preview = node('ul','',destinations);
        preview.className = 'fm-destination fm-preview-list';
        const update = () => {
            resetApproval();
            preview.replaceChildren();
            const supplied = operationContent.querySelector('[name=new_name]')?.value;
            const names = items.length ? items.map(item => supplied || item.path.split('/').pop()) : [supplied];
            for (const name of names) pathLabel(node('li',FilmBaz.t("fm.destination") + ' ',preview),[target.value,name].filter(Boolean).join('/'));
            const nested = action !== 'mkdir' && items.some(item => item.folder &&
                (target.value === item.path || target.value.startsWith(item.path + '/')));
            target.setCustomValidity(nested ? FilmBaz.t("fm.nested") : '');
        };
        target.addEventListener('input',update);
        update();
        const picker = node('div','',operationContent);
        picker.className = 'fm-picker';
        const choose = button(FilmBaz.t("انتخاب پوشه"),operationContent,() => folders(target.value,picker,path => {
            target.value = path;
            update();
            picker.replaceChildren();
            choose.focus();
        },1,true));
        if (action === 'mkdir') {
            const name = node('input','',node('label',FilmBaz.t("نام یا مسیر چندسطحی"),operationContent));
            name.name = 'new_name';
            name.required = true;
            name.maxLength = 1000;
            name.addEventListener('input',update);
        } else if (!durable) {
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
            const mergeNote = node('p',FilmBaz.t("fm.queueMerge"),operationContent);
            mergeNote.hidden = true;
            if (items.length === 1 && items[0].folder) {
                const label = node('label','',operationContent);
                const checkbox = node('input','',label);
                checkbox.type = 'checkbox';
                checkbox.name = 'background_preview';
                label.append(FilmBaz.t("fm.mergeBackground"));
                checkbox.addEventListener('change',resetApproval);
            }
            mode.addEventListener('change',resetApproval);
            policy.addEventListener('change', () => {
                mergeNote.hidden = policy.value === 'abort';
                resetApproval();
            });
            button(FilmBaz.t("ساخت زیرپوشهٔ مقصد"),operationContent,() => {
                pickerRequest?.abort();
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
        operationContent.append(previewPanel);
    }
    resetApproval();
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
    const {action,items,fromClipboard,durable} = operation;
    const fields = new FormData(event.target);
    const policy = fields.get('conflict_policy') || 'abort';
    const itemFields = items.map(({path,guard}) => fields.get('new_name') ? {path,guard,name:fields.get('new_name')} : {path,guard});
    const payload = requestBody({ action: action === 'mkdir' ? action : 'bulk_' + action, target_path:fields.get('target_path') || '' });
    if (action === 'mkdir') payload.set('new_name',fields.get('new_name'));
    else payload.set('items',JSON.stringify(itemFields));
    if (durable) {
        payload.set('durable_batch','1');
        payload.set('run_mode','background');
    } else if (fields.has('run_mode')) payload.set('run_mode',fields.get('run_mode'));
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
            payload.set('merge_preview',fields.has('background_preview') ? 'background' : '1');
        } else {
            if (operation.approval.checkbox && !operation.approval.checkbox.checked) return;
            payload.set('items',JSON.stringify(itemFields.map(item => ({...item,
                preview_token:operation.approval.tokens.get(item.path) || ''}))));
        }
    }
    const queued = durable || action === 'delete' || fields.get('run_mode') === 'background' || policy !== 'abort';
    if (queued) {
        const values = new URLSearchParams(payload);
        values.delete('request_id');
        const inputs = values.toString();
        if (operation.submission?.inputs === inputs) payload.set('request_id', operation.submission.id);
        else operation.submission = {inputs, id: payload.get('request_id')};
    }
    busy = true;
    confirmButton.disabled = true;
    const inputs = [...operationContent.querySelectorAll('input:not(:disabled), select:not(:disabled), button:not(:disabled)')];
    inputs.forEach(input => { input.disabled = true; });
    operationStatus.textContent = FilmBaz.t("در حال پردازش…");
    try {
        const result = await json('actions.php',{method:'POST',body:payload,headers:{ Accept:'application/json' }});
        if (previewOnly) {
            const tokens = new Map();
            const preview = node('ul','');
            preview.className = 'fm-preview-list';
            const previews = Array.isArray(result.previews) ? result.previews : [];
            const seen = new Set();
            let complete = result.status === 'preview' && previews.length === items.length;
            let replaces = false;
            for (const row of previews) {
                const recognized = items.some(item => item.path === row.source) && !seen.has(row.source);
                seen.add(row.source);
                const summary = row.summary;
                const ready = row.preview_state === 'ready' && /^[a-f0-9]{64}$/.test(row.preview_token || '') &&
                    summary && Number.isInteger(summary.replace) && summary.conflict === 0;
                const vacant = !row.preview_state && !row.reason && !row.preview_token;
                complete = complete && recognized && typeof row.destination === 'string' && (ready || vacant);
                if (ready) {
                    tokens.set(row.source,row.preview_token);
                    replaces ||= summary.replace > 0;
                }
                let detail = row.message || FilmBaz.t("نام مقصد آزاد است.");
                if (summary) {
                    detail = FilmBaz.t("فایل تازه {p0} · جایگزینی {p1} · عبور {p2} · نام تازه {p3} · تعارض نوع {p4} · بایت کپی {p5}",
                        {p0:summary.add,p1:summary.replace,p2:summary.skip,p3:summary.keep,p4:summary.conflict,p5:summary.copy_bytes});
                }
                const line = node('li','',preview);
                pathLabel(node('p',FilmBaz.t("fm.source") + ' ',line),row.source);
                pathLabel(node('p',FilmBaz.t("fm.destination") + ' ',line),row.destination);
                node('p',detail,line);
                if (row.preview_state === 'preparing' && /^[a-f0-9]{32}$/.test(row.operation_id || '')) {
                    node('a',FilmBaz.t("fm.mergeOpenReview"),line).href = 'operations.php?job=' + encodeURIComponent(row.operation_id);
                    confirmButton.hidden = true;
                }
                if (summary) {
                    node('p',FilmBaz.t("fm.mergeTotals", {
                        folders:FilmBaz.number(summary.merge), bytes:FilmBaz.number(summary.metadata_bytes),
                    }),line);
                }
            }
            operationStatus.textContent = FilmBaz.t(previews.some(row => row.preview_state === 'preparing')
                ? "fm.mergePreparing" : complete ? "fm.previewReady" : "fm.previewBlocked");
            previewPanel.replaceChildren(preview);
            if (!complete) return;
            let checkbox;
            if (replaces) {
                const label = node('label','',previewPanel);
                label.className = 'fm-warning';
                checkbox = node('input','',label);
                checkbox.type = 'checkbox';
                label.append(FilmBaz.t("fm.confirmReplace"));
                checkbox.addEventListener('change', () => { confirmButton.disabled = !checkbox.checked; });
            }
            operation.approval = {key:approvalKey,tokens,checkbox};
            confirmButton.textContent = FilmBaz.t("fm.queue");
            checkbox?.focus();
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
                if (['success','queued'].includes(row.status) || row.reason === 'fm_stale') {
                    const snapshot = selected.get(row.source);
                    if (snapshot && items.some(item => item.path === row.source && item.guard === snapshot.dataset.guard)) {
                        selected.delete(row.source);
                    }
                }
                const line = node('li',`${row.source} — ${outcomes[row.status]} — ${row.message}`,list);
                if (row.operation_id && row.status === 'queued') {
                    node('a',FilmBaz.t(" وضعیت عملیات"),line).href = 'operations.php?job=' + encodeURIComponent(row.operation_id);
                }
                if (row.occupant) node('p',`${row.destination} · ${row.occupant.size || FilmBaz.t("پوشه")} · ${row.occupant.mtime}`,line);
                if (['fm_exists','fm_merge_stale'].includes(row.reason) && action !== 'delete') {
                    const item = items.find(candidate => candidate.path === row.source);
                    button(FilmBaz.t(row.reason === 'fm_exists' ? "نام دیگر" : "fm.preview"),line,() => {
                        openOperation(action,[item]);
                        const target = document.querySelector('#advanced-form [name=target_path]');
                        target.value = fields.get('target_path') || '';
                        document.querySelector('#advanced-form [name=run_mode]').value = fields.get('run_mode') || 'background';
                        if (row.reason === 'fm_merge_stale') {
                            document.querySelector('#advanced-form [name=conflict_policy]').value = policy;
                            operationStatus.textContent = FilmBaz.t("fm.previewChanged");
                        }
                        target.dispatchEvent(new Event('input'));
                        document.querySelector('#advanced-form [name=new_name]').focus();
                    });
                }
            }
        }
        if (durable && result.operation_id && result.status === 'queued') {
            for (const item of items) selected.delete(item.path);
            operationContent.replaceChildren();
            node('a',FilmBaz.t("باز کردن مرکز عملیات فایل"),operationContent).href =
                'operations.php?job=' + encodeURIComponent(result.operation_id);
        }
        if (result.created) {
            operationContent.replaceChildren();
            const list = node('ul','',operationContent);
            for (const path of result.created) node('li',path,list);
        }
        if (fromClipboard) {
            const unaccepted = (result.results || []).filter(row => !['success','queued'].includes(row.status));
            const retryItems = items.filter(item => unaccepted.some(row => row.source === item.path && row.reason !== 'fm_stale'));
            if (unaccepted.some(row => row.reason === 'fm_stale')) node('p',FilmBaz.t("fm.clipboardStale"),operationContent);
            if (retryItems.length) node('p',FilmBaz.t("fm.clipboardRetry"),operationContent);
            fileClipboard = retryItems.length ? {...fileClipboard, items: retryItems} : null;
        }
        refreshSelection();
        operation = null;
        confirmButton.hidden = true;
        if (result.recovery_required) {
            button(FilmBaz.t("بازکردن وضعیت بازیابی"),operationContent,() => location.reload());
        } else if (result.counts?.queued) {
            node('a',FilmBaz.t("باز کردن مرکز عملیات فایل"),operationContent).href = 'operations.php';
        } else if (!durable) navigate(new URL(location.href));
    } catch (error) {
        operationStatus.textContent = error.message || FilmBaz.t("نتیجه مشخص نیست. وضعیت بازیابی را بررسی کنید.");
        if (error instanceof TypeError || error instanceof SyntaxError) {
            if (previewOnly) {
                resetApproval();
            } else if (queued) {
                operationStatus.textContent = FilmBaz.t("پاسخ سرور دریافت نشد. تأیید دوباره همان درخواست را بررسی می‌کند.");
            } else {
                operation = null;
                button(FilmBaz.t("بازخوانی وضعیت"), operationContent, () => location.reload());
            }
        }
    } finally {
        busy = false;
        inputs.forEach(input => { input.disabled = false; });
        confirmButton.disabled = !operation || Boolean(operation.approval?.checkbox && !operation.approval.checkbox.checked);
    }
});

document.getElementById('operation-close').addEventListener('click', () => { if (!busy) dialog.close(); });
dialog.addEventListener('cancel', event => { if (busy) event.preventDefault(); });
dialog.addEventListener('close', () => {
    pickerRequest?.abort();
    if (mobileInspection) {
        inspectionRequest?.abort();
        if (inspectorOpener?.isConnected) inspectorOpener.focus({preventScroll:true});
        mobileInspection = false;
        return;
    }
    if (!operationTrigger) return;
    const {element,path} = operationTrigger;
    operationTrigger = null;
    if (element.isConnected && element.getClientRects().length && !element.disabled) element.focus({preventScroll:true});
    else {
        const replacement = rows().find(row => row.dataset.path === path);
        (replacement?.querySelector('summary') || document.querySelector('[data-command=refresh]'))?.focus({preventScroll:true});
    }
});

function command(action) {
    if (busy || dialog.open || !modal.classList.contains('hidden')) return;
    const list = [...selected.values()];
    const single = list.length === 1 ? selectedRows()[0] : null;
    if (action === 'mkdir') openOperation(action,[]);
    if (action === 'refresh') navigate(new URL(location.href));
    if (action === 'clear') selected.clear();
    if (action === 'all') rows().forEach(row => selectRow(row, true));
    if (action === 'invert') rows().forEach(row => selectRow(row, !selected.has(row.dataset.path)));
    if (action === 'open' && single) single.querySelector('.folder, a[href^="downloadAction.php"]')?.click();
    if (action === 'rename' && single) single.querySelector('.rename-btn').click();
    if (action === 'inspect' && single) showInfo(single);
    if (['copy','move','delete'].includes(action) && list.length) openOperation(action,itemsFrom(list));
    if (['cut','stash'].includes(action) && list.length) {
        if (list.length <= batchLimit) fileClipboard = {action:action === 'cut' ? 'move' : 'copy',items:itemsFrom(list),source:current.dataset.path};
        else report(FilmBaz.t("حافظهٔ عملیات حداکثر هشت مورد دارد."));
    }
    if (action === 'clear-clipboard') fileClipboard = null;
    if (action === 'paste' && fileClipboard) openOperation(fileClipboard.action,fileClipboard.items,true);
    if (action === 'paths' && list.length) copyText(list.map(row => row.dataset.path).join('\n'));
    if (action === 'library' && list.length) {
        openLibrary(list);
    }
    if (action === 'links') {
        const links = list.filter(row => row.dataset.link).map(row => `${row.dataset.name}\t${publicLink(row.dataset.link)}`);
        if (links.length) copyText(links.join('\n'));
        else report(FilmBaz.t("برای کپی لینک، دست‌کم یک فایل انتخاب کنید."));
    }
    refreshSelection();
}

function openLibrary(list) {
    const url = new URL('library.php', location.href);
    url.searchParams.set('path', current.dataset.path);
    list.forEach(row => url.searchParams.append('selected[]', row.dataset.path));
    if (url.href.length <= 8000) location.assign(url);
    else report(FilmBaz.t("برای انتقال به ابزارهای رسانه تعداد کمتری انتخاب کنید."));
}

function recordFolderVisit() {
    const token = document.querySelector('meta[name=csrf-token]')?.content;
    return token ? fetch('mediaAction.php?action=folders',bookmarkOptions('visit',current.dataset.path)).catch(() => {}) : Promise.resolve();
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
    if (control.matches('.fm-row-cut')) {
        fileClipboard = {action:'move',items:itemsFrom([control.closest('tr')]),source:current.dataset.path};
        refreshSelection();
    }
    if (control.matches('.fm-row-library')) openLibrary([control.closest('tr')]);
});

let activeRowMenu;

function closeRowMenu(restore = true) {
    if (!activeRowMenu) return;
    const {details,panel,trigger} = activeRowMenu;
    activeRowMenu = null;
    if (panel.hasAttribute('popover')) panel.hidePopover();
    details.open = false;
    if (restore) trigger.focus({preventScroll:true});
}

function openRowMenu(details, point = null) {
    if (!details || view.getAttribute('aria-busy') === 'true') return;
    if (activeRowMenu?.details === details) { closeRowMenu(); return; }
    closeRowMenu(false);
    const trigger = details.querySelector('summary');
    const panel = details.querySelector('.fm-row-menu');
    details.open = true;
    activeRowMenu = {details,panel,trigger};
    if (typeof panel.showPopover === 'function') {
        panel.setAttribute('popover','manual');
        panel.showPopover();
        panel.style.removeProperty('left');
        panel.style.removeProperty('top');
        if (!matchMedia('(pointer: coarse), (max-width: 27rem)').matches) {
            const bounds = trigger.getBoundingClientRect();
            const width = document.documentElement.clientWidth;
            const height = document.documentElement.clientHeight;
            const rtl = document.documentElement.dir === 'rtl';
            const x = point?.clientX ?? (rtl ? bounds.left : bounds.right - panel.offsetWidth);
            const below = point?.clientY ?? bounds.bottom;
            const y = below + panel.offsetHeight + 8 > height && !point ? bounds.top - panel.offsetHeight : below;
            panel.style.left = Math.max(8,Math.min(x,width - panel.offsetWidth - 8)) + 'px';
            panel.style.top = Math.max(8,Math.min(y,height - panel.offsetHeight - 8)) + 'px';
        }
    }
    panel.querySelector('button,a')?.focus({preventScroll:true});
}

view.addEventListener('click', event => {
    const trigger = event.target.closest('.item-menu > summary');
    if (!trigger) return;
    event.preventDefault();
    openRowMenu(trigger.parentElement);
});
view.addEventListener('contextmenu', event => {
    const details = event.target.closest('tr[data-path]')?.querySelector('.item-menu');
    if (!details || event.shiftKey) return;
    event.preventDefault();
    openRowMenu(details,event);
});
document.addEventListener('click', event => {
    if (!activeRowMenu || event.target.closest('.item-menu > summary')) return;
    const inside = activeRowMenu.panel.contains(event.target);
    if (!inside || event.target.closest('button,a')) closeRowMenu(inside && !dialog.open && !modal.open);
});
window.addEventListener('resize', () => closeRowMenu(false));

const inspector = document.getElementById('fm-inspector');
const inspectorClose = document.getElementById('fm-inspector-close');
const inspectWide = matchMedia('(min-width: 85rem)');
let inspectionRequest;
let inspectorOpener;

function closeInspector(restore = true) {
    inspectionRequest?.abort();
    if (inspector.hidden) return;
    inspector.hidden = true;
    if (restore && inspectorOpener?.isConnected) inspectorOpener.focus();
}

inspectorClose.addEventListener('click', () => closeInspector());
inspectWide.addEventListener('change', () => closeInspector(false));

async function showInfo(row) {
    if (dialog.open) return;
    inspectionRequest?.abort();
    inspectionRequest = new AbortController();
    const {signal} = inspectionRequest;
    const opener = document.activeElement;
    inspectorOpener = row.querySelector('summary')?.contains(opener) || opener.closest('.item-menu')
        ? row.querySelector('summary') : opener;
    operation = null;
    const wide = inspectWide.matches;
    mobileInspection = !wide;
    const content = wide ? document.getElementById('fm-inspector-content') : operationContent;
    content.replaceChildren();
    const name = node('h3','',content);
    node('bdi',row.dataset.name,name);
    const facts = node('dl','',content);
    facts.className = 'fm-information';
    const fact = (label,value) => {
        node('dt',FilmBaz.t(label),facts);
        const data = node('dd','',facts);
        if (value) node('bdi',value,data);
        return data;
    };
    pathLabel(fact("مسیر پوشه"),row.dataset.path);
    fact("نوع",FilmBaz.t(row.dataset.folder === '1' ? "پوشه" : "فایل"));
    fact("حجم",row.dataset.folder === '1' ? FilmBaz.t("fm.folderUnknown") : FilmBaz.t("فایل · {p0} بایت",{p0:FilmBaz.number(BigInt(row.dataset.size))}));
    fact("آخرین تغییر",row.dataset.modified);
    const info = node('span',FilmBaz.t("در حال بررسی رزرو…"),fact("fm.reserved"));
    info.setAttribute('role','status');
    if (wide) {
        inspector.hidden = false;
        inspectorClose.focus();
    } else {
        document.getElementById('operation-title').textContent = FilmBaz.t("مشخصات");
        confirmButton.hidden = true;
        operationStatus.textContent = '';
        dialog.showModal();
    }
    const url = new URL(location.pathname,location.origin);
    url.search = new URLSearchParams({view:'info',item:row.dataset.path}).toString();
    try {
        const data = await json(url,{signal});
        if (signal.aborted) return;
        info.textContent = FilmBaz.t(data.reserved ? "رزرو مشاهده شد" : "رزرو تأیید نشد");
        if (data.extension) fact("پسوند",data.extension);
        if (data.job) fact("fm.job",FilmBaz.t(data.job));
        if (data.link) {
            const link = node('a',FilmBaz.t("بازکردن لینک عمومی"),content);
            link.href = publicLink(data.link);
            link.target = '_blank';
            link.rel = 'noopener noreferrer';
            const actions = node('div','',content);
            actions.className = 'fm-controls';
            button(FilmBaz.t("کپی لینک"),actions,() => copyText(publicLink(data.link)));
            button(FilmBaz.t("کپی مسیر"),actions,() => copyText(row.dataset.path));
        } else if (data.folder) {
            const open = button(FilmBaz.t("fm.openFolder"),content,() => {
                if (dialog.open) dialog.close();
                navigate(new URL('?' + new URLSearchParams({path:data.path}),location.href),'push');
            });
            open.className = 'fm-button';
        }
    } catch (error) { if (!signal.aborted) info.textContent = error.message; }
}

document.addEventListener('keydown', event => {
    if (event.defaultPrevented || dialog.open || modal.open || folderDrawer.open) return;
    if (activeRowMenu && event.key === 'Escape') {
        event.preventDefault();
        closeRowMenu();
        return;
    }
    if (activeRowMenu?.panel.contains(event.target) && ['ArrowDown','ArrowUp','Home','End'].includes(event.key)) {
        const controls = [...activeRowMenu.panel.querySelectorAll('button,a')];
        const position = controls.indexOf(event.target);
        const next = {Home:0,End:controls.length - 1,ArrowDown:(position + 1) % controls.length,
            ArrowUp:(position + controls.length - 1) % controls.length}[event.key];
        event.preventDefault();
        controls[next]?.focus();
        return;
    }
    if (event.key === 'ContextMenu' || (event.shiftKey && event.key === 'F10')) {
        const row = event.target.closest('tr[data-path]');
        if (row && view.contains(row)) {
            event.preventDefault();
            openRowMenu(row.querySelector('.item-menu'));
        }
        return;
    }
    if (event.defaultPrevented || event.target.closest('input:not([type=checkbox]),textarea,select,[contenteditable]')
        || !event.target.closest('.fm-workbench') || window.getSelection()?.toString()
        || (event.key === 'Enter' && event.target.closest('a,button,input,summary'))) return;
    const shortcuts = {a:'all',c:'stash',x:'cut',v:'paste'};
    const action = event.ctrlKey || event.metaKey ? shortcuts[event.key.toLowerCase()] : {F2:'rename',Delete:'delete',Escape:'clear',Enter:'open'}[event.key];
    if (action) { event.preventDefault(); command(action); }
});
refreshSelection();
