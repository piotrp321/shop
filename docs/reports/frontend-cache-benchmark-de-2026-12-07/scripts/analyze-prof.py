"""Summary of a .cpuprofile: self time by function, by module (package / file) and inclusive time of the app's own code."""
import json, sys, re, collections
p = json.load(open(sys.argv[1]))
nodes = {n['id']: n for n in p['nodes']}
parent = {}
for n in p['nodes']:
    for c in n.get('children', []):
        parent[c] = n['id']
dt = collections.Counter()
samples, deltas = p['samples'], p['timeDeltas']
for s, d in zip(samples, deltas):
    dt[s] += d
total = sum(dt.values())

def module(cf):
    url = cf['url']
    if not url:
        return '(' + (cf['functionName'] or 'native') + ')'
    m = re.search(r'node_modules/((?:@[^/]+/)?[^/]+)(/dist/(?:compiled/)?([^/]+))?', url)
    if m:
        return m.group(1) + (('/' + m.group(3)) if m.group(3) and m.group(1) == 'next' else '')
    if url.startswith('node:'):
        return url
    m = re.search(r'\.next/server/(.*)', url)
    if m:
        return 'app:.next/server/' + re.sub(r'/[^/]+$', '/', m.group(1))[:60]
    return url[-60:]

byfn, bymod = collections.Counter(), collections.Counter()
for nid, t in dt.items():
    cf = nodes[nid]['callFrame']
    byfn[(cf['functionName'] or '(anonymous)', module(cf))] += t
    bymod[module(cf)] += t
# inclusive time per module (counted once per sample stack)
incl = collections.Counter()
for nid, t in dt.items():
    seen, x = set(), nid
    while x is not None:
        seen.add(module(nodes[x]['callFrame'])); x = parent.get(x)
    for m in seen:
        incl[m] += t
pct = lambda t: f"{100 * t / total:5.1f}%"
print(f"total sampled {total / 1e6:.1f} s")
print("\n== self time by module"); [print(pct(t), m) for m, t in bymod.most_common(22)]
print("\n== self time by function"); [print(pct(t), f, '|', m) for (f, m), t in byfn.most_common(30)]
print("\n== inclusive time by module"); [print(pct(t), m) for m, t in incl.most_common(25)]
