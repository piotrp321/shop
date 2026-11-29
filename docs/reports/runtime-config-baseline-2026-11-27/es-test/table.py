import sys, os, importlib.util
D = os.path.dirname(os.path.abspath(__file__))
spec = importlib.util.spec_from_file_location("a", f"{D}/analyze.py"); sys.argv = ["x"]; a = importlib.util.module_from_spec(spec); spec.loader.exec_module(a)
G = 2**30; M = 2**20
DEEP = ("department_deep", "home_deep", "phrase_deep", "phrase_filter", "phrase")
print("run    | single ALL p95/p99 | deep+phrase p95 | open16 p95/p99 f | burst fail p50/p95 | single: rd MiB/s fileGiB | burst: GCms q heapmin | host top")
for v in sys.argv[1:] if False else os.environ["RUNS"].split():
    S = [s for s in a.samples(v) if "heap" in s]; P = {n: (x, y) for n, x, y in a.phases(v)}
    def win(n):
        x, y = P[n]; return [s for s in S if x <= a.tsec(s["ts"]) <= y + 5]
    import json
    rows = [json.loads(l) for l in open(f"{D}/{v}/single.jsonl")]
    deep = [r["total"] for r in rows if r.get("ok") and r["kind"] in DEEP and not str(r.get("label","")).endswith("warm")]
    L1 = a.lat(v, "single")["ALL"]; L2 = a.lat(v, "open16")["ALL"]; L3 = a.lat(v, "burst")["ALL"]
    w = win("single"); dt = (a.tsec(w[-1]["ts"]) - a.tsec(w[0]["ts"])) or 1
    b = win("burst")
    host = open(f"{D}/{v}/host.txt").read().split("\n") if os.path.exists(f"{D}/{v}/host.txt") else []
    hb = " ".join(l.split()[1].replace("perf-server-","ps-")[:14] + ":" + l.split()[2] for l in host if l.strip().startswith("burst"))[:70]
    print(f"{v:6} | {L1[3]:.2f}/{L1[4]:.2f} f{L1[1]:<3} | {a.pct(deep,95):.2f} | {L2[3]:.2f}/{L2[4]:.2f} f{L2[1]:<3} | {L3[1]:3} {L3[2]:.2f}/{L3[3]:.2f} | "
          f"{(w[-1]['rbytes']-w[0]['rbytes'])/M/dt:4.0f} {max(s['file'] for s in w)/G:.2f} | {b[-1]['gct']-b[0]['gct']:4} {max(s['sq'] for s in b):3} {min(s['heap'] for s in b)/G:.2f} | {hb}")
