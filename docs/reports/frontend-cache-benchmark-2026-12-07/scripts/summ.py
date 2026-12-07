"""Summary of a measure.sh run: CPU (cores, ms per read iteration) and memory per service from samples.txt over the run,
cache counters (Varnish, redis-cache) as deltas, max queue depth, the k6 table lines."""
import sys, os, re, collections
d = sys.argv[1]
rd = lambda f: open(os.path.join(d, f)).read() if os.path.exists(os.path.join(d, f)) else ''
k6 = rd('k6.txt')
rate = lambda k: float(m.group(1)) if (m := re.search(r'^\s*' + k + r'\s+\d+\s+([\d.]+)', k6, re.M)) else 0
it = rate('read') + rate('rsc')  # page views per second (HTML documents + RSC navigations)
# samples: ts svc cpu mem; several containers per service (worker-indexing): sum per ts
cpu, mem = collections.defaultdict(dict), collections.defaultdict(lambda: collections.defaultdict(int))
for l in rd('samples.txt').splitlines():
    p = l.split()
    if len(p) != 4: continue
    ts, svc, c, mm = int(p[0]), p[1], int(p[2]), int(p[3])
    cpu[svc].setdefault(ts, 0); cpu[svc][ts] += c; mem[svc][ts] += mm
# skip the first and last 30 s of the run (ramp-up of k6, setup)
print(f"page views/s (read + rsc) {it:.2f}")
for svc in sorted(cpu, key=lambda s: -(max(cpu[s].values()) - min(cpu[s].values()))):
    ts = sorted(cpu[svc]); ts = [t for t in ts if ts[0] + 30 <= t <= ts[-1] - 15] or ts
    if len(ts) < 2: continue
    used = (cpu[svc][ts[-1]] - cpu[svc][ts[0]]) / 1e6; w = ts[-1] - ts[0]
    ms = mem[svc]
    print(f"  {svc:16} {used / w:5.2f} cores {1000 * used / w / it if it else 0:7.1f} ms/it   mem avg {sum(ms[t] for t in ts) / len(ts) / 2**20:7.0f} MiB max {max(ms[t] for t in ts) / 2**20:7.0f} MiB")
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
      f"hit/(hit+miss) {100 * h / (h + mi) if h + mi else 0:.1f}%  purges {dl.get('MAIN.n_purges', 0):.0f} obj purged {dl.get('MAIN.n_obj_purged', 0):.0f} "
      f"objects {c1.get('MAIN.n_object', 0):.0f} bytes {c1.get('SMA.s0.g_bytes', 0) / 2**20:.0f} MiB backend_req {dl.get('MAIN.backend_req', 0):.0f}")
rh, rm = dl.get('redis.keyspace_hits', 0), dl.get('redis.keyspace_misses', 0)
if 'redis.used_memory' in c1:
    print(f"  redis-cache: hits {rh:.0f} misses {rm:.0f} ratio {100 * rh / (rh + rm) if rh + rm else 0:.1f}% evicted {dl.get('redis.evicted_keys', 0):.0f} used {c1['redis.used_memory'] / 2**20:.0f} MiB")
qmax = collections.Counter()
for l in rd('queues.txt').splitlines():
    for q, n in re.findall(r'(\w+)\|(\d+)', l): qmax[q] = max(qmax[q], int(n))
if qmax: print('  queue max depth: ' + ', '.join(f'{q} {n}' for q, n in qmax.items()))
for l in k6.splitlines():
    if re.match(r'\s*(requests|scenario|read|kind|page|rsc|cart|home|category|product|search|verdict|k6 exit|dropped|saturated|step|writes?|freshness|max)', l, re.I):
        print('  ' + l[:150])
