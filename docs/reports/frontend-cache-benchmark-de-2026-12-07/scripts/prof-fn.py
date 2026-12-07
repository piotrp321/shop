"""Inclusive and self time of named functions (names of 4+ characters, minified ones left out) of a .cpuprofile, with the file."""
import json, sys, collections, re
p = json.load(open(sys.argv[1])); nodes = {n['id']: n for n in p['nodes']}; par = {}
for n in p['nodes']:
    for c in n.get('children', []): par[c] = n['id']
dt = collections.Counter()
for s, d in zip(p['samples'], p['timeDeltas']): dt[s] += d
tot = sum(dt.values()); idle = sum(t for i, t in dt.items() if nodes[i]['callFrame']['functionName'] == '(idle)')
inc, slf = collections.Counter(), collections.Counter()
for nid, t in dt.items():
    seen, x = set(), nid
    while x is not None:
        cf = nodes[x]['callFrame']; k = (cf['functionName'], re.sub(r'.*/(node_modules/)?', '', cf['url'])[-50:])
        seen.add(k); x = par.get(x)
    for k in seen: inc[k] += t
    cf = nodes[nid]['callFrame']; slf[(cf['functionName'], re.sub(r'.*/(node_modules/)?', '', cf['url'])[-50:])] += t
busy = tot - idle
print(f"busy {busy/1e6:.1f} s of {tot/1e6:.1f} s; % of busy")
pat = re.compile(sys.argv[2]) if len(sys.argv) > 2 else None
for (f, u), t in inc.most_common(4000):
    if len(f) >= 4 and (pat is None or pat.search(f + ' ' + u)) and not f.startswith('('):
        print(f"{100*t/busy:5.1f}% incl {100*slf[(f,u)]/busy:4.1f}% self  {f} | {u}")
