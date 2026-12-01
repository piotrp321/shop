#!/usr/bin/env python3
"""The report of an overload run (load/overload.sh, docs/features/overload-protection/spec.md, K3-K5, K7, K9).

Reads the points k6 wrote (K6_OUT=json=points.json: one JSON object per line) and the events of the run (events.json: the
moments the service was broken and brought back) and prints, for every 5 s bucket since the start of the run, the requests of
each group (listings, the cart steps of the checkout, the orders), their p95 and maximum and the errors, and the listings by
outcome; then the figures of the criteria:

- during the fault: the slowest cart step and order, their 5xx and network errors (a 503 of a listing is a refusal, not an
  error);
- the listings sent at least FAULT_GRACE seconds after the start of the fault that were full or still waited longer than that
  (the criterion "503 or the page R3 at the latest after 3 s");
- after the end of the fault: the seconds until the last listing that was not full (the criterion "full again in 10 s").

Usage: python3 -I load/overload_report.py <points.json> <events.json> [<out.json>]
Exit code: 0 the report was written; 2 a file is missing or holds no point of a request.
"""

import json
import math
import sys
from datetime import datetime

BUCKET = 5
FAULT_GRACE = 3.0
GROUPS = {"listing": "listing", "listing_drop": "listing", "checkout_cart": "checkout_cart", "checkout": "checkout"}


def fail(message):
    print(f"overload_report: {message}", file=sys.stderr)
    sys.exit(2)


def epoch(stamp):
    # k6 writes RFC 3339 with up to nine digits of the second (trailing zeros dropped) and an offset; the Python of the host
    # (3.9) reads exactly three or six.
    head, _, rest = stamp.partition(".")
    if rest:
        digits = rest[: len(rest) - len(rest.lstrip("0123456789"))]
        zone = rest[len(digits):]
        stamp = f"{head}.{digits[:6].ljust(6, '0')}{zone}"
    return datetime.fromisoformat(stamp.replace("Z", "+00:00")).timestamp()


def p95(values):
    ordered = sorted(values)
    return ordered[max(0, math.ceil(0.95 * len(ordered)) - 1)]


def read_points(path):
    requests, outcomes = [], []
    try:
        handle = open(path, encoding="utf-8")
    except OSError as error:
        fail(f"cannot read the points: {error}")
    with handle:
        for line in handle:
            try:
                point = json.loads(line)
            except json.JSONDecodeError:
                fail(f"a line of {path} is not JSON: {line[:80]!r}")
            if point.get("type") != "Point":
                continue
            data, metric = point["data"], point["metric"]
            tags = data.get("tags") or {}
            if metric == "http_req_duration" and tags.get("name") in GROUPS:
                end = epoch(data["time"])
                status = int(tags.get("status") or 0)
                requests.append({"group": GROUPS[tags["name"]], "end": end, "start": end - data["value"] / 1000, "ms": data["value"], "status": status})
            elif metric == "listing_outcomes":
                outcomes.append({"end": epoch(data["time"]), "outcome": tags.get("outcome", "?")})
    if not requests:
        fail(f"{path} has no point of a request of the run (was K6_OUT=json=... set?)")
    return requests, outcomes


def read_events(path):
    try:
        with open(path, encoding="utf-8") as handle:
            events = json.load(handle)
    except (OSError, json.JSONDecodeError) as error:
        fail(f"cannot read the events: {error}")
    return {e["event"]: e["at"] / 1000 for e in events}


def is_error(request):
    # A 503 of a listing is the refusal of R1-R3 (counted by its outcome), not an error; any other 5xx, or no answer, is.
    if request["group"] == "listing" and request["status"] == 503:
        return False
    return request["status"] == 0 or request["status"] >= 500


def figures(requests):
    if not requests:
        return {"requests": 0}
    ms = [r["ms"] for r in requests]
    return {"requests": len(requests), "p95_ms": round(p95(ms)), "max_ms": round(max(ms)), "errors_5xx_or_network": sum(1 for r in requests if is_error(r))}


def report(requests, outcomes, events):
    t0 = min(r["start"] for r in requests)
    fault_start, fault_end = events.get("fault_start"), events.get("fault_end")
    buckets = {}
    for r in requests:
        buckets.setdefault(int((r["start"] - t0) // BUCKET), {}).setdefault(r["group"], []).append(r)
    listing_buckets = {}
    for o in outcomes:
        b = listing_buckets.setdefault(int((o["end"] - t0) // BUCKET), {})
        b[o["outcome"]] = b.get(o["outcome"], 0) + 1
    rows = []
    for index in sorted(set(buckets) | set(listing_buckets)):
        groups = buckets.get(index, {})
        rows.append({
            "from_s": index * BUCKET,
            **{group: figures(groups.get(group, [])) for group in ("listing", "checkout_cart", "checkout")},
            "listing_outcomes": listing_buckets.get(index, {}),
        })
    result = {"bucket_s": BUCKET, "events_s": {name: round(at - t0, 1) for name, at in events.items()}, "buckets": rows, "whole_run": {g: figures([r for r in requests if r["group"] == g]) for g in ("listing", "checkout_cart", "checkout")}}
    if fault_start is not None and fault_end is not None:
        during = [r for r in requests if r["end"] >= fault_start and r["start"] <= fault_end]
        late = [r for r in requests if r["group"] == "listing" and r["start"] >= fault_start + FAULT_GRACE and r["start"] <= fault_end]
        # A listing past the grace must end within the grace: a refusal (503) or the page R3 comes at once.
        slow = [r for r in late if r["ms"] / 1000 > FAULT_GRACE]
        after = [o for o in outcomes if o["end"] >= fault_end and o["outcome"] != "full"]
        result["fault"] = {
            "seconds": round(fault_end - fault_start, 1),
            "checkout_cart": figures([r for r in during if r["group"] == "checkout_cart"]),
            "checkout": figures([r for r in during if r["group"] == "checkout"]),
            "listings_after_grace": len(late),
            "listings_after_grace_slower_than_grace": len(slow),
            "seconds_after_end_to_last_listing_not_full": round(max(o["end"] for o in after) - fault_end, 1) if after else 0,
        }
    return result


def print_report(result):
    def cell(f):
        return "-" if f["requests"] == 0 else f"{f['requests']:>4} {f['p95_ms']:>6} {f['max_ms']:>6} {f['errors_5xx_or_network']:>3}"

    print(f"events (s since the start): {result['events_s']}")
    print(f"{'from s':>6} | {'listings n p95 max err':<22} | {'cart steps':<22} | {'orders':<22} | listings by outcome")
    for row in result["buckets"]:
        outcomes = ", ".join(f"{k} {v}" for k, v in sorted(row["listing_outcomes"].items()))
        print(f"{row['from_s']:>6} | {cell(row['listing']):<22} | {cell(row['checkout_cart']):<22} | {cell(row['checkout']):<22} | {outcomes}")
    print(f"whole run: {json.dumps(result['whole_run'])}")
    if "fault" in result:
        print(f"fault: {json.dumps(result['fault'])}")


def main(argv):
    if len(argv) not in (3, 4):
        fail("usage: overload_report.py <points.json> <events.json> [<out.json>]")
    requests, outcomes = read_points(argv[1])
    result = report(requests, outcomes, read_events(argv[2]))
    print_report(result)
    if len(argv) == 4:
        with open(argv[3], "w", encoding="utf-8") as handle:
            json.dump(result, handle, indent=2)


if __name__ == "__main__":
    main(sys.argv)
