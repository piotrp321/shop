"""CPU per request of a store container, measured over a batch: one read of the cgroup before and after N requests.
python3 batch.py <container> <port> <out.json>"""
import json, subprocess, sys, time, http.client
cont, port, out = sys.argv[1], int(sys.argv[2]), sys.argv[3]
def cpu():
    s = subprocess.run(["docker", "exec", cont, "cat", "/sys/fs/cgroup/cpu.stat"], capture_output=True, text=True).stdout
    return int(s.split("usage_usec ")[1].split()[0])
def get(path):
    c = http.client.HTTPConnection("127.0.0.1", port, timeout=30)
    c.request("GET", path, headers={"accept-encoding": "gzip", "user-agent": "perf-profiling"})
    r = c.getresponse(); r.read(); c.close(); return r.status, r.getheader("x-nextjs-cache")
c0, t0 = cpu(), time.time(); time.sleep(5); idle = (cpu() - c0) / (time.time() - t0)  # usec per s
CAT, PROD = "/c/bieganie/buty", None
import re
home = http.client.HTTPConnection("127.0.0.1", port); home.request("GET", "/"); html = home.getresponse().read().decode()
PROD = re.findall(r'(/p/[a-z0-9-]+)', html)[0]
batches = {
    "hit-category": [CAT] * 200, "hit-product": [PROD] * 200,
    "render-category": [f"{CAT}?utm_source=b{i}" for i in range(60)],
    "bff-site": ["/api/site"] * 300, "bff-session": ["/auth/session"] * 300, "bff-summary": ["/api/cart/summary"] * 300,
}
for p in (CAT, PROD, CAT, PROD): get(p)
res = {"idleUsecPerS": idle, "product": PROD}
for name, paths in batches.items():
    time.sleep(1)
    c0, t0 = cpu(), time.time(); st = {}
    for p in paths:
        s, cache = get(p); st[f"{s}/{cache}"] = st.get(f"{s}/{cache}", 0) + 1
    time.sleep(0.3); c1, el = cpu(), time.time() - t0
    res[name] = {"n": len(paths), "cpuMsPerRequest": ((c1 - c0) - idle * el) / 1000 / len(paths), "statuses": st}
json.dump(res, open(out, "w"), indent=1)
print(out, {k: round(v["cpuMsPerRequest"], 2) for k, v in res.items() if isinstance(v, dict)})
