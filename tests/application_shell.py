"""Verify the authenticated dashboard and shared shell using small loopback fixtures."""

import argparse
import errno
import hashlib
import http.cookiejar
import json
from pathlib import Path
import re
import secrets
import shutil
import struct
import subprocess
import tempfile
import time
import unittest
import urllib.error
import urllib.parse
import urllib.request
import zipfile
import zlib

import browser
import transfer


ROOT = transfer.ROOT
ROUTES = [
    'dashboard.php', 'remote-downloader.php', 'downloadFileManager/downloadFileManager.php',
    'downloadFileManager/uploads.php', 'downloadFileManager/operations.php',
    'downloadFileManager/operations.php?tab=trash', 'downloadFileManager/library.php',
    'optimizer.php', 'hosting-diagnostics.php',
]
BRANDS = ['Studio Example & Co.', 'آزمایشگاه Example']


class Shell(unittest.TestCase):
    stop = staticmethod(browser.BrowserTest.stop)
    request = browser.BrowserTest.request
    signed_in = browser.BrowserTest.signed_in

    def setUp(self):
        if OPTIONS.archive or OPTIONS.subdirectory:
            staging = tempfile.TemporaryDirectory(prefix='hff-shell-install-')
            self.addCleanup(staging.cleanup)
            self.document_root = Path(staging.name) / 'www'
            self.document_root.mkdir()
            app = self.document_root
            if OPTIONS.subdirectory:
                self.web_prefix = 'panel/'
                app /= 'panel'
                app.mkdir()
            if OPTIONS.archive:
                with zipfile.ZipFile(OPTIONS.archive) as archive:
                    self.assertIsNone(archive.testzip())
                    archive.extractall(app)
            else:
                shutil.copytree(ROOT, app, dirs_exist_ok=True, ignore=shutil.ignore_patterns(
                    '.git', '.agents', '.env', 'site-branding', 'node_modules', 'tests', 'progress', 'logs',
                ))
            transfer.ROOT = app
            self.addCleanup(setattr, transfer, 'ROOT', ROOT)
        browser.BrowserTest.setUp(self)

    def configure_brand(self, index):
        name = f'mission03-{secrets.token_hex(6)}.png'
        folder = transfer.ROOT / 'assets' / 'site-branding'
        created = not folder.exists()
        folder.mkdir(exist_ok=True)
        path = folder / name
        def chunk(kind, data):
            return struct.pack('>I', len(data)) + kind + data + struct.pack('>I', zlib.crc32(kind + data))

        accent = (b'\x81\xd8\xf6', b'\xf1\xae\x59')[index]
        rows = [b'\0' + b''.join(accent if (x + y) % 12 < 7 else b'\x24\x4c\x66' for x in range(32)) for y in range(32)]
        path.write_bytes(b'\x89PNG\r\n\x1a\n' + chunk(b'IHDR', struct.pack('>IIBBBBB', 32, 32, 8, 2, 0, 0, 0))
                         + chunk(b'IDAT', zlib.compress(b''.join(rows))) + chunk(b'IEND', b''))
        if created:
            def remove_branding_folder():
                try:
                    folder.rmdir()
                except OSError as error:
                    if error.errno not in (errno.ENOENT, errno.ENOTEMPTY) and getattr(error,'winerror',None) != 145:
                        raise
            self.addCleanup(remove_branding_folder)
        self.addCleanup(path.unlink, missing_ok=True)
        self.h.configure(site_name=BRANDS[index], site_url='https://example.com/studio',
                         site_logo_url=f'assets/site-branding/{name}', site_favicon_url=f'assets/site-branding/{name}')

    def configure_environment(self):
        if not (OPTIONS.transfer_metrics or OPTIONS.tool_metrics or OPTIONS.quality_metrics):
            return
        probe = self.h.path / 'transfer-metrics.php'
        pages = ['library.php', 'optimizer.php', 'hosting-diagnostics.php', 'downloadFileManager.php'] if OPTIONS.tool_metrics else [
            'remote-downloader.php', 'uploads.php', 'operations.php']
        if OPTIONS.quality_metrics:
            pages = ['login.php', *(route.split('/')[-1].split('?')[0] for route in ROUTES)]
        probe.write_text("""<?php
            $name = basename($_SERVER['SCRIPT_NAME'] ?? '');
            if (in_array($name,REPORT_PAGES,true) && !isset($_GET['view']) && !isset($_GET['format'])) {
                $page = $name === 'operations.php' && ($_GET['tab'] ?? '') === 'trash' ? 'trash' : $name;
                register_shutdown_function(static function () use ($page): void {
                    $facts = ['page'=>$page,'sample'=>$_GET['hff_measure'] ?? null,'method'=>$_SERVER['REQUEST_METHOD'],'peak_php_bytes'=>memory_get_peak_usage(true),
                        'php_response_ms'=>round((microtime(true) - $_SERVER['REQUEST_TIME_FLOAT']) * 1000,2)];
                    file_put_contents(getenv('HFF_TRANSFER_METRICS'),json_encode($facts) . PHP_EOL,FILE_APPEND | LOCK_EX);
                });
            }
        """.replace('REPORT_PAGES', json.dumps(pages)), encoding='utf-8')
        self.transfer_measurements = self.h.path / 'php-transfer-metrics.jsonl'
        self.h.env['HFF_TRANSFER_METRICS'] = str(self.transfer_measurements)
        self.php_additional_ini = ['-d', 'auto_prepend_file=' + str(probe)]

    def transfer_fixtures(self):
        size = 3 * transfer.MIB + 128
        expected = self.h.source(size)
        self.h.configure(upload_max_chunk_bytes=65536)
        self.h.server.expired_signatures.add('expired-fixture')
        items = {}
        upload_data = b'mobile upload fixture\n' * 11000
        for width in (320,390):
            root = self.h.downloads / f'transfer-{width}'
            root.mkdir()
            name = f'mobile-upload-{width}.mkv'
            upload = self.h.path / name
            upload.write_bytes(upload_data)
            wrong = self.h.path / 'wrong' / name
            wrong.parent.mkdir(exist_ok=True)
            wrong.write_bytes(b'X' + upload_data[1:])
            for path, data in [(f'inventory-{width}/subdir/inventory.mkv', b'inventory'),
                               (f'merge-src-{width}/same.mkv', b'new'), (f'merge-dst-{width}/same.mkv', b'keep'),
                               (f'restore-{width}.mkv', b'restored'), (f'purge-{width}.mkv', b'purged')]:
                location = self.h.downloads / path
                location.parent.mkdir(parents=True,exist_ok=True)
                location.write_bytes(data)
            items[str(width)] = {'upload':str(upload),'wrong':str(wrong)}
        (self.h.downloads / 'recover-fixture.mkv').write_bytes(b'recovery')
        inventory = self.h.downloads / 'active-inventory'
        for group in range(10):
            branch = inventory / f'group-{group}'
            branch.mkdir(parents=True)
            for index in range(205):
                (branch / f'entry-{index:03}.mkv').touch()
        seed = """
            require 'bootstrap.php';
            StorageInitializer::ensure();
            $jobs = [];
            foreach ([320,390] as $width) {
                $move = FileOperationQueue::enqueue('move','inventory-' . $width,'moved-inventory-' . $width);
                $source = 'merge-src-' . $width;
                $target = 'merge-dst-' . $width;
                $preview = FileOperationQueue::preview('copy',$source,$target,'merge_skip','browser-fixture');
                $merge = FileOperationQueue::enqueue('copy',$source,$target,csrf:'browser-fixture',
                    conflictPolicy:'merge_skip',previewToken:$preview['preview_token']);
                $jobs[$width] = ['move'=>$move['id'],'merge'=>$merge['id']];
                foreach (['restore','purge'] as $name) {
                    $trash = FileOperationQueue::enqueue('trash',$name . '-' . $width . '.mkv',null);
                    for ($i = 0; $i < 10; $i++) {
                        $step = FileOperationQueue::step($trash['id']);
                        if ($step['state'] === 'completed') break;
                    }
                    if ($step['state'] !== 'completed') throw new RuntimeException('Fixture trash did not complete');
                    $jobs[$width][$name] = $trash['id'];
                }
            }
            $recover = FileOperationQueue::enqueue('copy','recover-fixture.mkv','recover-target.mkv');
            for ($n = 0; $n < 10; $n++) {
                $state = FileOperationQueue::step($recover['id'],null,static function (string $point): void {
                    if ($point === 'before_publish') throw new JobError('fixture_recovery','Synthetic publication recovery.');
                });
                if ($state['state'] === 'recovery_required') break;
            }
            if ($state['state'] !== 'recovery_required') throw new RuntimeException('Fixture recovery state was not recorded');
            $large = FileOperationQueue::enqueue('move','active-inventory','active-inventory-target');
            $scan = FileOperationQueue::step($large['id'],microtime(true) + 10);
            if ($scan['phase'] !== 'scan_move' || ($scan['inventory_entries'] ?? 0) <= 1) {
                throw new RuntimeException('Fixture inventory checkpoint did not yield');
            }
            echo json_encode(['jobs'=>$jobs,'recovery'=>$recover['id'],'inventory'=>$large['id']]);
        """
        result = subprocess.run([transfer.PHP,'-r',seed],cwd=transfer.ROOT,env=self.h.env,capture_output=True,timeout=80)
        self.assertEqual(result.returncode,0,result.stderr.decode(errors='replace'))
        data = json.loads(result.stdout)
        data.update({'files':items,'origin':self.h.origin,'size':size,'sha':expected})
        return data

    def fixture_transfer_history(self):
        script = """
            require 'bootstrap.php';
            $downloader = new Downloader();
            for ($i = 0; $i < 40; $i++) {
                $downloader->create('history-' . $i,$argv[1],'','history-' . $i . '.mkv','');
                if ($i < 36) $downloader->pause('history-' . $i);
            }
            for ($i = 0; $i < 5; $i++) {
                Uploads::begin('bench-upload-' . $i . '.mkv','',20,hash('sha256','fixture'),str_pad((string)$i,32,'0'));
            }
        """
        result = subprocess.run([transfer.PHP,'-r',script,'--',self.h.origin + '/media.mkv'],
                                cwd=transfer.ROOT,env=self.h.env,capture_output=True,timeout=80)
        self.assertEqual(result.returncode,0,result.stderr.decode(errors='replace'))

    def fixture_jobs(self):
        self.h.server.source.write_bytes(b'small synthetic transfer')
        filename = 'گزارش - review-synthetic-file.mkv'
        (self.h.downloads / filename).write_bytes(b'small synthetic media')
        (self.h.downloads / 'sample-directory').mkdir(exist_ok=True)
        long_name = 'پرونده - ' + 'production-reference-' * 6 + 'mix.fa.srt'
        (self.h.downloads / long_name).write_bytes(b'Synthetic subtitle')
        script = """
            require 'bootstrap.php';
            $downloader = new Downloader();
            $downloader->create('dashboard-fixture', $argv[1], '', 'remote-fixture.mkv', '');
            $downloader->create('dashboard-paused', $argv[1], '', 'paused-fixture.mkv', '');
            $progress = new ProgressManager();
            $paused = $progress->read('dashboard-paused');
            $paused['status'] = 'paused';
            $progress->save($paused);
            Uploads::begin('upload-fixture.mkv', '', 20, hash('sha256', 'fixture'), str_repeat('a',32));
            FileOperationQueue::enqueue('copy', $argv[2], 'copy-fixture.mkv');
            FileOperationQueue::enqueue('move', 'sample-directory', 'moved-fixture');
            OptimizerMonitor::record('worker', ['execution'=>'cron', 'state'=>'idle']);
        """
        result = subprocess.run([transfer.PHP, '-r', script, '--', self.h.origin + '/media.mkv?fixture=private-origin',
                                 filename], cwd=transfer.ROOT, env=self.h.env, capture_output=True, timeout=30)
        self.assertEqual(result.returncode, 0, result.stderr.decode(errors='replace'))
        self.assertEqual(result.stderr, b'')

    def test_authentication_redirect_empty_and_all_routes(self):
        cookie = http.cookiejar.CookieJar()
        guest = urllib.request.build_opener(urllib.request.ProxyHandler({}), urllib.request.HTTPCookieProcessor(cookie))
        with self.request(guest, 'dashboard.php') as response:
            page = response.read()
            self.assertEqual(response.geturl(), self.url + 'login.php')
            self.assertNotIn(b'data-dashboard-source', page)
            self.assertNotIn(b'id="hff-shell"', page)
            self.assertNotIn(b'value="admin"', page)
            self.assertIn("default-src 'self'", response.headers['Content-Security-Policy'])
        session, _, csrf = self.signed_in()
        for route in ROUTES:
            with self.subTest(route=route), self.request(session, route) as response:
                self.assertEqual(response.status, 200)
                self.assertIn('no-store', response.headers['Cache-Control'])
                body = response.read().decode()
                self.assertIn('id="hff-shell"', body)
                self.assertEqual(body.count('aria-current="page"'), 1)
                self.assertIn('data-dashboard-empty' if route == 'dashboard.php' else 'id="hff-main"', body)
                self.assertIn('href="' + urllib.parse.urlsplit(self.url).path + 'dashboard.php"', body)
        with self.assertRaises(urllib.error.HTTPError) as failure:
            self.request(session, 'dashboard.php', {'csrf': csrf})
        self.assertEqual(failure.exception.code, 405)
        with self.request(session, 'locale.php', {'csrf': csrf, 'locale': 'fa', 'page': 'dashboard.php'}) as response:
            self.assertEqual(response.geturl(), self.url + 'dashboard.php')
            self.assertIn(b'<html lang="fa" dir="rtl">', response.read())
        with self.assertRaises(urllib.error.HTTPError) as failure:
            self.request(session, 'logout.php')
        self.assertEqual(failure.exception.code, 405)
        with self.request(session, 'logout.php', {'csrf': csrf}) as response:
            self.assertEqual(response.geturl(), self.url + 'login.php?logout=success')

    def test_dashboard_records_partial_sources_and_read_only(self):
        session, _, _ = self.signed_in()
        self.fixture_jobs()

        def fingerprint():
            return {str(p.relative_to(self.h.path)): hashlib.sha256(p.read_bytes()).digest()
                    for root in (self.h.state, self.h.downloads) for p in root.rglob('*') if p.is_file()}

        before = fingerprint()
        requests = len(self.h.server.requests)
        with self.request(session, 'dashboard.php') as response:
            html = response.read().decode()
        self.assertEqual(fingerprint(), before)
        self.assertEqual(len(self.h.server.requests), requests)
        for key, active, paused in [('downloads', 1, 1), ('uploads', 0, 1), ('operations', 2, 0)]:
            card = re.search(r'data-dashboard-source="' + key + r'"(.*?)</section>', html, re.S)[1]
            self.assertIn(f'data-count="active">{active}', card)
            self.assertIn(f'data-count="paused">{paused}', card)
        for value in ('remote-fixture.mkv', 'upload-fixture.mkv', 'copy-fixture.mkv', 'Metadata-only move'):
            self.assertIn(value, html)
        for value in (self.h.origin, 'fixture=private-origin', str(self.h.state), str(self.h.downloads)):
            self.assertNotIn(value, html)
        (self.h.state / 'job-invalid-fixture.json').write_bytes(b'{')
        with self.request(session, 'dashboard.php') as response:
            self.assertIn(b'data-coverage="partial"', response.read())
        durable = self.h.state / 'file-manager' / 'durable'
        (durable / 'jobs').rename(durable / 'jobs-missing')
        with self.request(session, 'dashboard.php') as response:
            body = response.read()
            self.assertIn(b'data-dashboard-source="operations" data-coverage="unavailable"', body)
            self.assertIn(b'remote-fixture.mkv', body)
        self.assertFalse((durable / 'jobs').exists())

    def tool_fixtures(self):
        subtitle = b'1\n00:00:00,000 --> 00:00:01,000\nLocal subtitle fixture\n'
        self.h.source(300 * 1024)
        for width in (320, 390):
            folder = self.h.downloads / f'media-{width}'
            folder.mkdir()
            for filename in ('alpha.srt', 'copy.srt'):
                (folder / filename).write_bytes(subtitle)
            (folder / 'existing.srt').write_bytes(b'other subtitle')
        downloads = self.h.path / 'browser-exports'
        downloads.mkdir()
        return {'origin': self.h.origin, 'hash': hashlib.sha256(subtitle).hexdigest(),
                'downloadDirectory': str(downloads)}

    def test_browser(self):
        if not OPTIONS.chrome:
            self.skipTest('Set --chrome to a local Chromium executable')
        self.configure_brand(OPTIONS.brand)
        self.fixture_jobs()
        if OPTIONS.transfer_metrics:
            self.fixture_transfer_history()
        transfer_fixture = self.transfer_fixtures() if OPTIONS.transfers_only else None
        tools_fixture = self.tool_fixtures() if OPTIONS.tools_only else None
        if OPTIONS.file_manager or OPTIONS.file_manager_only or OPTIONS.layout_trace:
            for width in (320, 390):
                folder = self.h.downloads / f'work-{width}'
                folder.mkdir()
                (folder / 'alpha.srt').write_bytes(b'local-alpha')
                (folder / 'گزارش-beta.srt').write_bytes(b'local-beta')
                for branch, payload in [('merge-a', b'replacement'), ('merge-b/merge-a', b'original'),
                                        ('merge-skip/merge-a', b'untouched'),
                                        ('queued-merge', b'queued replacement'),
                                        ('queued-target/queued-merge', b'queued before approval')]:
                    location = folder / branch
                    location.mkdir(parents=True)
                    (location / 'same.srt').write_bytes(payload)
                for prefix in ('pagination', 'bulk-touch'):
                    paged = self.h.downloads / f'{prefix}-{width}'
                    paged.mkdir()
                    (paged / 'sink').mkdir()
                    for index in range(32):
                        (paged / f'entry-{index:02}.srt').write_bytes(f'page fixture {index}'.encode())
        runner = ROOT / 'tests' / 'application_shell_browser.cjs'
        profile = self.h.path / 'chrome-m03'

        def finish_profile():
            # Chrome's Windows helpers may close their handles after the browser process exits.
            for attempt in range(12):
                try:
                    shutil.rmtree(profile)
                    return
                except FileNotFoundError:
                    return
                except (PermissionError, NotADirectoryError):
                    if attempt == 11:
                        raise
                    time.sleep(.4)

        self.addCleanup(finish_profile)
        result = subprocess.run([shutil.which('node') or 'node', str(runner), self.url, OPTIONS.chrome,
                                 str(profile), OPTIONS.output or '', OPTIONS.axe or '',
                                 'matrix' if OPTIONS.matrix else 'smoke',
                                 'layout-trace' if OPTIONS.layout_trace else 'quality-metrics' if OPTIONS.quality_metrics else 'tools-only' if OPTIONS.tools_only else 'tool-metrics' if OPTIONS.tool_metrics
                                 else 'transfers-only' if OPTIONS.transfers_only else 'transfer-metrics' if OPTIONS.transfer_metrics
                                 else 'file-manager-only' if OPTIONS.file_manager_only else 'file-manager' if OPTIONS.file_manager else ''],
                                input=json.dumps({'password': self.password, 'brand': BRANDS[OPTIONS.brand],
                                                  'transfers':transfer_fixture, 'tools':tools_fixture}).encode(),
                                capture_output=True, timeout=350)
        self.assertEqual(result.returncode, 0, (result.stderr + result.stdout).decode(errors='replace'))
        if OPTIONS.file_manager or OPTIONS.file_manager_only:
            report = json.loads(result.stdout)
            self.assertEqual([entry['width'] for entry in report['fileManager']['bulk']], [320, 390])
            for entry in report['fileManager']['bulk']:
                job_id = entry['id']
                worker = subprocess.run([transfer.PHP, str(ROOT / 'worker.php'), '--file-operations-only',
                                         '--operation=' + job_id, '--steps=100', '--budget=60'],
                                        cwd=ROOT, env=self.h.env, capture_output=True, timeout=66)
                self.assertEqual(worker.returncode, 0, (worker.stderr + worker.stdout).decode(errors='replace'))
                bulk = self.h.downloads / f'bulk-touch-{entry["width"]}'
                moved = [0, *range(24, 32)]
                expected = {f'entry-{index:02}.srt': f'page fixture {index}'.encode() for index in moved}
                self.assertEqual({path.name: path.read_bytes() for path in (bulk / 'sink').iterdir()}, expected)
                self.assertEqual(len([path for path in bulk.iterdir() if path.is_file()]), 32 - len(expected))
            for width in (320, 390):
                folder = self.h.downloads / f'work-{width}'
                self.assertEqual((folder / 'renamed.srt').read_bytes(), b'local-alpha')
                self.assertEqual((folder / 'destination' / 'alpha.srt').read_bytes(), b'local-alpha')
                self.assertEqual((folder / 'destination' / 'گزارش-beta.srt').read_bytes(), b'local-beta')
                self.assertEqual((folder / 'destination' / 'moved-beta.srt').read_bytes(), b'local-beta')
                self.assertFalse((folder / 'گزارش-beta.srt').exists())
                self.assertEqual((folder / 'merge-b' / 'merge-a' / 'same.srt').read_bytes(), b'replacement')
                self.assertEqual((folder / 'merge-skip' / 'merge-a' / 'same.srt').read_bytes(), b'untouched')
                self.assertEqual((folder / 'queued-target' / 'queued-merge' / 'same.srt').read_bytes(), b'queued replacement')
                sink = self.h.downloads / f'pagination-{width}' / 'sink'
                self.assertEqual({file.name:file.read_bytes() for file in sink.iterdir()},
                                 {'entry-00.srt':b'page fixture 0', 'entry-28.srt':b'page fixture 28'})
        if transfer_fixture:
            for width in (320,390):
                folder = self.h.downloads / f'transfer-{width}'
                digest = lambda path: hashlib.sha256(path.read_bytes()).hexdigest()
                self.assertEqual(digest(folder / f'mobile-remote-{width}.mkv'), transfer_fixture['sha'])
                self.assertEqual(digest(folder / f'mobile-upload-{width}.mkv'), digest(Path(transfer_fixture['files'][str(width)]['upload'])))
                self.assertEqual((folder / f'restore-{width}.mkv').read_bytes(), b'restored')
                self.assertTrue((self.h.downloads / f'moved-inventory-{width}' / 'subdir' / 'inventory.mkv').is_file())
                self.assertEqual((self.h.downloads / f'merge-dst-{width}' / 'same.mkv').read_bytes(), b'keep')
                self.assertFalse((self.h.downloads / f'purge-{width}.mkv').exists())
                self.assertFalse(list(self.h.state.rglob('trash/' + transfer_fixture['jobs'][str(width)]['purge'])))
            self.assertEqual(digest(self.h.downloads / 'mobile-expired.mkv'),transfer_fixture['sha'])
            self.assertEqual((self.h.downloads / 'mobile-unknown.mkv').read_bytes(),b'bounded binary sample')
        if tools_fixture:
            for width in (320, 390):
                folder = self.h.downloads / f'media-{width}'
                expected = tools_fixture['hash']
                self.assertEqual(hashlib.sha256((folder / 'alpha.srt').read_bytes()).hexdigest(), expected)
                self.assertFalse((folder / 'copy.srt').exists())
                self.assertFalse((folder / 'renamed.srt').exists())
                self.assertEqual((folder / 'existing.srt').read_bytes(), b'other subtitle')
                self.assertEqual(hashlib.sha256((folder / 'extracted' / 'alpha.srt').read_bytes()).hexdigest(), expected)
                with zipfile.ZipFile(folder / 'selection.zip') as archive:
                    self.assertIsNone(archive.testzip())
                    self.assertEqual(hashlib.sha256(archive.read('alpha.srt')).hexdigest(), expected)
            exports = Path(tools_fixture['downloadDirectory'])
            snapshots = sorted(exports.glob('hostfileforge-host-diagnostics*.json'))
            self.assertTrue(snapshots)
            json_results = [json.loads(file.read_text(encoding='utf-8')) for file in snapshots]
            self.assertTrue(all(report['active_probe'] for report in json_results))
            tools_report = json.loads(result.stdout.decode().strip())['tools']
            self.assertEqual(sorted(report['generated_at'] for report in json_results),
                             sorted(run['benchmark']['snapshotAt'] for run in tools_report))
            text_exports = list(exports.glob('hostfileforge-host-diagnostics*.txt'))
            self.assertEqual(len(text_exports), len(json_results))
            self.assertEqual(sorted(file.read_text(encoding='utf-8').splitlines()[0].split()[-1] for file in text_exports),
                             sorted(report['generated_at'] for report in json_results))
            self.assertTrue(list(exports.glob('hostfileforge-optimizer*.json')))
        if OPTIONS.quality_metrics and OPTIONS.output:
            records = [json.loads(line) for line in self.transfer_measurements.read_text().splitlines()]
            samples = [row for row in records if row['sample'] is not None and row['method'] == 'GET']
            self.assertEqual(len(samples), 10 * 2 * 2 * 3)
            (Path(OPTIONS.output) / 'php-page-metrics.json').write_text(json.dumps(samples, indent=2), encoding='utf-8')
        if OPTIONS.tool_metrics and OPTIONS.output:
            records = [json.loads(line) for line in self.transfer_measurements.read_text().splitlines()]
            self.assertEqual({row['page'] for row in records}, {'library.php', 'optimizer.php',
                             'hosting-diagnostics.php', 'downloadFileManager.php'})
            (Path(OPTIONS.output) / 'php-tool-metrics.json').write_text(json.dumps(records,indent=2),encoding='utf-8')
        if OPTIONS.transfer_metrics and OPTIONS.output:
            records = [json.loads(line) for line in self.transfer_measurements.read_text().splitlines()]
            self.assertEqual({row['page'] for row in records},{'remote-downloader.php','uploads.php','operations.php','trash'})
            (Path(OPTIONS.output) / 'php-transfer-metrics.json').write_text(json.dumps(records,indent=2),encoding='utf-8')
        print(result.stdout.decode().strip())

    def test_listing_benchmark(self):
        if not OPTIONS.benchmark:
            self.skipTest('Set --benchmark for synthetic listing measurements')
        session, _, _ = self.signed_in()
        folder = self.h.downloads / 'benchmark'
        folder.mkdir()
        driver = """
            require 'bootstrap.php';
            define('DOWNLOAD_DIR', StorageInitializer::ensureRole('download'));
            require 'downloadFileManager/lib/functions.php';
            require 'downloadFileManager/lib/Browse.php';
            require 'downloadFileManager/lib/list.php';
            require 'lib/ApplicationShell.php';
            $options = FileManagerBrowse::options([]);
            $listing = FileManagerBrowse::page('benchmark', $options);
            ob_start();
            renderFileView($listing, 'benchmark', $options, str_repeat('0',64));
            ob_end_clean();
            echo memory_get_peak_usage(true);
        """
        report = []
        prior = 0
        route = 'downloadFileManager/downloadFileManager.php?view=listing&path=benchmark&limit=50'
        for count in (0, 50, 200, 1_000, 4_096, 10_000):
            for index in range(prior, count):
                (folder / f'sample-{index:05}.srt').touch()
            prior = count
            row = {'entries': count}
            for key, suffix, expected in [('listing', '', min(50,count)), ('search','&q=sample-00049.srt',int(count >= 50))]:
                start = time.perf_counter()
                with self.request(session, route + suffix) as response:
                    body = response.read()
                row[key + '_ms'] = round((time.perf_counter() - start) * 1000, 2)
                self.assertEqual(json.loads(body)['html'].count('<tr data-path='), expected)
                row[key + '_bytes'] = len(body)
            row['php_peak_allocated'] = int(subprocess.check_output([transfer.PHP, '-r', driver],
                cwd=transfer.ROOT, env=self.h.env, timeout=30))
            report.append(row)
        if OPTIONS.output:
            output = Path(OPTIONS.output)
            output.mkdir(parents=True, exist_ok=True)
            (output / 'listing-benchmark.json').write_text(json.dumps(report,indent=2),encoding='utf-8')
        print(json.dumps(report))


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--chrome')
    parser.add_argument('--axe')
    parser.add_argument('--output')
    parser.add_argument('--archive', type=Path)
    parser.add_argument('--subdirectory', action='store_true')
    parser.add_argument('--matrix', action='store_true')
    parser.add_argument('--file-manager', action='store_true')
    parser.add_argument('--file-manager-only', action='store_true')
    parser.add_argument('--transfers-only', action='store_true')
    parser.add_argument('--transfer-metrics', action='store_true')
    parser.add_argument('--tools-only', action='store_true')
    parser.add_argument('--tool-metrics', action='store_true')
    parser.add_argument('--quality-metrics', action='store_true')
    parser.add_argument('--layout-trace', action='store_true')
    parser.add_argument('--benchmark', action='store_true')
    parser.add_argument('--scratch', default=tempfile.gettempdir())
    parser.add_argument('--brand', type=int, choices=range(len(BRANDS)), default=0)
    OPTIONS, tests = parser.parse_known_args()
    transfer.OPTIONS = browser.OPTIONS = OPTIONS
    unittest.main(argv=[__file__, *tests], verbosity=2)
