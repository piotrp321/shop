"""One line from a k6 summary: requests, rate, non-OK checks, p50/p95/p99, order idempotency counters. sum.py <json> <log>"""
import json, sys

try:
    m = json.load(open(sys.argv[1]))['metrics']
except Exception:
    tail = open(sys.argv[2], errors='replace').read().strip().splitlines()[-1:] if len(sys.argv) > 2 else []
    print('k6 failed:', (tail[0][:160] if tail else '?'))
    sys.exit()
d = m.get('http_req_duration{name:order}') or m['http_req_duration']
c = m.get('checks', {})
extra = ' '.join(f"{k}={int(m[k]['count'])}" for k in ('s0', 's4', 's5', 'orders_placed', 'orders_replayed_same_id', 'orders_duplicate_mismatch') if k in m)
print(f"req={int(m['http_reqs']['count'])} rps={m['http_reqs']['rate']:.1f} bad={int(c.get('fails', 0))} "
      f"p50={d['med']:.1f} p95={d['p(95)']:.1f} p99={d['p(99)']:.1f} {extra}".strip())
