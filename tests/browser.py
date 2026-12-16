import argparse
import base64
import http.cookiejar
import json
import os
from pathlib import Path
import re
import secrets
import shutil
import socket
import subprocess
import tempfile
import time
import unittest
import urllib.error
import urllib.parse
import urllib.request

import transfer


def wait_for(predicate, seconds=30):
    end = time.monotonic() + seconds
    while time.monotonic() < end:
        result = predicate()
        if result:
            return result
        time.sleep(0.1)
    raise AssertionError("timed out waiting for expected state")


class BrowserTest(unittest.TestCase):
    def setUp(self):
        self.h = transfer.Harness()
        self.addCleanup(self.h.close)
        password = secrets.token_urlsafe(24)
        self.password = password
        password_hash = subprocess.check_output(
            [transfer.PHP, "-r", 'echo password_hash($argv[1], PASSWORD_DEFAULT);', "--", password],
            text=True,
        )
        self.sessions = self.h.path / "sessions"
        self.sessions.mkdir()
        self.h.configure(password_hash=password_hash, chunk_bytes=transfer.MIB, slice_seconds=30, stall_seconds=22)
        configure_environment = getattr(self, 'configure_environment', None)
        if configure_environment is not None:
            configure_environment()
        with socket.socket() as sock:
            sock.bind(("127.0.0.1", 0))
            port = sock.getsockname()[1]
        self.url = f"http://127.0.0.1:{port}/" + getattr(self, "web_prefix", "")
        startup_log = self.h.path / "php-server.stderr"
        with startup_log.open("wb") as errors:
            self.app = subprocess.Popen(
                # Tests rewrite the private PHP fixture during a server run, sometimes within one timestamp tick.
                [transfer.PHP, "-d", "opcache.enable=0", "-d", "session.save_path=" + str(self.sessions),
                 "-d", "memory_limit=" + getattr(self, "php_memory_limit", "128M"),
                 *getattr(self, "php_additional_ini", []), "-S", f"127.0.0.1:{port}",
                 "-t", str(getattr(self, "document_root", transfer.ROOT))],
                cwd=transfer.ROOT, env=self.h.env, stdout=subprocess.DEVNULL, stderr=errors,
            )
        self.addCleanup(self.stop, self.app)
        loopback = urllib.request.build_opener(urllib.request.ProxyHandler({}))
        last_error = None

        def ready():
            nonlocal last_error
            if self.app.poll() is not None:
                raise AssertionError(f"PHP test server exited with {self.app.returncode}: "
                                     + startup_log.read_bytes()[-2000:].decode(errors="replace"))
            try:
                if getattr(self, 'socket_ready_only', False):
                    with socket.create_connection(('127.0.0.1', port), timeout=1):
                        return True
                with loopback.open(self.url + "login.php", timeout=1) as response:
                    return response.status == 200
            except OSError as error:
                last_error = error
                return False

        try:
            wait_for(ready, seconds=120)
        except AssertionError as error:
            raise AssertionError(f"{error}\nLoopback readiness error: {last_error}\n"
                                 + startup_log.read_bytes()[-2000:].decode(errors="replace")) from error

    @staticmethod
    def stop(process):
        if process.poll() is None:
            process.terminate()
            process.wait(60)

    def request(self, session, target, fields=None):
        body = urllib.parse.urlencode(fields).encode() if fields is not None else None
        return session.open(self.url + target, body, timeout=getattr(self, 'request_timeout', 30))

    def signed_in(self):
        jar = http.cookiejar.CookieJar()
        session = urllib.request.build_opener(urllib.request.ProxyHandler({}), urllib.request.HTTPCookieProcessor(jar))
        with self.request(session, "login.php") as response:
            login_token = re.search(rb'name="csrf" value="([a-f0-9]+)"', response.read())[1].decode()
        with self.request(session, "login.php", {
            "username": "admin", "password": self.password, "csrf": login_token,
        }) as response:
            csrf = re.search(rb'name="csrf-token" content="([a-f0-9]+)"', response.read())[1].decode()
        return session, jar, csrf

    def test_fresh_storage_installation(self):
        root = self.h.path / 'uninitialized'
        downloads = root / 'public' / 'nested' / 'dl'
        state = root / 'private' / 'state'
        legacy = root / 'private' / 'old-meta'
        self.h.configure(download_dir=downloads.as_posix(), state_dir=state.as_posix(), legacy_meta_dir=legacy.as_posix())
        anonymous = urllib.request.build_opener()
        with self.assertRaises(urllib.error.HTTPError) as response:
            self.request(anonymous, 'api.php?action=jobs')
        self.assertEqual(response.exception.code, 401)
        self.assertFalse(root.exists())
        with self.request(anonymous, 'login.php') as response:
            self.assertEqual(response.status, 200)
        for path in (downloads, state, legacy):
            self.assertTrue((path / '.htaccess').is_file(), path.name)
        session, _, csrf = self.signed_in()
        with self.request(session, 'downloadFileManager/downloadFileManager.php') as response:
            self.assertIn('<title>HostFileForge — File Manager</title>', response.read().decode())
        expected = self.h.source(2 * transfer.MIB)

        def action(name, **fields):
            with self.request(session, 'api.php?action=' + name, {'uid': 'fresh', 'csrf': csrf, **fields}) as response:
                return json.load(response)

        self.assertEqual(action('download', url=self.h.origin + '/media.mkv', file_name='fresh.mkv', sha256=expected)['status'], 'queued')
        self.assertEqual(action('step')['downloaded'], transfer.MIB)
        part = downloads / 'fresh.mkv.part'
        saved = transfer.digest(part)
        with self.request(session, 'hosting-diagnostics.php?format=json') as response:
            checks = {row['id']: row['status'] for row in json.load(response)['checks']}
        for role in ('download', 'state', 'legacy'):
            self.assertEqual(checks[role + '_initialization'], 'PASS')
        self.assertEqual(transfer.digest(part), saved)
        self.assertEqual(part.stat().st_size, transfer.MIB)
        for _ in range(3):
            job = action('step')
            if job['status'] == 'completed':
                break
        self.assertEqual(job['status'], 'completed')
        self.assertEqual(self.h.server.requests[-1][0], transfer.MIB)
        self.assertEqual(transfer.digest(downloads / 'fresh.mkv'), expected)

    def test_api_authentication_csrf_and_session_resume(self):
        session = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))

        def get(target):
            return session.open(self.url + target, timeout=30).read().decode()

        def post(target, fields):
            form = urllib.parse.urlencode(fields).encode()
            return session.open(self.url + target, form, timeout=30).read().decode()

        def login():
            form = get("login.php")
            token = re.search(r'name="csrf" value="([a-f0-9]+)"', form)[1]
            panel = post("login.php", {"username": "admin", "password": self.password, "csrf": token})
            return re.search(r'name="csrf-token" content="([a-f0-9]+)"', panel)[1]

        with self.assertRaises(urllib.error.HTTPError) as response:
            get("api.php?action=jobs")
        self.assertEqual(response.exception.code, 401)
        csrf = login()
        with self.assertRaises(urllib.error.HTTPError) as response:
            post("api.php?action=cancel", {"uid": "session"})
        self.assertEqual(response.exception.code, 403)
        with self.assertRaises(urllib.error.HTTPError) as response:
            get("api.php?action=cleanup&uid=session")
        self.assertEqual(response.exception.code, 405)
        expected = self.h.source(2 * transfer.MIB)
        fields = {"url": self.h.origin + "/media.mkv", "file_name": "session.mkv", "uid": "session", "csrf": csrf,
                  "sha256": expected}
        post("api.php?action=download", fields)
        post("api.php?action=download", fields)
        step = json.loads(post("api.php?action=step", {"uid": "session", "csrf": csrf}))
        self.assertEqual(step["downloaded"], transfer.MIB)
        manager = get("downloadFileManager/downloadFileManager.php")
        self.assertNotIn("session.mkv.part", manager)
        self.assertIn("<title>HostFileForge — File Manager</title>", manager)
        with self.assertRaises(urllib.error.HTTPError) as response:
            post("downloadFileManager/actions.php", {"action": "delete", "item_path": "session.mkv"})
        self.assertEqual(response.exception.code, 403)
        post("logout.php", {"csrf": csrf})
        with self.assertRaises(urllib.error.HTTPError) as response:
            get("api.php?action=jobs")
        self.assertEqual(response.exception.code, 401)
        csrf = login()
        snapshot = json.loads(get("api.php?action=progress&uid=session"))
        self.assertEqual(snapshot["downloaded"], transfer.MIB)
        step = json.loads(post("api.php?action=step", {"uid": "session", "csrf": csrf}))
        if step["status"] == "queued":
            step = json.loads(post("api.php?action=step", {"uid": "session", "csrf": csrf}))
        self.assertEqual(step["status"], "completed")
        self.assertEqual(step["integrity"]["source_sha256"], "verified")
        self.assertEqual(transfer.digest(self.h.downloads / "session.mkv"), expected)
        post("downloadFileManager/actions.php", {
            "action": "copy", "item_path": "session.mkv", "target_path": "copies/review", "csrf": csrf,
        })
        self.assertEqual(
            transfer.digest(self.h.downloads / "copies" / "review" / "session.mkv"),
            transfer.digest(self.h.downloads / "session.mkv"),
        )
        with self.request(session, "downloadFileManager/downloadAction.php?file=session.mkv") as response:
            self.assertEqual(int(response.headers["Content-Length"]), 2 * transfer.MIB)
            self.assertEqual(response.read(), (self.h.downloads / "session.mkv").read_bytes())
        (self.h.downloads / "occupied.mkv").write_bytes(b"existing fixture")
        post("downloadFileManager/actions.php", {
            "action": "rename", "item_path": "session.mkv", "new_name": "occupied.mkv", "csrf": csrf,
        })
        self.assertEqual((self.h.downloads / "occupied.mkv").read_bytes(), b"existing fixture")
        self.assertTrue((self.h.downloads / "session.mkv").exists())
        post("downloadFileManager/actions.php", {
            "action": "move", "item_path": "session.mkv", "target_path": "moves/review", "csrf": csrf,
        })
        self.assertFalse((self.h.downloads / "session.mkv").exists())
        self.assertEqual(transfer.digest(self.h.downloads / "moves" / "review" / "session.mkv"),
                         transfer.digest(self.h.downloads / "copies" / "review" / "session.mkv"))

    def test_login_rate_limit_survives_new_sessions(self):
        wrong_secret = secrets.token_urlsafe(24)
        for _ in range(5):
            session = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
            with self.request(session, "login.php") as response:
                token = re.search(rb'name="csrf" value="([a-f0-9]+)"', response.read())[1].decode()
            with self.request(session, "login.php", {"username": "admin", "password": wrong_secret, "csrf": token}) as response:
                self.assertIn("Incorrect username or password.", response.read().decode())
        with self.assertRaises(urllib.error.HTTPError) as response:
            self.signed_in()
        self.assertEqual(response.exception.code, 429)
        self.assertGreater(int(response.exception.headers["Retry-After"]), 0)
        table = (self.h.state / "login-rate.json").read_text()
        self.assertNotIn(wrong_secret, table)
        self.assertNotIn(self.password, table)

    def test_idle_expiry_ignores_background_polls(self):
        session, jar, csrf = self.signed_in()
        cookie = next(cookie for cookie in jar if cookie.name.startswith("FilmBazPro"))
        self.assertTrue(cookie.has_nonstandard_attr("HttpOnly"))
        state = self.sessions / ("sess_" + cookie.value)
        original_time = int(time.time()) - 90
        payload = re.sub(rb"last_activity\|i:[0-9]+;", f"last_activity|i:{original_time};".encode(), state.read_bytes())
        state.write_bytes(payload)
        with self.request(session, "api.php?action=jobs") as response:
            self.assertEqual(json.load(response)["jobs"], [])
        self.assertIn(f"last_activity|i:{original_time};".encode(), state.read_bytes())

        expected = self.h.source(2 * transfer.MIB)
        def action(client, token, name, **values):
            with self.request(client, "api.php?action=" + name, {"uid": "expiry", "csrf": token, **values}) as response:
                return json.load(response)
        action(session, csrf, "download", url=self.h.origin + "/media.mkv", file_name="expiry.mkv", sha256=expected)
        self.assertEqual(action(session, csrf, "step")["downloaded"], transfer.MIB)
        expired = int(time.time()) - 4 * 3600 - 1
        state.write_bytes(re.sub(rb"last_activity\|i:[0-9]+;", f"last_activity|i:{expired};".encode(), state.read_bytes()))
        with self.assertRaises(urllib.error.HTTPError) as response:
            self.request(session, "api.php?action=jobs")
        self.assertEqual(response.exception.code, 401)
        with self.assertRaises(urllib.error.HTTPError) as response:
            action(session, csrf, "step")
        self.assertEqual(response.exception.code, 401)
        self.assertEqual(self.h.server.get_count, 1)
        self.assertEqual((self.h.downloads / "expiry.mkv.part").stat().st_size, transfer.MIB)
        new_session, _, new_csrf = self.signed_in()
        recovered = action(new_session, new_csrf, "step")
        if recovered["status"] == "queued":
            recovered = action(new_session, new_csrf, "step")
        self.assertEqual(recovered["status"], "completed")
        self.assertEqual(self.h.server.requests[-1][0], transfer.MIB)
        self.assertEqual(transfer.digest(self.h.downloads / "expiry.mkv"), expected)

    def test_hosting_diagnostics_exports_and_probes(self):
        self.h.downloads.mkdir(exist_ok=True)
        anonymous = urllib.request.build_opener()
        with self.request(anonymous, "hosting-diagnostics.php?format=json") as response:
            self.assertTrue(response.geturl().endswith("login.php"))
        session, jar, csrf = self.signed_in()
        with self.request(session, "hosting-diagnostics.php?format=json&probe=1") as response:
            self.assertFalse(json.load(response)["active_probe"])
            self.assertEqual(response.headers["Cache-Control"], "no-store")
        with self.assertRaises(urllib.error.HTTPError) as response:
            self.request(session, "hosting-diagnostics.php", {"probe": "1", "format": "json"})
        self.assertEqual(response.exception.code, 403)
        with self.request(session, "hosting-diagnostics.php", {"probe": "1", "format": "json", "csrf": csrf}) as response:
            body = response.read().decode()
            self.assertIn("attachment", response.headers["Content-Disposition"])
        report = json.loads(body)
        self.assertTrue(report["active_probe"])
        self.assertFalse(report["timed_io"])
        checked = {row["id"]: row["status"] for row in report["checks"]}
        for key in ("state_write", "download_write", "state_fsync", "download_seek64", "download_link", "download_rename"):
            self.assertEqual(checked[key], "PASS", (key, checked[key]))
        for key in ("cron", "cli", "http_access", "large_files"):
            self.assertEqual(checked[key], "UNKNOWN", (key, checked[key]))
        for key in ("state_directory_publication", "download_directory_publication", "state_zip_round_trip"):
            self.assertIn(checked[key], ("SUPPORTED", "SUPPORTED WITH LIMITATIONS", "UNSUPPORTED", "UNKNOWN"))
        self.assertEqual(report["acceptance_budget"]["network_bytes"], 0)
        directory = report["directory_capability"]
        self.assertEqual(directory["runtime"]["context"], "web")
        self.assertEqual(directory["other_context"], "NOT TESTED")
        self.assertTrue(directory["runtime"]["incremental_directory_publication"])
        self.assertIn("atomic_directory_publication", directory["volumes"]["download"])
        if os.name == 'nt':
            self.assertEqual(checked["download_directory_publication"], "SUPPORTED")
        for value in (str(self.h.path), self.h.path.as_posix(), self.password, csrf, *(c.value for c in jar)):
            self.assertNotIn(value, body)
        with self.request(session, "hosting-diagnostics.php", {"probe": "io", "format": "json", "csrf": csrf}) as response:
            timed = json.load(response)
        self.assertTrue(timed["timed_io"])
        self.assertEqual(timed["acceptance_budget"]["timed_io_bytes_per_root"], transfer.MIB)
        timed_checks = {row["id"]: row for row in timed["checks"]}
        self.assertEqual(timed_checks["public_download_url"]["status"], "UNKNOWN")
        for key in ("state_io_timing", "download_io_timing"):
            self.assertEqual(timed_checks[key]["status"], "PASS")
            self.assertIn("Median fsync", timed_checks[key]["detail"])
        self.assertFalse(list(self.h.state.glob(".filmbaz-check-*")))
        self.assertFalse(list(self.h.downloads.glob(".filmbaz-check-*")))

        with self.request(session, "hosting-diagnostics.php?format=txt") as response:
            plain = response.read().decode()
        self.assertIn("UNKNOWN |", plain)
        self.assertNotIn(csrf, plain)
        cli = subprocess.run(
            [transfer.PHP, str(transfer.ROOT / "hosting-diagnostics.php"), "--format=json"],
            cwd=transfer.ROOT, env=self.h.env, capture_output=True, timeout=30, check=True,
        )
        cli_report = json.loads(cli.stdout)
        self.assertEqual(cli_report["directory_capability"]["runtime"]["context"], "cli")
        cli_checked = {row["id"]: row["status"] for row in cli_report["checks"]}
        self.assertEqual(cli_checked["cli"], "PASS")
        self.assertEqual(cli_checked["https"], "NOT TESTED")

    def test_pause_resume_and_preserve_queued_directory(self):
        session, _, csrf = self.signed_in()
        self.h.source(2 * transfer.MIB)

        def action(name, **fields):
            with self.request(session, "api.php?action=" + name, {"uid": "pause", "csrf": csrf, **fields}) as response:
                return json.load(response)

        action("download", url=self.h.origin + "/media.mkv", save_dir="queued", file_name="test.mkv")
        with self.request(session, "downloadFileManager/actions.php", {
            "action": "rename", "item_path": "queued", "new_name": "different", "csrf": csrf,
        }) as response:
                self.assertIn("incomplete or recoverable download", response.read().decode())
        self.assertTrue((self.h.downloads / "queued").is_dir())
        step = action("step")
        self.assertEqual(step["downloaded"], transfer.MIB)
        self.assertEqual(action("pause")["status"], "ok")
        with self.request(session, "api.php?action=progress&uid=pause") as response:
            snapshot = json.load(response)
        self.assertEqual(snapshot["status"], "paused")
        self.assertEqual(snapshot["downloaded"], transfer.MIB)
        self.assertEqual(action("resume")["status"], "queued")
        repeated = action("resume")
        self.assertEqual((repeated["uid"], repeated["downloaded"]), ("pause", transfer.MIB))
        self.assertEqual(action("step")["status"], "completed")

    def test_directory_publication_web_worker_and_error_message(self):
        session, _, csrf = self.signed_in()
        contents = b'directory publication fixture'
        for name in ('web', 'worker', 'unavailable'):
            source = self.h.downloads / (name + '-source')
            source.mkdir()
            (source / 'fixture.mkv').write_bytes(contents)
        program = '''
            require 'bootstrap.php';
            $web = FileOperationQueue::enqueue('copy', 'web-source', 'web-target');
            $worker = FileOperationQueue::enqueue('move', 'worker-source', 'worker-target');
            $failed = FileOperationQueue::enqueue('copy', 'unavailable-source', 'unavailable-target');
            // Exercise the rendering of a persisted capability error on every platform.
            $fault = static function (string $point): void {
                if ($point === 'before_publish') {
                    throw new JobError('fm_directory_noreplace', 'Fixture capability failure.');
                }
            };
            for ($n = 0; $n < 10; $n++) {
                $job = FileOperationQueue::step($failed['id'], microtime(true) + 4, $fault);
                if (($job['reason'] ?? null) === 'fm_directory_noreplace') {
                    break;
                }
            }
            echo json_encode([$web['id'], $worker['id'], $failed['id']]);
        '''
        web, worker, failed = json.loads(subprocess.check_output(
            [transfer.PHP, '-r', program], cwd=transfer.ROOT, env=self.h.env, timeout=120))
        page = 'downloadFileManager/operations.php'
        with self.request(session, page + '?job=' + failed) as response:
            self.assertIn('Safe folder publication without overwriting is unavailable in this environment.',
                          response.read().decode())
        self.assertFalse((self.h.downloads / 'unavailable-target').exists())

        for _ in range(10):
            with self.request(session, page, {'command': 'step', 'job_id': web, 'csrf': csrf}) as response:
                if b'data-state="completed"' in response.read():
                    break
        self.assertEqual((self.h.downloads / 'web-target' / 'fixture.mkv').read_bytes(), contents)

        result = subprocess.run([transfer.PHP, str(transfer.ROOT / 'worker.php'), '--file-operations-only',
                                 '--operation=' + worker, '--steps=12', '--budget=35'],
                                cwd=transfer.ROOT, env=self.h.env, capture_output=True, timeout=120)
        self.assertEqual(result.returncode, 0, result.stderr.decode(errors='replace'))
        self.assertEqual((self.h.downloads / 'worker-target' / 'fixture.mkv').read_bytes(), contents)
        self.assertFalse((self.h.downloads / 'worker-source').exists())

    def test_batch_merge_preview_and_confirmation(self):
        session, _, csrf = self.signed_in()
        names = ('A', 'B')
        for name in names:
            source = self.h.downloads / name
            target = self.h.downloads / 'output' / name
            source.mkdir()
            target.mkdir(parents=True)
            (source / 'conflict.mkv').write_bytes(b'new')
            (target / 'conflict.mkv').write_bytes(b'old')
            (target / 'unique.mkv').write_bytes(b'preserved')
        program = '''
            require 'bootstrap.php';
            define('DOWNLOAD_DIR', realpath(FILMBAZ['download_dir']));
            require 'downloadFileManager/lib/functions.php';
            echo json_encode(array_map(static fn(string $path): array => [
                'path' => $path,
                'guard' => managerGuard($path, FileManagerState::identity(managerEntry($path)), $argv[1]),
            ], array_slice($argv, 2)));
        '''
        items = json.loads(subprocess.check_output([transfer.PHP, '-r', program, '--', csrf, *names],
                                                  cwd=transfer.ROOT, env=self.h.env, timeout=60))
        fields = {'csrf': csrf, 'action': 'bulk_copy', 'target_path': 'output', 'conflict_policy': 'merge_overwrite'}

        def request(**extra):
            body = urllib.parse.urlencode(fields | {'request_id': secrets.token_hex(16),
                                                     'items': json.dumps(items)} | extra).encode()
            req = urllib.request.Request(self.url + 'downloadFileManager/actions.php', data=body,
                                         headers={'Accept': 'application/json'})
            with session.open(req, timeout=60) as response:
                return response.status, json.load(response)

        status, preview = request(merge_preview='1')
        self.assertEqual(status, 200)
        for item, result in zip(items, preview['previews']):
            self.assertEqual(result['summary']['replace'], 1)
            item['preview_token'] = result['preview_token']
        self.assertEqual((self.h.downloads / 'output/A/conflict.mkv').read_bytes(), b'old')
        status, queued = request()
        self.assertEqual(status, 202)
        for row in queued['results']:
            self.assertEqual(row['status'], 'queued')
            subprocess.run([transfer.PHP, str(transfer.ROOT / 'worker.php'), '--file-operations-only',
                            '--operation=' + row['operation_id'], '--steps=12', '--budget=35'],
                           cwd=transfer.ROOT, env=self.h.env, timeout=120, check=True, capture_output=True)
        for name in names:
            self.assertEqual((self.h.downloads / 'output' / name / 'conflict.mkv').read_bytes(), b'new')
            self.assertEqual((self.h.downloads / 'output' / name / 'unique.mkv').read_bytes(), b'preserved')

    def chrome_session(self):
        if not OPTIONS.chrome:
            self.skipTest("set --chrome to a local Chrome executable")
        try:
            import websocket
        except ImportError:
            self.skipTest("install websocket-client in your test environment")
        profile = self.h.path / "chrome"
        profile.mkdir()
        process = subprocess.Popen(
            [OPTIONS.chrome, "--headless", "--no-first-run", "--disable-background-networking",
             "--disable-crash-reporter", "--no-proxy-server",
             "--remote-debugging-port=0", "--user-data-dir=" + str(profile), "about:blank"],
            stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
        )
        self.addCleanup(self.stop, process)
        port_file = profile / "DevToolsActivePort"
        def discovery_port():
            try:
                return port_file.read_text().splitlines()[0]
            except (OSError, IndexError):
                return None

        port = wait_for(discovery_port)
        targets = json.load(urllib.request.urlopen(f"http://127.0.0.1:{port}/json/list", timeout=5))
        target = next(item for item in targets if item["type"] == "page")
        ws = websocket.create_connection(target["webSocketDebuggerUrl"], timeout=75, suppress_origin=True)
        sequence = 0
        client_errors = []

        def command(method, args=None):
            nonlocal sequence
            sequence += 1
            ws.send(json.dumps({"id": sequence, "method": method, "params": args or {}}))
            while True:
                reply = json.loads(ws.recv())
                if reply.get('method') == 'Runtime.exceptionThrown':
                    client_errors.append(reply['params']['exceptionDetails']['text'])
                if reply.get("id") == sequence:
                    if "error" in reply:
                        raise AssertionError(reply["error"])
                    return reply["result"]

        def evaluate(expression, user_gesture=False):
            result = command("Runtime.evaluate", {"expression": expression, "returnByValue": True, "userGesture": user_gesture})
            if "exceptionDetails" in result:
                details = result["exceptionDetails"]
                raise AssertionError(details.get("exception", {}).get("description", details["text"]))
            return result.get("result", {}).get("value")

        def navigate(url):
            command("Page.navigate", {"url": url})

        def close_browser():
            try:
                ws.send(json.dumps({"id": sequence + 1, "method": "Browser.close"}))
                process.wait(15)
            except (OSError, subprocess.TimeoutExpired, websocket.WebSocketException):
                pass
            finally:
                ws.close()

        self.addCleanup(close_browser)
        command('Runtime.enable')
        return command, evaluate, navigate, client_errors

    def test_chrome_refresh_and_reopen(self):
        command, evaluate, navigate, client_errors = self.chrome_session()
        size = 5 * transfer.MIB
        expected = self.h.source(size)
        self.h.server.hold = transfer.MIB
        self.chrome_login(evaluate,navigate)
        # A non-JSON success response must fail closed while leaving the persisted job recoverable.
        evaluate("""
            window.filmbazInvalidResponses = 0;
            const originalFetch = window.fetch;
            window.fetch = (input, options) => {
                if (!window.filmbazInvalidResponses && String(input).startsWith('api.php?action=progress')) {
                    window.filmbazInvalidResponses++;
                    return Promise.resolve(new Response('invalid JSON', {status: 200}));
                }
                return originalFetch(input, options);
            };
        """)
        evaluate("document.querySelector('#url').value=" + json.dumps(self.h.origin + "/media.mkv") +
                 ";document.querySelector('#file_name').value='browser.mkv';document.querySelector('#downloadForm').requestSubmit()")
        wait_for(lambda: evaluate("window.filmbazInvalidResponses === 1"))
        wait_for(lambda: evaluate("document.querySelector('#errorMsg')?.textContent.includes('ارتباط با پنل')"))
        self.assertTrue(self.h.server.waiting.wait(90), (
            evaluate("({selected: document.querySelector('#jobSelect')?.value, error: document.querySelector('#errorMsg')?.textContent,"
                     " status: document.querySelector('#statusText')?.textContent, ready: document.readyState})"),
            self.h.server.requests,
        ))
        uid = wait_for(lambda: evaluate("document.querySelector('#jobSelect')?.value"))
        self.assertTrue(evaluate("!document.querySelector('#pauseBtn').hidden && !document.querySelector('#cancelBtn').hidden"))
        command("Page.reload")
        self.h.server.release.set()
        wait_for(lambda: evaluate("document.querySelector('#jobSelect')?.value") == uid)
        # Navigate away again while the browser is responsible for submitting new steps.
        navigate("about:blank")
        wait_for(lambda: evaluate("location.href === 'about:blank'"))
        navigate(self.url + "remote-downloader.php")
        wait_for(lambda: evaluate("document.querySelector('#jobSelect')?.value") == uid)
        wait_for(lambda: evaluate("Boolean(document.querySelector('.result-link'))"), seconds=180)
        self.assertEqual(transfer.digest(self.h.downloads / "browser.mkv"), expected)
        self.assertEqual(evaluate("document.querySelector('.result-link').getAttribute('href')"), "/dl/browser.mkv")

        # A timed-out status read must leave the last confirmed state and result link intact.
        evaluate("""
            window.filmbazReadTimeouts = 0;
            const realFetch = window.fetch;
            window.fetch = (input, options) => {
                if (!window.filmbazReadTimeouts && String(input).startsWith('api.php?action=progress')) {
                    window.filmbazReadTimeouts++;
                    return new Promise((resolve, reject) => {
                        options.signal.addEventListener('abort', () => reject(new DOMException('timeout', 'AbortError')), {once: true});
                    });
                }
                return realFetch(input, options);
            };
            document.querySelector('#refreshJobs').click();
        """)
        wait_for(lambda: evaluate("window.filmbazReadTimeouts === 1"))
        wait_for(lambda: evaluate("document.querySelector('#errorMsg')?.textContent.includes('ارتباط با پنل')"))
        self.assertTrue(evaluate("Boolean(document.querySelector('.result-link'))"))
        wait_for(lambda: evaluate("document.querySelector('#errorMsg')?.textContent === ''"))

        self.assertTrue(evaluate("Boolean(window.filmbazPeer = window.open(location.href))", user_gesture=True))
        wait_for(lambda: evaluate("window.filmbazPeer?.document.querySelector('#jobSelect')?.value") == uid)
        wait_for(lambda: evaluate("Boolean(window.filmbazPeer?.document.querySelector('.result-link'))"))
        evaluate("window.filmbazPeer.close(); fetch('api.php?action=jobs').then(r => r.json()).then(data => window.jobCount = data.jobs.length)")
        wait_for(lambda: evaluate("window.jobCount") == 1)

        # Submit repeated Resume clicks while the first real API request is pending.
        prepared = subprocess.check_output(
            [transfer.PHP, '-r', 'require "bootstrap.php"; $downloader = new Downloader(); '
             '$job = $downloader->create("rapid", $argv[1], "", "rapid.mkv", $argv[2]); '
             'echo json_encode([$job["status"], $downloader->step("rapid")["downloaded"]]);',
             self.h.origin + '/media.mkv', expected], cwd=transfer.ROOT, env=self.h.env, timeout=30,
        )
        self.assertEqual(json.loads(prepared), ["queued", transfer.MIB])
        session, _, csrf = self.signed_in()
        with self.request(session, "api.php?action=pause", {"uid": "rapid", "csrf": csrf}) as response:
            self.assertEqual(json.load(response)["status"], "ok")
        evaluate("document.querySelector('#refreshJobs').click()")
        wait_for(lambda: evaluate("Boolean(document.querySelector('#jobSelect option[value=rapid]'))"))
        evaluate("""
            window.filmbazResumeRequests = 0;
            const resumeFetch = window.fetch;
            window.fetch = async (input, options) => {
                const request = String(input);
                if (request.startsWith('api.php?action=resume')) {
                    window.filmbazResumeRequests++;
                    await new Promise(resolve => setTimeout(resolve, 400));
                }
                const response = await resumeFetch(input, options);
                if (request.startsWith('api.php?action=progress') && request.includes('uid=rapid')) {
                    const job = await response.clone().json();
                    if (job.status === 'paused') {
                        job.msg = '<audit-fixture>literal text</audit-fixture>';
                        return new Response(JSON.stringify(job), {status: response.status, headers: response.headers});
                    }
                }
                return response;
            };
            const select = document.querySelector('#jobSelect');
            select.value = 'rapid';
            select.dispatchEvent(new Event('change', {bubbles: true}));
        """)
        wait_for(lambda: evaluate("document.querySelector('#statusText').textContent.includes('<audit-fixture>')"))
        self.assertFalse(evaluate("Boolean(document.querySelector('#statusText audit-fixture'))"))
        evaluate("""
            const resumeButton = document.querySelector('#submitBtn');
            for (let click = 0; click < 10; click++) resumeButton.click();
        """)
        wait_for(lambda: evaluate("document.querySelector('.result-link')?.getAttribute('href') === '/dl/rapid.mkv'"), seconds=180)
        self.assertEqual(evaluate("window.filmbazResumeRequests"), 1)
        self.assertEqual(transfer.digest(self.h.downloads / "rapid.mkv"), expected)

        navigate(self.url + "optimizer.php")
        wait_for(lambda: evaluate("Boolean(document.querySelector('#benchmark-form')) && document.readyState === 'complete'"))
        self.assertEqual(evaluate("document.documentElement.dir"), "rtl")
        self.assertIn("INSUFFICIENT DATA", evaluate("document.body.textContent"))
        self.assertEqual(evaluate("document.querySelector('[name=traffic_mib]').max"), "32")
        evaluate("""
            document.querySelector('#mode').value = 'standard';
            document.querySelector('#mode').dispatchEvent(new Event('change', {bubbles: true}));
        """)
        self.assertTrue(evaluate("document.querySelector('#benchmark-form [name=confirmed]').required"))
        evaluate("""
            document.querySelector('#mode').value = 'quick';
            document.querySelector('#mode').dispatchEvent(new Event('change', {bubbles: true}));
            document.querySelector('[name=disk_mib]').value = '1';
            document.querySelector('#benchmark-form').requestSubmit();
        """)
        wait_for(lambda: evaluate("location.search === '?done=benchmark' && document.readyState === 'complete'"), seconds=45)
        self.assertIn("تکمیل شد", evaluate("document.querySelector('#benchmark-state').textContent"))
        command("Page.reload")
        wait_for(lambda: evaluate("document.readyState === 'complete' && document.querySelector('#benchmark-cancel')?.dataset.state === 'completed'"))

        navigate(self.url + "downloadFileManager/downloadFileManager.php")
        wait_for(lambda: evaluate("document.readyState === 'complete' && Boolean(document.querySelector('.copy-file-path'))"))
        evaluate("""
            window.copiedPath = '';
            Object.defineProperty(navigator, 'clipboard', {configurable: true,
                value: {writeText: async text => { window.copiedPath = text; }}});
            document.querySelector('.copy-file-path').click();
        """)
        wait_for(lambda: evaluate("document.querySelector('#clipboard-status').textContent === 'کپی شد.'"))
        self.assertTrue(evaluate("window.copiedPath.endsWith('.mkv')"))
        evaluate("""
            Object.defineProperty(navigator, 'clipboard', {configurable: true,
                value: {writeText: async () => { throw new Error('test denied'); }}});
            document.execCommand = () => false;
            document.querySelector('.copy-file-path').click();
        """)
        wait_for(lambda: evaluate("document.querySelector('#clipboard-status').textContent.includes('انجام نشد')"))
        self.assertEqual(evaluate("document.querySelector('.clipboard-input')"), None)
        evaluate("""
            document.querySelector('.rename-btn').click();
            document.querySelector('#new_name').value = 'bad/name.mkv';
            document.querySelector('#modal-form').requestSubmit();
        """)
        self.assertTrue(evaluate("Boolean(document.querySelector('#new_name').validationMessage)"))

        evaluate("document.querySelector('#modal-close').click()")
        wait_for(lambda: evaluate("Boolean(document.querySelector('#modal.hidden'))"))
        evaluate("document.querySelector('[data-command=mkdir]').click()")
        wait_for(lambda: evaluate("document.querySelector('#operation-dialog').open"))
        evaluate("document.querySelector('#advanced-form [name=new_name]').value='مقصد آزمایشی'; document.querySelector('#advanced-form').requestSubmit();")
        wait_for(lambda: evaluate("document.querySelector('#operation-status').textContent.includes('ایجاد شد')"))
        wait_for(lambda: evaluate("document.querySelector('#file-view').textContent.includes('مقصد آزمایشی')"))
        evaluate("document.querySelector('#operation-close').click(); document.querySelector('tr[data-path=\"rapid.mkv\"] .item-select').click();")
        self.assertIn('۱ انتخاب',evaluate("document.querySelector('#selection-status').textContent"))
        evaluate("document.querySelector('[data-command=stash]').click(); [...document.querySelectorAll('a.folder')].find(link => link.textContent.includes('مقصد آزمایشی')).click();")
        wait_for(lambda: evaluate("document.querySelector('#current-path')?.dataset.path === 'مقصد آزمایشی' && !document.querySelector('#paste-files').disabled"))
        evaluate("document.querySelector('#paste-files').click()")
        wait_for(lambda: evaluate("Boolean(document.querySelector('#operation-dialog[open] .fm-picker + button'))"))
        evaluate("document.querySelector('#operation-dialog .fm-picker + button').click()")
        wait_for(lambda: evaluate("Boolean(document.querySelector('#advanced-form .fm-picker > .fm-controls button:last-child'))"))
        evaluate("document.querySelector('#advanced-form .fm-picker > .fm-controls button:last-child').click(); document.querySelector('#advanced-form [name=run_mode]').value='direct'; document.querySelector('#advanced-form').requestSubmit();")
        wait_for(lambda: evaluate("document.querySelector('#operation-status').textContent.includes('تمام موارد انجام شدند')"))
        wait_for(lambda: evaluate("document.querySelector('#file-view').textContent.includes('rapid.mkv')"))
        self.assertTrue((self.h.downloads / 'مقصد آزمایشی' / 'rapid.mkv').is_file())
        evaluate("document.querySelector('#operation-close').click(); document.querySelector('.breadcrumbs a').click();")
        wait_for(lambda: evaluate("document.querySelector('#current-path').dataset.path === ''"))
        evaluate("document.querySelector('#clipboard-status').hidden = true;")

        for width, height in ((1440, 900),(1024, 768),(820,1180),(390,844),(844,390)):
            command('Emulation.setDeviceMetricsOverride', {'width':width,'height':height,'deviceScaleFactor':1,'mobile':width < 700})
            wait_for(lambda: evaluate(f'window.innerWidth === {width}'))
            self.assertTrue(evaluate('document.documentElement.scrollWidth <= window.innerWidth'))
            if OPTIONS.screenshots and width in (1440,390):
                capture = command('Page.captureScreenshot', {'format':'png'})['data']
                destination = Path(OPTIONS.screenshots) / ('fm2-desktop.png' if width == 1440 else 'fm2-mobile.png')
                destination.write_bytes(base64.b64decode(capture))
        self.assertEqual(client_errors, [])

    def chrome_login(self,evaluate,navigate):
        navigate(self.url + "login.php")
        wait_for(lambda: evaluate("Boolean(document.querySelector('.login-form'))"))
        if evaluate("document.documentElement.lang") != 'fa':
            evaluate("document.querySelector('.hff-preferences').open=true;document.querySelector('.locale-selector button[value=fa]').click()")
            wait_for(lambda: evaluate("document.documentElement.lang === 'fa' && Boolean(document.querySelector('.login-form'))"))
        evaluate("document.querySelector('#username').value='admin';document.querySelector('#password').value=" + json.dumps(self.password) +
                 ";document.querySelector('.login-form').requestSubmit()")
        wait_for(lambda: evaluate("document.readyState === 'complete' && Boolean(document.querySelector('#hff-main'))"))
        navigate(self.url + "remote-downloader.php")
        wait_for(lambda: evaluate("document.readyState === 'complete' && Boolean(document.querySelector('#downloadForm'))"))

    def test_chrome_operations_layout_and_worker(self):
        command, evaluate, navigate, client_errors = self.chrome_session()
        self.chrome_login(evaluate,navigate)
        (self.h.downloads / 'fixture.mkv').write_bytes(b'desktop and mobile fixture')
        (self.h.downloads / 'مقصد آزمایشی').mkdir()
        navigate(self.url + 'downloadFileManager/downloadFileManager.php')
        wait_for(lambda: evaluate("document.readyState === 'complete' && Boolean(document.querySelector('tr[data-path=\"fixture.mkv\"] .item-select'))"))
        evaluate("document.querySelector('tr[data-path=\"fixture.mkv\"] .item-select').click(); document.querySelector('[data-command=stash]').click(); [...document.querySelectorAll('a.folder')].find(link => link.textContent.includes('مقصد آزمایشی')).click();")
        wait_for(lambda: evaluate("document.querySelector('#current-path').dataset.path === 'مقصد آزمایشی'"))
        evaluate("document.querySelector('#paste-files').click(); document.querySelector('#advanced-form').requestSubmit();")
        wait_for(lambda: evaluate("document.querySelector('#operation-status').textContent.includes('تمام موارد در صف ثبت شدند')"))
        operations_url = wait_for(lambda: evaluate("document.querySelector('#operation-dialog a[href*=\"operations.php?job=\"]')?.href"))
        navigate(operations_url)
        wait_for(lambda: evaluate("document.readyState === 'complete' && Boolean(document.querySelector('[data-queue-id]'))"))
        self.assertEqual(evaluate('document.documentElement.dir'), 'rtl')
        for width, height in ((1440, 900), (390, 844)):
            command('Emulation.setDeviceMetricsOverride', {'width':width,'height':height,'deviceScaleFactor':1,'mobile':width < 700})
            wait_for(lambda: evaluate(f'window.innerWidth === {width}'))
            self.assertTrue(evaluate('document.documentElement.scrollWidth <= window.innerWidth'))
            if OPTIONS.screenshots:
                capture = command('Page.captureScreenshot', {'format':'png'})['data']
                name = 'fm3-operations-desktop.png' if width == 1440 else 'fm3-operations-mobile.png'
                (Path(OPTIONS.screenshots) / name).write_bytes(base64.b64decode(capture))
        for _ in range(10):
            if evaluate("document.querySelector('[data-queue-id]').dataset.state") == 'completed':
                break
            previous = evaluate('performance.timeOrigin')
            evaluate("document.querySelector('[data-queue-id] button[value=step]').click()")
            wait_for(lambda: evaluate(f"performance.timeOrigin !== {previous} && document.readyState === 'complete' && Boolean(document.querySelector('[data-queue-id]'))"))
        wait_for(lambda: evaluate("document.querySelector('[data-queue-id]').dataset.state === 'completed'"))
        navigate(self.url + 'downloadFileManager/downloadFileManager.php?path=' + urllib.parse.quote('مقصد آزمایشی'))
        wait_for(lambda: evaluate("document.readyState === 'complete' && document.querySelector('#current-path')?.dataset.path === 'مقصد آزمایشی' && Boolean(document.querySelector('#file-view .item-select'))"))
        self.assertEqual((self.h.downloads / 'مقصد آزمایشی' / 'fixture.mkv').read_bytes(), b'desktop and mobile fixture')
        evaluate("document.querySelector('#file-view .item-select').click(); document.querySelector('[data-command=delete]').click();")
        wait_for(lambda: evaluate("Boolean(document.querySelector('#operation-dialog[open] #operation-confirm:not(:disabled)'))"))
        evaluate("document.querySelector('#advanced-form').requestSubmit()")
        wait_for(lambda: evaluate("document.querySelector('#operation-status')?.textContent.includes('تمام موارد در صف ثبت شدند')"))
        trash_job = wait_for(lambda: evaluate("document.querySelector('#operation-dialog a[href*=\"operations.php?job=\"]')?.href"))
        navigate(trash_job)
        wait_for(lambda: evaluate("document.readyState === 'complete' && Boolean(document.querySelector('[data-queue-id] button[value=step]'))"))
        for _ in range(10):
            if evaluate("document.querySelector('[data-queue-id]').dataset.state") == 'completed':
                break
            previous = evaluate('performance.timeOrigin')
            self.assertTrue(evaluate("Boolean(document.querySelector('[data-queue-id] button[value=step]'))"))
            evaluate("document.querySelector('[data-queue-id] button[value=step]').click()")
            wait_for(lambda: evaluate(f"performance.timeOrigin !== {previous} && document.readyState === 'complete' && Boolean(document.querySelector('[data-queue-id]'))"))
        wait_for(lambda: evaluate("document.querySelector('[data-queue-id]')?.dataset.state === 'completed'"))
        navigate(self.url + 'downloadFileManager/operations.php?tab=trash')
        wait_for(lambda: evaluate("document.readyState === 'complete' && document.body?.innerText.includes('fixture.mkv')"))
        self.assertFalse((self.h.downloads / 'مقصد آزمایشی' / 'fixture.mkv').exists())
        for width, height in ((1440, 900), (390, 844)):
            command('Emulation.setDeviceMetricsOverride', {'width':width,'height':height,'deviceScaleFactor':1,'mobile':width < 700})
            wait_for(lambda: evaluate(f'window.innerWidth === {width}'))
            self.assertTrue(evaluate('document.documentElement.scrollWidth <= window.innerWidth'))
            if OPTIONS.screenshots:
                capture = command('Page.captureScreenshot', {'format':'png'})['data']
                name = 'fm3-trash-desktop.png' if width == 1440 else 'fm3-trash-mobile.png'
                (Path(OPTIONS.screenshots) / name).write_bytes(base64.b64decode(capture))
        self.assertEqual(client_errors, [])


if __name__ == "__main__":
    parser = argparse.ArgumentParser()
    parser.add_argument("--scratch", default=tempfile.gettempdir())
    parser.add_argument("--chrome", default=os.environ.get("TEST_CHROME") or shutil.which("google-chrome"))
    parser.add_argument("--runtime-root", help="extracted runtime to serve instead of the workspace")
    parser.add_argument("--screenshots", help="existing output directory for File Manager desktop and mobile captures")
    OPTIONS, remaining = parser.parse_known_args()
    transfer.OPTIONS = OPTIONS
    if OPTIONS.runtime_root:
        transfer.ROOT = Path(OPTIONS.runtime_root).resolve(strict=True)
    unittest.main(argv=[__file__, *remaining], verbosity=2)
