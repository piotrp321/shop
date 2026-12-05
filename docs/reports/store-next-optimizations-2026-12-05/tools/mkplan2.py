import json, re, random, urllib.parse, sys
html = open(sys.argv[1], encoding="utf-8").read() + open(sys.argv[2], encoding="utf-8").read()
rnd = random.Random(int(sys.argv[4]))
cats = sorted(set(re.findall(r'href="(/c/[a-z0-9-]+/[a-z0-9/-]+)"', html))); rnd.shuffle(cats)
prods = sorted(set(re.findall(r'(/p/[a-z0-9-]+)', html))); rnd.shuffle(prods)
depts = sorted(set(re.findall(r'href="(/c/[a-z0-9-]+)"', html)))
phrases = ["buty","kurtka","namiot","plecak","rower","kask","rękawice","spodnie","bluza","czapka"]; rnd.shuffle(phrases)
base = rnd.randint(40, 400)
sets = {"home": ["/"]*3, "category": cats[:10], "search": [f"/szukaj?q={urllib.parse.quote(p)}" for p in phrases],
        "filtered": [f"{depts[i % len(depts)]}?o=Kolor:czarne&cena-od={base+i}" for i in range(10)], "product": prods[:10]}
plan = []
for t, urls in sets.items():
    for u in urls:
        plan.append({"type": t, "kind": "MISS", "path": u}); plan.append({"type": t, "kind": "HIT", "path": u})
json.dump(plan, open(sys.argv[3], "w"))
print({k: len(v) for k, v in sets.items()})
