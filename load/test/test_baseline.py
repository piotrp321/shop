"""load/baseline.py without a stack: the list of addresses of `urls` against a stub of the API and of the sitemap (a phrase_deep
address never lies past the pageCount of its phrase), and `report` finding the meta file that infra/k8s/scripts/measure.sh copies
as <stage>.meta.json next to <stage>.jsonl. Run by make load-unit-check (python3, no network but localhost)."""

import http.server
import json
import pathlib
import subprocess
import sys
import tempfile
import threading
import unittest
import urllib.parse

BASELINE = pathlib.Path(__file__).resolve().parents[1] / "baseline.py"

CATEGORIES = [{"id": "c1", "path": "kaski", "children": [{"id": "c2", "path": "kaski/rowerowe", "children": []}]}]
PAGES = {"kask": 1, "kask rowerowy": 3}


class Stub(http.server.BaseHTTPRequestHandler):
    def log_message(self, *args):
        pass

    def answer(self, body, kind="application/json"):
        data = body.encode()
        self.send_response(200)
        self.send_header("Content-Type", kind)
        self.send_header("Content-Length", str(len(data)))
        self.end_headers()
        self.wfile.write(data)

    def do_GET(self):
        url = urllib.parse.urlparse(self.path)
        query = urllib.parse.parse_qs(url.query)
        if url.path == "/api/v1/categories":
            self.answer(json.dumps(CATEGORIES))
        elif url.path == "/api/v1/products" and "q" in query:
            self.answer(json.dumps({"items": [], "pageCount": PAGES.get(query["q"][0], 1)}))
        elif url.path == "/api/v1/products":
            self.answer(json.dumps({"items": [{"name": "Kask rowerowy"}], "pageCount": 1}))
        elif url.path == "/api/v1/product-facets":
            self.answer("{}")
        elif url.path == "/sitemap.xml":
            self.answer("<loc>https://s/sitemaps/products/k1.xml</loc>", "application/xml")
        elif url.path == "/sitemaps/products/k1.xml":
            self.answer("<loc>https://s/p1-kask</loc>", "application/xml")
        else:
            self.send_error(404)


class Baseline(unittest.TestCase):
    def setUp(self):
        self.tmp = pathlib.Path(tempfile.mkdtemp())
        self.server = http.server.ThreadingHTTPServer(("127.0.0.1", 0), Stub)
        threading.Thread(target=self.server.serve_forever, daemon=True).start()
        self.addCleanup(self.server.shutdown)
        self.base = f"http://127.0.0.1:{self.server.server_port}"

    def run_baseline(self, *args):
        return subprocess.run([sys.executable, "-I", str(BASELINE), *args], capture_output=True, text=True, timeout=60)

    def test_phrase_deep_pages_stay_within_the_page_count_of_the_phrase(self):
        seen = 0
        for seed in range(1, 15):
            with self.subTest(seed=seed):
                out = self.tmp / f"urls{seed}.json"
                done = self.run_baseline("urls", self.base, self.base, str(out), "--listings", "9", "--products", "1", "--seed", str(seed))
                self.assertEqual(done.returncode, 0, done.stderr)
                deep = [e["path"] for e in json.loads(out.read_text())["entries"] if e["kind"] == "phrase_deep" and e["target"] == "store"]
                seen += len(deep)
                for path in deep:
                    phrase, page = urllib.parse.unquote(path).removeprefix("/szukaj/").rsplit("/", 1)
                    self.assertEqual(phrase, "kask rowerowy", "a phrase with one page has no deep page")
                    self.assertTrue(2 <= int(page) <= PAGES[phrase], path)
        self.assertGreater(seen, 0)

    def test_report_reads_the_meta_file_that_measure_copies_without_jsonl(self):
        sample = {"label": "open", "target": "store", "kind": "leaf", "headers": {"x-cache": "MISS"}, "ok": True, "status": 200,
                  "total": 0.1, "server_est": 0.05, "rtt": 0.01}
        (self.tmp / "w1-leaf.jsonl").write_text(json.dumps(sample) + "\n")
        meta = {"mode": "open", "planned": 1, "sent": 1, "finished": 1, "failures": 0, "late_over_100ms": 0, "wall_seconds": 1.0,
                "by_status": {"200": 1}, "aborted": None}
        (self.tmp / "w1-leaf.meta.json").write_text(json.dumps(meta))
        done = self.run_baseline("report", str(self.tmp / "w1-leaf.jsonl"))
        self.assertEqual(done.returncode, 0, done.stderr)
        self.assertIn("run: mode=open", done.stdout)
        self.assertNotIn("no .meta.json", done.stdout)


if __name__ == "__main__":
    unittest.main()
