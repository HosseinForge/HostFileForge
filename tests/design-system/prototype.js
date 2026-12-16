'use strict';

const root = document.documentElement;
const shell = document.querySelector('#shell');
const modal = document.querySelector('#modal');
const announcement = document.querySelector('#announcement');
const preferences = window.hffPreferences;
const t = (en, fa) => root.lang === 'fa' ? fa : en;
const integer = value => new Intl.NumberFormat(t('en', 'fa')).format(value);
const escapeText = value => String(value).replace(/[&<>"']/g, char => ({
    '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
})[char]);
const tech = (value, dir = 'ltr') => '<bdi dir="' + dir + '">' + escapeText(value) + '</bdi>';
const icons = {
    forge: '<path d="M4 20V4h16v6h-6v10M4 11h10M9 4v16"/>',
    overview: '<rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/>',
    folder: '<path d="M3 7a2 2 0 0 1 2-2h5l2 2h7a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2Z"/>',
    file: '<path d="M6 3h7l5 5v13H6zM13 3v6h5M9 13h6m-6 4h6"/>',
    down: '<path d="M12 3v12m-5-5 5 5 5-5M4 16v4h16v-4"/>',
    up: '<path d="M12 16V4m-5 5 5-5 5 5M4 16v4h16v-4"/>',
    queue: '<path d="M9 6h12M9 12h12M9 18h12M3 6h1m-1 6h1m-1 6h1"/>',
    trash: '<path d="M4 6h16M9 6V3h6v3m3 0-1 15H7L6 6m4 4v7m4-7v7"/>',
    media: '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="m10 9 5 3-5 3Z"/>',
    chart: '<path d="M4 3v17h16m-12-5 4-5 3 2 5-7"/>',
    shield: '<path d="m12 3 8 3v5c0 5-3 8-8 10-5-2-8-5-8-10V6zm-4 9 3 3 5-6"/>',
    settings: '<path d="M4 6h16M4 12h16M4 18h16M8 3v6m8 0v6m-6 0v6"/>',
    menu: '<path d="M4 6h16M4 12h16M4 18h16"/>',
    next: '<path d="m9 6 6 6-6 6"/>',
    dots: '<circle cx="5" cy="12" r="1"/><circle cx="12" cy="12" r="1"/><circle cx="19" cy="12" r="1"/>',
    star: '<path d="m12 3 2.7 5.5 6.1.9-4.4 4.3 1 6.1-5.4-2.9-5.4 2.9 1-6.1L3.2 9.4l6.1-.9Z"/>',
    plus: '<path d="M12 5v14M5 12h14"/>',
    close: '<path d="m6 6 12 12M18 6 6 18"/>',
    activity: '<path d="M3 12h4l3-7 4 14 3-7h4"/>',
    split: '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="M9 4v16"/>',
};
const icon = name => '<svg class="icon' + (name === 'next' ? ' directional' : '') + '" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.65" stroke-linecap="round" stroke-linejoin="round">' + icons[name] + '</svg>';
const button = (action, label, options = {}) => '<button type="button" class="button ' + (options.class || '') +
    '" data-action="' + action + '"' + (options.attributes ? ' ' + options.attributes : '') +
    (options.iconOnly ? ' aria-label="' + escapeText(label) + '"' : '') + '>' +
    (options.icon ? icon(options.icon) : '') + (options.iconOnly ? '' : '<span>' + escapeText(label) + '</span>') + '</button>';
const badge = (label, kind = '') => '<span class="pill ' + kind + '">' + escapeText(label) + '</span>';
const nav = {
    overview: ['overview', 'Overview', 'نمای کلی'],
    files: ['folder', 'File Manager', 'مدیریت فایل'],
    downloads: ['down', 'Downloads', 'دانلودها'],
    uploads: ['up', 'Uploads', 'بارگذاری‌ها'],
    operations: ['queue', 'Operations', 'عملیات'],
    trash: ['trash', 'Trash', 'سطل زباله'],
    library: ['media', 'Media Library', 'کتابخانهٔ رسانه'],
    optimizer: ['chart', 'Hosting Optimizer', 'بهینه‌ساز میزبانی'],
    diagnostics: ['shield', 'Hosting Diagnostics', 'عیب‌یابی میزبانی'],
    settings: ['settings', 'Settings', 'تنظیمات'],
    login: ['shield', 'Sign in', 'ورود'],
    transfer: ['activity', 'Transfer details', 'جزئیات انتقال'],
    inventory: ['queue', 'Directory inventory', 'فهرست‌برداری پوشه'],
    recovery: ['shield', 'Recovery', 'بازیابی'],
    directions: ['split', 'Design directions', 'مسیرهای طراحی'],
    components: ['settings', 'Components', 'اجزا'],
};
const title = page => t(nav[page][1], nav[page][2]);
const anchor = (page, label = title(page), cls = '') => '<a class="' + cls + '" href="#' + page + '">' + escapeText(label) + '</a>';
const route = () => {
    const key = location.hash.slice(1);
    return Object.hasOwn(nav, key) ? key : 'files';
};
const brand = () => '<a class="brand" href="#overview"><span class="brand-mark">' + icon('forge') + '</span><bdi dir="ltr">HostFileForge</bdi></a>';

const files = [
    {id: 1, name: 'Archive', dir: true, parent: 0, bytes: 0, date: '2026-12-14'},
    {id: 2, name: 'Incoming', dir: true, parent: 0, bytes: 0, date: '2026-12-16'},
    {id: 3, name: 'Production', dir: true, parent: 0, bytes: 0, date: '2026-12-15'},
    {id: 4, name: 'گزارش تدوین — edit-notes.pdf', dir: false, parent: 0, bytes: 4243456, date: '2026-12-16'},
    {id: 5, name: 'release-manifest.json', dir: false, parent: 0, bytes: 14933, date: '2026-12-14'},
    {id: 6, name: 'scene-04-preview.mp4', dir: false, parent: 0, bytes: 22413312, date: '2026-12-15'},
    {id: 7, name: 'subtitles.fa.srt', dir: false, parent: 0, bytes: 50303, date: '2026-12-13'},
    {id: 8, name: 'بایگانی — production-reference_with_a_very_long_filename_final_2026-12-16.txt', dir: false, parent: 0, bytes: 8040, date: '2026-12-16'},
    {id: 9, name: 'daily-snapshot.sha256', dir: false, parent: 1, bytes: 152, date: '2026-12-14'},
    {id: 10, name: 'Take-01.mov', dir: false, parent: 2, bytes: 12209356, date: '2026-12-16'},
];
let nextFile = 11;
let folder = 0;
let selected = new Set([3]);
const favorites = new Set([3]);
const trashed = [];
let sort = 'name';
let descending = false;
let filter = 'all';
let query = '';
let pageNumber = 0;
let collapsed = false;
let mobileOpen = false;
let focusedBeforeDialog;
let toastTimer;
let transferState = 'running';
let inventoryStep = 0;
let conflict = {policy: 'abort', preview: 'fresh', replace: false, kind: 'copy'};
let queued = false;
const pageSize = 7;

function bytes(value) {
    if (value >= 1048576) return new Intl.NumberFormat(t('en', 'fa'), {maximumFractionDigits: 1}).format(value / 1048576) + ' MiB';
    if (value >= 1024) return new Intl.NumberFormat(t('en', 'fa'), {maximumFractionDigits: 1}).format(value / 1024) + ' KiB';
    return integer(value) + ' B';
}

function announce(message) {
    announcement.textContent = message;
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => { announcement.textContent = ''; }, 4500);
}

function picker(label, id, items, value, compact = false) {
    return '<label class="field"><span class="' + (compact ? 'sr-only' : '') + '">' + escapeText(label) + '</span><select id="' +
        id + '" class="control">' + items.map(([key, text]) => '<option value="' + key + '"' + (key === value ? ' selected' : '') +
            '>' + escapeText(text) + '</option>').join('') + '</select></label>';
}

function controls() {
    return picker(t('Theme', 'پوسته'), 'theme', [['system', t('System', 'سیستم')], ['light', t('Light', 'روشن')], ['dark', t('Dark', 'تیره')]], root.dataset.theme, true) +
        picker(t('Language', 'زبان'), 'locale', [['en', 'English'], ['fa', 'فارسی']], root.lang, true);
}

function railGroup(label, keys, page) {
    return '<div class="nav-group"><p class="nav-label">' + label + '</p>' + keys.map(key =>
        '<a class="nav-link" href="#' + key + '"' + (key === page ? ' aria-current="page"' : '') + ' title="' +
        escapeText(title(key)) + '">' + icon(nav[key][0]) + '<span class="nav-text">' + title(key) + '</span></a>').join('') + '</div>';
}

function heading(page, description, actions = '', path = '') {
    return '<nav class="crumbs" aria-label="' + t('Breadcrumb', 'مسیر ناوبری') + '">' +
        (page === 'overview' ? '<span aria-current="page">' + title(page) + '</span>' : anchor('overview') +
        icon('next') + '<span aria-current="page">' + title(page) + '</span>') + path + '</nav>' +
        '<header class="page-lead"><div><h1>' + title(page) + '</h1><p class="muted">' + description +
        '</p></div>' + (actions ? '<div class="group">' + actions + '</div>' : '') + '</header>';
}

function render(focusHeading = false) {
    const page = route();
    shell.dataset.page = page;
    document.title = title(page) + ' · HostFileForge';
    document.querySelector('#skip').textContent = t('Skip to content', 'رفتن به محتوا');
    if (page === 'login') {
        shell.innerHTML = loginPage();
    } else {
        shell.innerHTML = '<div class="shell' + (collapsed ? ' collapsed' : '') + (mobileOpen ? ' menu-open' : '') + '">' +
            '<aside class="rail" id="site-rail"><div class="group spread">' + brand() +
            button('mobile', t('Close navigation', 'بستن ناوبری'), {class: 'mobile-close icon-button', icon: 'close', iconOnly: true}) +
            '</div><nav aria-label="' + t('Main navigation', 'ناوبری اصلی') + '">' +
            railGroup(t('Workspace', 'فضای کار'), ['overview', 'files', 'downloads', 'uploads', 'operations', 'trash', 'library'], page) +
            railGroup(t('Hosting', 'میزبانی'), ['optimizer', 'diagnostics', 'settings'], page) +
            '</nav>' + button('collapse', t(collapsed ? 'Expand sidebar' : 'Collapse sidebar', collapsed ? 'بازکردن نوار کناری' : 'جمع‌کردن نوار کناری'),
                {class: 'collapse-button', icon: 'split', iconOnly: true, attributes: 'aria-controls="site-rail" aria-expanded="' + !collapsed + '"'}) +
            '</aside><div class="stage"><header class="topbar"><div class="group">' +
            button('mobile', t('Open navigation', 'بازکردن ناوبری'), {class: 'mobile-toggle icon-button', icon: 'menu', iconOnly: true,
                attributes: 'aria-controls="site-rail" aria-expanded="' + mobileOpen + '"'}) + brand() +
            '<div class="top-context">' + icon('activity') + '<span>' + t('Operations workspace', 'فضای عملیات') +
            '</span></div></div><div class="group">' + controls() +
            '<a class="button active-jobs" href="#operations">' + icon('queue') + '<span class="active-jobs-label">' +
            t('Active operations', 'عملیات فعال') + '</span><span>' + integer(queued ? 2 : 1) + '</span></a>' +
            button('notifications', t('Notifications', 'اعلان‌ها'), {class: 'icon-button', icon: 'activity', iconOnly: true}) +
            '</div></header><main class="content" id="content" tabindex="-1">' + views[page]() +
            '</main><footer class="footer group spread"><span>' + t('Design prototype · Synthetic data', 'نمونهٔ طراحی · داده‌های مصنوعی') +
            '</span><div class="group">' + anchor('login') + anchor('directions') + anchor('components') + '</div></footer></div></div>';
    }
    if (page === 'files') refreshFiles();
    if (focusHeading) document.querySelector('#content').focus({preventScroll: true});
}

function loginPage() {
    return '<div class="login-layout"><aside class="login-aside">' + brand() + '<div><h2 class="login-title">' +
        t('Hosting operations in one workspace', 'عملیات میزبانی در یک فضای کار') + '</h2><p>' +
        t('Manage files, inspect transfers and review changes before they run.', 'فایل‌ها را مدیریت کنید، انتقال‌ها را بررسی کنید و تغییرات را پیش از اجرا بازبینی کنید.') +
        '</p></div></aside><main id="content" class="login-main" tabindex="-1"><div class="group">' + controls() +
        '</div><section class="panel panel-pad stack login-form"><h1>' + title('login') + '</h1><p class="muted">' +
        t('Open the demo workspace or preview a sign-in error.', 'فضای کار نمایشی را باز کنید یا نمونهٔ خطای ورود را ببینید.') +
        '</p><label class="field"><span>' + t('Example username', 'نام کاربری نمونه') +
        '</span><input class="control" value="demo" readonly dir="ltr"></label><label class="field"><span>' +
        t('Example password', 'رمز عبور نمونه') + '</span><input class="control" type="password" value="example" readonly></label>' +
        '<p id="signin-error" class="notice danger" role="status" hidden></p>' +
        anchor('overview', t('Continue to demo', 'ورود به محیط نمایشی'), 'button primary') +
        button('signin-error', t('Preview sign-in error', 'نمایش نمونهٔ خطای ورود'), {class: 'quiet'}) + '</section></main></div>';
}

function rowsForView() {
    return files.filter(file => file.parent === folder && file.name.toLocaleLowerCase().includes(query.toLocaleLowerCase()) &&
        (filter === 'all' || (filter === 'favorites' ? favorites.has(file.id) : filter === 'folders' ? file.dir : !file.dir))).sort((a, b) => {
        if (sort === 'name' && a.dir !== b.dir) return Number(b.dir) - Number(a.dir);
        const order = sort === 'bytes' ? a.bytes - b.bytes : a[sort].localeCompare(b[sort], root.lang, {numeric: true});
        return descending ? -order : order;
    });
}

function fileRow(file) {
    const typeLabel = file.dir ? t('Folder', 'پوشه') : t('File', 'فایل');
    const size = file.dir ? '—' : tech(bytes(file.bytes));
    return '<tr class="' + (selected.has(file.id) ? 'selected' : '') + '"><td><label class="row-check"><span class="sr-only">' +
        t('Select', 'انتخاب') + ' ' + escapeText(file.name) + '</span><input type="checkbox" data-select="' + file.id + '"' +
        (selected.has(file.id) ? ' checked' : '') + '></label></td><td><div class="file-name">' + icon(file.dir ? 'folder' : 'file') +
        '<button type="button" class="file-name" data-action="' + (file.dir ? 'open-folder' : 'details') + '" data-id="' + file.id +
        '" title="' + escapeText(file.name) + '">' + tech(file.name, 'auto') + '</button></div><span class="table-meta-mobile">' +
        typeLabel + (file.dir ? '' : ' · ' + size) + '</span></td><td class="size">' + size + '</td><td class="modified small">' +
        tech(file.date) + '</td><td>' + button('file-menu', t('Actions for ', 'عملیات برای ') + file.name,
            {class: 'table-action icon-button quiet', icon: 'dots', iconOnly: true, attributes: 'data-id="' + file.id + '" aria-haspopup="dialog"'}) +
        '</td></tr>';
}

function column(key, label, cls = '') {
    const sorting = key === sort ? ' aria-sort="' + (descending ? 'descending' : 'ascending') + '"' : '';
    return '<th scope="col" class="' + cls + '"' + sorting + '>' + button('sort', label + (key === sort ? (descending ? ' ↓' : ' ↑') : ''),
        {class: 'quiet', attributes: 'data-key="' + key + '"'}) + '</th>';
}

function fileDetails() {
    const file = selected.size === 1 ? files.find(item => selected.has(item.id)) : null;
    if (!file) return '<h2>' + t('Selection', 'انتخاب') + '</h2><p class="muted">' +
        (selected.size ? integer(selected.size) + ' ' + t('items selected.', 'مورد انتخاب شده است.') : t('Select a file or folder to see details.', 'برای دیدن جزئیات، فایل یا پوشه‌ای را انتخاب کنید.')) + '</p>';
    return '<h2>' + t('Selection', 'انتخاب') + '</h2><p class="group inspector-name">' + icon(file.dir ? 'folder' : 'file') +
        '<strong>' + tech(file.name, 'auto') + '</strong></p><dl class="definition"><dt>' + t('Type', 'نوع') + '</dt><dd>' +
        (file.dir ? t('Folder', 'پوشه') : t('File', 'فایل')) + '</dd><dt>' + t('Modified', 'ویرایش') + '</dt><dd>' + tech(file.date) +
        '</dd><dt>' + t('Location', 'مکان') + '</dt><dd>' + tech(pathFor(file.parent)) + '</dd></dl>' +
        button('favorite', favorites.has(file.id) ? t('Remove favorite', 'حذف از علاقه‌مندی‌ها') : t('Add favorite', 'افزودن به علاقه‌مندی‌ها'),
            {class: 'quiet', icon: 'star', attributes: 'data-id="' + file.id + '"'});
}

function pathFor(id) {
    const file = files.find(item => item.id === id);
    return file ? pathFor(file.parent) + file.name + '/' : '/workspace/';
}

function filePage() {
    const current = files.find(item => item.id === folder);
    return heading('files', t('Browse folders, manage selections and queue file operations.', 'پوشه‌ها را مرور کنید، موارد را انتخاب کنید و عملیات فایل را در صف بگذارید.'),
        anchor('uploads', t('Uploads', 'بارگذاری‌ها'), 'button') + button('new-folder', t('New folder', 'پوشهٔ جدید'), {class: 'primary', icon: 'plus'})) +
        '<div class="workspace"><section class="panel" aria-label="' + t('Files', 'فایل‌ها') + '"><div class="panel-top stack">' +
        '<div class="group">' + button('root-folder', t('Workspace', 'فضای کار'), {class: 'quiet', icon: 'folder'}) +
        (current ? icon('next') + tech(current.name, 'auto') + ' ' + button('parent-folder', t('Parent folder', 'پوشهٔ والد'), {class: 'quiet'}) : '') +
        '</div><div class="group">' +
        '<label class="search"><span class="sr-only">' + t('Search files', 'جست‌وجوی فایل‌ها') + '</span><input class="control" id="file-search" type="search" placeholder="' +
        t('Search this folder…', 'جست‌وجو در این پوشه…') + '" value="' + escapeText(query) + '"></label>' +
        picker(t('Filter files', 'فیلتر فایل‌ها'), 'file-filter', [['all', t('All items', 'همهٔ موارد')], ['folders', t('Folders', 'پوشه‌ها')], ['files', t('Files', 'فایل‌ها')], ['favorites', t('Favorites', 'علاقه‌مندی‌ها')]], filter, true) +
        '</div></div><div id="bulk" class="panel-top group"></div><div id="file-rows"></div></section>' +
        '<aside id="inspector" class="panel panel-pad stack inspector" aria-label="' + t('Selection details', 'جزئیات انتخاب') +
        '"></aside></div><section class="panel panel-pad group spread activity" aria-label="' + t('Recent activity', 'فعالیت اخیر') +
        '"><div class="group">' + icon('activity') + '<div><h2>' + t('Recent activity', 'فعالیت اخیر') + '</h2><p class="small muted">' +
        (queued ? t('Directory operation queued for this demo.', 'عملیات پوشه برای این نمونه در صف قرار گرفت.') :
            t('Directory inventory in progress', 'فهرست‌برداری پوشه در حال انجام است')) + '</p></div></div>' +
        anchor('inventory', t('View inventory', 'مشاهدهٔ فهرست‌برداری'), 'button') + '</section>';
}

function refreshFiles() {
    const results = rowsForView();
    const visible = results.slice(pageNumber * pageSize, (pageNumber + 1) * pageSize);
    document.querySelector('#bulk').innerHTML = '<span class="small muted">' + integer(selected.size) + ' ' + t('selected', 'انتخاب‌شده') + '</span>' +
        [['copy', t('Copy', 'کپی')], ['move', t('Move', 'انتقال')], ['trash', t('Move to Trash', 'انتقال به سطل زباله')]].map(([action, label]) =>
            button(action, label, {class: 'quiet', attributes: selected.size ? '' : 'disabled'})).join('');
    document.querySelector('#file-rows').innerHTML = '<div class="table-wrap"><table class="file-table"><caption class="sr-only">' +
        t('Files in current folder', 'فایل‌های پوشهٔ فعلی') + '</caption><thead><tr><th scope="col"><label class="row-check"><span class="sr-only">' +
        t('Select all files on this page', 'انتخاب همهٔ فایل‌های این صفحه') + '</span><input type="checkbox" id="select-page"' +
        (visible.length && visible.every(item => selected.has(item.id)) ? ' checked' : '') + (visible.length ? '' : ' disabled') +
        '></label></th>' + column('name', t('Name', 'نام')) + column('bytes', t('Size', 'حجم'), 'size') +
        column('date', t('Modified', 'ویرایش'), 'modified') + '<th scope="col"><span class="sr-only">' + t('Actions', 'عملیات') +
        '</span></th></tr></thead><tbody>' + (visible.length ? visible.map(fileRow).join('') :
            '<tr><td class="empty" colspan="5">' + t('No files match this view.', 'فایلی مطابق این نما پیدا نشد.') + '</td></tr>') +
        '</tbody></table></div><div class="panel-foot group spread"><p class="small muted">' +
        (results.length ? integer(pageNumber * pageSize + 1) + '–' + integer(pageNumber * pageSize + visible.length) + ' / ' : '') +
        integer(results.length) + ' ' + t('items', 'مورد') + '</p><div class="group">' +
        button('previous', t('Previous', 'قبلی'), {attributes: pageNumber ? '' : 'disabled'}) +
        button('next-page', t('Next', 'بعدی'), {attributes: (pageNumber + 1) * pageSize < results.length ? '' : 'disabled'}) + '</div></div>';
    document.querySelector('#inspector').innerHTML = fileDetails();
    const count = visible.filter(item => selected.has(item.id)).length;
    document.querySelector('#select-page').indeterminate = count > 0 && count < visible.length;
}

const panel = content => '<section class="panel panel-pad stack">' + content + '</section>';
const notice = (content, kind = '') => '<div class="notice ' + kind + '">' + content + '</div>';
const dl = pairs => '<dl class="definition">' + pairs.map(([key, value]) => '<dt>' + key + '</dt><dd>' + value + '</dd>').join('') + '</dl>';
const progress = (label, value, max) => '<label class="stack"><span class="group spread"><strong>' + label +
    '</strong><span>' + integer(value) + ' / ' + integer(max) + '</span></span><progress class="progress" value="' + value + '" max="' + max + '"></progress></label>';

function overview() {
    return heading('overview', t('See what is running and what needs your attention.', 'کارهای در حال اجرا و موارد نیازمند رسیدگی را ببینید.'),
        anchor('files', t('Open File Manager', 'بازکردن مدیریت فایل'), 'button primary')) + '<div class="grid">' +
        panel('<h2>' + t('Content transfer', 'انتقال محتوا') + '</h2><p class="metric">' + integer(1) + '</p><p class="muted">' +
            t('Remote download with a saved checkpoint', 'دانلود راه دور با نقطهٔ بازیابی ذخیره‌شده') + '</p>' + anchor('transfer', title('transfer'), 'button')) +
        panel('<h2>' + t('Directory operations', 'عملیات پوشه') + '</h2><p class="metric">' + integer(queued ? 2 : 1) + '</p><p class="muted">' +
            t('Move inventory on the same volume', 'فهرست‌برداری انتقال روی همان Volume') + '</p>' + anchor('inventory', title('inventory'), 'button')) +
        panel('<h2>' + t('Needs attention', 'نیازمند رسیدگی') + '</h2><p class="metric">' + integer(1) + '</p><p class="muted">' +
            t('Partial merge awaiting recovery review', 'ادغام ناقص در انتظار بررسی برای بازیابی') + '</p>' + anchor('recovery', title('recovery'), 'button danger')) +
        '</div><div class="activity">' + panel('<h2>' + t('Environment', 'محیط اجرا') + '</h2><div class="group spread">' +
            badge(t('Standard PHP', 'PHP استاندارد'), 'success') + anchor('diagnostics', title('diagnostics'), 'button quiet') + '</div>') + '</div>';
}

function transfer() {
    const state = {
        running: [t('Transferring', 'در حال انتقال'), ''],
        paused: [t('Paused at checkpoint', 'توقف در نقطهٔ بازیابی'), 'warning'],
        cancelled: [t('Canceled · partial data retained', 'لغوشده · دادهٔ ناقص باقی است'), 'warning'],
    }[transferState];
    return heading('transfer', t('Progress from a synthetic remote download snapshot.', 'پیشرفت بر اساس وضعیت مصنوعی یک دانلود راه دور.')) +
        '<div class="grid">' + panel('<div class="group spread"><h2>' + tech('scene-04-preview.mp4') + '</h2>' +
            badge(state[0], state[1]) + '</div>' + progress(t('Transferred MiB', 'انتقال‌یافته بر حسب MiB'), 14, 24) +
            dl([[t('Committed bytes', 'بایت ثبت‌شده'), tech(bytes(14680064))], [t('Verified bytes', 'بایت راستی‌آزمایی‌شده'), tech(bytes(12582912))],
                [t('Last sampled rate', 'آخرین نرخ نمونه'), transferState === 'running' ? tech('2 MiB/s') : '—'],
                [t('Estimated remaining', 'زمان تقریبی باقی‌مانده'), transferState === 'running' ? integer(5) + ' ' + t('sec', 'ثانیه') : '—']]) +
            '<div class="group">' +
            (transferState === 'running' ? button('pause', t('Pause', 'توقف موقت')) : button('resume', transferState === 'paused' ? t('Resume', 'ادامه') : t('Retry', 'تلاش دوباره'))) +
            button('cancel-transfer', t('Cancel transfer', 'لغو انتقال'), {class: 'danger', attributes: transferState === 'cancelled' ? 'disabled' : ''}) + '</div>') +
        panel('<h2>' + t('Checkpoint', 'نقطهٔ بازیابی') + '</h2>' +
            dl([[t('Job ID', 'شناسهٔ کار'), tech('DL-DEMO-0142')], [t('Committed offset', 'آفست ثبت‌شده'), tech('14680064')]]) +
            '<p class="muted">' + t('Final verification follows transfer completion. A changed source validator requires a fresh decision.', 'راستی‌آزمایی نهایی پس از انتقال انجام می‌شود. تغییر اعتبارسنج مبدأ نیازمند تصمیم تازه است.') +
            '</p>') + '</div>';
}

function inventory() {
    const stages = [t('Inventory', 'فهرست‌برداری'), t('Validation', 'اعتبارسنجی'), t('Publication', 'انتشار'), t('Published', 'منتشرشده')];
    const counts = [2048, 4096, 4096, 4096];
    return heading('inventory', t('Same-volume move · Metadata operation', 'انتقال روی همان Volume · عملیات فراداده')) + '<div class="grid">' +
        panel('<div class="group spread"><h2>' + tech('Production') + '</h2>' + badge(stages[inventoryStep], inventoryStep === 3 ? 'success' : '') + '</div>' +
            progress(t('Entries inspected · fixture total', 'مدخل‌های بررسی‌شده · کل نمونه'), counts[inventoryStep], 4096) +
            '<ol class="timeline">' + stages.map((stage, index) => '<li' + (index === inventoryStep ? ' aria-current="step"' : '') + '>' +
                (index === inventoryStep ? '<strong>' + stage + '</strong>' : stage) + '</li>').join('') + '</ol>' +
            button('inventory-step', t('Advance demo checkpoint', 'پیشروی نقطهٔ بازیابی نمونه'), {attributes: inventoryStep === 3 ? 'disabled' : ''})) +
        panel('<h2>' + t('Move accounting', 'حساب عملیات انتقال') + '</h2>' + dl([
            [t('Checkpoint entries', 'مدخل‌های نقطهٔ بازیابی'), integer(counts[inventoryStep])],
            [t('Metadata-only moved bytes', 'حجم جابه‌جایی فراداده‌ای'), inventoryStep === 3 ? tech(bytes(41943040)) : '—'],
            [t('Content copied', 'محتوای کپی‌شده'), tech(bytes(0))],
            [t('Configured entry limit', 'سقف مدخل تنظیم‌شده'), integer(200000)],
            [t('Entries per slice', 'مدخل در هر برش'), integer(2048)],
            [t('Depth limit', 'سقف عمق'), integer(32)],
        ]) + '<p class="muted">' + t('A percentage is shown here because this fixture has a known total. Use counts and elapsed time when the total is unknown.', 'درصد فقط به دلیل مشخص بودن اندازهٔ این نمونه نمایش داده می‌شود. اگر کل معلوم نیست، تعداد و زمان سپری‌شده را نمایش دهید.') + '</p>') + '</div>';
}

function diagnostics() {
    const states = [
        ['PASS', t('Writable private storage in sample', 'فضای خصوصی قابل نوشتن در نمونه'), 'success'],
        ['SUPPORTED', t('Standard PHP publication · Web / CLI', 'انتشار PHP استاندارد · وب / CLI'), 'success'],
        ['WARNING', t('Web execution budget is limited', 'بودجهٔ اجرای وب محدود است'), 'warning'],
        ['UNSUPPORTED', t('Strict atomic no-replace · Web', 'انتشار اتمیک بدون بازنویسی · وب'), 'danger'],
        ['UNKNOWN', t('Strict atomic no-replace · CLI capability not resolved', 'انتشار اتمیک بدون بازنویسی · وضعیت CLI نامعلوم'), 'warning'],
        ['NOT TESTED', t('Actual hosting acceptance', 'پذیرش روی میزبانی واقعی'), ''],
        ['SUPPORTED WITH LIMITATIONS', t('Same-volume queued directory move · inventory capped', 'انتقال صفی پوشه در همان Volume · فهرست محدود'), 'warning'],
    ];
    return heading('diagnostics', t('Illustrative results for distinct Web and CLI environments.', 'نتایج نمایشی برای محیط‌های جداگانهٔ وب و CLI.')) +
        panel('<h2>' + t('Capability results', 'نتیجهٔ قابلیت‌ها') + '</h2><div class="scroll-x" tabindex="0" role="region" aria-label="' +
            t('Capability table', 'جدول قابلیت‌ها') + '"><table class="data-table"><thead><tr><th scope="col">' + t('Check', 'بررسی') +
            '</th><th scope="col">' + t('Result', 'نتیجه') + '</th></tr></thead><tbody>' +
            states.map(([state, description, kind]) => '<tr><td>' + description + '</td><td>' + badge(state, kind) + '</td></tr>').join('') +
            '</tbody></table></div>' + notice(t('FFI and native helpers are optional. Strict guarantees depend on the execution context and target filesystem.', 'FFI و ابزار بومی اختیاری‌اند. تضمین سخت‌گیرانه به محیط اجرا و فایل‌سیستم مقصد بستگی دارد.')));
}

function recovery() {
    return heading('recovery', t('Review the last committed checkpoint before deciding how to continue.', 'قبل از تصمیم برای ادامه، آخرین نقطهٔ ثبت‌شده را بررسی کنید.')) +
        '<div class="grid">' + panel('<div class="group spread"><h2>' + tech('OP-DEMO-0084') + '</h2>' +
            badge(t('Recovery required', 'نیازمند بازیابی'), 'danger') + '</div>' +
            notice('<p>' + t('The merge stopped after some files were published. The destination changed before the next write.', 'پس از انتشار بخشی از فایل‌ها، ادغام متوقف شد. مقصد پیش از نوشتن مورد بعدی تغییر کرد.') +
                '</p><p>' + t('Canceling leaves published results in place. A replacement backup and full undo are unavailable.', 'پس از لغو، نتایج منتشرشده باقی می‌مانند. نسخهٔ پشتیبان جایگزینی و بازگردانی کامل در دسترس نیستند.') + '</p>', 'warning') +
            dl([[t('Published', 'منتشرشده'), integer(12)], [t('Pending', 'در انتظار'), integer(6)], [t('Last checkpoint', 'آخرین نقطهٔ بازیابی'), tech('segment-003')]]) +
            '<div class="group">' + button('recovery-preview', t('Review fresh preview', 'بررسی پیش‌نمایش تازه'), {class: 'primary'}) +
            button('cancel-recovery', t('Stop remaining work', 'توقف کار باقی‌مانده'), {class: 'danger'}) + '</div>') +
        panel('<h2>' + t('Before retrying', 'پیش از تلاش دوباره') + '</h2><ol class="timeline"><li>' +
            t('Inspect the published destination.', 'مقصد منتشرشده را بررسی کنید.') + '</li><li>' +
            t('Compare source and destination against a fresh preview.', 'مبدأ و مقصد را با پیش‌نمایش تازه مقایسه کنید.') + '</li><li>' +
            t('Confirm changes to existing files explicitly.', 'تغییر فایل‌های موجود را صریحاً تأیید کنید.') + '</li></ol>') + '</div>';
}

function directions() {
    return heading('directions', t('Three treatments for the same hosting workspace.', 'سه رویکرد برای طراحی یک فضای کار میزبانی.')) +
        '<div class="grid direction-grid"><article class="concept stack"><h2>Professional Operations Console</h2><div class="mini-screen"><span class="mini-rail"></span>' +
        '<ul class="mini-list"><li>Workspace / Archive</li><li>Production · 14 files</li><li>release-manifest.json</li></ul></div><p>' +
        t('A fixed navigation rail gives the file list and its context the most space.', 'ناوبری ثابت بیشترین فضا را به فهرست فایل و جزئیات آن می‌دهد.') + '</p>' +
        anchor('files', t('View selected direction', 'دیدن طرح منتخب'), 'button') + '</article>' +
        '<article class="concept workbench stack"><h2>Storage Workbench</h2><div class="mini-screen mini-split"><div><strong>' +
        t('Source', 'مبدأ') + '</strong><p>Incoming</p><p>scene-04.mov</p></div><div><strong>' + t('Destination', 'مقصد') +
        '</strong><p>Archive</p><p>14 items</p></div></div><p>' + t('Paired panes make comparing destinations easier at larger widths.', 'دو پنل هم‌زمان در عرض‌های بزرگ مقایسهٔ مقصد را آسان‌تر می‌کنند.') +
        '</p></article><article class="concept control-room stack"><h2>Transfer Control Room</h2><div class="mini-screen"><span class="mini-rail"></span><ol class="mini-events">' +
        '<li>' + t('Inventory · 2,048', 'فهرست‌برداری · ۲٬۰۴۸') + '</li><li>' + t('Checkpoint saved', 'نقطهٔ بازیابی ذخیره شد') + '</li><li>' +
        t('Review pending', 'در انتظار بررسی') + '</li></ol></div><p>' +
        t('An event-first layout makes checkpoint history and recovery prominent.', 'چیدمان بر اساس رویداد، تاریخچهٔ نقاط بازیابی و بازیابی عملیات را برجسته می‌کند.') + '</p></article></div>';
}

function components() {
    return heading('components', t('Use these controls and states in future application pages.', 'این کنترل‌ها و وضعیت‌ها در صفحات آیندهٔ برنامه قابل استفاده‌اند.')) +
        '<div class="grid">' + panel('<h2>' + t('Controls', 'کنترل‌ها') + '</h2><div class="group">' +
            button('notifications', t('Primary', 'اصلی'), {class: 'primary'}) +
            button('noop', t('Unavailable', 'غیرقابل دسترس'), {attributes: 'disabled'}) +
            button('cancel-transfer', t('Destructive', 'مخرب'), {class: 'danger'}) + '</div><label class="field"><span>' + t('Search', 'جست‌وجو') +
            '</span><input type="search" class="control"></label>' + picker(t('Select option', 'انتخاب گزینه'), 'sample-select', [['first', t('First', 'اول')]], 'first') +
            '<label class="checkline"><input type="checkbox">' + t('Checkbox', 'کادر انتخاب') + '</label><label class="checkline"><input name="sample-radio" type="radio">' +
            t('Radio choice', 'انتخاب تکی') + '</label><label class="checkline switch"><input type="checkbox" role="switch">' + t('Switch', 'کلید') + '</label>' +
            '<div class="group tabs" role="tablist" aria-label="' + t('Example tabs', 'زبانه‌های نمونه') +
            '"><button class="button quiet" type="button" id="tab-current" role="tab" data-action="tab" aria-controls="panel-current" aria-selected="true">' +
            t('Current', 'جاری') + '</button><button class="button quiet" type="button" id="tab-history" role="tab" data-action="tab" aria-controls="panel-history" aria-selected="false" tabindex="-1">' +
            t('History', 'تاریخچه') + '</button></div><div role="tabpanel" tabindex="0" id="panel-current" aria-labelledby="tab-current">' +
            t('One operation is active.', 'یک عملیات فعال است.') +
            '</div><div role="tabpanel" tabindex="0" id="panel-history" aria-labelledby="tab-history" hidden>' +
            t('The last operation saved a checkpoint.', 'آخرین عملیات یک نقطهٔ بازیابی ذخیره کرد.') + '</div>') +
        panel('<h2>' + t('Status and feedback', 'وضعیت و بازخورد') + '</h2>' + notice(t('A checkpoint was saved.', 'نقطهٔ بازیابی ذخیره شد.'), 'success') +
            notice(t('Review the changed destination.', 'مقصد تغییریافته را بررسی کنید.'), 'danger') +
            progress(t('Progress', 'پیشرفت'), 4, 8) + '<div><div class="skeleton" aria-hidden="true"></div><p class="small muted">' +
            t('Loading details…', 'در حال بارگیری جزئیات…') + '</p></div><p class="empty">' + t('No files match your view.', 'فایلی مطابق نما پیدا نشد.') +
            '</p><button type="button" class="button tooltip" data-tip="' + t('The resume point is a committed byte offset.', 'نقطهٔ ادامه آفست بایت ثبت‌شده است.') +
            '" aria-describedby="tooltip-help">' + t('Checkpoint help', 'راهنمای نقطهٔ بازیابی') + '</button><p class="sr-only" id="tooltip-help">' +
            t('The resume point is a committed byte offset.', 'نقطهٔ ادامه آفست بایت ثبت‌شده است.') + '</p>') + '</div>';
}

function operations() {
    return heading('operations', t('Queued work, checkpoints and operations that need review.', 'کارهای صف‌شده، نقاط بازیابی و عملیات نیازمند بررسی.')) + '<div class="grid">' +
        panel('<h2>' + t('Directory move', 'انتقال پوشه') + '</h2>' + badge(t('Inventory', 'فهرست‌برداری')) + anchor('inventory', title('inventory'), 'button')) +
        panel('<h2>' + t('Remote download', 'دانلود راه دور') + '</h2>' + badge(t('Content transfer', 'انتقال محتوا')) + anchor('transfer', title('transfer'), 'button')) +
        panel('<h2>' + t('Directory merge', 'ادغام پوشه') + '</h2>' + badge(t('Needs recovery', 'نیازمند بازیابی'), 'danger') + anchor('recovery', title('recovery'), 'button')) + '</div>';
}

function simplePage(page, description, body) {
    return heading(page, description) + panel(body);
}

const views = {
    overview, files: filePage, operations, transfer, inventory, diagnostics, recovery, directions, components,
    downloads: () => simplePage('downloads', t('Inspect remote transfers and their saved progress.', 'انتقال‌های راه دور و پیشرفت ثبت‌شده را بررسی کنید.'),
        '<h2>' + tech('scene-04-preview.mp4') + '</h2>' + badge(t('Resume checkpoint available', 'نقطهٔ ادامه در دسترس است')) + anchor('transfer', title('transfer'), 'button primary')),
    uploads: () => simplePage('uploads', t('Inspect browser upload sessions.', 'جلسه‌های بارگذاری مرورگر را بررسی کنید.'),
        '<h2>' + tech('subtitle-pack.zip') + '</h2>' + badge(t('Paused at verified chunk', 'توقف در قطعهٔ تأییدشده'), 'warning') +
        '<p>' + t('Reselect the original file to resume after matching its fingerprint.', 'برای ادامه، فایل اصلی را پس از تطبیق اثرانگشت دوباره انتخاب کنید.') + '</p>' +
        progress(t('Acknowledged chunks', 'قطعه‌های تأییدشده'), 3, 5) +
        button('upload-example', t('Review resume requirements', 'بررسی شرایط ادامه'), {class: 'primary'})),
    trash: () => simplePage('trash', t('Review deleted items and restore to a destination.', 'موارد حذف‌شده را ببینید و به مقصد بازگردانید.'),
        trashed.length ? trashed.map(file => '<div class="group spread">' + tech(file.name, 'auto') +
            button('restore', t('Restore…', 'بازگردانی…'), {attributes: 'data-id="' + file.id + '"'}) + '</div>').join('') :
            '<p class="empty">' + t('Trash is empty. Select a file in File Manager to try the workflow.', 'سطل زباله خالی است. برای آزمودن فرایند، فایلی را در مدیریت فایل انتخاب کنید.') +
            '</p>' + anchor('files', title('files'), 'button')),
    library: () => simplePage('library', t('Review media inventory, batch renames and archive jobs.', 'فهرست رسانه، تغییر نام گروهی و کارهای بایگانی را بررسی کنید.'),
        '<h2>' + t('Archive preview', 'پیش‌نمایش بایگانی') + '</h2><p>' + tech('Production-demo.zip') + '</p>' +
        notice(t('Review the archive limits and directory publication capability before extraction.', 'پیش از استخراج، محدودیت‌های بایگانی و قابلیت انتشار پوشه را بررسی کنید.')) +
        anchor('diagnostics', title('diagnostics'), 'button')),
    optimizer: () => simplePage('optimizer', t('Compare measured hosting options before applying a profile.', 'پیش از اعمال پروفایل، گزینه‌های اندازه‌گیری‌شدهٔ میزبانی را مقایسه کنید.'),
        '<h2>' + t('Hosting recommendation', 'پیشنهاد میزبانی') + '</h2>' +
        badge(t('No benchmark recorded', 'آزمون کارایی ثبت نشده است'), 'warning') +
        '<p>' + t('Keep the active profile until a measured benchmark supports a change.', 'پروفایل فعال را تا زمانی که آزمون، تغییر را تأیید کند حفظ کنید.') + '</p>' +
        anchor('diagnostics', title('diagnostics'), 'button')),
    settings: () => simplePage('settings', t('Preferences for the local prototype.', 'ترجیحات نمونهٔ محلی.'), '<div class="grid">' +
        picker(t('Table density', 'تراکم جدول'), 'density', [['comfortable', t('Comfortable', 'راحت')], ['compact', t('Compact', 'فشرده')]], root.dataset.density) +
        '</div><p>' + t('The top bar controls the language and theme.', 'زبان و پوسته از نوار بالایی تغییر می‌کنند.') + '</p>' +
        anchor('files', t('Inspect table density', 'مشاهدهٔ تراکم جدول'), 'button')),
};

function dialogContent(titleText, body) {
    modal.innerHTML = '<header class="dialog-head group spread"><h2 id="modal-heading" tabindex="-1">' + titleText + '</h2>' +
        button('close', t('Close dialog', 'بستن پنجره'), {class: 'icon-button', icon: 'close', iconOnly: true}) +
        '</header><div class="dialog-body stack">' + body + '</div>';
}

function openDialog(titleText, body) {
    announcement.textContent = '';
    focusedBeforeDialog = document.activeElement;
    dialogContent(titleText, body);
    modal.showModal();
    document.querySelector('#modal-heading').focus();
}

function confirmDialog(titleText, body, action, label) {
    openDialog(titleText, '<p>' + body + '</p><div class="group">' + button('close', t('Go back', 'بازگشت')) +
        button(action, label, {class: 'danger'}) + '</div>');
}

function destination(kind) {
    conflict = {policy: 'abort', preview: 'fresh', replace: false, kind};
    openDialog(kind === 'copy' ? t('Copy to a destination', 'کپی به مقصد') : t('Move to a destination', 'انتقال به مقصد'),
        '<p>' + t('Choose a synthetic target. Production already exists in Archive.', 'مقصد نمایشی را انتخاب کنید. پوشهٔ Production در Archive موجود است.') +
        '</p>' + picker(t('Destination', 'مقصد'), 'destination', [['archive', '/workspace/Archive/'], ['incoming', '/workspace/Incoming/']], 'archive') +
        '<div class="group">' + button('close', t('Cancel', 'لغو')) +
        button('preview-destination', t('Review destination', 'بررسی مقصد'), {class: 'primary'}) + '</div>');
}

const policies = () => [
    ['abort', t('Abort operation', 'انصراف از عملیات')],
    ['merge_skip', t('Merge · skip conflicting files', 'ادغام · عبور از فایل‌های متعارض')],
    ['merge_newer', t('Merge · replace older files', 'ادغام · جایگزینی فایل‌های قدیمی‌تر')],
    ['merge_keep_both', t('Merge · keep both files', 'ادغام · نگهداری هر دو فایل')],
    ['merge_overwrite', t('Merge · overwrite conflicting files', 'ادغام · بازنویسی فایل‌های متعارض')],
];

function canQueueConflict() {
    const writes = ['merge_overwrite', 'merge_newer'].includes(conflict.policy);
    return conflict.preview === 'fresh' && conflict.policy !== 'abort' && (!writes || conflict.replace);
}

function conflictBody() {
    const state = {
        fresh: notice(t('Folder structure is merged. Existing files are replaced only under the selected policy.', 'ساختار پوشه ادغام می‌شود. فایل موجود فقط تحت سیاست انتخابی جایگزین می‌شود.')),
        stale: notice(t('Source or destination changed. Refresh the preview before authorizing the operation.', 'مبدأ یا مقصد تغییر کرده است. پیش از تأیید عملیات، پیش‌نمایش را تازه کنید.'), 'danger'),
        incomplete: notice(t('Inventory exceeds the preview limit. This preview cannot authorize an operation.', 'فهرست از سقف پیش‌نمایش گذشته است. این پیش‌نمایش اجازهٔ اجرا نمی‌دهد.'), 'warning'),
    }[conflict.preview];
    return '<p>' + tech('/workspace/Archive/Production/') + '</p>' + state +
        '<div class="grid">' + picker(t('Conflict policy', 'سیاست تعارض'), 'policy', policies(), conflict.policy) +
        picker(t('Preview scenario', 'سناریوی پیش‌نمایش'), 'preview-scenario', [['fresh', t('Complete', 'کامل')], ['stale', t('Stale', 'منقضی')], ['incomplete', t('Incomplete', 'ناقص')]], conflict.preview) +
        '</div><p class="small muted">' + (conflict.preview === 'fresh' ? t('18 entries · 2 conflicting files · 1 matching folder', '۱۸ مدخل · ۲ فایل متعارض · ۱ پوشهٔ هم‌نام') : t('Affected-file totals unavailable.', 'تعداد فایل‌های تحت تأثیر مشخص نیست.')) +
        '</p><label class="checkline" id="replace-line"><input type="checkbox" id="confirm-replacement"' +
        (conflict.replace ? ' checked' : '') + '>' + t('I confirm replacing affected files without backup.', 'جایگزینی فایل‌های تحت تأثیر بدون پشتیبان را تأیید می‌کنم.') +
        '</label><div class="group">' + button('close', t('Cancel', 'لغو')) +
        button('refresh-preview', t('Refresh preview', 'تازه‌کردن پیش‌نمایش'), {attributes: conflict.preview === 'stale' ? '' : 'disabled'}) +
        button('queue-conflict', t('Queue operation', 'گذاشتن در صف'), {class: 'primary', attributes: 'id="queue-conflict" disabled'}) +
        '</div>';
}

function syncConflict() {
    const writes = ['merge_overwrite', 'merge_newer'].includes(conflict.policy);
    document.querySelector('#replace-line').hidden = !writes;
    document.querySelector('#confirm-replacement').disabled = conflict.preview !== 'fresh';
    document.querySelector('#queue-conflict').disabled = !canQueueConflict();
}

function showConflict(replaceDialog = false) {
    const label = t('Review directory conflict', 'بررسی تعارض پوشه');
    if (replaceDialog) {
        dialogContent(label, conflictBody());
        document.querySelector('#modal-heading').focus();
    } else {
        openDialog(label, conflictBody());
    }
    syncConflict();
}

function changeFolder(id) {
    folder = id;
    query = '';
    filter = 'all';
    pageNumber = 0;
    selected = new Set();
    render(true);
}

function withFocus(selector, refresh = refreshFiles) {
    refresh();
    const target = document.querySelector(selector);
    if (target && !target.disabled) target.focus();
}

function finishDialog(message, rerender = false) {
    modal.close();
    if (rerender) render(true);
    announce(message);
}

const actions = {
    tab(element) {
        for (const tab of element.closest('[role=tablist]').querySelectorAll('[role=tab]')) {
            tab.setAttribute('aria-selected', String(tab === element));
            tab.tabIndex = tab === element ? 0 : -1;
            document.getElementById(tab.getAttribute('aria-controls')).hidden = tab !== element;
        }
        element.focus();
    },
    'signin-error'() {
        const error = document.querySelector('#signin-error');
        error.hidden = false;
        error.textContent = t('Sign-in failed. Check the username and password and try again.', 'ورود انجام نشد. نام کاربری و رمز عبور را بررسی و دوباره تلاش کنید.');
    },
    mobile() {
        mobileOpen = !mobileOpen;
        withFocus(mobileOpen ? '.mobile-close' : '.mobile-toggle', render);
    },
    collapse() {
        collapsed = !collapsed;
        withFocus('.collapse-button', render);
    },
    notifications() {
        openDialog(t('Notifications', 'اعلان‌ها'), '<p>' + t('A directory merge requires recovery review.', 'ادغام پوشه نیازمند بررسی بازیابی است.') +
            '</p>' + anchor('recovery', title('recovery'), 'button'));
    },
    'root-folder'() { changeFolder(0); },
    'parent-folder'() { changeFolder(files.find(item => item.id === folder)?.parent ?? 0); },
    'open-folder'(el) { changeFolder(Number(el.dataset.id)); },
    details(el) {
        const id = Number(el.dataset.id);
        selected = new Set([id]);
        withFocus('[data-action="details"][data-id="' + id + '"]');
    },
    sort(el) {
        const key = el.dataset.key;
        descending = sort === key && !descending;
        sort = key;
        pageNumber = 0;
        withFocus('[data-key="' + key + '"]');
    },
    previous() { pageNumber--; withFocus('[data-action="next-page"]'); },
    'next-page'() { pageNumber++; withFocus('[data-action="previous"]'); },
    'file-menu'(el) {
        const file = files.find(item => item.id === Number(el.dataset.id));
        selected = new Set([file.id]);
        openDialog(t('Item actions', 'عملیات مورد'), '<p>' + tech(file.name, 'auto') + '</p><div class="group">' +
            button('menu-copy', t('Copy…', 'کپی…')) + button('menu-move', t('Move…', 'انتقال…')) +
            button('menu-trash', t('Move to Trash…', 'انتقال به سطل زباله…'), {class: 'danger'}) + '</div>');
    },
    favorite(el) {
        const id = Number(el.dataset.id);
        if (!favorites.delete(id)) favorites.add(id);
        pageNumber = 0;
        withFocus('[data-action="favorite"]');
        announce(t('Favorites updated.', 'علاقه‌مندی‌ها به‌روز شد.'));
    },
    'new-folder'() {
        openDialog(t('New folder', 'پوشهٔ جدید'), '<form id="new-folder-form" class="stack"><label class="field"><span>' +
            t('Folder name', 'نام پوشه') + '</span><input id="new-folder-name" class="control" required maxlength="80"></label>' +
            '<button type="submit" class="button primary">' + t('Create folder', 'ایجاد پوشه') + '</button></form>');
    },
    copy() { destination('copy'); },
    move() { destination('move'); },
    'menu-copy'() { modal.close(); destination('copy'); },
    'menu-move'() { modal.close(); destination('move'); },
    'preview-destination'() {
        if (document.querySelector('#destination').value === 'archive') {
            showConflict(true);
            return;
        }
        dialogContent(t('Review destination', 'بررسی مقصد'), '<p>' + tech('/workspace/Incoming/') + '</p>' +
            notice(t('No conflicts in this synthetic destination.', 'در این مقصد نمایشی تعارضی وجود ندارد.'), 'success') +
            button('queue-clean', t('Queue operation', 'گذاشتن در صف'), {class: 'primary'}));
        document.querySelector('#modal-heading').focus();
    },
    'refresh-preview'() {
        if (conflict.preview !== 'stale') return;
        conflict.preview = 'fresh';
        conflict.replace = false;
        showConflict(true);
    },
    'queue-clean'() {
        queued = true;
        finishDialog(t('Operation queued in the prototype.', 'عملیات در نمونه به صف اضافه شد.'), true);
    },
    'queue-conflict'() {
        if (canQueueConflict()) actions['queue-clean']();
    },
    trash() {
        confirmDialog(t('Move selected items to Trash', 'انتقال موارد انتخابی به سطل زباله'),
            t('Selected items leave this folder. You can review them in Trash.', 'موارد انتخابی از این پوشه خارج می‌شوند و در سطل زباله قابل بررسی‌اند.'),
            'confirm-trash', t('Move to Trash', 'انتقال به سطل زباله'));
    },
    'menu-trash'() { modal.close(); actions.trash(); },
    'confirm-trash'() {
        for (let index = files.length - 1; index >= 0; index--) {
            if (selected.has(files[index].id)) trashed.push(...files.splice(index, 1));
        }
        selected.clear();
        pageNumber = 0;
        finishDialog(t('Selection moved to demo Trash.', 'انتخاب به سطل زبالهٔ نمایشی منتقل شد.'), true);
    },
    restore(el) {
        const id = Number(el.dataset.id);
        openDialog(t('Restore item', 'بازگردانی مورد'), '<p>' + tech(pathFor(trashed.find(file => file.id === id).parent)) +
            '</p><div class="group">' + button('close', t('Cancel', 'لغو')) +
            button('restore-confirm', t('Restore to original folder', 'بازگردانی به پوشهٔ اصلی'), {class: 'primary', attributes: 'data-id="' + id + '"'}) + '</div>');
    },
    'restore-confirm'(el) {
        const index = trashed.findIndex(file => file.id === Number(el.dataset.id));
        if (index < 0) return;
        files.push(...trashed.splice(index, 1));
        finishDialog(t('Item restored.', 'مورد بازگردانی شد.'), true);
    },
    pause() { transferState = 'paused'; withFocus('[data-action="resume"]', render); announce(t('Paused at checkpoint.', 'توقف در نقطهٔ بازیابی.')); },
    resume() { transferState = 'running'; withFocus('[data-action="pause"]', render); announce(t('Transfer resumed.', 'انتقال ادامه یافت.')); },
    'cancel-transfer'() {
        confirmDialog(t('Cancel transfer', 'لغو انتقال'), t('Committed partial data stays at the checkpoint.', 'دادهٔ ناقص ثبت‌شده در نقطهٔ بازیابی باقی می‌ماند.'),
            'confirm-cancel-transfer', t('Cancel remaining transfer', 'لغو ادامهٔ انتقال'));
    },
    'confirm-cancel-transfer'() {
        transferState = 'cancelled';
        finishDialog(t('Remaining transfer canceled.', 'ادامهٔ انتقال لغو شد.'), true);
    },
    'inventory-step'() {
        inventoryStep = Math.min(3, inventoryStep + 1);
        render(inventoryStep === 3);
        if (inventoryStep < 3) document.querySelector('[data-action="inventory-step"]').focus();
        announce(t('Inventory checkpoint updated.', 'نقطهٔ فهرست‌برداری به‌روز شد.'));
    },
    'recovery-preview'() {
        conflict = {policy: 'abort', preview: 'stale', replace: false, kind: 'move'};
        showConflict();
    },
    'cancel-recovery'() {
        confirmDialog(t('Stop remaining work', 'توقف کار باقی‌مانده'), t('Published files stay in place.', 'فایل‌های منتشرشده باقی می‌مانند.'),
            'confirm-cancel-recovery', t('Stop remaining work', 'توقف کار باقی‌مانده'));
    },
    'confirm-cancel-recovery'() { finishDialog(t('Stopped remaining work. Published files remain.', 'کار باقی‌مانده متوقف شد. فایل‌های منتشرشده باقی هستند.')); },
    'upload-example'() {
        openDialog(t('Resume a browser upload', 'ادامهٔ بارگذاری مرورگر'), '<p>' +
            t('The original file must match size and fingerprint. Verified chunks are retained in the session.', 'اندازه و اثرانگشت فایل اصلی باید منطبق باشند. قطعه‌های تأییدشده در جلسه حفظ می‌شوند.') + '</p>');
    },
    close() { modal.close(); },
};

document.addEventListener('click', event => {
    if (event.target.closest('#skip')) {
        event.preventDefault();
        document.querySelector('#content').focus();
        return;
    }
    const element = event.target.closest('[data-action]');
    if (element && Object.hasOwn(actions, element.dataset.action)) actions[element.dataset.action](element);
});

document.addEventListener('change', event => {
    const el = event.target;
    if (Object.hasOwn(preferences.keys, el.id)) {
        preferences.apply(el.id, el.value);
        if (el.id === 'locale') {
            announcement.textContent = '';
            withFocus('#locale', render);
        }
    } else if (el.id === 'file-filter') {
        filter = el.value;
        pageNumber = 0;
        refreshFiles();
    } else if (el.hasAttribute('data-select')) {
        const id = Number(el.dataset.select);
        if (el.checked) selected.add(id);
        else selected.delete(id);
        withFocus('[data-select="' + id + '"]');
    } else if (el.id === 'select-page') {
        const visible = rowsForView().slice(pageNumber * pageSize, (pageNumber + 1) * pageSize);
        visible.forEach(file => el.checked ? selected.add(file.id) : selected.delete(file.id));
        withFocus('#select-page');
    } else if (el.id === 'policy') {
        conflict.policy = el.value;
        conflict.replace = false;
        document.querySelector('#confirm-replacement').checked = false;
        syncConflict();
    } else if (el.id === 'preview-scenario') {
        conflict.preview = el.value;
        conflict.replace = false;
        showConflict(true);
        document.querySelector('#preview-scenario').focus();
    } else if (el.id === 'confirm-replacement') {
        conflict.replace = el.checked;
        syncConflict();
    }
});

document.addEventListener('input', event => {
    if (event.target.id !== 'file-search') return;
    query = event.target.value;
    pageNumber = 0;
    refreshFiles();
});

document.addEventListener('submit', event => {
    event.preventDefault();
    if (event.target.id !== 'new-folder-form') return;
    const input = document.querySelector('#new-folder-name');
    const name = input.value.trim();
    if (!name || name === '.' || name === '..' || /[\\/]/u.test(name) || files.some(file => file.name === name && file.parent === folder)) {
        input.setCustomValidity(t('Choose a unique folder name without a path separator.', 'نام یکتای پوشه را بدون جداکنندهٔ مسیر وارد کنید.'));
        input.reportValidity();
        input.addEventListener('input', () => input.setCustomValidity(''), {once: true});
        return;
    }
    const id = nextFile++;
    files.push({id, name, dir: true, parent: folder, bytes: 0, date: '2026-12-16'});
    selected = new Set([id]);
    filter = 'all';
    query = '';
    pageNumber = 0;
    finishDialog(t('Folder created in the prototype.', 'پوشه در نمونه ایجاد شد.'), true);
});

document.addEventListener('keydown', event => {
    if (event.target.matches('[role=tab]') && ['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) {
        const tabs = [...event.target.closest('[role=tablist]').querySelectorAll('[role=tab]')];
        const start = root.dir === 'rtl' ? 'ArrowRight' : 'ArrowLeft';
        const index = event.key === 'Home' ? 0 : event.key === 'End' ? tabs.length - 1 :
            (tabs.indexOf(event.target) + tabs.length + (event.key === start ? -1 : 1)) % tabs.length;
        event.preventDefault();
        actions.tab(tabs[index]);
        return;
    }
    if (event.key === '/' && route() === 'files' && !modal.open && !event.target.matches('input, textarea, select')) {
        event.preventDefault();
        document.querySelector('#file-search').focus();
    }
});

modal.addEventListener('close', () => {
    if (!modal.open && focusedBeforeDialog?.isConnected) focusedBeforeDialog.focus();
});

window.addEventListener('hashchange', () => {
    if (modal.open) modal.close();
    mobileOpen = false;
    render(true);
    window.scrollTo(0, 0);
});
render();
