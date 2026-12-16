"""Verify the authenticated dashboard and shared shell using small loopback fixtures."""

import argparse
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
            self.addCleanup(folder.rmdir)
        self.addCleanup(path.unlink, missing_ok=True)
        self.h.configure(site_name=BRANDS[index], site_url='https://example.com/studio',
                         site_logo_url=f'assets/site-branding/{name}', site_favicon_url=f'assets/site-branding/{name}')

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

    def test_browser(self):
        if not OPTIONS.chrome:
            self.skipTest('Set --chrome to a local Chromium executable')
        self.configure_brand(OPTIONS.brand)
        self.fixture_jobs()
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
                                 'matrix' if OPTIONS.matrix else 'smoke'],
                                input=json.dumps({'password': self.password, 'brand': BRANDS[OPTIONS.brand]}).encode(),
                                capture_output=True, timeout=350)
        self.assertEqual(result.returncode, 0, (result.stderr + result.stdout).decode(errors='replace'))
        print(result.stdout.decode().strip())


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--chrome')
    parser.add_argument('--axe')
    parser.add_argument('--output')
    parser.add_argument('--archive', type=Path)
    parser.add_argument('--subdirectory', action='store_true')
    parser.add_argument('--matrix', action='store_true')
    parser.add_argument('--scratch', default=tempfile.gettempdir())
    parser.add_argument('--brand', type=int, choices=range(len(BRANDS)), default=0)
    OPTIONS, tests = parser.parse_known_args()
    transfer.OPTIONS = browser.OPTIONS = OPTIONS
    unittest.main(argv=[__file__, *tests], verbosity=2)
