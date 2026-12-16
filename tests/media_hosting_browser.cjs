'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs/promises');
const path = require('node:path');
const {setTimeout: delay} = require('node:timers/promises');
const routes = {
    library: 'downloadFileManager/library.php',
    optimizer: 'optimizer.php',
    diagnostics: 'hosting-diagnostics.php',
    files: 'downloadFileManager/downloadFileManager.php',
};

async function measure(ui) {
    const {call, evaluate, navigate, viewport, eventually} = ui;
    const records = [];
    await call('Network.setCacheDisabled', {cacheDisabled: true});
    for (const [page, route] of Object.entries(routes)) {
        for (const width of [390, 1440]) {
            await viewport(width, 940);
            await navigate(route);
            await eventually(() => evaluate('hffBrowser.lcp > 0'), page + ' LCP');
            await delay(350);
            records.push({page, width, ...await evaluate(`(() => {
                const navigation = performance.getEntriesByType('navigation')[0];
                const resources = performance.getEntriesByType('resource');
                return {lcp:hffBrowser.lcp,cls:hffBrowser.cls,dom:document.querySelectorAll('*').length,
                    ttfb:navigation.responseStart, response:navigation.responseEnd,
                    requests:resources.length + 1,
                    scriptStyleBytes:resources.filter(row=>/\\.(?:js|css)$/.test(new URL(row.name).pathname))
                        .reduce((sum,row)=>sum+row.transferSize,0)};
            })()`)});
        }
    }
    return records;
}

async function workflows(ui, fixture) {
    const {call, evaluate, navigate, viewport, language, preference, capture, checkLayout, axe, key, eventually, base, downloads} = ui;
    const report = [];
    const q = JSON.stringify;
    const mediaResult = '#media-result';
    const picker = '#media-picker[open]';
    const choose = '#media-choose';
    const append = (page, fields) => page + '?' + new URLSearchParams(fields);
    const exists = selector => evaluate('Boolean(document.querySelector(' + q(selector) + '))');

    async function tap(selector) {
        const point = await evaluate(`(() => {
            const node = document.querySelector(${q(selector)});
            if (!node || node.disabled || !node.getClientRects().length) throw new Error('Unavailable: ' + ${q(selector)});
            node.scrollIntoView({block:'center', inline:'center'});
            const rect = node.getBoundingClientRect();
            const x = Math.round(rect.left + rect.width / 2);
            const y = Math.round(rect.top + rect.height / 2);
            if (!node.contains(document.elementFromPoint(x,y))) throw new Error('Covered: ' + ${q(selector)});
            return {x,y};
        })()`);
        await call('Input.dispatchTouchEvent', {type:'touchStart', touchPoints:[point]});
        await call('Input.dispatchTouchEvent', {type:'touchEnd', touchPoints:[]});
    }

    async function wait(selector) {
        await eventually(() => exists(selector), selector);
    }

    async function field(selector, value) {
        await evaluate(`(() => {
            const node = document.querySelector(${q(selector)});
            node.value = ${q(value)};
            node.dispatchEvent(new Event('input',{bubbles:true}));
            node.dispatchEvent(new Event('change',{bubbles:true}));
        })()`);
    }

    async function byText(selector, text, translation = true) {
        const index = await evaluate(`[...document.querySelectorAll(${q(selector)})].findIndex(node =>
            node.textContent.trim() === ${translation ? 'FilmBaz.t(' + q(text) + ')' : q(text)})`);
        assert.ok(index >= 0, 'Control exists: ' + text);
        await evaluate(`document.querySelectorAll(${q(selector)})[${index}].setAttribute('data-test-tap','yes')`);
        await tap('[data-test-tap=yes]');
        await evaluate('document.querySelector("[data-test-tap=yes]")?.removeAttribute("data-test-tap")');
    }

    async function openDetails(id) {
        if (!await exists(id + '[open]')) await tap(id + ' > summary');
    }

    async function navigation(selector, route) {
        const before = await evaluate('performance.timeOrigin');
        await tap(selector);
        await eventually(() => evaluate(`performance.timeOrigin !== ${before} && document.readyState === 'complete' &&
            location.pathname.endsWith(${q(route)}) && Boolean(document.querySelector('#hff-main'))`), route);
    }

    async function data(route) {
        return evaluate(`fetch(${q(new URL(route, base).href)}).then(response => response.json())`);
    }

    async function selectAlpha(firstTime = false) {
        await tap(choose);
        await wait(picker + ' input[type=checkbox]');
        if (firstTime) {
            await key('Escape');
            await eventually(() => evaluate('document.activeElement.id === "media-choose"'), 'picker focus returns');
            await tap(choose);
            await wait(picker + ' input[type=checkbox]');
        }
        await tap(picker + ' li:first-child input[type=checkbox]');
        await tap(picker + ' form[method=dialog] button');
        await wait('#media-selection-list li');
    }

    async function completeMedia(trigger) {
        const previous = await evaluate('document.querySelector("#media-result").dataset.job || ""');
        await trigger();
        const job = await eventually(() => evaluate(`(() => {
            const id = new URLSearchParams(location.search).get('id');
            return id && id !== ${q(previous)} && document.querySelector('#media-result').dataset.job === id ? id : null;
        })()`), 'new media result');
        for (let step = 0; step < 20; step++) {
            const state = await evaluate('document.querySelector("#media-result").dataset.state');
            if (state === 'completed') return job;
            assert.ok(['queued','running'].includes(state), 'Media state: ' + state);
            await tap('[data-media-advance]');
            await eventually(() => evaluate('Boolean(document.querySelector("[data-media-advance]:enabled,#media-result[data-state=completed]"))'), 'job step published');
        }
        assert.fail('Media job did not finish');
    }

    async function download(selector, filename, width) {
        const previous = downloads.size;
        await tap(selector);
        const guid = await eventually(async () => {
            const entry = [...downloads.entries()].slice(previous).find(([, file]) =>
                file.name === filename && file.state === 'completed');
            return entry?.[0];
        }, 'Browser saved ' + filename);
        assert.match(guid, /^[a-z0-9-]+$/i);
        const saved = filename.replace(/([.][^.]+)$/, '-' + width + '$1');
        await fs.rename(path.join(fixture.downloadDirectory, guid), path.join(fixture.downloadDirectory, saved));
    }

    await call('Browser.setDownloadBehavior', {behavior:'allowAndName', downloadPath:fixture.downloadDirectory, eventsEnabled:true});
    await call('Emulation.setTouchEmulationEnabled', {enabled:true, maxTouchPoints:1});
    for (const width of [320,390]) {
        try {
            const folder = 'media-' + width;
            const media = append(routes.library, {path:folder});
            const suffix = width === 320 ? 'en-light-320' : 'fa-dark-390';
            await viewport(width, 850);
            await navigate(media);
            await language(width === 320 ? 'en' : 'fa', media);
            await preference('theme', width === 320 ? 'light' : 'dark');
            await preference('density', width === 320 ? 'comfortable' : 'compact');
            await checkLayout('tool-library-' + suffix, width);
            await capture(suffix + '-media-empty');
            await axe('library-' + width);
            const selectionStart = Date.now();
            await selectAlpha(true);
            const selectionMs = Date.now() - selectionStart;
            await tap('[data-ui=info]');
            await wait(mediaResult + ' h3');
            assert.equal(await evaluate('document.querySelector("#media-result h3").textContent'), 'alpha.srt');
            assert.equal(await exists(mediaResult + ' pre'), false);
            await capture(suffix + '-media-inspector');
            await byText(mediaResult + ' button', 'tools.openPreview');
            await wait(mediaResult + ' pre');
            assert.match(await evaluate('document.querySelector("#media-result pre").textContent'), /Local subtitle fixture/);
            await capture(suffix + '-media-subtitle');
            await openDetails('#media-rename');
            await field('#media-rules [name=base]', 'existing');
            await tap('#media-rules button[type=submit]');
            await wait(mediaResult + ' table');
            await capture(suffix + '-media-conflict');
            await field('#media-rules [name=base]', 'renamed');
            await tap('#media-rules button[type=submit]');
            await wait(mediaResult + ' button');
            await eventually(() => evaluate('document.querySelector("#media-result td")?.textContent.includes("alpha.srt") && document.querySelector("#media-result table")?.textContent.includes("renamed.srt")'), 'rename plan');
            await capture(suffix + '-media-rename');
            await field('#media-rules [name=base]', 'stale');
            assert.equal(await exists(mediaResult + ' button'), false);
            await field('#media-rules [name=base]', 'renamed');
            await tap('#media-rules button[type=submit]');
            await wait(mediaResult + ' button');
            await completeMedia(() => byText(mediaResult + ' button', 'تأیید و ثبت تغییر نام'));
            await byText(mediaResult + ' button', 'بازگردانی موارد قابل بازیابی');
            await completeMedia(() => byText(mediaResult + ' button', 'تأیید بازگردانی'));
            await openDetails('#media-integrity');
            await field('#media-expected', fixture.hash);
            const hash = await completeMedia(() => tap('[data-ui=media-hash]'));
            assert.ok((await data(append('downloadFileManager/mediaAction.php', {action:'result',id:hash}))).rows[0].matches);
            await capture(suffix + '-media-hash');
            await tap('#media-clear');
            await openDetails('#media-inventory');
            const duplicate = await completeMedia(() => tap('[data-ui=media-duplicates]'));
            const groups = await data(append('downloadFileManager/mediaAction.php', {action:'result', id:duplicate}));
            assert.ok(groups.rows.some(row => row.type === 'verified_duplicate' && row.sha256 === fixture.hash));
            await tap(mediaResult + ' details > summary');
            await capture(suffix + '-media-duplicates');
            await byText(mediaResult + ' details button', 'انتخاب نسخه‌های اضافی برای سطل زباله');
            await tap(mediaResult + ' input[type=radio][value=' + q(folder + '/alpha.srt') + ']');
            await tap(mediaResult + ' input[type=checkbox]');
            await byText(mediaResult + ' button', 'تأیید انتقال به سطل زباله');
            await wait(mediaResult + ' a[href*="job="]');
            await navigation(mediaResult + ' a[href*="job="]', '/operations.php');
            for (let attempt = 0; attempt < 8 && !await exists('.queue-card[data-state=completed]'); attempt++) {
                await navigation('.queue-card button[value=step]', '/operations.php');
            }
            await wait('.queue-card[data-state=completed]');
            await navigate(media);
            await openDetails('#media-inventory');
            await completeMedia(() => tap('[data-ui=media-storage]'));
            await capture(suffix + '-media-storage');
            await selectAlpha();
            await openDetails('#media-archives');
            await capture(suffix + '-media-archive');
            await tap('#media-choose-destination');
            await wait(picker + ' #media-target-name');
            await eventually(() => evaluate('document.querySelector("#media-picker-content p")?.textContent.length > 0'), 'destination folder');
            await field('#media-target-name', 'selection.zip');
            await tap(picker + ' #media-destination button[type=submit]');
            await eventually(() => evaluate('!document.querySelector("#media-picker").open'), 'destination selected');
            assert.equal(await evaluate('document.querySelector("#media-zip-target").value'), folder + '/selection.zip');
            await completeMedia(() => tap('[data-ui=media-zip]'));
            await navigate(append(routes.library,{path:folder,'selected[0]':folder + '/selection.zip'}));
            await openDetails('#media-archives');
            await tap('[data-ui=archive]');
            await eventually(() => evaluate('document.querySelector("#media-result table")?.textContent.includes("alpha.srt")'), 'archive listing');
            await field('#media-zip-target', folder + '/extracted');
            await completeMedia(() => tap('[data-ui=media-extract]'));
            await navigate(append(routes.library,{path:folder,'selected[0]':folder + '/alpha.srt'}));
            await openDetails('#media-integrity');
            await completeMedia(() => tap('[data-ui=media-export]'));
            await tap('#media-result a[href*="format=txt"]');
            await navigation('#media-result a[href^="operations.php?job="]', '/operations.php');
            const benchmark = await runHosting(width, suffix);
            report.push({width, selectionMs, hash, benchmark, verified: ['media tools', 'benchmark', 'profile apply and rollback', 'active probe and exports']});
        } catch (error) {
            await capture('workflow-failure-' + width);
            const details = await evaluate(`({
                route:location.pathname, focus: document.activeElement?.outerHTML.slice(0,200),
                status:document.querySelector('#media-status,#optimizer-message')?.textContent,
                panel:document.querySelector('#media-result, #optimizer-review')?.textContent.slice(0,300)
            })`);
            throw new Error(error.message + ' ' + JSON.stringify(details), {cause:error});
        }
    }
    await viewport(740, 390);
    for (const [page, route] of Object.entries(routes).filter(([page]) => page !== 'files')) {
        await navigate(route);
        await evaluate('document.documentElement.style.fontSize = "125%"');
        await checkLayout('tool-landscape-125-' + page, 740);
        await capture('fa-dark-landscape-125-' + page);
    }
    return report;

    async function runHosting(width, suffix) {
        await navigate(routes.optimizer);
        const initial = await data('optimizer.php?format=json');
        await checkLayout('tool-optimizer-' + suffix, width);
        await capture(suffix + '-optimizer-overview');
        await axe('optimizer-' + width);
        await field('#mode', 'standard');
        await tap('#benchmark-form details > summary');
        await field('#benchmark-form [name=traffic_mib]', '1');
        await field('#benchmark-form [name=disk_mib]', '1');
        await field('#benchmark-form [name=duration_seconds]', '5');
        await field('#urls', fixture.origin + '/media.mkv');
        await tap('#benchmark-form [name=confirmed]');
        assert.equal(await evaluate('document.querySelector("#benchmark-form [name=traffic_mib]").max'), '128');
        assert.equal(await evaluate('document.querySelector("#benchmark-budget [data-budget=traffic]").textContent.trim()'),
            await evaluate('FilmBaz.number(1)'));
        await capture(suffix + '-optimizer-budgets');
        await tap('#benchmark-form [type=submit]');
        await eventually(() => evaluate('!document.querySelector("#benchmark-live")?.hidden || location.hash === "#optimizer-measurements"'), 'benchmark progress or completion');
        if (await exists('#benchmark-live:not([hidden])')) await capture(suffix + '-optimizer-running');
        await eventually(() => evaluate('location.hash === "#optimizer-measurements" && document.readyState === "complete"'), 'benchmark completed');
        const measurement = (await data('optimizer.php?format=json')).benchmark;
        assert.notEqual(measurement.id, initial.benchmark.id);
        assert.ok(['completed','interrupted'].includes(measurement.state));
        assert.ok(measurement.traffic_bytes > 0 && measurement.traffic_bytes <= 1048576);
        assert.ok(measurement.disk_peak_bytes <= 1048576);
        assert.ok(measurement.network.length > 0);
        await capture(suffix + '-optimizer-measurements');
        await tap('a[href="#optimizer-profiles"]');
        await capture(suffix + '-optimizer-profiles');
        await navigation('#optimizer-recommendations form button[type=submit]', '/optimizer.php');
        await tap('a[href="#optimizer-recommendations"]');
        await capture(suffix + '-optimizer-recommendations');
        await field('#profile', 'low-resource');
        await tap('button[value=apply_profile]');
        await wait('#optimizer-review[open]');
        await axe('optimizer-review-' + width);
        await capture(suffix + '-optimizer-apply-review');
        await navigation('#optimizer-confirm-review', '/optimizer.php');
        const applied = (await data('optimizer.php?format=json')).configuration;
        assert.equal(applied.history[0].reason,'profile');
        assert.equal(applied.effective.chunk_bytes,initial.configuration.effective.chunk_bytes);
        assert.notEqual(applied.revision,initial.configuration.revision);
        await field('#version', applied.history[1].id);
        await tap('button[value=rollback]');
        await wait('#optimizer-review[open]');
        await capture(suffix + '-optimizer-rollback-review');
        await navigation('#optimizer-confirm-review', '/optimizer.php');
        const restored = (await data('optimizer.php?format=json')).configuration;
        assert.deepEqual(restored.effective,initial.configuration.effective);
        await download('header a[href="?format=json"]', 'hostfileforge-optimizer.json', width);

        await navigate(routes.diagnostics);
        await checkLayout('tool-diagnostics-' + suffix, width);
        await capture(suffix + '-diagnostics-passive');
        await axe('diagnostics-' + width);
        assert.equal((await data('hosting-diagnostics.php?format=json')).active_probe,false);
        await tap('a[href="#diag-runtime"]');
        await capture(suffix + '-diagnostics-runtime');
        await tap('a[href="#diag-files"]');
        await wait('#diag-files .hff-tool-metrics');
        await capture(suffix + '-diagnostics-directory');
        await tap('a[href="#diag-worker"]');
        await capture(suffix + '-diagnostics-worker');
        await navigation('button[name=probe][value="1"]', '/hosting-diagnostics.php');
        const active = await evaluate('JSON.parse(document.querySelector("#diag-snapshot-json").value)');
        assert.equal(active.active_probe,true);
        assert.equal(active.acceptance_budget.network_bytes,0);
        assert.ok(active.checks.some(check => check.id === 'state_seek64' && check.status === 'PASS'));
        await capture(suffix + '-diagnostics-probe');
        assert.equal(await evaluate('document.querySelectorAll("textarea[id^=diag-snapshot-]").length'), 1);
        assert.equal(await evaluate('document.querySelector("a[data-snapshot=json]").href.startsWith("blob:")'), false);
        await download('a[data-snapshot=json]', 'hostfileforge-host-diagnostics.json', width);
        assert.equal(await evaluate('document.querySelector("a[data-snapshot=json]").href.startsWith("blob:")'), true);
        await download('a[data-snapshot=txt]', 'hostfileforge-host-diagnostics.txt', width);
        return {state:measurement.state, bytes:measurement.traffic_bytes, diskPeak:measurement.disk_peak_bytes,
            samples:measurement.network.length, duration:measurement.duration_seconds, snapshotAt:active.generated_at};
    }
}

module.exports = {measure, workflows};
