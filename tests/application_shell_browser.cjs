'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs/promises');
const path = require('node:path');
const {spawn} = require('node:child_process');
const {setTimeout: delay} = require('node:timers/promises');

async function eventually(probe, label) {
    const expires = Date.now() + 20000;
    while (Date.now() < expires) {
        const value = await probe().catch(() => undefined);
        if (value) return value;
        await delay(55);
    }
    throw new Error('Timed out: ' + label);
}

async function main() {
    const [, , url, executable, profile, output, axePath, mode, feature] = process.argv;
    const base = new URL(url);
    assert.equal(base.hostname, '127.0.0.1');
    let input = '';
    for await (const chunk of process.stdin) input += chunk;
    const fixture = JSON.parse(input);
    if (output) await fs.mkdir(output, {recursive: true});
    const auditSource = axePath ? await fs.readFile(axePath, 'utf8') : null;
    const runnerOptions = process.env.HFF_TEST_CHROME_NO_SANDBOX === '1' ? ['--no-sandbox'] : [];
    const chrome = spawn(executable, [
        '--headless', '--no-first-run', '--disable-background-networking', '--disable-breakpad', '--disable-crash-reporter',
        '--no-proxy-server', '--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE 127.0.0.1',
        '--remote-debugging-port=0', '--user-data-dir=' + profile, ...runnerOptions, 'about:blank',
    ], {stdio: 'ignore', windowsHide: true});
    let socket;
    try {
        const port = await eventually(async () => (await fs.readFile(path.join(profile, 'DevToolsActivePort'), 'utf8')).split('\n')[0], 'CDP port');
        const targets = await (await fetch('http://127.0.0.1:' + port + '/json/list')).json();
        socket = new WebSocket(targets.find(item => item.type === 'page').webSocketDebuggerUrl);
        await new Promise((resolve, reject) => {
            socket.addEventListener('open', resolve, {once: true});
            socket.addEventListener('error', reject, {once: true});
        });
        const pending = new Map();
        const errors = [];
        const external = new Set();
        const downloads = new Map();
        let sequence = 0;
        socket.addEventListener('message', event => {
            const message = JSON.parse(event.data);
            if (message.method === 'Runtime.exceptionThrown') errors.push(message.params.exceptionDetails.text);
            if (message.method === 'Network.requestWillBeSent' && /^https?:/.test(message.params.request.url) &&
                new URL(message.params.request.url).origin !== base.origin) external.add(new URL(message.params.request.url).origin);
            if (message.method === 'Browser.downloadWillBegin') {
                const {guid, suggestedFilename} = message.params;
                downloads.set(guid, {name:suggestedFilename, state:'inProgress'});
            }
            if (message.method === 'Browser.downloadProgress') {
                const entry = downloads.get(message.params.guid);
                if (entry) entry.state = message.params.state;
            }
            const receiver = pending.get(message.id);
            if (!receiver) return;
            pending.delete(message.id);
            if (message.error) receiver.reject(new Error(message.error.message));
            else receiver.resolve(message.result);
        });
        function call(method, params = {}) {
            const id = ++sequence;
            return new Promise((resolve, reject) => {
                pending.set(id, {resolve, reject});
                socket.send(JSON.stringify({id, method, params}));
            });
        }
        async function evaluate(expression) {
            const result = await call('Runtime.evaluate', {expression, awaitPromise: true, returnByValue: true});
            if (result.exceptionDetails) throw new Error('Browser evaluation failed: ' +
                (result.exceptionDetails.exception?.description || result.exceptionDetails.text));
            return result.result.value;
        }
        async function waitPage(page, selector = '#hff-main', previous) {
            const target = new URL(page, base).href;
            await eventually(() => evaluate('document.readyState === "complete" && location.href === ' + JSON.stringify(target) +
                ' && Boolean(document.querySelector(' + JSON.stringify(selector) + '))' +
                (previous === undefined ? '' : ' && performance.timeOrigin !== ' + previous)), page);
        }
        async function navigate(page, selector = '#hff-main') {
            const previous = await evaluate('performance.timeOrigin');
            await call('Page.navigate', {url: new URL(page, base).href});
            await waitPage(page, selector, previous);
        }
        async function click(selector) {
            await evaluate('(() => {const e=document.querySelector(' + JSON.stringify(selector) + ');e.focus();e.click();})()');
        }
        async function key(name) {
            const keyCode = {Escape:27,Tab:9,Enter:13,F2:113,ArrowDown:40,ArrowUp:38,Home:36,End:35}[name];
            for (const type of ['keyDown', 'keyUp']) await call('Input.dispatchKeyEvent', {type, key: name, code: name, windowsVirtualKeyCode: keyCode});
        }
        async function viewport(width, height) {
            await call('Emulation.setDeviceMetricsOverride', {width, height, deviceScaleFactor: 1, mobile: false});
            await evaluate('new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(() => resolve(true))))');
        }
        async function language(locale, page) {
            if (await evaluate('document.documentElement.lang') !== locale) {
                const previous = await evaluate('performance.timeOrigin');
                await evaluate('document.querySelector(".hff-preferences").open = true');
                await click('.locale-selector button[value=' + locale + ']');
                await waitPage(page, page === 'login.php' ? '.login-form' : '#hff-main', previous);
                await eventually(() => evaluate('document.documentElement.lang === ' + JSON.stringify(locale)), 'locale cookie');
            }
            assert.equal(await evaluate('document.dir'), locale === 'fa' ? 'rtl' : 'ltr');
        }
        async function preference(name, value) {
            await evaluate('(() => {const panel=document.querySelector(".hff-preferences");panel.open=true;const e=panel.querySelector(' +
                JSON.stringify('[data-hff-preference=' + name + ']') + ');e.value=' + JSON.stringify(value) +
                ';e.dispatchEvent(new Event("change",{bubbles:true}));panel.open=false;})()');
        }
        async function capture(name) {
            if (!output) return;
            const data = (await call('Page.captureScreenshot', {format: 'png'})).data;
            await fs.writeFile(path.join(output, name + '.png'), Buffer.from(data, 'base64'));
        }
        const report = {layouts: [], axe: [], performance: [], interactions: [], install: base.pathname};
        async function checkLayout(name, width) {
            const layout = await evaluate(`(() => {
                const client = document.documentElement.clientWidth;
                const overflow = document.documentElement.scrollWidth > client + 2;
                const suspects = overflow ? Array.from(document.querySelectorAll('main *')).filter(e => {
                    const r=e.getBoundingClientRect();
                    return r.width && (r.right > client+2 || r.left < -2) && !e.closest('.queue-trash-table,.diagnostics-scroll');
                }).slice(0,8).map(e => [e.tagName,e.id,String(e.className),Math.round(e.getBoundingClientRect().right)]) : [];
                return {width: innerWidth, client, scroll: document.documentElement.scrollWidth, suspects};
            })()`);
            assert.equal(layout.width, width);
            report.layouts.push({name, ...layout});
        }
        async function axe(name) {
            if (!auditSource) return;
            if (await evaluate('typeof axe') === 'undefined') await evaluate(auditSource);
            const result = await evaluate(`axe.run({runOnly:{type:"tag",values:["wcag2a","wcag2aa","wcag21a","wcag21aa","wcag22aa"]}})
                .then(r=>({violations:r.violations.map(v=>({id:v.id,nodes:v.nodes.map(n=>n.target)})),
                incomplete:r.incomplete.map(v=>v.id),passed:r.passes.length}))`);
            report.axe.push({name, ...result});
        }
        async function measure(page, width) {
            await viewport(width, 960);
            await navigate(page + '.php');
            await delay(450);
            report.performance.push({page, width, ...await evaluate(`({
                ...hffBrowser, fcp:performance.getEntriesByName('first-contentful-paint')[0]?.startTime ?? null,
                ttfb:performance.getEntriesByType('navigation')[0].responseStart,
                resourceBytes:performance.getEntriesByType('resource').reduce((n,e)=>n+e.encodedBodySize,0)
            })`)});
        }
        async function fileManager() {
            report.fileManager = await require('./professional_file_manager_browser.cjs')({
                call, evaluate, navigate, viewport, language, preference, capture, checkLayout, axe, eventually, key, report,
            }, fixture.password);
        }
        async function finish() {
            report.external = [...external];
            report.errors = errors;
            if (output) await fs.writeFile(path.join(output, 'browser-results.json'), JSON.stringify(report, null, 2));
            const overflow = report.layouts.filter(result => result.scroll > result.client + 2);
            const violations = report.axe.filter(result => result.violations.length);
            console.log(JSON.stringify({browser:report.browser, layouts:report.layouts.length, overflow:overflow.slice(0,8),
                overflowCount:overflow.length, axe:report.axe.length, violations, interactions:report.interactions, performance:feature === 'quality-metrics' ? report.performance.length : report.performance,
                fileManager:report.fileManager && {...report.fileManager,layout:report.fileManager.layout.length},
                transfers:report.transfers,tools:report.tools,external:[...external], errors}));
            assert.deepEqual([...external],[]);
            assert.deepEqual(errors,[]);
            assert.equal(overflow.length,0,'Viewport overflow');
            assert.equal(violations.length,0,'axe rules on the new pages');
        }
        async function signIn(password) {
            await evaluate('document.querySelector("#username").value = "admin"; document.querySelector("#password").value = ' +
                JSON.stringify(password) + ';document.querySelector(".login-form").requestSubmit();');
        }
        await call('Page.enable');
        await call('Runtime.enable');
        await call('Network.enable');
        report.browser = (await call('Browser.getVersion')).product;
        await call('Page.addScriptToEvaluateOnNewDocument', {source: `
            window.hffBrowser={lcp:null,cls:0,paint:null,shifts:[],longTasks:[]};
            function watch(type, callback) {
                if (PerformanceObserver.supportedEntryTypes.includes(type)) new PerformanceObserver(callback).observe({type,buffered:true});
            }
            watch('largest-contentful-paint', list => { for (const e of list.getEntries()) {
                hffBrowser.lcp=e.startTime;
                hffBrowser.lcpElement=e.element ? {tag:e.element.tagName,id:e.element.id,area:e.size} : null;
            }});
            watch('longtask', list => { for (const e of list.getEntries()) hffBrowser.longTasks.push(e.duration); });
            watch('layout-shift', list => {
                for (const e of list.getEntries()) if (!e.hadRecentInput) {
                    hffBrowser.cls+=e.value;
                    hffBrowser.shifts.push({value:e.value, at:e.startTime, sources:e.sources.map(s=>({
                        node:s.node?.id || s.node?.nodeName || 'unknown',
                        className:s.node?.getAttribute?.('class') || '',
                        previous:s.previousRect.toJSON(), current:s.currentRect.toJSON(),
                    }))});
                }
            });
            requestAnimationFrame(() => {hffBrowser.paint={theme:document.documentElement.dataset.theme,scheme:getComputedStyle(document.documentElement).colorScheme};});
            if (location.pathname.endsWith('/downloadFileManager.php')) {
                const timeline = hffBrowser.timeline = [];
                let previous = '';
                const rectangle = selector => {
                    const r = document.querySelector(selector)?.getBoundingClientRect();
                    return r ? [r.x,r.y,r.width,r.height] : null;
                };
                function frame(now) {
                    const sample = {
                        width:innerWidth, client:document.documentElement.clientWidth, scroll:[scrollX,scrollY],
                        view:[visualViewport.width,visualViewport.height,visualViewport.scale],
                        shell:rectangle('.hff-top'), body:rectangle('.fm-browser'), tools:rectangle('.fm-browser .more-tools'),
                        status:rectangle('#view-status'), active:document.activeElement?.id || document.activeElement?.tagName,
                        rail:document.documentElement.dataset.rail,
                    };
                    const key = JSON.stringify(sample);
                    if (key !== previous && timeline.length < 24) timeline.push({at:now, ...sample});
                    previous = key;
                    if (now < 3000 && timeline.length < 24) requestAnimationFrame(frame);
                }
                requestAnimationFrame(frame);
            }
        `});
        await viewport(1440, 960);
        await call('Page.navigate', {url: new URL('dashboard.php', base).href});
        await waitPage('login.php', '.login-form');
        if (feature === 'layout-trace') {
            await signIn(fixture.password);
            await waitPage('dashboard.php','.hff-overview');
            const route = 'downloadFileManager/downloadFileManager.php';
            await navigate(route);
            await language('fa',route);
            await preference('theme','system');
            await call('Emulation.setEmulatedMedia',{features:[{name:'prefers-color-scheme',value:'dark'}]});
            await call('Network.setCacheDisabled',{cacheDisabled:true});
            for (const width of [390,1440]) {
                for (const scenario of ['new-navigation','same-url','scrolled-reload']) {
                    await viewport(320,740);
                    await evaluate('document.documentElement.style.fontSize="200%"');
                    await evaluate('document.documentElement.style.removeProperty("font-size")');
                    if (scenario === 'scrolled-reload') await evaluate('scrollTo(0,215)');
                    await viewport(width,850);
                    const before = await evaluate('({scroll:[scrollX,scrollY],url:location.search})');
                    await navigate(route + (scenario === 'new-navigation' ? '?hff_trace=' + width : before.url));
                    await eventually(() => evaluate('hffBrowser.lcp > 0'),'Layout trace paint');
                    await delay(500);
                    report.performance.push({width, scenario, before, ...await evaluate(
                        '({cls:hffBrowser.cls, shifts:hffBrowser.shifts, timeline:hffBrowser.timeline, resources:' +
                        'performance.getEntriesByType("resource").map(r=>[new URL(r.name).pathname,r.responseEnd])})')});
                }
            }
            await finish();
            return;
        }
        if (feature === 'quality-metrics') {
            const measureQuality = require('./performance_browser.cjs');
            report.performance = await measureQuality({call,evaluate,navigate,viewport,capture,eventually,waitPage,signIn}, fixture);
            await finish();
            return;
        }
        if (['file-manager-only','transfers-only','transfer-metrics','tools-only','tool-metrics'].includes(feature)) {
            await signIn(fixture.password);
            await waitPage('dashboard.php','.hff-overview');
            if (feature === 'file-manager-only') await fileManager();
            else {
                const tools = {call,evaluate,navigate,viewport,language,preference,capture,checkLayout,axe,eventually,key,report,base,downloads};
                if (feature === 'tools-only' || feature === 'tool-metrics') {
                    const workflows = require('./media_hosting_browser.cjs');
                    if (feature === 'tools-only') report.tools = await workflows.workflows(tools, fixture.tools);
                    else report.performance = await workflows.measure(tools);
                } else {
                    const transfers = require('./unified_transfer_browser.cjs');
                    if (feature === 'transfers-only') report.transfers = await transfers.workflows(tools,fixture.transfers);
                    else report.performance = await transfers.measure(tools);
                }
            }
            await finish();
            return;
        }
        assert.equal(await evaluate('Boolean(document.querySelector("#hff-shell"))'), false);
        assert.equal(await evaluate('document.querySelector("#username").value'), '');
        assert.equal(await evaluate('document.querySelector(".site-brand bdi").textContent'), fixture.brand);
        assert.ok(await evaluate('document.querySelector(".site-brand img").naturalWidth > 0'));
        assert.ok(await evaluate('document.querySelector("#site-icon").href.includes("/assets/brand/")'));
        await capture('en-system-1440-login');
        await preference('theme', 'dark');
        await navigate('login.php', '.login-form');
        await eventually(() => evaluate('hffBrowser.paint?.scheme === "dark"'), 'persisted first frame');
        assert.equal(await evaluate('hffBrowser.paint.theme'), 'dark');
        await click('#hff-password-toggle');
        assert.equal(await evaluate('document.querySelector("#password").type'), 'text');
        await click('#hff-password-toggle');
        assert.equal(await evaluate('document.querySelector("#password").type'), 'password');
        await signIn('incorrect-fixture');
        await waitPage('login.php', '[data-hff-login-error]');
        assert.equal(await evaluate('document.activeElement.id'), 'hff-login-error');
        await capture('en-dark-1440-login-error');
        await axe('en-dark-login-error');
        await navigate('login.php', '.login-form');
        if (mode === 'matrix' || output) {
            for (const locale of ['en', 'fa']) {
                await language(locale, 'login.php');
                for (const theme of ['light', 'dark']) {
                    await preference('theme', theme);
                    for (const width of (mode === 'matrix' ? [320, 375, 390, 430, 768, 1024, 1280, 1440, 1920] : [1440])) {
                        await viewport(width, 960);
                        await checkLayout([locale, theme, width, 'login'].join('-'), width);
                        if ([320, 390, 1440].includes(width)) await capture([locale, theme, width, 'login'].join('-'));
                    }
                }
            }
        }
        await language('en', 'login.php');
        await preference('theme', 'dark');
        await signIn(fixture.password);
        await waitPage('dashboard.php', '.hff-overview');
        assert.equal(await evaluate('document.documentElement.dataset.theme'), 'dark');
        assert.match(await evaluate('document.title'), /Overview/);
        assert.equal(await evaluate('document.querySelector("[data-shell-route=overview]").getAttribute("aria-current")'), 'page');
        assert.match(await evaluate('document.querySelector("[data-dashboard-recent]").textContent'), /Metadata-only move/);
        assert.equal(await evaluate('localStorage.getItem(' + JSON.stringify('hff.preferences.' + base.pathname + '.theme') + ')'), 'dark');
        report.interactions.push('Unauthenticated redirect, branding, password visibility, error focus, login and persisted first frame');

        await preference('density', 'compact');
        await viewport(1440, 960);
        await navigate('dashboard.php');
        await click('.hff-rail-toggle');
        assert.equal(await evaluate('document.querySelector(".hff-rail-toggle").getAttribute("aria-expanded")'), 'false');
        await click('.hff-rail-toggle');
        await evaluate('document.querySelector(".hff-skip").focus()');
        await key('Enter');
        assert.equal(await evaluate('document.activeElement.id'), 'hff-main');
        await viewport(320, 860);
        await click('.hff-mobile-menu');
        await eventually(() => evaluate('document.activeElement.dataset.shellRoute === "overview"'), 'mobile active link focus');
        await key('Escape');
        assert.ok(await evaluate('document.activeElement.classList.contains("hff-mobile-menu")'));
        assert.equal(await evaluate('document.querySelector(".hff-mobile-menu").getAttribute("aria-expanded")'), 'false');
        await call('Emulation.setTouchEmulationEnabled', {enabled: true, maxTouchPoints: 1});
        assert.ok(await evaluate('document.querySelector(".hff-mobile-menu").getBoundingClientRect().height >= 44'));
        await call('Emulation.setTouchEmulationEnabled', {enabled: false});
        report.interactions.push('Desktop rail, mobile menu focus and Escape, skip link and coarse pointer');

        const routes = await evaluate('Array.from(document.querySelectorAll("[data-shell-route]"),e=>[e.dataset.shellRoute,e.getAttribute("href")])');
        assert.equal(routes.length, 9);
        for (const [section, route] of routes) {
            assert.ok(route.startsWith(base.pathname));
            await navigate(route, '[data-shell-route=' + section + '][aria-current=page]');
            assert.equal(await evaluate('document.documentElement.dataset.density'), 'compact');
        }
        await viewport(1440, 960);
        await navigate('downloadFileManager/downloadFileManager.php', '.file-table');
        report.density = {};
        for (const density of ['comfortable', 'compact']) {
            await preference('density', density);
            report.density[density] = await evaluate(`Math.min(...Array.from(
                document.querySelectorAll('.file-table tbody tr'), row => row.getBoundingClientRect().height))`);
        }
        if (report.density.comfortable < 51.5 || report.density.compact < 43.5 ||
            report.density.compact >= report.density.comfortable) {
            const geometry = await evaluate(`(() => {
                const row = document.querySelector('.file-table tbody tr');
                return {token:getComputedStyle(row).getPropertyValue('--row'),coarse:matchMedia('(pointer:coarse)').matches,
                    cells:Array.from(row.cells,cell=>({height:cell.getBoundingClientRect().height,
                        children:Array.from(cell.children,e=>[e.tagName,e.getBoundingClientRect().height])}))};
            })()`);
            assert.fail('Rendered File Manager row heights: ' + JSON.stringify({values:report.density,geometry}));
        }
        assert.ok(await evaluate('document.querySelector(".file-table").textContent.includes("review-synthetic-file.mkv")'));
        await viewport(320, 860);
        await click('[data-command=mkdir]');
        assert.ok(await evaluate('Boolean(document.querySelector("dialog[open]"))'));
        await capture('en-dark-320-file-dialog');
        await key('Escape');
        await eventually(() => evaluate('!document.querySelector("dialog[open]")'), 'native modal dismiss');
        assert.equal(await evaluate('document.activeElement.dataset.command'), 'mkdir');
        report.interactions.push('All nine operational URLs, persisted density, mixed names and existing dialog focus');

        if (feature === 'file-manager') await fileManager();
        const widths = mode === 'matrix' ? [320, 375, 390, 430, 768, 1024, 1280, 1440, 1920] : [320, 390, 1440];
        for (const [locale, theme, density] of [['en','light','comfortable'], ['en','dark','compact'], ['fa','light','comfortable'], ['fa','dark','compact']]) {
            await navigate('dashboard.php');
            await language(locale, 'dashboard.php');
            await preference('theme', theme);
            await preference('density', density);
            for (const [section, route] of routes) {
                if (mode !== 'matrix' && !['overview','files','uploads','diagnostics'].includes(section)) continue;
                await navigate(route);
                if (section === 'uploads') {
                    await eventually(() => evaluate('Boolean(document.querySelector(".upload-card"))'), 'committed upload row');
                }
                for (const width of widths) {
                    await viewport(width, 960);
                    const name = [locale, theme, width, section].join('-');
                    await checkLayout(name, width);
                    if ([390, 1440].includes(width) || (width === 320 && ['overview','files','uploads'].includes(section))) await capture(name);
                    if (section === 'overview' && [390, 1440].includes(width)) await axe(name);
                }
            }
        }
        await navigate('dashboard.php');
        await preference('theme', 'system');
        for (const scheme of ['light', 'dark']) {
            await call('Emulation.setEmulatedMedia', {features: [{name:'prefers-color-scheme',value:scheme}]});
            await navigate('dashboard.php');
            await eventually(() => evaluate('hffBrowser.paint?.scheme === ' + JSON.stringify(scheme)), 'system first frame');
            await capture('fa-system-' + scheme + '-overview');
        }
        await viewport(720, 880);
        await evaluate('document.documentElement.style.fontSize="125%"');
        await checkLayout('fa-system-720-overview-125pct-text', 720);
        report.interactions.push('System theme first frame in both schemes and enlarged-text reflow');
        await call('Network.setCacheDisabled', {cacheDisabled: true});
        for (const width of [390, 1440]) await measure('dashboard', width);
        await click('.hff-logout button');
        await waitPage('login.php?logout=success', '.success-msg');
        assert.equal(await evaluate('document.documentElement.dataset.theme'), 'system');
        assert.equal(await evaluate('document.documentElement.lang'), 'fa');
        await axe('fa-system-login');
        for (const width of [390, 1440]) await measure('login', width);
        report.interactions.push('POST logout with valid CSRF and preserved preferences');
        await finish();
    } finally {
        if (chrome.exitCode === null) {
            const closed = new Promise(resolve => chrome.once('exit', resolve));
            if (socket?.readyState === WebSocket.OPEN) {
                socket.send(JSON.stringify({id: 2147483647, method: 'Browser.close'}));
                await Promise.race([closed, delay(3500)]);
            }
            if (chrome.exitCode === null) chrome.kill();
            await Promise.race([closed, delay(2200)]);
        }
        socket?.close();
    }
}

main().catch(error => { console.error(error.stack); process.exitCode = 1; });
