"""Summary of a measure.sh run: CPU (cores, ms per page view) and memory per service from samples.txt (the store replicas also
summed), the process metrics of each replica (proc.txt), the Varnish counters as deltas, the local cache of Next.js from the
fetches of Varnish (backend.log: x-nextjs-cache per kind and replica), the Varnish hit share per kind (client.log), max queue
depth, the k6 table lines."""
import sys, os, re, collections
d = sys.argv[1]
rd = lambda f: open(os.path.join(d, f), errors='replace').read() if os.path.exists(os.path.join(d, f)) else ''
k6 = rd('k6.txt')
rate = lambda k: float(m.group(1)) if (m := re.search(r'^\s*' + k + r'\s+\d+\s+([\d.]+)', k6, re.M)) else 0
it = rate('read') + rate('rsc')  # page views per second (HTML documents + RSC navigations)
cpu, mem = collections.defaultdict(dict), collections.defaultdict(lambda: collections.defaultdict(int))
for l in rd('samples.txt').splitlines():
    p = l.split()
    if len(p) != 4: continue
    ts, svc, c, mm = int(p[0]), p[1], int(p[2]), int(p[3])
    for s in ([svc, 'store(all)'] if svc.startswith('store') else [svc]):
        cpu[s].setdefault(ts, 0); cpu[s][ts] += c; mem[s][ts] += mm
print(f"page views/s (read + rsc) {it:.2f}")
for svc in sorted(cpu, key=lambda s: -(max(cpu[s].values()) - min(cpu[s].values()))):
    ts = sorted(cpu[svc]); ts = [t for t in ts if ts[0] + 30 <= t <= ts[-1] - 15] or ts
    if len(ts) < 2: continue
    used = (cpu[svc][ts[-1]] - cpu[svc][ts[0]]) / 1e6; w = ts[-1] - ts[0]
    ms = mem[svc]
    print(f"  {svc:16} {used / w:5.2f} cores {1000 * used / w / it if it else 0:7.1f} ms/it   mem avg {sum(ms[t] for t in ts) / len(ts) / 2**20:7.0f} MiB max {max(ms[t] for t in ts) / 2**20:7.0f} MiB")
proc = collections.defaultdict(list)
for l in rd('proc.txt').splitlines():
    p = l.split()
    if len(p) == 6: proc[p[1]].append([int(p[0])] + [float(x) / 2**20 for x in p[2:]])
for svc, rows in sorted(proc.items()):
    f, z = rows[0], rows[-1]
    print(f"  proc {svc:8} rss first {f[1]:5.0f} last {z[1]:5.0f} max {max(r[1] for r in rows):5.0f} MiB  heap used first {f[2]:5.0f} last {z[2]:5.0f} max {max(r[2] for r in rows):5.0f}  heap total last {z[3]:5.0f}  external last {z[4]:4.0f} MiB")
def cnt(f):
    r = {}
    for l in rd(f).splitlines():
        p = l.split()
        if p and p[0] == 'redis': k, val = p[1].split(':'); r['redis.' + k] = float(val)
        elif len(p) >= 2 and re.match(r'^(MAIN|SMA)\.', p[0]): r[p[0]] = float(p[1])
    return r
c0, c1 = cnt('counters0.txt'), cnt('counters1.txt')
dl = {k: c1[k] - c0.get(k, 0) for k in c1}
h, mi, hp, hm = (dl.get('MAIN.' + k, 0) for k in ('cache_hit', 'cache_miss', 'cache_hitpass', 'cache_hitmiss'))
print(f"  varnish: req {dl.get('MAIN.client_req', 0):.0f} hit {h:.0f} miss {mi:.0f} hitpass {hp:.0f} hitmiss {hm:.0f} pass {dl.get('MAIN.s_pass', 0):.0f} "
      f"hit/(hit+miss) {100 * h / (h + mi) if h + mi else 0:.1f}%  objects {c1.get('MAIN.n_object', 0):.0f} bytes {c1.get('SMA.s0.g_bytes', 0) / 2**20:.0f} MiB backend_req {dl.get('MAIN.backend_req', 0):.0f}")
rh, rm = dl.get('redis.keyspace_hits', 0), dl.get('redis.keyspace_misses', 0)
if 'redis.used_memory' in c1:
    print(f"  redis-cache: hits {rh:.0f} misses {rm:.0f} ratio {100 * rh / (rh + rm) if rh + rm else 0:.1f}% evicted {dl.get('redis.evicted_keys', 0):.0f} used {c1['redis.used_memory'] / 2**20:.0f} MiB")
def kind(rsc, url):
    if url.startswith('/api/'): return 'api'
    if url.startswith('/_next/'): return 'static'
    return 'rsc' if (rsc not in ('', '-') or '_rsc=' in url) else 'html'
# The local cache of Next.js: every fetch from a replica (what Varnish did not answer itself).
be = collections.defaultdict(collections.Counter)
for l in rd('backend.log').splitlines():
    p = l.split('|')
    if len(p) < 5: continue
    k = kind(p[1], p[2])
    if k in ('api', 'static'): continue
    st = p[0] if p[0] not in ('', '-') else ('none-' + p[3])
    be[(k, 'all')][st] += 1; be[(k, p[4])][st] += 1
for (k, b), c in sorted(be.items()):
    n = sum(c.values())
    print(f"  next cache {k:4} {b:12} n {n:7}  " + '  '.join(f"{s} {100 * v / n:5.1f}%" for s, v in c.most_common(6)))
cl = collections.defaultdict(collections.Counter)
for l in rd('client.log').splitlines():
    p = l.split('|')
    if len(p) < 5: continue
    cl[kind(p[1], p[2])][p[0] + '/' + p[4]] += 1
for k, c in sorted(cl.items()):
    n = sum(c.values())
    print(f"  varnish {k:6} n {n:7}  " + '  '.join(f"{s} {100 * v / n:5.1f}%" for s, v in c.most_common(5)))
qmax = collections.Counter()
for l in rd('queues.txt').splitlines():
    for q, n in re.findall(r'(\w+)\|(\d+)', l): qmax[q] = max(qmax[q], int(n))
if qmax: print('  queue max depth: ' + ', '.join(f'{q} {n}' for q, n in qmax.items()))
for l in k6.splitlines():
    if re.match(r'\s*(requests|scenario|read|kind|page|rsc|cart|home|category|product|search|verdict|k6 exit|dropped|saturated|step|writes?|freshness|max)', l, re.I):
        print('  ' + l[:150])
