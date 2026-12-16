'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs/promises');
const path = require('node:path');
const {spawn} = require('node:child_process');
const {setTimeout: delay} = require('node:timers/promises');

async function waitFor(probe, description) {
    const deadline = Date.now() + 25000;
    while (Date.now() < deadline) {
        const result = await probe().catch(() => undefined);
        if (result) return result;
        await delay(120);
    }
    throw new Error('Timed out waiting for ' + description);
}

async function run() {
    const [, , url, executable, profile, screenshots] = process.argv;
    const origin = new URL(url);
    assert.equal(origin.hostname, '127.0.0.1');
    let input = '';
    for await (const chunk of process.stdin) input += chunk;
    const {password, brand, brandLocale} = JSON.parse(input);
    const chrome = spawn(executable, [
        '--headless', '--no-first-run', '--disable-background-networking', '--disable-crash-reporter', '--disable-breakpad',
        '--no-proxy-server', '--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE 127.0.0.1',
        '--remote-debugging-port=0', '--user-data-dir=' + profile, 'about:blank',
    ], {stdio: 'ignore'});
    let socket;
    try {
        const port = await waitFor(async () => (await fs.readFile(path.join(profile, 'DevToolsActivePort'), 'utf8')).split('\n')[0],
            'the local Chrome DevTools port');
        const targets = await (await fetch('http://127.0.0.1:' + port + '/json/list')).json();
        socket = new WebSocket(targets.find(target => target.type === 'page').webSocketDebuggerUrl);
        await new Promise((resolve, reject) => {
            socket.addEventListener('open', resolve, {once: true});
            socket.addEventListener('error', reject, {once: true});
        });
        const pending = new Map();
        const errors = [];
        let sequence = 0;
        socket.addEventListener('message', event => {
            const message = JSON.parse(event.data);
            if (message.method === 'Runtime.exceptionThrown') errors.push(message.params.exceptionDetails.text);
            const receiver = pending.get(message.id);
            if (!receiver) return;
            pending.delete(message.id);
            if (message.error) receiver.reject(new Error(message.error.message));
            else receiver.resolve(message.result);
        });
        function command(method, params = {}) {
            const id = ++sequence;
            return new Promise((resolve, reject) => {
                pending.set(id, {resolve, reject});
                socket.send(JSON.stringify({id, method, params}));
            });
        }
        async function evaluate(expression) {
            const result = await command('Runtime.evaluate', {expression, returnByValue: true});
            if (result.exceptionDetails) throw new Error('Browser evaluation failed: ' + result.exceptionDetails.text);
            return result.result.value;
        }
        async function navigate(page, selector) {
            const target = new URL(page, origin).href;
            await command('Page.navigate', {url: target});
            await waitFor(() => evaluate('location.href === ' + JSON.stringify(target)
                + ' && document.readyState === "complete" && Boolean(document.querySelector(' + JSON.stringify(selector) + '))'), page);
        }
        async function language(locale) {
            const selector = '.locale-selector button[value=' + locale + ']';
            await evaluate('document.querySelector(' + JSON.stringify(selector) + ').click()');
            await waitFor(async () => await evaluate('document.readyState === "complete" && document.documentElement.lang === '
                + JSON.stringify(locale)), 'language ' + locale);
            assert.equal(await evaluate('document.documentElement.dir'), locale === 'fa' ? 'rtl' : 'ltr');
        }
        async function viewport(width, height) {
            await command('Emulation.setDeviceMetricsOverride', {width, height, deviceScaleFactor: 1, mobile: false});
            await waitFor(async () => await evaluate('window.innerWidth') === width, 'viewport ' + width);
        }
        async function capture(name) {
            await assertViewport(name);
            if (!screenshots) return;
            const result = await command('Page.captureScreenshot', {format: 'png', fromSurface: true});
            await fs.writeFile(path.join(screenshots, name + '.png'), Buffer.from(result.data, 'base64'));
        }
        async function assertViewport(name) {
            const layout = await evaluate(`(() => {
                if (document.documentElement.scrollWidth <= innerWidth + 2) return null;
                const outside = Array.from(document.querySelectorAll('body *')).flatMap(element => {
                    const rect = element.getBoundingClientRect();
                    if (!rect.width || (rect.left >= -2 && rect.right <= innerWidth + 2)) return [];
                    const side = Math.max(-rect.left, rect.right - innerWidth);
                    return [{tag: element.tagName, name: element.id || String(element.className), side,
                        left: Math.round(rect.left), right: Math.round(rect.right), width: Math.round(rect.width)}];
                }).sort((a, b) => b.side - a.side).slice(0, 12);
                return {width: innerWidth, scroll: document.documentElement.scrollWidth, outside};
            })()`);
            assert.equal(layout, null, 'horizontal overflow on ' + name + ': ' + JSON.stringify(layout));
        }
        await command('Runtime.enable');
        await viewport(1440, 900);
        if (screenshots) await fs.mkdir(screenshots, {recursive: true});
        await navigate('login.php', '.login-form');
        assert.equal(await evaluate('document.documentElement.lang + "/" + document.documentElement.dir'), 'en/ltr');
        assert.match(await evaluate('document.querySelector(".login-box h1").textContent'), /Sign in/);
        if (brand) {
            if (brandLocale === 'fa') await language('fa');
            assert.equal(await evaluate('document.querySelector(".site-brand bdi").textContent'), brand);
            assert.ok((await evaluate('document.title')).startsWith(brand + ' — '));
            await waitFor(() => evaluate(`Boolean(document.querySelector('.site-brand img')?.naturalWidth)
                && document.querySelector('.site-brand img').getAttribute('src').includes('/site-branding/')
                && document.querySelector('#site-icon').href.includes('/site-branding/')`), 'custom logo and icon');
            await capture('branding-' + brandLocale);
            return;
        }
        await capture('login-en');
        await language('fa');
        await capture('login-fa');
        await evaluate('document.querySelector("#username").value = "admin";'
            + 'document.querySelector("#password").value = ' + JSON.stringify(password)
            + '; document.querySelector(".login-form").requestSubmit();');
        await waitFor(() => evaluate('document.readyState === "complete" && Boolean(document.querySelector(".hff-overview"))'), 'signed-in Overview');
        await navigate('remote-downloader.php', '#downloadForm');
        assert.equal(await evaluate('document.documentElement.lang'), 'fa');
        await capture('downloader-fa');
        await language('en');
        await capture('downloader-en');
        for (const [page, selector, name] of [
            ['downloadFileManager/downloadFileManager.php?path=Demo', '.file-table', 'file-manager'],
            ['downloadFileManager/uploads.php', '.top-bar', 'uploads'],
            ['downloadFileManager/operations.php', '.top-bar', 'operations'],
            ['downloadFileManager/operations.php?tab=trash', '.top-bar', 'trash'],
            ['downloadFileManager/library.php', '.media-library', 'media-library'],
            ['optimizer.php', '.optimizer', 'optimizer'],
        ]) {
            await navigate(page, selector);
            assert.equal(await evaluate('document.documentElement.dir'), 'ltr');
            await capture(name);
            await language('fa');
            assert.equal(await evaluate('document.documentElement.dir'), 'rtl');
            await viewport(390, 844);
            await assertViewport(name + ' in Persian on mobile');
            if (name === 'file-manager') await capture('mobile');
            await language('en');
            await assertViewport(name + ' in English on mobile');
            await viewport(1440, 900);
        }
        await navigate('hosting-diagnostics.php', '.diagnostics');
        assert.match(await evaluate('document.querySelector(".diagnostics h1").textContent'), /Hosting Diagnostics/);
        await language('fa');
        assert.deepEqual(errors, []);
        console.log('Chrome sign-in, language switching, authenticated pages and both mobile directions verified.');
    } finally {
        if (chrome.exitCode === null) {
            const exited = new Promise(resolve => chrome.once('exit', resolve));
            if (socket?.readyState === WebSocket.OPEN) {
                socket.send(JSON.stringify({id: 2147483647, method: 'Browser.close'}));
                await Promise.race([exited, delay(5000)]);
            }
            if (chrome.exitCode === null) {
                chrome.kill();
                await Promise.race([exited, delay(3000)]);
            }
        }
        if (socket) socket.close();
    }
}

run().catch(error => {
    console.error(error.message);
    process.exitCode = 1;
});
