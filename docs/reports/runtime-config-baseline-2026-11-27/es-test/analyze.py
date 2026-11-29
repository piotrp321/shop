#!/usr/bin/env python3
"""analyze.py VARIANT... : latency per phase and kind (client total; failures) and ES resources per phase from samples.raw."""
import json, sys, os, re, statistics
D = os.path.dirname(os.path.abspath(__file__))
def pct(v, p):
    if not v: return float("nan")
    v = sorted(v); k = (len(v) - 1) * p / 100; f = int(k); c = min(f + 1, len(v) - 1)
    return v[f] + (v[c] - v[f]) * (k - f)
def lat(variant, phase):
    f = f"{D}/{variant}/{phase}.jsonl"
    if not os.path.exists(f): return {}
    rows = [json.loads(l) for l in open(f) if l.strip()]
    rows = [r for r in rows if not str(r.get("label", "")).endswith("warm")]
    groups = {}
    for r in rows:
        k = r.get("kind", "?")
        groups.setdefault(k, []).append(r)
        groups.setdefault("ALL", []).append(r)
    out = {}
    for k, rs in groups.items():
        ok = [r["total"] for r in rs if r.get("ok")]
        out[k] = (len(rs), len(rs) - len(ok), pct(ok, 50), pct(ok, 95), pct(ok, 99))
    return out
def samples(variant):
    raw = open(f"{D}/{variant}/samples.raw").read().split("@@ ")[1:]
    res = []
    for chunk in raw:
        ts = chunk.split("\n", 1)[0].strip(); s = {"ts": ts}
        m = re.search(r"## memory.current (\d+)", chunk); s["cur"] = int(m.group(1)) if m else 0
        for key in ("anon", "file", "active_file", "inactive_file"):
            m = re.search(rf"^{key} (\d+)", chunk, re.M); s[key] = int(m.group(1)) if m else 0
        s["rbytes"] = sum(int(x) for x in re.findall(r"rbytes=(\d+)", chunk)); s["rios"] = sum(int(x) for x in re.findall(r"rios=(\d+)", chunk))
        m = re.search(r"usage_usec (\d+)", chunk); s["cpu"] = int(m.group(1)) if m else 0
        m = re.search(r"^(\{.*\})\s*$", chunk, re.M)
        if m:
            try:
                n = list(json.loads(m.group(1))["nodes"].values())[0]
                j = n["jvm"]; s["heap"] = j["mem"]["heap_used_in_bytes"]; s["old"] = j["mem"]["pools"]["old"]["used_in_bytes"]
                g = j["gc"]["collectors"]; s["gcn"] = sum(c["collection_count"] for c in g.values()); s["gct"] = sum(c["collection_time_in_millis"] for c in g.values())
                s["trip"] = sum(b.get("tripped", 0) for b in n["breakers"].values())
                t = n["thread_pool"]["search"]; s["sa"] = t["active"]; s["sq"] = t["queue"]; s["srej"] = t["rejected"]; s["sthr"] = t["threads"]
            except Exception: pass
        res.append(s)
    return res
def tsec(t): h, m, s = map(int, t.split(":")); return h * 3600 + m * 60 + s
def phases(variant):
    p = [l.split() for l in open(f"{D}/{variant}/phases.txt")]
    return [(p[i][0], tsec(p[i][1]), tsec(p[i + 1][1])) for i in range(len(p) - 1)]
G = 2 ** 30; M = 2 ** 20
for v in sys.argv[1:]:
    print(f"\n######## {v}  {open(f'{D}/{v}/variant.txt').read().strip().splitlines()[-1][:60]}")
    S = [s for s in samples(v) if "heap" in s]
    for name, a, b in phases(v):
        L = lat(v, {"warmup": "warm", "open16": "open16"}.get(name, name))
        if L:
            print(f"  [{name}] kind: n fail p50 p95 p99 (s)")
            for k in sorted(L, key=lambda k: (k != "ALL", k)):
                n, f, p50, p95, p99 = L[k]; print(f"    {k:16} {n:4} {f:4} {p50:6.3f} {p95:6.3f} {p99:6.3f}")
        w = [s for s in S if a <= tsec(s["ts"]) <= b + 5]
        if len(w) < 2: continue
        dt = tsec(w[-1]["ts"]) - tsec(w[0]["ts"]) or 1
        rates = [((y["rbytes"] - x["rbytes"]) / M / max(1, tsec(y["ts"]) - tsec(x["ts"])), (y["cpu"] - x["cpu"]) / 1e6 / max(1, tsec(y["ts"]) - tsec(x["ts"]))) for x, y in zip(w, w[1:])]
        print(f"    ES: disk read avg {(w[-1]['rbytes']-w[0]['rbytes'])/M/dt:.0f} MiB/s max {max(r[0] for r in rates):.0f}; read ops {(w[-1]['rios']-w[0]['rios'])/dt:.0f}/s; "
              f"CPU avg {(w[-1]['cpu']-w[0]['cpu'])/1e6/dt:.2f} max {max(r[1] for r in rates):.2f} cores")
        print(f"        heap max {max(s['heap'] for s in w)/G:.2f} min {min(s['heap'] for s in w)/G:.2f} GiB, old max {max(s['old'] for s in w)/G:.2f}; GC {w[-1]['gcn']-w[0]['gcn']} runs {w[-1]['gct']-w[0]['gct']} ms; breakers tripped +{w[-1]['trip']-w[0]['trip']}")
        print(f"        cgroup cur max {max(s['cur'] for s in w)/G:.2f} GiB, anon max {max(s['anon'] for s in w)/G:.2f}, file max {max(s['file'] for s in w)/G:.2f} (active {max(s['active_file'] for s in w)/G:.2f}); "
              f"search active max {max(s['sa'] for s in w)}/{w[-1]['sthr']} queue max {max(s['sq'] for s in w)} rejected +{w[-1]['srej']-w[0]['srej']}")
    e = open(f"{D}/{v}/es-log.txt").read().count("G1GC") if os.path.exists(f"{D}/{v}/es-log.txt") else 0
    print(f"  ES log: 'trigger G1GC due to high heap usage' {e}x")
