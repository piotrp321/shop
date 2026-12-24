#!/usr/bin/env python3
"""GET-only measurement of the cold and warm catalog path (performance program, PERF-0: W1–W4, W8).

Runs on the host (Python 3 standard library and curl), reads only, so it can point at worf.pl. One curl per request, a new
connection every time, so every sample carries the same network cost.

  baseline.py urls  API STORE OUT.json [--listings N] [--products N] [--seed S]
  baseline.py run   URLS.json OUT.jsonl --mode single
  baseline.py run   URLS.json OUT.jsonl --mode open  --rate R --duration S [--kinds k1,k2] [--target store|api] [--reuse N | --fit]
  baseline.py run   URLS.json OUT.jsonl --mode burst --n N [--rounds 3] [--pause 90] [--kinds k1,k2]
  baseline.py report OUT.jsonl
  baseline.py unit  DIR

urls draws the mix from the data and saves it; a comparison before and after a change runs the same saved list (run reads
it in its order, so the same --mode and options send the same addresses). A list used before is cold again only once its
entries left the caches: an API listing stays 60 s in Varnish, a store page as long as its TTL in Varnish (24 h for a product
page and a category listing, 30 s for the home page and the search, until a purge); every sample shows its cache state, so a reused list that is still warm is
seen in the report, never counted as cold. Listings: the home page, departments and their deep pages
(2–200), leaves, phrases, filters (option, price, availability, sort) and deep pages, as store pages and as API calls;
product pages as store pages and API calls. Reading the data touches only listings with perPage=48 (60 s in Varnish), the
category tree and the sitemap files of the store (/sitemap.xml and the chunk files), never a product page of the mix.

run, single: every address once (cold), then at once again (warm). open: an open model, requests leave at a constant rate
whatever the earlier ones do, each address used once (with --reuse N the first N addresses in turn, the warm path: the cache
hit of the unit cost; with --fit at most as many requests as the list has addresses, so the run ends with the list); a request that left more than 100 ms late is a failure; the run stops
sending once more than 20% of at least 20 finished requests failed (exit 1). burst: N
addresses released together, rounds apart. Every sample keeps the status, the curl timings (DNS, TCP connect, TLS, first
byte, total), the cache headers and the contract check.

A sample counts only as a full response: 2xx and the contract (API listing: items, total; API facets: options, brands,
parameters; API and store suggestions: products, categories; API similar products: items; API product: id; store
listing: the product grid or the empty result and the price facet; store product: JSON-LD of the product). Its cache state
is from the headers of its own target: hit when X-Cache or cf-cache-status says HIT or STALE; miss only when X-Cache of
Varnish in front of the target says MISS (the API, and the store in the cluster); otherwise unconfirmed (a store reached
without Varnish names no state).
report gives every non-warm label one row per target, kind and state (W1 holds for every kind of address apart): only the miss rows
are evidence of the cold path (W1, W3); hit and unconfirmed rows are shown, never counted as cold. The column p99_basis says whether
the p99 of a row rests on 1000 full samples (1000+) or only on the whole run (whole-run-<n>).

Network estimate: the TCP connect time is one round trip; the time to the first byte minus the TLS end and one round trip
is the estimated server time. Both are estimates, reported next to the client times, never instead of them.

unit: the table of the unit cost (docs/features/performance-program/spec.md, "Koszt jednostkowy") from the counters that
load/unit-cost.sh saved around every row in DIR/<row>/{before,after}/ (pg.txt, es.json, redis.txt, caddy.txt, varnish.txt and
cpu.txt or cpu.prom) with DIR/<row>/views.json; writes DIR/unit.md and DIR/unit.json. Every figure is the difference of the
counters divided by the views of the row, less the background of the row idle (the counters of the stack without traffic, per
second of the row).

Exit codes: 0 done; 1 the run had failures (the samples are written); 2 wrong arguments, a missing file, the API down or
returning no data.
"""
import argparse
import gzip
import json
import os
import random
import re
import statistics
import subprocess
import sys
import tempfile
import threading
import time
import urllib.error
import urllib.parse
import urllib.request

UA = "perf-0-baseline"
STORE_SORTS = {"nazwa": "name", "cena-rosnaco": "price_asc", "cena-malejaco": "price_desc"}
CURL_FORMAT = "%{http_code} %{time_namelookup} %{time_connect} %{time_appconnect} %{time_starttransfer} %{time_total} %{size_download}"
HEADERS = ("x-cache", "cf-cache-status", "cache-control", "age")


def fail(message):
    print(f"baseline: {message}", file=sys.stderr)
    sys.exit(2)


def api_json(api, path, required=True):
    request = urllib.request.Request(api + path, headers={"User-Agent": UA, "Accept": "application/json"})
    try:
        with urllib.request.urlopen(request, timeout=60) as response:
            return json.load(response)
    except (urllib.error.URLError, TimeoutError, ValueError) as error:
        if required:
            fail(f"GET {api}{path} failed: {error}")
        # A sampled listing that fails is a finding, not a reason to lose the whole list of addresses.
        print(f"baseline: skipped, GET {api}{path} failed: {error}", file=sys.stderr)
        return None


def sitemap_text(base, path):
    """The text of a file of the sitemap of the store (gzip XML, unpacked here when the answer says so)."""
    request = urllib.request.Request(base + path, headers={"User-Agent": UA, "Accept-Encoding": "gzip"})
    try:
        with urllib.request.urlopen(request, timeout=60) as response:
            body = response.read()
            if response.headers.get("Content-Encoding") == "gzip":
                body = gzip.decompress(body)
            return body.decode("utf-8")
    except (urllib.error.URLError, TimeoutError, OSError, ValueError) as error:
        fail(f"GET {base}{path} failed: {error}")


def sitemap_chunks(base):
    """The keys of the chunk files of the products, from the index /sitemap.xml."""
    return re.findall(r"/sitemaps/products/([A-Za-z0-9_-]+)\.xml", sitemap_text(base, "/sitemap.xml"))


def sitemap_products(base, key):
    """The (public id, path /p<id>-<slug>) of the products of a chunk file."""
    paths = re.findall(r"<loc>(?:https?://[^/<]+)?(/p(\d+)-[^<]+)</loc>", sitemap_text(base, f"/sitemaps/products/{key}.xml"))
    return [(int(public_id), urllib.parse.unquote(path)) for path, public_id in paths]


def nodes_of(tree, depth=1):
    for node in tree:
        children = node.get("children") or []
        yield {"id": node["id"], "path": node["path"], "depth": depth, "leaf": not children}
        yield from nodes_of(children, depth + 1)


def words_of(name):
    words = [w for w in name.lower().replace(",", " ").replace(".", " ").replace("-", " ").split() if len(w) >= 4]
    return words[:1] + ([" ".join(words[:2])] if len(words) >= 2 else [])


def build_urls(args):
    rng = random.Random(args.seed)
    nodes = list(nodes_of(api_json(args.api, "/api/v1/categories")))
    if not nodes:
        fail("the API returned no categories; is the data loaded?")
    departments = [n for n in nodes if n["depth"] == 1]
    leaves = [n for n in nodes if n["leaf"]]
    phrases, options, price = set(), set(), None
    # The phrases come from the names of the products of the sampled categories: a longer list reads more of them (50 listings each).
    for node in rng.sample(nodes, min(max(10, args.listings // 50), len(nodes))):
        listing = api_json(args.api, f"/api/v1/products?category={node['id']}&perPage=48", required=False)
        if listing is None:
            continue
        for item in listing.get("items", []):
            phrases.update(words_of(item["name"]))
        facets = api_json(args.api, f"/api/v1/product-facets?category={node['id']}", required=False) or {}
        for axis in facets.get("options") or []:
            options.update(f"{axis['axis']}:{value['value']}" for value in axis["values"])
        if facets.get("price"):
            p = facets["price"]
            price = p if price is None else {"min": min(price["min"], p["min"]), "max": max(price["max"], p["max"])}
    if not phrases:
        fail("the sampled categories have no products; is the data loaded?")
    phrases, options = sorted(phrases), sorted(options)

    entries, seen = [], set()

    def add(kind, store_path, api_path):
        if store_path in seen:
            return False
        seen.add(store_path)
        entries.append({"kind": kind, "target": "store", "path": store_path})
        entries.append({"kind": kind, "target": "api", "path": api_path})
        return True

    def join(base, part):
        return base + ("&" if "?" in base else "?") + part

    page_counts = {}

    def page_count(phrase):
        """The pages the search of a phrase has (`pageCount` of the API); a page past it is a 404 of the store."""
        if phrase not in page_counts:
            first = api_json(args.api, f"/api/v1/products?q={phrase}", required=False)
            page_counts[phrase] = int((first or {}).get("pageCount") or 0)
        return page_counts[phrase]

    def listing(kind):
        page = rng.randint(2, 200) if kind.endswith("deep") and kind != "phrase_deep" else 1
        node = rng.choice(departments if kind.startswith("department") else leaves)
        if kind.startswith("home"):
            return (f"/{page}" if page > 1 else "/"), f"/api/v1/products?page={page}"
        if kind.startswith(("department", "leaf")) and not kind.endswith("filter"):
            suffix = f"/{page}" if page > 1 else ""
            return f"/{node['path']}{suffix}", f"/api/v1/products?category={node['id']}" + (f"&page={page}" if page > 1 else "")
        if kind == "leaf_filter":
            store, api = f"/{node['path']}", f"/api/v1/products?category={node['id']}"
        else:
            phrase = urllib.parse.quote(rng.choice(phrases), safe="-_.!~*'()")
            store, api = f"/szukaj/{phrase}", f"/api/v1/products?q={phrase}"
        if kind == "phrase":
            return store, api
        if kind == "phrase_deep":
            pages = page_count(phrase)
            if pages < 2:
                return None
            page = rng.randint(2, min(5, pages))
            return f"{store}/{page}", join(api, f"page={page}")
        choices = ["available"] + (["option"] if options else []) + (["price"] if price else []) + ([] if kind == "leaf_filter" else ["sort"])
        choice = rng.choice(choices)
        if choice == "option":
            option = urllib.parse.quote(rng.choice(options))
            return join(store, f"o={option}"), join(api, f"option={option}")
        if choice == "price":
            span = price["max"] - price["min"]
            low = price["min"] + int(span * rng.uniform(0, 0.3))
            high = low + int(span * rng.uniform(0.05, 0.3))
            return join(store, f"cena-od={low // 100}&cena-do={high // 100}"), join(api, f"priceMin={low // 100 * 100}&priceMax={high // 100 * 100}")
        if choice == "available":
            return join(store, "dostepne=1"), join(api, "available=true")
        sort = rng.choice(list(STORE_SORTS))
        return join(store, f"sort={sort}"), join(api, f"sort={STORE_SORTS[sort]}")

    kinds = ["home", "home_deep", "department", "department_deep", "leaf", "leaf_filter", "phrase", "phrase_deep", "phrase_filter"]
    attempts = 0
    made = 0
    while made < args.listings and attempts < args.listings * 20:
        kind = kinds[attempts % len(kinds)]
        attempts += 1
        address = listing(kind)
        made += add(kind, *address) if address else 0
    if made < args.listings:
        fail(f"only {made} different listings of {args.listings} after {attempts} tries; the data has too few categories or phrases")

    chunks = sitemap_chunks(args.store)
    if not chunks:
        fail("the sitemap has no product chunks")
    products = set()
    for key in rng.sample(chunks, min(len(chunks), max(1, args.products // 50))):
        items = sitemap_products(args.store, key)
        products.update(rng.sample(items, min(len(items), 50)))
    for public_id, path in sorted(products)[: args.products]:
        add("product", urllib.parse.quote(path), f"/api/v1/products/{public_id}")

    rng.shuffle(entries)
    result = {"api": args.api, "store": args.store, "seed": args.seed, "created": now(), "entries": entries}
    with open(args.out, "w") as file:
        json.dump(result, file, indent=1)
    counts = {}
    for e in entries:
        counts[e["kind"]] = counts.get(e["kind"], 0) + 1
    print(f"{len(entries)} addresses: {counts}")


def now():
    return time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime())


def contract(entry, body):
    try:
        if entry["target"] == "api" or entry["path"].startswith("/api/"):
            data = json.loads(body)
            if entry["kind"] == "product":
                return "id" in data
            path = entry["path"]
            if path.startswith("/api/v1/product-facets"):
                return all(isinstance(data.get(key), list) for key in ("options", "brands", "parameters"))
            if path.startswith(("/api/v1/search-suggestions", "/api/search-suggestions")):
                return isinstance(data.get("products"), list) and isinstance(data.get("categories"), list)
            if path.endswith("/similar") or "/similar?" in path:
                return isinstance(data.get("items"), list)
            return isinstance(data.get("items"), list) and isinstance(data.get("total"), int)
        text = body.decode("utf-8", "replace")
        if entry["kind"] == "product":
            return '"@type":"Product"' in text.replace(" ", "")
        return ('data-testid="product-grid"' in text or "Nie znaleźliśmy produktów" in text) and "Cena (zł)" in text
    except (ValueError, AttributeError):
        return False


def fetch(base, entry, label, scheduled=None):
    started = time.monotonic()
    with tempfile.NamedTemporaryFile() as body, tempfile.NamedTemporaryFile(mode="r") as heads:
        done = subprocess.run(
            ["curl", "-s", "-m", "60", "-A", UA, "-H", "Accept-Encoding: gzip", "--compressed", "-o", body.name, "-D", heads.name,
             "-w", CURL_FORMAT, base + entry["path"]], capture_output=True, text=True)
        parts = done.stdout.split()
        headers = {}
        for line in heads.read().splitlines():
            name, _, value = line.partition(":")
            if name.strip().lower() in HEADERS:
                headers[name.strip().lower()] = value.strip()
        content = body.read()
    sample = {"label": label, "kind": entry["kind"], "target": entry["target"], "path": entry["path"], "at": now(), "headers": headers}
    if scheduled is not None:
        sample["late"] = round(started - scheduled, 3)
    if len(parts) != 7:
        return {**sample, "status": 0, "ok": False, "error": done.stderr.strip()[:200] or f"curl exit {done.returncode}"}
    status = int(parts[0])
    dns, connect, tls, ttfb, total = (float(p) for p in parts[1:6])
    rtt = connect - dns
    sample.update({"status": status, "dns": dns, "connect": connect, "tls": tls, "ttfb": ttfb, "total": total, "bytes": int(parts[6]),
                   "rtt": round(rtt, 4), "server_est": round(max(0.0, ttfb - max(tls, connect) - rtt), 4)})
    sample["ok"] = 200 <= status < 300 and contract(entry, content) and (scheduled is None or sample["late"] <= 0.1)
    return sample


def run(args):
    try:
        with open(args.urls) as file:
            urls = json.load(file)
    except (OSError, ValueError) as error:
        fail(f"cannot read {args.urls}: {error}")
    kinds = set(args.kinds.split(",")) if args.kinds else None
    entries = [e for e in urls["entries"] if kinds is None or e["kind"] in kinds]
    if args.target:
        entries = [e for e in entries if e["target"] == args.target]
    if not entries:
        fail("no addresses of the given kinds and target")
    base = {"api": urls["api"], "store": urls["store"]}
    lock, samples = threading.Lock(), []
    meta = {"mode": args.mode, "started": now(), "planned": None, "sent": 0, "aborted": None, "rate": args.rate, "duration": args.duration}
    clock = time.monotonic()

    def record(sample):
        with lock:
            samples.append(sample)
            out.write(json.dumps(sample, ensure_ascii=False) + "\n")
            out.flush()

    with open(args.out, "a") as out:
        if args.mode == "single":
            meta["planned"] = 2 * len(entries)
            for entry in entries:
                record(fetch(base[entry["target"]], entry, "cold"))
                record(fetch(base[entry["target"]], entry, "warm"))
        elif args.mode == "open":
            if not args.rate or not args.duration:
                fail("open needs --rate and --duration")
            count = int(args.rate * args.duration)
            meta["planned"] = count
            if args.reuse:
                # The warm path: the first --reuse addresses in turn, as many requests as the rate and the length give.
                entries = [entries[i % min(args.reuse, len(entries))] for i in range(count)]
            if args.fit and not args.reuse:
                # As many as the list has, at most rate x duration: a kind with few addresses (the home page, the departments) ends sooner.
                count = min(count, len(entries))
                meta["planned"] = count
            if count > len(entries):
                fail(f"open needs {count} unused addresses, the list has {len(entries)}; run urls with more --listings")
            threads, start = [], time.monotonic() + 1
            for i, entry in enumerate(entries[:count]):
                at = start + i / args.rate
                time.sleep(max(0.0, at - time.monotonic()))
                with lock:
                    failed = sum(1 for s in samples if not s["ok"])
                    done_count = len(samples)
                if done_count >= 20 and failed > 0.2 * done_count:
                    print(f"baseline: stopped after {i} of {count} requests: {failed} of {done_count} finished ones failed (more than 20%)", file=sys.stderr)
                    meta["aborted"] = f"stopped after {i} of {count} requests: {failed} of {done_count} finished ones failed (more than 20%)"
                    break
                thread = threading.Thread(target=lambda e=entry, a=at: record(fetch(base[e["target"]], e, f"open-{args.rate}", a)))
                thread.start()
                threads.append(thread)
                meta["sent"] = len(threads)
                meta.setdefault("first_send", time.monotonic())
                meta["last_send"] = time.monotonic()
            for thread in threads:
                thread.join()
        else:
            meta["planned"] = (args.n or 0) * args.rounds
            if not args.n or args.n * args.rounds > len(entries):
                fail(f"burst needs --n and {args.n} x {args.rounds} unused addresses, the list has {len(entries)}")
            for round_no in range(args.rounds):
                chosen = entries[round_no * args.n:(round_no + 1) * args.n]
                barrier = threading.Barrier(len(chosen))

                def go(entry):
                    barrier.wait()
                    record(fetch(base[entry["target"]], entry, f"burst-{args.n}-r{round_no + 1}"))

                threads = [threading.Thread(target=go, args=(e,)) for e in chosen]
                for thread in threads:
                    thread.start()
                for thread in threads:
                    thread.join()
                if round_no + 1 < args.rounds:
                    time.sleep(args.pause)
    failures = sum(1 for s in samples if not s["ok"])
    meta["finished"] = len(samples)
    if args.mode != "open":
        meta["sent"] = len(samples)
    meta["failures"] = failures
    meta["by_status"] = {}
    for s in samples:
        key = str(s["status"]) if s.get("status") else f"error:{s.get('error', 'unknown')[:40]}"
        meta["by_status"][key] = meta["by_status"].get(key, 0) + 1
    meta["late_over_100ms"] = sum(1 for s in samples if s.get("late", 0) > 0.1)
    meta["wall_seconds"] = round(time.monotonic() - clock, 1)
    if meta.get("first_send") is not None and meta["sent"] > 1 and meta["last_send"] > meta["first_send"]:
        meta["achieved_send_rate"] = round((meta["sent"] - 1) / (meta["last_send"] - meta["first_send"]), 2)
    meta.pop("first_send", None)
    meta.pop("last_send", None)
    if meta["planned"] is not None and meta["sent"] < meta["planned"] and not meta["aborted"]:
        meta["aborted"] = f"sent {meta['sent']} of {meta['planned']} planned requests"
    with open(args.out + ".meta.json", "w") as file:
        json.dump(meta, file)
    print(f"{len(samples)} samples, {failures} failures, written to {args.out}")
    if meta["aborted"]:
        print(f"baseline: ABORTED: {meta['aborted']}")
    sys.exit(1 if failures or meta["aborted"] else 0)


def pct(values, p):
    values = sorted(values)
    return round(values[min(len(values) - 1, int(round(p / 100 * (len(values) - 1))))], 3) if values else None


def cache_state(sample):
    heads = sample["headers"]
    if any(heads.get(h, "").upper().startswith(("HIT", "STALE")) for h in ("x-cache", "cf-cache-status")):
        return "hit"
    return "miss" if heads.get("x-cache", "").upper().startswith("MISS") else "unconfirmed"


def report(args):
    groups = {}
    try:
        with open(args.samples) as file:
            for line in file:
                s = json.loads(line)
                cache = "any" if s["label"] == "warm" else cache_state(s)
                groups.setdefault((s["label"], s["target"], s["kind"], cache), []).append(s)
    except (OSError, ValueError, KeyError) as error:
        fail(f"cannot read {args.samples}: {error}")
    # One row per cache state of a non-warm label: only cache=miss is evidence of the cold path; hit and unconfirmed are not.
    # measure.sh copies the meta file of <stage>.jsonl as <stage>.meta.json (the awk of wait_job): look for that name too.
    meta_path = next((path for path in (args.samples + ".meta.json", os.path.splitext(args.samples)[0] + ".meta.json") if os.path.exists(path)),
                     args.samples + ".meta.json")
    try:
        with open(meta_path) as file:
            meta = json.load(file)
        print(f"run: mode={meta['mode']} planned={meta['planned']} sent={meta['sent']} finished={meta['finished']} failures={meta['failures']} "
              f"late_over_100ms={meta['late_over_100ms']} wall_s={meta['wall_seconds']}"
              + (f" target_rate={meta['rate']} achieved_send_rate={meta.get('achieved_send_rate')}" if meta.get("rate") else "")
              + f" by_status={meta['by_status']}")
        if meta["aborted"]:
            print(f"run: ABORTED: {meta['aborted']}")
    except (OSError, ValueError, KeyError):
        print("run: no .meta.json next to the samples (an older run)")
    # p99_basis: the p99 of a row rests on 1000 full samples (the spec, "Próba") or only on the whole run it has.
    print("label\ttarget\tkind\tcache\tn\tfull\tp50\tp95\tp99\tmax\tserver_est_p50\tserver_est_p95\trtt_p50\tp99_basis\tstatuses")
    for (label, target, kind, cache), rows in sorted(groups.items()):
        full = [s for s in rows if s["ok"]]
        statuses = {}
        for s in rows:
            statuses[s["status"]] = statuses.get(s["status"], 0) + 1
        totals = [s["total"] for s in full]
        est = [s["server_est"] for s in full]
        print("\t".join(str(v) for v in (label, target, kind, cache, len(rows), len(full), pct(totals, 50), pct(totals, 95), pct(totals, 99),
                                          pct(totals, 100), pct(est, 50), pct(est, 95), pct([s["rtt"] for s in rows if "rtt" in s], 50),
                                          "1000+" if len(full) >= 1000 else f"whole-run-{len(full)}", statuses)))


# The rows of the unit cost in their order (load/unit-cost.sh writes the same names); idle is the background, never a path.
UNIT_ROWS = ["idle", "listing-miss", "listing-hit", "search-miss", "search-hit", "filter-miss", "filter-hit", "deep-miss", "deep-hit",
             "product-miss", "product-hit", "cart", "checkout", "panel"]
CADVISOR = re.compile(r'^container_cpu_usage_seconds_total\{(?P<labels>[^}]*)\}\s+(?P<value>\S+)')
LABEL = re.compile(r'(\w+)="((?:[^"\\]|\\.)*)"')
CADDY = re.compile(r'^caddy_http_request_duration_seconds_count\{(?P<labels>[^}]*)\}\s+(?P<value>\S+)')


def read_text(path):
    try:
        with open(path) as file:
            return file.read()
    except OSError:
        return None


def service_of(pod):
    """The workload of a pod: api-7d9f8b6c4-x2k9q -> api (Deployment), postgres-0 -> postgres (StatefulSet)."""
    pod = re.sub(r"-[a-z0-9]{6,10}-[a-z0-9]{5}$", "", pod)
    return re.sub(r"-[0-9]+$", "", pod)


def unit_counters(snap):
    """One snapshot of load/unit-cost.sh as flat counters; a missing or unreadable source is missing, never zero."""
    out = {}
    pg = read_text(f"{snap}/pg.txt")
    if pg and len(pg.split()) == 3:
        calls, ms, dealloc = pg.split()
        out.update({"sql_calls": float(calls), "sql_ms": float(ms), "pg_dealloc": float(dealloc)})
    es = read_text(f"{snap}/es.json")
    if es:
        try:
            search = json.loads(es)["_all"]["total"]["search"]
            out["es_queries"] = float(search["query_total"])
            out["es_ms"] = float(search["query_time_in_millis"]) + float(search.get("fetch_time_in_millis", 0))
            for group, g in search.get("groups", {}).items():
                out[f"es_group:{group}"] = float(g["query_total"])
                out[f"es_group_ms:{group}"] = float(g["query_time_in_millis"]) + float(g.get("fetch_time_in_millis", 0))
        except (ValueError, KeyError, TypeError):
            pass
    redis = read_text(f"{snap}/redis.txt")
    if redis is not None:
        calls = [int(m) for m in re.findall(r"^cmdstat_[^:]+:calls=(\d+)", redis, re.M)]
        if calls:
            out["redis_calls"] = float(sum(calls))
    caddy = read_text(f"{snap}/caddy.txt")
    if caddy is not None:
        total, seen = 0.0, False
        for line in caddy.splitlines():
            m = CADDY.match(line)
            if m:
                labels = dict(LABEL.findall(m["labels"]))
                if labels.get("server") == "srv0" and labels.get("handler") == "vars":
                    total += float(m["value"])
                    seen = True
        if seen:
            out["api_requests"] = total
    varnish = read_text(f"{snap}/varnish.txt")
    if varnish is not None:
        for name, key in (("MAIN.cache_hit", "varnish_hit"), ("MAIN.cache_miss", "varnish_miss"), ("MAIN.client_req", "varnish_requests")):
            values = [float(v) for v in re.findall(rf"^{re.escape(name)}\s+(\d+)", varnish, re.M)]
            if values:
                out[key] = sum(values)
    cpu = read_text(f"{snap}/cpu.txt")
    if cpu is not None:
        for line in cpu.splitlines():
            parts = line.split()
            if len(parts) == 2 and parts[1].isdigit():
                out[f"cpu_ms:{parts[0]}"] = out.get(f"cpu_ms:{parts[0]}", 0.0) + int(parts[1]) / 1000
    prom = read_text(f"{snap}/cpu.prom")
    if prom is not None:
        for line in prom.splitlines():
            m = CADVISOR.match(line)
            if not m:
                continue
            labels = dict(LABEL.findall(m["labels"]))
            if labels.get("container", "") in ("", "POD") or not labels.get("pod"):
                continue
            key = f"cpu_ms:{service_of(labels['pod'])}"
            out[key] = out.get(key, 0.0) + float(m["value"]) * 1000
    return out


def read_json(path):
    """A result file of k6, or None when it is missing, empty or broken (k6 ended before its summary)."""
    text = read_text(path)
    try:
        return json.loads(text) if text else None
    except ValueError:
        return None


def unit_views(row_dir):
    """The views of a row and its failures: the samples of baseline.py, the result of unit.js or of panel.js."""
    samples = f"{row_dir}/samples.jsonl"
    text = read_text(samples)
    if text is not None:
        rows = [json.loads(line) for line in text.splitlines() if line.strip()]
        miss = sum(1 for s in rows if cache_state(s) == "miss")
        return {"views": len(rows), "failed": sum(1 for s in rows if not s["ok"]), "miss_share": round(miss / len(rows), 3) if rows else None}
    k6 = read_json(f"{row_dir}/unit.json")
    if k6 is not None:
        r = k6
        return {"views": r["iterations"], "failed": r["failed_checks"] + r["dropped"], "miss_share": None}
    panel = read_json(f"{row_dir}/panel.json")
    if panel is not None:
        f = panel["panel"]
        return {"views": f["requests"], "failed": round(f["server_error_rate"] * f["requests"]) + f["other_4xx"], "miss_share": None}
    return {"views": 0, "failed": 0, "miss_share": None}


def unit(args):
    rows = []
    background = None
    for name in UNIT_ROWS:
        row_dir = f"{args.dir}/{name}"
        before, after = read_text(f"{row_dir}/before/time.txt"), read_text(f"{row_dir}/after/time.txt")
        if before is None or after is None:
            continue
        seconds = float(after) - float(before)
        a, b = unit_counters(f"{row_dir}/before"), unit_counters(f"{row_dir}/after")
        # Elasticsearch names a stats group only once a search used it: a group new in the row started from 0.
        if "es_queries" in a:
            for k in b:
                if k.startswith("es_group") and k not in a:
                    a[k] = 0
        # A counter that fell (a restarted pod, a reset) has no difference: the figure is missing, not negative.
        delta = {k: b[k] - a[k] for k in a.keys() & b.keys() if b[k] >= a[k]}
        if name == "idle":
            background = {k: v / seconds for k, v in delta.items()} if seconds > 0 else {}
            rows.append({"row": name, "seconds": round(seconds, 1), "per_second": {k: round(v, 3) for k, v in background.items()}})
            continue
        views = unit_views(row_dir)
        per_view = {}
        if views["views"]:
            for k, v in delta.items():
                if k == "pg_dealloc":
                    continue
                # Less the background of the stack over the same time (the counters of the idle row per second).
                if background is not None and k in background:
                    v -= background[k] * seconds
                per_view[k] = v / views["views"]
        rows.append({"row": name, "seconds": round(seconds, 1), **views, "sql_evicted": delta.get("pg_dealloc", 0) > 0,
                     "background_subtracted": background is not None, "per_view": per_view})
    if not rows:
        fail(f"no rows with both snapshots in {args.dir}")
    with open(f"{args.dir}/unit.json", "w") as file:
        json.dump(rows, file, indent=1)

    def num(value, digits=1):
        return "–" if value is None else f"{value:.{digits}f}"

    measured = [r for r in rows if r["row"] != "idle"]
    lines = ["# Koszt jednostkowy", "",
             "Na odsłonę (wiersz cart i checkout: na iterację przepływu, panel: na żądanie), po odjęciu tła (wiersz idle na sekundę × czas wiersza).", "",
             "| Ścieżka | Odsłony | Błędy | Chybienia | SQL zapytań | SQL ms | ES zapytań | ES ms | Redis poleceń | Żądania API | Varnish hit | Varnish miss | CPU ms |",
             "|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|"]
    for r in measured:
        v = r["per_view"]
        cpu = [x for k, x in v.items() if k.startswith("cpu_ms:")]
        lines.append("| " + " | ".join([
            r["row"], str(r["views"]), str(r["failed"]), "–" if r["miss_share"] is None else f"{r['miss_share'] * 100:.0f}%",
            num(v.get("sql_calls")) + ("*" if r["sql_evicted"] else ""), num(v.get("sql_ms"), 2), num(v.get("es_queries"), 2), num(v.get("es_ms"), 2),
            num(v.get("redis_calls")), num(v.get("api_requests"), 2), num(v.get("varnish_hit"), 2), num(v.get("varnish_miss"), 2),
            num(sum(cpu) if cpu else None)]) + " |")
    if any(r["sql_evicted"] for r in measured):
        lines += ["", "\\* pg_stat_statements usunął wpisy w czasie wiersza (dealloc): liczba i czas SQL są zaniżone."]
    groups = sorted({k.split(":", 1)[1] for r in measured for k in r["per_view"] if k.startswith("es_group:")})
    if groups:
        lines += ["", "## Elasticsearch według grup (zapytań / ms na odsłonę)", "", "| Ścieżka | " + " | ".join(groups) + " |",
                  "|---|" + "---:|" * len(groups)]
        for r in measured:
            v = r["per_view"]
            lines.append("| " + r["row"] + " | " + " | ".join(
                f"{num(v.get('es_group:' + g), 2)} / {num(v.get('es_group_ms:' + g), 2)}" for g in groups) + " |")
    services = sorted({k.split(":", 1)[1] for r in measured for k in r["per_view"] if k.startswith("cpu_ms:")})
    if services:
        lines += ["", "## CPU według usługi (ms na odsłonę)", "", "| Ścieżka | " + " | ".join(services) + " |", "|---|" + "---:|" * len(services)]
        for r in measured:
            lines.append("| " + r["row"] + " | " + " | ".join(num(r["per_view"].get("cpu_ms:" + s)) for s in services) + " |")
    idle = next((r for r in rows if r["row"] == "idle"), None)
    if idle is None:
        lines += ["", "Bez wiersza idle: tło nie jest odjęte."]
    else:
        lines += ["", f"Tło (idle, {idle['seconds']} s, na sekundę): " + ", ".join(f"{k} {v}" for k, v in sorted(idle["per_second"].items())
                                                                              if not k.startswith(("es_group", "cpu_ms:", "pg_dealloc")))]
    with open(f"{args.dir}/unit.md", "w") as file:
        file.write("\n".join(lines) + "\n")
    print("\n".join(lines))


def main():
    parser = argparse.ArgumentParser(description=__doc__.split("\n")[0])
    sub = parser.add_subparsers(dest="command", required=True)
    u = sub.add_parser("urls")
    u.add_argument("api")
    u.add_argument("store")
    u.add_argument("out")
    u.add_argument("--listings", type=int, default=300)
    u.add_argument("--products", type=int, default=150)
    u.add_argument("--seed", type=int, default=int(time.time()))
    r = sub.add_parser("run")
    r.add_argument("urls")
    r.add_argument("out")
    r.add_argument("--mode", choices=["single", "open", "burst"], required=True)
    r.add_argument("--rate", type=float)
    r.add_argument("--duration", type=float)
    r.add_argument("--n", type=int)
    r.add_argument("--rounds", type=int, default=3)
    r.add_argument("--pause", type=float, default=90)
    r.add_argument("--kinds")
    r.add_argument("--target", choices=["store", "api"])
    r.add_argument("--reuse", type=int)
    r.add_argument("--fit", action="store_true")
    p = sub.add_parser("report")
    p.add_argument("samples")
    c = sub.add_parser("unit")
    c.add_argument("dir")
    args = parser.parse_args()
    {"urls": build_urls, "run": run, "report": report, "unit": unit}[args.command](args)


if __name__ == "__main__":
    main()
