#!/usr/bin/env python3
"""D15: accuracy of the three substring variants against PostgreSQL on the full server profile.

For every phrase: the exact number of `name ILIKE '%phrase%'` (the escaping of the panel: \\, % and _ are literal) against
`_count` of name.lc (keyword, lowercase), name_lower (native wildcard of the lowercased name) and name.ng (2-3-grams, phrase
by positions) on the temporary indexes; for phrases with at most SET_LIMIT hits also the sets of ids; for one phrase the walk
of all pages of 26 by search_after (no id twice, the same set); the bounded total of the first page (track_total_hits 10001).
Run from the worktree of the stack (docker compose exec):  d15-accuracy.py OUT_FILE [PHRASES_JSON]  (a JSON list replaces PHRASES)
"""
import json
import subprocess
import sys

SET_LIMIT = 200000
PHRASES = ["zzqqxx", "ravotar", "termos", "pro", "ka", "qx", "zx", "er", "#!#", "---", "a.b", "ab-cd", "bagażnik", "zupa",
           "rowerowa", "treningowe", "skała", "SKAŁA", "Skała", "nurkowania", "ŻÓŁ", "Łą", "%%", "_a", "a_", "\\\\", "a*b", "?",
           "  ", "pro ", " pro", "0,5", "1+", ": ", "-2", "x-"]
VARIANTS = {
    "keyword": ("d15-wc", lambda p: {"wildcard": {"name.lc": {"value": f"*{escape(p)}*"}}}),
    "wildcard": ("d15-wc", lambda p: {"wildcard": {"name_lower": {"value": f"*{escape(p.lower())}*"}}}),
    "ngram": ("d15-ng", lambda p: {"match_phrase": {"name.ng": p}}),
}


def escape(text):
    return "".join("\\" + c if c in "*?\\" else c for c in text)


def like(text):
    return "%" + "".join("\\" + c if c in "%_\\" else c for c in text) + "%"


def es(path, body):
    out = subprocess.run(["docker", "compose", "exec", "-T", "elasticsearch", "curl", "-s", "-H", "Content-Type: application/json",
                          f"localhost:9200{path}", "-d", json.dumps(body)], capture_output=True, text=True, check=True).stdout
    return json.loads(out)


def pg(sql, *params):
    literal = [("'" + p.replace("'", "''") + "'") for p in params]
    out = subprocess.run(["docker", "compose", "exec", "-T", "postgres", "psql", "-U", "shop", "-d", "shop", "-At", "-c", sql % tuple(literal)],
                         capture_output=True, text=True, check=True).stdout
    return [line for line in out.splitlines() if line]


def ids_of(index, query, size=5000):
    ids, after = [], None
    while True:
        body = {"size": size, "_source": False, "query": {"bool": {"filter": [query]}}, "sort": [{"id": "asc"}], "track_total_hits": False}
        if after:
            body["search_after"] = after
        hits = es(f"/{index}/_search", body)["hits"]["hits"]
        ids += [h["sort"][0] for h in hits]
        if len(hits) < size:
            return ids
        after = hits[-1]["sort"]


def main():
    lines, counts = [], {}
    phrases = json.load(open(sys.argv[2])) if len(sys.argv) > 2 else PHRASES
    for phrase in phrases:
        count = int(pg("select count(*) from catalog_product where name ilike %s", like(phrase))[0])
        counts[phrase] = count
        row = [f"{phrase!r:14} pg {count:8}"]
        reference = set(pg("select id from catalog_product where name ilike %s", like(phrase))) if count <= SET_LIMIT else None
        for name, (index, build) in VARIANTS.items():
            got = es(f"/{index}/_count", {"query": {"bool": {"filter": [build(phrase)]}}})["count"]
            mark = "=" if got == count else "DIFF"
            if reference is not None and got == count:
                mark = "=set" if set(ids_of(index, build(phrase))) == reference else "DIFF-set"
            bounded = es(f"/{index}/_search", {"size": 0, "track_total_hits": 10001, "query": {"bool": {"filter": [build(phrase)]}}})["hits"]["total"]
            expected = (min(count, 10001), "gte" if count > 10000 else "eq")
            bound = "ok" if (bounded["value"], bounded["relation"]) == expected or (count == 10001 and bounded["value"] == 10001) else f"bound {bounded}"
            row.append(f"{name} {got:8} {mark} {bound}")
        line = " | ".join(row)
        print(line, flush=True)
        lines.append(line)
    # The walk of all pages of 26 (the cursor of the panel) for the phrase with the most hits up to 5000.
    phrase = max((p for p, c in counts.items() if 0 < c <= 5000), key=lambda p: counts[p])
    for name, (index, build) in VARIANTS.items():
        seen, after, pages = [], None, 0
        while True:
            body = {"size": 26, "_source": False, "query": {"bool": {"filter": [build(phrase)]}}, "sort": [{"name.sort": "asc"}, {"id": "asc"}], "track_total_hits": False}
            if after:
                body["search_after"] = after
            hits = es(f"/{index}/_search", body)["hits"]["hits"]
            pages += 1
            seen += [h["_id"] for h in hits]
            if len(hits) < 26:
                break
            after = hits[-1]["sort"]
        reference = int(pg("select count(*) from catalog_product where name ilike %s", like(phrase))[0])
        line = f"walk {phrase} {name}: {pages} pages, {len(seen)} ids, {len(set(seen))} distinct, pg {reference}"
        print(line, flush=True)
        lines.append(line)
    with open(sys.argv[1], "w") as handle:
        handle.write("\n".join(lines) + "\n")


if __name__ == "__main__":
    main()
