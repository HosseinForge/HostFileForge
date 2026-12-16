'use strict';

for (const link of document.querySelectorAll('a[data-snapshot]')) {
    const format = link.dataset.snapshot;
    const value = document.querySelector('#diag-snapshot-' + format).value;
    const type = format === 'json' ? 'application/json' : 'text/plain';
    const url = URL.createObjectURL(new Blob([value], {type: type + ';charset=utf-8'}));
    link.href = url;
    window.addEventListener('pagehide', event => {
        if (!event.persisted) URL.revokeObjectURL(url);
    }, {once: true});
}
