#!/usr/bin/env python3
"""Probe of PERF-7 on the server profile: can the existing public index answer the phrase cases of the panel list?

A substring of the name as a case-insensitive `wildcard` on `name.sort` (keyword, lowercase + asciifolding), the sort
`name.sort, id`, the bounded total (track_total_hits 10001), with the filters the index has (category subtree, status,
no main image). No reindex, no change of the index. `took` of Elasticsearch is the time; the first run follows a clear of
the caches of the index (request, query, fielddata), the next five are repeated. Then the impact on the shop: the latency
of the public search `/api/v1/products?q=...` alone and while one client loops the panel probes.

  es-probe.py --out DIR --api http://localhost:28302 --department ID      (from the worktree of the stack)
"""
import argparse
import json
import statistics
import subprocess
import threading
import time
import unicodedata
import urllib.request

PHRASES = ["nurkowania", "rowerowa", "termos", "treningowe", "zupa", "bagażnik", "pro", "ka", "er", "qx", "#!#", "---", "ravotar"]


def es(path, body=None):
    cmd = ["docker", "compose", "exec", "-T", "elasticsearch", "curl", "-s", "-H", "Content-Type: application/json", f"localhost:9200{path}"]
    if body is not None:
        cmd += ["-d", json.dumps(body)]
    return json.loads(subprocess.run(cmd, capture_output=True, text=True, check=True).stdout)


def fold(text):
    return "".join(c for c in unicodedata.normalize("NFKD", text.lower().replace("ł", "l")) if not unicodedata.combining(c))


def escape(text):
    return "".join("\\" + c if c in "*?\\" else c for c in text)


def query(phrase, extra=None, after=None):
    filters = [{"wildcard": {"name.sort": {"value": f"*{escape(fold(phrase))}*"}}}] + (extra or [])
    body = {"size": 26, "_source": False, "track_total_hits": 10001, "query": {"bool": {"filter": filters}},
            "sort": [{"name.sort": "asc"}, {"id": "asc"}]}
    if after:
        body["search_after"] = after
    return body


def timed(body):
    result = es("/products/_search", body)
    hits = result["hits"]["hits"]
    return result["took"], result["hits"]["total"], hits[-1]["sort"] if len(hits) == 26 else None


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--out", required=True)
    parser.add_argument("--api", required=True)
    parser.add_argument("--department", required=True)
    args = parser.parse_args()
    variants = {
        "phrase": None,
        "dept+phrase": [{"bool": {"should": [{"term": {"category_ids": args.department}}, {"term": {"category_ancestor_ids": args.department}}]}}],
        "drafts+phrase": [{"term": {"status": "draft"}}],
        "no-image+phrase": [{"bool": {"must_not": [{"exists": {"field": "main_image"}}]}}],
    }
    lines = []
    for phrase in PHRASES:
        for name, extra in variants.items():
            es("/products/_cache/clear", {})
            cold, total, after = timed(query(phrase, extra))
            warm = [timed(query(phrase, extra))[0] for _ in range(5)]
            page2 = timed(query(phrase, extra, after))[0] if after else None
            line = f"{phrase} | {name} | cold {cold} ms | repeated max {max(warm)} ms | page2 {page2} ms | total {total['value']}{'+' if total['relation'] == 'gte' else ''}"
            print(line, flush=True)
            lines.append(line)

    def public(n):
        times = []
        for i in range(n):
            start = time.perf_counter()
            with urllib.request.urlopen(f"{args.api}/api/v1/products?q={['termos', 'plecak', 'namiot', 'rower'][i % 4]}", timeout=60) as response:
                response.read()
            times.append((time.perf_counter() - start) * 1000)
        return times

    base = public(60)
    stop = threading.Event()

    def panel():
        while not stop.is_set():
            for phrase in ["rowerowa", "nurkowania", "termos", "treningowe"]:
                es("/products/_search", query(phrase))

    worker = threading.Thread(target=panel)
    worker.start()
    loaded = public(60)
    stop.set()
    worker.join()
    for label, times in (("public search alone", base), ("public search + 1 panel client", loaded)):
        q = statistics.quantiles(times, n=20)
        line = f"{label}: p50 {statistics.median(times):.0f} ms, p95 {q[18]:.0f} ms, max {max(times):.0f} ms (n={len(times)})"
        print(line, flush=True)
        lines.append(line)
    with open(f"{args.out}/es-probe.txt", "w") as handle:
        handle.write("\n".join(lines) + "\n")


if __name__ == "__main__":
    main()
