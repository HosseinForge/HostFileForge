import argparse
import hashlib
import http.server
import json
import os
from pathlib import Path
import re
import shutil
import socket
import ssl
import subprocess
import tempfile
import threading
import time
import unittest
import urllib.parse

MIB = 1024 * 1024
GIB = 1024 * MIB
ROOT = Path(__file__).resolve().parents[1]
PHP = os.environ.get("TEST_PHP", "php")
OPTIONS = None


class Fixture(http.server.BaseHTTPRequestHandler):
    protocol_version = "HTTP/1.1"

    def setup(self):
        super().setup()
        with self.server.guard:
            self.server.connections += 1

    def log_message(self, *_):
        pass

    def handle(self):
        try:
            super().handle()
        except (BrokenPipeError, ConnectionResetError, ConnectionAbortedError):
            pass

    def reply(self, status, headers=()):
        self.send_response(status)
        for key, value in headers:
            self.send_header(key, str(value))
        self.end_headers()

    def do_HEAD(self):
        with self.server.guard:
            self.server.head_count += 1
        if self.path == '/filename-head':
            self.reply(200, [('Content-Disposition', 'attachment; filename="from-head.mkv"'), ('Content-Length', 0)])
        elif self.path in ("/redirect", "/relay"):
            self.reply(302, [("Location", "/relay" if self.path == "/redirect" else "media.mkv"), ("Content-Length", 0)])
        elif self.path == "/legacy":
            self.reply(200, [("Content-Type", "application/octet-stream"), ("Content-Length", self.server.source.stat().st_size)])
        else:
            self.reply(405, [("Content-Length", 0)])

    def do_GET(self):
        route = urllib.parse.urlsplit(self.path).path
        server = self.server
        if route == '/filename-header-only':
            with server.guard:
                server.get_count += 1
                server.range_count += int(self.headers.get('Range') == 'bytes=0-0')
            self.reply(206, [('Content-Disposition', 'attachment; filename="synthetic-video.mkv"'),
                             ('Content-Range', 'bytes 0-0/1024'), ('Content-Length', 1)])
            try:
                self.wfile.write(b'x')
                with server.guard:
                    server.bytes_sent += 1
            except (BrokenPipeError, OSError):
                pass
            return
        if route == '/safe-name.mkv':
            with server.guard:
                server.get_count += 1
            self.reply(200, [('Content-Disposition', 'attachment; filename="malicious.php"'),
                             ('Content-Length', 0)])
            return
        with server.guard:
            server.get_count += 1
            server.range_count += int(self.headers.get("Range") is not None)
        if route == "/signed.mkv":
            requested = urllib.parse.parse_qs(urllib.parse.urlsplit(self.path).query).get("signature", [""])[0]
            if requested in server.expired_signatures:
                self.reply(403, [("Content-Length", 0)])
                return
            if server.signed_alias:
                self.reply(302, [("Location", "/media.mkv"), ("Content-Length", 0)])
                return
        if route == "/signature-relay":
            if server.relay_expired:
                self.reply(403, [("Content-Length", 0)])
            else:
                self.reply(302, [("Location", "/media.mkv"), ("Content-Length", 0)])
            return
        if route in ("/redirect", "/relay", "/replacement"):
            target = "/relay" if route == "/redirect" else "media.mkv"
            self.reply(302, [("Location", target), ("Content-Length", 200), ("ETag", '"redirect"')])
            self.close_connection = True
            return
        if route == "/protected-redirect":
            self.reply(302, [("Location", "http://127.0.0.1:80/"), ("Content-Length", 0)])
            return
        if route.startswith("/status-"):
            status = int(route.split("-")[1])
            self.reply(status, [("Content-Length", 0), ("Retry-After", 2)])
            return
        if route in ("/html", "/json", "/masked-html"):
            data = b'<!DOCTYPE html><title>Error</title>' if route != "/json" else b'{"error":"unavailable"}'
            mime = {"/html": "text/html", "/json": "application/json", "/masked-html": "application/octet-stream"}[route]
            self.reply(200, [("Content-Type", mime), ("Content-Length", len(data))])
            self.wfile.write(data)
            return
        if route in ("/chunked", "/unframed"):
            data = b"bounded binary sample"
            headers = [("Transfer-Encoding", "chunked")] if route == "/chunked" else [("Connection", "close")]
            self.reply(200, headers)
            self.wfile.write(b"%x\r\n" % len(data) + data + b"\r\n0\r\n\r\n" if route == "/chunked" else data)
            self.close_connection = route == "/unframed"
            return
        if route == "/broken-chunk":
            self.reply(200, [("Transfer-Encoding", "chunked")])
            self.wfile.write(b"9\r\nshort")
            self.close_connection = True
            return
        size = server.source.stat().st_size
        request = self.headers.get("Range")
        status = 200
        start, end = 0, size - 1
        etag = server.etag
        headers = [("Last-Modified", server.modified)] if route == "/date" else [("ETag", etag)]
        if request and not (server.ignore_range or route == "/whole") and route != "/without-identity":
            match = re.fullmatch(r"bytes=(\d+)-(\d*)", request)
            if match is None:
                self.reply(400, [("Content-Length", 0)])
                return
            start = int(match[1])
            end = min(int(match[2]), size - 1) if match[2] else size - 1
            if server.stop_at and start < server.stop_at:
                end = min(end, server.stop_at - 1)
            if start >= size:
                self.reply(416, headers + [("Content-Range", f"bytes */{size}"), ("Content-Length", 0)])
                return
            status = 206
            content_range = f"bytes {start}-{end}/{size}"
            if server.invalid_range == "offset":
                content_range = f"bytes {start + 1}-{end}/{size}"
            if server.invalid_range == "total":
                content_range = f"bytes {start}-{end}/{end}"
            headers.append(("Content-Range", content_range))
        server.requests.append((start, end, self.headers.get("If-Range")))
        if route in ("/without-identity", "/ranges-no-identity"):
            headers = [(key, value) for key, value in headers if key != "ETag"]
        incomplete_framing = route == "/range-unclosed" and start == 0
        framing = ("Transfer-Encoding", "chunked") if incomplete_framing else ("Content-Length", end - start + 1)
        self.reply(status, headers + [("Content-Type", "application/octet-stream"), framing])
        if server.first_body_delay:
            time.sleep(server.first_body_delay)
        if server.hold and start >= server.hold:
            server.waiting.set()
            server.release.wait(90)
        with server.guard:
            cuts = server.route_cuts.get(route, server.cuts)
            cut = next((point for point in sorted(cuts) if start <= point <= end), end + 1)
        try:
            with server.source.open("rb") as source:
                source.seek(start)
                current = start
                while current < cut:
                    data = source.read(min(MIB, cut - current))
                    if not data:
                        self.close_connection = True
                        return
                    changed_at = server.changed_at
                    if changed_at is not None and current <= changed_at < current + len(data):
                        index = changed_at - current
                        data = data[:index] + bytes([data[index] ^ 1]) + data[index + 1:]
                    self.wfile.write(b"%x\r\n" % len(data) + data + b"\r\n" if incomplete_framing else data)
                    current += len(data)
                    with server.guard:
                        server.bytes_sent += len(data)
                    if server.throttle:
                        time.sleep(server.throttle)
                if cut < end + 1 or incomplete_framing:
                    with server.guard:
                        cuts.discard(cut)
                        if cut < end + 1:
                            server.last_cut_at = time.perf_counter()
                    self.connection.shutdown(socket.SHUT_WR)
                    self.close_connection = True
        except (BrokenPipeError, OSError):
            self.close_connection = True


class FixtureServer(http.server.ThreadingHTTPServer):
    request_queue_size = 32


class Harness:
    def __init__(self):
        base = Path(os.environ.get('HFF_TEST_SCRATCH', OPTIONS.scratch)).resolve(strict=True)
        self.temp = tempfile.TemporaryDirectory(prefix="filmbaz-test-", dir=base)
        self.path = Path(self.temp.name).resolve()
        if self.path.parent != base:
            raise RuntimeError("Unexpected test storage location")
        if getattr(OPTIONS, "ntfs_compression", False):
            if os.name != "nt":
                raise RuntimeError("--ntfs-compression requires Windows")
            subprocess.run(
                ["compact.exe", "/C", "/Q", str(self.path)],
                capture_output=True, check=True, timeout=90,
            )
        self.server = FixtureServer(("127.0.0.1", 0), Fixture)
        # Wait for interrupted request handlers to close source files before NTFS cleanup.
        self.server.daemon_threads = False
        self.server.source = self.path / "source.bin"
        self.server.etag = '"fixture-v1"'
        self.server.modified = "Mon, 01 Jan 2024 00:00:00 GMT"
        self.server.cuts = set()
        self.server.last_cut_at = None
        self.server.route_cuts = {}
        self.server.requests = []
        self.server.bytes_sent = 0
        self.server.guard = threading.Lock()
        self.server.connections = 0
        self.server.head_count = 0
        self.server.get_count = 0
        self.server.range_count = 0
        self.server.expired_signatures = set()
        self.server.signed_alias = False
        self.server.relay_expired = False
        self.server.changed_at = None
        self.server.throttle = 0
        self.server.first_body_delay = 0
        self.server.ignore_range = False
        self.server.invalid_range = None
        self.server.hold = 0
        self.server.stop_at = 0
        self.server.waiting = threading.Event()
        self.server.release = threading.Event()
        threading.Thread(target=self.server.serve_forever, daemon=True).start()
        self.origin = f"http://127.0.0.1:{self.server.server_port}"
        self.downloads, self.state = self.path / "dl", self.path / "state"
        self.env = {name: value for name, value in os.environ.items()
                    if not name.upper().startswith(('FILMBAZ_', 'HOSTFILEFORGE_'))}
        self.env["FILMBAZ_CONFIG"] = str(self.path / "config.php")
        self.config = {
            "download_dir": str(self.downloads).replace("\\", "/"),
            "state_dir": str(self.state).replace("\\", "/"),
            "legacy_meta_dir": None,
            "private_origins": [self.origin],
            "require_https": False, "slice_seconds": 18, "stall_seconds": 3,
            "chunk_bytes": 100 * MIB, "checkpoint_bytes": MIB, "reserve_bytes": 0,
            "retry_base_seconds": 0, "retry_max_seconds": 0,
        }
        self.configure()

    def configure(self, **changes):
        self.config.update(changes)
        raw = json.dumps(self.config, separators=(",", ":"))
        raw = raw.replace("\\", "\\\\").replace("'", "\\'")
        Path(self.env["FILMBAZ_CONFIG"]).write_text("<?php return json_decode('" + raw + "', true);", encoding="utf-8")

    def source(self, size):
        digest = hashlib.sha256()
        with self.server.source.open("wb") as target:
            for block in range((size + MIB - 1) // MIB):
                length = min(MIB, size - block * MIB)
                seed = block.to_bytes(8, "little")
                if getattr(OPTIONS, "ntfs_compression", False):
                    # NTFS storage compression only; the HTTP body still sends every raw byte.
                    pattern = hashlib.shake_128(seed).digest(64)
                    data = (pattern * ((length + 63) // 64))[:length]
                else:
                    data = hashlib.shake_128(seed).digest(length)
                digest.update(data)
                target.write(data)
        return digest.hexdigest()

    def args(self, *args):
        return [PHP, "-d", "memory_limit=32M", "-d", "max_execution_time=0", str(ROOT / "tests" / "drive.php"), *args]

    def call(self, *args):
        result = subprocess.run(self.args(*args), capture_output=True, env=self.env, cwd=ROOT, timeout=600, check=True)
        if result.stderr:
            raise AssertionError(result.stderr.decode("utf-8", "replace"))
        return json.loads(result.stdout)

    def start(self, uid, route="/media.mkv", digest=""):
        return self.call("create", uid, self.origin + route, digest)

    def finish(self, uid):
        result = self.call("status", uid)
        for _ in range(150):
            if result["status"] not in {"queued", "interrupted", "retrying"}:
                return result
            if result["next_attempt_at"] > time.time():
                time.sleep(result["next_attempt_at"] - time.time() + 0.02)
            result = self.call("step", uid)
        raise AssertionError("job did not terminate")

    def close(self):
        self.server.release.set()
        self.server.shutdown()
        self.server.server_close()
        self.temp.cleanup()


def digest(path):
    sha = hashlib.sha256()
    with path.open("rb") as stream:
        for data in iter(lambda: stream.read(MIB), b""):
            sha.update(data)
    return sha.hexdigest()


def sparse_file(path, size, tail=b""):
    with path.open("wb") as stream:
        if os.name == "nt":
            import ctypes
            from ctypes import wintypes
            import msvcrt

            control = ctypes.WinDLL("kernel32", use_last_error=True).DeviceIoControl
            control.argtypes = [wintypes.HANDLE, wintypes.DWORD, wintypes.LPVOID, wintypes.DWORD,
                                wintypes.LPVOID, wintypes.DWORD, ctypes.POINTER(wintypes.DWORD), wintypes.LPVOID]
            control.restype = wintypes.BOOL
            returned = wintypes.DWORD()
            if not control(msvcrt.get_osfhandle(stream.fileno()), 0x900C4, None, 0, None, 0, ctypes.byref(returned), None):
                raise OSError(ctypes.get_last_error(), "filesystem cannot create a sparse fixture")
            stream.seek(size - 1)
            stream.write(b"\0")
        else:
            stream.truncate(size)
        if tail:
            stream.seek(size - len(tail))
            stream.write(tail)


class TransferTest(unittest.TestCase):
    def setUp(self):
        self.h = Harness()
        self.addCleanup(self.h.close)
        self.s = self.h.server

    def verify(self, uid, expected, size):
        result = self.h.finish(uid)
        self.assertEqual(result["status"], "completed", result)
        self.assertEqual(result["downloaded"], size)
        self.assertEqual((self.h.downloads / f"{uid}.mkv").stat().st_size, size)
        self.assertEqual(digest(self.h.downloads / f"{uid}.mkv"), expected)
        self.assertFalse((self.h.downloads / f"{uid}.mkv.part").exists())

    def test_filename_from_get_headers_when_head_rejected(self):
        result = self.h.call('filename', '-', self.h.origin + '/filename-header-only')
        self.assertEqual(result['filename'], 'synthetic-video.mkv')
        self.assertEqual(self.s.head_count, 1)
        self.assertEqual(self.s.get_count, 1)
        self.assertEqual(self.s.range_count, 1)
        self.assertLessEqual(self.s.bytes_sent, 1)

    def test_filename_from_head_without_get(self):
        result = self.h.call('filename', '-', self.h.origin + '/filename-head')
        self.assertEqual(result['filename'], 'from-head.mkv')
        self.assertEqual(self.s.get_count, 0)

    def test_filename_fallback_and_ambiguous_path(self):
        self.h.source(1024)
        self.assertEqual(self.h.call('filename', '-', self.h.origin + '/sample.mkv')['filename'], 'sample.mkv')
        self.assertEqual(self.h.call('filename', '-', self.h.origin + '/123456')['filename'], '')

    def test_filename_rejects_unsafe_header_and_uses_safe_url(self):
        result = self.h.call('filename', '-', self.h.origin + '/safe-name.mkv')
        self.assertEqual(result['filename'], 'safe-name.mkv')

    def test_filename_keeps_private_destination_and_redirect_blocked(self):
        for source in ('http://127.0.0.1/secret.mkv', self.h.origin + '/protected-redirect'):
            with self.subTest(source=source):
                result = self.h.call('filename', '-', source)
                self.assertEqual(result['error'], 'blocked_destination')

    def test_disconnect_matrix(self):
        size = 10 * MIB
        self.h.configure(connect_seconds=30, stall_seconds=60, slice_seconds=180)
        expected = self.h.source(size)
        for percent in (10, 50, 75, 99):
            with self.subTest(percent=percent):
                uid = f"cut{percent}"
                offset = size * percent // 100
                self.s.cuts = {offset}
                self.assertEqual(self.h.start(uid, digest=expected)["status"], "queued")
                result = self.h.call("step", uid)
                self.assertEqual((result["status"], result["downloaded"]), ("retrying", offset))
                self.assertEqual((self.h.downloads / f"{uid}.mkv.part").stat().st_size, offset)
                self.assertFalse((self.h.downloads / f"{uid}.mkv").exists())
                next_request = len(self.s.requests)
                self.verify(uid, expected, size)
                self.assertEqual(self.s.requests[next_request][0::2], (offset, '"fixture-v1"'))

    def test_head_redirect_and_ignored_range(self):
        size = 3 * MIB
        expected = self.h.source(size)
        self.assertEqual(self.h.call("filename", "-", self.h.origin + "/redirect")["filename"], "media.mkv")
        self.h.start("file", "/redirect")
        self.s.cuts = {MIB}
        self.assertEqual(self.h.call("step", "file")["downloaded"], MIB)
        self.s.ignore_range = True
        self.assertEqual(self.h.call("step", "file")["reason"], "range_ignored")
        self.assertEqual((self.h.downloads / "file.mkv.part").stat().st_size, MIB)
        self.s.ignore_range = False
        self.h.call("resume", "file", self.h.origin + "/replacement")
        self.verify("file", expected, size)
        self.h.start("whole", "/whole")
        self.verify("whole", expected, size)
        self.h.start("unvalidated", "/without-identity")
        self.verify("unvalidated", expected, size)

    def test_wrong_range_and_changed_identity(self):
        size = 4 * MIB
        expected = self.h.source(size)
        self.h.start("file")
        self.s.cuts = {MIB}
        self.h.call("step", "file")
        part = self.h.downloads / "file.mkv.part"
        original = digest(part)
        for bad in ("offset", "total"):
            self.s.invalid_range = bad
            self.h.call("resume", "file")
            self.assertEqual(self.h.call("step", "file")["reason"], "invalid_range")
            self.assertEqual(digest(part), original)
        self.s.invalid_range = None
        self.s.etag = '"fixture-v2"'
        self.h.call("resume", "file")
        self.assertEqual(self.h.call("step", "file")["reason"], "source_changed")
        self.assertEqual(digest(part), original)
        self.s.etag = '"fixture-v1"'
        self.h.call("resume", "file")
        self.verify("file", expected, size)

    def test_status_and_content(self):
        for code in (403, 404, 429, 500, 502, 503, 504):
            with self.subTest(code=code):
                uid = f"http{code}"
                self.h.start(uid, f"/status-{code}")
                before = int(time.time())
                result = self.h.call("step", uid)
                self.assertEqual(result["status"], "retrying" if code >= 429 else "paused")
                if code >= 429:
                    self.assertGreaterEqual(result["next_attempt_at"], before + 2)
        for route in ("html", "json", "masked-html", "unframed"):
            self.h.start(route, "/" + route)
            result = self.h.call("step", route)
            self.assertEqual(result["status"], "paused", result)
            self.assertFalse((self.h.downloads / f"{route}.mkv").exists())
            self.assertEqual(result["downloaded"], 0)
        self.h.start("chunked", "/chunked")
        self.verify("chunked", hashlib.sha256(b"bounded binary sample").hexdigest(), 21)
        self.h.start("truncated", "/broken-chunk")
        self.assertEqual(self.h.call("step", "truncated")["status"], "retrying")

    def test_last_modified_changed(self):
        self.h.source(3 * MIB)
        self.h.start("date", "/date")
        self.s.cuts = {MIB}
        self.assertEqual(self.h.call("step", "date")["downloaded"], MIB)
        self.s.modified = "Tue, 02 Jan 2024 00:00:00 GMT"
        self.assertEqual(self.h.call("step", "date")["reason"], "source_changed")

    def test_exact_416_and_retry_publication(self):
        size = 2 * MIB
        expected = self.h.source(size)
        self.h.start("range", "/range-unclosed", expected)
        step = self.h.call("step", "range")
        self.assertEqual((step["status"], step["downloaded"]), ("retrying", size))
        self.verify("range", expected, size)
        self.h.configure(stall_seconds=30, slice_seconds=40)
        self.s.hold = MIB
        self.h.configure(chunk_bytes=MIB)
        self.h.start("publish", digest=expected)
        self.h.call("step", "publish")
        with subprocess.Popen(self.h.args("step", "publish"), env=self.h.env, stdout=subprocess.PIPE) as proc:
            self.assertTrue(self.s.waiting.wait(10))
            final = self.h.downloads / "publish.mkv"
            final.write_bytes(b"existing fixture")
            self.s.release.set()
            out, _ = proc.communicate(timeout=30)
        result = json.loads(out)
        if result["status"] == "queued":
            result = self.h.finish("publish")
        self.assertEqual(result["status"], "paused")
        self.assertEqual(final.read_bytes(), b"existing fixture")
        self.assertEqual((self.h.downloads / "publish.mkv.part").stat().st_size, size)
        final.unlink()
        requests = len(self.s.requests)
        self.h.call("resume", "publish")
        self.verify("publish", expected, size)
        self.assertEqual(len(self.s.requests), requests)

    def test_legacy_partial_preserved_and_complete_adoption(self):
        size = 2 * MIB
        expected = self.h.source(size)
        self.h.downloads.mkdir()
        path = self.h.downloads / "legacy.mkv.part"
        path.write_bytes(b"legacy partial")
        self.assertEqual(self.h.start("legacy")["error"], "legacy_partial")
        self.assertEqual(path.read_bytes(), b"legacy partial")
        shutil.copyfile(self.s.source, path)
        legacy = self.h.path / "legacy"
        legacy.mkdir()
        (legacy / "meta_legacy.json").write_text(json.dumps({
            "url": self.h.origin + "/media.mkv", "save_dir": "", "file_name": "legacy.mkv"
        }), encoding="utf-8")
        self.h.configure(legacy_meta_dir=str(legacy))
        result = subprocess.run(
            [PHP, str(ROOT / "worker.php"), "--adopt-uid=legacy", "--sha256=" + expected],
            cwd=ROOT, env=self.h.env, capture_output=True, timeout=30, check=True,
        )
        self.assertEqual(json.loads(result.stdout)["status"], "completed")
        self.verify("legacy", expected, size)
        self.assertFalse(self.s.requests)

    def test_concurrent_writer_cancel_and_restart(self):
        size = 5 * MIB
        expected = self.h.source(size)
        self.h.configure(chunk_bytes=MIB, stall_seconds=30, slice_seconds=40)
        self.h.start("worker")
        self.assertEqual(self.h.call("step", "worker")["downloaded"], MIB)
        self.s.hold = MIB
        with subprocess.Popen(self.h.args("step", "worker"), env=self.h.env, stdout=subprocess.PIPE) as proc:
            try:
                self.assertTrue(self.s.waiting.wait(5))
                self.assertTrue(self.h.call("status", "worker")["worker_active"])
                for action in ("step", "delete_partial", "cleanup", "resume"):
                    response = self.h.call(action, "worker")
                    self.assertEqual(response.get("error"), "busy", (action, response))
                self.assertIn(self.h.call("create_named", "other", self.h.origin + "/media.mkv", "", "worker.mkv")["error"],
                              ("busy", "destination_busy"))
                self.h.start("independent")
                self.assertEqual(self.h.call("step", "independent")["downloaded"], MIB)
            finally:
                proc.kill()
                proc.communicate(timeout=10)
        self.assertEqual(self.h.call("status", "worker")["status"], "interrupted")
        self.assertTrue((self.h.downloads / "worker.mkv.part").is_file())
        self.s.hold = 0
        self.s.release.set()
        self.verify("worker", expected, size)
        self.assertEqual(self.s.requests[-4][0], MIB)

    def test_cancel_during_stall_and_retry(self):
        self.h.configure(chunk_bytes=MIB)
        self.h.source(5 * MIB)
        self.h.start("file")
        self.h.call("step", "file")
        self.s.hold = MIB
        with subprocess.Popen(self.h.args("step", "file"), env=self.h.env, stdout=subprocess.PIPE) as proc:
            self.assertTrue(self.s.waiting.wait(5))
            self.assertEqual(self.h.call("cancel", "file")["status"], "ok")
            out, _ = proc.communicate(timeout=10)
            self.assertEqual(json.loads(out)["status"], "cancelled")
        self.h.call("resume", "file")
        stalled = self.h.call("step", "file")
        self.assertEqual((stalled["status"], stalled["reason"]), ("retrying", "stall"), stalled)
        self.assertEqual(self.h.call("cancel", "file")["status"], "ok")
        self.assertEqual(self.h.call("step", "file")["status"], "cancelled")
        self.assertEqual(self.h.call("delete_partial", "file")["status"], "deleted_partial")

    def test_storage_and_metadata(self):
        self.h.source(2 * MIB)
        self.h.configure(reserve_bytes=10 ** 14)
        self.h.start("space")
        self.assertEqual(self.h.call("step", "space")["reason"], "storage_space")
        self.assertEqual(self.h.call("cleanup", "space")["status"], "ok")
        self.h.configure(reserve_bytes=0)
        self.h.start("invalidhash", digest="0" * 64)
        self.assertEqual(self.h.call("step", "invalidhash")["reason"], "checksum")
        self.assertFalse((self.h.downloads / "invalidhash.mkv").exists())
        self.assertTrue((self.h.downloads / "invalidhash.mkv.part").is_file())
        self.h.start("metadata")
        (self.h.state / "job-metadata.json").write_text("{", encoding="utf-8")
        self.assertEqual(self.h.call("status", "metadata")["error"], "metadata")
        self.assertEqual(self.h.call("list")["unreadable_jobs"], 1)

    def test_injected_storage_failures(self):
        self.h.configure(stall_seconds=60, slice_seconds=180)
        size = 2 * MIB
        expected = self.h.source(size)
        reasons = {
            "permission": "storage_open", "write": "storage_write", "flush": "storage_flush",
            "metadata": "metadata", "publish": "publish",
        }
        for mode, reason in reasons.items():
            with self.subTest(fault=mode):
                self.h.start(mode, digest=expected)
                result = subprocess.run(
                    [PHP, str(ROOT / "tests" / "fault-drive.php"), mode, mode],
                    cwd=ROOT, env=self.h.env, capture_output=True, timeout=30, check=True,
                )
                snapshot = json.loads(result.stdout)
                self.assertEqual((snapshot["status"], snapshot["reason"]), ("paused", reason), snapshot)
                if mode == "write":
                    self.assertEqual(snapshot["downloaded"], 128)
                if mode == "flush":
                    self.assertEqual(snapshot["downloaded"], 0)
                requests = len(self.s.requests)
                self.h.call("resume", mode)
                self.verify(mode, expected, size)
                if mode == "publish":
                    self.assertEqual(len(self.s.requests), requests)

    def test_large_offset_arithmetic(self):
        values = [2 * GIB, 4 * GIB, 10 * GIB, 20 * GIB, 50 * GIB]
        code = 'require "lib/functions.php"; echo json_encode(array_map("parse_bytes", array_slice($argv, 1)));'
        result = subprocess.check_output(
            [PHP, "-r", code, *(str(value) for value in values), "9223372036854775808"], cwd=ROOT
        )
        self.assertEqual(json.loads(result), [*values, None])

    def test_sparse_resume_beyond_2_and_4_gib(self):
        if not OPTIONS.sparse:
            self.skipTest("run with --sparse for filesystem offsets")
        self.h.configure(stall_seconds=90, slice_seconds=180)
        tail = hashlib.shake_128(b"verified offset fixture").digest(MIB)
        for offset in (2 * GIB + MIB, 4 * GIB + MIB):
            with self.subTest(offset=offset):
                uid = f"sparse{offset}"
                total = offset + len(tail)
                sparse_file(self.s.source, total, tail)
                self.h.start(uid)
                partial = self.h.downloads / f"{uid}.mkv.part"
                sparse_file(partial, offset)
                metadata = self.h.state / f"job-{uid}.json"
                job = json.loads(metadata.read_text(encoding="utf-8"))
                job.update(downloaded=offset, total=total, identity={
                    "resource": hashlib.sha256(job["url"].encode()).hexdigest(),
                    "kind": "etag", "validator": self.s.etag,
                })
                metadata.write_text(json.dumps(job), encoding="utf-8")
                if offset > 4 * GIB:
                    self.s.hold = offset
                    with subprocess.Popen(self.h.args("step", uid), env=self.h.env, stdout=subprocess.PIPE) as proc:
                        try:
                            self.assertTrue(self.s.waiting.wait(90))
                        finally:
                            proc.kill()
                            proc.communicate(timeout=30)
                    self.assertEqual(self.h.call("status", uid)["status"], "interrupted")
                    self.assertEqual(partial.stat().st_size, offset)
                    self.s.hold = 0
                    self.s.release.set()
                result = self.h.finish(uid)
                self.assertEqual((result["status"], result["downloaded"]), ("completed", total))
                self.assertEqual(self.s.requests[-1][0], offset)
                final = self.h.downloads / f"{uid}.mkv"
                self.assertEqual(final.stat().st_size, total)
                with final.open("rb") as stream:
                    stream.seek(offset)
                    self.assertEqual(stream.read(), tail)
                print(f"sparse resume verified at offset {offset}, with {len(tail)} new bytes", flush=True)

    def test_digest_restarts_without_another_request(self):
        size = 3 * MIB
        expected = self.h.source(size)
        self.h.configure(chunk_bytes=MIB, slice_seconds=90, stall_seconds=45)
        self.h.start("digest", digest=expected)
        for _ in range(3):
            step = self.h.call("step", "digest")
        self.assertEqual((step["status"], step["downloaded"]), ("queued", size))
        meta = self.h.state / "job-digest.json"
        self.assertEqual(json.loads(meta.read_text(encoding="utf-8"))["digest_offset"], MIB)
        self.h.call("step", "digest")
        self.assertEqual(json.loads(meta.read_text(encoding="utf-8"))["digest_offset"], 2 * MIB)
        requests = len(self.s.requests)
        self.verify("digest", expected, size)
        self.assertEqual(len(self.s.requests), requests)

    def test_inconsistent_digest_checkpoint_restarts_local_verification(self):
        size = 3 * MIB
        expected = self.h.source(size)
        self.h.configure(chunk_bytes=MIB, slice_seconds=90, stall_seconds=45)
        self.h.start("digest-restart", digest=expected)
        for _ in range(3):
            outcome = self.h.call("step", "digest-restart")
        self.assertEqual((outcome["status"], outcome["downloaded"]), ("queued", size))
        meta = self.h.state / "job-digest-restart.json"
        checkpoint = json.loads(meta.read_text(encoding="utf-8"))
        self.assertEqual(checkpoint["digest_offset"], MIB)
        self.assertIn("digest_mac", checkpoint)
        requests = len(self.s.requests)
        checkpoint["digest_offset"] += 64
        meta.write_text(json.dumps(checkpoint), encoding="utf-8")
        self.h.call("step", "digest-restart")
        repaired = json.loads(meta.read_text(encoding="utf-8"))
        self.assertEqual(repaired["digest_offset"], MIB)
        self.verify("digest-restart", expected, size)
        self.assertEqual(len(self.s.requests), requests)

    def test_policy_checks(self):
        self.h.source(MIB)
        for index, name in enumerate(("movie.php", "movie.php.mkv", "CON.mkv", ".hidden.mkv")):
            result = self.h.call("create_named", f"name{index}", self.h.origin + "/media.mkv", "", name)
            self.assertEqual(result["code"], 400)
        result = self.h.call("create_named", "path", self.h.origin + "/media.mkv", "../outside", "file.mkv")
        self.assertEqual(result["error"], "invalid_path")
        for index, source in enumerate(("http://127.0.0.1/", "http://192.168.10.1/", self.h.origin + "/protected-redirect")):
            uid = f"destination{index}"
            self.h.call("create", uid, source)
            self.assertEqual(self.h.call("step", uid)["reason"], "blocked_destination")
        token = "synthetic-redaction-check"
        self.h.start("log", "/media.mkv?" + token)
        self.h.call("step", "log")
        self.assertNotIn(token, (self.h.state / "transfer.log").read_text())

    def test_explicit_public_source_port_policy(self):
        source = "https://example.invalid:8443/media.mkv"
        self.assertEqual(self.h.call("normalize", "-", source)["error"], "invalid_url")
        self.h.configure(source_ports=[80, 443, 8443])
        self.assertEqual(self.h.call("normalize", "-", source)["url"], source)

    def test_self_signed_tls_is_rejected(self):
        executable = OPTIONS.openssl or shutil.which("openssl")
        if not executable:
            self.skipTest("set --openssl to generate an isolated fixture certificate")
        key, certificate = self.h.path / "test.key", self.h.path / "test.crt"
        subprocess.run(
            [executable, "req", "-x509", "-newkey", "ec", "-pkeyopt", "ec_paramgen_curve:prime256v1",
             "-nodes", "-days", "1",
             "-subj", "/CN=127.0.0.1", "-addext", "subjectAltName=IP:127.0.0.1",
             "-keyout", str(key), "-out", str(certificate)],
            capture_output=True, check=True, timeout=120,
        )
        with http.server.ThreadingHTTPServer(("127.0.0.1", 0), Fixture) as server:
            server.daemon_threads = True
            context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
            context.load_cert_chain(certificate, key)
            server.socket = context.wrap_socket(server.socket, server_side=True)
            thread = threading.Thread(target=server.serve_forever, daemon=True)
            thread.start()
            origin = f"https://127.0.0.1:{server.server_port}"
            try:
                self.h.configure(private_origins=[origin], connect_seconds=30, stall_seconds=60, slice_seconds=180)
                self.h.call("create", "tls", origin + "/fixture.mkv")
                job = self.h.call("step", "tls")
                self.assertEqual((job["status"], job["reason"]), ("paused", "protocol_or_network"))
                metadata = json.loads((self.h.state / "job-tls.json").read_text(encoding="utf-8"))
                self.assertEqual(metadata["curl_errno"], 60)
                self.assertFalse((self.h.downloads / "tls.mkv.part").exists())
            finally:
                server.shutdown()

    def test_real_large_transfers(self):
        if not OPTIONS.large:
            self.skipTest("run with --large for real gigabyte transfers")
        self.h.configure(slice_seconds=300, stall_seconds=90, chunk_bytes=200 * MIB,
                         checkpoint_seconds=20, checkpoint_bytes=64 * MIB)
        sizes = OPTIONS.size or (100 * MIB, 500 * MIB, GIB, 2 * GIB, 2 * GIB + MIB, 4 * GIB + MIB)
        for size in sizes:
            with self.subTest(size=size):
                expected = self.h.source(size)
                uid = f"large{size}"
                self.s.requests.clear()
                self.s.bytes_sent = 0
                if size == 2 * GIB:
                    self.s.cuts = {3 * GIB // 2, 7 * GIB // 4}
                self.h.start(uid, digest=expected)
                if size == 2 * GIB:
                    while True:
                        status = self.h.call("step", uid)
                        if status["status"] != "queued":
                            break
                    self.assertEqual((status["status"], status["downloaded"]), ("retrying", 3 * GIB // 2))
                    self.assertEqual((self.h.downloads / f"{uid}.mkv.part").stat().st_size, 3 * GIB // 2)
                    self.assertFalse((self.h.downloads / f"{uid}.mkv").exists())
                self.verify(uid, expected, size)
                if size == 2 * GIB:
                    offsets = [request[0] for request in self.s.requests]
                    self.assertIn(3 * GIB // 2, offsets)
                    self.assertIn(7 * GIB // 4, offsets)
                    print(f"2 GiB verified, cut={3 * GIB // 2}, resume={3 * GIB // 2}, remaining={GIB // 2}, SHA-256={expected}", flush=True)
                self.assertEqual(self.s.bytes_sent, size)
                print(f"{size} bytes verified, SHA-256={expected}", flush=True)
                (self.h.downloads / f"{uid}.mkv").unlink()

    def test_2gib_worker_kill(self):
        if not OPTIONS.large:
            self.skipTest("run with --large for real gigabyte transfers")
        size, boundary = 2 * GIB, 3 * GIB // 2
        self.h.configure(slice_seconds=300, stall_seconds=90, chunk_bytes=256 * MIB,
                         checkpoint_seconds=20, checkpoint_bytes=64 * MIB)
        expected = self.h.source(size)
        self.h.start("killed", digest=expected)
        self.s.stop_at = boundary
        while True:
            job = self.h.call("step", "killed")
            self.assertIn(job["status"], ("queued", "retrying"), job)
            if job["downloaded"] >= boundary:
                self.assertEqual(job["downloaded"], boundary)
                break
        self.s.hold = boundary
        with subprocess.Popen(self.h.args("step", "killed"), env=self.h.env, stdout=subprocess.PIPE) as proc:
            try:
                self.assertTrue(self.s.waiting.wait(30))
            finally:
                proc.kill()
                proc.communicate(timeout=10)
        self.assertEqual(self.h.call("status", "killed")["status"], "interrupted")
        self.assertEqual((self.h.downloads / "killed.mkv.part").stat().st_size, boundary)
        self.s.hold = 0
        self.s.release.set()
        self.verify("killed", expected, size)
        self.assertGreaterEqual(sum(start == boundary for start, _, _ in self.s.requests), 2)
        print(f"2 GiB verified after force kill; resume={boundary}; SHA-256={expected}", flush=True)


if __name__ == "__main__":
    parser = argparse.ArgumentParser()
    parser.add_argument("--large", action="store_true")
    parser.add_argument("--size", type=int, action="append", help="restrict the transfer matrix to specific byte sizes")
    parser.add_argument("--openssl", help="OpenSSL executable for the generated TLS certificate test")
    parser.add_argument("--ntfs-compression", action="store_true", help="reduce physical disk use on Windows only")
    parser.add_argument("--sparse", action="store_true", help="test seeking and resuming at real sparse-file offsets")
    parser.add_argument("--scratch", default=tempfile.gettempdir())
    OPTIONS, remaining = parser.parse_known_args()
    unittest.main(argv=[__file__, *remaining], verbosity=2)
