#!/usr/bin/env python3
"""The probe of K10 (docs/features/overload-protection/spec.md): a rollout of a new build of the store under traffic.

run: every INTERVAL seconds, through the ingress (Traefik), a fresh copy of each page and then every `/_next/static` file its
HTML names; one JSON line per page into the log: the moment, the page, its status, the files and the ones that answered 404.
It ends after SECONDS or on Ctrl-C / SIGTERM (the log stays complete line by line).

report: from that log and the moment `helm upgrade --wait` ended, the window of mismatch (from the first to the last page
whose file gave 404), the number of such pages, those later than 10 s after the end of the upgrade, and the pages that
answered 5xx or not at all. The cart and the checkout under the same rollout are measured by steady.js next to the probe.

Usage:
  python3 -I load/deploy_probe.py run --base URL [--host HOST] --page PATH [--page PATH ...] --out LOG [--interval 0.5] [--seconds N]
  python3 -I load/deploy_probe.py report LOG --upgrade-end EPOCH_MS [--out JSON]
Exit code: 0 the run ended or the report was written; 2 a wrong call, a log that is missing or holds no page.
"""

import argparse
import json
import re
import signal
import sys
import time
import urllib.error
import urllib.request
from concurrent.futures import ThreadPoolExecutor

STATIC = re.compile(r"""/_next/static/[^"'\s)<>\\]+?\.(?:js|css)""")
AFTER_UPGRADE_S = 10.0


def fail(message):
    print(f"deploy_probe: {message}", file=sys.stderr)
    sys.exit(2)


def fetch(url, host, timeout):
    headers = {"Cache-Control": "no-cache", "Accept": "text/html,*/*"}
    if host:
        headers["Host"] = host
    request = urllib.request.Request(url, headers=headers)
    try:
        with urllib.request.urlopen(request, timeout=timeout) as response:
            return response.status, response.read()
    except urllib.error.HTTPError as error:
        return error.code, b""
    except (urllib.error.URLError, OSError):
        return 0, b""


def static_files(html):
    return sorted(set(STATIC.findall(html.decode("utf-8", "replace"))))


def probe_page(base, host, page, pool, timeout):
    at = int(time.time() * 1000)
    status, body = fetch(base + page, host, timeout)
    files = static_files(body) if status == 200 else []
    statuses = list(pool.map(lambda path: fetch(base + path, host, timeout)[0], files))
    return {
        "at": at,
        "page": page,
        "status": status,
        "files": len(files),
        "missing": [path for path, code in zip(files, statuses) if code == 404],
        "file_errors": sum(1 for code in statuses if code == 0 or code >= 500),
    }


def run(args):
    if args.interval <= 0:
        fail("--interval must be above 0")
    stop = []
    signal.signal(signal.SIGTERM, lambda *_: stop.append(True))
    end = time.monotonic() + args.seconds if args.seconds else None
    try:
        out = open(args.out, "a", encoding="utf-8")
    except OSError as error:
        fail(f"cannot write the log: {error}")
    with out, ThreadPoolExecutor(max_workers=8) as pool:
        try:
            while not stop and (end is None or time.monotonic() < end):
                tick = time.monotonic()
                for page in args.page:
                    out.write(json.dumps(probe_page(args.base.rstrip("/"), args.host, page, pool, args.timeout)) + "\n")
                out.flush()
                time.sleep(max(0.0, args.interval - (time.monotonic() - tick)))
        except KeyboardInterrupt:
            pass


def read_log(path):
    pages = []
    try:
        handle = open(path, encoding="utf-8")
    except OSError as error:
        fail(f"cannot read the log: {error}")
    with handle:
        for number, line in enumerate(handle, 1):
            if not line.strip():
                continue
            try:
                record = json.loads(line)
                pages.append({"at": int(record["at"]), "page": str(record["page"]), "status": int(record["status"]), "missing": list(record["missing"])})
            except (json.JSONDecodeError, KeyError, TypeError, ValueError):
                fail(f"line {number} of {path} is not a record of the probe: {line[:80]!r}")
    if not pages:
        fail(f"{path} holds no page")
    return pages


def report(pages, upgrade_end_ms):
    broken = [p for p in pages if p["missing"]]
    late = [p for p in broken if p["at"] >= upgrade_end_ms + AFTER_UPGRADE_S * 1000]
    failed = [p for p in pages if p["status"] == 0 or p["status"] >= 500]
    window = (max(p["at"] for p in broken) - min(p["at"] for p in broken)) / 1000 if broken else 0.0
    return {
        "pages": len(pages),
        "pages_with_404_file": len(broken),
        "window_s": round(window, 1),
        "first_404_s_before_upgrade_end": round((upgrade_end_ms - min(p["at"] for p in broken)) / 1000, 1) if broken else None,
        "pages_with_404_file_later_than_10s_after_upgrade": len(late),
        "pages_5xx_or_network": len(failed),
        "by_page": {
            page: {"pages": sum(1 for p in pages if p["page"] == page), "with_404_file": sum(1 for p in broken if p["page"] == page)}
            for page in sorted({p["page"] for p in pages})
        },
    }


def main(argv):
    parser = argparse.ArgumentParser(prog="deploy_probe.py")
    commands = parser.add_subparsers(dest="command", required=True)
    probe = commands.add_parser("run")
    probe.add_argument("--base", required=True)
    probe.add_argument("--host", default="")
    probe.add_argument("--page", action="append", required=True)
    probe.add_argument("--out", required=True)
    probe.add_argument("--interval", type=float, default=0.5)
    probe.add_argument("--seconds", type=float, default=0)
    probe.add_argument("--timeout", type=float, default=10)
    summary = commands.add_parser("report")
    summary.add_argument("log")
    summary.add_argument("--upgrade-end", type=int, required=True)
    summary.add_argument("--out")
    try:
        args = parser.parse_args(argv[1:])
    except SystemExit as error:
        sys.exit(0 if error.code == 0 else 2)
    if args.command == "run":
        run(args)
        return
    result = report(read_log(args.log), args.upgrade_end)
    print(json.dumps(result, indent=2))
    if args.out:
        with open(args.out, "w", encoding="utf-8") as handle:
            json.dump(result, handle, indent=2)


if __name__ == "__main__":
    main(sys.argv)
