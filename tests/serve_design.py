"""Serve only the prototype and its shared tokens over loopback."""

import argparse
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from urllib.parse import urlsplit


ROOT = Path(__file__).resolve().parents[1]
PROTOTYPE = "tests/design-system/"
FILES = {f"/{PROTOTYPE}{name}": (PROTOTYPE + name, content_type) for name, content_type in (
    ("index.html", "text/html"), ("components.css", "text/css"), ("preferences.js", "text/javascript"),
    ("prototype.js", "text/javascript"),
)}
FILES["/assets/css/design-tokens.css"] = ("assets/css/design-tokens.css", "text/css")


class Prototype(BaseHTTPRequestHandler):
    def do_GET(self):
        path = urlsplit(self.path).path
        if path == "/":
            self.send_response(303)
            self.send_header("Location", "/" + PROTOTYPE)
            self.end_headers()
            return
        if path == "/" + PROTOTYPE:
            path = "/" + PROTOTYPE + "index.html"
        entry = FILES.get(path)
        if entry is None:
            self.send_error(404)
            return
        filename, content_type = entry
        data = (ROOT / filename).read_bytes()
        self.send_response(200)
        self.send_header("Content-Type", content_type + "; charset=utf-8")
        self.send_header("Content-Length", str(len(data)))
        self.end_headers()
        self.wfile.write(data)


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--port", type=int, default=8765)
    options = parser.parse_args()
    with ThreadingHTTPServer(("127.0.0.1", options.port), Prototype) as server:
        server.serve_forever()
