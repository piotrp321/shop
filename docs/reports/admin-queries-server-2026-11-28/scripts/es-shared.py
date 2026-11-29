#!/usr/bin/env python3
"""PERF-7, one shared index of the shop and the panel: the product cases of P2 as queries of Elasticsearch on the existing
index, no reindex. The fields the panel would add do not exist yet, so the existing ones stand in for them:

  name.lc (keyword, lowercase only)  <- name.sort (keyword, lowercase + asciifolding): the same number of distinct terms
                                         (one per name), so `*phrase*` scans a terms dictionary of the same size
  name_order (ICU sort key, hex)      <- name.sort: a keyword sort with doc values
  updated_at (date)                   <- version (long, the time of the write of the document)
  has_images (boolean)                <- status = draft (200,061 products) for the 200,003 products without images: a term
                                         filter of the same selectivity; main_image is `enabled: false`, not searchable

The time is `took` of Elasticsearch (the hydration of a page from PostgreSQL is measured apart). Runs inside a container on
the network of the stack (Elasticsearch has no published port):

  es-shared.py probe --cases cases.json --out DIR       the 82 product cases, page 1 (with the bounded total) and page 2:
                                                        cold (caches of the index cleared) then 19 repeats, as P2
  es-shared.py load --cases cases.json --out DIR --seconds S [--rate 5] [--worst 8]
                                                        the panel load of P4 on Elasticsearch: the mix at RATE/s (open model)
                                                        and WORST threads looping the heaviest phrase cases
"""
import argparse
import json
import random
import statistics
import threading
import time
import unicodedata
import urllib.parse
import urllib.request

ES = "http://elasticsearch:9200"
INDEX = "products"
VARIANT = "proxy"


def call(method, path, body=None):
    data = None if body is None else json.dumps(body).encode()
    request = urllib.request.Request(ES + path, data=data, method=method, headers={"Content-Type": "application/json"})
    with urllib.request.urlopen(request, timeout=120) as response:
        return json.loads(response.read())


def fold(text):
    return "".join(c for c in unicodedata.normalize("NFKD", text.lower().replace("ł", "l")) if not unicodedata.combining(c))


def escape(text):
    return "".join("\\" + c if c in "*?\\" else c for c in text)


def phrase_query(phrase):
    # D15 variants on the temporary indexes: name.lc (keyword, lowercase normalizer, applied to the pattern too), name_lower
    # (native wildcard field of the lowercased name), name.ng (2-3-grams, phrase by positions); proxy: name.sort of the public index.
    if VARIANT == "keyword":
        return {"wildcard": {"name.lc": {"value": f"*{escape(phrase)}*"}}}
    if VARIANT == "wildcard":
        return {"wildcard": {"name_lower": {"value": f"*{escape(phrase.lower())}*"}}}
    if VARIANT == "ngram":
        return {"match_phrase": {"name.ng": phrase}}
    return {"wildcard": {"name.sort": {"value": f"*{escape(fold(phrase))}*"}}}


def case_query(path):
    params = dict(urllib.parse.parse_qsl(urllib.parse.urlparse(path).query))
    filters = []
    if "q" in params:
        filters.append(phrase_query(params["q"]))
    if "category" in params:
        filters.append({"term": {"category_ancestor_ids": params["category"]}})
    if "status" in params:
        filters.append({"term": {"status": params["status"]}})
    if params.get("images") == "none":
        filters.append({"term": {"status": "draft"}})
    sort = params.get("sort", "name")
    order = "desc" if sort.startswith("-") else "asc"
    field = "version" if "updatedAt" in sort else "name.sort"
    return {"query": {"bool": {"filter": filters}}, "sort": [{field: order}, {"id": order}]}


def search(base, after=None):
    body = {**base, "size": 26, "_source": False}
    if after is None:
        body["track_total_hits"] = 10001
    else:
        body["search_after"] = after
        body["track_total_hits"] = False
    result = call("POST", f"/{INDEX}/_search?request_cache=false", body)
    hits = result["hits"]["hits"]
    total = result["hits"].get("total")
    return result["took"], total, hits[-1]["sort"] if len(hits) == 26 else None


def product_cases(path):
    cases = json.load(open(path))
    cases = cases if isinstance(cases, list) else cases["cases"]
    return [c for c in cases if urllib.parse.urlparse(c["path"]).path.endswith("/admin/products")]


def probe(args):
    lines = []
    for case in product_cases(args.cases):
        base = case_query(case["path"])
        call("POST", f"/{INDEX}/_cache/clear")
        first, total, after = search(base)
        repeats = [search(base)[0] for _ in range(19)]
        page2 = None
        if after is not None:
            call("POST", f"/{INDEX}/_cache/clear")
            page2 = [search(base, after)[0] for _ in range(20)]
        shown = f"{total['value']}{'+' if total['relation'] == 'gte' else ''}"
        line = (f"{case['id']:42} p1 cold {first:5} ms max {max([first] + repeats):5} ms med {statistics.median(repeats):6.1f} ms"
                f" | p2 {'-' if page2 is None else f'max {max(page2):5} ms med {statistics.median(page2):6.1f} ms'} | total {shown}")
        print(line, flush=True)
        lines.append(line)
    with open(f"{args.out}/es-shared-probe-{VARIANT}.txt", "w") as handle:
        handle.write("\n".join(lines) + "\n")


def load(args):
    cases = [case_query(c["path"]) for c in product_cases(args.cases)]
    worst = [case_query(c["path"]) for c in product_cases(args.cases)
             if any(f"q={p}" in c["path"] for p in ("ka&", "er&", "pro&", "nurkowania&", "rowerowa&", "termos&"))]
    end = time.monotonic() + args.seconds
    times, errors, lock = {"mix": [], "worst": []}, [0], threading.Lock()

    def one(kind, base):
        try:
            took, _, after = search(base)
            values = [took]
            if after is not None and random.random() < 0.3:
                values.append(search(base, after)[0])
            with lock:
                times[kind].extend(values)
        except Exception:  # noqa: BLE001 - counted, the load goes on
            with lock:
                errors[0] += 1

    def worst_loop():
        while time.monotonic() < end:
            one("worst", random.choice(worst))

    threads = [threading.Thread(target=worst_loop) for _ in range(args.worst)]
    for thread in threads:
        thread.start()
    started, sent = time.monotonic(), 0
    while time.monotonic() < end:
        due = started + sent / args.rate
        if due > time.monotonic():
            time.sleep(due - time.monotonic())
        threading.Thread(target=one, args=("mix", random.choice(cases))).start()
        sent += 1
    for thread in threads:
        thread.join()
    time.sleep(5)
    summary = {"seconds": args.seconds, "rate": args.rate, "worst_threads": args.worst, "errors": errors[0]}
    for kind, values in times.items():
        if values:
            q = statistics.quantiles(values, n=100)
            summary[kind] = {"n": len(values), "p50": statistics.median(values), "p95": q[94], "max": max(values)}
    print(json.dumps(summary), flush=True)
    with open(f"{args.out}/es-shared-load-{VARIANT}.json", "w") as handle:
        json.dump(summary, handle)


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("mode", choices=["probe", "load"])
    parser.add_argument("--cases", required=True)
    parser.add_argument("--out", required=True)
    parser.add_argument("--seconds", type=int, default=180)
    parser.add_argument("--rate", type=float, default=5)
    parser.add_argument("--worst", type=int, default=8)
    parser.add_argument("--index", default="products")
    parser.add_argument("--variant", choices=["proxy", "keyword", "wildcard", "ngram"], default="proxy")
    args = parser.parse_args()
    global INDEX, VARIANT
    INDEX, VARIANT = args.index, args.variant
    probe(args) if args.mode == "probe" else load(args)


if __name__ == "__main__":
    main()
