"""Verify optional branding, environment aliases and durable identity on loopback."""

import argparse
import base64
import hashlib
import json
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest

import browser
import transfer


def php(code, env=None, *args):
    process = subprocess.run([transfer.PHP, '-r', code, '--', *map(str, args)], cwd=transfer.ROOT,
                             env=env, capture_output=True, timeout=90)
    if process.returncode:
        raise AssertionError(process.stderr.decode(errors='replace'))
    return json.loads(process.stdout)


class BrandingConfiguration(unittest.TestCase):
    def test_environment_precedence(self):
        with tempfile.TemporaryDirectory() as scratch:
            path = Path(scratch) / 'settings.env'
            path.write_text('FILMBAZ_USERNAME=old-file\nHOSTFILEFORGE_USERNAME=new-file\n'
                            'HOSTFILEFORGE_SITE_NAME="Example Team"\n', encoding='utf-8')
            path.chmod(0o600)
            code = """
                putenv('FILMBAZ_USERNAME'); putenv('HOSTFILEFORGE_USERNAME');
                putenv('FILMBAZ_ENV_FILE=' . $argv[1]); putenv('HOSTFILEFORGE_ENV_FILE');
                $a = require 'config.php';
                putenv('FILMBAZ_USERNAME=old-process');
                $b = require 'config.php';
                putenv('HOSTFILEFORGE_USERNAME=new-process');
                $c = require 'config.php';
                putenv('HOSTFILEFORGE_ENV_FILE=');
                $d = require 'config.php';
                echo json_encode([$a['username'], $a['site_name'], $b['username'], $c['username'],
                    isset($d['site_name'])]);
            """
            self.assertEqual(php(code, None, path), ['new-file', 'Example Team', 'old-process', 'new-process', False])

    def test_name_and_image_validation(self):
        payload = [
            {}, {'site_name': ' \u200cدفتر Example & Co. '}, {'site_name': '   '},
            {'site_name': 'a' * 121}, {'site_name': 'bad\nname'}, {'site_name': 'bad\u202ename'},
            {'site_logo_url': 'https://images.example.com/team.png',
             'site_favicon_url': 'https://icons.example.com/team.ico', 'site_url': 'https://example.com/team'},
            *[{'site_logo_url': path, 'site_favicon_url': path, 'site_url': path} for path in
              ('javascript:alert(1)', 'data:image/png;base64,AAAA', '//example.com/a.png',
               'http://example.com/a.png', 'assets/site-branding/../a.png', 'https://example.com/%2e%2e/a.png',
               'https://example.com/a.svg', 'https://user@example.com/a.png#x', 'https://127.0.0.1/a.png')],
        ]
        result = php("""require 'lib/ProjectIdentity.php'; require 'lib/SiteBranding.php';
            $configs=json_decode($argv[1],true); echo json_encode(array_map(SiteBranding::resolve(...),$configs));""",
                     None, json.dumps(payload))
        self.assertEqual([it['name'] for it in result[:6]],
                         ['HostFileForge', '‌دفتر Example & Co.', *['HostFileForge'] * 4])
        self.assertEqual(result[6]['logo'], 'https://images.example.com/team.png')
        self.assertEqual(result[6]['favicon'], 'https://icons.example.com/team.ico')
        self.assertEqual(result[6]['url'], 'https://example.com/team')
        self.assertTrue(all(not it['logo'] and not it['favicon'] for it in result[7:]))
        self.assertTrue(all(not it['url'] for index, it in enumerate(result[7:]) if index != 6))

    def test_local_image_signature_and_fallback(self):
        with tempfile.TemporaryDirectory() as scratch:
            root = Path(scratch)
            (root / 'lib').mkdir()
            assets = root / 'assets' / 'site-branding'
            assets.mkdir(parents=True)
            for name in ('ProjectIdentity.php', 'project.json', 'SiteBranding.php'):
                shutil.copyfile(transfer.ROOT / 'lib' / name, root / 'lib' / name)
            tiny_png = base64.b64decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAACklEQVR4nGNgAAAAAgABSK+kcQAAAABJRU5ErkJggg==')
            (assets / 'test.png').write_bytes(tiny_png)
            (assets / 'wrong.png').write_text('<svg xmlns="http://www.w3.org/2000/svg"/>', encoding='utf-8')
            result = php("""require $argv[1].'/lib/ProjectIdentity.php'; require $argv[1].'/lib/SiteBranding.php';
                echo json_encode(SiteBranding::resolve(['site_logo_url'=>'assets/site-branding/test.png',
                    'site_favicon_url'=>'assets/site-branding/wrong.png']));""", None, root)
            self.assertEqual(result['logo'], 'assets/site-branding/test.png')
            self.assertIsNone(result['favicon'])


class BrandingWeb(unittest.TestCase):
    setUp = browser.BrowserTest.setUp
    stop = staticmethod(browser.BrowserTest.stop)
    signed_in = browser.BrowserTest.signed_in
    request = browser.BrowserTest.request

    def test_branding_preserves_session_and_queue(self):
        session, jar, csrf = self.signed_in()
        cookie = next(c.value for c in jar if c.name.startswith('FilmBazPro'))
        contents = b'branding fixture'
        (self.h.downloads / 'example.mkv').write_bytes(contents)
        digest = hashlib.sha256(contents).hexdigest()
        state = php("""require 'bootstrap.php';
            $copy = FileOperationQueue::enqueue('copy', 'example.mkv', 'other.mkv');
            $upload = Uploads::begin('upload.mkv', '', 16, $argv[1], str_repeat('a',32));
            echo json_encode([$copy['id'], $upload['id'], Uploads::account(), session_principal()]);""", self.h.env, digest)
        self.h.configure(site_name='Example & <Team> سایت', site_url='https://example.com/team',
                         site_logo_url='https://images.example.com/logo.png')
        for path in ('remote-downloader.php', 'downloadFileManager/downloadFileManager.php',
                     'downloadFileManager/uploads.php', 'downloadFileManager/operations.php',
                     'downloadFileManager/library.php', 'optimizer.php', 'hosting-diagnostics.php'):
            with self.request(session, path) as response:
                body = response.read().decode()
                self.assertIn('<title>Example &amp; &lt;Team&gt; سایت — ', body)
                self.assertIn('Powered by HostFileForge', body)
                self.assertEqual(response.headers['Content-Security-Policy'].split('img-src ')[1], "'self' https://images.example.com")
        self.assertEqual(next(c.value for c in jar if c.name.startswith('FilmBazPro')), cookie)
        with self.request(session, 'locale.php', {'csrf': csrf, 'locale': 'fa', 'page': 'remote-downloader.php'}) as response:
            body = response.read().decode()
            self.assertIn('lang="fa" dir="rtl"', body)
            self.assertIn('<bdi>Example &amp; &lt;Team&gt; سایت</bdi>', body)
        observed = php("""require 'bootstrap.php';
            echo json_encode([FileOperationQueue::status($argv[1])['id'], Uploads::status($argv[2])['id'],
                Uploads::account(), session_principal()]);""", self.h.env, state[0], state[1])
        self.assertEqual(observed, state)
        with self.request(session, 'logout.php', {'csrf': csrf}) as response:
            body = response.read().decode()
            self.assertIn('<title>Example &amp; &lt;Team&gt; سایت — ورود</title>', body)
            self.assertIn('/assets/brand/favicon.svg', body)


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--scratch', default=tempfile.gettempdir())
    parser.add_argument('--runtime-root', type=Path)
    options, names = parser.parse_known_args()
    transfer.OPTIONS = browser.OPTIONS = options
    if options.runtime_root:
        transfer.ROOT = options.runtime_root.resolve(strict=True)
    unittest.main(argv=[__file__, *names], verbosity=2)
