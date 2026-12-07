"""Aggregate of the three runs of A, B and C: per variant and metric the value of each run, the median, min, max and spread
(max - min, absolute and in % of the median). Reads the raw files of the runs (k6.txt, samples.txt, counters*.txt, client.log,
writes/k6.txt). Run 1 is the A/B/C report (/Users/pp/shop-load/cache-abc), runs 2 and 3 are /Users/pp/shop-load/cache-abc-repeat.
Prints Markdown tables."""
import os, re, statistics, collections

R1 = '/Users/pp/shop-load/cache-abc'
RR = '/Users/pp/shop-load/cache-abc-repeat'
# run -> variant -> kind -> directory
RUNS = {
    '1': {v: {'cold': f'{R1}/{v}/steady-rsc06', 'warm': f'{R1}/{v}/steady-rsc06-2', 'ramp': f'{R1}/{v}/ramp-rsc06', 'inval': f'{R1}/{v}/inval'} for v in 'ABC'},
    '2': {v: {'cold': f'{RR}/R2/{v}/steady', 'warm': f'{RR}/R2/{v}/steady-2', 'ramp': f'{RR}/R2/{v}/ramp', 'inval': f'{RR}/R2/{v}/inval'} for v in 'ABC'},
    '3': {v: {'cold': f'{RR}/R3/{v}/steady', 'warm': f'{RR}/R3/{v}/steady-2', 'ramp': f'{RR}/R3/{v}/ramp', 'inval': f'{RR}/R3/{v}/inval'} for v in 'ABC'},
}
INVAL_REDO = {('3', 'A'): f'{RR}/R3-inval/A/inval'}

def rd(d, f):
    p = os.path.join(d, f)
    return open(p, errors='replace').read() if os.path.exists(p) else ''

def k6row(d, name):
    m = re.search(r'^\s*' + re.escape(name) + r'\s+(\d+)\s+([\d.]+)\s+([\d.]+)\s+([\d.]+)\s+([\d.]+)', rd(d, 'k6.txt'), re.M)
    return None if not m else dict(n=int(m.group(1)), rate=float(m.group(2)), p50=float(m.group(3)), p95=float(m.group(4)), p99=float(m.group(5)))

def views(d):
    return sum((k6row(d, k) or {'rate': 0})['rate'] for k in ('read', 'rsc'))

def usage(d):
    """service -> (cores, mem avg MiB) over the run without the first 30 s and the last 15 s."""
    cpu, mem = collections.defaultdict(dict), collections.defaultdict(lambda: collections.defaultdict(int))
    for l in rd(d, 'samples.txt').splitlines():
        p = l.split()
        if len(p) != 4: continue
        ts, svc = int(p[0]), p[1]
        cpu[svc].setdefault(ts, 0); cpu[svc][ts] += int(p[2]); mem[svc][ts] += int(p[3])
    out = {}
    for svc in cpu:
        ts = sorted(cpu[svc]); ts = [t for t in ts if ts[0] + 30 <= t <= ts[-1] - 15] or ts
        if len(ts) < 2: continue
        out[svc] = ((cpu[svc][ts[-1]] - cpu[svc][ts[0]]) / 1e6 / (ts[-1] - ts[0]), sum(mem[svc][t] for t in ts) / len(ts) / 2**20)
    return out

def counters(d, f):
    r = {}
    for l in rd(d, f).splitlines():
        p = l.split()
        if p and p[0] == 'redis': k, val = p[1].split(':'); r['redis.' + k] = float(val)
        elif len(p) >= 2 and re.match(r'^(MAIN|SMA)\.', p[0]): r[p[0]] = float(p[1])
    return r

def deltas(d):
    c0, c1 = counters(d, 'counters0.txt'), counters(d, 'counters1.txt')
    return {k: c1[k] - c0.get(k, 0) for k in c1}

def varnish_ratio(d):
    dl = deltas(d); h, m = dl.get('MAIN.cache_hit', 0), dl.get('MAIN.cache_miss', 0)
    return 100 * h / (h + m) if h + m else None

def isr_ratio(d):
    dl = deltas(d); h, m = dl.get('redis.keyspace_hits', 0), dl.get('redis.keyspace_misses', 0)
    return 100 * h / (h + m) if h + m else None

def split(d):
    """Varnish hit share per kind from client.log (runs 2 and 3): html (documents of the store), api."""
    c = collections.defaultdict(collections.Counter)
    for l in rd(d, 'client.log').splitlines():
        p = l.split('|')
        if len(p) < 5: continue
        url = p[2]
        k = 'api' if url.startswith('/api/') else 'static' if url.startswith('/_next/') else ('rsc' if (p[1] not in ('', '-') or '_rsc=' in url) else 'html')
        c[k][p[0]] += 1
    r = {}
    for k in ('html', 'api'):
        n = sum(c[k].values())
        r[k] = 100 * c[k]['hit'] / n if n else None
    return r

def ramp(d):
    t = rd(d, 'k6.txt')
    m = re.search(r'max sustained ([\d.]+)', t)
    s = re.search(r'^\s*step \d+ \(40/s\)\s+\d+\s+[\d.]+\s+[\d.]+\s+([\d.]+)', t, re.M)
    return (float(m.group(1)) if m else None, float(s.group(1)) if s else None)

def fresh(d):
    t = rd(d, 'writes/k6.txt')
    m = re.search(r'freshness of the price: (\d+) samples, p50 (\d+) ms, p95 (\d+) ms', t)
    v = re.search(r'^verdict: (.*)$', t, re.M)
    c = re.search(r'NO MEASUREMENT: (\d+) catch-up writes', t)
    return (int(m.group(2)) / 1000 if m else None, int(m.group(3)) / 1000 if m else None, v.group(1) if v else '?', int(c.group(1)) if c else 0)

def metrics(run, v):
    D = RUNS[run][v]; out = {}
    w, c = D['warm'], D['cold']
    uw, uc = usage(w), usage(c)
    vw, vc = views(w), views(c)
    out['sklep, ms CPU/odsłonę (rozgrzany)'] = 1000 * uw['store'][0] / vw if 'store' in uw and vw else None
    out['sklep, ms CPU/odsłonę (zimny)'] = 1000 * uc['store'][0] / vc if 'store' in uc and vc else None
    for svc, name in (('store', 'sklep'), ('varnish', 'Varnish'), ('redis-cache', 'redis-cache')):
        out[f'RAM {name}, MiB (rozgrzany, średnia)'] = uw[svc][1] if svc in uw and (svc != 'redis-cache' or v != 'B') else None
    for row, name in (('read', 'HTML'), ('rsc', 'RSC')):
        r = k6row(w, row) or {}
        out[f'{name} p95 ms (rozgrzany)'] = r.get('p95'); out[f'{name} p99 ms (rozgrzany)'] = r.get('p99')
    mx, s40 = ramp(D['ramp'])
    out['maks. utrzymana przepustowość, it/s'] = mx; out['p95 na kroku 40 it/s, ms'] = s40
    out['Varnish hit/(hit+miss), % (rozgrzany)'] = varnish_ratio(w)
    sp = split(w) if run != '1' else {}
    out['Varnish HTML z cache, % odsłon HTML'] = sp.get('html') if v != 'A' else None
    out['Varnish API z cache, % żądań API'] = sp.get('api')
    out['ISR redis-cache trafienia, %'] = isr_ratio(w) if v != 'B' else None
    iv = INVAL_REDO.get((run, v), D['inval'])
    p50, p95, verdict, catch = fresh(iv)
    ok = verdict.startswith('a measurement')
    out['świeżość ceny p50 s'] = p50 if ok else None
    out['świeżość ceny p95 s'] = p95 if ok else None
    out['_inval'] = (p50, p95, verdict, catch, iv)
    return out

def fmt(x):
    if x is None: return '—'
    return f'{x:.0f}' if abs(x) >= 100 else f'{x:.1f}'.replace('.', ',')

all_m = {(r, v): metrics(r, v) for r in RUNS for v in 'ABC'}
keys = [k for k in all_m[('1', 'A')] if not k.startswith('_')]
for v in 'ABC':
    print(f'\n### {v}\n\n| | przebieg 1 | przebieg 2 | przebieg 3 | mediana | min | maks. | rozrzut | rozrzut % |\n|---|---|---|---|---|---|---|---|---|')
    for k in keys:
        vals = [all_m[(r, v)][k] for r in '123']
        got = [x for x in vals if x is not None]
        if not got: continue
        med = statistics.median(got); lo, hi = min(got), max(got)
        pct = f'{100 * (hi - lo) / med:.0f}%' if med else '—'
        print(f'| {k} | ' + ' | '.join(fmt(x) for x in vals) + f' | {fmt(med)} | {fmt(lo)} | {fmt(hi)} | {fmt(hi - lo)} | {pct if len(got) > 1 else "—"} |')
print('\n### Unieważnianie (werdykty)\n\n| wariant | przebieg | świeżość p50 / p95 s | werdykt writes.js | zapisy nadrabiane | katalog |\n|---|---|---|---|---|---|')
for v in 'ABC':
    for r in '123':
        p50, p95, verdict, catch, iv = all_m[(r, v)]['_inval']
        print(f'| {v} | {r} | {fmt(p50)} / {fmt(p95)} | {verdict[:90]} | {catch} | `{iv.replace(RR + "/", "").replace(R1 + "/", "run1/")}` |')
