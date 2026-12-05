import json, sys, statistics as st, collections
for f in sys.argv[1:]:
    d = json.load(open(f)); g = collections.defaultdict(list); bad = collections.Counter()
    for r in d["results"]:
        if r["status"] != 200 or (r["kind"] == "HIT" and r["cache"] not in ("HIT", None)) : bad[(r["type"], r["kind"], r["status"], r["cache"])] += 1
        g[(r["type"], r["kind"])].append(r)
    print(f.split("/")[-1], "idle %.3f" % d["idleCpuPerS"], dict(bad) if bad else "")
    for k in sorted(g):
        rs = g[k]; print("  %-9s %-4s cpu %6.1f wall %6.1f bytes %7d enc %s cache %s" % (k[0], k[1], st.median(x["cpuMs"] for x in rs), st.median(x["wallMs"] for x in rs), st.median(x["bytes"] for x in rs), rs[0]["enc"], collections.Counter(x["cache"] for x in rs).most_common(2)))
