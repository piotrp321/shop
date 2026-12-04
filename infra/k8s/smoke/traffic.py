"""Requests through the ingress while make generate runs, and the verdict on what they got (scripts/smoke.sh, the phase of the demo
data generator; docs/features/demo-scale/spec.md): make generate neither closes nor opens the shop, so every request is answered 200.

  run <address> <host> <path> <directory> <seconds>
        GET http://<address><path> with the Host header <host>, one after another over one keep-alive connection while the server
        keeps it open (a new one after an error or a close), each answer printed as a line `<seconds since the start> <status>` or
        `<seconds> error:<kind>`. It ends when a file mark-stop appears in <directory> (scripts/smoke.sh makes it when make generate
        ended; it is printed once as `<seconds> mark:stop`), and never runs longer than <seconds>.
  verdict
        reads such lines on the standard input. There is at least one answer and every answer is 200. Prints a summary and exits 0,
        or prints what failed and exits 1.

Python with the standard library only (it runs in the image python of tools.sh, on the Docker network of the cluster).
"""

import collections
import http.client
import os
import re
import sys
import time

# Seconds: one request at most; between two requests; after an error (no connection).
TIMEOUT = 15
PAUSE = 0.2
PAUSE_AFTER_ERROR = 0.5

LINE = re.compile(r"^([0-9]+(?:\.[0-9]+)?) (mark:stop|[0-9]{3}|error:[A-Za-z_][A-Za-z0-9_]*)$")


def run(address, host, path, directory, limit, out=sys.stdout, pause=PAUSE):
    start = time.monotonic()
    connection = None

    def emit(text):
        print(f"{time.monotonic() - start:.1f} {text}", file=out, flush=True)

    try:
        while time.monotonic() - start < limit:
            if os.path.exists(os.path.join(directory, "mark-stop")):
                emit("mark:stop")
                return
            try:
                if connection is None:
                    connection = http.client.HTTPConnection(address, timeout=TIMEOUT)
                connection.request("GET", path, headers={"Host": host})
                response = connection.getresponse()
                response.read()
                emit(str(response.status))
                if response.will_close:
                    connection.close()
                    connection = None
            except (OSError, http.client.HTTPException) as error:
                emit("error:" + type(error).__name__)
                if connection is not None:
                    connection.close()
                connection = None
                time.sleep(PAUSE_AFTER_ERROR)
                continue
            time.sleep(pause)
    finally:
        if connection is not None:
            connection.close()


def verdict(lines):
    """(ok, report): whether the lines of a run show only answers 200, and the lines of the report."""
    problems = []
    answers = []
    for number, line in enumerate(lines, 1):
        if not line.strip():
            continue
        match = LINE.match(line.strip())
        if not match:
            problems.append(f"the line {number} is neither an answer nor the marker: {line!r}")
        elif not match.group(2).startswith("mark:"):
            answers.append(match.group(2))
    if not answers:
        problems.append("no request was answered: the requests did not reach the shop")
    others = collections.Counter(what for what in answers if what != "200")
    if others:
        problems.append(f"{sum(others.values())} of {len(answers)} requests were not answered 200 (make generate must not close the shop): "
                        + ", ".join(f"{what} x {count}" for what, count in sorted(others.items())))
    if problems:
        return False, ["traffic: " + problem for problem in problems]
    return True, [f"ok: the traffic through the ingress during make generate: {len(answers)} requests, all answered 200"]


def main(argv):
    if len(argv) == 6 and argv[0] == "run":
        run(argv[1], argv[2], argv[3], argv[4], float(argv[5]))
        return 0
    if argv == ["verdict"]:
        ok, report = verdict(sys.stdin.read().splitlines())
        print("\n".join(report), file=sys.stdout if ok else sys.stderr)
        return 0 if ok else 1
    print("traffic: usage: traffic.py run <address> <host> <path> <directory> <seconds> | traffic.py verdict", file=sys.stderr)
    return 2


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
