'use strict';

const assert = require('node:assert/strict');
const {setTimeout: delay} = require('node:timers/promises');

const downloadPage = 'remote-downloader.php';
const uploadPage = 'downloadFileManager/uploads.php';
const operationsPage = 'downloadFileManager/operations.php';
const trashPage = operationsPage + '?tab=trash';
const pages = {downloads:downloadPage,uploads:uploadPage,operations:operationsPage,trash:trashPage};

async function measure(ui) {
    const {call,evaluate,navigate,viewport,eventually,base,checkLayout,capture} = ui;
    await evaluate('localStorage.setItem(' + JSON.stringify(new URL(downloadPage,base).pathname + ':filmbaz-job') + ',"dashboard-paused")');
    await call('Network.setCacheDisabled',{cacheDisabled:true});
    const samples = [];
    for (const [page,route] of Object.entries(pages)) {
        for (const width of [390,1440]) {
            await viewport(width,950);
            await navigate(route);
            if (page === 'downloads') await eventually(() => evaluate('document.querySelector("#jobSelect").options.length > 10'),'Download history rendered');
            if (page === 'uploads') await eventually(() => evaluate('document.querySelectorAll(".upload-card").length >= 5'),'Upload history rendered');
            await eventually(() => evaluate('hffBrowser.lcp > 0'),page + ' LCP');
            await delay(350);
            const result = await evaluate(`(() => {
                const navigation = performance.getEntriesByType('navigation')[0];
                const resources = performance.getEntriesByType('resource');
                return {
                    lcp:hffBrowser.lcp,cls:hffBrowser.cls,shifts:hffBrowser.shifts,ttfb:navigation.responseStart,
                    dom:document.querySelectorAll('*').length,requests:resources.length + 1,
                    scriptCssBytes:resources.filter(e=>/\\.(?:js|css)$/.test(e.name)).reduce((n,e)=>n+e.encodedBodySize,0),
                    reads:resources.filter(e=>/[?&](?:action=(?:progress|jobs)|view=live)/.test(e.name)).length
                };
            })()`);
            await checkLayout('metrics-' + page + '-' + width,width);
            await capture('metrics-' + page + '-' + width);
            samples.push({page,width,...result});
        }
    }
    return samples;
}

async function workflows(ui,fixture) {
    const {call,evaluate,navigate,viewport,language,preference,capture,checkLayout,axe,eventually,key,report,base} = ui;
    await call('Browser.grantPermissions',{origin:base.origin,permissions:['clipboardReadWrite','clipboardSanitizedWrite']});
    await call('Emulation.setFocusEmulationEnabled',{enabled:true});
    const results = {mobile:[],desktop:[],interaction:[]};
    const exists = selector => evaluate('Boolean(document.querySelector(' + JSON.stringify(selector) + '))');
    const quote = JSON.stringify;
    async function wait(selector,label = selector) {
        try {
            await eventually(() => exists(selector),label);
        } catch (error) {
            const detail = await evaluate(`({
                path:location.pathname + location.search, status:document.querySelector('#statusText,#upload-notice,.alert')?.textContent,
                error:document.querySelector('#errorMsg,.upload-error:not([hidden])')?.textContent,
                dialog:[...document.querySelectorAll('dialog[open]')].map(e=>e.id),
                job:document.querySelector('#download-state,.queue-card,.upload-card')?.dataset.state
            })`);
            await capture('workflow-failure');
            throw new Error(error.message + ' ' + JSON.stringify(detail));
        }
    }

    async function field(selector,value) {
        await evaluate(`(() => {
            const el = document.querySelector(${quote(selector)});
            el.value = ${quote(value)};
            el.dispatchEvent(new Event('input',{bubbles:true}));
            el.dispatchEvent(new Event('change',{bubbles:true}));
        })()`);
    }

    async function tap(selector) {
        const coordinates = await evaluate(`(() => {
            const el = document.querySelector(${quote(selector)});
            if (!el || el.disabled || !el.getClientRects().length) throw new Error('Unavailable: ' + ${quote(selector)});
            el.scrollIntoView({block:'center',inline:'center'});
            const bounds = el.getBoundingClientRect();
            const x = Math.round(bounds.left + bounds.width/2);
            const y = Math.round(bounds.top + bounds.height/2);
            const hit = document.elementFromPoint(x,y);
            if (!el.contains(hit)) throw new Error('Tap covered: ' + ${quote(selector)} + ' ' + hit?.outerHTML.slice(0,160));
            return {x,y};
        })()`);
        await call('Input.dispatchTouchEvent',{type:'touchStart',touchPoints:[coordinates]});
        await call('Input.dispatchTouchEvent',{type:'touchEnd',touchPoints:[]});
    }

    async function chooseFolder(trigger,name) {
        await tap(trigger);
        const open = '#transfer-picker[open]';
        await wait(open + ' [data-picker-folders] button');
        const index = await evaluate(`[...document.querySelectorAll('[data-picker-folders] button')].findIndex(e => e.textContent === ${quote(name)})`);
        assert.ok(index >= 0,'Target is visible in the folder picker');
        await tap(open + ' [data-picker-folders] li:nth-child(' + (index + 1) + ') button');
        await eventually(() => evaluate(`document.querySelector('[data-picker-path]').textContent === ${quote(name)}`),name);
        await tap(open + ' [data-picker-use]');
        await eventually(async () => !(await exists(open)),'Folder dialog closed');
    }

    async function fileInput(selector,file) {
        const {root} = await call('DOM.getDocument');
        const {nodeId} = await call('DOM.querySelector',{nodeId:root.nodeId,selector});
        assert.ok(nodeId,selector);
        await call('DOM.setFileInputFiles',{nodeId,files:[file]});
    }

    async function jobState(job,state) {
        const card = '[data-queue-id=' + quote(job) + ']';
        await wait(card + '[data-state=' + quote(state) + ']');
        return card;
    }

    function jobRoute(job) { return operationsPage + '?job=' + encodeURIComponent(job); }

    async function postNavigation(selector,label) {
        const prior = await evaluate('performance.timeOrigin');
        await tap(selector);
        await eventually(() => evaluate('performance.timeOrigin !== ' + prior +
            ' && document.readyState === "complete" && Boolean(document.querySelector("#hff-main"))'),label);
    }

    async function completeJob(job,terminal = 'completed') {
        await navigate(jobRoute(job),'.queue-card');
        const card = '[data-queue-id=' + quote(job) + ']';
        for (let step = 0; step < 12; step++) {
            const state = await evaluate(`document.querySelector(${quote(card)})?.dataset.state`);
            if (state === terminal) return;
            assert.ok(['queued','running'].includes(state),'Unexpected job status ' + state);
            await postNavigation(card + ' button[value=step]','Queue step result');
        }
        assert.fail('Fixture did not reach ' + terminal);
    }

    async function matchingJob(target,type) {
        return eventually(() => evaluate(`(async () => {
            const response = await fetch(${quote(new URL(operationsPage + '?view=live',base).href)});
            const html = new DOMParser().parseFromString(await response.text(),'text/html');
            const cards = [...html.querySelectorAll('.queue-card')];
            return cards.find(card => card.dataset.state === 'queued' &&
                card.textContent.includes(${quote(target)}) &&
                card.querySelector('form [name=job_id]') &&
                card.querySelector('h2').textContent.trim() === FilmBaz.t(${quote(type)}))?.dataset.queueId;
        })()`),'Find queued ' + type + ' job');
    }

    // Let the first real browser-assisted step finish, then hold the next POST
    // before it reaches PHP so the touch test can pause at a durable checkpoint.
    async function gateDownload() {
        await evaluate(`(() => {
            const fetchReal = window.fetch;
            window.stepGate = {sent:0,limit:1,held:0};
            window.fetch = async (input,options) => {
                if (!String(input).startsWith('api.php?action=step')) return fetchReal(input,options);
                if (stepGate.sent >= stepGate.limit) {
                    stepGate.held++;
                    try {
                        while (stepGate.sent >= stepGate.limit) {
                            if (options.signal.aborted) throw new DOMException('timeout','AbortError');
                            await new Promise(resolve => setTimeout(resolve,35));
                        }
                    } finally { stepGate.held--; }
                }
                stepGate.sent++;
                return fetchReal(input,options);
            };
        })()`);
    }

    async function gateUpload() {
        await evaluate(`(() => {
            const original = XMLHttpRequest.prototype.send;
            window.putGate = {sent:0,release:false,held:0};
            XMLHttpRequest.prototype.send = function(body) {
                if (!(body instanceof Blob)) return original.call(this,body);
                if (putGate.sent++ === 1 && !putGate.release) {
                    putGate.held++;
                    const xhr = this;
                    const timer = setInterval(() => {
                        if (!putGate.release) return;
                        clearInterval(timer);
                        putGate.held--;
                        original.call(xhr,body);
                    },35);
                } else return original.call(this,body);
            };
        })()`);
    }

    for (const [width,locale,theme] of [[320,'en','light'],[390,'fa','dark']]) {
        const target = 'transfer-' + width;
        await navigate(downloadPage);
        await language(locale,downloadPage);
        await preference('theme',theme);
        await preference('density',width === 320 ? 'comfortable' : 'compact');
        await call('Emulation.setTouchEmulationEnabled',{enabled:true,maxTouchPoints:5});
        await viewport(width,850);
        await gateDownload();
        await tap('#newDownload');
        await chooseFolder('#downloadPicker',target);
        await field('#url',fixture.origin + '/filename-header-only');
        await eventually(() => evaluate('document.querySelector("#file_name").value === "synthetic-video.mkv"'),
            'Filename from GET response headers after HEAD rejection');
        await field('#file_name','mobile-remote-' + width + '.mkv');
        await field('#url',fixture.origin + '/media.mkv');
        await new Promise(resolve => setTimeout(resolve, 800));
        assert.equal(await evaluate('document.querySelector("#file_name").value'), 'mobile-remote-' + width + '.mkv');
        await field('#sha256',fixture.sha);
        await capture('download-create-' + width);
        await tap('#submitBtn');
        await eventually(() => evaluate('document.querySelector("#progressBar").value > 0 && stepGate.sent >= 1'),'Durable first download checkpoint');
        await capture('download-active-' + width);
        await tap('#pauseBtn');
        await wait('#download-state[data-state=paused]');
        await capture('download-paused-' + width);
        await evaluate('stepGate.limit = Infinity');
        await eventually(() => evaluate('stepGate.held === 0'),'Held browser request released after pause');
        await tap('#submitBtn');
        await wait('#download-state[data-state=completed]');
        await wait('.result-link');
        assert.ok(await evaluate('document.querySelector(".result-link").pathname.includes(' + quote('/' + target + '/') + ')'));
        await tap('#download-links button');
        await eventually(() => evaluate(`document.querySelector('#statusText').textContent === FilmBaz.t("لینک کپی شد.")`),'Published link copied');
        assert.equal(await evaluate('navigator.clipboard.readText()'),await evaluate('document.querySelector(".result-link").href'));
        await axe('transfers-download-' + width);
        await capture('download-complete-' + width);

        await navigate(uploadPage);
        await chooseFolder('#upload-picker',target);
        await gateUpload();
        const local = fixture.files[width].upload;
        await fileInput('#upload-files',local);
        await wait('#upload-local [data-state=pending]');
        await capture('upload-selection-' + width);
        await tap('#upload-start');
        await eventually(() => evaluate('putGate.held === 1 && Boolean(document.querySelector(".upload-card[data-state=uploading]"))'),'Second real PUT held at browser');
        const card = await evaluate(`(() => {
            const heading = [...document.querySelectorAll('.upload-card h3')].find(item => item.textContent === ${quote('mobile-upload-' + width + '.mkv')});
            return heading.closest('.upload-card').dataset.uploadId;
        })()`);
        const row = '.upload-card[data-upload-id=' + quote(card) + ']';
        await tap(row + ' summary');
        await capture('upload-active-' + width);
        await tap(row + ' [data-upload-action=pause]');
        await evaluate('putGate.release = true');
        await wait(row + '[data-state=paused]');
        assert.ok(await exists(row + ' details[open]'),'Upload details stay expanded during progress');
        await call('Page.reload');
        await wait(row + '[data-state=paused] input[type=file]');
        await capture('upload-resume-' + width);
        await fileInput(row + ' input[type=file]',fixture.files[width].wrong);
        await wait(row + ' .upload-error:not([hidden])','Different file rejected before resume');
        await fileInput(row + ' input[type=file]',local);
        await wait(row + '[data-state=completed], ' + row + '[data-state=verifying], ' + row + '[data-state=finalizing]');
        if (!(await exists(row + '[data-state=completed]'))) {
            await capture('upload-server-verification-' + width);
            for (let attempt = 0; attempt < 8 && !(await exists(row + '[data-state=completed]')); attempt++) {
                await wait(row + '[data-state=completed], ' + row + ' [data-upload-action=step]:not(:disabled)','Upload finalizer available');
                if (await exists(row + '[data-state=completed]')) break;
                await tap(row + ' [data-upload-action=step]');
                await delay(300);
            }
        }
        await wait(row + '[data-state=completed] a[href]');
        await capture('upload-completed-' + width);
        await axe('transfers-upload-' + width);

        await navigate(jobRoute(fixture.inventory),'.queue-card');
        await wait('.queue-card[data-phase=scan_move] [data-operation-inventory]');
        await capture('operation-inventory-' + width);
        const {move,merge} = fixture.jobs[width];
        await navigate(jobRoute(move),'.queue-card');
        const moveCard = await jobState(move,'queued');
        await capture('operation-queued-' + width);
        await postNavigation(moveCard + ' [value=pause]','Pause queued move');
        await jobState(move,'paused');
        await postNavigation(moveCard + ' [value=resume]','Resume queued move');
        await completeJob(move);
        await wait(moveCard + ' .transfer-phase');
        const inventory = await evaluate(`Number(document.querySelector(${quote(moveCard + ' [data-operation-inventory]')})?.dataset.operationInventory)`);
        assert.ok(inventory,'The real move reports inventory metrics');
        await capture('operation-move-completed-' + width);
        await completeJob(merge,'partially_completed');
        await capture('operation-merge-' + width);
        const partial = await jobState(merge,'partially_completed');
        assert.ok(await evaluate(`document.querySelector(${quote(partial)}).textContent.includes(FilmBaz.t("transfer.skippedFiles"))`));
        await navigate(jobRoute(fixture.recovery),'.queue-card');
        await jobState(fixture.recovery,'recovery_required');
        await capture('operation-recovery-' + width);
        await axe('transfers-operations-' + width);

        await navigate(trashPage,'#trash-selection');
        await capture('trash-list-' + width);
        const trash = fixture.jobs[width];
        await tap('#trash-selection input[value=' + quote(trash.restore) + ']');
        await tap('#trash-selection details > summary');
        await chooseFolder('#restore-pick-folder',target);
        await capture('trash-restore-' + width);
        await postNavigation('#trash-selection button[value=restore]','Restore submission');
        await completeJob(await matchingJob(target + '/restore-' + width + '.mkv','بازیابی از سطل زباله'));
        await navigate(trashPage,'#trash-selection');
        await tap('#trash-selection input[value=' + quote(trash.purge) + ']');
        await postNavigation('#trash-selection button[value=review_purge]','Signed purge review');
        await wait('#trash-purge-dialog[open] #trash-confirm-title');
        await capture('trash-purge-' + width);
        await axe('transfers-trash-purge-' + width);
        await postNavigation('#trash-purge-dialog button[value=purge]','Purge submission');
        await completeJob(await matchingJob('purge-' + width + '.mkv','حذف دائمی'));
        results.mobile.push({width,locale,theme,verified:['download picker, committed checkpoint, pause, resume, published link',
            'upload picker, local queue, pause, reload, wrong-content rejection, same-file resume, verified publication',
            'operation pause and resume, inventory facts, partial merge, recovery status',
            'Trash selection, alternate destination, restore, signed purge']});
    }

    await navigate(downloadPage);
    await language('en',downloadPage);
    await viewport(320,850);
    await gateDownload();
    await evaluate('stepGate.limit = 0');
    await tap('#newDownload');
    await field('#file_name','mobile-unknown.mkv');
    await field('#url',fixture.origin + '/chunked');
    await tap('#submitBtn');
    await wait('#download-inspector:not([hidden]) #progressBar:not([value])');
    await capture('download-unknown-320');
    await evaluate('stepGate.limit = Infinity');
    await wait('#download-state[data-state=completed]');
    await tap('#newDownload');
    await field('#file_name','mobile-expired.mkv');
    await field('#url',fixture.origin + '/signed.mkv?signature=expired-fixture');
    await field('#sha256',fixture.sha);
    await tap('#submitBtn');
    await wait('#download-state[data-state=source_expired]');
    await capture('download-expired-320');
    await field('#url',fixture.origin + '/signed.mkv?signature=renewed-fixture');
    await tap('#submitBtn');
    await wait('#download-state[data-state=completed]');
    results.mobile.push({width:320,verified:['unknown size before valid framed publication','origin denies expired source, verified replacement publishes']});

    await call('Emulation.setTouchEmulationEnabled',{enabled:false});
    await viewport(1440,900);
    const searchStart = Date.now();
    await field('#download-query','mobile-expired');
    await eventually(() => evaluate('document.querySelectorAll("[data-download-record]").length === 1'),'Filter existing download records');
    results.interaction.push({name:'filter download records',ms:Date.now() - searchStart});
    results.desktop.push('multi-download listing, bounded pages, filename search');
    const widths = [320,375,390,430,768,1024,1280,1440,1920];
    for (const locale of ['en','fa']) {
        await navigate(downloadPage);
        await language(locale,downloadPage);
        for (const theme of ['light','dark','system']) {
            await preference('theme',theme);
            await preference('density',theme === 'dark' ? 'compact' : 'comfortable');
            if (theme === 'system') {
                await call('Emulation.setEmulatedMedia',{features:[{name:'prefers-color-scheme',value:'dark'}]});
                assert.equal(await evaluate('getComputedStyle(document.documentElement).colorScheme'),'dark');
            }
            for (const [page,route] of Object.entries(pages)) {
                await navigate(route);
                const selectedWidths = theme === 'system' ? [320,390,1440] : widths;
                for (const width of selectedWidths) {
                    await viewport(width,900);
                    await checkLayout([locale,theme,width,page].join('-'),width);
                    if ([390,1440].includes(width)) await capture([locale,theme,width,page].join('-'));
                }
                await viewport(568,320);
                await checkLayout([locale,theme,'landscape',page].join('-'),568);
                if (theme === 'system') {
                    await evaluate('document.documentElement.style.fontSize="200%"');
                    await viewport(320,740);
                    await checkLayout([locale,'zoom',page].join('-'),320);
                    await evaluate('document.documentElement.style.removeProperty("font-size")');
                }
            }
        }
    }
    await key('Escape');
    results.layouts = report.layouts.length;
    return results;
}

module.exports = {measure,workflows};
