"""Sequential page views against one store container, CPU of its cgroup per view (start .. last byte + 300 ms).
python3 measure.py <container> <port> <plan.json> <out.json>"""
import json, subprocess, sys, time, http.client
cont, port, plan, out = sys.argv[1], int(sys.argv[2]), json.load(open(sys.argv[3])), sys.argv[4]
def cpu():
    s = subprocess.run(["docker", "exec", cont, "cat", "/sys/fs/cgroup/cpu.stat"], capture_output=True, text=True).stdout
    return int(s.split("usage_usec ")[1].split()[0])
# idle rate (also covers the cost of `docker exec cat` itself)
c0, t0 = cpu(), time.time(); time.sleep(3); c1 = cpu(); idle = (c1 - c0) / (time.time() - t0) / 1e6  # cpu-s per s
res = []
for step in plan:
    c0 = cpu(); t0 = time.time()
    conn = http.client.HTTPConnection("127.0.0.1", port, timeout=30)
    conn.request("GET", step["path"], headers={"accept-encoding": "gzip", "user-agent": "perf-profiling", **step.get("headers", {})})
    r = conn.getresponse(); body = r.read(); wall = time.time() - t0
    time.sleep(0.3)
    c1 = cpu(); el = time.time() - t0
    res.append({**step, "status": r.status, "cache": r.getheader("x-nextjs-cache"), "enc": r.getheader("content-encoding"),
                "bytes": len(body), "wallMs": wall * 1000, "cpuMs": (c1 - c0) / 1000 - idle * el * 1000})
    conn.close()
json.dump({"idleCpuPerS": idle, "results": res}, open(out, "w"), indent=1)
