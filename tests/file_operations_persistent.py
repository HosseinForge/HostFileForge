"""Exercise durable File Manager jobs with isolated real files and killed PHP processes."""

import argparse
import hashlib
import json
import os
from pathlib import Path
import platform
import secrets
import shutil
import stat as file_stat
import subprocess
import tempfile
import time
import unittest

import transfer


DRIVER = transfer.ROOT / 'tests' / 'file_operations_driver.php'
OWNER_ACTIONS = {'queued', 'running', 'retry_wait'}
ACTIVE = OWNER_ACTIONS | {'paused', 'recovery_required'}
OPTIONS = None


class DurableOperations(unittest.TestCase):
    def setUp(self):
        self.h = transfer.Harness()
        self.addCleanup(self.h.close)
        self.root = self.h.downloads
        self.peak_php = 0
        self.marker = self.h.path / 'file-operation-crash'
        self.call('overview')

    def command(self, *args, runtime=None):
        restricted = (['-d', 'ffi.enable=false', '-d',
                       'disable_functions=proc_open,exec,shell_exec,system,passthru,popen']
                      if os.environ.get('HFF_TEST_PHP_ONLY') else [])
        return [transfer.PHP, *restricted, '-d', 'memory_limit=' + os.environ.get('HFF_FILE_OPERATION_MEMORY', '64M'), '-d', 'max_execution_time=0',
                str(DRIVER), str(runtime or transfer.ROOT), *map(str, args)]

    def call(self, *args, rejected=False, ffi=None, runtime=None):
        command = self.command(*args, runtime=runtime)
        if ffi is not None:
            command[1:1] = ['-d', f'ffi.enable={ffi}']
        process = subprocess.run(command, env=self.h.env, cwd=transfer.ROOT,
                                 capture_output=True, timeout=300)
        self.assertEqual(process.returncode, 0, process.stderr.decode('utf-8', 'replace'))
        self.assertEqual(process.stderr, b'', process.stderr.decode('utf-8', 'replace'))
        envelope = json.loads(process.stdout)
        self.peak_php = max(self.peak_php, envelope['peak_php_bytes'])
        if rejected:
            self.assertIn('error', envelope, envelope)
            return envelope['error']
        self.assertIn('result', envelope, envelope)
        return envelope['result']

    def queue(self, action, source='', destination='', trash='', request='', **kwargs):
        return self.call('enqueue', action, source, destination, trash, request, **kwargs)

    def get(self, identifier):
        return next(job for job in self.call('overview')['jobs'] if job['id'] == identifier)

    def trash(self, identifier):
        return next(entry for entry in self.call('overview')['trash'] if entry['id'] == identifier)

    @staticmethod
    def offset(job):
        return int(job.get('committed_bytes', job.get('bytes', 0)))

    def finish(self, identifier, expected='completed'):
        job = self.get(identifier)
        deadline = time.monotonic() + 7200
        stalled_at = time.monotonic()
        while job['state'] in OWNER_ACTIONS and time.monotonic() < deadline and time.monotonic() - stalled_at < 600:
            if job['state'] == 'retry_wait':
                time.sleep(.15)
            next_job = self.call('run-batch', identifier, 4) or self.get(identifier)
            metrics = ('state', 'phase', 'committed_bytes', 'verified_bytes', 'processed_files',
                       'inventory_entries', 'validation_entries', 'merge_planned', 'processed_entries')
            if any(next_job.get(key) != job.get(key) for key in metrics):
                stalled_at = time.monotonic()
            job = next_job
        self.assertEqual(job['state'], expected, job)
        return job

    def crash(self, identifier, point, offset=0, managed=False, control=None, runtime=None):
        if self.marker.exists():
            self.marker.unlink()
        with subprocess.Popen(self.command('run-to-fault', identifier, 8, point, offset, runtime=runtime),
                              env=self.h.env, cwd=transfer.ROOT, stdout=subprocess.PIPE,
                              stderr=subprocess.PIPE) as process:
            try:
                deadline = time.monotonic() + (1800 if offset >= transfer.GIB else 420)
                while not self.marker.exists() and process.poll() is None and time.monotonic() < deadline:
                    time.sleep(.025)
                self.assertTrue(self.marker.is_file(), f'no crash barrier at {point}')
                if managed:
                    # Interrogate the durable state with another process before dropping the OS lock.
                    self.assertTrue(self.call('overview')['worker_busy'])
                    self.assertEqual(self.get(identifier)['state'], 'running')
                if control is not None:
                    accepted = self.call('control', identifier, control)
                    self.assertTrue(accepted[control + '_requested'], accepted)
                evidence = json.loads(self.marker.read_text(encoding='ascii'))
                self.assertEqual(evidence['point'], point)
                self.peak_php = max(self.peak_php, evidence['peak_php_bytes'])
            finally:
                if process.poll() is None:
                    process.kill()
                out, err = process.communicate(timeout=30)
                if not self.marker.exists():
                    print(f'fault driver output: {(out, err)!r}', flush=True)
            self.assertNotEqual(process.returncode, 0)
            self.assertEqual(err, b'')
        self.assertFalse(self.call('overview')['worker_busy'])
        return evidence

    def evidence(self, case, **fields):
        record = {'case': case, 'peak_php_bytes': self.peak_php, **fields}
        encoded = json.dumps(record, sort_keys=True)
        print(encoded, flush=True)
        if OPTIONS.evidence:
            with Path(OPTIONS.evidence).open('a', encoding='utf-8') as stream:
                stream.write(encoded + '\n')

    def test_durable_bulk_capacity_replay_and_trash(self):
        sizes = [(8, 'copy'), (9, 'move'), (25, 'trash')]
        if os.environ.get('HFF_LARGE_BATCH'):
            sizes += [(50, 'copy'), (100, 'move'), (200, 'copy'), (200, 'trash')]
        for index, (size, kind) in enumerate(sizes):
            with self.subTest(kind=kind, size=size):
                source = self.root / f'bulk-{index}'
                target = self.root / f'output-{index}'
                source.mkdir()
                target.mkdir()
                expected = {}
                for number in range(size):
                    name = f'member-{number:03d}.mkv'
                    content = f'{kind}:{index}:{number}'.encode()
                    (source / name).write_bytes(content)
                    expected[name] = hashlib.sha256(content).hexdigest()
                request = secrets.token_hex(16)
                parent = self.call('enqueue-batch', kind, source.name, target.name if kind != 'trash' else '', request)
                identifier = parent['id']
                self.assertEqual(self.call('enqueue-batch', kind, source.name,
                                           target.name if kind != 'trash' else '', request)['id'], identifier)
                if index == 0:
                    fillers = []
                    for position in range(31):
                        name = f'filler-{position:02d}.mkv'
                        (self.root / name).write_bytes(b'filler')
                        fillers.append(self.queue('copy', name, 'copy-' + name)['id'])
                    self.assertEqual(self.call('step', identifier, 2)['state'], 'retry_wait')
                    self.assertEqual(self.call('batch-results', identifier, 1)['counts']['pending'], size)
                    for job in fillers:
                        self.call('control', job, 'cancel')
                    time.sleep(2.05)
                    self.crash(identifier, 'batch-outcome-committed')
                finished = self.finish(identifier)
                self.assertEqual((finished['processed_files'], finished['successful_files']), (size, size))
                results = self.call('batch-results', identifier, 1)
                self.assertEqual(results['counts']['completed'], size)
                self.assertEqual(results['pages'], (size + 19) // 20)
                if kind != 'trash':
                    actual = {f.name: hashlib.sha256(f.read_bytes()).hexdigest() for f in target.iterdir()}
                else:
                    trash = [item for item in self.call('overview')['trash'] if item['source'].startswith(source.name + '/')]
                    private = self.h.state / 'file-manager' / 'durable' / 'trash'
                    actual = {Path(item['source']).name: hashlib.sha256((private / item['id']).read_bytes()).hexdigest()
                              for item in trash}
                    restored = trash[0]
                    self.finish(self.queue('restore', trash=restored['id'])['id'])
                    self.assertEqual(hashlib.sha256((self.root / restored['source']).read_bytes()).hexdigest(),
                                     expected[Path(restored['source']).name])
                self.assertEqual(actual, expected)
                if kind == 'copy':
                    self.assertEqual({f.name: hashlib.sha256(f.read_bytes()).hexdigest() for f in source.iterdir()}, expected)
                    self.assertTrue(all((source / name).stat().st_ino != (target / name).stat().st_ino
                                        for name in expected))
                elif kind == 'move':
                    self.assertFalse(list(source.iterdir()))
                if OPTIONS.evidence:
                    out = Path(OPTIONS.evidence).parent
                    for label, content in [('expected', expected), ('actual', actual)]:
                        (out / f'bulk-{kind}-{size}-{label}.json').write_text(json.dumps(content, sort_keys=True), encoding='utf-8')
                self.evidence('bulk', kind=kind, size=size, sha256=hashlib.sha256(
                    json.dumps(actual, sort_keys=True).encode()).hexdigest(), **results['counts'])

    def test_durable_bulk_partial_cancel_and_retry(self):
        source = self.root / 'bulk'
        target = self.root / 'output'
        source.mkdir()
        target.mkdir()
        for number in range(9):
            (source / f'{number}.mkv').write_bytes(bytes([number]))
        # Item 2 shares the parent's job lock bucket.
        first = '0000000000000000000000000000013b'
        occupied = target / '0.mkv'
        occupied.write_bytes(b'external')
        self.assertEqual(self.call('enqueue-batch', 'copy', 'bulk', 'output', first, rejected=True), 'fm_exists')
        self.assertEqual(self.call('overview')['jobs'], [])
        occupied.unlink()
        parent = self.call('enqueue-batch', 'copy', 'bulk', 'output', first)
        occupied.write_bytes(b'external')
        self.finish(parent['id'], 'partially_completed')
        self.assertEqual(occupied.read_bytes(), b'external')
        self.assertEqual(self.call('batch-results', parent['id'], 1)['counts']['failed'], 1)
        good = target / '1.mkv'
        expected_inode = good.stat().st_ino
        occupied.unlink()
        # Emulate an interruption after the retry detail committed and before the parent was requeued.
        private = self.h.state / 'file-manager' / 'durable' / 'jobs' / (parent['id'] + '.data')
        record = json.loads(private.read_bytes())
        self.assertEqual(record['task']['rows'][0]['state'], 'failed')
        record['task']['rows'][0].update(state='pending', reason=None)
        record['task'].update(cursor=0, retry_prepared=True)
        private.write_bytes(json.dumps(record).encode())
        self.assertTrue(self.call('batch-results', parent['id'], 1)['can_retry'])
        self.call('control', parent['id'], 'retry')
        self.finish(parent['id'])
        self.assertEqual(good.stat().st_ino, expected_inode)
        self.assertEqual(occupied.read_bytes(), bytes([0]))
        cancelled = self.call('enqueue-batch', 'trash', 'bulk', '', secrets.token_hex(16))
        self.call('control', cancelled['id'], 'cancel')
        self.finish(cancelled['id'], 'cancelled')
        self.assertEqual(self.call('batch-results', cancelled['id'], 1)['counts']['skipped'], 9)
        self.assertEqual(len(list(source.iterdir())), 9)
        self.evidence('bulk_partial_cancel_retry', preserved_inode=expected_inode, files=9)

    def test_streamed_copy_independent_large_directory(self):
        sizes = tuple(map(int, os.environ.get('HFF_COPY_SIZES', '1000,4097').split(',')))
        for size in sizes:
            with self.subTest(entries=size):
                source = self.root / f'copy-source-{size}'
                output = self.root / f'copy-output-{size}'
                source.mkdir()
                expected = {}
                folders = {'': source}
                for index in range(size - 1):
                    if index % 129 == 0:
                        name = f'group-{index:05d}'
                        parent = folders[name] = source / name
                        parent.mkdir()
                        expected[name] = {'kind': 'folder'}
                    else:
                        name = f'member-{index:05d}.mkv'
                        file = parent / name
                        content = f'payload-{size}-{index:08d}'.encode() * (1 + index % 3) if index % 5 == 0 else b''
                        file.write_bytes(content)
                        expected[file.relative_to(source).as_posix()] = {
                            'kind': 'file', 'bytes': len(content), 'sha256': hashlib.sha256(content).hexdigest(),
                        }
                actual_bytes = sum(member.get('bytes', 0) for member in expected.values())
                self.assertGreater(actual_bytes, 0)
                started = time.monotonic()
                accepted = self.call('stream-copy', source.name, output.name)
                self.assertEqual(accepted['phase'], 'scan_copy')
                if size == sizes[0]:
                    self.crash(accepted['id'], 'before_copy_manifest_checkpoint')
                    self.assertFalse(output.exists())
                    self.crash(accepted['id'], 'after_copy_attach_leaf')
                    self.assertFalse(output.exists())
                job = self.finish(accepted['id'])
                self.assertEqual(job['total_entries'], size)
                self.assertEqual(job['committed_bytes'], actual_bytes)
                self.assertEqual(job['verified_bytes'], actual_bytes)

                def manifest(root):
                    actual = {}
                    allocated = 0 if hasattr(root.stat(), 'st_blocks') else None
                    for member in root.rglob('*'):
                        path = member.relative_to(root).as_posix()
                        entry = member.lstat()
                        if allocated is not None:
                            allocated += entry.st_blocks * 512
                        if file_stat.S_ISDIR(entry.st_mode):
                            actual[path] = {'kind': 'folder'}
                            continue
                        self.assertTrue(file_stat.S_ISREG(entry.st_mode), path)
                        payload = member.read_bytes()
                        actual[path] = {'kind': 'file', 'bytes': len(payload), 'sha256': hashlib.sha256(payload).hexdigest()}
                        if root == output:
                            self.assertNotEqual(entry.st_ino, (source / path).lstat().st_ino, path)
                    return actual, allocated

                actual, destination_allocation = manifest(output)
                observed_source, source_allocation = manifest(source)
                self.assertEqual(actual, expected)
                self.assertEqual(observed_source, expected)
                if OPTIONS.evidence:
                    out = Path(OPTIONS.evidence).parent
                    for label, content in [('expected', expected), ('actual', actual)]:
                        (out / f'copy-{size}-{label}.json').write_text(json.dumps(content, sort_keys=True), encoding='utf-8')
                self.evidence('streamed_copy', entries=size, copied_bytes=actual_bytes, duration_seconds=time.monotonic()-started,
                              source_allocated_bytes=source_allocation, destination_allocated_bytes=destination_allocation,
                              sha256=hashlib.sha256(json.dumps(actual, sort_keys=True).encode()).hexdigest(),
                              **{key: job.get(key) for key in ('inventory_ms', 'validation_ms', 'publication_ms', 'journal_ms',
                              'copy_manifest_bytes', 'copy_receipt_bytes', 'peak_slice_ms')})

    def test_streamed_copy_cancel_and_source_validation(self):
        source = self.root / 'streamed-source'
        source.mkdir()
        (source / 'nested').mkdir()
        for index in range(24):
            (source / 'nested' / f'file-{index}.mkv').write_bytes(f'{index}'.encode())
        first = self.call('stream-copy', source.name, 'cancelled-target')
        self.crash(first['id'], 'after_copy_attach_leaf')
        self.call('control', first['id'], 'cancel')
        self.finish(first['id'], 'cancelled')
        self.assertFalse((self.root / 'cancelled-target').exists())
        self.assertFalse((self.h.state / 'file-manager' / 'durable' / 'staging' / first['id']).exists())
        second = self.call('stream-copy', source.name, 'changed-target')
        self.crash(second['id'], 'after_copy_manifest_checkpoint')
        changed = source / 'nested' / 'file-23.mkv'
        changed.write_bytes(b'changed source fixture')
        self.finish(second['id'], 'recovery_required')
        self.assertFalse((self.root / 'changed-target').exists())
        self.assertEqual(changed.read_bytes(), b'changed source fixture')
        self.evidence('streamed_copy_cancel_and_source_validation', source_preserved=True)

    def test_streamed_copy_large_leaf_checkpoints_and_publication_crash(self):
        source = self.root / 'streamed-bytes'
        source.mkdir()
        original = source / 'leaf.mkv'
        payload = b'local streamed fixture' * 110000
        original.write_bytes(payload)
        identifier = self.call('stream-copy', source.name, 'sealed-copy')['id']
        self.crash(identifier, 'after_checkpoint', control='pause')
        self.finish(identifier, 'paused')
        self.assertFalse((self.root / 'sealed-copy').exists())
        self.call('control', identifier, 'resume')
        self.crash(identifier, 'after_publish')
        destination = self.root / 'sealed-copy' / original.name
        self.assertEqual(hashlib.sha256(destination.read_bytes()).digest(), hashlib.sha256(payload).digest())
        job = self.finish(identifier)
        self.assertEqual(job['committed_bytes'], len(payload))
        self.assertEqual(job['verified_bytes'], len(payload))
        self.assertNotEqual(destination.stat().st_ino, original.stat().st_ino)
        self.assertEqual(original.read_bytes(), payload)
        self.evidence('streamed_leaf_pause_and_publication_restart', bytes=len(payload),
                      sha256=hashlib.sha256(payload).hexdigest(), independent_inode=True)

    def prepare_large_merge(self, kind, source, destination, policy, request=None):
        request = request or secrets.token_hex(16)
        return self.call('large-merge-prepare', kind, source, destination, policy, request)

    def approve_large_merge(self, job):
        return self.call('large-merge-approve', job['id'], self.call('large-merge-review', job['id'])['token'], 'yes')

    def test_large_merge_policies(self):
        for kind in ('copy', 'move'):
            for policy in ('merge_overwrite', 'merge_skip', 'merge_newer', 'merge_keep_both'):
                with self.subTest(kind=kind, policy=policy):
                    source = self.root / f'from-{kind}-{policy}'
                    target = self.root / f'to-{kind}-{policy}'
                    (source / 'nested').mkdir(parents=True)
                    (target / 'nested').mkdir(parents=True)
                    (source / 'fresh').mkdir()
                    (source / 'nested' / 'same.mkv').write_bytes(b'source content')
                    (source / 'nested' / 'empty.mkv').touch()
                    (source / 'nested' / 'older.mkv').write_bytes(b'source older')
                    (target / 'nested' / 'same.mkv').write_bytes(b'target content')
                    (target / 'nested' / 'older.mkv').write_bytes(b'target newer')
                    (target / 'nested' / 'target-only.mkv').write_bytes(b'preserve destination')
                    for path, epoch in [(source / 'nested' / 'same.mkv', 1600000020),
                                        (target / 'nested' / 'same.mkv', 1600000010),
                                        (source / 'nested' / 'older.mkv', 1600000010),
                                        (target / 'nested' / 'older.mkv', 1600000020)]:
                        os.utime(path, (epoch, epoch))
                    source_ids = {f.name: f.stat().st_ino for f in (source / 'nested').iterdir()}
                    target_id = target.stat().st_ino
                    self.assertEqual(self.queue(kind, source.name, target.name, rejected=True), 'fm_exists')
                    request = secrets.token_hex(16)
                    job = self.prepare_large_merge(kind, source.name, target.name, policy, request)
                    self.assertEqual(self.prepare_large_merge(kind, source.name, target.name, policy, request)['id'], job['id'])
                    self.finish(job['id'], 'awaiting_approval')
                    self.assertIsNone(self.call('step', job['id'], 2))
                    self.assertEqual((target / 'nested' / 'same.mkv').read_bytes(), b'target content')
                    review = self.call('large-merge-review', job['id'])
                    targets = {row['source']:row['target'] for row in review['rows']}
                    self.assertEqual(self.call('large-merge-approve', job['id'], '0'*64, 'yes', rejected=True), 'fm_merge_stale')
                    self.assertEqual(self.call('large-merge-review', job['id'], 1, 'different-session', rejected=True), 'fm_merge_stale')
                    if review['summary']['replace']:
                        self.assertEqual(self.call('large-merge-approve', job['id'], review['token'], '', rejected=True), 'fm_merge_stale')
                    self.approve_large_merge(job)
                    self.assertEqual(self.approve_large_merge_id(job['id'], review['token'])['id'], job['id'])
                    end = self.finish(job['id'], 'partially_completed' if policy in ('merge_skip','merge_newer') else 'completed')
                    expected = {'target-only.mkv':b'preserve destination','empty.mkv':b'',
                                'same.mkv':b'target content','older.mkv':b'target newer'}
                    if policy in ('merge_overwrite','merge_newer'):
                        expected['same.mkv'] = b'source content'
                    if policy == 'merge_overwrite':
                        expected['older.mkv'] = b'source older'
                    if policy == 'merge_keep_both':
                        for name,data in [('same.mkv',b'source content'),('older.mkv',b'source older')]:
                            relative = targets['nested/' + name]
                            self.assertRegex(relative, r'^nested/.+ \(merge-[0-9]+-[0-9]+\)\.mkv$')
                            expected[Path(relative).name] = data
                    self.assertEqual({f.name:f.read_bytes() for f in (target / 'nested').iterdir()}, expected)
                    self.assertEqual(target.stat().st_ino, target_id)
                    self.assertTrue((target / 'fresh').is_dir())
                    self.assertEqual((target / 'nested' / 'empty.mkv').stat().st_ino == source_ids['empty.mkv'], kind == 'move')
                    if kind == 'copy':
                        self.assertEqual((source / 'nested' / 'same.mkv').read_bytes(), b'source content')
                        self.assertEqual(end['copied_files'], review['summary']['add'] + review['summary']['replace'] + review['summary']['keep'])
                    elif policy in ('merge_skip','merge_newer'):
                        self.assertTrue((source / 'nested' / 'older.mkv').exists())
                        self.assertFalse((source / 'nested' / 'empty.mkv').exists())
                    else:
                        self.assertFalse(source.exists())
                    self.evidence('large_merge_policy', kind=kind, policy=policy, state=end['state'],
                                  copy_bytes=end.get('committed_bytes'), metadata_bytes=end.get('metadata_bytes',0))

    def approve_large_merge_id(self, identifier, token):
        return self.call('large-merge-approve', identifier, token, 'yes')

    def test_large_merge_scale(self):
        sizes = tuple(map(int, os.environ.get('HFF_MERGE_SIZES','1000,4097').split(',')))
        cases = [(size, 'copy' if order % 2 == 0 else 'move') for order,size in enumerate(sizes)]
        if 50000 in sizes:
            other = 'move' if (50000,'copy') in cases else 'copy'
            cases.insert(1,(50000,other))
        for size,kind in cases:
            with self.subTest(size=size, kind=kind):
                source = self.root / f'scale-source-{size}-{kind}'
                target = self.root / f'scale-target-{size}-{kind}'
                source.mkdir()
                target.mkdir()
                expected_files = {'destination-only.mkv':b'an unrelated destination member'}
                (target / 'destination-only.mkv').write_bytes(expected_files['destination-only.mkv'])
                before_inodes = {}
                expected_retained = {}
                expected_folders = set()
                keep_folders = set()
                parent = ''
                flat = size in (4096,25000)
                for number in range(size - 1):
                    if not flat and number % 467 == 0:
                        parent = f'group-{number:05d}'
                        expected_folders.add(parent)
                        (source / parent).mkdir()
                        (target / parent).mkdir()
                        continue
                    leaf = f'clip-{number:06d}.mkv'
                    relative = f'{parent}/{leaf}' if parent else leaf
                    conflict = number % 11 == 0
                    data = f'local verified entry {number}'.encode() if number % 4 == 0 else b''
                    old = f'old destination member {number}'.encode()
                    original = source / relative
                    original.write_bytes(data)
                    before_inodes[relative] = original.stat().st_ino
                    if conflict:
                        (target / relative).write_bytes(old)
                    if conflict and kind == 'move':
                        expected_files[relative] = old
                        expected_retained[relative] = data
                        if parent:
                            keep_folders.add(parent)
                    else:
                        expected_files[relative] = data

                def manifest(files, folders):
                    entries = {path:{'kind':'directory'} for path in folders}
                    entries.update({path:{'kind':'file','bytes':len(data),
                                          'sha256':hashlib.sha256(data).hexdigest()} for path,data in files.items()})
                    return entries

                def inspect(directory):
                    entries = {}
                    if directory.exists():
                        for path in directory.rglob('*'):
                            name = path.relative_to(directory).as_posix()
                            entry = path.lstat()
                            if file_stat.S_ISDIR(entry.st_mode):
                                entries[name] = {'kind':'directory'}
                            else:
                                self.assertTrue(file_stat.S_ISREG(entry.st_mode), name)
                                data = path.read_bytes()
                                entries[name] = {'kind':'file','bytes':len(data),'sha256':hashlib.sha256(data).hexdigest()}
                    return entries

                started = time.monotonic()
                policy = 'merge_overwrite' if kind == 'copy' else 'merge_skip'
                job = self.prepare_large_merge(kind, source.name, target.name, policy)
                prepared = self.finish(job['id'], 'awaiting_approval')
                duration_prepare = time.monotonic() - started
                self.assertEqual(prepared['total_entries'], size)
                review = self.call('large-merge-review', job['id'], (size + 19)//20)
                self.assertEqual(review['pages'], (size+19)//20)
                started = time.monotonic()
                self.approve_large_merge(job)
                complete = self.finish(job['id'], 'completed' if kind == 'copy' else 'partially_completed')
                duration_execute = time.monotonic() - started
                self.assertEqual(complete['processed_entries'], size)
                actual = inspect(target)
                expected = manifest(expected_files, expected_folders)
                self.assertEqual(actual, expected)
                if kind == 'move':
                    self.assertEqual(inspect(source), manifest(expected_retained, keep_folders))
                    self.assertEqual(complete['committed_bytes'], 0)
                    self.assertEqual(complete['moved_files'], len(before_inodes) - len(expected_retained))
                else:
                    self.assertEqual(complete['copied_files'], len(before_inodes))
                    self.assertEqual(complete['committed_bytes'], sum(len(expected_files[path]) for path in before_inodes))
                    self.assertEqual(complete['committed_bytes'], complete['verified_bytes'])
                    self.assertEqual(inspect(source), manifest({path:expected_files[path] for path in before_inodes}, expected_folders))
                for path, inode in before_inodes.items():
                    if path not in expected_retained:
                        self.assertEqual((target / path).stat().st_ino == inode, kind == 'move', path)
                if OPTIONS.evidence:
                    out = Path(OPTIONS.evidence).parent
                    for label,record in [('expected',expected),('actual',actual)]:
                        (out / f'merge-{kind}-{size}-{label}.json').write_text(json.dumps(record, sort_keys=True),encoding='utf-8')
                self.evidence('large_merge_scale', kind=kind, policy=policy, entries=size,
                    preparation_seconds=round(duration_prepare,3), execution_seconds=round(duration_execute,3),
                    sha256=hashlib.sha256(json.dumps(actual,sort_keys=True).encode()).hexdigest(),
                    **{key:complete.get(key) for key in ('peak_slice_ms','merge_manifest_bytes','merge_plan_bytes',
                        'inventory_ms','merge_plan_ms','validation_ms','journal_ms','committed_bytes','verified_bytes',
                        'metadata_bytes','moved_files','copied_files','replaced_files','skipped_files')})

    def test_large_merge_resumes_multichunk_replacement(self):
        sizes = tuple(map(int, os.environ.get('HFF_AUDIT_MERGE_MIB', '10').split(',')))
        for mib in sizes:
            self.assertIn(mib, (10, 100))
            with self.subTest(copy_mib=mib):
                self.h.configure(file_copy_checkpoint_bytes=2 * transfer.MIB)
                source = self.root / f'checkpoint-source-{mib}'
                target = self.root / f'checkpoint-target-{mib}'
                source.mkdir()
                target.mkdir()
                original, previous = source / 'shared.mkv', target / 'shared.mkv'
                with original.open('wb') as stream:
                    for index in range(mib):
                        stream.write(hashlib.shake_128(index.to_bytes(4, 'little')).digest(transfer.MIB))
                previous.write_bytes(b'previous-content' * 53779)
                unique = target / 'destination-only.mkv'
                unique.write_bytes(b'keep this separate')
                expected, old = transfer.digest(original), transfer.digest(previous)
                started = time.monotonic()
                job = self.prepare_large_merge('copy', source.name, target.name, 'merge_overwrite')
                if mib == 100:
                    self.crash(job['id'], 'large_merge_plan_hash_checkpoint')
                    self.assertEqual(transfer.digest(previous), old)
                self.finish(job['id'], 'awaiting_approval')
                prepare = time.monotonic() - started
                self.assertEqual(transfer.digest(previous), old)
                started = time.monotonic()
                self.approve_large_merge(job)
                if mib == 100:
                    self.crash(job['id'], 'large_merge_validation_hash_checkpoint')
                    self.assertEqual(transfer.digest(previous), old)
                self.crash(job['id'], 'after_payload_sync')
                self.assertEqual(transfer.digest(previous), old)
                self.crash(job['id'], 'large_merge_after_displace')
                self.assertFalse(previous.exists())
                staging = self.h.state / 'file-manager' / 'durable' / 'staging'
                backup = staging / (job['id'] + '.merge-prior')
                self.assertEqual(transfer.digest(backup), old)
                self.assertEqual(transfer.digest(staging / job['id']), expected)
                self.assertEqual(transfer.digest(original), expected)
                self.crash(job['id'], 'merge_after_publish')
                self.assertEqual(transfer.digest(previous), expected)
                self.assertEqual(transfer.digest(backup), old)
                completed = self.finish(job['id'])
                self.assertFalse(backup.exists())
                self.assertEqual(transfer.digest(previous), expected)
                self.assertEqual(transfer.digest(original), expected)
                self.assertNotEqual(original.stat().st_ino, previous.stat().st_ino)
                self.assertEqual(unique.read_bytes(), b'keep this separate')
                self.assertEqual(completed['committed_bytes'], mib * transfer.MIB)
                self.assertEqual(completed['verified_bytes'], mib * transfer.MIB)
                self.evidence('mission08_merge_replacement', size_mib=mib, sha256=expected,
                              prior_sha256=old, copied=completed['committed_bytes'],
                              peak_slice_ms=completed.get('peak_slice_ms'),
                              manifest_bytes=completed.get('merge_manifest_bytes'),
                              plan_bytes=completed.get('merge_plan_bytes'),
                              preparation_seconds=round(prepare, 3),
                              execution_seconds=round(time.monotonic() - started, 3))

    def test_upgrade_preserves_mission072_active_merge(self):
        if not OPTIONS.baseline_root:
            self.skipTest('Pass the exact Mission 07.2 baseline checkout')
        old = Path(OPTIONS.baseline_root).resolve(strict=True)
        source = self.root / 'upgrade-merge-source'
        target = self.root / 'upgrade-merge-target'
        source.mkdir()
        target.mkdir()
        original = source / 'shared.mkv'
        previous = target / 'shared.mkv'
        original.write_bytes(hashlib.shake_128(b'approved upgrade source').digest(10 * transfer.MIB))
        previous.write_bytes(hashlib.shake_128(b'protected upgrade destination').digest(2 * transfer.MIB))
        expected, preserved = transfer.digest(original), transfer.digest(previous)
        job = self.call('large-merge-prepare', 'move', source.name, target.name, 'merge_overwrite',
                        secrets.token_hex(16), runtime=old)
        job = self.call('run-batch', job['id'], 4, runtime=old)
        self.assertEqual(job['state'], 'awaiting_approval', job)
        preview = self.call('large-merge-review', job['id'], runtime=old)
        self.call('large-merge-approve', job['id'], preview['token'], 'yes', runtime=old)
        self.crash(job['id'], 'large_merge_after_displace', runtime=old)
        queue = self.h.state / 'file-manager' / 'durable'
        self.assertTrue(list((queue / 'copy-pages' / job['id']).glob('merge-plan-*.json')))
        self.assertTrue((queue / 'jobs' / (job['id'] + '.merge')).is_file())
        backup = queue / 'staging' / (job['id'] + '.merge-prior')
        self.assertEqual(transfer.digest(backup), preserved)
        self.assertEqual(transfer.digest(original), expected)
        self.assertFalse(previous.exists())
        self.crash(job['id'], 'merge_after_source_removal')
        self.assertFalse(original.exists())
        result = self.finish(job['id'])
        self.assertEqual(transfer.digest(previous), expected)
        self.assertFalse(backup.exists())
        self.assertEqual(result['committed_bytes'], 0)
        self.assertEqual(result['metadata_bytes'], 10 * transfer.MIB)
        self.evidence('mission08_upgrade_merge', sha256=expected, prior_sha256=preserved,
                      plan_retained=True, checkpoint_retained=True, payload_copied=0)

    def test_large_merge_recovery_and_stale_approval(self):
        source = self.root / 'recovery-source'
        target = self.root / 'recovery-target'
        (source / 'nested').mkdir(parents=True)
        (target / 'nested').mkdir(parents=True)
        original = source / 'nested' / 'overwrite.mkv'
        other = target / 'nested' / 'overwrite.mkv'
        original.write_bytes(b'new payload')
        other.write_bytes(b'old payload')
        job = self.prepare_large_merge('move', source.name,target.name,'merge_overwrite')
        self.crash(job['id'],'large_merge_inventory_page')
        self.crash(job['id'],'large_merge_plan_page')
        self.assertEqual(other.read_bytes(), b'old payload')
        self.finish(job['id'],'awaiting_approval')
        self.approve_large_merge(job)
        self.crash(job['id'],'merge_before_replace')
        self.assertEqual(other.read_bytes(), b'old payload')
        self.crash(job['id'],'merge_after_publish')
        self.assertEqual(original.read_bytes(), b'new payload')
        self.assertEqual(other.read_bytes(), b'new payload')
        self.crash(job['id'],'merge_after_source_removal')
        self.finish(job['id'])
        self.assertFalse(source.exists())
        self.assertEqual(other.read_bytes(), b'new payload')

        (source / 'nested').mkdir(parents=True)
        original.write_bytes(b'ready payload')
        job = self.prepare_large_merge('copy', source.name,target.name,'merge_overwrite')
        self.finish(job['id'],'awaiting_approval')
        self.approve_large_merge(job)
        info = original.stat()
        original.write_bytes(b'stale payload')
        os.utime(original, ns=(info.st_atime_ns,info.st_mtime_ns))
        self.finish(job['id'],'recovery_required')
        self.assertEqual(other.read_bytes(), b'new payload')
        self.assertEqual(original.read_bytes(), b'stale payload')
        self.call('control',job['id'],'cancel')
        self.finish(job['id'],'cancelled')
        self.evidence('large_merge_recovery', source_preserved=True)

    def test_large_merge_external_writer_and_disk_retry(self):
        source = self.root / 'racing-source'
        target = self.root / 'racing-target'
        source.mkdir()
        target.mkdir()
        contents = b'authorized replacement data'
        original = source / 'same.mkv'
        destination = target / 'same.mkv'
        original.write_bytes(contents)
        destination.write_bytes(b'approved old content')
        job = self.prepare_large_merge('copy',source.name,target.name,'merge_overwrite')
        self.assertEqual(self.queue('move',source.name + '/same.mkv','other.mkv',rejected=True), 'destination_busy')
        self.finish(job['id'],'awaiting_approval')
        self.approve_large_merge(job)
        injected = self.call('step',job['id'],4,'before_payload_sync',0,'fo_space')
        self.assertEqual(injected['state'],'retry_wait',injected)
        self.assertEqual(destination.read_bytes(),b'approved old content')
        self.call('control',job['id'],'retry')
        with subprocess.Popen(self.command('run-to-fault',job['id'],4,'large_merge_after_displace',0,'race'),
                              env=self.h.env,cwd=transfer.ROOT,stdout=subprocess.PIPE,stderr=subprocess.PIPE) as runner:
            try:
                deadline = time.monotonic() + 60
                while not self.marker.exists() and runner.poll() is None and time.monotonic() < deadline:
                    time.sleep(.025)
                self.assertTrue(self.marker.exists())
                self.assertFalse(destination.exists())
                destination.write_bytes(b'concurrent writer content')
                self.marker.with_suffix('.resume').touch()
                stdout,stderr = runner.communicate(timeout=45)
                self.assertEqual(runner.returncode,0,stderr.decode(errors='replace'))
                self.assertEqual(json.loads(stdout)['result']['state'],'recovery_required')
            finally:
                if runner.poll() is None:
                    runner.kill()
                    runner.communicate(timeout=15)
        prior = self.h.state / 'file-manager' / 'durable' / 'staging' / (job['id'] + '.merge-prior')
        self.assertEqual(prior.read_bytes(),b'approved old content')
        self.assertEqual(destination.read_bytes(),b'concurrent writer content')
        self.assertEqual(original.read_bytes(),contents)
        destination.rename(self.root / 'preserved-competitor.mkv')
        self.call('control',job['id'],'cancel')
        self.finish(job['id'],'cancelled')
        self.assertEqual(destination.read_bytes(),b'approved old content')
        self.assertFalse(prior.exists())
        self.assertEqual((self.root / 'preserved-competitor.mkv').read_bytes(),b'concurrent writer content')
        self.evidence('large_merge_writer_and_space', own_copy_cancelled=True, competitor_preserved=True, old_destination_restored=True)

    def test_large_merge_preview_expiry_type_conflict_and_pages(self):
        source = self.root / 'review-source'
        target = self.root / 'review-target'
        source.mkdir()
        target.mkdir()
        (source / 'type.mkv').mkdir()
        (target / 'type.mkv').write_bytes(b'protected type')
        self.assertEqual(self.call('large-merge-prepare','copy','../review-source',target.name,
                                   'merge_overwrite',secrets.token_hex(16),rejected=True),'invalid_path')
        job = self.prepare_large_merge('copy',source.name,target.name,'merge_overwrite')
        self.finish(job['id'],'awaiting_approval')
        review = self.call('large-merge-review',job['id'])
        self.assertEqual(review['summary']['conflict'],1)
        self.assertIsNone(review['token'])
        self.assertEqual(self.call('large-merge-approve',job['id'],'0'*64,'yes',rejected=True),'fm_merge_stale')
        self.call('control',job['id'],'cancel')
        self.finish(job['id'],'cancelled')
        self.assertEqual((target / 'type.mkv').read_bytes(),b'protected type')

        (source / 'type.mkv').rmdir()
        (source / 'single.mkv').write_bytes(b'local fixture')
        job = self.prepare_large_merge('copy',source.name,target.name,'merge_overwrite')
        self.finish(job['id'],'awaiting_approval')
        token = self.call('large-merge-review',job['id'])['token']
        self.call('large-merge-expire',job['id'])
        self.assertEqual(self.call('large-merge-approve',job['id'],token,'yes',rejected=True),'fm_merge_stale')
        for _ in range(8):
            result = self.call('step',job['id'],4)
            if result and result['state'] == 'cancelled':
                break
        self.assertEqual(self.get(job['id'])['state'],'cancelled')
        self.assertFalse((target / 'single.mkv').exists())

        job = self.prepare_large_merge('copy',source.name,target.name,'merge_overwrite')
        self.finish(job['id'],'awaiting_approval')
        token = self.call('large-merge-review',job['id'])['token']
        page = self.h.state / 'file-manager' / 'durable' / 'copy-pages' / job['id'] / 'merge-plan-0.json'
        data = json.loads(page.read_bytes())
        data['rows'][1]['row']['target'] = 'another.mkv'
        page.write_bytes(json.dumps(data).encode())
        self.assertEqual(self.call('large-merge-review',job['id'],rejected=True),'fm_queue_storage')
        self.approve_large_merge_id(job['id'],token)
        state = self.finish(job['id'],'recovery_required')
        self.assertEqual(state['reason'],'fm_queue_storage')
        self.assertFalse((target / 'single.mkv').exists())
        self.assertFalse((target / 'another.mkv').exists())
        self.evidence('large_merge_preview_safety', type_conflict=True, expired=True, tampered_plan=True)

    def test_large_merge_path_reservations_case_and_capacity(self):
        source = self.root / 'guarded-source'
        target = self.root / 'guarded-target'
        source.mkdir()
        target.mkdir()
        original = source / 'Alias.mkv'
        other = target / 'alias.mkv'
        original.write_bytes(b'approved source')
        other.write_bytes(b'protected destination')
        case_insensitive = (target / 'Alias.mkv').exists()

        upload = self.call('reserve-upload', 'upload.mkv', source.name)
        request = secrets.token_hex(16)
        prepare = ('large-merge-prepare', 'copy', source.name, target.name, 'merge_skip', request)
        self.assertEqual(self.call(*prepare, rejected=True), 'destination_busy')
        self.call('cancel-upload', upload['id'])
        job = self.call(*prepare)
        self.finish(job['id'], 'awaiting_approval')
        self.assertEqual(self.queue('move', source.name + '/Alias.mkv', 'other.mkv', rejected=True), 'destination_busy')
        self.assertEqual(self.call('reserve-upload', 'new.mkv', target.name, rejected=True), 'destination_busy')
        download = self.h.call('create_named', 'merge-conflict', self.h.origin + '/media.mkv', target.name, 'new.mkv')
        self.assertEqual(download['error'], 'destination_busy')
        self.approve_large_merge(job)
        self.finish(job['id'], 'partially_completed' if case_insensitive else 'completed')
        self.assertEqual(other.read_bytes(), b'protected destination')
        self.assertEqual((target / 'Alias.mkv').read_bytes(),
                         b'protected destination' if case_insensitive else b'approved source')

        extra = source / 'alone.mkv'
        extra.write_bytes(b'no publication before approval')
        job = self.prepare_large_merge('copy', source.name, target.name, 'merge_overwrite')
        failure = self.call('run-to-fault', job['id'], 4, 'large_merge_plan_page', 0, 'fm_queue_storage')
        self.assertEqual(failure['state'], 'recovery_required')
        self.assertEqual(failure['reason'], 'fm_queue_storage')
        self.assertFalse((target / extra.name).exists())
        self.call('control', job['id'], 'cancel')
        self.finish(job['id'], 'cancelled')
        self.assertEqual(extra.read_bytes(), b'no publication before approval')

        if os.name != 'nt':
            sentinel = self.h.path / 'outside.mkv'
            sentinel.write_bytes(b'outside the download tree')
            (source / 'linked.mkv').symlink_to(sentinel)
            job = self.prepare_large_merge('move', source.name, target.name, 'merge_keep_both')
            failure = self.finish(job['id'], 'recovery_required')
            self.assertEqual(failure['reason'], 'fm_protected')
            self.assertTrue((source / 'linked.mkv').is_symlink())
            self.assertFalse((target / 'linked.mkv').exists())
            self.assertEqual(sentinel.read_bytes(), b'outside the download tree')
        self.evidence('large_merge_paths_reservations', case_insensitive=case_insensitive,
                      injected_journal_failure=True, source_link_rejected=os.name != 'nt',
                      upload_downloader_file_manager_conflict=True)

    def test_large_merge_source_removal_and_destination_change_after_approval(self):
        for changed in ('remove-source', 'rewrite-destination'):
            with self.subTest(changed=changed):
                source = self.root / (changed + '-source')
                target = self.root / (changed + '-target')
                (source / 'nested').mkdir(parents=True)
                (target / 'nested').mkdir(parents=True)
                original = source / 'nested' / 'same.mkv'
                destination = target / 'nested' / 'same.mkv'
                original.write_bytes(b'source')
                destination.write_bytes(b'before')
                untouched = source / 'unrelated.mkv'
                untouched.write_bytes(b'no partial publication')
                job = self.prepare_large_merge('move', source.name, target.name, 'merge_overwrite')
                self.finish(job['id'], 'awaiting_approval')
                self.approve_large_merge(job)
                if changed == 'remove-source':
                    original.unlink()
                else:
                    stamp = destination.stat()
                    destination.write_bytes(b'edited')
                    os.utime(destination, ns=(stamp.st_atime_ns, stamp.st_mtime_ns))
                self.finish(job['id'], 'recovery_required')
                self.assertEqual(destination.read_bytes(), b'before' if changed == 'remove-source' else b'edited')
                self.assertEqual(untouched.read_bytes(), b'no partial publication')
                self.assertFalse((target / untouched.name).exists())
                if changed != 'remove-source':
                    self.assertEqual(original.read_bytes(), b'source')
                self.evidence('large_merge_stale_input', changed=changed, mutation_blocked=True)

    def test_upgrade_preserves_mission071_pending_and_trash(self):
        if not OPTIONS.baseline_root:
            self.skipTest('Pass the exact Mission 07.1 baseline checkout')
        old = Path(OPTIONS.baseline_root).resolve(strict=True)

        def prior(*args):
            result = subprocess.run([transfer.PHP, str(old / 'tests/file_operations_driver.php'), str(old), *args],
                                    cwd=old, env=self.h.env, capture_output=True, timeout=50)
            self.assertEqual(result.returncode, 0, result.stderr.decode(errors='replace'))
            return json.loads(result.stdout)['result']

        (self.root / 'queued.mkv').write_bytes(b'old queued copy')
        (self.root / 'trash.mkv').write_bytes(b'old restorable content')
        pending = prior('enqueue','copy','queued.mkv','copy.mkv')
        prior('control',pending['id'],'pause')
        trashed = prior('enqueue','trash','trash.mkv')
        self.assertEqual(prior('run-batch',trashed['id'],'4')['state'],'completed')
        self.assertEqual(self.get(pending['id'])['state'],'paused')
        self.assertEqual(self.trash(trashed['id'])['source'],'trash.mkv')
        self.call('control',pending['id'],'resume')
        self.finish(pending['id'])
        restored = self.queue('restore',trash=trashed['id'])
        self.finish(restored['id'])
        self.assertEqual((self.root / 'copy.mkv').read_bytes(),b'old queued copy')
        self.assertEqual((self.root / 'trash.mkv').read_bytes(),b'old restorable content')
        self.evidence('mission071_upgrade', copy_resumed=True, existing_trash_restored=True)

    def test_interrupted_first_initialization_can_be_completed(self):
        private = self.h.state / 'file-manager'
        preparing = private / 'durable-initializing'
        (preparing / 'jobs').mkdir(parents=True, mode=0o700)
        if os.name != 'nt':
            private.chmod(0o700)
            preparing.chmod(0o700)
        self.assertEqual(self.call('overview')['jobs'], [])
        (self.root / 'initial.mkv').write_bytes(b'first initialization recovery')
        queued = self.queue('copy', 'initial.mkv', 'initialized.mkv')
        self.assertFalse(preparing.exists())
        self.assertEqual(self.finish(queued['id'])['state'], 'completed')
        self.assertEqual((self.root / 'initialized.mkv').read_bytes(), b'first initialization recovery')

    def test_running_pause_and_cancel_requests_survive_process_exit(self):
        source = self.root / 'controls.mkv'
        source.write_bytes(b'active-control-fixture' * 65536)
        paused = self.queue('copy', source.name, 'pause-copy.mkv')
        self.crash(paused['id'], 'after_checkpoint', control='pause')
        self.finish(paused['id'], expected='paused')
        self.assertFalse((self.root / 'pause-copy.mkv').exists())
        self.call('control', paused['id'], 'resume')
        self.finish(paused['id'])
        cancelled = self.queue('copy', source.name, 'cancel-copy.mkv')
        self.crash(cancelled['id'], 'after_checkpoint', control='cancel')
        self.finish(cancelled['id'], expected='cancelled')
        self.assertFalse((self.root / 'cancel-copy.mkv').exists())
        self.assertEqual(source.read_bytes(), (self.root / 'pause-copy.mkv').read_bytes())

    def test_queued_automatic_purge_respects_revised_policy(self):
        (self.root / 'retention.mkv').write_bytes(b'retention policy fixture')
        trash = self.finish(self.queue('trash', 'retention.mkv')['id'])
        header, = self.h.state.rglob(trash['id'] + '.job')
        data = json.loads(header.read_bytes())
        data['finished'] = int(time.time()) - 2 * 86400
        header.write_text(json.dumps(data), encoding='utf-8')
        self.call('retention', 1)
        self.call('schedule-retention')
        pending, = [job for job in self.call('overview')['jobs'] if job['type'] == 'purge']
        self.call('retention', 0)
        self.assertEqual(self.finish(pending['id'], expected='cancelled')['reason'], 'fm_retention_revised')
        self.assertEqual(self.trash(trash['id'])['source'], 'retention.mkv')
        self.call('retention', 1)
        self.call('schedule-retention')
        queued, = [job for job in self.call('overview')['jobs'] if job['type'] == 'purge' and job['state'] == 'queued']
        self.finish(queued['id'])
        self.assertEqual(self.call('overview')['trash'], [])

    def payload(self, directory, size):
        paths = [candidate for candidate in directory.rglob('*')
                 if candidate.is_file() and candidate.stat().st_size == size]
        self.assertEqual(len(paths), 1, paths)
        return paths[0]

    def real_source(self, size, name='fixture-source.mkv', copies=3):
        self.assertGreater(shutil.disk_usage(self.h.path).free, size * copies + 128 * transfer.MIB)
        target = self.root / name
        self.h.server.source = target
        digest = hashlib.sha256()
        block = bytearray(os.urandom(transfer.MIB))
        with target.open('wb') as stream:
            for offset in range(0, size, transfer.MIB):
                # Distinct offset markers detect repeated or shifted blocks without simulating storage.
                block[:8] = offset.to_bytes(8, 'little')
                piece = memoryview(block)[:min(transfer.MIB, size - offset)]
                stream.write(piece)
                digest.update(piece)
            stream.flush()
            os.fsync(stream.fileno())
        written_digest = digest.hexdigest()
        self.assertEqual(target.stat().st_size, size)
        if os.name == 'nt':
            flags = getattr(target.stat(), 'st_file_attributes', 0)
            self.assertEqual(flags & (0x0200 | 0x0800), 0, 'real fixture must be neither sparse nor compressed')
        elif hasattr(target.stat(), 'st_blocks'):
            self.assertGreaterEqual(target.stat().st_blocks * 512, size)
        return target, written_digest

    def test_queue_restart_replay_guards_and_transitions(self):
        (self.root / 'season').mkdir()
        source = self.root / 'season' / 'episode.mkv'
        source.write_bytes(b'owned fixture')
        (self.root / 'sibling.mkv').write_bytes(b'independent fixture')
        token = secrets.token_hex(16)
        first = self.queue('copy', 'season', 'publication', request=token)
        self.assertEqual(first['state'], 'queued')
        self.assertEqual(self.queue('copy', 'season', 'publication', request=token)['id'], first['id'])
        self.assertEqual(self.get(first['id'])['source'], 'season')
        self.queue('copy', 'season/episode.mkv', 'other.mkv', rejected=True)
        self.queue('copy', 'sibling.mkv', 'publication/child.mkv', rejected=True)
        self.queue('invalid-operation', 'season', 'empty.mkv', rejected=True)
        self.queue('copy', '../outside.mkv', 'other.mkv', rejected=True)
        self.queue('copy', 'sibling.mkv', '../outside.mkv', rejected=True)
        self.call('control', '../not-an-id', 'cancel', rejected=True)
        self.call('control', first['id'], 'invalid-control', rejected=True)
        paused = self.call('control', first['id'], 'pause')
        self.assertEqual(paused['state'], 'paused')
        self.queue('trash', 'season/episode.mkv', rejected=True)
        second = self.queue('copy', 'sibling.mkv', 'independent.mkv')
        self.finish(second['id'])
        self.assertEqual((self.root / 'independent.mkv').read_bytes(), b'independent fixture')
        self.assertEqual(self.get(first['id'])['state'], 'paused')
        self.call('control', first['id'], 'resume')
        self.finish(first['id'])
        self.assertEqual((self.root / 'publication' / 'episode.mkv').read_bytes(), b'owned fixture')
        self.assertEqual(source.read_bytes(), b'owned fixture')
        unneeded = self.queue('copy', 'sibling.mkv', 'unneeded.mkv')
        self.call('control', unneeded['id'], 'cancel')
        self.finish(unneeded['id'], expected='cancelled')
        self.assertFalse((self.root / 'unneeded.mkv').exists())
        self.evidence('queue_restart_replay_guards_and_transitions', replay_id=first['id'],
                      paused_reservation_blocked=True, independent_completed=True, cancel_preserved_source=True)

    def test_copy_crash_torn_tail_and_publication(self):
        total = 8 * transfer.MIB
        self.h.configure(file_copy_checkpoint_bytes=4 * transfer.MIB)
        source, expected = self.real_source(total)
        destination = self.root / 'destination.mkv'
        job = self.queue('copy', source.name, destination.name)
        killed = self.crash(job['id'], 'after_payload_sync', managed=True)
        interrupted = self.get(job['id'])
        durable = self.offset(interrupted)
        self.assertEqual(durable, killed['bytes'])
        self.assertFalse(destination.exists())
        stage = self.h.state / 'file-manager' / 'durable' / 'staging' / job['id']
        self.assertTrue(stage.is_file(), stage)
        staged = stage.stat().st_size
        self.assertLessEqual(staged, total)
        torn_bytes = staged - durable
        self.assertGreater(torn_bytes, 0)
        self.crash(job['id'], 'after_publish')
        self.assertEqual(transfer.digest(destination), expected)
        self.assertEqual(transfer.digest(source), expected)
        final = self.finish(job['id'])
        self.assertEqual(final['reprocessed_bytes'], torn_bytes)
        self.assertEqual(self.get(job['id'])['state'], 'completed')
        self.assertEqual(transfer.digest(destination), expected)
        self.evidence('copy_torn_tail_and_publication', size=total, durable_offset=durable,
                      reprocessed_bytes=final['reprocessed_bytes'], sha256=expected, real_kills=2)

    def test_controlled_copy_faults_pause_cancel_and_retry(self):
        source = self.root / 'faults.mkv'
        source.write_bytes(b'owner fixture')
        statuses = []
        for code in ('fo_space', 'fo_quota', 'fo_write'):
            target = self.root / (code + '.mkv')
            job = self.queue('copy', source.name, target.name)
            stopped = self.call('run-to-fault', job['id'], 4, 'before_payload_sync', 0, code)
            self.assertEqual((stopped['state'], stopped['reason']), ('retry_wait', code), stopped)
            self.assertFalse(target.exists())
            self.assertEqual(source.read_bytes(), b'owner fixture')
            paused = self.call('control', job['id'], 'pause')
            self.assertEqual(paused['state'], 'paused')
            self.assertIsNone(self.call('step', job['id'], 1))
            if code == 'fo_write':
                self.call('control', job['id'], 'cancel')
                final = self.finish(job['id'], expected='cancelled')
                self.assertFalse(target.exists())
            else:
                self.call('control', job['id'], 'resume')
                stopped = self.call('run-to-fault', job['id'], 4, 'before_payload_sync', 0, code)
                self.assertEqual(stopped['state'], 'retry_wait', stopped)
                self.call('control', job['id'], 'retry')
                final = self.finish(job['id'])
                self.assertEqual(target.read_bytes(), b'owner fixture')
            statuses.append({'injected_reason':code, 'terminal':final['state']})
        self.evidence('injected_copy_storage_failures', synthetic=True, statuses=statuses, source_preserved=True)

    def test_downloader_reservations_aliases_and_destination_conflict(self):
        source = self.root / 'source.mkv'
        source.write_bytes(b'protected source fixture')
        alias = self.root / 'same-inode.mkv'
        os.link(source, alias)
        self.queue('copy', source.name, 'new.mkv', rejected=True)
        self.queue('trash', alias.name, rejected=True)
        alias.unlink()

        (self.root / 'occupied').mkdir()
        network = self.h.call('create_named', 'holding-claim', self.h.origin + '/media.mkv', 'occupied', 'network.mkv')
        self.assertEqual(network['status'], 'queued')
        self.queue('trash', 'occupied', rejected=True)
        self.queue('copy', source.name, 'occupied/network.mkv', rejected=True)
        initial = self.queue('copy', source.name, 'new.mkv')
        self.assertEqual(self.h.call('create_named', 'cannot-claim', self.h.origin + '/media.mkv', '', 'new.mkv')['error'],
                         'destination_busy')
        independent = self.h.call('create_named', 'independent-claim', self.h.origin + '/media.mkv', '', 'different.mkv')
        self.assertEqual(independent['status'], 'queued')

        foreign = self.root / 'new.mkv'
        foreign.write_bytes(b'competitor bytes')
        for _ in range(12):
            state = self.call('step', initial['id'], 3)
            if state['state'] not in OWNER_ACTIONS or state['state'] == 'retry_wait':
                break
        self.assertIn(state['state'], {'failed', 'recovery_required', 'retry_wait'}, state)
        self.assertEqual(foreign.read_bytes(), b'competitor bytes')
        self.assertEqual(source.read_bytes(), b'protected source fixture')
        self.evidence('claims_aliases_and_conflict', alias_blocked=True, file_manager_and_downloader_conflicts_blocked=True,
                      independent_downloader_claimed=True, competitor_preserved=True, final_state=state['state'])

    def test_source_disappearing_and_mutated_directory(self):
        source = self.root / 'missing.mkv'
        source.write_bytes(b'association fixture')
        vanished = self.queue('copy', source.name, 'never-published.mkv')
        source.unlink()
        for _ in range(12):
            state = self.call('step', vanished['id'], 3)
            if state['state'] not in OWNER_ACTIONS or state['state'] == 'retry_wait':
                break
        self.assertIn(state['state'], {'failed', 'recovery_required', 'retry_wait'}, state)
        self.assertFalse((self.root / 'never-published.mkv').exists())
        tree = self.root / 'tree'
        tree.mkdir()
        (tree / 'nested').mkdir()
        (tree / 'nested' / 'a.mkv').write_bytes(b'original state')
        changed = self.queue('copy', 'tree', 'tree-publication')
        (tree / 'nested' / 'b.mkv').write_bytes(b'added after enqueue')
        for _ in range(12):
            state = self.call('step', changed['id'], 3)
            if state['state'] not in OWNER_ACTIONS or state['state'] == 'retry_wait':
                break
        self.assertIn(state['state'], {'failed', 'recovery_required', 'retry_wait'}, state)
        self.assertFalse((self.root / 'tree-publication').exists())
        self.assertEqual((tree / 'nested' / 'b.mkv').read_bytes(), b'added after enqueue')
        self.evidence('missing_source_and_mutated_directory', sources_preserved_where_present=True,
                      visible_destination_absent=True, final_state=state['state'])

    def test_directory_publication_without_replacement(self):
        ffi = 'true' if platform.system() == 'Linux' else 'false'
        result = self.call('directory-publication', ffi=ffi)
        self.assertEqual(result, {'replaced': False, 'preserved': True, 'published': True,
                                  'content': 'source fixture', 'source_exists': False})

    @unittest.skipUnless(platform.system() == 'Linux', 'requires PHP on Linux')
    def test_linux_disabled_ffi_stops_directory_copy_before_transfer(self):
        self.h.env['HOSTFILEFORGE_DIRECTORY_MODE'] = 'strict'
        self.assertEqual(self.call('directory-publication', ffi='false', rejected=True), 'fm_directory_noreplace')
        source = self.root / 'disabled-ffi-source'
        source.mkdir()
        (source / 'fixture.mkv').write_bytes(b'optional FFI fixture')
        self.assertEqual(self.queue('copy', source.name, 'disabled-ffi-target', ffi='false', rejected=True),
                         'fm_directory_noreplace')
        self.assertEqual(self.call('overview')['jobs'], [])
        queued = self.queue('copy', source.name, 'disabled-ffi-target', ffi='true')
        job = self.call('step', queued['id'], 4, ffi='false')
        self.assertEqual((job['state'], job['phase'], job['reason'], job['committed_bytes']),
                         ('recovery_required', 'prepare', 'fm_directory_noreplace', 0), job)
        stage = self.h.state / 'file-manager' / 'durable' / 'staging' / queued['id']
        self.assertFalse(stage.exists())
        self.assertFalse((self.root / 'disabled-ffi-target').exists())
        self.assertEqual((source / 'fixture.mkv').read_bytes(), b'optional FFI fixture')

    def test_metadata_move_and_restart_after_publication(self):
        if platform.system() == 'Linux' and not os.environ.get('HFF_TEST_PHP_ONLY'):
            self.h.env['HOSTFILEFORGE_DIRECTORY_MODE'] = 'strict'
        source, target = self.root / 'before-move', self.root / 'after-move'
        source.mkdir()
        for index in range(32):
            (source / f'fixture-{index}.mkv').write_bytes(b'directory metadata fixture')
        paths = sorted(source.iterdir())
        before = [(item.stat().st_dev, item.stat().st_ino) for item in [source, *paths]]
        blocks_before = sum(getattr(item.stat(), 'st_blocks', 0) for item in paths)
        queued = self.queue('move', source.name, target.name)
        self.crash(queued['id'], 'after_publish', managed=True)
        self.assertFalse(source.exists())
        job = (self.call('run-batch', queued['id'], 4, ffi='false') if platform.system() == 'Linux'
               else self.finish(queued['id']))
        self.assertEqual(job['state'], 'completed', job)
        self.assertEqual(self.offset(job), 0)
        self.assertEqual(job.get('verified_bytes'), 0)
        after = [(item.stat().st_dev, item.stat().st_ino) for item in [target, *sorted(target.iterdir())]]
        self.assertEqual(before, after)
        blocks_after = sum(getattr(item.stat(), 'st_blocks', 0) for item in target.iterdir())
        self.assertEqual(blocks_before, blocks_after)
        self.evidence('directory_move_after_publication_restart', entries=len(after),
                      blocks_delta=blocks_after - blocks_before, bytes_copied=self.offset(job),
                      inventory_ms=job.get('inventory_ms'), validation_ms=job.get('validation_ms'),
                      publication_ms=job.get('publication_ms'), recovery=job['state'])

    def test_directory_conflict_during_publication(self):
        source, target = self.root / 'early-source', self.root / 'late-target'
        source.mkdir()
        leaf = source / 'fixture.mkv'
        leaf.write_bytes(b'keep source')
        queued = self.queue('move', source.name, target.name)
        with subprocess.Popen(self.command('run-to-fault', queued['id'], 30, 'before_publish', 0, 'race'),
                              env=self.h.env, cwd=transfer.ROOT, stdout=subprocess.PIPE, stderr=subprocess.PIPE) as runner:
            try:
                deadline = time.monotonic() + 30
                while not self.marker.exists() and runner.poll() is None and time.monotonic() < deadline:
                    time.sleep(.025)
                self.assertTrue(self.marker.is_file())
                target.mkdir()
                existing = target.stat().st_ino
                self.marker.with_suffix('.resume').touch()
                out, err = runner.communicate(timeout=30)
                self.assertEqual((runner.returncode, err), (0, b''))
            finally:
                if runner.poll() is None:
                    runner.kill()
        job = json.loads(out)['result']
        self.assertEqual((job['state'], job['reason']), ('recovery_required', 'fm_exists'), job)
        self.assertEqual(leaf.read_bytes(), b'keep source')
        self.assertEqual(target.stat().st_ino, existing)
        self.assertEqual(list(target.iterdir()), [])
        self.assertEqual(self.offset(job), 0)

    def test_merge_policies_and_copy_independence(self):
        for policy in ('merge_overwrite', 'merge_skip', 'merge_newer', 'merge_keep_both'):
            with self.subTest(policy=policy):
                source, target = self.root / (policy + '-source'), self.root / (policy + '-target')
                (source / 'Series').mkdir(parents=True)
                (target / 'Series').mkdir(parents=True)
                (source / 'empty').mkdir()
                original_inode = target.stat().st_ino
                first = source / 'Series' / 'قسمت 1.mkv'
                existing = target / 'Series' / first.name
                first.write_bytes(b'new content')
                existing.write_bytes(b'old content')
                os.utime(first, (1700000100, 1700000100))
                os.utime(existing, (1700000000, 1700000000))
                (source / 'Series' / 'fresh.mkv').write_bytes(b'fresh content')
                (target / 'untouched.mkv').write_bytes(b'keep me')
                self.assertEqual(self.queue('copy', source.name, target.name, rejected=True), 'fm_exists')
                args = ('copy', source.name, target.name, policy)
                preview = self.call('merge-preview', *args)
                job = self.call('merge-enqueue', *args, preview['preview_token'])
                state = self.finish(job['id'], 'partially_completed' if policy == 'merge_skip' else 'completed')
                self.assertEqual((target / 'untouched.mkv').read_bytes(), b'keep me')
                self.assertEqual(target.stat().st_ino, original_inode)
                self.assertTrue((target / 'empty').is_dir())
                independent = target / 'Series' / 'fresh.mkv'
                self.assertEqual(hashlib.sha256(independent.read_bytes()).digest(), hashlib.sha256(b'fresh content').digest())
                self.assertNotEqual(independent.stat().st_ino, (source / 'Series' / 'fresh.mkv').stat().st_ino)
                independent.write_bytes(b'changed copy')
                self.assertEqual((source / 'Series' / 'fresh.mkv').read_bytes(), b'fresh content')
                if policy == 'merge_keep_both':
                    self.assertEqual((target / 'Series' / 'قسمت 1 (1).mkv').read_bytes(), b'new content')
                    self.assertEqual(state['renamed_conflicts'], 1)
                self.assertEqual(existing.read_bytes(), b'old content' if policy in ('merge_keep_both', 'merge_skip')
                                 else b'new content')

    def test_merge_move_crash_and_stale_preview(self):
        source, target = self.root / 'merge-from', self.root / 'merge-to'
        source.mkdir()
        target.mkdir()
        original = source / 'replace.mkv'
        destination = target / original.name
        original.write_bytes(b'verified source')
        destination.write_bytes(b'old target')
        inode = original.stat().st_ino
        (target / 'untouched.mkv').write_bytes(b'keep')
        args = ('move', source.name, target.name, 'merge_overwrite')
        old = self.call('merge-preview', *args)['preview_token']
        destination.write_bytes(b'new old target')
        self.assertEqual(self.call('merge-enqueue', *args, old, rejected=True), 'fm_merge_stale')
        token = self.call('merge-preview', *args)['preview_token']
        job = self.call('merge-enqueue', *args, token)
        self.crash(job['id'], 'merge_after_replacement_intent')
        self.assertEqual(destination.read_bytes(), b'new old target')
        self.crash(job['id'], 'merge_after_publish')
        self.assertTrue(original.exists())
        self.assertEqual(destination.read_bytes(), b'verified source')
        state = self.finish(job['id'])
        self.assertFalse(source.exists())
        self.assertEqual(destination.stat().st_ino, inode)
        self.assertEqual(self.offset(state), 0)
        self.assertEqual(state['metadata_bytes'], len(b'verified source'))
        self.assertEqual((target / 'untouched.mkv').read_bytes(), b'keep')

    def test_merge_type_conflicts_and_single_file_keep_both(self):
        source, target = self.root / 'typed-source', self.root / 'typed-target'
        (source / 'blocked.mkv').mkdir(parents=True)
        target.mkdir()
        (source / 'blocked.mkv' / 'nested.mkv').write_bytes(b'keep nested source')
        (target / 'blocked.mkv').write_bytes(b'keep conflicting file')
        (source / 'fresh.mkv').write_bytes(b'new')
        args = ('move', source.name, target.name, 'merge_overwrite')
        approval = self.call('merge-preview', *args)
        job = self.call('merge-enqueue', *args, approval['preview_token'])
        result = self.finish(job['id'], 'partially_completed')
        self.assertEqual(result['type_conflicts'], 2)
        self.assertEqual((source / 'blocked.mkv' / 'nested.mkv').read_bytes(), b'keep nested source')
        self.assertEqual((target / 'blocked.mkv').read_bytes(), b'keep conflicting file')
        self.assertEqual((target / 'fresh.mkv').read_bytes(), b'new')
        first, second = self.root / 'first.mkv', self.root / 'second.mkv'
        first.write_bytes(b'first version')
        second.write_bytes(b'original')
        args = ('copy', first.name, second.name, 'merge_keep_both')
        job = self.call('merge-enqueue', *args, self.call('merge-preview', *args)['preview_token'])
        self.assertEqual(self.queue('copy', first.name, 'second (1).mkv', rejected=True), 'destination_busy')
        self.finish(job['id'])
        self.assertEqual(second.read_bytes(), b'original')
        self.assertEqual((self.root / 'second (1).mkv').read_bytes(), first.read_bytes())

    def test_merge_paused_copy_cancels_before_replacement(self):
        source, target = self.root / 'cancel-source', self.root / 'cancel-target'
        source.mkdir()
        target.mkdir()
        fixture = b'copy checkpoint fixture' * 65536
        leaf = source / 'replace.mkv'
        leaf.write_bytes(fixture)
        destination = target / leaf.name
        destination.write_bytes(b'old target')
        args = ('copy', source.name, target.name, 'merge_overwrite')
        token = self.call('merge-preview', *args)['preview_token']
        job = self.call('merge-enqueue', *args, token)
        self.crash(job['id'], 'after_checkpoint', control='pause')
        self.finish(job['id'], 'paused')
        self.assertEqual(destination.read_bytes(), b'old target')
        self.call('control', job['id'], 'cancel')
        self.finish(job['id'], 'cancelled')
        self.assertEqual(destination.read_bytes(), b'old target')
        self.assertEqual(hashlib.sha256(leaf.read_bytes()).digest(), hashlib.sha256(fixture).digest())
        self.assertFalse((self.h.state / 'file-manager' / 'durable' / 'staging' / job['id']).exists())

    def test_streamed_move_across_inventory_sizes(self):
        sizes = (1000, 4096, 4097, 10000, 25000, 50000) if os.getenv('HFF_LARGE_MOVE') else (4097,)
        for entries in sizes:
            with self.subTest(entries=entries):
                source = self.root / f'from-{entries}'
                target = self.root / f'to-{entries}'
                source.mkdir()
                for index in range(entries - 1):
                    (source / f'entry-{index:05}.mkv').touch()
                (source / 'entry-00000.mkv').write_bytes(b'metadata fixture')
                if os.getenv('HFF_LARGE_MOVE'):
                    preview_target = self.root / f'preview-{entries}'
                    preview_target.mkdir()
                    preview = self.call('merge-preview', 'copy', source.name, preview_target.name, 'merge_overwrite')
                    if entries <= 4096:
                        self.assertEqual(preview['preview_state'], 'ready', preview)
                        self.assertEqual(preview['summary']['add'], entries - 1)
                    else:
                        self.assertEqual(preview['preview_state'], 'incomplete', preview)
                        self.assertNotIn('preview_token', preview)
                    unused = self.queue('copy', source.name, f'copy-{entries}')
                    self.assertEqual(unused['phase'], 'prepare' if entries <= 4096 else 'scan_copy')
                    cancelled = self.call('control', unused['id'], 'cancel')
                    if cancelled['state'] != 'cancelled':
                        self.finish(unused['id'], 'cancelled')
                    self.assertFalse((self.root / f'copy-{entries}').exists())
                    self.evidence('directory_inventory_routing', entries=entries, preview=preview['preview_state'],
                                  copy_phase=unused['phase'])

                def manifest(path):
                    return {member.name: (stat.st_dev, stat.st_ino, stat.st_size)
                            for member in path.iterdir() for stat in (member.stat(),)}

                expected = manifest(source)
                root_identity = (source.stat().st_dev, source.stat().st_ino)
                started = time.monotonic()
                queued = self.queue('move', source.name, target.name)
                if entries == 4097:
                    self.crash(queued['id'], 'before_move_scan_checkpoint')
                    self.crash(queued['id'], 'after_move_scan_checkpoint')
                    self.assertFalse(target.exists())
                resumed = time.monotonic()
                job = self.finish(queued['id'])
                self.assertEqual((target.stat().st_dev, target.stat().st_ino), root_identity)
                self.assertEqual(manifest(target), expected)
                self.assertEqual((target / 'entry-00000.mkv').read_bytes(), b'metadata fixture')
                self.assertFalse(source.exists())
                self.assertEqual(job['total_entries'], entries)
                self.assertEqual(self.offset(job), 0)
                self.assertEqual(job['metadata_bytes'], len(b'metadata fixture'))
                detail = self.h.state / 'file-manager' / 'durable' / 'jobs' / (queued['id'] + '.data')
                self.evidence('streamed_metadata_move', entries=entries, committed_bytes=self.offset(job),
                              metadata_bytes=job['metadata_bytes'], final_detail_bytes=detail.stat().st_size,
                              wall_ms=round((time.monotonic() - started) * 1000, 3),
                              resumed_wall_ms=round((time.monotonic() - resumed) * 1000, 3) if entries == 4097 else None,
                              inventory_ms=job.get('inventory_ms'), validation_ms=job.get('validation_ms'),
                              publication_ms=job.get('publication_ms'))

    def test_streamed_move_detects_nested_change_and_cancels(self):
        source, target = self.root / 'before', self.root / 'after'
        nested = source / 'nested'
        nested.mkdir(parents=True)
        member = nested / 'sample.mkv'
        member.write_bytes(b'original')
        job = self.queue('move', source.name, target.name)
        self.crash(job['id'], 'after_move_scan_checkpoint')
        self.assertEqual(self.get(job['id'])['phase'], 'ready')
        member.write_bytes(b'changed content')
        result = self.finish(job['id'], 'recovery_required')
        self.assertEqual(result['reason'], 'fm_source_changed')
        self.assertFalse(target.exists())
        self.assertEqual(member.read_bytes(), b'changed content')
        self.call('control', job['id'], 'cancel')
        self.finish(job['id'], 'cancelled')
        self.assertTrue(member.exists())

    def test_persistent_directory_copy_move_trash_restore(self):
        source = self.root / 'publication-tree'
        leaf = source / 'nested' / 'fixture.mkv'
        leaf.parent.mkdir(parents=True)
        leaf.write_bytes(b'publication regression fixture\x00' * 8192)
        expected = hashlib.sha256(leaf.read_bytes()).hexdigest()

        copy = self.root / 'copy-tree'
        self.finish(self.queue('copy', source.name, copy.name)['id'])
        self.assertEqual(hashlib.sha256((copy / 'nested' / leaf.name).read_bytes()).hexdigest(), expected)
        self.assertTrue(leaf.is_file())

        moved = self.root / 'moved-tree'
        original_nodes = [copy, copy / 'nested', copy / 'nested' / leaf.name]
        original_identity = [(entry.stat().st_dev, entry.stat().st_ino) for entry in original_nodes]
        original_blocks = getattr(original_nodes[-1].stat(), 'st_blocks', None)
        move = self.finish(self.queue('move', copy.name, moved.name)['id'])
        self.assertFalse(copy.exists())
        restored_leaf = moved / 'nested' / leaf.name
        self.assertEqual(hashlib.sha256(restored_leaf.read_bytes()).hexdigest(), expected)
        self.assertEqual([(entry.stat().st_dev, entry.stat().st_ino) for entry in [moved, moved / 'nested', restored_leaf]],
                         original_identity)
        self.assertEqual(getattr(restored_leaf.stat(), 'st_blocks', None), original_blocks)
        self.assertEqual(self.offset(move), 0)
        self.evidence('directory_metadata_move', entries=3, bytes_copied=self.offset(move),
                      blocks_delta=0 if original_blocks is not None else None, inode_device_preserved=True,
                      inventory_ms=move['inventory_ms'], validation_ms=move['validation_ms'],
                      publication_ms=move['publication_ms'])

        trash = self.finish(self.queue('trash', moved.name)['id'])
        self.assertFalse(moved.exists())
        self.finish(self.queue('restore', trash=trash['id'])['id'])
        self.assertEqual(hashlib.sha256((moved / 'nested' / leaf.name).read_bytes()).hexdigest(), expected)
        self.assertEqual(hashlib.sha256(leaf.read_bytes()).hexdigest(), expected)

    def test_empty_directory_trash_restore_and_retention_opt_in(self):
        empty = self.root / 'empty'
        empty.mkdir()
        copy = self.finish(self.queue('copy', 'empty', 'empty-copy')['id'])
        self.assertEqual(list((self.root / 'empty-copy').iterdir()), [])
        self.assertEqual(self.offset(copy), 0)
        move = self.finish(self.queue('move', 'empty-copy', 'empty-moved')['id'])
        self.assertEqual(self.offset(move), 0)
        self.assertFalse((self.root / 'empty-copy').exists())
        first = self.finish(self.queue('trash', 'empty-moved')['id'])
        identifier = first.get('trash_id') or first['id']
        self.assertTrue(self.trash(identifier)['directory'])
        self.assertFalse((self.root / 'empty-moved').exists())
        self.assertEqual(self.call('overview')['retention_days'], 0)
        self.assertEqual(self.call('eligible'), [])
        self.call('retention', 1)
        self.assertEqual(self.call('overview')['retention_days'], 1)
        self.assertEqual(self.call('eligible'), [])
        self.call('retention', 0)
        self.finish(self.queue('restore', destination='restored-empty', trash=identifier)['id'])
        self.assertEqual(list((self.root / 'restored-empty').iterdir()), [])
        self.assertEqual(list(empty.iterdir()), [])
        self.evidence('empty_directory_move_trash_restore', copy_empty=True, move_empty=True,
                      restore_empty=True, retention_disabled_by_default=True, explicit_opt_in=True)

    def test_queue_limit_and_unowned_partial_stays_private(self):
        for index in range(84):
            name = f'fixture-{index}.mkv'
            (self.root / name).write_bytes(b'owner fixture')
            response = subprocess.run(self.command('enqueue', 'copy', name, f'output-{index}.mkv'),
                                      env=self.h.env, cwd=transfer.ROOT, capture_output=True, timeout=30, check=True)
            job = json.loads(response.stdout)
            if 'error' in job:
                break
        else:
            self.fail('Durable queue accepted more than 84 active jobs')
        self.assertGreaterEqual(index, 2)
        overview = self.call('overview')
        self.assertEqual(len([row for row in overview['jobs'] if row['state'] in ACTIVE]), index)

        first = next(row for row in overview['jobs'] if row['source'] == 'fixture-0.mkv')
        self.crash(first['id'], 'after_payload_created')
        candidates = [path for path in self.h.state.rglob('*') if path.is_file() and
                      path.stat().st_size == 0 and first['id'] in '/'.join(path.parts)]
        self.assertEqual(len(candidates), 1, candidates)
        stage = candidates[0]
        stage.unlink()
        foreign = b'fixture standing in for a mismatched stage inode'
        stage.write_bytes(foreign)
        for _ in range(12):
            result = self.call('step', first['id'], 3)
            if result['state'] not in OWNER_ACTIONS or result['state'] == 'retry_wait':
                break
        self.assertIn(result['state'], {'failed', 'recovery_required', 'retry_wait'}, result)
        self.assertEqual(stage.read_bytes(), foreign)
        self.assertFalse((self.root / 'output-0.mkv').exists())
        self.assertEqual((self.root / 'fixture-0.mkv').read_bytes(), b'owner fixture')
        self.evidence('queue_limit_and_unowned_private_stage', accepted_before_limit=index,
                      limit_reason=job['error'], damaged_job_state=result['state'], foreign_stage_preserved=True)

    def test_corrupt_header_fails_closed_and_repaired_job_recovers(self):
        source = self.root / 'metadata-source.mkv'
        source.write_bytes(b'owner fixture')
        job = self.queue('copy', source.name, 'metadata-publication.mkv')
        headers = list(self.h.state.rglob(job['id'] + '.job'))
        self.assertEqual(len(headers), 1)
        header = headers[0]
        saved = header.read_bytes()
        try:
            header.write_bytes(b'{"version":1,"id":')
            error = self.call('overview', rejected=True)
            blocked = self.h.call('create_named', 'cannot-claim', self.h.origin + '/media.mkv', '', 'metadata-publication.mkv')
            self.assertIn('error', blocked, blocked)
            self.assertFalse((self.root / 'metadata-publication.mkv').exists())
        finally:
            header.write_bytes(saved)
        self.finish(job['id'])
        self.assertEqual((self.root / 'metadata-publication.mkv').read_bytes(), source.read_bytes())
        self.evidence('corrupt_header_and_recovery', succeeded_after_exact_fallback=True, reason=error,
                      downloader_claim_blocked=True)

    def test_scheduled_retention_only_expired_and_excludes_active_restore(self):
        for name in ('expired.mkv', 'restore-active.mkv', 'fresh.mkv'):
            (self.root / name).write_bytes(name.encode())
        jobs = {name: self.finish(self.queue('trash', name)['id'])['id']
                for name in ('expired.mkv', 'restore-active.mkv', 'fresh.mkv')}
        for name in ('expired.mkv', 'restore-active.mkv'):
            header, = self.h.state.rglob(jobs[name] + '.job')
            data = json.loads(header.read_bytes())
            data['finished'] = int(time.time()) - 2 * 86400
            header.write_text(json.dumps(data), encoding='utf-8')
        self.scheduler_round()
        self.assertEqual(len(self.call('overview')['trash']), 3)
        self.assertEqual(self.call('eligible'), [])
        restore = self.queue('restore', trash=jobs['restore-active.mkv'])
        self.call('retention', 1)
        self.assertEqual([entry['id'] for entry in self.call('eligible')], [jobs['expired.mkv']])
        for _ in range(10):
            self.scheduler_round()
            if [entry['id'] for entry in self.call('overview')['trash']] == [jobs['fresh.mkv']]:
                break
        self.assertEqual([entry['id'] for entry in self.call('overview')['trash']], [jobs['fresh.mkv']])
        self.assertEqual(self.get(restore['id'])['state'], 'completed')
        self.assertEqual((self.root / 'restore-active.mkv').read_bytes(), b'restore-active.mkv')
        self.assertFalse((self.root / 'expired.mkv').exists())
        purges = [row for row in self.call('overview')['jobs'] if row['type'] == 'purge']
        self.assertEqual([(row['trash_id'], row['state']) for row in purges], [(jobs['expired.mkv'], 'completed')])
        self.evidence('retention_expiry', expiry_disabled_then_enabled=True, fresh_item_retained=True,
                      active_restore_protected=True, scheduled_purge_completed=True)


    def test_real_local_copy_resume(self):
        total = OPTIONS.size
        cut = total * 3 // 4
        self.h.configure(file_copy_buffer_bytes=transfer.MIB,
                         file_copy_checkpoint_bytes=min(64 * transfer.MIB, total // 4))
        source, expected = self.real_source(total)
        target = self.root / 'verified-copy.mkv'
        copied = self.queue('copy', source.name, target.name)
        started = time.monotonic()
        marker = self.crash(copied['id'], 'after_checkpoint', cut, managed=True)
        copy_seconds = time.monotonic() - started
        self.assertEqual(marker['bytes'], cut)
        checkpoint = self.get(copied['id'])
        self.assertEqual(self.offset(checkpoint), cut)
        self.assertFalse(target.exists())
        uncommitted = self.payload(self.h.state, cut)
        self.assertNotIn(self.root, uncommitted.parents)
        self.evidence('real_local_interruption', size=total, durable_offset=cut,
                      remaining=total - cut, private_stage_bytes=uncommitted.stat().st_size,
                      killed_php_process=True, destination_not_visible=True)
        self.queue('copy', source.name, 'overlap.mkv', rejected=True)
        started = time.monotonic()
        copy_result = self.finish(copied['id'])
        recovery_seconds = time.monotonic() - started
        self.assertEqual(copy_result['reprocessed_bytes'], 0, copy_result)
        self.assertEqual(target.stat().st_size, total)
        self.assertEqual(transfer.digest(target), expected)
        self.assertEqual(transfer.digest(source), expected)
        self.assertGreater(self.peak_php, 0)
        self.assertLess(self.peak_php, 48 * transfer.MIB)
        self.evidence('real_local_copy', total_source_bytes=total, before_interruption=cut,
                      resume_offset=self.offset(checkpoint), remaining=total - cut, reprocessed_bytes=0,
                      final_destination_size=target.stat().st_size, source_sha256=expected,
                      destination_sha256=expected, copy_seconds=round(copy_seconds + recovery_seconds, 3),
                      copying_before_crash_seconds=round(copy_seconds, 3), recovery_seconds=round(recovery_seconds, 3),
                      checkpoints=copy_result['checkpoint_count'], state=copy_result['state'],
                      fsync_ms=copy_result.get('fsync_ms'), journal_ms=copy_result.get('journal_ms'),
                      transfer_ms=copy_result.get('copy_ms'), verified_ms=copy_result.get('verify_ms'),
                      physical=True, killed_php_process=True)

    def test_real_move_trash_restore_purge(self):
        target, expected = self.real_source(OPTIONS.size, name='movable.mkv', copies=1)
        total = target.stat().st_size
        moved_file = self.root / 'moved.mkv'
        original_inode = target.stat().st_ino
        move = self.queue('move', target.name, moved_file.name)
        self.crash(move['id'], 'after_publish')
        self.assertEqual(target.stat().st_size, total)
        self.assertEqual(moved_file.stat().st_ino, original_inode)
        self.crash(move['id'], 'after_source_removal')
        self.assertFalse(target.exists())
        self.finish(move['id'])
        self.assertEqual(transfer.digest(moved_file), expected)

        job_trash = self.queue('trash', moved_file.name)
        self.crash(job_trash['id'], 'after_publish')
        self.finish(job_trash['id'])
        self.assertFalse(moved_file.exists())
        trash_identifier = self.get(job_trash['id']).get('trash_id') or job_trash['id']
        trash_metadata = self.trash(trash_identifier)
        self.assertEqual((trash_metadata['source'], trash_metadata['size']), (moved_file.name, total))
        private_file = self.payload(self.h.state, total)
        self.assertEqual(private_file.stat().st_ino, original_inode)
        self.assertEqual(transfer.digest(private_file), expected)
        self.assertEqual(self.call('eligible'), [])
        self.assertEqual(self.call('overview')['retention_days'], 0)

        moved_file.write_bytes(b'unrelated existing destination')
        self.queue('restore', trash=trash_identifier, rejected=True)
        self.assertEqual(moved_file.read_bytes(), b'unrelated existing destination')
        moved_file.unlink()
        restore = self.queue('restore', trash=trash_identifier)
        self.queue('purge', trash=trash_identifier, rejected=True)
        self.crash(restore['id'], 'after_publish')
        self.finish(restore['id'])
        self.assertEqual(transfer.digest(moved_file), expected)
        self.assertFalse(any(row['id'] == trash_identifier for row in self.call('overview')['trash']))

        again = self.finish(self.queue('trash', moved_file.name)['id'])
        restored = self.root / 'restore-custom.mkv'
        restore = self.queue('restore', destination=restored.name, trash=again.get('trash_id') or again['id'])
        self.finish(restore['id'])
        self.assertEqual(transfer.digest(restored), expected)
        self.assertFalse(moved_file.exists())

        again = self.finish(self.queue('trash', restored.name)['id'])
        unrelated = self.root / 'unrelated.mkv'
        unrelated.write_bytes(b'unrelated fixture')
        purge = self.queue('purge', trash=again.get('trash_id') or again['id'])
        self.crash(purge['id'], 'after_purge_unlink')
        self.finish(purge['id'])
        self.assertFalse(restored.exists())
        self.assertFalse(any(p for p in self.h.state.rglob('*') if p.is_file() and p.stat().st_size == total))
        self.assertEqual(unrelated.read_bytes(), b'unrelated fixture')
        self.evidence('real_move_trash_restore_purge', size=total, sha256=expected, physical=True,
                      same_inode_move_and_trash=True, restore_original=True, restore_custom=True,
                      restore_conflict_preserved=True, unrelated_file_preserved=True, real_kills=5)

    def scheduled(self, *args):
        return [transfer.PHP, '-d', 'memory_limit=64M', str(transfer.ROOT / 'worker.php'),
                '--scheduled', *args]

    def scheduler_round(self, budget=18):
        result = subprocess.run(self.scheduled(f'--budget={budget}', '--steps=1'), env=self.h.env,
                                cwd=transfer.ROOT, capture_output=True, timeout=300, check=True)
        self.assertEqual(result.stderr, b'', result.stderr.decode('utf-8', 'replace'))
        return [json.loads(line) for line in result.stdout.splitlines()]

    def test_real_remote_download_and_concurrent_copy(self):
        total = OPTIONS.size
        cut = total * 3 // 4
        source, expected = self.real_source(total)
        local_size = min(16 * transfer.MIB, total)
        local_source, local_expected = self.real_source(local_size, 'local-source.mkv')
        self.h.server.source = source
        chunk = min(256 * transfer.MIB, total)
        checkpoint = min(64 * transfer.MIB, total // 4)
        self.h.configure(chunk_bytes=chunk, checkpoint_bytes=checkpoint,
                         checkpoint_seconds=20, slice_seconds=180, stall_seconds=45,
                         continuous_seconds=600, connect_seconds=15,
                         file_copy_checkpoint_bytes=transfer.MIB)
        self.h.server.cuts = {cut}
        # A controlled delay separates the jobs' actual work from fixture setup and fast disk-cache effects.
        self.h.server.throttle = 0.003
        remote_id = 'network'
        remote = self.h.start(remote_id, digest=expected)
        self.assertEqual(remote['status'], 'queued', remote)
        local = self.queue('copy', local_source.name, 'local-independent.mkv')
        recorded = []
        remote_path = self.root / 'network.mkv'
        for _ in range(4):
            rows = self.scheduler_round(budget=90)
            download = next((row for row in rows if row.get('uid') == remote_id), None) or self.h.call('status', remote_id)
            copy = next((row for row in rows if row.get('id') == local['id']), None) or self.get(local['id'])
            recorded.append((self.offset(copy), download['downloaded']))
            if download['downloaded'] == cut and download['status'] == 'retrying':
                break
            self.assertLessEqual(download['downloaded'], cut, download)
            self.assertNotIn(download['status'], {'failed', 'paused', 'completed'}, download)
        else:
            self.fail(f'Remote did not reach controlled interruption: {recorded}')
        request_index = len(self.h.server.requests)
        self.assertFalse(remote_path.exists())
        self.assertEqual((self.root / 'network.mkv.part').stat().st_size, cut)
        self.evidence('real_remote_interruption', size=total, durable_offset=cut,
                      destination_not_visible=True, progress_samples=recorded)
        self.h.server.stop_at = cut
        self.h.server.hold = cut
        with subprocess.Popen(self.scheduled('--budget=90', '--steps=1'), env=self.h.env, cwd=transfer.ROOT,
                              stdout=subprocess.PIPE, stderr=subprocess.PIPE) as process:
            try:
                self.assertTrue(self.h.server.waiting.wait(90), 'Remote did not request the resumed range')
                header = self.h.state / 'file-manager' / 'durable' / 'jobs' / (local['id'] + '.job')
                before = json.loads(header.read_bytes())
                self.assertIn(before['state'], OWNER_ACTIONS)
                after = self.call('step', local['id'], 4)
                self.assertIsNotNone(after)
                self.assertTrue(self.offset(after) > self.offset(before) or
                                after['verified_bytes'] > before['verified_bytes'] or
                                after['state'] == 'completed', (before, after))
                recorded.append((self.offset(after), cut))
                self.assertEqual((self.root / 'network.mkv.part').stat().st_size, cut)
            finally:
                self.h.server.release.set()
                _, err = process.communicate(timeout=240)
        self.assertEqual(process.returncode, 0, err.decode('utf-8', 'replace'))
        self.assertEqual(self.h.server.requests[request_index][0], cut)
        network = self.h.finish(remote_id)
        self.assertEqual(network['status'], 'completed', network)
        self.assertEqual(remote_path.stat().st_size, total)
        network_digest = transfer.digest(remote_path)
        self.assertEqual(network_digest, expected)
        self.assertEqual(self.h.server.bytes_sent, total)
        self.evidence('real_remote_acceptance', size=total, resume_offset=cut, remaining=total - cut,
                      source_sha256=expected, download_sha256=network_digest, duplicate_bytes=self.h.server.bytes_sent - total)
        file_copy = self.finish(local['id'])
        self.assertEqual(file_copy['state'], 'completed')
        independent = self.root / 'local-independent.mkv'
        self.assertEqual((remote_path.stat().st_size, independent.stat().st_size), (total, local_size))
        local_digest = transfer.digest(independent)
        self.assertEqual((network_digest, local_digest), (expected, local_expected))
        self.assertEqual(self.h.server.bytes_sent, total)
        self.evidence('real_remote_and_independent_copy', size=total, source_sha256=expected,
                      download_sha256=network_digest, copy_size=local_size, local_source_sha256=local_expected,
                      copy_sha256=local_digest, resume_offset=cut,
                      remaining=total - cut, duplicate_bytes=self.h.server.bytes_sent - total,
                      physical=True, both_progressed=True, shared_cron_scheduler=True,
                      copy_progress_during_held_range=True, progress_samples=recorded)


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--scratch', default=tempfile.gettempdir())
    parser.add_argument('--size', default=200 * transfer.MIB, type=int,
                        help='physical fixture bytes for local and loopback tests, default 200 MiB')
    parser.add_argument('--baseline-root')
    parser.add_argument('--evidence', help='append successful JSON evidence records to this file')
    OPTIONS, tests = parser.parse_known_args()
    if OPTIONS.size < 4 * transfer.MIB or OPTIONS.size % (4 * transfer.MIB):
        parser.error('acceptance size must be a positive multiple of 4 MiB')
    transfer.OPTIONS = OPTIONS
    unittest.main(argv=[__file__, *tests], verbosity=2)
