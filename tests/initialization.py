"""Exercise provisioning with scratch-only storage paths and real filesystem operations."""

import argparse
import concurrent.futures
import csv
import json
import os
from pathlib import Path
import stat
import subprocess
import tempfile
import unittest

import transfer


class StorageInitialization(unittest.TestCase):
    def setUp(self):
        self.h = transfer.Harness()
        self.addCleanup(self.h.close)
        self.public = self.h.path / "public" / "nested" / "dl"
        self.private = self.h.path / "account" / "private"
        self.state = self.private / "filmbaz-state"
        self.legacy = self.private / "old-meta"
        self.h.configure(download_dir=self.public.as_posix(), state_dir=self.state.as_posix(), legacy_meta_dir=self.legacy.as_posix())
        self.policy = (transfer.ROOT / "ops/download.htaccess").read_bytes()

    def run_php(self, *args):
        return subprocess.run([transfer.PHP, *args], cwd=transfer.ROOT, env=self.h.env, capture_output=True, timeout=90)

    def initialize(self):
        return self.run_php('-r', '''require 'bootstrap.php';
            try { StorageInitializer::ensure(); } catch (JobError $e) { echo $e->reason; exit(1); }''')

    def expect_error(self, reason):
        result = self.initialize()
        self.assertEqual((result.returncode, result.stdout.decode()), (1, reason), result.stderr)

    def assert_ready(self):
        self.assertEqual((self.public / '.htaccess').read_bytes(), self.policy)
        for directory in (self.state, self.legacy):
            self.assertEqual((directory / '.htaccess').read_bytes(), b"Require all denied\n")
        if os.name != 'nt':
            self.assertEqual(stat.S_IMODE(self.public.stat().st_mode), 0o755)
            self.assertEqual(stat.S_IMODE(self.state.stat().st_mode), 0o700)
            self.assertEqual(stat.S_IMODE((self.public / '.htaccess').stat().st_mode), 0o644)
            self.assertEqual(stat.S_IMODE((self.state / '.htaccess').stat().st_mode), 0o600)

    def test_worker_on_fresh_nested_install(self):
        self.assertFalse(self.private.exists())
        self.assertFalse(self.public.parent.exists())
        result = self.run_php('worker.php')
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assert_ready()
        self.assertEqual(sorted(p.name for p in self.legacy.iterdir()), ['.htaccess'])

    def test_partial_install_and_idempotency_preserve_existing_data(self):
        shared = self.h.path / 'partial' / 'nested'
        self.public = shared / 'dl'
        self.state = shared / 'private' / 'state'
        self.h.configure(download_dir=self.public.as_posix(), state_dir=self.state.as_posix())
        self.public.mkdir(parents=True)
        media, partial = self.public / 'movie.mkv', self.public / 'movie.mkv.part'
        media.write_bytes(b'original media')
        partial.write_bytes(b'original partial')
        self.assertFalse(self.state.exists())
        self.assertEqual(self.initialize().returncode, 0)
        self.assert_ready()
        metadata = self.state / 'job-old.json'
        log = self.state / 'transfer.log'
        lock = self.state / 'lock-existing'
        for path in (metadata, log, lock):
            path.write_bytes(b'previous content')
        paths = [media, partial, metadata, log, lock, self.public / '.htaccess', self.state / '.htaccess', self.legacy / '.htaccess']
        snapshot = [(p.read_bytes(), p.stat().st_mtime_ns, p.stat().st_ino) for p in paths]
        for _ in range(3):
            result = self.initialize()
            self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(snapshot, [(p.read_bytes(), p.stat().st_mtime_ns, p.stat().st_ino) for p in paths])

    def test_custom_comments_and_conflicting_policy_are_preserved(self):
        self.assertEqual(self.initialize().returncode, 0)
        path = self.public / '.htaccess'
        custom = b'# Account comment\n\n' + self.policy
        path.write_bytes(custom)
        self.assertEqual(self.initialize().returncode, 0)
        self.assertEqual(path.read_bytes(), custom)
        self.h.configure(chunk_bytes=transfer.MIB)
        self.h.source(2 * transfer.MIB)
        self.assertEqual(self.h.start('previous')['status'], 'queued')
        self.assertEqual(self.h.call('step', 'previous')['downloaded'], transfer.MIB)
        part = self.public / 'previous.mkv.part'
        prefix = transfer.digest(part)
        conflict = self.policy + b'\nOptions +Indexes\n'
        path.write_bytes(conflict)
        self.expect_error('storage_policy_conflict')
        self.assertEqual(path.read_bytes(), conflict)
        self.assertEqual(self.h.start('blocked')['error'], 'storage_policy_conflict')
        self.assertEqual(self.h.call('step', 'previous')['error'], 'storage_policy_conflict')
        self.assertEqual(transfer.digest(part), prefix)
        self.assertEqual(self.h.server.get_count, 1)
        self.h.configure(download_rules_external='false')
        self.expect_error('storage_policy')
        self.h.configure(download_rules_external=True)
        self.assertEqual(self.initialize().returncode, 0)
        self.assertEqual(path.read_bytes(), conflict)

    def test_mission072_download_policy_is_preserved_on_upgrade(self):
        self.assertTrue(self.policy.startswith(b'Options None\n'))
        self.public.mkdir(parents=True)
        path = self.public / '.htaccess'
        prior = self.policy.replace(b'Options None\n', b'Options -Indexes -ExecCGI -MultiViews\n', 1)
        path.write_bytes(prior)
        before = (path.stat().st_ino, path.stat().st_mtime_ns)
        result = self.initialize()
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(path.read_bytes(), prior)
        self.assertEqual((path.stat().st_ino, path.stat().st_mtime_ns), before)

    def test_previous_stock_download_policy_is_preserved_on_upgrade(self):
        self.public.mkdir(parents=True)
        path = self.public / '.htaccess'
        previous = br'''Options -Indexes -ExecCGI -MultiViews
AcceptPathInfo Off
SetHandler default-handler

<FilesMatch "(?i)(^\.|\.(?:part|php[0-9]*|pht(?:ml)?|phar|cgi|fcgi|shtml|inc|asp[x]?|jsp|pl|py|rb)(?:\.|$))">
    Require all denied
</FilesMatch>
<IfModule mod_headers.c>
    Header always set X-Content-Type-Options "nosniff"
</IfModule>
'''
        installed = b'# Account comment\r\n' + previous.replace(b'\n', b'\r\n')
        path.write_bytes(installed)
        before = (path.stat().st_ino, path.stat().st_mtime_ns)
        result = self.initialize()
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(path.read_bytes(), installed)
        self.assertEqual((path.stat().st_ino, path.stat().st_mtime_ns), before)
        amended = installed + b'\r\nOptions +Indexes\r\n'
        path.write_bytes(amended)
        self.expect_error('storage_policy_conflict')
        self.assertEqual(path.read_bytes(), amended)

    def test_regular_file_and_invalid_path_are_rejected(self):
        self.private.mkdir(parents=True)
        self.state.write_bytes(b'existing file')
        self.expect_error('storage_not_directory')
        self.assertEqual(self.state.read_bytes(), b'existing file')
        for invalid in ('relative/dl', self.h.path.as_posix() + '/missing/../dl'):
            self.h.configure(state_dir=invalid)
            self.expect_error('storage_path')
        self.assertFalse((self.h.path / 'missing').exists())

    def test_symlink_or_junction_in_ancestor_is_rejected(self):
        target = self.h.path / 'untouched'
        target.mkdir()
        alias = self.h.path / 'alias'
        junction = False
        try:
            alias.symlink_to(target, target_is_directory=True)
        except OSError:
            if os.name != 'nt':
                raise
            command = subprocess.run(['cmd.exe', '/d', '/c', 'mklink', '/J', str(alias), str(target)], capture_output=True)
            if command.returncode:
                self.skipTest('Windows symlink and junction creation unavailable')
            junction = True
        self.addCleanup(alias.rmdir if junction else alias.unlink)
        self.h.configure(state_dir=(alias / 'nested' / 'state').as_posix())
        self.expect_error('storage_symlink')
        self.assertEqual(list(target.iterdir()), [])

    def test_open_basedir_and_insufficient_permission(self):
        allowed = os.pathsep.join(map(str, (transfer.ROOT, self.h.path / 'config.php')))
        result = self.run_php('-d', f'open_basedir="{allowed}"', 'worker.php')
        self.assertNotEqual(result.returncode, 0)
        self.assertIn(b'[storage_open_basedir]', result.stderr)
        self.assertFalse(self.private.exists())
        parent = self.h.path / 'restricted'
        parent.mkdir()
        self.h.configure(state_dir=(parent / 'state').as_posix())
        if os.name == 'nt':
            sid = next(csv.reader(subprocess.check_output(['whoami', '/user', '/fo', 'csv', '/nh'], text=True).splitlines()))[1]
            identity = '*' + sid
            subprocess.run(['icacls', str(parent), '/deny', identity + ':(AD)'], capture_output=True, check=True)
            self.addCleanup(subprocess.run, ['icacls', str(parent), '/remove:d', identity], capture_output=True, check=True)
        else:
            if os.geteuid() == 0:
                self.skipTest('root bypasses Unix directory write modes')
            parent.chmod(0o500)
            self.addCleanup(parent.chmod, 0o700)
        self.expect_error('storage_permission')
        self.assertFalse((parent / 'state').exists())

    def test_concurrent_workers_install_once(self):
        with concurrent.futures.ThreadPoolExecutor(max_workers=8) as executor:
            futures = [executor.submit(self.run_php, 'worker.php') for _ in range(8)]
            for future in futures:
                result = future.result()
                self.assertEqual(result.returncode, 0, result.stderr)
        self.assert_ready()
        self.assertFalse(list(self.h.path.rglob('.filmbaz-policy-*')))

    def test_diagnostics_initializes_clean_tree_without_revealing_it(self):
        result = self.run_php('hosting-diagnostics.php', '--format=json')
        self.assertEqual(result.returncode, 0, result.stderr)
        statuses = {row['id']: row['status'] for row in json.loads(result.stdout)['checks']}
        self.assert_ready()
        for role in ('state', 'download', 'legacy'):
            self.assertEqual(statuses[role + '_initialization'], 'PASS')
        path = self.public / '.htaccess'
        path.write_bytes(b'# conflict\n')
        report = self.run_php('hosting-diagnostics.php', '--format=json').stdout
        self.assertIn(b'storage_policy_conflict', report)
        self.assertNotIn(self.public.as_posix().encode(), report)
        self.assertEqual(path.read_bytes(), b'# conflict\n')


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--scratch', default=tempfile.gettempdir())
    transfer.OPTIONS, remaining = parser.parse_known_args()
    unittest.main(argv=[__file__, *remaining], verbosity=2)
