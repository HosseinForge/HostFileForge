"""Synthetic filesystem, process interruption, HTTP and extracted-runtime tests."""

import argparse
import csv
import hashlib
from html.parser import HTMLParser
import json
import os
from pathlib import Path
import re
import secrets
import subprocess
import tempfile
import time
import unittest
import urllib.error
import urllib.request
import urllib.parse

import browser
import transfer


DRIVER = Path(__file__).with_name('file_manager_driver.php')
MANAGER = 'downloadFileManager/'
MIB = transfer.MIB


class Operations(unittest.TestCase):
    def setUp(self):
        self.h = transfer.Harness()
        self.addCleanup(self.h.close)
        self.call('list')
        self.dl = self.h.downloads
        self.dl.mkdir(exist_ok=True)
        self.journal = self.h.state / 'file-manager-operation.json'
        self.private = self.h.state / 'file-manager'

    def command(self, *args):
        return [transfer.PHP, '-d', 'memory_limit=32M', str(DRIVER), str(transfer.ROOT), *args]

    def call(self, *args):
        run = subprocess.run(self.command(*args), env=self.h.env, capture_output=True, timeout=30, check=True)
        self.assertEqual(run.stderr, b'')
        return json.loads(run.stdout)

    def write(self, name, data=b'fixture'):
        path = self.dl / name
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_bytes(data)
        return path

    def crash(self, action, source, destination, point, during=None):
        marker = self.h.path / 'fm-crash-marker'
        marker.unlink(missing_ok=True)
        with subprocess.Popen(self.command(action, source, destination, point, 'crash'), env=self.h.env,
                              stdout=subprocess.PIPE, stderr=subprocess.PIPE) as process:
            try:
                browser.wait_for(lambda: marker.exists() or process.poll() is not None, seconds=20)
                self.assertTrue(marker.exists(), process.communicate(timeout=2) if process.poll() is not None else point)
                if during:
                    during()
            finally:
                if process.poll() is None:
                    process.kill()
                process.communicate(timeout=15)

    def recover(self, expected):
        identifier = json.loads(self.journal.read_text(encoding='utf-8'))['id']
        result = self.call('recover', identifier)
        self.assertEqual(result['status'], expected, result)
        return result

    def test_file_roundtrip_and_audit(self):
        source = self.write('فیلم آزمایشی.mkv', bytes(range(128)))
        copied = self.call('copy', source.name, 'نسخه/فیلم آزمایشی.mkv')
        self.assertEqual(copied['status'], 'success', copied)
        self.assertEqual((self.dl / 'نسخه/فیلم آزمایشی.mkv').read_bytes(), source.read_bytes())
        self.assertEqual(self.call('move', 'نسخه/فیلم آزمایشی.mkv', 'آرشیو/فیلم آزمایشی.mkv')['status'], 'success')
        self.assertEqual(self.call('rename', 'آرشیو/فیلم آزمایشی.mkv', 'آرشیو/بایگانی.mkv')['status'], 'success')
        self.assertEqual(self.call('delete', 'آرشیو/بایگانی.mkv')['status'], 'success')
        upper = self.write('CaseProbe.mkv')
        case_only = self.call('rename', upper.name, 'caseprobe.mkv')
        self.assertEqual(case_only['reason'] if os.name == 'nt' else case_only['status'],
                         'fm_case_only' if os.name == 'nt' else 'success')
        self.assertTrue(source.exists())
        self.assertFalse(self.journal.exists())
        self.assertFalse(list(self.private.glob('stage-*')))
        rows = [json.loads(row) for row in (self.private / 'audit.log').read_text(encoding='utf-8').splitlines()]
        self.assertEqual([row['action'] for row in rows[:4]], ['copy', 'move', 'rename', 'delete'])

    def test_directories_and_protected_entries(self):
        self.write('Tree/nested/a.mkv', b'a')
        self.write('Tree/b.mkv', b'b')
        (self.dl / 'Tree/empty').mkdir()
        (self.dl / 'Empty').mkdir()
        copied = self.call('copy', 'Tree', 'Copies/Tree')
        if copied.get('reason') == 'fm_directory_noreplace':
            self.assertFalse((self.dl / 'Copies').exists())
        else:
            self.assertEqual(copied['status'], 'success', copied)
            self.assertEqual((self.dl / 'Copies/Tree/nested/a.mkv').read_bytes(), b'a')
            self.assertEqual(self.call('copy', 'Empty', 'Copies/Empty')['status'], 'success')
            self.assertEqual(self.call('rename', 'Copies/Tree', 'Copies/Other')['status'], 'success')
            self.assertEqual(self.call('move', 'Copies/Other', 'Archive/Other')['status'], 'success')
            self.assertTrue((self.dl / 'Archive/Other/empty').is_dir())
        self.assertEqual(self.call('delete', 'Empty')['status'], 'success')
        sentinel = self.write('Tree/.retained', b'protected')
        excluded = self.call('delete', 'Tree')
        self.assertEqual(excluded['reason'], 'fm_protected')
        self.assertEqual(sentinel.read_bytes(), b'protected')
        self.assertEqual((self.dl / 'Tree/b.mkv').read_bytes(), b'b')
        sentinel.unlink()
        self.assertEqual(self.call('delete', 'Tree')['status'], 'success')
        self.assertFalse((self.dl / 'Tree').exists())

    def test_copy_faults_collision_and_retry(self):
        source = self.write('original.mkv', b'data' * 262144)
        for point, effect in [('after_temporary', 'permission'), ('during_copy', 'space'), ('before_fsync', 'quota'),
                              ('after_fsync', 'permission'), ('during_copy', 'slow')]:
            with self.subTest(point=point, effect=effect):
                result = self.call('copy', source.name, 'target/new.mkv', point, effect)
                if result['status'] == 'recovery_required':
                    self.recover('failed')
                else:
                    self.assertEqual(result['status'], 'failed', result)
                self.assertFalse((self.dl / 'target/new.mkv').exists())
                self.assertEqual(source.stat().st_size, MIB)
                self.assertFalse(self.journal.exists())
        result = self.call('copy', source.name, 'target/new.mkv', 'before_publish', 'compete')
        self.assertEqual(result['status'], 'failed', result)
        self.assertEqual((self.dl / 'target/new.mkv').read_bytes(), b'competing bytes')
        self.assertEqual(self.call('copy', source.name, 'target/new.mkv')['reason'], 'fm_exists')
        changed = self.call('copy', source.name, 'target/changed.mkv', 'after_copy', 'modify')
        self.assertEqual(changed['reason'], 'fm_source_changed', changed)
        self.assertFalse((self.dl / 'target/changed.mkv').exists())
        self.assertEqual(self.call('copy', source.name, 'target/changed.mkv')['status'], 'success')

    def test_direct_copy_deadline_reports_timeout_and_recovers(self):
        source = self.write('deadline.mkv', b'copy' * (MIB // 2))
        expected = transfer.digest(source)
        target = self.dl / 'target/deadline.mkv'
        result = self.call('copy', source.name, 'target/deadline.mkv', 'during_copy', 'slow')
        self.assertEqual(result['status'], 'recovery_required', result)
        self.assertEqual(result['reason'], 'fm_time_limit', result)
        self.assertTrue(result['recovery_required'])
        self.assertFalse(target.exists())
        self.assertEqual(transfer.digest(source), expected)
        self.recover('failed')
        self.assertFalse(self.journal.exists())
        self.assertEqual(transfer.digest(source), expected)
        self.assertFalse(target.exists())

    def test_crash_recovery_and_reservation(self):
        source = self.write('source.mkv', b'original')
        self.crash('copy', source.name, 'copy.mkv', 'before_publish', lambda: self.assertEqual(
            self.call('rename', source.name, 'else.mkv')['reason'], 'busy'))
        self.assertFalse((self.dl / 'copy.mkv').exists())
        self.recover('failed')
        self.crash('copy', source.name, 'copy.mkv', 'after_publish')
        self.assertEqual((self.dl / 'copy.mkv').read_bytes(), b'original')
        self.recover('success')
        self.crash('move', source.name, 'moved.mkv', 'after_publish')
        self.assertTrue(source.exists())
        self.assertEqual(self.h.start('reserved', digest='')['status'], 'queued')
        blocked = subprocess.check_output([transfer.PHP, '-r', 'require "bootstrap.php"; '
                                           'try {(new Downloader())->create("collision",$argv[1],"","moved.mkv","");} '
                                           'catch(JobError $e){echo $e->reason;}', self.h.origin + '/media.mkv'],
                                          cwd=transfer.ROOT, env=self.h.env)
        self.assertEqual(blocked, b'destination_busy')
        self.recover('success')
        self.assertFalse(source.exists())
        self.assertEqual((self.dl / 'moved.mkv').read_bytes(), b'original')
        self.assertEqual(self.call('recover', '0' * 32)['reason'], 'fm_stale')
        interrupted = self.call('move', 'moved.mkv', 'after-retry.mkv', 'before_unlink', 'permission')
        self.assertEqual(interrupted['status'], 'recovery_required', interrupted)
        self.assertTrue((self.dl / 'moved.mkv').exists())
        self.assertTrue((self.dl / 'after-retry.mkv').exists())
        self.recover('success')
        self.assertFalse((self.dl / 'moved.mkv').exists())

    def test_delete_fault_proof_and_corrupt_journal(self):
        self.write('folder/a.mkv', b'a')
        self.write('folder/b.mkv', b'b')
        keep = self.write('elsewhere.mkv', b'keep')
        self.crash('delete', 'folder', '', 'after_publish')
        self.assertFalse((self.dl / 'folder').exists())
        parts = next(self.private.glob('stage-*')) / 'payload'
        self.assertEqual(sorted(p.name for p in parts.iterdir()), ['a.mkv', 'b.mkv'])
        result = self.call('recover', json.loads(self.journal.read_text(encoding='utf-8'))['id'], '', 'during_cleanup', 'second_permission')
        self.assertEqual(result['status'], 'recovery_required')
        observed = result['quarantine']
        self.assertEqual(len(observed['remaining_files']), 1)
        self.assertEqual(sorted(observed['remaining_files'] + observed['removed_files']), ['a.mkv', 'b.mkv'])
        self.recover('success')
        self.assertEqual(keep.read_bytes(), b'keep')
        self.journal.write_bytes(b'{torn')
        if os.name != 'nt':
            self.journal.chmod(0o600)
        self.assertEqual(self.call('delete', keep.name)['reason'], 'fm_journal')
        self.assertTrue(keep.exists())

    def test_cleanup_keeps_unknown_and_replaced_temp(self):
        source = self.write('source.mkv', b'valid')
        self.crash('copy', source.name, 'target.mkv', 'after_copy')
        stage = next(self.private.glob('stage-*'))
        existing = stage / 'payload'
        original = stage / 'fixture-owned-original'
        existing.rename(original)
        existing.write_bytes(b'unknown')
        self.recover('recovery_required')
        self.assertEqual(existing.read_bytes(), b'unknown')
        self.assertEqual(original.read_bytes(), b'valid')
        self.assertFalse((self.dl / 'target.mkv').exists())

    def test_resource_limits_and_listing(self):
        self.assertEqual(self.call('list')['items'], [])
        self.write('listing/.fixture.mkv')
        self.write('listing/متن.mkv')
        self.write('listing/nested/x.mkv')
        for n in range(500):
            self.write(f'listing/f{n:03}.mkv')
        listing = self.call('list', 'listing')
        self.assertEqual(len(listing['items']), 400)
        self.assertTrue(listing['truncated'])
        self.assertLess(listing['memory'], 12 * MIB)
        print(json.dumps({'list_entries': 500, 'visible_max': 400, 'php_peak_bytes': listing['memory']}), flush=True)
        large = self.dl / 'too-large.mkv'
        for megabytes in (500, 1024, 2048, 4096, 4097):
            transfer.sparse_file(large, megabytes * MIB, b'')
            self.assertEqual(self.call('copy', large.name, 'new/copy.mkv')['reason'], 'fm_copy_limit')
            self.assertFalse((self.dl / 'new').exists())
        self.assertEqual(large.stat().st_size, 4097 * MIB)
        self.assertEqual(self.call('move', large.name, 'archive/huge.mkv')['status'], 'success')
        self.assertEqual((self.dl / 'archive/huge.mkv').stat().st_size, 4097 * MIB)

    def test_real_100_mib_copy(self):
        source = self.dl / 'physical.mkv'
        with source.open('wb') as stream:
            for index in range(100):
                stream.write(hashlib.shake_128(index.to_bytes(4, 'little')).digest(MIB))
        started = time.monotonic()
        result = self.call('copy', source.name, 'target/copied.mkv')
        self.assertEqual(result['status'], 'success', result)
        self.assertEqual(transfer.digest(source), transfer.digest(self.dl / 'target/copied.mkv'))
        print(json.dumps({'copy_bytes': result['planned_bytes'], 'elapsed_s': round(time.monotonic() - started, 3),
                          'lock_through_result_ms': result['lock_through_result_ms'], 'php_peak_bytes': result['php_peak_bytes'],
                          'sha256_equal': True}), flush=True)

    def test_denied_listing_does_not_read_as_empty(self):
        item = self.write('restricted/sentinel.mkv')
        parent = item.parent
        if os.name == 'nt':
            sid = next(csv.reader(subprocess.check_output(['whoami', '/user', '/fo', 'csv', '/nh'], text=True).splitlines()))[1]
            account = '*' + sid
            subprocess.run(['icacls', str(parent), '/deny', account + ':(RD)'], check=True, capture_output=True)
            self.addCleanup(subprocess.run, ['icacls', str(parent), '/remove:d', account], check=True, capture_output=True)
        elif os.geteuid() == 0:
            self.skipTest('root bypasses Unix directory modes')
        else:
            parent.chmod(0o300)
            self.addCleanup(parent.chmod, 0o700)
        result = self.call('list', 'restricted')
        self.assertIn(result['reason'], ('fm_unreadable', 'fm_protected'), result)
        self.assertEqual(self.call('delete', 'restricted')['status'], 'rejected')

    def test_linked_directory_is_excluded_and_preserved(self):
        target = self.h.path / 'outside'
        target.mkdir()
        sentinel = target / 'sentinel.mkv'
        sentinel.write_bytes(b'outside')
        parent = self.dl / 'inside'
        parent.mkdir()
        alias = parent / 'linked'
        try:
            alias.symlink_to(target, target_is_directory=True)
        except OSError:
            if os.name != 'nt':
                raise
            status = subprocess.run(['cmd.exe', '/d', '/c', 'mklink', '/J', str(alias), str(target)], capture_output=True)
            if status.returncode:
                self.skipTest('local symlink and junction creation unavailable')
            self.addCleanup(alias.rmdir)
        else:
            self.addCleanup(alias.unlink)
        self.assertEqual(self.call('list', 'inside')['items'], [])
        self.assertEqual(self.call('list', 'inside/linked')['reason'], 'fm_protected')
        self.assertEqual(self.call('delete', 'inside')['reason'], 'fm_protected')
        self.assertEqual(sentinel.read_bytes(), b'outside')

    def test_self_and_cross_volume_operations_preserve_files(self):
        leaf = self.write('parent/child.mkv')
        self.assertEqual(self.call('move', 'parent', 'parent/nested')['reason'], 'fm_overlap')
        self.assertEqual(leaf.read_bytes(), b'fixture')
        candidate = transfer.ROOT.parent
        if os.stat(candidate).st_dev == os.stat(self.h.path).st_dev:
            self.skipTest('the two available scratch roots have the same volume')
        with tempfile.TemporaryDirectory(prefix='filmbaz-other-volume-', dir=candidate) as temporary:
            self.h.configure(state_dir=(Path(temporary) / 'state').as_posix())
            source = '''require "bootstrap.php"; StorageInitializer::ensure(); define("DOWNLOAD_DIR", FILMBAZ["download_dir"]);
                require "downloadFileManager/lib/functions.php"; require "downloadFileManager/lib/Operations.php";
                $m = new FileManagerOperations(new ProgressManager());
                foreach (["delete", "copy"] as $a) {
                    try { $m->run($a, "parent/child.mkv", $a === "delete" ? null : "archive/child.mkv"); exit(1); }
                    catch (JobError $e) { echo $e->reason, PHP_EOL; }
                }'''
            run = subprocess.check_output([transfer.PHP, '-r', source], cwd=transfer.ROOT, env=self.h.env, timeout=30)
            self.assertEqual(run.splitlines(), [b'fm_cross_volume', b'fm_cross_volume'])
            self.assertEqual(leaf.read_bytes(), b'fixture')
            self.assertFalse((self.dl / 'archive').exists())

    def test_archive_collision_and_incomplete_job(self):
        self.h.source(2 * MIB)
        for status in ('queued', 'paused', 'retrying', 'verifying', 'finalizing', 'cancelled'):
            uid = 'job-' + status
            subprocess.check_output([transfer.PHP, '-r', 'require "bootstrap.php"; '
                                     '$job=(new Downloader())->create($argv[1],$argv[2],"work",$argv[1].".mkv",""); '
                                     '$p=new ProgressManager(); $m=$p->read($argv[1]); $m["status"]=$argv[3]; $p->save($m);',
                                     uid, self.h.origin + '/media.mkv', status], env=self.h.env, cwd=transfer.ROOT)
            self.assertEqual(self.call('delete', 'work')['reason'], 'fm_job_conflict')
            self.assertEqual(self.call('copy', self.write('keep.mkv').name, 'work/' + uid + '.mkv')['reason'], 'fm_job_conflict')
        self.assertEqual(self.call('delete', '')['reason'], 'fm_invalid')
        alias = self.dl / 'alias.mkv'
        os.link(self.dl / 'keep.mkv', alias)
        self.assertEqual(self.call('delete', alias.name)['reason'], 'fm_protected')
        self.assertTrue(alias.exists())


class Web(unittest.TestCase):
    php_memory_limit = '32M'
    setUp = browser.BrowserTest.setUp
    stop = staticmethod(browser.BrowserTest.stop)
    signed_in = browser.BrowserTest.signed_in
    request = browser.BrowserTest.request

    def post(self, session, csrf, action, item='', **fields):
        body = urllib.parse.urlencode({'csrf': csrf, 'action': action, 'item_path': item, **fields}).encode()
        req = urllib.request.Request(self.url + MANAGER + 'actions.php', data=body, headers={'Accept': 'application/json'})
        try:
            with session.open(req, timeout=30) as response:
                return response.status, json.load(response)
        except urllib.error.HTTPError as error:
            return error.code, json.load(error)

    def test_paginated_guards_bounded_batch_and_replay(self):
        client, _, csrf = self.signed_in()
        source = self.h.downloads / 'source'
        source.mkdir()
        (self.h.downloads / 'target').mkdir()
        for index in range(100):
            (source / f'entry-{index:03}.srt').write_bytes(b'old')

        class Rows(HTMLParser):
            def __init__(self):
                super().__init__()
                self.items = {}

            def handle_starttag(self, tag, attrs):
                values = dict(attrs)
                if tag == 'tr' and 'data-path' in values and 'data-guard' in values:
                    self.items[values['data-path']] = {'path': values['data-path'], 'guard': values['data-guard']}

        def read_listing(page=1, **filters):
            fields = {'view':'listing', 'path':'source', 'limit':'25', 'page':str(page), **filters}
            with self.request(client, MANAGER + 'downloadFileManager.php?' + urllib.parse.urlencode(fields)) as response:
                rows = Rows()
                rows.feed(json.load(response)['html'])
                return rows.items

        first = read_listing()
        later = read_listing(2)
        self.assertEqual(len(first), 25)
        self.assertEqual(len(later), 25)
        self.assertFalse(set(first) & set(later))
        self.assertEqual(list(read_listing(q='entry-027.srt', match='exact')), ['source/entry-027.srt'])
        self.assertFalse(read_listing(ext='mkv'))
        for count in (9,25,50,100):
            items = [{'path': f'source/entry-{index:03}.srt', 'guard': '0' * 64} for index in range(count)]
            code, rejected = self.post(client, csrf, 'bulk_copy', items=json.dumps(items), run_mode='background',
                                       target_path='target', request_id=f'{count:032x}')
            self.assertEqual((code, rejected['reason']), (422, 'fm_batch'))
        a = first['source/entry-000.srt']
        b = later['source/entry-027.srt']
        code, conflict = self.post(client, csrf, 'bulk_copy', items=json.dumps([a,a]), run_mode='background',
                                   target_path='target', request_id='a' * 32)
        self.assertEqual((code, conflict['reason']), (409, 'fm_overlap'))
        self.assertFalse(list((self.h.downloads / 'target').iterdir()))
        # Change a selected file from outside the application before submitting its original listing guard.
        (source / 'entry-000.srt').write_bytes(b'external revision')
        fields = {'items':json.dumps([a,b]), 'run_mode':'background', 'target_path':'target', 'request_id':'b' * 32}
        _, reply = self.post(client, csrf, 'bulk_copy', **fields)
        self.assertEqual(reply['status'], 'partial')
        self.assertEqual(reply['results'][0]['reason'], 'fm_stale')
        job_id = reply['results'][1]['operation_id']
        _, replay = self.post(client, csrf, 'bulk_copy', **fields)
        self.assertEqual(replay['results'][1]['operation_id'], job_id)
        subprocess.run([transfer.PHP, str(transfer.ROOT / 'worker.php'), '--file-operations-only',
                        '--operation=' + job_id, '--steps=8', '--budget=15'], cwd=transfer.ROOT, env=self.h.env,
                       capture_output=True, timeout=30, check=True)
        self.assertEqual((self.h.downloads / 'target/entry-027.srt').read_bytes(), b'old')
        self.assertFalse((self.h.downloads / 'target/entry-000.srt').exists())
        self.assertEqual((source / 'entry-000.srt').read_bytes(), b'external revision')

    def test_durable_batch_rejects_full_selection_before_mutation(self):
        client, _, csrf = self.signed_in()
        source = self.h.downloads / 'source'
        first = source / 'first'
        second = source / 'second'
        destination = self.h.downloads / 'output'
        first.mkdir(parents=True)
        second.mkdir()
        destination.mkdir()
        (first / 'same.srt').write_bytes(b'first')
        (second / 'same.srt').write_bytes(b'second')
        (second / 'other.srt').write_bytes(b'other')

        class Guards(HTMLParser):
            def __init__(self):
                super().__init__()
                self.values = {}

            def handle_starttag(self, tag, attrs):
                row = dict(attrs)
                if tag == 'tr' and 'data-guard' in row:
                    self.values[row['data-path']] = {'path': row['data-path'], 'guard': row['data-guard']}

        visible = Guards()
        for folder in ('source', 'source/first', 'source/second'):
            view = urllib.parse.urlencode({'path':folder, 'view':'listing'})
            with self.request(client, MANAGER + 'downloadFileManager.php?' + view) as response:
                visible.feed(json.load(response)['html'])

        def submit(paths, **overrides):
            options = {'items':json.dumps([visible.values[path] for path in paths]), 'durable_batch':'1',
                       'target_path':'output', 'run_mode':'background', 'request_id':secrets.token_hex(16)}
            return self.post(client, csrf, 'bulk_copy', **(options | overrides))

        a = 'source/first/same.srt'
        b = 'source/second/same.srt'
        c = 'source/second/other.srt'
        cases = [
            ([a,a], {}, 'fm_batch_destination'),
            ([a,b], {}, 'fm_batch_destination'),
            (['source/first', a], {}, 'fm_overlap'),
            ([a,c], {'conflict_policy':'merge_overwrite'}, 'fm_conflict_policy'),
        ]
        for paths, overrides, expected in cases:
            with self.subTest(expected=expected, paths=paths):
                status, result = submit(paths, **overrides)
                self.assertIn(status, (409, 422))
                self.assertEqual(result['reason'], expected)
        (destination / 'other.srt').write_bytes(b'foreign fixture')
        self.assertEqual(submit([a,c])[1]['reason'], 'fm_exists')
        self.assertEqual((destination / 'other.srt').read_bytes(), b'foreign fixture')
        (destination / 'other.srt').unlink()
        (second / 'other.srt').write_bytes(b'updated fixture')
        self.assertEqual(submit([a,c])[1]['reason'], 'fm_stale')
        self.assertFalse(list(destination.iterdir()))
        self.assertEqual((first / 'same.srt').read_bytes(), b'first')
        self.assertFalse(list((self.h.state / 'file-manager' / 'durable' / 'jobs').glob('*.job')))

    def test_package_smoke_completed_history_and_reuse(self):
        client, _, csrf = self.signed_in()
        expected = self.h.source(2 * MIB)
        self.assertFalse((self.h.state / 'file-manager').exists())
        for target in ('hosting-diagnostics.php', 'optimizer.php', MANAGER + 'downloadFileManager.php'):
            with self.request(client, target) as response:
                self.assertEqual(response.status, 200)
        original = self.h.downloads / 'keep.mkv'
        original.write_bytes(b'already exists')

        def action(name, uid='history', **fields):
            with self.request(client, 'api.php?action=' + name, {'uid': uid, 'csrf': csrf, **fields}) as response:
                return json.load(response)

        def current():
            with self.request(client, 'api.php?action=progress&uid=history') as response:
                return json.load(response)

        action('download', url=self.h.origin + '/media.mkv', file_name='published.mkv', sha256=expected)
        self.assertEqual(action('step')['downloaded'], MIB)
        self.assertEqual(self.post(client, csrf, 'delete', 'published.mkv.part')[1]['reason'], 'fm_protected')
        run = subprocess.check_output([transfer.PHP, str(transfer.ROOT / 'worker.php'), '--steps=10', '--scheduled'],
                                      cwd=transfer.ROOT, env=self.h.env, timeout=30)
        self.assertIn(b'completed', run)
        self.assertEqual(self.h.server.requests[-1][0], MIB)
        self.assertEqual(current()['file_url'], '/dl/published.mkv')
        self.assertEqual(self.post(client, csrf, 'copy', 'published.mkv', target_path='copies')[0], 200)
        self.assertEqual(self.post(client, csrf, 'move', 'published.mkv', target_path='archive')[0], 200)
        self.assertEqual(self.post(client, csrf, 'rename', 'archive/published.mkv', new_name='now.mkv')[0], 200)
        now = current()
        self.assertEqual((now['file'], now['published_file'], now['file_url']), ('published.mkv', 'now.mkv', '/dl/archive/now.mkv'))
        self.assertEqual(now['integrity']['source_sha256'], 'verified')
        self.assertEqual(transfer.digest(self.h.downloads / 'archive/now.mkv'), expected)
        self.assertEqual(action('download', 'reuse', url=self.h.origin + '/media.mkv', file_name='published.mkv', sha256=expected)['status'], 'queued')
        status, trash = self.post(client, csrf, 'delete', 'archive/now.mkv')
        self.assertEqual(status, 202)
        self.assertEqual(trash['status'], 'queued')
        self.assertTrue(current()['publication_available'])
        subprocess.run([transfer.PHP, str(transfer.ROOT / 'worker.php'), '--file-operations-only',
                        '--operation=' + trash['operation_id'], '--steps=12', '--budget=35'],
                       cwd=transfer.ROOT, env=self.h.env, capture_output=True, timeout=120, check=True)
        self.assertFalse(current()['publication_available'])
        self.assertFalse((self.h.downloads / 'archive' / 'now.mkv').exists())
        self.assertEqual(current()['integrity']['source_sha256'], 'verified')
        self.assertEqual(original.read_bytes(), b'already exists')

    def test_download_range_large_offsets_and_path_policy(self):
        client, _, csrf = self.signed_in()
        name = 'فیلم آزمایشی.mkv'
        data = bytes(range(256)) * 4
        (self.h.downloads / name).write_bytes(data)
        def fetch(file, method='GET', headers=None):
            return client.open(urllib.request.Request(self.url + MANAGER + 'downloadAction.php?' + urllib.parse.urlencode({'file': file}),
                                                     method=method, headers=headers or {}), timeout=15)

        with fetch(name) as response:
            self.assertEqual(response.read(), data)
            tag = response.headers['ETag']
            self.assertIn("filename*=UTF-8''%D9", response.headers['Content-Disposition'])
        with fetch(name, 'HEAD', {'Range': 'bytes=1-2'}) as response:
            self.assertEqual((response.status, int(response.headers['Content-Length']), response.read()), (200, 1024, b''))
        for header, expected, interval in [('bytes=2-5', data[2:6], '2-5'), ('bytes=-7', data[-7:], '1017-1023'),
                                           ('bytes=1020-', data[1020:], '1020-1023')]:
            with fetch(name, headers={'Range': header}) as response:
                self.assertEqual((response.status, response.read()), (206, expected))
                self.assertEqual(response.headers['Content-Range'], f'bytes {interval}/1024')
        for header in ('bytes=1024-', 'bytes=5-3', 'bytes=-0', 'bytes=bad'):
            with self.assertRaises(urllib.error.HTTPError) as response:
                fetch(name, headers={'Range': header})
            self.assertEqual(response.exception.code, 416)
            self.assertEqual(response.exception.headers['Content-Range'], 'bytes */1024')
        with fetch(name, headers={'Range': 'bytes=0-1,4-5'}) as response:
            self.assertEqual((response.status, response.read()), (200, data))
        with fetch(name, headers={'Range': 'bytes=0-1', 'If-Range': tag}) as response:
            self.assertEqual((response.status, response.read()), (200, data))
        large = self.h.downloads / 'huge.mkv'
        offset = 4 * 1024**3 + MIB
        transfer.sparse_file(large, offset + 4, b'huge')
        with fetch(large.name, headers={'Range': f'bytes={offset}-'}) as response:
            self.assertEqual((response.status, response.read()), (206, b'huge'))
            self.assertEqual(response.headers['Content-Range'], f'bytes {offset}-{offset + 3}/{offset + 4}')
        for protected in ('absolute/', '/outside.mkv', '../unknown.mkv', '%2e%2e/unknown.mkv', 'archive\\file.mkv',
                          '.htaccess', 'config.local.php', 'hidden.mkv.part', 'bad\rname.mkv'):
            with self.subTest(path=protected), self.assertRaises(urllib.error.HTTPError):
                fetch(protected)
        method = urllib.request.Request(self.url + MANAGER + 'actions.php')
        with self.assertRaises(urllib.error.HTTPError) as response:
            client.open(method)
        self.assertEqual(response.exception.code, 405)
        with self.assertRaises(urllib.error.HTTPError) as response:
            self.request(client, MANAGER + 'actions.php', {'action': 'delete', 'item_path': name})
        self.assertEqual(response.exception.code, 403)
        self.assertEqual(self.post(client, csrf, 'rename', name, new_name='<bad>.mkv')[1]['reason'], 'fm_invalid_name')
        self.assertEqual(self.post(client, csrf, 'rename', name, new_name='<bad>.mkv')[1]['quota_status'], 'UNKNOWN')
        self.assertEqual(self.post(client, csrf, 'delete', name, **{'current_path[]': 'bad'})[1]['reason'], 'fm_input')
        body = urllib.parse.urlencode([('csrf', csrf), ('action', 'move'), ('action', 'delete'), ('item_path', name)]).encode()
        with self.assertRaises(urllib.error.HTTPError) as response:
            client.open(urllib.request.Request(self.url + MANAGER + 'actions.php', data=body, headers={'Accept': 'application/json'}))
        self.assertEqual((response.exception.code, json.load(response.exception)['reason']), (400, 'fm_input'))
        with urllib.request.urlopen(self.url + MANAGER + 'downloadAction.php?file=' + urllib.parse.quote(name)) as anonymous:
            self.assertTrue(anonymous.geturl().endswith('/login.php'))

    def test_100_mib_stream_with_32_mib_php_limit_and_disconnect(self):
        client, _, _ = self.signed_in()
        expected = hashlib.sha256()
        file = self.h.downloads / 'stream.mkv'
        with file.open('wb') as source:
            for index in range(100):
                block = hashlib.shake_128(index.to_bytes(4, 'little')).digest(MIB)
                source.write(block)
                expected.update(block)
        target = MANAGER + 'downloadAction.php?file=stream.mkv'
        with self.request(client, target) as response:
            self.assertEqual(len(response.read(MIB // 4)), MIB // 4)
        actual = hashlib.sha256()
        count = 0
        with self.request(client, target) as response:
            for block in iter(lambda: response.read(MIB), b''):
                actual.update(block)
                count += len(block)
        self.assertEqual((count, actual.hexdigest()), (100 * MIB, expected.hexdigest()))


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--scratch', default=tempfile.gettempdir())
    parser.add_argument('--runtime-root', type=Path)
    OPTIONS, remaining = parser.parse_known_args()
    transfer.OPTIONS = OPTIONS
    if OPTIONS.runtime_root:
        transfer.ROOT = OPTIONS.runtime_root.resolve(strict=True)
    unittest.main(argv=[__file__, *remaining], verbosity=2)
