'use strict';

const snapshot = document.querySelector('#diag-snapshot-json');
const snapshotLinks = [...document.querySelectorAll('a[data-snapshot]')];
const snapshotUrls = new Map();

for (const link of snapshotLinks) {
    link.addEventListener('click', () => {
        if (snapshotUrls.has(link)) return;
        const report = JSON.parse(snapshot.value);
        const asJson = link.dataset.snapshot === 'json';
        const content = asJson ? JSON.stringify(report, null, 4) + '\n' : formatTextSnapshot(report);
        const type = asJson ? 'application/json' : 'text/plain';
        const url = URL.createObjectURL(new Blob([content], {type: type + ';charset=utf-8'}));
        snapshotUrls.set(link, url);
        link.href = url;
    });
}

function formatTextSnapshot(report) {
    const lines = report.checks.map(check => {
        const columns = [check.status, check.label, check.detail];
        if (check.action !== '') columns.push(check.action);
        return columns.join(' | ');
    });
    return [snapshot.dataset.textHeading + report.generated_at, ...lines, ''].join('\n');
}

window.addEventListener('pagehide', event => {
    if (!event.persisted) for (const url of snapshotUrls.values()) URL.revokeObjectURL(url);
});
