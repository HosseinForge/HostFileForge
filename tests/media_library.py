"""Local acceptance for Media Library entry points and the shared worker queue."""

import argparse
import hashlib
import json
import os
from pathlib import Path
import secrets
import subprocess
import tempfile
import time
import unittest
import urllib.error
import urllib.parse
import zipfile

import browser
import transfer


class MediaLibraryTest(browser.BrowserTest):
    request_timeout = 90

    def setUp(self):
        self.socket_ready_only = self._testMethodName == 'test_upgrade_preserves_prior_upload_and_jobs'
        super().setUp()
        if not self.socket_ready_only:
            self.user, _, self.csrf = self.signed_in()

    def media(self, action, query=None, data=None, expected=200):
        url = self.url + 'downloadFileManager/mediaAction.php?' + urllib.parse.urlencode({'action': action, **(query or {})})
        body = json.dumps(data).encode() if data is not None else None
        req = urllib.request.Request(url, body, {'Content-Type': 'application/json', 'X-CSRF-Token': self.csrf})
        try:
            response = self.user.open(req, timeout=90)
        except urllib.error.HTTPError as error:
            response = error
        with response:
            data = json.load(response)
            self.assertEqual(response.getcode(), expected, data)
            return data

    def enqueue(self, kind, **fields):
        return self.media('enqueue', data={'type': 'media-' + kind, 'request': secrets.token_hex(16), **fields})

    def finish(self, job, *, steps=30, expected='completed'):
        start = time.monotonic()
        result = subprocess.run([transfer.PHP, str(transfer.ROOT / 'worker.php'), '--file-operations-only',
                                 '--operation=' + job['id'], '--budget=45', '--steps=' + str(steps)],
                                cwd=transfer.ROOT, env=self.h.env, capture_output=True, timeout=170)
        self.assertEqual(result.returncode, 0, result.stderr.decode(errors='replace'))
        data = self.media('result', {'id': job['id']})
        self.assertEqual(data['job']['state'], expected, data)
        print(json.dumps({'type': job['type'], 'seconds': round(time.monotonic() - start, 3),
                          'peak_bytes': data['job'].get('peak_memory_bytes'), 'phase': data['job']['phase']},
                         sort_keys=True))
        return data

    def fixture(self, path, content):
        file = self.h.downloads / path
        file.parent.mkdir(parents=True, exist_ok=True)
        file.write_bytes(content)
        return file

    def cli(self, code, *args):
        process = subprocess.run([transfer.PHP, '-r', 'require "bootstrap.php"; ' + code, '--', *args],
                                 cwd=transfer.ROOT, env=self.h.env, capture_output=True, timeout=90, check=True)
        self.assertEqual(process.stderr, b'', process.stderr.decode(errors='replace'))
        return json.loads(process.stdout)

    def test_batch_rename_and_undo(self):
        paths = ['فیلم Episode 10.Old.mkv', 'فیلم Episode 2.Old.mkv']
        hashes = {path: hashlib.sha256(path.encode()).hexdigest() for path in paths}
        for path in paths:
            self.fixture(path, path.encode())
        rules = {'find': '.Old', 'replace': '', 'base': 'فیلم', 'prefix': 'Series ', 'number': True, 'start': 7,
                 'step': 2, 'season': 3, 'quality': '720p', 'template': '{name}.S{season}E{episode}.{quality}.{extension}'}
        # A conflicting plan remains read-only and cannot be queued.
        conflict = self.media('plan', data={'paths': paths, 'rules': {'base': 'Same'}})
        self.assertTrue(all(row['reason'] == 'media_duplicate_name' for row in conflict['rows']))
        plan = self.media('plan', data={'paths': paths, 'rules': rules})
        self.assertEqual([row['target'] for row in plan['rows']], ['Series فیلم.S03E07.720p.mkv', 'Series فیلم.S03E09.720p.mkv'])
        self.assertEqual([row['source'] for row in plan['rows']], list(reversed(paths)))
        self.assertTrue(all(row['reason'] is None for row in plan['rows']), plan)
        job = self.enqueue('rename', paths=paths, rules=rules, approval=plan['approval'])
        result = self.finish(job)
        self.assertTrue(all(row['completed'] for row in result['rows']))
        for row in result['rows']:
            self.assertEqual(transfer.digest(self.h.downloads / row['target']), hashes[row['source']])
            self.assertFalse((self.h.downloads / row['source']).exists())
        undo = self.enqueue('undo', original=job['id'])
        self.assertTrue(all(row['completed'] for row in self.finish(undo)['rows']))
        for path, digest in hashes.items():
            self.assertEqual(transfer.digest(self.h.downloads / path), digest)

    def test_batch_recovery_after_destination_link(self):
        source = self.fixture('episode.mkv', b'durable rename source')
        expected = transfer.digest(source)
        paths = ['episode.mkv']
        rules = {'suffix': '-new'}
        plan = self.media('plan', data={'paths': paths, 'rules': rules})
        job = self.enqueue('rename', paths=paths, rules=rules, approval=plan['approval'])
        marker = self.h.path / 'rename-published'
        code = '''
            require "bootstrap.php";
            FileOperationQueue::step($argv[1], fault: static function(string $point) use ($argv): void {
                if ($point === "after_publish") {
                    file_put_contents($argv[2], $point);
                    for (;;) { usleep(50000); }
                }
            });
        '''
        with subprocess.Popen([transfer.PHP, '-r', code, '--', job['id'], str(marker)],
                              cwd=transfer.ROOT, env=self.h.env, stdout=subprocess.PIPE, stderr=subprocess.PIPE) as runner:
            try:
                browser.wait_for(lambda: marker.is_file() or runner.poll() is not None, seconds=90)
                self.assertTrue(marker.is_file(), runner.stderr.read().decode(errors='replace') if runner.poll() is not None else '')
            finally:
                if runner.poll() is None:
                    runner.kill()
                runner.wait(timeout=45)
        self.finish(job)
        self.assertFalse(source.exists())
        self.assertEqual(transfer.digest(self.h.downloads / 'episode-new.mkv'), expected)

    def test_move_undo_checks_existing_destination(self):
        source = self.fixture('original.mkv', b'contents before move')
        expected = transfer.digest(source)
        moved = self.cli('echo json_encode(FileOperationQueue::enqueue("move", "original.mkv", "moved.mkv"));')
        process = subprocess.run([transfer.PHP, str(transfer.ROOT / 'worker.php'), '--file-operations-only',
                                  '--operation=' + moved['id'], '--steps=20', '--budget=35'],
                                 cwd=transfer.ROOT, env=self.h.env, capture_output=True, timeout=100, check=True)
        self.assertIn(b'"state":"completed"', process.stdout)
        self.fixture('original.mkv', b'existing new destination')
        conflict = self.finish(self.enqueue('undo', original=moved['id']), expected='failed')
        self.assertEqual(conflict['rows'][0]['reason'], 'media_exists')
        self.assertEqual(source.read_bytes(), b'existing new destination')
        self.assertEqual(transfer.digest(self.h.downloads / 'moved.mkv'), expected)
        source.unlink()
        self.finish(self.enqueue('undo', original=moved['id']))
        self.assertEqual(transfer.digest(source), expected)

    def test_hash_duplicates_history_export_and_bookmark(self):
        sample = b'same data ' * 1800
        first = self.fixture('فیلم/یکی.mkv', sample)
        self.fixture('فیلم/همان.mkv', sample)
        self.fixture('فیلم/فرق.mkv', b'Y' * len(sample))
        os.link(first, self.h.downloads / 'فیلم' / 'alias.mkv')
        # The aliased inode is not read as an independent copy. Use a third independent copy.
        self.fixture('فیلم/نسخه.mkv', sample)
        expected = hashlib.sha256(sample).hexdigest()
        hashed = self.enqueue('hash', paths=['فیلم/همان.mkv'], expected=expected)
        checked = self.finish(hashed)['rows'][0]
        self.assertEqual(checked['sha256'], expected)
        self.assertTrue(checked['matches'])
        duplicates = self.finish(self.enqueue('duplicates', paths=['فیلم']))
        verified = [row for row in duplicates['rows'] if row['type'] == 'verified_duplicate']
        self.assertEqual(len(verified), 1)
        self.assertEqual(set(verified[0]['paths']), {'فیلم/همان.mkv', 'فیلم/نسخه.mkv'})
        self.assertEqual(verified[0]['sha256'], expected)
        aliases = [row for row in duplicates['rows'] if row['type'] == 'hard_link_alias']
        self.assertEqual(set(aliases[0]['paths']), {'فیلم/یکی.mkv', 'فیلم/alias.mkv'})
        self.assertEqual(len(list(first.parent.iterdir())), 5)
        job = self.enqueue('export', paths=['فیلم'])
        self.finish(job)
        with self.request(self.user, 'downloadFileManager/mediaAction.php?action=export&format=json&id=' + job['id']) as response:
            rows = json.load(response)
        self.assertEqual(len(rows), 3)
        self.assertTrue(all(row['url'].startswith('/dl/%D9') for row in rows), rows)
        self.assertTrue(all(row['public_http'] == 'unverified' for row in rows))
        saved = self.media('folders', data={'command': 'save', 'path': 'فیلم', 'title': 'آرشیو'})
        self.assertEqual(saved['bookmarks'][0]['title'], 'آرشیو')
        self.media('folders', data={'command': 'visit', 'path': 'فیلم'})
        self.assertEqual(self.media('folders')['recent'][0]['path'], 'فیلم')
        self.fixture('فیلم/همان.mkv', b'updated after successful hash')
        self.assertIsNone(self.media('result', {'id': hashed['id']})['rows'][0]['sha256'])
        self.finish(self.enqueue('history'))

    def test_selective_duplicate_trash_and_csv(self):
        body = b'duplicate filter fixture'
        kept = self.fixture('keep.mkv', body)
        discard = self.fixture('-review.mkv', body)
        exported = self.enqueue('export', paths=[discard.name, kept.name])
        self.finish(exported)
        with self.request(self.user, 'downloadFileManager/mediaAction.php?action=export&format=csv&id=' + exported['id']) as response:
            csv = response.read().decode()
        self.assertIn("'-review.mkv,", csv)
        job = self.enqueue('duplicates', paths=[discard.name, kept.name])
        result = self.finish(job)
        group, = (row for row in result['rows'] if row['type'] == 'verified_duplicate')
        fields = {'sha256': group['sha256'], 'keep': kept.name, 'paths': [discard.name], 'request': secrets.token_hex(16)}
        self.media('trash-duplicates', {'id': job['id']}, fields, expected=422)
        accepted = self.media('trash-duplicates', {'id': job['id']}, {**fields, 'confirmed': True})
        item, = accepted['rows']
        self.assertIn('job', item)
        run = subprocess.run([transfer.PHP, str(transfer.ROOT / 'worker.php'), '--file-operations-only', '--steps=14',
                              '--operation=' + item['job']], cwd=transfer.ROOT, env=self.h.env,
                             timeout=100, check=True, capture_output=True)
        self.assertIn(b'"state":"completed"', run.stdout)
        self.assertEqual(kept.read_bytes(), body)
        self.assertFalse(discard.exists())
        self.assertTrue((self.h.state / 'file-manager' / 'durable' / 'trash' / item['job']).exists())

    def test_scheduled_hash_with_remote_and_upload(self):
        remote_hash = self.h.source(transfer.MIB)
        remote = self.cli('echo json_encode((new Downloader())->create("independent-remote", $argv[1], "", "independent-remote.mkv", $argv[2]));',
                          self.h.origin + '/media.mkv', remote_hash)
        self.assertEqual(remote['status'], 'queued')
        sample = b'coexisting local library file'
        hashed = self.fixture('independent-hash.mkv', sample)
        job = self.enqueue('hash', paths=[hashed.name])
        copied = self.fixture('independent-copy-source.mkv', b'copy alongside other scheduled work')
        copy = self.cli('echo json_encode(FileOperationQueue::enqueue("copy", $argv[1], "independent-copy.mkv"));', copied.name)
        self.fixture('independent-scan/row.srt', b'count me')
        scan = self.enqueue('storage', paths=['independent-scan'])
        uploaded = self.cli('''
            $content = "upload independent of the hash";
            $upload = Uploads::begin("independent-upload.mkv", "", strlen($content), hash("sha256", $content), str_repeat("4", 32));
            $stream = fopen("php://temp", "w+b");
            fwrite($stream, $content);
            rewind($stream);
            Uploads::receive($upload["id"], 0, strlen($content), hash("sha256", $content), $stream);
            fclose($stream);
            echo json_encode($upload["id"]);
        ''')
        run = subprocess.run([transfer.PHP, str(transfer.ROOT / 'worker.php'), '--scheduled', '--steps=35', '--budget=35'],
                             cwd=transfer.ROOT, env=self.h.env, timeout=110, check=True, capture_output=True)
        self.assertIn(b'"kind":"upload"', run.stdout)
        self.assertIn(b'"kind":"file_operation"', run.stdout)
        self.assertEqual(self.media('result', {'id': job['id']})['rows'][0]['sha256'], hashlib.sha256(sample).hexdigest())
        self.assertEqual(self.cli('echo json_encode(FileOperationQueue::status($argv[1])["state"]);', copy['id']), 'completed')
        self.assertEqual(transfer.digest(self.h.downloads / 'independent-copy.mkv'), transfer.digest(copied))
        self.assertEqual(self.media('result', {'id': scan['id']})['summary']['files'], 1)
        self.assertEqual(transfer.digest(self.h.downloads / 'independent-remote.mkv'), remote_hash)
        self.assertEqual((self.h.downloads / 'independent-upload.mkv').read_bytes(), b'upload independent of the hash')
        self.assertEqual(self.cli('echo json_encode(Uploads::status($argv[1])["state"]);', uploaded), 'completed')

    def test_zip_roundtrip_and_limits(self):
        if not self.cli('echo json_encode(MediaArchive::supported());'):
            self.skipTest('ZipArchive capability unavailable')
        files = {'مجموعه/قسمت 1.mkv': b'local media data' * 65536, 'مجموعه/متن.srt': b'cue text'}
        for path, content in files.items():
            self.fixture(path, content)
        (self.h.downloads / 'مجموعه' / 'خالی').mkdir()
        create = self.enqueue('zip', paths=['مجموعه'], target='round-trip.zip')
        self.finish(create)
        with zipfile.ZipFile(self.h.downloads / 'round-trip.zip') as archive:
            self.assertIsNone(archive.testzip())
            self.assertIn('مجموعه/خالی/', archive.namelist())
            for path, content in files.items():
                self.assertEqual(hashlib.sha256(archive.read(path)).digest(), hashlib.sha256(content).digest())
        index = self.media('archive', {'path': 'round-trip.zip'})
        self.assertEqual(len(index['members']), 4)
        extract = self.enqueue('extract', source='round-trip.zip', target='بازسازی')
        self.finish(extract)
        for path, content in files.items():
            self.assertEqual(transfer.digest(self.h.downloads / 'بازسازی' / path), hashlib.sha256(content).hexdigest())
        self.assertTrue((self.h.downloads / 'بازسازی' / 'مجموعه' / 'خالی').is_dir())
        self.media('enqueue', data={'type': 'media-extract', 'source': 'round-trip.zip', 'target': 'بازسازی',
                                    'request': secrets.token_hex(16)}, expected=409)
        count_archive = self.h.downloads / 'count.zip'
        with zipfile.ZipFile(count_archive, 'w') as archive:
            for index in range(401):
                archive.writestr(f'{index}.srt', b'tiny file')
        self.assertEqual(self.media('archive', {'path': 'count.zip'}, expected=422)['reason'], 'media_zip_count')
        ratio = self.h.downloads / 'high-ratio.zip'
        with zipfile.ZipFile(ratio, 'w', compression=zipfile.ZIP_DEFLATED) as archive:
            archive.writestr('compressed.srt', b'A' * 8192)
        self.assertEqual(self.media('archive', {'path': ratio.name}, expected=422)['reason'], 'media_zip_limit')
        limits = self.cli('''
            $out = [];
            foreach (["/root.mkv", "../up.mkv", "C:/file.mkv", "script.php", ".htaccess", "nested.zip"] as $name) {
                try { MediaArchive::memberName($name, false); } catch (JobError $failure) { $out[] = $failure->reason; }
            }
            echo json_encode($out);
        ''')
        self.assertEqual(len(limits), 6)

    def test_extract_recovers_after_directory_publication(self):
        source = self.h.downloads / 'recovery.zip'
        sample = b'archive publication recovery fixture'
        with zipfile.ZipFile(source, 'w') as archive:
            archive.writestr('kept.srt', sample)
        job = self.enqueue('extract', source=source.name, target='recovered')
        marker = self.h.path / 'archive-published'
        script = '''
            require "bootstrap.php";
            for ($n = 0; $n < 10; $n++) {
                FileOperationQueue::step($argv[1], fault: static function(string $point) use ($argv): void {
                    if ($point === "media_archive_after_publication") {
                        file_put_contents($argv[2], $point);
                        for (;;) { usleep(50000); }
                    }
                });
            }
        '''
        with subprocess.Popen([transfer.PHP, '-r', script, '--', job['id'], str(marker)],
                              cwd=transfer.ROOT, env=self.h.env, stdout=subprocess.PIPE, stderr=subprocess.PIPE) as runner:
            try:
                browser.wait_for(lambda: marker.is_file() or runner.poll() is not None, seconds=100)
                self.assertTrue(marker.exists())
            finally:
                if runner.poll() is None:
                    runner.kill()
                runner.wait(timeout=45)
        published = self.h.downloads / 'recovered' / 'kept.srt'
        identity = published.stat().st_ino
        self.assertEqual(published.read_bytes(), sample)
        recovered = self.finish(job)
        self.assertEqual(recovered['job']['state'], 'completed')
        self.assertEqual(published.stat().st_ino, identity)
        self.assertEqual(transfer.digest(published), hashlib.sha256(sample).hexdigest())
        self.assertEqual(self.media('advance', {'id': job['id']}, {})['state'], 'completed')

    def test_storage_10000_and_paused_refresh(self):
        folder = self.h.downloads / 'inventory'
        folder.mkdir(parents=True, exist_ok=True)
        for index in range(10000):
            (folder / f'{index:05}.srt').write_bytes(b'12345')
        job = self.enqueue('storage', paths=['inventory'])
        self.media('control', {'id': job['id']}, {'command': 'pause'})
        self.assertEqual(self.media('result', {'id': job['id']})['job']['state'], 'paused')
        self.media('control', {'id': job['id']}, {'command': 'resume'})
        report = self.finish(job, steps=80)
        self.assertEqual(report['summary']['files'], 10000, report)
        self.assertEqual(report['summary']['bytes'], 50000)
        self.assertFalse(report['summary']['partial'])
        self.assertEqual(len(report['summary']['largest_files']), 20)
        job = self.enqueue('storage', paths=['inventory'])
        self.media('advance', {'id': job['id']}, {})
        (folder / 'new.srt').write_bytes(b'changed')
        timestamp = time.time() + 2
        os.utime(folder, (timestamp, timestamp))
        self.assertTrue(self.finish(job)['summary']['partial'])

    def test_hash_200_mib_checkpoints(self):
        size = 200 * transfer.MIB
        pattern = (b'local hash fixture ' * 65536)[:transfer.MIB]
        source = self.h.downloads / 'physical-hash.mkv'
        with source.open('wb') as stream:
            for _ in range(200):
                stream.write(pattern)
        self.assertEqual(source.stat().st_size, size)
        expected = transfer.digest(source)
        vector = subprocess.run(['node', str(Path(__file__).with_name('hash_vectors.js')), str(transfer.ROOT), str(source)],
                                capture_output=True, timeout=160, check=True)
        js = json.loads(vector.stdout)
        self.assertEqual(js['files'][1]['sha256'], expected)
        print(json.dumps(js, sort_keys=True))
        job = self.enqueue('hash', paths=[source.name], expected=expected)
        marker = self.h.path / 'hash-checkpoint-ready'
        script = '''
            require "bootstrap.php";
            $step = FileOperationQueue::step($argv[1], microtime(true) + 4);
            if (($step["verified_bytes"] ?? 0) <= 0) { exit(1); }
            file_put_contents($argv[2], json_encode($step["verified_bytes"]));
            for (;;) { usleep(50000); }
        '''
        with subprocess.Popen([transfer.PHP, '-r', script, '--', job['id'], str(marker)],
                              cwd=transfer.ROOT, env=self.h.env, stdout=subprocess.PIPE, stderr=subprocess.PIPE) as runner:
            try:
                browser.wait_for(lambda: marker.is_file() or runner.poll() is not None, seconds=100)
                self.assertTrue(marker.exists())
            finally:
                if runner.poll() is None:
                    runner.kill()
                runner.wait(timeout=45)
        partial = self.media('result', {'id': job['id']})
        self.assertGreater(partial['job']['verified_bytes'], 0)
        self.assertEqual(partial['job']['verified_bytes'], json.loads(marker.read_text()))
        self.assertLess(partial['job']['verified_bytes'], size)
        self.assertEqual(partial['rows'], [])
        result = self.finish(job, steps=50)
        self.assertEqual(result['rows'][0]['sha256'], expected)
        self.assertEqual(result['job']['verified_bytes'], size)
        print(json.dumps({'hash_200_mib': expected, 'physical_bytes': size}, sort_keys=True))

    def test_hash_rejects_altered_checkpoint(self):
        source = self.fixture('checkpoint.mkv', b'partially hashed' * 1100000)
        job = self.enqueue('hash', paths=[source.name])
        updated = self.cli('echo json_encode(FileOperationQueue::step($argv[1], microtime(true) + 4));', job['id'])
        self.assertGreater(updated['verified_bytes'], 0)
        record, = self.h.state.rglob(job['id'] + '.data')
        original = json.loads(record.read_text(encoding='utf-8'))
        original['task']['cursor']['offset'] += 1
        record.write_text(json.dumps(original), encoding='utf-8')
        result = self.finish(job, expected='failed')
        self.assertIsNone(result['rows'][0]['sha256'])
        self.assertIsNotNone(result['rows'][0]['reason'])

    def test_archive_limits_are_configured_and_checked(self):
        self.h.configure(archive_max_members=20, archive_max_entry_bytes=8, archive_max_total_bytes=384 * transfer.MIB)
        self.assertEqual(self.cli('echo json_encode(MediaArchive::limits());'),
                         {'members': 20, 'entry_bytes': 8, 'total_bytes': 384 * transfer.MIB})
        path = self.h.downloads / 'limit.zip'
        with zipfile.ZipFile(path, 'w') as archive:
            archive.writestr('valid.srt', b'local data')
        self.assertEqual(self.media('archive', {'path': path.name}, expected=422)['reason'], 'media_zip_limit')
        self.h.configure(archive_max_members=801)
        self.assertEqual(self.media('archive', {'path': path.name}, expected=422)['reason'], 'media_zip_config')

    def test_archive_total_integer_boundaries(self):
        cases = self.cli("""
            $total = new ReflectionMethod(MediaArchive::class, 'checkedTotal');
            $results = [];
            foreach ([[7, 3, 5, 10], [10, 0, 5, 10], [7, 4, 5, 10], [0, 6, 5, 10], [0, -1, 5, 10],
                      [0, '3', 5, 10], [0, 3.5, 5, 10], [PHP_INT_MAX - 1, 1, 5, PHP_INT_MAX],
                      [PHP_INT_MAX, 1, 5, PHP_INT_MAX]] as $case) {
                try { $results[] = $total->invoke(null, ...$case); }
                catch (JobError $error) { $results[] = $error->reason; }
            }
            echo json_encode($results);
        """)
        self.assertEqual(cases, [10, 10, *['media_zip_size'] * 5, 2 ** 63 - 1, 'media_zip_size'])

    def test_worker_rejects_invalid_cli_arguments(self):
        worker = str(transfer.ROOT / 'worker.php')
        for args in [
            [worker, '--unknown'], [worker, '--scheduled=yes'], [worker, '--steps'],
            [worker, '--steps=1', '--steps=2'], [worker, '--steps=1', 'extra'],
            [worker, '--', 'extra'],
            ['-r', 'unset($argv); require "worker.php";', '--', '--steps=1'],
        ]:
            with self.subTest(args=args):
                result = subprocess.run([transfer.PHP, *args],
                                        cwd=transfer.ROOT, env=self.h.env, capture_output=True, timeout=30)
                self.assertEqual(result.returncode, 2, result.stderr.decode(errors='replace'))
                self.assertIn(b'Usage: php worker.php', result.stderr)

    def test_upgrade_preserves_prior_upload_and_jobs(self):
        if not OPTIONS.baseline_root:
            self.skipTest('Previous runtime was not supplied')
        self.fixture('old-copy.mkv', b'copy before upgrade')
        self.fixture('old-trash.mkv', b'trash before upgrade')
        digest = self.h.source(2 * transfer.MIB)
        program = '''
            require "bootstrap.php";
            StorageInitializer::ensure();
            $part = "upload fixture before upgrade";
            $upload = Uploads::begin("old-upload.mkv", "", strlen($part), hash("sha256", $part), str_repeat("5", 32));
            $stream = fopen("php://temp", "w+b");
            $prefix = substr($part, 0, 7);
            fwrite($stream, $prefix);
            rewind($stream);
            Uploads::receive($upload["id"], 0, 7, hash("sha256", $prefix), $stream);
            fclose($stream);
            Uploads::control($upload["id"], "pause");
            $copy = FileOperationQueue::enqueue("copy", "old-copy.mkv", "old-copy-target.mkv");
            FileOperationQueue::control($copy["id"], "pause");
            $trash = FileOperationQueue::enqueue("trash", "old-trash.mkv", null);
            for ($n = 0; $n < 10; $n++) {
                $step = FileOperationQueue::step($trash["id"], microtime(true) + 4);
                if ($step["state"] === "completed") { break; }
            }
            $d = new Downloader();
            $remote = $d->create("old-remote", $argv[1], "", "old-remote.mkv", $argv[2]);
            $d->step($remote["uid"], microtime(true) + 12);
            MediaFiles::folders("save", "", "Previous version");
            echo json_encode([$upload["id"], $copy["id"], $trash["id"]]);
        '''
        old = subprocess.run([transfer.PHP, '-r', program, '--', self.h.origin + '/media.mkv', digest],
                             cwd=OPTIONS.baseline_root, env=self.h.env, capture_output=True, timeout=145)
        self.assertEqual(old.returncode, 0, old.stderr.decode(errors='replace'))
        upload, copy, trash = json.loads(old.stdout)
        persisted = self.h.state / 'uploads' / (upload + '.payload')
        partial = self.h.downloads / 'old-remote.mkv.part'
        self.assertEqual(persisted.read_bytes(), b'upload ')
        prior_partial = transfer.digest(partial)
        headers = [next(self.h.state.rglob(identifier + '.job')) for identifier in (copy, trash)]
        prior = [file.read_bytes() for file in headers]
        bookmarks = self.h.state / 'file-manager' / 'media-folders.json'
        old_bookmarks = bookmarks.read_bytes()
        policy = self.h.downloads / '.htaccess'
        old_policy = policy.read_bytes()
        self.user, _, self.csrf = self.signed_in()
        report = self.finish(self.enqueue('hash', paths=['old-copy.mkv']))
        self.assertEqual(report['rows'][0]['sha256'], transfer.digest(self.h.downloads / 'old-copy.mkv'))
        self.assertEqual(persisted.read_bytes(), b'upload ')
        self.assertEqual(transfer.digest(partial), prior_partial)
        self.assertEqual([file.read_bytes() for file in headers], prior)
        self.assertEqual(bookmarks.read_bytes(), old_bookmarks)
        self.assertEqual(policy.read_bytes(), old_policy)
        self.assertEqual(self.media('folders')['bookmarks'][0]['title'], 'Previous version')
        reply = self.media('plan', data={'paths': ['old-copy.mkv'], 'rules': {'suffix': '-new'}})
        self.assertEqual(reply['rows'][0]['reason'], 'destination_busy')

    def test_preview_and_local_access(self):
        import io
        import wave
        data = io.BytesIO()
        with wave.open(data, 'wb') as audio:
            audio.setparams((1, 2, 8000, 0, 'NONE', 'not compressed'))
            audio.writeframes(b'\x00\x00' * 8000)
        sample = data.getvalue()
        self.fixture('صوت.wav', sample)
        source = b'1\n00:00:00,000 --> 00:00:01,000\n' + 'درود'.encode()
        self.fixture('فارسی.srt', source)
        preview = self.media('text', {'path': 'فارسی.srt'})
        self.assertEqual(preview['cues'], 1)
        self.assertIn('درود', preview['text'])
        req = urllib.request.Request(self.url + 'downloadFileManager/downloadAction.php?' +
                                     urllib.parse.urlencode({'file': 'صوت.wav', 'preview': '1'}),
                                     headers={'Range': 'bytes=0-43'})
        with self.user.open(req) as response:
            self.assertEqual(response.status, 206)
            self.assertEqual(response.read(), sample[:44])
            self.assertTrue(response.headers['Content-Type'].startswith('audio/'))
        with self.assertRaises(urllib.error.HTTPError) as error:
            urllib.request.urlopen(self.url + 'downloadFileManager/mediaAction.php?action=folders')
        self.assertEqual(error.exception.code, 401)


if __name__ == '__main__':
    parser = argparse.ArgumentParser()
    parser.add_argument('--runtime-root', type=Path)
    parser.add_argument('--baseline-root', type=Path)
    parser.add_argument('--scratch', type=Path, default=tempfile.gettempdir())
    OPTIONS, unittest_args = parser.parse_known_args()
    transfer.OPTIONS = OPTIONS
    if OPTIONS.runtime_root:
        transfer.ROOT = OPTIONS.runtime_root.resolve()
    unittest.main(argv=[__file__, *unittest_args], verbosity=2)
