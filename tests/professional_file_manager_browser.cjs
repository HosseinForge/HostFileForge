'use strict';

const assert = require('node:assert/strict');

module.exports = async function testFileManager(ui, password) {
    const {call, evaluate, navigate, viewport, language, preference, capture, checkLayout, axe, eventually, key, report} = ui;
    const route = 'downloadFileManager/downloadFileManager.php';
    const listing = path => route + '?' + new URLSearchParams({path});
    const row = path => 'tr[data-path=' + JSON.stringify(path) + ']';
    const active = '#operation-dialog[open]';
    const sm = '#selection-status';
    const results = {mobile:[], desktop:[], layout:[], performance:[], bulk:[]};
    const exists = selector => evaluate('Boolean(document.querySelector(' + JSON.stringify(selector) + '))');
    async function wait(selector, description = selector) {
        try {
            await eventually(() => exists(selector),description);
        } catch (error) {
            const state = await evaluate(`({
                path:location.pathname + location.search, current:document.querySelector('#current-path')?.dataset.path,
                status:document.querySelector('#view-status:not([hidden])')?.textContent,
                dialogs:[...document.querySelectorAll('dialog[open]')].map(e=>e.id),
                listing:document.querySelector('#file-view')?.textContent.trim().slice(0,500),
                feedback:document.querySelector('#operation-status')?.textContent
            })`);
            await capture('workflow-failure');
            throw new Error(error.message + ' ' + JSON.stringify(state));
        }
    }
    const field = async (selector, value) => {
        await evaluate(`(() => {
            const field = document.querySelector(${JSON.stringify(selector)});
            field.value = ${JSON.stringify(value)};
            field.dispatchEvent(new Event('input',{bubbles:true}));
            field.dispatchEvent(new Event('change',{bubbles:true}));
        })()`);
    };
    async function point(selector) {
        return evaluate(`(() => {
            const element = document.querySelector(${JSON.stringify(selector)});
            if (!element || element.disabled || !element.getClientRects().length) throw new Error('Unavailable control');
            element.scrollIntoView({block:'center',inline:'center'});
            const rect = element.getBoundingClientRect();
            const x = Math.round(rect.left + rect.width/2);
            const y = Math.round(rect.top + rect.height/2);
            const hit = document.elementFromPoint(x,y);
            if (!element.contains(hit)) throw new Error('Covered by ' + (hit?.outerHTML.slice(0,160) || 'viewport edge') +
                ' at ' + [x,y].join(',') + ' in ' + [innerWidth,innerHeight].join('x'));
            return {x,y};
        })()`);
    }
    async function tap(selector) {
        const coordinates = await point(selector).catch(error => { throw new Error('Tap ' + selector + ': ' + error.message); });
        assert.ok(coordinates.y >= 0, 'Tap exposed: ' + selector);
        await call('Input.dispatchTouchEvent',{type:'touchStart',touchPoints:[coordinates]});
        await call('Input.dispatchTouchEvent',{type:'touchEnd',touchPoints:[]});
    }
    async function mouse(selector, button = 'left') {
        const coordinates = await point(selector);
        for (const type of ['mousePressed','mouseReleased']) {
            await call('Input.dispatchMouseEvent',{type,button,clickCount:1,...coordinates});
        }
    }
    async function chooseDestination(folder) {
        await tap('#operation-content .fm-picker + button');
        await wait('.fm-picker-list li button');
        const index = await evaluate(`[...document.querySelectorAll('.fm-picker-list li button')]
            .findIndex(e => e.textContent === ${JSON.stringify(folder)})`);
        assert.ok(index >= 0,'Destination visible in bounded browser');
        await tap('.fm-picker-list li:nth-child(' + (index + 1) + ') button');
        await eventually(() => evaluate(`document.querySelector('.fm-picker > p')?.textContent.endsWith('/' + ${JSON.stringify(folder)})`),'Nested picker destination');
        await tap('.fm-picker > .fm-controls button:last-child');
    }
    async function completeJob(jobHref, expected = 'completed') {
        await navigate(jobHref,'.queue-card');
        const job = new URL(jobHref,'http://127.0.0.1').searchParams.get('job');
        const card = '[data-queue-id=' + JSON.stringify(job) + ']';
        for (let attempt = 0; attempt < 8; attempt++) {
            const state = await evaluate(`document.querySelector(${JSON.stringify(card)})?.dataset.state`);
            if (state === expected) return;
            assert.ok(['queued','running'].includes(state), 'Expected resumable queue state, saw ' + state);
            const marker = await evaluate('performance.timeOrigin');
            await tap(card + ' button[value=step]');
            await eventually(() => evaluate('performance.timeOrigin !== ' + marker + ' && document.readyState === "complete"'), 'Operation tick');
        }
        assert.fail('Small queued job should complete');
    }
    async function lastJob() {
        const details = await eventually(() => evaluate('document.querySelector("#operation-content a[href*=\x27?job=\x27]")?.href'),'Queued row result');
        return new URL(details).pathname + new URL(details).search;
    }
    async function closeOperation() {
        await tap('#operation-close');
        await eventually(async () => !(await exists(active)),'Operation dialog closed');
    }
    async function openMenu(file) {
        await wait('#file-view:not([aria-busy="true"]) ' + file, 'Stable listing before opening row menu');
        await tap(file + ' summary');
        await wait(file + ' .fm-row-menu:popover-open','Touch row menu for ' + file);
    }

    for (const [width, locale, theme] of [[320,'en','light'],[390,'fa','dark']]) {
        await navigate(route);
        await language(locale,route);
        await preference('theme',theme);
        await preference('density',width === 320 ? 'comfortable' : 'compact');
        await call('Emulation.setTouchEmulationEnabled',{enabled:true,maxTouchPoints:5});
        await viewport(width,850);
        await tap('.hff-logout button');
        await wait('#username', 'Touch logout returns to sign in');
        await field('#username','admin');
        await field('#password',password);
        await tap('.login-form button[type=submit]');
        await wait('.hff-overview', 'Touch sign in opens dashboard');
        await navigate(route);
        const work = 'work-' + width;
        const alpha = row(work + '/alpha.srt');
        const beta = row(work + '/گزارش-beta.srt');
        await tap('#show-folders');
        await wait('#fm-folder-dialog[open] [data-fm-path="' + work + '"]');
        await capture('workflow-' + width + '-folders');
        await tap('#fm-folder-dialog [data-fm-path="' + work + '"]');
        await wait(alpha);
        await checkLayout('touch-' + width + '-initial',width);
        await axe('touch-' + width + '-files');
        await tap('[data-command=mkdir]');
        await field('#operation-content [name=new_name]','destination');
        await tap('#operation-confirm');
        await wait('#operation-content li');
        await eventually(() => evaluate('document.querySelector("#operation-confirm").hidden'), 'Create folder result');
        await closeOperation();
        await wait(row(work + '/destination'));
        await tap(row(work + '/destination') + ' .folder');
        await wait('.empty [data-command=mkdir]');
        await capture('workflow-' + width + '-empty');
        await tap('.up-link');
        await wait(alpha);
        const paged = 'pagination-' + width;
        const pageOne = row(paged + '/entry-00.srt');
        const pageTwo = row(paged + '/entry-28.srt');
        await navigate(listing(paged) + '&limit=25', pageOne);
        await tap(pageOne + ' .fm-check');
        await tap('.pager a[href*="page=2"]');
        await wait(pageTwo, 'Second page');
        await tap(pageTwo + ' .fm-check');
        const selection = await evaluate(`({
            count:document.querySelector('#selection-status').textContent,
            checked: document.querySelectorAll('.item-select:checked').length,
            number:FilmBaz.number(2), offPage:FilmBaz.number(1)
        })`);
        assert.equal(selection.checked,1);
        assert.ok(selection.count.includes(selection.number) && selection.count.includes(selection.offPage));
        await tap('#fm-selection button[data-command=copy]');
        const review = await evaluate('document.querySelector("#operation-content").textContent');
        assert.ok(review.includes(paged + '/entry-00.srt') && review.includes(paged + '/entry-28.srt'));
        await chooseDestination('sink');
        await field('#operation-content [name=run_mode]','direct');
        await capture('workflow-' + width + '-cross-page-confirmation');
        await tap('#operation-confirm');
        await eventually(() => evaluate('document.querySelector("#operation-confirm").hidden'), 'Cross-page copy completed');
        await closeOperation();
        await wait('#fm-selection[hidden]', 'Copied items leave selection');
        await tap('.pager a[href*="page=1"]');
        await wait(pageOne);
        await tap(pageOne + ' .fm-check');
        await field('input[name=q]', 'entry-28');
        await wait(pageTwo, 'Changed filter');
        await wait('#fm-selection[hidden]', 'Changing filter clears off-page selection');

        const bulk = 'bulk-touch-' + width;
        const bulkFirst = row(bulk + '/entry-00.srt');
        const bulkSecond = row(bulk + '/entry-24.srt');
        await navigate(listing(bulk) + '&limit=25', bulkFirst);
        await tap(bulkFirst + ' .fm-check');
        await tap('.pager a[href*="page=2"]');
        await wait(bulkSecond);
        for (let index = 24; index < 32; index++) await tap(row(bulk + '/entry-' + index + '.srt') + ' .fm-check');
        await tap('#fm-selection .more-tools summary');
        await tap('#fm-selection button[data-command=cut]');
        await tap('#paste-files');
        await field('#operation-content [name=target_path]',bulk + '/sink');
        await wait(active + ' details summary');
        await checkLayout('touch-' + width + '-bulk-review',width);
        await capture('workflow-' + width + '-bulk-review');
        await tap('#operation-confirm');
        const batchLink = await lastJob();
        await navigate(batchLink,'.queue-card');
        await wait('.queue-card section');
        await checkLayout('touch-' + width + '-bulk-results',width);
        await capture('workflow-' + width + '-bulk-results');
        const bulkState = await evaluate('document.querySelector(".queue-card").dataset.state');
        assert.equal(bulkState,'queued');
        results.bulk.push({width, id:new URL(batchLink,'http://127.0.0.1').searchParams.get('job'), selected:9, initialState:bulkState});

        await navigate(listing(work), alpha);
        const start = Date.now();
        await field('input[name=q]','alpha.srt');
        await eventually(async () => !(await exists(beta)) && await exists(alpha),'Debounced search result');
        results.performance.push({width,interaction:'debounced search to rendered result',ms:Date.now() - start});
        await field('input[name=q]','');
        await wait(beta,'Search cleared');

        await tap(alpha + ' .fm-check');
        await tap(beta + ' .fm-check');
        assert.equal(await evaluate('document.querySelectorAll(".item-select:checked").length'),2);
        await capture('workflow-' + width + '-selection');
        await tap('[data-command=copy]');
        await chooseDestination('destination');
        await field('#operation-content [name=run_mode]','direct');
        await capture('workflow-' + width + '-destination');
        await tap('#operation-confirm');
        await eventually(() => evaluate('document.querySelector("#operation-confirm").hidden'), 'Direct copy result');
        await closeOperation();
        await eventually(() => evaluate('document.querySelector("#file-view").getAttribute("aria-busy") !== "true" && document.querySelectorAll(".item-select:checked").length === 0'),'Refreshed listing');

        await openMenu(alpha);
        await capture('workflow-' + width + '-context');
        await tap(alpha + ' .rename-btn');
        await wait('#modal[open]','Rename dialog opened');
        await field('#new_name','renamed.mp4');
        await wait('#fm-extension-warning:not([hidden]) input:required');
        await tap('#modal-form button[type=submit]');
        assert.ok(await exists('#modal[open]'),'Extension changes require explicit approval');
        await field('#new_name','renamed.srt');
        await tap('#modal-form button[type=submit]');
        const renamed = row(work + '/renamed.srt');
        await wait(renamed,'Renamed file');
        await tap(renamed + ' .item-link');
        await wait(active + ' .fm-information');
        await capture('workflow-' + width + '-inspector');
        await axe('touch-' + width + '-inspector');
        await closeOperation();
        await openMenu(renamed);
        await tap(renamed + ' .copy-download-link');
        await wait('#clipboard-status:not([hidden])');
        assert.ok(await evaluate(`document.querySelector('#clipboard-status').textContent === FilmBaz.t('کپی شد.')`));

        await openMenu(beta);
        await tap(beta + ' .fm-row-cut');
        await wait('#fm-file-clipboard:not([hidden])');
        await tap('[data-command=paste]');
        await chooseDestination('destination');
        await field('#operation-content [name=new_name]','moved-beta.srt');
        await field('#operation-content [name=run_mode]','direct');
        await tap('#operation-confirm');
        await eventually(() => evaluate('document.querySelector("#operation-confirm").hidden'), 'Clipboard move result');
        await closeOperation();
        await wait('#fm-file-clipboard[hidden]');
        await eventually(async () => !(await exists(beta)),'Moved source absent');

        const merge = row(work + '/merge-a');
        await openMenu(merge);
        await tap(merge + ' .copy-btn');
        await chooseDestination('merge-b');
        await field('#operation-content [name=conflict_policy]','merge_overwrite');
        await tap('#operation-confirm');
        await wait('.fm-conflict-preview input[type=checkbox]');
        assert.ok(await exists('#operation-confirm:disabled'),'Preview alone cannot queue replacement');
        await field('#operation-content [name=conflict_policy]','merge_skip');
        await field('#operation-content [name=conflict_policy]','merge_overwrite');
        assert.ok(!(await exists('.fm-conflict-preview input')),'Changing a field invalidates the approval');
        await tap('#operation-confirm');
        await wait('.fm-conflict-preview input[type=checkbox]');
        await checkLayout('touch-' + width + '-conflict',width);
        await capture('workflow-' + width + '-conflict');
        await axe('touch-' + width + '-conflict');
        await tap('.fm-conflict-preview label');
        await tap('#operation-confirm');
        await completeJob(await lastJob());

        await navigate(listing(work),merge);
        await openMenu(merge);
        await tap(merge + ' .copy-btn');
        await chooseDestination('merge-skip');
        await field('#operation-content [name=conflict_policy]','merge_skip');
        await tap('#operation-confirm');
        await wait('.fm-conflict-preview li');
        assert.ok(!(await exists('.fm-conflict-preview input')),'Skip preview requires no replacement approval');
        await tap('#operation-confirm');
        await completeJob(await lastJob(),'partially_completed');

        const queuedMerge = row(work + '/queued-merge');
        await navigate(listing(work),queuedMerge);
        await openMenu(queuedMerge);
        await tap(queuedMerge + ' .copy-btn');
        await chooseDestination('queued-target');
        await field('#operation-content [name=conflict_policy]','merge_overwrite');
        await tap('#operation-content label:has([name=background_preview])');
        await tap('#operation-confirm');
        const reviewJob = await lastJob();
        await completeJob(reviewJob,'awaiting_approval');
        await wait('[name=confirm_replace]:required','Explicit approval for the complete background plan');
        await checkLayout('touch-' + width + '-merge-review',width);
        await capture('workflow-' + width + '-merge-review');
        await axe('touch-' + width + '-merge-review');
        await tap('label:has([name=confirm_replace])');
        const approvalNavigation = await evaluate('performance.timeOrigin');
        await tap('button[value=approve_merge]');
        await eventually(() => evaluate('performance.timeOrigin !== ' + approvalNavigation +
            ' && document.readyState === "complete"'),'Background approval saved');
        await completeJob(reviewJob);

        await navigate(listing(work),renamed);
        await openMenu(renamed);
        await tap(renamed + ' .delete-btn');
        await tap('#operation-confirm');
        await completeJob(await lastJob());
        await navigate('downloadFileManager/operations.php?tab=trash','#trash-selection');
        const inTrash = await evaluate(`[...document.querySelectorAll("#trash-selection tbody tr")]
            .findIndex(r => r.cells[2].textContent === ${JSON.stringify(work + '/renamed.srt')})`);
        assert.ok(inTrash >= 0);
        await tap('#trash-selection tbody tr:nth-child(' + (inTrash + 1) + ') input');
        const beforeRestore = await evaluate('performance.timeOrigin');
        await tap('#trash-selection button[value=restore]');
        await eventually(() => evaluate('performance.timeOrigin !== ' + beforeRestore +
            ' && location.search === "?tab=trash" && document.readyState === "complete"'),'Restore submission');
        await navigate('downloadFileManager/operations.php','.queue-card');
        const restoreURL = await eventually(() => evaluate(`[...document.querySelectorAll('.queue-card')].find(card =>
            card.dataset.state === 'queued' && card.textContent.includes(${JSON.stringify(work + '/renamed.srt')}))
            ?.querySelector('a[href*=job]')?.href`),'Restore queue job');
        await completeJob(restoreURL);
        await navigate(listing(work),renamed);
        await capture('workflow-' + width + '-restored');
        results.mobile.push({width,locale,theme,verified:['folder drawer','create','parent breadcrumb','search','select two','picker','direct copy',
            'rename extension gate','inspector','public link copy','internal cut and direct paste','conflict preview resets','explicit overwrite approval',
            'queued merge','skip conflict preserves file','trash','restore']});
    }
    await call('Emulation.setTouchEmulationEnabled',{enabled:false});
    await viewport(1440,900);
    await navigate(listing('work-320'),'#fm-star');
    await wait('#fm-star:not([hidden])');
    await mouse('#fm-star');
    await wait('#fm-favorites [data-fm-path=work-320]');
    await mouse('#fm-star');
    await eventually(async () => !(await exists('#fm-favorites [data-fm-path=work-320]')),'Bookmark removal');
    const file = row('work-320/renamed.srt');
    await mouse(file + ' .item-link','right');
    await wait(file + ' .fm-row-menu:popover-open');
    await key('ArrowDown');
    assert.ok(await evaluate('document.activeElement.matches("a[href^=downloadAction]")'));
    const inside = await evaluate(`(() => {
        const bounds = document.querySelector('.fm-row-menu:popover-open').getBoundingClientRect();
        return bounds.left >= 0 && bounds.right <= innerWidth && bounds.top >= 0 && bounds.bottom <= innerHeight;
    })()`);
    assert.ok(inside);
    await key('Escape');
    assert.ok(await evaluate('document.activeElement.tagName === "SUMMARY"'));
    await mouse(file + ' .fm-check');
    await key('F2');
    await wait('#modal[open] #new_name:focus');
    await key('Escape');
    await eventually(() => evaluate('!document.querySelector("#modal[open]")'),'Keyboard rename Escape');
    await mouse(file + ' .item-link');
    await wait('#fm-inspector:not([hidden])');
    await capture('desktop-inspector');
    await axe('desktop-inspector');
    await mouse('#fm-inspector-close');
    await mouse('.fm-sort[href*="sort=size"]');
    await wait('th[aria-sort="ascending"] a[href*="sort=size"]');
    await field('input[name=q]','excluded-from-fixture');
    await wait('.empty a');
    await mouse('.empty a');
    await wait(file);
    results.desktop.push('bookmarks add/remove', 'right-click menu, geometry, arrows, Escape focus', 'F2 rename and Escape',
        'dockable inspector', 'accessible sorting and clearing debounced search');

    const widths = [320,375,390,430,768,1024,1280,1440,1920];
    for (const locale of ['en','fa']) {
        await navigate(route);
        await language(locale,route);
        for (const theme of ['light','dark','system']) {
            await preference('theme',theme);
            await preference('density',theme === 'dark' ? 'compact' : 'comfortable');
            for (const width of widths) {
                await viewport(width,850);
                await checkLayout('files-' + [locale,theme,width].join('-'),width);
            }
            if (theme === 'system') {
                for (const scheme of ['light','dark']) {
                    await call('Emulation.setEmulatedMedia',{features:[{name:'prefers-color-scheme',value:scheme}]});
                    await eventually(() => evaluate('getComputedStyle(document.documentElement).colorScheme === ' + JSON.stringify(scheme)),'File Manager system scheme');
                    await capture('files-' + locale + '-system-' + scheme);
                }
            }
        }
        await viewport(568,320);
        await checkLayout('files-' + locale + '-landscape',568);
        await evaluate('document.documentElement.style.fontSize="200%"');
        await viewport(320,740);
        await checkLayout('files-' + locale + '-200pct-320',320);
        await evaluate('document.documentElement.style.removeProperty("font-size")');
    }
    await call('Network.setCacheDisabled',{cacheDisabled:true});
    for (const width of [390,1440]) {
        await viewport(width,850);
        await navigate(route);
        await eventually(() => evaluate('hffBrowser.lcp > 0'),'File Manager LCP');
        results.performance.push({width,...await evaluate(`({
            lcp:hffBrowser.lcp,cls:hffBrowser.cls,shifts:hffBrowser.shifts,timeline:hffBrowser.timeline,paint:hffBrowser.paint,dom:document.querySelectorAll('*').length,
            scriptCss:performance.getEntriesByType('resource').filter(r=>/\\.(?:js|css)$/.test(r.name)).reduce((n,r)=>n+r.encodedBodySize,0),
            initialRequests:performance.getEntriesByType('resource').length + 1
        })`)});
    }
    results.layout = report.layouts.filter(entry => entry.name.startsWith('files-') || entry.name.startsWith('touch-'));
    return results;
};
