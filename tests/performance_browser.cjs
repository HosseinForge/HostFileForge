'use strict';

const {setTimeout: delay} = require('node:timers/promises');

const pages = {
    login: 'login.php',
    dashboard: 'dashboard.php',
    files: 'downloadFileManager/downloadFileManager.php',
    downloader: 'remote-downloader.php',
    uploads: 'downloadFileManager/uploads.php',
    operations: 'downloadFileManager/operations.php',
    trash: 'downloadFileManager/operations.php?tab=trash',
    library: 'downloadFileManager/library.php',
    optimizer: 'optimizer.php',
    diagnostics: 'hosting-diagnostics.php',
};

module.exports = async function measureQuality(ui, fixture) {
    const {call, evaluate, navigate, viewport, capture, eventually, waitPage, signIn} = ui;
    const records = [];
    for (const [page, route] of Object.entries(pages)) {
        const marker = page === 'login' ? '.login-form' : '#hff-main';
        for (const width of [390, 1440]) {
            await viewport(width, 940);
            for (const cache of ['cold', 'warm']) {
                await call('Network.setCacheDisabled', {cacheDisabled: cache === 'cold'});
                if (cache === 'warm') await navigate(route, marker);
                for (let trial = 1; trial <= 3; trial++) {
                    const sample = [page, width, cache, trial].join('-');
                    await navigate(route + (route.includes('?') ? '&' : '?') + 'hff_measure=' + sample, marker);
                    await eventually(() => evaluate('hffBrowser.lcp > 0'), sample);
                    await delay(250);
                    const facts = await evaluate(`(() => {
                        const navigation = performance.getEntriesByType('navigation')[0];
                        const resources = performance.getEntriesByType('resource');
                        const assets = resources.filter(row => /[.](?:js|css)$/.test(new URL(row.name).pathname));
                        return {
                            ...hffBrowser, fcp: performance.getEntriesByName('first-contentful-paint')[0]?.startTime ?? null,
                            ttfb: navigation.responseStart, response: navigation.responseEnd,
                            htmlBytes: navigation.encodedBodySize, dom: document.querySelectorAll('*').length,
                            requests: resources.length + 1,
                            scriptStyleBytes: assets.reduce((sum,row) => sum + row.transferSize,0),
                            scriptStyleBodyBytes: assets.reduce((sum,row) => sum + row.encodedBodySize,0),
                            auxiliaryReads: resources.filter(row => row.initiatorType === 'fetch').length,
                        };
                    })()`);
                    records.push({sample, page, width, cache, trial, ...facts});
                    if (trial === 1 && cache === 'cold') await capture([page, width, 'initial'].join('-'));
                }
            }
        }
        if (page === 'login') {
            await signIn(fixture.password);
            await waitPage('dashboard.php', '.hff-overview');
        }
    }
    return records;
};
