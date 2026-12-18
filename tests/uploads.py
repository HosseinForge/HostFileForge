"""Loopback HTTP admission, recovery and publication tests for browser uploads."""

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
import urllib.request

import browser
import transfer


class UploadTests(unittest.TestCase):
    def setUp(self):
        # The baseline must initialize storage before the upgraded app serves a request.
        self.socket_ready_only = self._testMethodName == 'test_upgrade_preserves_prior_operations_and_partial'
        browser.BrowserTest.setUp(self)

    stop = staticmethod(browser.BrowserTest.stop)
    signed_in = browser.BrowserTest.signed_in
    request = browser.BrowserTest.request

    def login(self):
        self.client, _, self.csrf = self.signed_in()

    def endpoint(self, identifier=''):
        return self.url + 'downloadFileManager/uploadAction.php' + ('?id=' + identifier if identifier else '')

    def send(self, identifier='', fields=None, raw=None, offset=0, sha=None, token=True, expected=200):
        headers = {'X-CSRF-Token': self.csrf} if token else {}
        data = None
        method = 'GET'
        if raw is not None:
            data, method = raw, 'PUT'
            headers.update({'Content-Type': 'application/octet-stream', 'Upload-Offset': str(offset),
                            'Upload-Sha256': sha or hashlib.sha256(raw).hexdigest()})
        elif fields is not None:
            data, method = json.dumps(fields).encode(), 'POST'
            headers['Content-Type'] = 'application/json'
        req = urllib.request.Request(self.endpoint(identifier), data, headers, method=method)
        try:
            with self.client.open(req, timeout=90) as response:
                status, result = response.status, json.load(response)
        except urllib.error.HTTPError as error:
            status, result = error.code, json.load(error)
        self.assertEqual(status, expected, result)
        return result

    def create(self, filename, data=None, *, size=None, sha=None, folder='', request=None, expected=201):
        return self.send(fields={'action': 'create', 'filename': filename, 'folder': folder,
                                 'size': len(data) if size is None else size,
                                 'sha256': hashlib.sha256(data).hexdigest() if sha is None else sha,
                                 'request': request or secrets.token_hex(16)}, expected=expected)

    def command(self, identifier, action, expected=200, **details):
        return self.send(identifier, {'action': action, **details}, expected=expected)

    def finalize(self, identifier, state='completed'):
        for _ in range(5):
            job = self.send(identifier)
            if job['state'] in {'completed', 'failed', 'recovery_required', 'cancelled'}:
                break
            result = subprocess.run([transfer.PHP, str(transfer.ROOT / 'worker.php'), '--scheduled',
                                     '--budget=35', '--steps=40'], cwd=transfer.ROOT, env=self.h.env,
                                    capture_output=True, timeout=180, check=True)
            self.assertEqual(result.stderr, b'', result.stderr.decode(errors='replace'))
        self.assertEqual(job['state'], state, job)
        return job

    def test_auth_validation_and_no_overwrite(self):
        with self.assertRaises(urllib.error.HTTPError) as invalid:
            urllib.request.urlopen(self.endpoint(), timeout=20)
        self.assertEqual(invalid.exception.code, 401)
        self.login()
        self.send(fields={'action': 'create'}, token=False, expected=403)
        self.create('empty.mkv', b'', expected=422)
        for name in ('../escape.mkv', '.htaccess', 'script.php.mkv', 'page.html.mkv', 'payload.svg'):
            self.create(name, b'sample', expected=422)
        self.create('good.mkv', b'sample', folder='../escape', expected=400)
        (self.h.downloads / 'old.mkv').write_bytes(b'existing')
        self.create('old.mkv', b'new', expected=409)
        job = self.create('reject.mkv', b'<?php echo 1;')
        self.send(job['id'], raw=b'<?php echo 1;')
        self.assertEqual(self.finalize(job['id'], 'failed')['reason'], 'upload_content')
        self.assertFalse((self.h.downloads / 'reject.mkv').exists())
        self.command(job['id'], 'cancel')
        self.assertEqual((self.h.downloads / 'old.mkv').read_bytes(), b'existing')

    def test_resume_replay_conflict_wrong_source_and_cancel(self):
        self.login()
        sample = b'first piece and second piece'
        request = secrets.token_hex(16)
        job = self.create('فیلم نمونه.mkv', sample, request=request)
        identifier = job['id']
        self.assertEqual(self.create('فیلم نمونه.mkv', sample, request=request)['id'], identifier)
        self.create('فیلم نمونه.mkv', b'other', request=request, expected=409)
        self.create('فیلم نمونه.mkv', b'other', expected=409)
        self.send(identifier, raw=sample[5:], offset=5, expected=409)
        self.send(identifier, raw=sample[:10], sha='0' * 64, expected=422)
        self.assertEqual(self.send(identifier)['offset'], 0)
        self.assertEqual(self.send(identifier, raw=sample[:10])['offset'], 10)
        self.assertEqual(self.send(identifier, raw=sample[:10])['offset'], 10)
        self.assertEqual(self.send(identifier)['replays'], 1)
        self.send(identifier, raw=sample[:10] + b'x', expected=409)
        self.command(identifier, 'pause')
        self.send(identifier, raw=sample[10:], offset=10, expected=409)
        self.request(self.client, 'logout.php', {'csrf': self.csrf}).close()
        self.login()
        self.command(identifier, 'resume', sha256=hashlib.sha256(b'B' * len(sample)).hexdigest(), expected=409)
        self.command(identifier, 'resume', sha256=hashlib.sha256(sample).hexdigest())
        self.assertEqual(self.send(identifier, raw=sample[10:], offset=10)['state'], 'uploaded')
        self.assertFalse((self.h.downloads / job['filename']).exists())
        self.assertIn('url', self.finalize(identifier))
        self.assertEqual((self.h.downloads / job['filename']).read_bytes(), sample)
        self.command(identifier, 'cancel', expected=409)
        stale = self.create('partial.mkv', b'longer sample')
        self.send(stale['id'], raw=b'longer')
        self.assertEqual(self.command(stale['id'], 'cancel')['state'], 'cancelled')
        self.assertFalse((self.h.downloads / 'partial.mkv').exists())
        self.create('partial.mkv', b'reserved again')

    def test_shared_reservations_and_destination_race(self):
        self.login()
        source = self.root_file('media.mkv', b'copy fixture')
        active = self.create('shared.mkv', b'upload fixture')
        conflict = self.h.call('create', 'shared', self.h.origin + '/media.mkv', '')
        self.assertEqual(conflict['error'], 'destination_busy')
        fields = {'action': 'rename', 'csrf': self.csrf, 'item_path': source.name, 'new_name': 'shared.mkv'}
        req = urllib.request.Request(self.url + 'downloadFileManager/actions.php', urllib.parse.urlencode(fields).encode(),
                                     headers={'Accept': 'application/json'})
        with self.assertRaises(urllib.error.HTTPError) as copy:
            self.client.open(req, timeout=30)
        self.assertEqual(json.load(copy.exception)['reason'], 'destination_busy')
        self.assertEqual(source.read_bytes(), b'copy fixture')
        self.send(active['id'], raw=b'upload fixture')
        target = self.root_file('shared.mkv', b'racing path')
        self.assertEqual(self.finalize(active['id'], 'recovery_required')['reason'], 'upload_destination')
        self.assertEqual(target.read_bytes(), b'racing path')

    def root_file(self, name, data):
        path = self.h.downloads / name
        path.write_bytes(data)
        return path

    def kill_at(self, identifier, point, data=b''):
        marker = self.h.path / 'upload-fault-ready'
        if marker.exists():
            marker.unlink()
        code = '''
        require "bootstrap.php";
        $marker = dirname(getenv("FILMBAZ_CONFIG")) . "/upload-fault-ready";
        $fault = static function (string $point) use ($argv, $marker): void {
            if ($point === $argv[2]) {
                file_put_contents($marker, $point);
                for (;;) { usleep(50000); }
            }
        };
        if (in_array($argv[2], ["after_sync", "after_checkpoint"], true)) {
            Uploads::receive($argv[1], 0, (int)$argv[3], $argv[4], STDIN, $fault);
        } else {
            Uploads::step($argv[1], microtime(true) + 10, $fault);
        }
        '''
        with subprocess.Popen([transfer.PHP, '-r', code, '--', identifier, point, str(len(data)), hashlib.sha256(data).hexdigest()],
                              env=self.h.env, cwd=transfer.ROOT, stdin=subprocess.PIPE, stderr=subprocess.PIPE) as runner:
            try:
                runner.stdin.write(data)
                runner.stdin.close()
                deadline = time.monotonic() + 60
                while not marker.is_file() and runner.poll() is None and time.monotonic() < deadline:
                    time.sleep(.025)
                self.assertTrue(marker.is_file(), runner.stderr.read().decode(errors='replace') if runner.poll() is not None else point)
                self.assertEqual(marker.read_text(), point)
                if point == 'after_sync':
                    self.assertEqual(self.send(identifier, raw=data, expected=409)['reason'], 'busy')
            finally:
                if runner.poll() is None:
                    runner.kill()
                runner.wait(timeout=30)

    def test_killed_php_checkpoint_and_publication_recovery(self):
        self.login()
        payload = b'chunk durability' * 8192
        job = self.create('before-commit.mkv', payload)
        identifier = job['id']
        self.kill_at(identifier, 'after_sync', payload)
        stage = self.h.state / 'uploads' / (identifier + '.payload')
        self.assertEqual(stage.stat().st_size, len(payload))
        self.assertEqual(self.send(identifier)['offset'], 0)
        self.assertEqual(self.send(identifier, raw=payload)['offset'], len(payload))
        # A cold HTTP slice may return while the hash is still in progress.
        browser.wait_for(lambda: self.command(identifier, 'step')['state'] == 'finalizing', seconds=90)
        self.kill_at(identifier, 'after_link')
        self.assertEqual(self.send(identifier)['state'], 'finalizing')
        self.assertEqual((self.h.downloads / 'before-commit.mkv').read_bytes(), payload)
        self.assertEqual(self.finalize(identifier)['state'], 'completed')
        self.assertFalse(stage.exists())
        job = self.create('after-commit.mkv', payload)
        self.kill_at(job['id'], 'after_checkpoint', payload)
        self.assertEqual(self.send(job['id'])['offset'], len(payload))
        self.assertEqual(self.send(job['id'], raw=payload)['replays'], 1)
        self.finalize(job['id'])

    def test_recovers_publication_after_private_stage_was_unlinked(self):
        self.login()
        payload = b'uploaded archive fixture' * 8192
        job = self.create('publication-cleanup.mkv', payload)
        identifier = job['id']
        self.send(identifier, raw=payload)
        browser.wait_for(lambda: self.command(identifier, 'step')['state'] == 'finalizing', seconds=90)
        self.kill_at(identifier, 'after_stage_unlink')
        stage = self.h.state / 'uploads' / (identifier + '.payload')
        published = self.h.downloads / 'publication-cleanup.mkv'
        self.assertFalse(stage.exists())
        self.assertEqual(self.send(identifier)['state'], 'published')
        expected = hashlib.sha256(payload).hexdigest()
        self.assertEqual(transfer.digest(published), expected)
        self.assertEqual(self.finalize(identifier)['state'], 'completed')
        self.assertEqual(self.finalize(identifier)['state'], 'completed')
        self.assertEqual(transfer.digest(published), expected)

    def test_sparse_upload_offsets(self):
        self.login()
        tail = b'checked offset ' * 65536
        for offset in (2 * transfer.GIB + transfer.MIB, 4 * transfer.GIB + transfer.MIB):
            with self.subTest(offset=offset):
                job = self.create(f'offset-{offset}.mkv', size=offset + len(tail) + 1, sha=hashlib.sha256(tail).hexdigest())
                root = self.h.state / 'uploads'
                stage = root / (job['id'] + '.payload')
                original_inode = stage.stat().st_ino
                transfer.sparse_file(stage, offset)
                self.assertEqual(stage.stat().st_ino, original_inode)
                record = root / (job['id'] + '.upload')
                state = json.loads(record.read_bytes())
                state['offset'] = offset
                record.write_text(json.dumps(state), encoding='utf-8')
                reply = self.send(job['id'], offset=offset, raw=tail)
                self.assertEqual(reply['offset'], offset + len(tail))
                with stage.open('rb') as stream:
                    stream.seek(offset)
                    self.assertEqual(stream.read(), tail)
                self.command(job['id'], 'cancel')
                self.assertFalse(stage.exists())

    def test_independent_worker_and_upload_share_the_tree(self):
        self.login()
        local = self.root_file('local-fixture.mkv', b'local copy fixture')
        expected = self.h.source(transfer.MIB)
        remote = self.h.start('independent-remote', digest=expected)
        self.assertEqual(remote['status'], 'queued')
        queued = subprocess.run([transfer.PHP, '-r', 'require "bootstrap.php"; '
                               'echo json_encode(FileOperationQueue::enqueue("copy","local-fixture.mkv","local-copy.mkv"));'],
                                env=self.h.env, cwd=transfer.ROOT, check=True, capture_output=True, timeout=60)
        self.assertEqual(json.loads(queued.stdout)['state'], 'queued')
        self.assertEqual(self.create('independent-remote.mkv', b'claimed', expected=409)['reason'], 'fm_job_conflict')
        self.assertEqual(self.create('local-copy.mkv', b'reserved', expected=409)['reason'], 'destination_busy')
        payload = b'upload fixture' * 32768
        job = self.create('independent-upload.mkv', payload)
        offset = len(payload) // 2
        self.send(job['id'], raw=payload[:offset])
        cmd = [transfer.PHP, str(transfer.ROOT / 'worker.php'), '--scheduled', '--budget=25', '--steps=20']
        with subprocess.Popen(cmd, cwd=transfer.ROOT, env=self.h.env, stderr=subprocess.PIPE, stdout=subprocess.PIPE) as worker:
            self.send(job['id'], raw=payload[offset:], offset=offset)
            output, error = worker.communicate(timeout=120)
        self.assertEqual(worker.returncode, 0, error.decode(errors='replace'))
        self.assertIn(b'"kind":"file_operation"', output)
        self.finalize(job['id'])
        self.assertEqual(transfer.digest(self.h.downloads / 'independent-remote.mkv'), expected)
        self.assertEqual((self.h.downloads / 'local-copy.mkv').read_bytes(), local.read_bytes())
        self.assertEqual((self.h.downloads / 'independent-upload.mkv').read_bytes(), payload)

    def test_request_caps_and_digest_mismatch(self):
        self.h.configure(upload_max_chunk_bytes=65536, upload_max_active_sessions=1)
        self.login()
        payload = b'v' * 65537
        job = self.create('limited.mkv', payload)
        self.send(job['id'], raw=payload, expected=413)
        self.assertEqual(self.send(job['id'])['offset'], 0)
        self.create('second.mkv', b'sample', expected=429)
        self.command(job['id'], 'cancel')
        job = self.create('mismatch.mkv', b'expected')
        self.send(job['id'], raw=b'received')
        self.assertEqual(self.finalize(job['id'], 'failed')['reason'], 'upload_integrity')
        self.assertFalse((self.h.downloads / 'mismatch.mkv').exists())

    def test_prior_gap_validation_and_independent_uploads(self):
        self.login()
        self.h.configure(upload_max_pending_bytes=22)
        self.create('.user.ini', b'sample', expected=422)
        self.create('a' * 236 + '.mkv', b'sample', expected=422)
        self.send('invalid-id', expected=400)
        payload = b'first piece'
        first = self.create('first.mkv', payload)
        second = self.create('second.mkv', b'second data')
        self.create('extra.mkv', b'x', expected=429)
        code = '''
            require "bootstrap.php";
            $reasons = [];
            foreach ([["ab", 4], ["abcde", 4]] as [$body, $length]) {
                $input = fopen("php://temp", "w+b");
                fwrite($input, $body);
                rewind($input);
                try { Uploads::receive($argv[1], 0, $length, hash("sha256", $body), $input); }
                catch (JobError $failure) { $reasons[] = $failure->reason; }
                fclose($input);
            }
            echo json_encode($reasons);
        '''
        check = subprocess.run([transfer.PHP, '-r', code, '--', first['id']], cwd=transfer.ROOT, env=self.h.env,
                               timeout=90, check=True, capture_output=True)
        self.assertEqual(json.loads(check.stdout), ['upload_short_body', 'upload_long_body'])
        self.assertEqual(self.send(first['id'])['offset'], 0)
        self.send(first['id'], raw=payload)
        self.send(second['id'], raw=b'second data')
        self.finalize(first['id'])
        self.finalize(second['id'])
        self.assertEqual((self.h.downloads / 'first.mkv').read_bytes(), payload)
        self.assertEqual((self.h.downloads / 'second.mkv').read_bytes(), b'second data')

    def test_stricter_policy_preserves_previous_upload_record_and_payload(self):
        self.login()
        payload = b'previous upload after deployment'
        job = self.create('previous.mkv', payload)
        self.assertEqual(self.send(job['id'], raw=payload)['state'], 'uploaded')
        # Model a safe owned record admitted before the filename policy was tightened.
        update = '''
            require "bootstrap.php";
            $root = UploadStore::root();
            $job = UploadStore::read($root, $argv[1]);
            $job["filename"] = $job["destination"] = "previous.part.mkv";
            UploadStore::save($root, $job);
        '''
        subprocess.run([transfer.PHP, '-r', update, '--', job['id']], cwd=transfer.ROOT, env=self.h.env,
                       timeout=90, check=True, capture_output=True)
        self.assertEqual(self.send(job['id'])['offset'], len(payload))
        recovered = self.command(job['id'], 'step')
        self.assertEqual((recovered['state'], recovered['reason']), ('recovery_required', 'upload_filename'))
        self.assertEqual((self.h.state / 'uploads' / (job['id'] + '.payload')).read_bytes(), payload)
        self.assertFalse((self.h.downloads / 'previous.part.mkv').exists())
        self.assertEqual(self.create('independent.mkv', b'independent fixture')['state'], 'waiting_for_source')

    def test_upgrade_preserves_prior_operations_and_partial(self):
        if not OPTIONS.baseline_root:
            self.skipTest('set --baseline-root to the extracted Mission 03 release')
        code = '''
        require "bootstrap.php";
        StorageInitializer::ensure();
        file_put_contents(FILMBAZ["download_dir"] . "/older-trash.mkv", "existing trash");
        file_put_contents(FILMBAZ["download_dir"] . "/older-copy.mkv", "existing copy");
        $trash = FileOperationQueue::enqueue("trash", "older-trash.mkv", null);
        for ($round = 0; $round < 10; $round++) {
            $job = FileOperationQueue::step($trash["id"]);
            if ($job["state"] === "completed") break;
        }
        $copy = FileOperationQueue::enqueue("copy", "older-copy.mkv", "older-destination.mkv");
        FileOperationQueue::control($copy["id"], "pause");
        $download = new Downloader();
        $download->create("older-download", $argv[1], "", "older-download.mkv", $argv[2]);
        $download->step("older-download");
        echo json_encode([$job, $copy]);
        '''
        digest = self.h.source(2 * transfer.MIB)
        result = subprocess.run([transfer.PHP, '-r', code, '--', self.h.origin + '/media.mkv', digest],
                                cwd=OPTIONS.baseline_root, env=self.h.env, check=False, capture_output=True, timeout=100)
        self.assertEqual(result.returncode, 0, 'Baseline fixture setup failed: ' + result.stderr.decode('utf-8', errors='replace'))
        trash, paused = json.loads(result.stdout)
        self.assertEqual(trash['state'], 'completed')
        partial = self.h.downloads / 'older-download.mkv.part'
        before = transfer.digest(partial)
        copy_state, = self.h.state.rglob(paused['id'] + '.job')
        paused_before = copy_state.read_bytes()
        self.assertFalse((self.h.state / 'uploads').exists())
        policy = self.h.downloads / '.htaccess'
        previous_policy = policy.read_bytes()
        self.login()
        self.assertEqual(policy.read_bytes(), previous_policy)
        job = self.create('new-after-upgrade.mkv', b'upgrade fixture')
        self.send(job['id'], raw=b'upgrade fixture')
        for _ in range(10):
            final = self.command(job['id'], 'step')
            if final['state'] == 'completed':
                break
        self.assertEqual(final['state'], 'completed')
        self.assertEqual(transfer.digest(partial), before)
        self.assertEqual(copy_state.read_bytes(), paused_before)
        trash_data, = self.h.state.rglob(trash['id'] + '.job')
        self.assertEqual(json.loads(trash_data.read_bytes())['state'], 'completed')

    def test_smaller_local_upload_sizes(self):
        self.login()
        pattern = bytes(range(32, 127)) * 4096
        for size_mib, chunk_mib in [(1, 1), (10, 2), (50, 5)]:
            with self.subTest(size_mib=size_mib, chunk_mib=chunk_mib):
                source = self.h.path / 'smaller-upload-fixture'
                size = size_mib * transfer.MIB
                with source.open('wb') as stream:
                    remaining = size
                    while remaining:
                        remaining -= stream.write(pattern[:min(remaining, len(pattern))])
                expected = transfer.digest(source)
                name = f'{size_mib}-mib.mkv'
                job = self.create(name, size=size, sha=expected)
                started = time.monotonic()
                with source.open('rb') as stream:
                    offset = 0
                    while data := stream.read(chunk_mib * transfer.MIB):
                        result = self.send(job['id'], raw=data, offset=offset)
                        offset += len(data)
                        self.assertEqual(result['offset'], offset)
                ingress_seconds = time.monotonic() - started
                result = self.finalize(job['id'])
                published = self.h.downloads / name
                self.assertEqual(published.stat().st_size, size)
                self.assertEqual(transfer.digest(published), expected)
                print(json.dumps({key: result[key] for key in ('requests', 'write_ms', 'fsync_ms',
                      'verify_ms', 'publish_ms', 'peak_php_bytes')} | {
                    'size_mib': size_mib, 'chunk_mib': chunk_mib, 'ingress_seconds': ingress_seconds,
                }, sort_keys=True))

    def test_exact_200_mib_resume(self):
        self.login()
        size = 200 * transfer.MIB
        cut = 150 * transfer.MIB
        source = self.h.path / 'upload-source.bin'
        digest = hashlib.sha256()
        block = bytearray(os.urandom(transfer.MIB))
        with source.open('wb') as stream:
            for offset in range(0, size, transfer.MIB):
                block[:8] = offset.to_bytes(8, 'big')
                stream.write(block)
                digest.update(block)
        expected = digest.hexdigest()
        self.assertEqual(transfer.digest(source), expected)
        job = self.create('acceptance.mkv', size=size, sha=expected)
        identifier = job['id']
        step = 5 * transfer.MIB
        with source.open('rb') as stream:
            for offset in range(0, cut, step):
                self.assertEqual(self.send(identifier, raw=stream.read(step), offset=offset)['offset'], offset + step)
        stage, = (self.h.state / 'uploads').glob(identifier + '.payload')
        metadata, = (self.h.state / 'uploads').glob(identifier + '.upload')
        self.assertEqual(stage.stat().st_size, cut)
        self.assertEqual(json.loads(metadata.read_bytes())['offset'], cut)
        self.assertFalse((self.h.downloads / job['filename']).exists())
        self.request(self.client, 'logout.php', {'csrf': self.csrf}).close()
        self.login()
        self.assertEqual(self.send(identifier)['offset'], cut)
        self.command(identifier, 'resume', sha256=transfer.digest(source))
        with source.open('rb') as stream:
            stream.seek(cut)
            for offset in range(cut, size, step):
                self.assertEqual(self.send(identifier, raw=stream.read(step), offset=offset)['offset'], offset + step)
        result = self.finalize(identifier)
        published = self.h.downloads / job['filename']
        self.assertEqual(published.stat().st_size, size)
        self.assertEqual(transfer.digest(published), expected)
        self.assertEqual(result['received'], size)
        self.assertEqual(result['replays'], 0)
        self.assertFalse(stage.exists())
        print(json.dumps({'size': size, 'resume_offset': cut, 'remaining': size - cut, 'repeated_committed_bytes': 0,
                          'sha256': expected, 'state': result['state'], 'peak_php_bytes': result['peak_php_bytes'],
                          'write_ms': result['write_ms'], 'verify_ms': result['verify_ms'], 'publish_ms': result['publish_ms']}), flush=True)


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--scratch', default=tempfile.gettempdir())
    parser.add_argument('--runtime-root', type=Path)
    parser.add_argument('--baseline-root', type=Path)
    OPTIONS, names = parser.parse_known_args()
    transfer.OPTIONS = OPTIONS
    if OPTIONS.runtime_root:
        transfer.ROOT = OPTIONS.runtime_root.resolve(strict=True)
    unittest.main(argv=[__file__, *names], verbosity=2)
