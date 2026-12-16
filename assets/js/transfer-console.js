'use strict';

const TransferConsole = (() => {
    const bytes = value => {
        if (!Number.isFinite(value) || value < 0) return '—';
        const units = ['B','KiB','MiB','GiB','TiB','PiB'];
        let unit = 0;
        while (value >= 1024 && unit < units.length - 1) {
            value /= 1024;
            unit++;
        }
        return FilmBaz.number(value,{maximumFractionDigits:unit ? 2 : 0}) + ' ' + units[unit];
    };
    const seconds = value => Number.isFinite(value) && value >= 0
        ? FilmBaz.number(Math.ceil(value)) + FilmBaz.t(" ثانیه") : '—';
    const text = (node,value) => { if (node.textContent !== value) node.textContent = value; };

    function element(tag,label,parent) {
        const node = document.createElement(tag);
        if (label) node.textContent = label;
        if (parent) parent.append(node);
        return node;
    }

    function button(label,parent,action) {
        const node = element('button',label,parent);
        node.type = 'button';
        node.addEventListener('click',action);
        return node;
    }

    function publicUrl(raw) {
        if (typeof raw !== 'string' || !/^\/(?![\/\\])/.test(raw) || /[\x00-\x20\\]/.test(raw)) return null;
        const url = new URL(raw,location.href);
        return url.origin === location.origin ? url : null;
    }

    async function copy(raw,notice) {
        const url = publicUrl(raw);
        if (!url) return;
        try {
            await navigator.clipboard.writeText(url.href);
            text(notice,FilmBaz.t("لینک کپی شد."));
        } catch {
            text(notice,FilmBaz.t("کپی به حافظهٔ موقت انجام نشد."));
        }
    }

    function confirm({title,message,action,subject = ''}) {
        const dialog = document.getElementById('transfer-confirm');
        if (dialog.open) return Promise.resolve(false);
        text(dialog.querySelector('h2'),title);
        text(dialog.querySelector('#transfer-confirm-message'),message);
        const detail = dialog.querySelector('[data-confirm-subject]');
        detail.hidden = !subject;
        text(detail.querySelector('bdi'),subject);
        text(dialog.querySelector('[data-confirm-action]'),action);
        dialog.returnValue = '';
        dialog.showModal();
        return new Promise(resolve => dialog.addEventListener('close',() => resolve(dialog.returnValue === 'confirm'),{once:true}));
    }

    const picker = document.getElementById('transfer-picker');
    let currentFolder;
    let pickerRequest;
    let selection;
    async function browse(path,page = 1,focus = '') {
        const previous = selection;
        pickerRequest?.abort();
        const request = new AbortController();
        pickerRequest = request;
        const timeout = setTimeout(() => request.abort('timeout'),10000);
        const status = picker.querySelector('[data-picker-status]');
        const list = picker.querySelector('[data-picker-folders]');
        const use = picker.querySelector('[data-picker-use]');
        const controls = [...picker.querySelectorAll('[data-picker-root],[data-picker-parent],[data-picker-page]')];
        currentFolder = null;
        use.disabled = true;
        controls.forEach(control => { control.disabled = true; });
        list.replaceChildren();
        status.hidden = false;
        text(status,FilmBaz.t("در حال خواندن پوشه‌ها…"));
        try {
            const url = new URL(picker.dataset.endpoint,location.origin);
            url.search = new URLSearchParams({view:'picker',path,page});
            const response = await fetch(url,{signal:request.signal,cache:'no-store'});
            if (response.redirected) throw new Error(FilmBaz.t("نشست به پایان رسیده است. دوباره وارد شوید."));
            const data = await response.json();
            if (!response.ok || !Array.isArray(data.folders)) throw new Error(data.message || FilmBaz.t("پوشه‌ها در دسترس نیستند."));
            if (selection !== previous || request.signal.aborted) return;
            currentFolder = data;
            text(picker.querySelector('[data-picker-path]'),data.path || '/');
            controls[0].disabled = controls[1].disabled = !data.path;
            controls[2].disabled = data.page <= 1;
            controls[3].disabled = data.page >= data.pages;
            use.disabled = false;
            status.hidden = data.folders.length > 0 && !data.truncated;
            if (!status.hidden) text(status,FilmBaz.t(data.truncated ? "فهرست پوشه‌ها محدود شده است." : "fm.directoryEmpty"));
            for (const folder of data.folders) {
                const row = element('li','',list);
                const child = button('',row,() => browse(folder.path,1,'use'));
                element('bdi',folder.name,child);
            }
            if (focus === 'use') use.focus();
            else if (focus === 'list') (list.querySelector('button') || use).focus();
        } catch (error) {
            if (selection === previous && (!request.signal.aborted || request.signal.reason === 'timeout')) {
                text(status,request.signal.aborted ? FilmBaz.t("زمان بازخوانی وضعیت صف به پایان رسید.") : error.message);
                controls[0].disabled = !path;
                controls[1].disabled = !path;
                button(FilmBaz.t("بازخوانی"),element('li','',list),() => browse(path,page,focus));
            }
        } finally { clearTimeout(timeout); }
    }

    if (picker) {
        picker.querySelector('[data-picker-root]').addEventListener('click',() => browse('',1,'list'));
        picker.querySelector('[data-picker-parent]').addEventListener('click',() => {
            const path = currentFolder?.path ?? selection?.value ?? '';
            browse(path.split('/').slice(0,-1).join('/'),1,'list');
        });
        for (const control of picker.querySelectorAll('[data-picker-page]')) {
            control.addEventListener('click',() => browse(currentFolder.path,currentFolder.page + Number(control.dataset.pickerPage),'list'));
        }
        picker.querySelector('[data-picker-use]').addEventListener('click',() => {
            if (currentFolder) {
                selection.value = currentFolder.path;
                selection.dispatchEvent(new Event('change',{bubbles:true}));
                picker.close();
            }
        });
        picker.addEventListener('close',() => {
            pickerRequest?.abort();
            selection = null;
        });
    }

    function folders(field) {
        if (!picker || picker.open) return;
        selection = field;
        text(picker.querySelector('[data-picker-path]'),field.value.trim() || '/');
        picker.showModal();
        browse(field.value.trim(),1,'list');
    }

    return Object.freeze({bytes,seconds,text,element,button,copy,publicUrl,confirm,folders});
})();
