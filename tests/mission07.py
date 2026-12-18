"""Use local fixtures to verify localization, environment and credential continuity."""

import argparse
import hashlib
import http.cookiejar
import json
import os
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
import urllib.request
import zlib

import browser
import transfer


OPTIONS = None


def php(code, env=None, data=None, arguments=()):
    return subprocess.run([transfer.PHP, '-r', code, '--', *map(str, arguments)], cwd=transfer.ROOT,
                          env=env, input=data, capture_output=True, timeout=90)


class Configuration(unittest.TestCase):
    def setUp(self):
        self.fixture = transfer.Harness()
        self.addCleanup(self.fixture.close)
        self.env = self.fixture.env.copy()
        for key in ('FILMBAZ_ENV_FILE', 'FILMBAZ_USERNAME', 'FILMBAZ_PASSWORD_HASH'):
            self.env.pop(key, None)

    def write_private(self, name, data):
        path = self.fixture.path / name
        path.write_bytes(data)
        path.chmod(0o600)
        return path

    def test_catalog_parity_and_escaping(self):
        result = php("""
            require 'lib/functions.php'; require 'lib/I18n.php';
            $en = I18n::catalog('en'); $fa = I18n::catalog('fa');
            $client = require 'locales/javascript.php';
            foreach ($en as $key => $text) {
                preg_match_all('/\\{[A-Za-z0-9_]+\\}/', $text, $a);
                preg_match_all('/\\{[A-Za-z0-9_]+\\}/', $fa[$key] ?? '', $b);
                sort($a[0]); sort($b[0]);
                if ($a[0] !== $b[0]) { fwrite(STDERR, 'Parameter mismatch ' . $key); exit(2); }
            }
            echo json_encode([count($en), array_keys($en) === array_keys($fa),
                array_diff($client, array_keys($en)) === [],
                I18n::translate('missing.key', [], 'fa'), th('download.origin_status', ['status' => '<tag>']),
                I18n::translate('queue.accepted', ['accepted'=>2,'total'=>3], 'fa')], JSON_UNESCAPED_UNICODE);
        """, self.env)
        self.assertEqual(result.returncode, 0, result.stderr.decode(errors='replace'))
        count, parity, client, fallback, escaped, parameterized = json.loads(result.stdout)
        self.assertGreater(count, 1400)
        self.assertTrue(parity)
        self.assertTrue(client)
        self.assertEqual(fallback, 'missing.key')
        self.assertIn('&lt;tag&gt;', escaped)
        self.assertIn('2 درخواست از 3', parameterized)

    def test_private_environment_and_password_setup(self):
        path = self.fixture.path / 'private.env'
        password = ('Test-' + secrets.token_urlsafe(16) + '#$!').encode()
        args = [transfer.PHP, str(transfer.ROOT / 'tools/setup-password.php'), '--username=fixture',
                '--env-file=' + str(path), '--document-root=' + str(transfer.ROOT)]
        result = subprocess.run(args, input=password + b'\n' + password + b'\n', capture_output=True, timeout=90)
        self.assertEqual(result.returncode, 0, result.stderr.decode(errors='replace'))
        content = path.read_bytes()
        self.assertNotIn(password, content)
        self.assertIn(b"HOSTFILEFORGE_PASSWORD_HASH='$", content)
        self.assertNotEqual(subprocess.run(args, input=password + b'\n' + password + b'\n',
                                           capture_output=True, timeout=90).returncode, 0)
        self.assertEqual(path.read_bytes(), content)
        self.write_private(path.name, b'\xef\xbb\xbf' + content.replace(b'\n', b'\r\n')
                           + b'FILMBAZ_DOWNLOAD_URL="/safe-path" # retained\r\nFILMBAZ_LEGACY_META_DIR=null\r\n'
                           + b'FILMBAZ_REQUIRE_HTTPS=0\r\nFILMBAZ_SESSION_IDLE_SECONDS=900\r\n')
        self.env['FILMBAZ_ENV_FILE'] = str(path)
        self.env['FILMBAZ_USERNAME'] = 'override'
        result = php("""$c = require 'config.php'; echo json_encode([$c['username'], $c['download_url'],
            $c['legacy_meta_dir'], $c['require_https'], $c['session_idle_seconds'],
            password_verify(stream_get_contents(STDIN), $c['password_hash'])]);""", self.env, password)
        self.assertEqual(result.returncode, 0, result.stderr.decode(errors='replace'))
        self.assertEqual(json.loads(result.stdout), ['override', '/safe-path', None, False, 900, True])

    def test_environment_rejects_unsafe_inputs(self):
        path = self.fixture.path / 'settings.env'
        self.env['FILMBAZ_ENV_FILE'] = str(path)
        check = """try { require 'config.php'; echo 'accepted'; }
            catch (RuntimeException $error) { echo $error->getMessage(); exit(3); }"""
        self.assertEqual(php(check, self.env).returncode, 3)
        for value in (b'FILMBAZ_USERNAME=x\nFILMBAZ_USERNAME=y\n', b'UNKNOWN_KEY=x\n',
                      b'FILMBAZ_REQUIRE_HTTPS=bad\n', b'FILMBAZ_STATE_DIR=relative\n',
                      b'FILMBAZ_USERNAME=<?php\n', b'FILMBAZ_USERNAME="missing\n',
                      b'FILMBAZ_SESSION_IDLE_SECONDS=99999\n'):
            with self.subTest(value=value):
                self.write_private(path.name, value)
                self.assertEqual(php(check, self.env).returncode, 3)
        self.write_private(path.name, b"FILMBAZ_USERNAME='literal # $ ! value'\n")
        observed = php("""$c=require 'config.php'; echo $c['username'];""", self.env)
        self.assertEqual(observed.stdout, b'literal # $ ! value')
        if os.name != 'nt':
            path.chmod(0o644)
            self.assertEqual(php(check, self.env).returncode, 3)
            path.chmod(0o600)
            alias = self.fixture.path / 'alias.env'
            alias.symlink_to(path)
            self.env['FILMBAZ_ENV_FILE'] = str(alias)
            self.assertEqual(php(check, self.env).returncode, 3)
        self.env['FILMBAZ_ENV_FILE'] = str(transfer.ROOT / '.env.example')
        self.assertEqual(php(check, self.env).returncode, 3)


class Localization(browser.BrowserTest):
    def client(self, jar=None):
        jar = http.cookiejar.CookieJar() if jar is None else jar
        return urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar)), jar

    def login_page(self, client):
        with self.request(client, 'login.php') as response:
            page = response.read().decode()
            return page, re.search(r'name="csrf" value="([a-f0-9]+)"', page)[1]

    def choose(self, client, locale, csrf, page='login.php'):
        return self.request(client, 'locale.php', {'locale': locale, 'csrf': csrf, 'page': page})

    def test_preferences_and_authentication_rotation(self):
        jar = http.cookiejar.MozillaCookieJar(str(self.h.path / 'preferences.txt'))
        session, _ = self.client(jar)
        session.addheaders = [('Accept-Language', 'fa-IR,fa;q=0.9')]
        page, token = self.login_page(session)
        self.assertIn('<html lang="en" dir="ltr">', page)
        self.assertIn('<title>HostFileForge — Sign in</title>', page)
        valid = {'username': 'admin', 'password': self.password, 'csrf': token}
        with self.assertRaises(urllib.error.HTTPError) as error:
            self.choose(session, 'fa', 'invalid')
        self.assertEqual(error.exception.code, 403)
        with self.assertRaises(urllib.error.HTTPError) as error:
            self.choose(session, '../fa', token)
        self.assertEqual(error.exception.code, 400)
        with self.choose(session, 'fa', token, '//example.invalid') as response:
            self.assertTrue(response.geturl().endswith('/login.php'))
        cookie = next(c for c in jar if c.name == 'filmbaz_locale')
        self.assertEqual(cookie.value, 'fa')
        self.assertEqual(cookie.path, '/')
        self.assertFalse(cookie.domain_specified)
        self.assertIn('HttpOnly', cookie._rest)
        self.assertEqual(cookie._rest.get('SameSite'), 'Lax')
        self.assertGreater(cookie.expires, int(time.time()) + 364 * 86400)
        self.assertIn('<html lang="fa" dir="rtl">', self.login_page(session)[0])

        with self.request(session, 'login.php', valid) as response:
            page = response.read().decode()
        self.assertIn('<html lang="fa" dir="rtl">', page)
        csrf = re.search(r'name="csrf-token" content="([a-f0-9]+)"', page)[1]
        with self.request(session, 'logout.php', {'csrf': csrf}) as response:
            self.assertIn('<html lang="fa" dir="rtl">', response.read().decode())
        jar.save()
        reopened = http.cookiejar.MozillaCookieJar(jar.filename)
        reopened.load()
        new_session, _ = self.client(reopened)
        page, token = self.login_page(new_session)
        self.assertIn('<html lang="fa" dir="rtl">', page)
        with self.request(new_session, 'login.php', {**valid, 'csrf': token}) as response:
            page = response.read().decode()
        self.assertIn('<html lang="fa" dir="rtl">', page)
        csrf = re.search(r'name="csrf-token" content="([a-f0-9]+)"', page)[1]
        original = b'partial fixture'
        digest = hashlib.sha256(original).hexdigest()
        upload_request = urllib.request.Request(self.url + 'downloadFileManager/uploadAction.php',
            json.dumps({'action': 'create', 'filename': 'fixture.mkv', 'folder': '', 'size': 15,
                        'sha256': digest, 'request': secrets.token_hex(16)}).encode(),
            {'Content-Type': 'application/json', 'X-CSRF-Token': csrf})
        with new_session.open(upload_request, timeout=30) as response:
            upload = json.load(response)
        chunk = original[:7]
        upload_url = self.url + 'downloadFileManager/uploadAction.php?id=' + upload['id']
        put = urllib.request.Request(upload_url, chunk, method='PUT', headers={'X-CSRF-Token': csrf,
            'Content-Type': 'application/octet-stream', 'Upload-Offset': '0',
            'Upload-Sha256': hashlib.sha256(chunk).hexdigest()})
        with new_session.open(put, timeout=30) as response:
            partially_uploaded = json.load(response)
        origin_digest = self.h.source(2 * transfer.MIB)
        with self.request(new_session, 'api.php?action=download', {'uid': 'locale-resume', 'csrf': csrf,
                          'url': self.h.origin + '/media.mkv', 'file_name': 'locale-fixture.mkv',
                          'sha256': origin_digest}) as response:
            before = json.load(response)
        with self.request(new_session, 'api.php?action=step', {'uid': 'locale-resume', 'csrf': csrf}) as response:
            after_step = json.load(response)
        self.assertEqual(after_step['downloaded'], transfer.MIB)
        with self.choose(new_session, 'en', csrf, 'remote-downloader.php') as response:
            self.assertIn('<html lang="en" dir="ltr">', response.read().decode())
        with self.request(new_session, 'api.php?action=progress&uid=locale-resume') as response:
            after = json.load(response)
        self.assertEqual((after['uid'], after['downloaded']), (before['uid'], after_step['downloaded']))
        self.assertNotEqual(after['msg'], after_step['msg'])
        with new_session.open(upload_url, timeout=30) as response:
            self.assertEqual(json.load(response)['received'], partially_uploaded['received'])
        changed = secrets.token_urlsafe(24)
        self.h.configure(password_hash=subprocess.check_output(
            [transfer.PHP, '-r', 'echo password_hash($argv[1], PASSWORD_DEFAULT);', '--', changed], text=True))
        with self.assertRaises(urllib.error.HTTPError) as error:
            self.request(new_session, 'api.php?action=jobs')
        self.assertEqual(error.exception.code, 401)
        result = php("require 'bootstrap.php'; echo json_encode(Uploads::status());", self.h.env)
        self.assertEqual(result.returncode, 0, result.stderr.decode(errors='replace'))
        self.assertIn(upload['id'], result.stdout.decode())

    def test_invalid_cookie_and_fail_closed(self):
        session, _ = self.client()
        session.addheaders = [('Cookie', 'filmbaz_locale=invalid')]
        page, token = self.login_page(session)
        self.assertIn('<html lang="en" dir="ltr">', page)
        session.addheaders = []
        self.h.configure(password_hash='invalid-hash')
        with self.assertRaises(urllib.error.HTTPError) as error:
            self.request(session, 'login.php', {'username': 'admin', 'password': self.password, 'csrf': token})
        self.assertEqual(error.exception.code, 503)
        self.assertIn(b'Set up an administrator password', error.exception.read())

    def test_chrome_screenshots(self):
        if not OPTIONS.chrome:
            self.skipTest('Set --chrome to a local Chromium executable')
        node = shutil.which('node')
        if not node:
            self.skipTest('Node with WebSocket support is required for CDP')
        folder = self.h.downloads / 'Demo'
        folder.mkdir(exist_ok=True)
        (folder / 'sample-clip.mkv').write_bytes(b'synthetic media fixture')
        (folder / 'example.en.srt').write_text('1\n00:00:00,000 --> 00:00:02,000\nSynthetic subtitle.\n', encoding='utf-8')
        result = subprocess.run([node, str(Path(__file__).with_name('mission07_browser.cjs')), self.url, OPTIONS.chrome,
                                 str(self.h.path / 'chrome-m07'), OPTIONS.screenshots or ''],
                                input=json.dumps({'password': self.password}).encode(),
                                capture_output=True, timeout=280)
        self.assertEqual(result.returncode, 0, result.stderr.decode(errors='replace'))
        print(result.stdout.decode().strip())
        if not OPTIONS.screenshots:
            return
        assets = transfer.ROOT / 'assets' / 'site-branding'
        created = not assets.exists()
        assets.mkdir(exist_ok=True)
        name = 'branding-fixture-' + secrets.token_hex(8) + '.png'
        image = assets / name

        def chunk(kind, data):
            return struct.pack('>I', len(data)) + kind + data + struct.pack('>I', zlib.crc32(kind + data))

        rows = [b'\0' + b''.join(b'\x11\x18\x27' if (x + y) % 12 < 6 else b'\x38\xbd\xf8'
                                for x in range(32)) for y in range(32)]
        image.write_bytes(b'\x89PNG\r\n\x1a\n' + chunk(b'IHDR', struct.pack('>IIBBBBB', 32, 32, 8, 2, 0, 0, 0))
                          + chunk(b'IDAT', zlib.compress(b''.join(rows))) + chunk(b'IEND', b''))
        try:
            for locale, brand in [('en', 'Example Media'), ('fa', 'رسانهٔ آزمایشی')]:
                self.h.configure(site_name=brand, site_logo_url='assets/site-branding/' + name,
                                 site_favicon_url='assets/site-branding/' + name)
                result = subprocess.run([node, str(Path(__file__).with_name('mission07_browser.cjs')), self.url,
                                         OPTIONS.chrome, str(self.h.path / ('chrome-brand-' + locale)),
                                         OPTIONS.screenshots],
                                        input=json.dumps({'brand': brand, 'brandLocale': locale}).encode(),
                                        capture_output=True, timeout=100)
                self.assertEqual(result.returncode, 0, result.stderr.decode(errors='replace'))
        finally:
            image.unlink()
            if created:
                assets.rmdir()


class EnvironmentWeb(unittest.TestCase):
    setUp = browser.BrowserTest.setUp
    stop = staticmethod(browser.BrowserTest.stop)
    request = browser.BrowserTest.request

    def configure_environment(self):
        private_file = self.h.path / 'server-private.env'
        hash_value = self.h.config['password_hash']
        private_file.write_text("FILMBAZ_USERNAME=environment-user\nFILMBAZ_PASSWORD_HASH='" + hash_value
                                + "'\nFILMBAZ_REQUIRE_HTTPS=false\n", encoding='utf-8')
        private_file.chmod(0o600)
        self.h.env['FILMBAZ_ENV_FILE'] = str(private_file)
        for key in ('FILMBAZ_USERNAME', 'FILMBAZ_PASSWORD_HASH'):
            self.h.env.pop(key, None)

    def test_web_cli_and_environment_exclusion(self):
        session = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        with self.request(session, 'login.php') as response:
            token = re.search(rb'name="csrf" value="([a-f0-9]+)"', response.read())[1].decode()
        with self.request(session, 'login.php', {'username': 'environment-user', 'password': self.password,
                          'csrf': token}) as response:
            self.assertTrue(response.geturl().endswith('/dashboard.php'))
        result = php("require 'bootstrap.php'; echo FILMBAZ['username'];", self.h.env)
        self.assertEqual(result.stdout, b'environment-user')
        for target in ('server-private.env', 'config.php', 'tools/setup-password.php'):
            with self.assertRaises(urllib.error.HTTPError) as error:
                self.request(session, target)
            self.assertEqual(error.exception.code, 404)


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--scratch', default=tempfile.gettempdir())
    parser.add_argument('--runtime-root', type=Path)
    parser.add_argument('--chrome', default=shutil.which('google-chrome'))
    parser.add_argument('--screenshots')
    OPTIONS, tests = parser.parse_known_args()
    transfer.OPTIONS = browser.OPTIONS = OPTIONS
    if OPTIONS.runtime_root:
        transfer.ROOT = OPTIONS.runtime_root.resolve(strict=True)
    unittest.main(argv=[__file__, *tests], verbosity=2)
