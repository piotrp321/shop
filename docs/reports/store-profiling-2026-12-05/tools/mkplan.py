"""Builds the request plans (batch expressions) from the collected pages of a store.

python3 mkplan.py <pages dir> <out dir> <host header> [settle ms]
Writes: A.js (numbers pass: per URL a MISS then an immediate HIT, all types) and B-<type>-<miss|hit>.js (profile passes).
"""
import urllib.parse, glob, json, os, random, re, sys

pages, out, host = sys.argv[1], sys.argv[2], sys.argv[3]
settle = int(sys.argv[4]) if len(sys.argv) > 4 else 300
html = "".join(open(f, encoding="utf-8").read() for f in sorted(glob.glob(os.path.join(pages, "*.html"))))
cats = sorted(set(re.findall(r'href="(/c/[a-z0-9-]+/[a-z0-9/-]+)"', html)))
prods = sorted(set(re.findall(r'(/p/[a-z0-9-]+)', html)))
depts = sorted(set(re.findall(r'href="(/c/[a-z0-9-]+)"', html)))
rnd = random.Random(int(sys.argv[5]) if len(sys.argv) > 5 else 1205)
rnd.shuffle(cats); rnd.shuffle(prods)
phrases = ["buty", "kurtka", "namiot", "plecak", "rower", "kask", "rękawice", "spodnie", "bluza", "czapka",
           "piłka", "deska", "narty", "kijki", "koszulka", "skarpety", "torba", "okulary", "zegarek", "bidon"]
rnd.shuffle(phrases)
base = rnd.randint(40, 400)
q = lambda s: s.replace(" ", "+")
sets = {
    "home": ["/" for _ in range(6)],
    "category": cats[:20],
    "search": [f"/szukaj?q={urllib.parse.quote(p)}" for p in phrases],
    "filtered": [f"{depts[i % len(depts)]}?o=Kolor:czarne&cena-od={base + i}" for i in range(20)],
    "product": prods[:20],
}
os.makedirs(out, exist_ok=True)
tpl = open(os.path.join(os.path.dirname(__file__), "batch.template.js"), encoding="utf-8").read()

def write(name, plan):
    expr = tpl.replace("__PLAN__", json.dumps(plan, ensure_ascii=False)).replace("__SETTLE__", str(settle)).replace("__HOST__", json.dumps(host))
    open(os.path.join(out, name), "w", encoding="utf-8").write(expr)

# Pass A: first half of each set; MISS then HIT. Home: an entry is gone 6 s after its last render, so wait 7 s.
plan_a = []
for kind, urls in sets.items():
    for u in urls[: (3 if kind == "home" else 10)]:
        plan_a.append({"type": kind, "expect": "MISS", "path": u, "gapMs": 7000 if kind == "home" else 0})
        plan_a.append({"type": kind, "expect": "HIT", "path": u, "gapMs": 0})
write("A.js", plan_a)
# Pass B: second half; a profile of the MISS batch, then a profile of the HIT batch of the same URLs.
for kind, urls in sets.items():
    part = urls[3:6] if kind == "home" else urls[10:20]
    write(f"B-{kind}-miss.js", [{"type": kind, "expect": "MISS", "path": u, "gapMs": 7000 if kind == "home" else 0} for u in part])
    write(f"B-{kind}-hit.js", [{"type": kind, "expect": "HIT", "path": u, "gapMs": 0} for u in part] * 2)
json.dump(sets, open(os.path.join(out, "sets.json"), "w"), ensure_ascii=False, indent=1)
print({k: len(v) for k, v in sets.items()}, len(plan_a))
