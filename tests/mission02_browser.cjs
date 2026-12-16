'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs/promises');
const os = require('node:os');
const path = require('node:path');
const {spawn} = require('node:child_process');
const {setTimeout: delay} = require('node:timers/promises');

async function waitFor(probe) {
    const deadline = Date.now() + 20000;
    while (Date.now() < deadline) {
        const value = await probe().catch(() => undefined);
        if (value) return value;
        await delay(80);
    }
    throw new Error('Browser or page did not become ready');
}

async function run() {
    const [, , url, executable, output, axePath, mode] = process.argv;
    const address = new URL(url);
    assert.equal(address.hostname, '127.0.0.1');
    await fs.mkdir(output, {recursive: true});
    const profile = await fs.mkdtemp(path.join(os.tmpdir(), 'hff-design-'));
    const browser = spawn(executable, [
        '--headless', '--no-first-run', '--disable-background-networking', '--no-proxy-server',
        '--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE 127.0.0.1', '--remote-debugging-port=0',
        '--user-data-dir=' + profile, 'about:blank',
    ], {stdio: 'ignore'});
    let websocket;
    const pending = new Map();
    const exceptions = [];
    const external = new Set();
    let sequence = 0;
    function cdp(method, params = {}) {
        const id = ++sequence;
        return new Promise((resolve, reject) => {
            pending.set(id, {resolve, reject});
            websocket.send(JSON.stringify({id, method, params}));
        });
    }
    async function evaluate(expression) {
        const result = await cdp('Runtime.evaluate', {expression, awaitPromise: true, returnByValue: true});
        if (result.exceptionDetails) throw new Error(result.exceptionDetails.exception?.description || result.exceptionDetails.text);
        return result.result.value;
    }
    async function viewport(width, height) {
        await cdp('Emulation.setDeviceMetricsOverride', {width, height, deviceScaleFactor: 1, mobile: false});
    }
    async function click(selector) {
        await evaluate('(() => {const e=document.querySelector(' + JSON.stringify(selector) + ');e.focus();e.click();})()');
    }
    async function change(selector, value) {
        await evaluate('(() => {const e=document.querySelector(' + JSON.stringify(selector) + ');e.value=' +
            JSON.stringify(value) + ';e.dispatchEvent(new Event("change",{bubbles:true}));})()');
    }
    async function key(keyName, code) {
        const keyCode = {Escape: 27, ArrowLeft: 37, ArrowRight: 39, '/': 191}[keyName];
        for (const type of ['keyDown', 'keyUp']) {
            await cdp('Input.dispatchKeyEvent', {type, key: keyName, code, windowsVirtualKeyCode: keyCode});
        }
    }
    async function navigate(page) {
        const target = new URL('#' + page, address).href;
        await cdp('Page.navigate', {url: target});
        await waitFor(() => evaluate('location.href === ' + JSON.stringify(target) +
            ' && document.readyState === "complete" && document.querySelector("#shell")?.dataset.page === ' + JSON.stringify(page)));
    }
    async function capture(name) {
        await evaluate('new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(() => resolve(true))))');
        const {data} = await cdp('Page.captureScreenshot', {format: 'png', fromSurface: true});
        await fs.writeFile(path.join(output, name + '.png'), Buffer.from(data, 'base64'));
    }

    try {
        const port = await waitFor(async () => (await fs.readFile(path.join(profile, 'DevToolsActivePort'), 'utf8')).split('\n')[0]);
        const [target] = (await (await fetch('http://127.0.0.1:' + port + '/json/list')).json()).filter(item => item.type === 'page');
        websocket = new WebSocket(target.webSocketDebuggerUrl);
        await new Promise((resolve, reject) => {
            websocket.addEventListener('open', resolve, {once: true});
            websocket.addEventListener('error', reject, {once: true});
        });
        websocket.addEventListener('message', event => {
            const message = JSON.parse(event.data);
            if (message.method === 'Runtime.exceptionThrown') {
                exceptions.push(message.params.exceptionDetails.exception?.description || message.params.exceptionDetails.text);
            }
            if (message.method === 'Network.requestWillBeSent' && /^https?:/.test(message.params.request.url) &&
                new URL(message.params.request.url).origin !== address.origin) external.add(message.params.request.url);
            const receiver = pending.get(message.id);
            if (!receiver) return;
            pending.delete(message.id);
            if (message.error) receiver.reject(new Error(message.error.message));
            else receiver.resolve(message.result);
        });
        await cdp('Runtime.enable');
        await cdp('Page.enable');
        await cdp('Network.enable');
        const axeSource = axePath && axePath !== '-' ? await fs.readFile(axePath, 'utf8') : null;
        const report = {browser: await cdp('Browser.getVersion'), layouts: [], accessibility: [], performance: [], interactions: []};
        async function axe(name) {
            if (!axeSource) return;
            if (!await evaluate('typeof axe === "object"')) await evaluate(axeSource);
            const result = await evaluate('axe.run({runOnly:{type:"tag",values:["wcag2a","wcag2aa","wcag21a","wcag21aa","wcag22aa"]}})' +
                '.then(r=>({violations:r.violations.map(v=>({id:v.id,impact:v.impact,nodes:v.nodes.map(n=>n.target)})), incomplete:r.incomplete.map(v=>v.id), rulesPassed:r.passes.length}))');
            report.accessibility.push({name, ...result});
        }
        await viewport(1440, 960);
        await navigate('files');
        const widths = [320, 375, 390, 430, 768, 1024, 1280, 1440, 1920];
        const screens = ['login', 'overview', 'files', 'downloads', 'uploads', 'operations', 'trash', 'library', 'optimizer',
            'diagnostics', 'settings', 'transfer', 'inventory', 'recovery', 'directions', 'components'];
        const variants = mode === 'interactions' ? [] : mode === 'smoke' ? [['en', 'light', 'comfortable'], ['fa', 'dark', 'comfortable']] :
            [['en', 'light', 'comfortable'], ['fa', 'light', 'comfortable'], ['en', 'dark', 'compact'], ['fa', 'dark', 'compact']];
        const testedWidths = mode === 'smoke' ? [320, 390, 1440] : mode === 'mobile' ? [320, 390] : widths;
        for (const [locale, theme, density] of variants) {
            await evaluate('hffPreferences.apply("locale",' + JSON.stringify(locale) + ');hffPreferences.apply("theme",' +
                JSON.stringify(theme) + ');hffPreferences.apply("density",' + JSON.stringify(density) + ')');
            for (const width of testedWidths) {
                await viewport(width, width < 768 ? 900 : 960);
                for (const page of screens) {
                    if (mode === 'smoke' && !['login', 'files', 'recovery', 'directions'].includes(page)) continue;
                    await navigate(page);
                    const name = [locale, theme, width, page].join('-');
                    const layout = await evaluate('({width:innerWidth,scroll:document.documentElement.scrollWidth,dir:document.dir,' +
                        'over:[...document.querySelectorAll("main *")].filter(e => {const r=e.getBoundingClientRect();return r.width && ' +
                        '(r.right>innerWidth+2||r.left< -2)&& !e.closest(".sr-only,.scroll-x")}).slice(0,6).map(e=>[e.tagName,e.className]),' +
                        'title:document.querySelector("main h1, main h2")?.textContent})');
                    report.layouts.push({name, ...layout});
                    const screenshot = mode === 'smoke' ? page === 'files' : mode === 'mobile' ?
                        ['files', 'diagnostics', 'components'].includes(page) : (page === 'files' || (width === 390 || width === 1440) &&
                            (theme === 'light' || ['transfer', 'inventory', 'recovery', 'diagnostics'].includes(page)));
                    if (screenshot) await capture(name);
                    if (mode !== 'smoke' && (width === 390 || width === 1440) && ['login', 'files', 'transfer', 'inventory', 'recovery', 'diagnostics'].includes(page)) await axe(name);
                }
            }
        }
        await fs.writeFile(path.join(output, 'browser-results.json'), JSON.stringify(report, null, 2));
        await viewport(1440, 960);
        await navigate('files');
        await change('#locale', 'en');
        await change('#theme', 'dark');
        await navigate('settings');
        await change('#density', 'compact');
        await cdp('Page.reload', {ignoreCache: true});
        await waitFor(() => evaluate('document.readyState === "complete" && Boolean(document.querySelector("#density"))'));
        assert.deepEqual(await evaluate('[document.documentElement.lang,document.documentElement.dataset.theme,document.documentElement.dataset.density]'),
            ['en', 'dark', 'compact']);
        await change('#theme', 'system');
        for (const scheme of ['dark', 'light']) {
            await cdp('Emulation.setEmulatedMedia', {features: [{name: 'prefers-color-scheme', value: scheme}]});
            assert.equal(await evaluate('getComputedStyle(document.documentElement).colorScheme'), scheme);
        }
        report.interactions.push('Theme, density and language persistence; system light and dark');

        await navigate('login');
        await click('[data-action="signin-error"]');
        assert.match(await evaluate('document.querySelector("#signin-error").textContent'), /Sign-in failed/);
        await navigate('components');
        await evaluate('document.querySelector("#tab-current").focus()');
        await key('ArrowRight', 'ArrowRight');
        assert.equal(await evaluate('document.querySelector("#tab-history").getAttribute("aria-selected")'), 'true');
        await change('#locale', 'fa');
        await evaluate('document.querySelector("#tab-current").focus()');
        await key('ArrowLeft', 'ArrowLeft');
        assert.equal(await evaluate('document.querySelector("#tab-history").getAttribute("aria-selected")'), 'true');
        await change('#locale', 'en');
        report.interactions.push('Sign-in error, tab controls and mirrored keyboard navigation');

        await navigate('files');
        await evaluate('document.querySelector("#content").focus()');
        await key('/', 'Slash');
        assert.equal(await evaluate('document.activeElement.id'), 'file-search');
        await evaluate('const field=document.querySelector("#file-search");field.value="scene";field.dispatchEvent(new Event("input",{bubbles:true}))');
        assert.equal(await evaluate('document.querySelectorAll(".file-table tbody tr").length'), 1);
        await evaluate('field.value="";field.dispatchEvent(new Event("input",{bubbles:true}))');
        await click('[data-action="next-page"]');
        assert.equal(await evaluate('document.querySelectorAll(".file-table tbody tr").length'), 1);
        await click('[data-action="previous"]');
        await click('[data-action="new-folder"]');
        assert.equal(await evaluate('document.querySelector("#modal").open'), true);
        await key('Escape', 'Escape');
        const dialogClosed = await evaluate('!document.querySelector("#modal").open');
        assert.equal(dialogClosed, true, 'Escape closes the native dialog');
        await waitFor(() => evaluate('document.activeElement.dataset.action === "new-folder"'));
        await click('[data-action="new-folder"]');
        await evaluate('document.querySelector("#new-folder-name").value="Test folder"; document.querySelector("#new-folder-form").requestSubmit()');
        assert.match(await evaluate('document.querySelector("#inspector").textContent'), /Test folder/);
        await click('[data-action="trash"]');
        await click('[data-action="confirm-trash"]');
        await navigate('trash');
        await click('[data-action="restore"]');
        await click('[data-action="restore-confirm"]');
        assert.match(await evaluate('document.querySelector("#content").textContent'), /Trash is empty/);
        report.interactions.push('Keyboard search, pagination, Escape and focus restoration, folder create/trash/restore');

        await navigate('files');
        await click('[data-select="3"]');
        await click('[data-action="copy"]');
        await click('[data-action="preview-destination"]');
        await change('#policy', 'merge_overwrite');
        assert.equal(await evaluate('document.querySelector("#queue-conflict").disabled'), true);
        await click('#confirm-replacement');
        assert.equal(await evaluate('document.querySelector("#queue-conflict").disabled'), false);
        await change('#preview-scenario', 'stale');
        assert.equal(await evaluate('document.querySelector("#queue-conflict").disabled'), true);
        if (mode !== 'smoke') {
            await capture('en-system-1440-conflict-stale');
            await axe('en-system-1440-conflict-stale');
        }
        await click('[data-action="refresh-preview"]');
        await change('#preview-scenario', 'incomplete');
        assert.equal(await evaluate('document.querySelector("#queue-conflict").disabled'), true);
        await change('#preview-scenario', 'fresh');
        await change('#policy', 'merge_keep_both');
        await click('#queue-conflict');
        assert.match(await evaluate('document.querySelector(".activity").textContent'), /queued/);
        await change('#locale', 'fa');
        await change('#theme', 'dark');
        await viewport(320, 860);
        await click('[data-action="move"]');
        await click('[data-action="preview-destination"]');
        await change('#policy', 'merge_newer');
        if (mode !== 'smoke') {
            await capture('fa-dark-320-conflict');
            await axe('fa-dark-320-conflict');
        }
        await key('Escape', 'Escape');
        await waitFor(() => evaluate('!document.querySelector("#modal").open'));
        report.interactions.push('Destination picker, copy and move previews, explicit overwrite, stale/incomplete gating and queue');
        await navigate('transfer');
        await click('[data-action="pause"]');
        await click('[data-action="resume"]');
        await click('[data-action="cancel-transfer"]');
        await click('[data-action="confirm-cancel-transfer"]');
        assert.equal(await evaluate('Boolean(document.querySelector("[data-action=resume]"))'), true);
        await navigate('inventory');
        for (let index = 0; index < 3; index++) await click('[data-action="inventory-step"]');
        assert.equal(await evaluate('document.querySelector("[data-action=inventory-step]").disabled'), true);
        await navigate('files');
        await click('.mobile-toggle');
        await waitFor(() => evaluate('document.activeElement.classList.contains("mobile-close")'));
        await click('.mobile-close');
        await waitFor(() => evaluate('document.activeElement.classList.contains("mobile-toggle")'));
        await cdp('Emulation.setTouchEmulationEnabled', {enabled: true, maxTouchPoints: 1});
        assert.equal(await evaluate('matchMedia("(pointer: coarse)").matches'), true);
        const minimumTarget = await evaluate('Math.min(...[...document.querySelectorAll(".row-check,.table-action")].flatMap(e=>{const r=e.getBoundingClientRect();return [r.width,r.height]}))');
        assert.ok(minimumTarget >= 44, '44 pixel mobile targets');
        await cdp('Emulation.setTouchEmulationEnabled', {enabled: false});
        report.interactions.push('Transfer pause/resume/cancel, inventory checkpoint progression, mobile navigation focus');

        if (mode !== 'smoke') {
            await cdp('Page.addScriptToEvaluateOnNewDocument', {source:
                'window.hffMetrics={lcp:0,cls:0};new PerformanceObserver(l=>{for(const e of l.getEntries())window.hffMetrics.lcp=e.startTime}).observe({type:"largest-contentful-paint",buffered:true});' +
                'new PerformanceObserver(l=>{for(const e of l.getEntries())if(!e.hadRecentInput)window.hffMetrics.cls+=e.value}).observe({type:"layout-shift",buffered:true});'});
            for (const [width, height] of [[390, 860], [1440, 960]]) {
                await viewport(width, height);
                for (const page of ['login', 'files', 'inventory']) {
                    await navigate(page);
                    await cdp('Page.reload', {ignoreCache: true});
                    await waitFor(() => evaluate('document.readyState === "complete" && Boolean(window.hffMetrics && document.querySelector("#content"))'));
                    await delay(650);
                    const metrics = await evaluate('({...window.hffMetrics,fcp:performance.getEntriesByName("first-contentful-paint")[0]?.startTime ?? null,' +
                        'bytes:performance.getEntriesByType("resource").reduce((n,e)=>n+e.encodedBodySize,0),resources:performance.getEntriesByType("resource").length})');
                    report.performance.push({page, width, ...metrics});
                }
            }
        }
        report.externalRequests = [...external];
        report.exceptions = exceptions;
        await fs.writeFile(path.join(output, 'browser-results.json'), JSON.stringify(report, null, 2));
        const failures = report.layouts.filter(layout => layout.width + 2 < layout.scroll || layout.over.length);
        process.stdout.write(JSON.stringify({layouts: report.layouts.length, failures: failures.slice(0, 14), failureCount: failures.length,
            axeFailures: report.accessibility.filter(item => item.violations.length), performance: report.performance, external: [...external], exceptions}) + '\n');
        assert.deepEqual([...external], []);
        assert.deepEqual(exceptions, []);
        assert.equal(failures.length, 0, 'Viewport failures');
        assert.equal(report.accessibility.filter(item => item.violations.length).length, 0, 'axe rule violations');
    } finally {
        websocket?.close();
        browser.kill();
    }
}

run().catch(error => {
    process.stderr.write(error.stack + '\n');
    process.exitCode = 1;
});
