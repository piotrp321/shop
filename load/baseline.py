#!/usr/bin/env python3
"""GET-only measurement of the cold and warm catalog path (performance program, PERF-0: W1–W4, W8).

Runs on the host (Python 3 standard library and curl), reads only, so it can point at worf.pl. One curl per request, a new
connection every time, so every sample carries the same network cost.

  baseline.py urls  API STORE OUT.json [--listings N] [--products N] [--kinds k1,k2 | --weights k1:w1,k2:w2] [--deep-variants]
                    [--seed S] [--exclude EARLIER.json ...]
  baseline.py run   URLS.json OUT.jsonl --mode single
  baseline.py run   URLS.json OUT.jsonl --mode open  --rate R --duration S [--kinds k1,k2]
  baseline.py run   URLS.json OUT.jsonl --mode burst --n N [--rounds 3] [--pause 90] [--kinds k1,k2]
  baseline.py report OUT.jsonl

urls draws the mix from the data and saves it; a comparison before and after a change runs the same saved list (run reads
it in its order, so the same --mode and options send the same addresses). A list used before is cold again only once its
entries left the caches: a listing stays 60 s in Varnish, a product page an hour in Varnish and in the ISR cache of the store
(until it is revalidated or the store restarts); every sample shows its cache state, so a reused list that is still warm is
seen in the report, never counted as cold. --exclude leaves out every address of the given earlier lists, so the steps of one
measurement never share an address (a shared address would be warm in Varnish or in the request cache of Elasticsearch, which no
header shows). --listings N and --products N are the numbers of addresses of each target: N different listings of the --kinds
(all kinds when not given; none when the kinds name only product), taken in turn over the kinds, so a kind that runs out of
different addresses (home has one, home_deep 199) leaves the rest to the others; fewer than N is an error and no list.
--weights (instead of --kinds) gives each kind its share of the N listings (largest remainder); a kind that runs out of different
addresses gives its rest to the other weighted kinds of its class in proportion to their weights (REST_CLASSES: the deep pages of
the large sets, home_deep and department_deep; the first pages of a leaf, leaf and leaf_filter; of a phrase, phrase and
phrase_filter), so a heavy request is never replaced by a lighter one; a rest that no kind of its class can take is an error and no
list. The list keeps the shares asked and made under "mix", and the moved rests are printed. --deep-variants gives every deep page
(home_deep, department_deep, phrase_deep) a sort (none, price up, price down; also name on a phrase, whose default is relevance),
the availability filter or none, and a wide price range or none (each bound within 5% of the span of the sampled prices, so page
200 still exists): the filters the store offers there, which give the few large sets (the home page, a handful of departments)
enough different deep pages. Listings: the home page, departments and their deep pages
(2–200), leaves, phrases, filters (option, price, availability, sort) and deep pages, as store pages and as API calls;
product pages as store pages and API calls. Reading the data touches only listings with perPage=48 (60 s in Varnish), the
category tree and the sitemap (not cached), never a product page of the mix.

run, single: every address once (cold), then at once again (warm). open: an open model, requests leave at a constant rate
whatever the earlier ones do, each address used once; a request that left more than 100 ms late is a failure; the run stops
sending once more than 20% of at least 20 finished requests failed (exit 1). burst: N
addresses released together, rounds apart. Every sample keeps the status, the curl timings (DNS, TCP connect, TLS, first
byte, total), the cache headers and the contract check.

A sample counts only as a full response: 2xx and the contract (API listing: items, total, facets; API product: id; store
listing: the product grid or the empty result and the price facet; store product: JSON-LD of the product). Its cache state
is from the headers of its own target: hit when X-Cache, x-nextjs-cache or cf-cache-status says HIT or STALE; miss only
when the layer of the target says MISS (API: X-Cache of Varnish; store: x-nextjs-cache, so a miss of the API behind a store
page never confirms the store page); otherwise unconfirmed (a store listing renders on every request and names no state).
report gives every non-warm label one row per state: only the miss rows are evidence of the cold path (W1, W3); hit and
unconfirmed rows are shown, never counted as cold.

Network estimate: the TCP connect time is one round trip; the time to the first byte minus the TLS end and one round trip
is the estimated server time. Both are estimates, reported next to the client times, never instead of them.

Exit codes: 0 done; 1 the run had failures (the samples are written); 2 wrong arguments, a missing file, the API down or
returning no data.
"""
import argparse
import json
import random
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
HEADERS = ("x-cache", "x-nextjs-cache", "cf-cache-status", "cache-control", "age")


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
    for node in rng.sample(nodes, min(10, len(nodes))):
        listing = api_json(args.api, f"/api/v1/products?category={node['id']}&perPage=48", required=False)
        if listing is None:
            continue
        for item in listing.get("items", []):
            phrases.update(words_of(item["name"]))
        for axis in listing.get("facets", {}).get("options") or []:
            options.update(f"{axis['axis']}:{value['value']}" for value in axis["values"])
        if listing.get("facets", {}).get("price"):
            p = listing["facets"]["price"]
            price = p if price is None else {"min": min(price["min"], p["min"]), "max": max(price["max"], p["max"])}
    if not phrases:
        fail("the sampled categories have no products; is the data loaded?")
    phrases, options = sorted(phrases), sorted(options)

    entries, seen = [], set()
    for earlier in args.exclude or []:
        try:
            with open(earlier) as file:
                seen.update(e["path"] for e in json.load(file)["entries"] if e["target"] == "store")
        except (OSError, ValueError, KeyError, TypeError) as error:
            fail(f"cannot read the addresses to leave out from {earlier}: {error}")

    def add(kind, store_path, api_path):
        if store_path in seen:
            return False
        seen.add(store_path)
        entries.append({"kind": kind, "target": "store", "path": store_path})
        entries.append({"kind": kind, "target": "api", "path": api_path})
        return True

    def join(base, part):
        return base + ("&" if "?" in base else "?") + part

    def listing(kind):
        store, api = shallow_or_deep(kind)
        if not (args.deep_variants and kind.endswith("deep")):
            return store, api
        # The default sort of a category page and of the home page is the name: an explicit name sort would be the same search.
        sorts = [None, "cena-rosnaco", "cena-malejaco"] + (["nazwa"] if kind == "phrase_deep" else [])
        sort = rng.choice(sorts)
        if sort:
            store, api = join(store, f"sort={sort}"), join(api, f"sort={STORE_SORTS[sort]}")
        if rng.random() < 0.5:
            store, api = join(store, "dostepne=1"), join(api, "available=true")
        # A wide price range (each bound within 5% of the span of the sampled prices): a filter of the store that keeps most of
        # the set, so page 200 still exists and the request stays as heavy; it gives the few large sets enough different pages.
        if price and rng.random() < 0.5:
            span = price["max"] - price["min"]
            low = (price["min"] + int(span * rng.uniform(0, 0.05))) // 100
            high = -(-(price["max"] - int(span * rng.uniform(0, 0.05))) // 100)
            store, api = join(store, f"cena-od={low}&cena-do={high}"), join(api, f"priceMin={low * 100}&priceMax={high * 100}")
        return store, api

    def shallow_or_deep(kind):
        page = (rng.randint(2, 5) if kind == "phrase_deep" else rng.randint(2, 200)) if kind.endswith("deep") else 1
        node = rng.choice(departments if kind.startswith("department") else leaves)
        if kind.startswith("home"):
            return f"/?page={page}", f"/api/v1/products?page={page}"
        if kind.startswith(("department", "leaf")) and not kind.endswith("filter"):
            suffix = f"?page={page}" if page > 1 else ""
            return f"/c/{node['path']}{suffix}", f"/api/v1/products?category={node['id']}" + (f"&page={page}" if page > 1 else "")
        if kind == "leaf_filter":
            store, api = f"/c/{node['path']}", f"/api/v1/products?category={node['id']}"
        else:
            phrase = urllib.parse.quote(rng.choice(phrases))
            store, api = f"/szukaj?q={phrase}", f"/api/v1/products?q={phrase}"
        if kind == "phrase":
            return store, api
        if kind == "phrase_deep":
            return join(store, f"page={page}"), join(api, f"page={page}")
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
    mix = None
    if args.weights is not None:
        mix = weighted_listings(args, kinds, listing, add)
        kinds = []
    elif args.kinds:
        asked = args.kinds.split(",")
        unknown = [k for k in asked if k not in kinds and k != "product"]
        if unknown:
            fail(f"unknown kind: {','.join(unknown)}")
        kinds = [k for k in kinds if k in asked]
    attempts = 0
    made = 0
    while kinds and made < args.listings and attempts < args.listings * 20:
        kind = kinds[attempts % len(kinds)]
        attempts += 1
        made += add(kind, *listing(kind))
    if kinds and made < args.listings:
        fail(f"only {made} different listings of {args.listings} after {attempts} tries; the data has too few categories or phrases")

    # Products: up to 50 of each chunk of the sitemap, chunks in random order until the list holds --products of them (addresses of
    # an excluded list do not count).
    added = 0
    if args.products > 0:
        chunks = [c["key"] for c in api_json(args.api, "/api/v1/sitemap/product-chunks")["chunks"]]
        if not chunks:
            fail("the sitemap has no product chunks")
        rng.shuffle(chunks)
        for key in chunks:
            if added >= args.products:
                break
            items = api_json(args.api, f"/api/v1/sitemap/products?chunk={urllib.parse.quote(key)}")["items"]
            for slug in sorted(item["slug"] for item in rng.sample(items, min(len(items), 50))):
                if added >= args.products:
                    break
                added += add("product", f"/p/{urllib.parse.quote(slug)}", f"/api/v1/products/{urllib.parse.quote(slug)}")
        if added < args.products:
            fail(f"only {added} different products of {args.products} in the sitemap")

    rng.shuffle(entries)
    result = {"api": args.api, "store": args.store, "seed": args.seed, "created": now(), "entries": entries}
    if mix is not None:
        result["mix"] = mix
    with open(args.out, "w") as file:
        json.dump(result, file, indent=1)
    counts = {}
    for e in entries:
        counts[e["kind"]] = counts.get(e["kind"], 0) + 1
    print(f"{len(entries)} addresses: {counts}")


def parse_weights(text, kinds):
    """--weights "k1:w1,k2:w2": every kind a kind of listing, once, with a positive weight; otherwise exit 2."""
    weights = {}
    for part in (text or "").split(","):
        kind, sep, value = part.partition(":")
        try:
            weight = float(value) if sep else 0.0
        except ValueError:
            weight = 0.0
        if kind not in kinds or not weight > 0 or weight != weight or weight == float("inf") or kind in weights:
            fail(f"--weights takes kinds of listing with a positive weight, each once (kind:weight,...), got '{text}' at '{part}'")
        weights[kind] = weight
    return weights


# The kinds that take the rest of one another: requests of the same weight (deep pages 2-200 of the large sets; the first page of a
# leaf, plain or with one filter; a phrase, plain or with one filter). phrase_deep (pages 2-5 of a phrase), home and department
# (first pages) have no class: their rest is an error, never moved to a lighter or heavier kind.
REST_CLASSES = ({"home_deep", "department_deep"}, {"leaf", "leaf_filter"}, {"phrase", "phrase_filter"})


def weighted_listings(args, kinds, listing, add):
    """The listings of --weights: the share of each kind (largest remainder of --listings), the rest of a kind that ran out moved
    to the kinds of its class; returns the shares asked and made."""
    if args.kinds:
        fail("--weights and --kinds exclude each other")
    weights = parse_weights(args.weights, kinds)
    total = sum(weights.values())
    exact = {k: args.listings * w / total for k, w in weights.items()}
    asked = {k: int(v) for k, v in exact.items()}
    for k in sorted(exact, key=lambda k: (asked[k] - exact[k], kinds.index(k)))[:args.listings - sum(asked.values())]:
        asked[k] += 1
    made = {k: 0 for k in weights}
    exhausted = set()

    def fill(kind, count):
        tries, limit = 0, count * 20
        while count > 0 and tries < limit:
            tries += 1
            if add(kind, *listing(kind)):
                made[kind] += 1
                count -= 1
        if count > 0:
            exhausted.add(kind)
        return count

    rests = {k: fill(k, n) for k, n in asked.items()}
    for kind in [k for k in weights if rests[k] > 0]:
        rest = rests[kind]
        klass = next((c for c in REST_CLASSES if kind in c), {kind})
        while rest > 0:
            takers = [k for k in weights if k != kind and k in klass and k not in exhausted]
            if not takers:
                fail(f"the kind {kind} ran out with {rest} of its {asked[kind]} listings left and no other weighted kind of its "
                     f"class ({','.join(sorted(klass - {kind})) or 'none'}) can take them (made: {made})")
            share = sum(weights[k] for k in takers)
            parts = {k: int(rest * weights[k] / share) for k in takers}
            parts[max(takers, key=lambda k: weights[k])] += rest - sum(parts.values())
            for k, n in parts.items():
                if n:
                    before = made[k]
                    rest -= n - fill(k, n)
                    print(f"{kind} ran out: {made[k] - before} of its listings went to {k}")
    return {"weights": weights, "asked": asked, "made": made}


def now():
    return time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime())


def contract(entry, body):
    try:
        if entry["target"] == "api":
            data = json.loads(body)
            if entry["kind"] == "product":
                return "id" in data
            return isinstance(data.get("items"), list) and isinstance(data.get("total"), int) and isinstance(data.get("facets"), dict)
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
    # Counters instead of a list of the samples: a long open run (W9: 54 000 requests) must not keep every sample in memory nor
    # rescan them at every send. The samples are only in the output file.
    lock = threading.Lock()
    counts = {"finished": 0, "failures": 0, "late": 0, "by_status": {}}
    meta = {"mode": args.mode, "started": now(), "planned": None, "sent": 0, "aborted": None, "rate": args.rate, "duration": args.duration}
    clock = time.monotonic()

    def record(sample):
        key = str(sample["status"]) if sample.get("status") else f"error:{sample.get('error', 'unknown')[:40]}"
        with lock:
            counts["finished"] += 1
            counts["failures"] += 0 if sample["ok"] else 1
            counts["late"] += 1 if sample.get("late", 0) > 0.1 else 0
            counts["by_status"][key] = counts["by_status"].get(key, 0) + 1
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
            if count > len(entries):
                fail(f"open needs {count} unused addresses, the list has {len(entries)}; run urls with more --listings")
            threads, start, sweep_at = [], time.monotonic() + 1, 200
            for i, entry in enumerate(entries[:count]):
                at = start + i / args.rate
                time.sleep(max(0.0, at - time.monotonic()))
                with lock:
                    failed, done_count = counts["failures"], counts["finished"]
                if done_count >= 20 and failed > 0.2 * done_count:
                    print(f"baseline: stopped after {i} of {count} requests: {failed} of {done_count} finished ones failed (more than 20%)", file=sys.stderr)
                    meta["aborted"] = f"stopped after {i} of {count} requests: {failed} of {done_count} finished ones failed (more than 20%)"
                    break
                thread = threading.Thread(target=lambda e=entry, a=at: record(fetch(base[e["target"]], e, f"open-{args.rate}", a)))
                thread.start()
                threads.append(thread)
                meta["sent"] = i + 1
                if len(threads) >= sweep_at:
                    # Join the finished ones as the run goes on: under Python 3.13 a finished thread that is never joined keeps
                    # its stack (about 10 KB), which over a long run is most of the memory of the pod. The next sweep waits until
                    # the list doubles, so a saturated server (thousands of live requests) does not cost a scan at every send.
                    alive = []
                    for t in threads:
                        if t.is_alive():
                            alive.append(t)
                        else:
                            t.join()
                    threads = alive
                    sweep_at = max(200, 2 * len(threads))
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
    failures = counts["failures"]
    meta["finished"] = counts["finished"]
    if args.mode != "open":
        meta["sent"] = counts["finished"]
    meta["failures"] = failures
    meta["by_status"] = counts["by_status"]
    meta["late_over_100ms"] = counts["late"]
    meta["wall_seconds"] = round(time.monotonic() - clock, 1)
    if meta.get("first_send") is not None and meta["sent"] > 1 and meta["last_send"] > meta["first_send"]:
        meta["achieved_send_rate"] = round((meta["sent"] - 1) / (meta["last_send"] - meta["first_send"]), 2)
    meta.pop("first_send", None)
    meta.pop("last_send", None)
    if meta["planned"] is not None and meta["sent"] < meta["planned"] and not meta["aborted"]:
        meta["aborted"] = f"sent {meta['sent']} of {meta['planned']} planned requests"
    with open(args.out + ".meta.json", "w") as file:
        json.dump(meta, file)
    print(f"{counts['finished']} samples, {failures} failures, written to {args.out}")
    if meta["aborted"]:
        print(f"baseline: ABORTED: {meta['aborted']}")
    sys.exit(1 if failures or meta["aborted"] else 0)


def pct(values, p):
    values = sorted(values)
    return round(values[min(len(values) - 1, int(round(p / 100 * (len(values) - 1))))], 3) if values else None


LAYER = {"api": "x-cache", "store": "x-nextjs-cache"}


def cache_state(sample):
    heads = sample["headers"]
    if any(heads.get(h, "").upper().startswith(("HIT", "STALE")) for h in ("x-cache", "x-nextjs-cache", "cf-cache-status")):
        return "hit"
    return "miss" if heads.get(LAYER[sample["target"]], "").upper().startswith("MISS") else "unconfirmed"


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
    try:
        with open(args.samples + ".meta.json") as file:
            meta = json.load(file)
        print(f"run: mode={meta['mode']} planned={meta['planned']} sent={meta['sent']} finished={meta['finished']} failures={meta['failures']} "
              f"late_over_100ms={meta['late_over_100ms']} wall_s={meta['wall_seconds']}"
              + (f" target_rate={meta['rate']} achieved_send_rate={meta.get('achieved_send_rate')}" if meta.get("rate") else "")
              + f" by_status={meta['by_status']}")
        if meta["aborted"]:
            print(f"run: ABORTED: {meta['aborted']}")
    except (OSError, ValueError, KeyError):
        print("run: no .meta.json next to the samples (an older run)")
    print("label\ttarget\tkind\tcache\tn\tfull\tp50\tp95\tp99\tmax\tserver_est_p50\tserver_est_p95\trtt_p50\tstatuses")
    for (label, target, kind, cache), rows in sorted(groups.items()):
        full = [s for s in rows if s["ok"]]
        statuses = {}
        for s in rows:
            statuses[s["status"]] = statuses.get(s["status"], 0) + 1
        totals = [s["total"] for s in full]
        est = [s["server_est"] for s in full]
        print("\t".join(str(v) for v in (label, target, kind, cache, len(rows), len(full), pct(totals, 50), pct(totals, 95), pct(totals, 99),
                                          pct(totals, 100), pct(est, 50), pct(est, 95), pct([s["rtt"] for s in rows if "rtt" in s], 50), statuses)))


def main():
    parser = argparse.ArgumentParser(description=__doc__.split("\n")[0])
    sub = parser.add_subparsers(dest="command", required=True)
    u = sub.add_parser("urls")
    u.add_argument("api")
    u.add_argument("store")
    u.add_argument("out")
    u.add_argument("--listings", type=int, default=300)
    u.add_argument("--products", type=int, default=150)
    u.add_argument("--kinds")
    u.add_argument("--weights")
    u.add_argument("--deep-variants", action="store_true")
    u.add_argument("--seed", type=int, default=int(time.time()))
    u.add_argument("--exclude", nargs="*", default=[])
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
    p = sub.add_parser("report")
    p.add_argument("samples")
    args = parser.parse_args()
    {"urls": build_urls, "run": run, "report": report}[args.command](args)


if __name__ == "__main__":
    main()
