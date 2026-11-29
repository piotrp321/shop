#!/usr/bin/env python3
"""Compares two results.json of p2-http.py: per group the count of measurements, those over 2000 ms or not 200, those over
500 ms, the median of the first runs and the maximum; then the cases over 500 ms of the second file.

  p2-compare.py BEFORE.json AFTER.json
"""
import json
import statistics
import sys


def load(path):
    rows = json.load(open(path))
    return {(r["id"], r["page"]): r for r in rows}


def summary(rows):
    groups = {}
    for r in rows.values():
        g = groups.setdefault(r["group"], {"n": 0, "bad": 0, "over500": 0, "first": [], "max": 0.0})
        g["n"] += 1
        ms = [run["ms"] for run in r["runs"]]
        bad = any(run["status"] != 200 for run in r["runs"]) or max(ms) > 2000
        g["bad"] += bad
        g["over500"] += max(ms) > 500
        g["first"].append(ms[0])
        g["max"] = max(g["max"], max(ms))
    return groups


before, after = load(sys.argv[1]), load(sys.argv[2])
sb, sa = summary(before), summary(after)
print("| Grupa | Pomiary (przed / po) | > 2000 ms albo nie 200 (przed / po) | > 500 ms (przed / po) | Mediana pierwszego (przed / po) | Maks. (przed / po) |")
print("|---|---|---|---|---|---|")
total = {"nb": 0, "na": 0, "bb": 0, "ba": 0, "ob": 0, "oa": 0}
for name in sorted(set(sb) | set(sa)):
    b, a = sb.get(name), sa.get(name)
    f = lambda g, k: g[k] if g else 0
    med = lambda g: f"{statistics.median(g['first']):.0f}" if g else "-"
    mx = lambda g: f"{g['max']:.0f}" if g else "-"
    print(f"| {name} | {f(b,'n')} / {f(a,'n')} | {f(b,'bad')} / {f(a,'bad')} | {f(b,'over500')} / {f(a,'over500')} | {med(b)} / {med(a)} ms | {mx(b)} / {mx(a)} ms |")
    total["nb"] += f(b, "n"); total["na"] += f(a, "n"); total["bb"] += f(b, "bad"); total["ba"] += f(a, "bad"); total["ob"] += f(b, "over500"); total["oa"] += f(a, "over500")
print(f"| razem | {total['nb']} / {total['na']} | {total['bb']} / {total['ba']} | {total['ob']} / {total['oa']} | | |")
print()
print("Po zmianie, przypadki z maksimum ponad 500 ms albo statusem innym niż 200:")
for key, r in sorted(after.items()):
    ms = [run["ms"] for run in r["runs"]]
    statuses = sorted({run["status"] for run in r["runs"]})
    if max(ms) > 500 or statuses != [200]:
        print(f"- {r['id']} strona {r['page']}: pierwszy {ms[0]:.0f} ms, maks. {max(ms):.0f} ms, statusy {statuses}, `{r['path']}`")
