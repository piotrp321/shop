#!/usr/bin/env python3
"""P2 of PERF-7 on the server profile: every case of the matrix through the admin API (the real way of the code, the
count of the first page included), page 1 and page 2 (the cursor `next` or `nextCursor` of page 1, sent as `after`), both sorts of the products.

  p2-http.py gen --out DIR                          draws the cases from the data (SQL through `docker compose exec postgres`)
  p2-http.py run --cases FILE --token-file FILE --api URL --out DIR [--repeats 20] [--only TEXT]

Run from the worktree of the stack (the Compose project of its .env). Every request is timed by the client (urllib on the
host, the published port of the API). A case runs `repeats` times (the first is "first": the buffers hold what the cases
before it left); a case whose first run takes more than 2000 ms or fails runs 3 times. Python 3 standard library only.
"""
import argparse
import json
import statistics
import subprocess
import sys
import time
import urllib.error
import urllib.parse
import urllib.request

PRODUCT_SORTS = ["name", "-updatedAt"]
PHRASES = {
    "none": "zzqqxx", "rare": "ravotar", "termos": "termos", "very-common-a": "pro", "very-common-b": "ka",
    "two-rare": "qx", "two-other": "zx", "two-common": "er", "punct-1": "#!#", "punct-2": "---", "punct-3": "a.b",
    "punct-4": "ab-cd", "type-early": "bagażnik", "type-late": "zupa", "brand-common": "rowerowa",
    "brand-mid": "treningowe", "polish-lower": "skała", "polish-upper": "SKAŁA", "polish-title": "Skała",
    "word-correlated": "nurkowania",
}
FRAGMENTS = ["qqzzxx", "#!#", "---", "a.b", "ab-cd", "ąęś", "kowal", "ann", "example"]


def sql(query):
    out = subprocess.run(["docker", "compose", "exec", "-T", "postgres", "psql", "-U", "postgres", "-d", "shop", "-At", "-F", "\t", "-c", query],
                         capture_output=True, text=True, check=True).stdout
    return [line.split("\t") for line in out.splitlines() if line]


def q(path, **params):
    return path + "?" + urllib.parse.urlencode({k: v for k, v in params.items() if v is not None})


def gen(out):
    categories = {row[0]: {"name": row[1], "parent": row[2] or None} for row in sql("select id, name, parent_id from catalog_category")}
    primary = dict((row[0], int(row[1])) for row in sql("select primary_category_id, count(*) from catalog_product group by 1"))
    additional = dict((row[0], int(row[1])) for row in sql(
        "select pc.category_id, count(*) from catalog_product_category pc join catalog_product p on p.id = pc.product_id where p.primary_category_id <> pc.category_id group by 1"))
    children = {}
    for cid, c in categories.items():
        children.setdefault(c["parent"], []).append(cid)

    def subtree(cid):
        return primary.get(cid, 0) + sum(subtree(child) for child in children.get(cid, []))

    leaves = [cid for cid in categories if cid not in children]
    size = {cid: subtree(cid) + additional.get(cid, 0) for cid in categories}
    roots = children.get(None, [])
    pick = {}
    empty = [cid for cid in leaves if size[cid] == 0]
    if empty:
        pick["empty"] = empty[0]
    small = sorted((cid for cid in categories if 4 <= size[cid] <= 20), key=lambda cid: categories[cid]["name"] != "Biwak")
    if small:
        pick["small"] = small[0]
    pick["mid"] = min(categories, key=lambda cid: abs(size[cid] - 30_000))
    big_leaves = sorted(leaves, key=lambda cid: -size[cid])[:12]
    pick["big-early"] = min(big_leaves, key=lambda cid: categories[cid]["name"])
    pick["big-late"] = max(big_leaves, key=lambda cid: categories[cid]["name"])
    pick["department"] = max(roots, key=lambda cid: size[cid])
    pick["mostly-additional"] = max((cid for cid in categories if size[cid] >= 1000), key=lambda cid: additional.get(cid, 0) / size[cid])

    cases = []

    def add(cid, group, path, **meta):
        cases.append({"id": cid, "group": group, "path": path, **meta})

    products = "/api/v1/admin/products"
    for sort in PRODUCT_SORTS:
        add(f"P-default.{sort}", "lists", q(products, sort=sort))
        for cls, cat in pick.items():
            add(f"P-cat-{cls}.{sort}", "category", q(products, category=cat, sort=sort), category=categories[cat]["name"], size=size[cat])
        for cls, phrase in PHRASES.items():
            add(f"P-term-{cls}.{sort}", "phrase", q(products, q=phrase, sort=sort), phrase=phrase)
        combos = {
            "small-cat+common": dict(category=pick.get("small"), q="pro"),
            "small-cat+drafts": dict(category=pick.get("small"), status="draft"),
            "late-leaf+type": dict(category=pick["big-late"], q="zupa"),
            "mid-cat+brand": dict(category=pick["mid"], q="rowerowa"),
            "drafts": dict(status="draft"),
            "published": dict(status="published"),
            "no-images": dict(images="none"),
            "no-images+brand": dict(images="none", q="rowerowa"),
            "no-images+rare": dict(images="none", q="ravotar"),
            "no-images+dept": dict(images="none", category=pick["department"]),
            "drafts+dept": dict(status="draft", category=pick["department"]),
            "dept+brand-common": dict(category=pick["department"], q="rowerowa"),
            "dept+word-correlated": dict(category=pick["department"], q="nurkowania"),
            "dept+type-early": dict(category=pick["department"], q="bagażnik"),
        }
        for cls, params in combos.items():
            add(f"P-combo-{cls}.{sort}", "combination", q(products, sort=sort, **params))

    orders = "/api/v1/admin/orders"
    for sort in ["-placedAt", "placedAt", "-total", "total"]:
        add(f"O-default.{sort}", "orders", q(orders, sort=sort))
    for status in ["paid", "delivered"]:
        add(f"O-status-{status}", "orders", q(orders, status=status))
    for fragment in FRAGMENTS + ["kaczmarek", "kopczyński", "909"]:
        add(f"O-frag-{fragment}", "orders", q(orders, q=fragment), fragment=fragment)
    add("O-frag-kaczmarek+delivered", "orders", q(orders, q="kaczmarek", status="delivered"))
    number, email = sql("select number, email from ordering_order order by placed_at desc limit 1")[0]
    add("O-number", "orders", q(orders, q=number))
    add("O-email", "orders", q(orders, q=email))
    day = sql("select to_char(placed_at::date, 'YYYY-MM-DD') from ordering_order order by placed_at desc limit 1 offset 100000")[0][0]
    add("O-range-day+delivered", "orders", q(orders, placedFrom=day, placedTo=day, status="delivered"))
    for refund in ["pending", "overdue"]:
        add(f"O-refund-{refund}", "orders", q(orders, refund=refund))

    customers = "/api/v1/admin/customers"
    for sort in ["-lastOrderAt", "name", "-orderCount", "-paidGross"]:
        add(f"C-default.{sort}", "customers", q(customers, sort=sort))
    for fragment in FRAGMENTS + ["mazurek", "domagała"]:
        add(f"C-frag-{fragment}", "customers", q(customers, q=fragment), fragment=fragment)
    add("C-full-email", "customers", q(customers, q=email))

    add("X-discount-codes", "other", "/api/v1/admin/discount-codes")
    add("X-discount-codes-active", "other", q("/api/v1/admin/discount-codes", status="active"))
    add("X-category-counts", "other", q("/api/v1/admin/categories", withCounts="true"))
    add("X-dashboard", "other", "/api/v1/admin/dashboard")
    add("X-stock-low", "other", q("/api/v1/admin/stock", level="low_stock"))
    add("X-stock-out", "other", q("/api/v1/admin/stock", level="out_of_stock"))
    add("X-prices-dept", "other", q("/api/v1/admin/prices", category=pick["department"]))
    add("X-stock-dept", "other", q("/api/v1/admin/stock", category=pick["department"]))

    picked = {cls: {"id": cid, "name": categories[cid]["name"], "size": size[cid]} for cls, cid in pick.items()}
    with open(f"{out}/cases.json", "w") as handle:
        json.dump({"categories": picked, "cases": cases}, handle, ensure_ascii=False, indent=1)
    print(f"{len(cases)} cases, categories: " + ", ".join(f"{k} {v['name']} ({v['size']})" for k, v in picked.items()))


class Api:
    def __init__(self, base, token):
        self.base, self.token, self.expires = base.rstrip("/"), token, 0

    def renew(self):
        body = urllib.parse.urlencode({"grant_type": "refresh_token", "client_id": "admin", "refresh_token": self.token["refresh_token"]}).encode()
        with urllib.request.urlopen(urllib.request.Request(self.token["token_url"], data=body), timeout=30) as response:
            fresh = json.load(response)
        self.token = {**self.token, **fresh}
        self.expires = time.time() + fresh.get("expires_in", 300)

    def get(self, path):
        if time.time() > self.expires - 45:
            self.renew()
        request = urllib.request.Request(self.base + path, headers={"Accept": "application/json", "Authorization": f"Bearer {self.token['access_token']}", "User-Agent": "perf-7-p2"})
        start = time.perf_counter()
        try:
            with urllib.request.urlopen(request, timeout=300) as response:
                body = json.load(response)
                status = response.status
        except urllib.error.HTTPError as error:
            body, status = None, error.code
        except (urllib.error.URLError, OSError) as error:
            body, status = None, f"error: {error}"
        return status, (time.perf_counter() - start) * 1000, body


def measure(api, path, repeats):
    status, ms, body = api.get(path)
    runs = [{"status": status, "ms": round(ms, 1)}]
    count = repeats if status == 200 and ms <= 2000 else 3
    for _ in range(count - 1):
        s, m, _ = api.get(path)
        runs.append({"status": s, "ms": round(m, 1)})
    times = [r["ms"] for r in runs]
    total = (body or {}).get("total") if isinstance(body, dict) else None
    cursor = ((body or {}).get("next") or (body or {}).get("nextCursor")) if isinstance(body, dict) else None
    return {"runs": runs, "first": times[0], "median": round(statistics.median(times), 1), "max": max(times),
            "statuses": sorted({str(r["status"]) for r in runs}), "total": total}, cursor


def run(cases_file, token_file, base, out, repeats, only):
    cases = json.load(open(cases_file))["cases"]
    api = Api(base, json.load(open(token_file)))
    results = []
    for case in cases:
        if only and only not in case["id"]:
            continue
        page1, cursor = measure(api, case["path"], repeats)
        results.append({**case, "page": 1, **page1})
        line = f"{case['id']} p1: first {page1['first']} ms, max {page1['max']} ms, {page1['statuses']}"
        if cursor:
            sep = "&" if "?" in case["path"] else "?"
            page2, _ = measure(api, case["path"] + sep + urllib.parse.urlencode({"after": cursor}), repeats)
            results.append({**case, "page": 2, **page2})
            line += f"; p2: first {page2['first']} ms, max {page2['max']} ms, {page2['statuses']}"
        print(line, flush=True)
        with open(f"{out}/results.json", "w") as handle:
            json.dump(results, handle, ensure_ascii=False, indent=1)
    failed = [r for r in results if r["max"] > 2000 or r["statuses"] != ["200"]]
    print(f"{len(results)} measurements, {len(failed)} over 2000 ms or not 200")


def main():
    parser = argparse.ArgumentParser(description=__doc__.split("\n")[0])
    sub = parser.add_subparsers(dest="command", required=True)
    g = sub.add_parser("gen")
    g.add_argument("--out", required=True)
    r = sub.add_parser("run")
    r.add_argument("--cases", required=True)
    r.add_argument("--token-file", required=True)
    r.add_argument("--api", required=True)
    r.add_argument("--out", required=True)
    r.add_argument("--repeats", type=int, default=20)
    r.add_argument("--only")
    args = parser.parse_args()
    if args.command == "gen":
        gen(args.out)
    else:
        run(args.cases, args.token_file, args.api, args.out, args.repeats, args.only)


if __name__ == "__main__":
    sys.exit(main())
