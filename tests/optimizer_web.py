"""Exercise published optimizer entry points, optionally from an extracted release."""

import argparse
import json
import os
import re
from pathlib import Path
import subprocess
import tempfile
import unittest
import urllib.error
import urllib.parse
import urllib.request

import browser
import transfer


class OptimizerWeb(unittest.TestCase):
    request_timeout = 90
    setUp = browser.BrowserTest.setUp
    stop = staticmethod(browser.BrowserTest.stop)
    signed_in = browser.BrowserTest.signed_in
    request = browser.BrowserTest.request

    def page(self, session, target="optimizer.php"):
        with self.request(session, target) as response:
            return response.read().decode(), response.headers

    def submit(self, session, csrf, action, **fields):
        with self.request(session, "optimizer.php", {"csrf": csrf, "action": action, **fields}) as response:
            return response.read().decode()

    def report(self, session):
        return json.loads(self.page(session, "optimizer.php?format=json")[0])

    @staticmethod
    def field(page, name):
        return re.search(fr'name="{name}" value="([a-f0-9]+)"', page)[1]

    def cli(self, code, *args, check=True):
        source = 'require "bootstrap.php"; ' + code
        return subprocess.run([transfer.PHP, '-r', source, *args], cwd=transfer.ROOT, env=self.h.env,
                              capture_output=True, timeout=30, check=check)

    def test_configuration_review_and_revision_guard(self):
        session, _, csrf = self.signed_in()
        initial = self.report(session)['configuration']
        generation = self.field(self.page(session)[0], 'generation')
        fields = {'generation': generation, 'profile': 'low-resource', 'review_required': 'yes'}

        def post(status, **values):
            body = urllib.parse.urlencode(dict(fields, csrf=csrf, **values)).encode()
            request = urllib.request.Request(self.url + 'optimizer.php', body, {'X-FilmBaz-JSON': '1'})
            try:
                response = session.open(request, timeout=30)
            except urllib.error.HTTPError as error:
                response = error
            with response:
                self.assertEqual(response.status, status)
                return json.load(response)

        review = post(200, action='preview_configuration', operation='apply_profile')
        self.assertTrue(any(row['changed'] for row in review['rows']))
        self.assertTrue(any(row['name'] == 'chunk_bytes' and row['manual'] and not row['changed'] for row in review['rows']))
        post(409, action='apply_profile', confirmed='yes')
        post(200, action='apply_profile', confirmed='yes', review=review['review'])
        applied = self.report(session)['configuration']
        self.assertNotEqual(applied['revision'], initial['revision'])
        post(409, action='apply_profile', confirmed='yes', review=review['review'])
        fields.update(generation=self.field(self.page(session)[0], 'generation'), version=applied['history'][1]['id'])
        rollback = post(200, action='preview_configuration', operation='rollback')
        post(200, action='rollback', confirmed='yes', review=rollback['review'])
        self.assertEqual(self.report(session)['configuration']['effective'], initial['effective'])

    def test_release_smoke(self):
        storage = self.h.path / 'uninitialized'
        downloads = storage / 'public' / 'nested' / 'dl'
        state = storage / 'private' / 'state'
        self.h.configure(download_dir=downloads.as_posix(), state_dir=state.as_posix())
        self.assertFalse(storage.exists())
        user, _, csrf = self.signed_in()
        private_config = Path(self.h.env['FILMBAZ_CONFIG'])
        config_digest = transfer.digest(private_config)
        self.assertTrue((downloads / '.htaccess').is_file())
        self.assertTrue((state / '.htaccess').is_file())
        with self.request(user, 'hosting-diagnostics.php?format=json') as response:
            self.assertTrue(json.load(response)['checks'])
        panel, headers = self.page(user)
        self.assertIn('Hosting Optimizer', panel)
        self.assertIn('INSUFFICIENT DATA', panel)
        self.assertIn('lang="fa" dir="rtl"', panel)
        self.assertIn("frame-ancestors 'none'", headers['Content-Security-Policy'])
        for folder in ('benchmarks', 'metrics', 'reports', 'recommendations', 'config-history', 'temp'):
            self.assertTrue((state / 'optimizer' / folder).is_dir(), folder)
        (downloads / 'existing.mkv').write_bytes(b'existing media')
        expected = self.h.source(9 * transfer.MIB)
        self.submit(user, csrf, 'benchmark_start', mode='quick', urls=self.h.origin + '/media.mkv?fixture_secret=redactme',
                    disk_mib='1', traffic_mib='12')
        active = self.report(user)
        self.assertEqual(active['benchmark']['state'], 'completed')
        self.assertGreater(active['benchmark']['traffic_bytes'], 1)
        self.assertLessEqual(active['benchmark']['traffic_bytes'], 12 * transfer.MIB)
        self.assertLessEqual(active['benchmark']['disk_peak_bytes'], transfer.MIB)
        self.assertTrue(active['benchmark']['disk'])
        self.assertNotIn('redactme', json.dumps(active))
        self.assertEqual(list((state / 'optimizer' / 'temp').iterdir()), [])
        panel = self.submit(user, csrf, 'analyze', goal='reliability')
        self.assertIn('Estimated profile comparison', panel)
        report = self.report(user)
        self.assertEqual(set(report['recommendation']['profiles']), {'low-resource', 'shared', 'balanced', 'high-speed'})
        current = report['configuration']['revision']

        def action(name, **fields):
            with self.request(user, 'api.php?action=' + name, {'uid': 'opt-smoke', 'csrf': csrf, **fields}) as response:
                return json.load(response)

        self.assertEqual(action('download', url=self.h.origin + '/media.mkv', file_name='smoke.mkv', sha256=expected)['status'], 'queued')
        initial = action('step')
        self.assertEqual(initial['downloaded'], transfer.MIB)
        partial = downloads / 'smoke.mkv.part'
        partial_before = transfer.digest(partial)
        generation = self.field(panel, 'generation')
        panel = self.submit(user, csrf, 'apply_profile', generation=generation, profile='low-resource', confirmed='yes')
        updated = self.report(user)['configuration']
        self.assertNotEqual(updated['revision'], current)
        self.assertEqual(updated['effective']['chunk_bytes'], transfer.MIB, 'manual value must survive profile apply')
        self.assertEqual(updated['effective']['max_workers'], 1)
        self.assertEqual(updated['history'][0]['reason'], 'profile')
        self.assertTrue((state / 'optimizer/config-history/backup.json').is_file())
        worker = self.cli('echo json_encode([FILMBAZ["optimizer_revision"], FILMBAZ["max_workers"]]);')
        self.assertEqual(json.loads(worker.stdout), [updated['revision'], 1])
        self.assertEqual(transfer.digest(partial), partial_before)
        generation = self.field(panel, 'generation')
        self.submit(user, csrf, 'rollback', generation=generation, version=updated['history'][1]['id'], confirmed='yes')
        self.assertEqual(self.report(user)['configuration']['revision'], current)
        run = subprocess.run([transfer.PHP, str(transfer.ROOT / 'worker.php'), '--scheduled', '--uid=opt-smoke', '--steps=1'],
                             cwd=transfer.ROOT, env=self.h.env, capture_output=True, timeout=30, check=True)
        self.assertEqual(json.loads(run.stdout)['downloaded'], 2 * transfer.MIB)
        for _ in range(25):
            job = action('step')
            if job['status'] == 'completed':
                break
        self.assertEqual(job['status'], 'completed', job)
        self.assertEqual(transfer.digest(downloads / 'smoke.mkv'), expected)
        self.assertIn(transfer.MIB, [offset for offset, *_ in self.h.server.requests])
        self.assertEqual((downloads / 'existing.mkv').read_bytes(), b'existing media')
        self.assertEqual(transfer.digest(private_config), config_digest)
        monitor = self.report(user)['monitoring']
        self.assertTrue(monitor['samples'])
        self.assertEqual(monitor['scheduler']['scheduled_starts'], 1)
        for fmt, content_type in [('txt', 'text/plain'), ('md', 'text/markdown')]:
            body, headers = self.page(user, 'optimizer.php?format=' + fmt)
            self.assertIn(content_type, headers['Content-Type'])
            self.assertIn('attachment', headers['Content-Disposition'])
            self.assertIn('hosting_environment', body)
            self.assertNotIn('redactme', body)
            self.assertNotIn('password_hash', body)
        with self.assertRaises(urllib.error.HTTPError) as response:
            self.page(user, 'optimizer/benchmarks/latest.json')
        self.assertEqual(response.exception.code, 404)
        self.submit(user, csrf, 'clear_metrics', confirmed='yes')
        self.assertEqual(self.report(user)['monitoring']['samples'], [])
        self.submit(user, csrf, 'clear_benchmarks', confirmed='yes')
        self.assertEqual(self.report(user)['benchmark']['state'], 'idle')
        self.assertEqual(transfer.digest(downloads / 'smoke.mkv'), expected)

    def test_security_and_configuration_fallback(self):
        anon, _ = self.page(urllib.request.build_opener())
        self.assertNotIn('id="benchmark-form"', anon)
        user, _, csrf = self.signed_in()
        for action, args, expected in (
            ('analyze', {'goal': 'speed'}, 403),
            ('apply_profile', {'profile': '../../config.php', 'confirmed': 'yes'}, 422),
            ('apply_profile', {'profile': 'shared'}, 422),
            ('benchmark_start', {'mode': 'advanced'}, 400),
            ('benchmark_start', {'mode': 'quick', 'traffic_mib': '33'}, 400),
        ):
            with self.assertRaises(urllib.error.HTTPError) as response:
                self.submit(user, 'invalid' if action == 'analyze' else csrf, action, **args)
            self.assertEqual(response.exception.code, expected)
            self.assertIn('security token is invalid' if expected == 403 else 'Hosting Optimizer', response.exception.read().decode())
        panel, _ = self.page(user, 'optimizer.php?done=%3Cimg%3E')
        self.assertNotIn('<img>', panel)
        generation = self.field(panel, 'generation')
        bad = self.cli('try { OptimizerConfig::validate(["source_ports"=>1], FILMBAZ); exit(1); } '
                       'catch (JobError $e) { echo $e->reason; } '
                       'try { OptimizerConfig::validate(["max_workers"=>17], FILMBAZ); exit(1); } '
                       'catch (JobError $e) { echo " rejected"; }')
        self.assertEqual(bad.stdout, b'optimizer_config rejected')
        updated = self.submit(user, csrf, 'apply_profile', generation=generation, profile='shared', confirmed='yes')
        self.assertNotEqual(generation, self.field(updated, 'generation'))
        with self.assertRaises(urllib.error.HTTPError) as response:
            self.submit(user, csrf, 'default', generation=generation, confirmed='yes')
        self.assertEqual(response.exception.code, 409)
        journal = self.h.state / 'optimizer/config-history/runtime.json'
        journal.write_bytes(b'{broken')
        report = self.report(user)['configuration']
        self.assertEqual(report['status'], 'fallback')
        self.assertEqual(report['history_status'], 'backup')
        self.assertEqual(report['effective'], report['configured'])
        panel = self.page(user)[0]
        self.submit(user, csrf, 'rollback', generation=self.field(panel, 'generation'), version=report['history'][0]['id'], confirmed='yes')
        panel = self.submit(user, csrf, 'default', generation=self.field(self.page(user)[0], 'generation'), confirmed='yes')
        self.assertIn('Configuration history', panel)
        self.h.configure(optimizer_runtime_enabled=False)
        self.assertEqual(self.report(user)['configuration']['status'], 'disabled')
        self.h.configure(optimizer_document_root=self.h.path.as_posix())
        with self.assertRaises(urllib.error.HTTPError) as response:
            self.page(user)
        self.assertEqual(response.exception.code, 503)
        self.assertIn('outside the web root', response.exception.read().decode())

    def test_concurrent_initialization_and_settings(self):
        state = self.h.path / 'nested' / 'private' / 'state'
        self.h.configure(state_dir=state.as_posix())
        command = [transfer.PHP, '-r', 'require "bootstrap.php"; OptimizerStore::root(); echo "ready";']
        self.assertFalse(state.exists())
        processes = [subprocess.Popen(command, cwd=transfer.ROOT, env=self.h.env, stdout=subprocess.PIPE,
                                      stderr=subprocess.PIPE) for _ in range(4)]
        for process in processes:
            output, error = process.communicate(timeout=30)
            self.assertEqual((process.returncode, output, error), (0, b'ready', b''))
        metrics = state / 'optimizer' / 'metrics'
        sentinel = metrics / 'fixture.txt'
        sentinel.write_bytes(b'preserve')
        self.cli('OptimizerStore::root();')
        self.assertEqual(sentinel.read_bytes(), b'preserve')
        view_code = '$r=OptimizerStore::root(); echo json_encode(OptimizerConfig::view($r));'
        config = json.loads(self.cli(view_code).stdout)
        self.cli('$r=OptimizerStore::root(); OptimizerConfig::apply($r, $argv[1], ["max_workers"=>1], "profile");', config['generation'])
        config = json.loads(self.cli(view_code).stdout)
        cmd = [transfer.PHP, '-r', 'require "bootstrap.php"; $r=OptimizerStore::root(); '
               'try { OptimizerConfig::rollback($r,$argv[1],$argv[2]); echo "applied"; } '
               'catch(JobError $e) { echo $e->reason; }', config['generation'], config['history'][1]['id']]
        processes = [subprocess.Popen(cmd, cwd=transfer.ROOT, env=self.h.env, stdout=subprocess.PIPE,
                                      stderr=subprocess.PIPE) for _ in range(2)]
        results = [process.communicate(timeout=30) for process in processes]
        self.assertTrue(all(not err for _, err in results), results)
        outcomes = [out for out, _ in results]
        self.assertEqual(outcomes.count(b'applied'), 1)
        self.assertTrue(b'busy' in outcomes or b'optimizer_stale' in outcomes, outcomes)

    def test_apply_generated_custom_recommendation(self):
        self.h.configure(optimizer_max_workers=1)
        user, _, csrf = self.signed_in()
        panel = self.submit(user, csrf, 'analyze', goal='low-resource')
        recommendation = self.report(user)['recommendation']
        self.assertEqual(recommendation['custom']['max_workers'], 1)
        fields = {'generation': self.field(panel, 'generation'), 'proposal': self.field(panel, 'proposal'), 'confirmed': 'yes'}
        with self.assertRaises(urllib.error.HTTPError) as response:
            self.submit(user, csrf, 'apply', **{**fields, 'proposal': 'invalid'})
        self.assertEqual(response.exception.code, 409)
        self.submit(user, csrf, 'apply', **fields)
        report = self.report(user)
        self.assertEqual(report['configuration']['effective']['max_workers'], 1)
        self.assertEqual(report['configuration']['history'][0]['reason'], 'recommendation')
        self.assertFalse(report['recommendation_applicable'])

    def test_optimizer_rejects_linked_role(self):
        self.cli('OptimizerStore::root([]);')
        outside = self.h.path / 'outside'
        outside.mkdir()
        sentinel = outside / 'existing.txt'
        sentinel.write_bytes(b'outside')
        alias = self.h.state / 'optimizer' / 'temp'
        try:
            alias.symlink_to(outside, target_is_directory=True)
        except OSError:
            if os.name != 'nt':
                raise
            attempt = subprocess.run(['cmd.exe', '/d', '/c', 'mklink', '/J', str(alias), str(outside)], capture_output=True)
            if attempt.returncode != 0:
                self.skipTest('local symlink and junction creation unavailable')
            self.addCleanup(alias.rmdir)
        else:
            self.addCleanup(alias.unlink)
        result = self.cli('try { OptimizerStore::root(["temp"]); exit(1); } catch(JobError $e) { echo $e->reason; }')
        self.assertIn(result.stdout, (b'storage_symlink', b'optimizer_storage'))
        self.assertEqual(sentinel.read_bytes(), b'outside')


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--runtime-root', type=Path)
    parser.add_argument('--scratch', default=tempfile.gettempdir())
    options, remaining = parser.parse_known_args()
    transfer.OPTIONS = options
    if options.runtime_root:
        transfer.ROOT = options.runtime_root.resolve()
    unittest.main(argv=[__file__, *remaining], verbosity=2)
