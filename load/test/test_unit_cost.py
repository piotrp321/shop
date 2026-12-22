"""The unit cost (load/unit-cost.sh, load/baseline.py unit) without a stack: the table from counters written by hand (the
difference per view less the background, the groups of Elasticsearch, the CPU of the cgroups of compose and of cAdvisor, a counter
that fell, an evicted pg_stat_statements), the settings the script refuses, and the backend cluster on a stub of docker (kubectl of
infra/k8s/scripts/tools.sh is `docker run <kubectl image> ...`): which counters it reads where, and that its rows give the table.
Run by make load-unit-check (python3, no network)."""

import json
import os
import pathlib
import subprocess
import tempfile
import unittest

LOAD = pathlib.Path(__file__).resolve().parents[1]
BASELINE = LOAD / "baseline.py"
SCRIPT = LOAD / "unit-cost.sh"


def es(total, ms, groups):
    return json.dumps({"_all": {"total": {"search": {"query_total": total, "query_time_in_millis": ms, "fetch_time_in_millis": 0,
                                                     "groups": {g: {"query_total": q, "query_time_in_millis": t, "fetch_time_in_millis": 0}
                                                                for g, (q, t) in groups.items()}}}}})


def caddy(n):
    return (f'caddy_http_request_duration_seconds_count{{code="200",handler="vars",method="GET",server="srv0"}} {n}\n'
            f'caddy_http_request_duration_seconds_count{{code="200",handler="subroute",method="GET",server="srv0"}} {n * 3}\n')


def snapshot(directory, at, pg, es_body, redis_calls, api, hit, miss, cpu=None, prom=None):
    directory.mkdir(parents=True)
    (directory / "time.txt").write_text(f"{at}\n")
    (directory / "pg.txt").write_text(pg + "\n")
    (directory / "es.json").write_text(es_body)
    (directory / "redis.txt").write_text(f"# Commandstats\ncmdstat_get:calls={redis_calls},usec=10,usec_per_call=1.00\ncmdstat_set:calls=5,usec=3\n")
    (directory / "caddy.txt").write_text(caddy(api))
    (directory / "varnish.txt").write_text(f"MAIN.client_req {hit + miss} 1.0 Good\nMAIN.cache_hit {hit} 1.0 Hits\nMAIN.cache_miss {miss} 1.0 Misses\n")
    if cpu is not None:
        (directory / "cpu.txt").write_text("".join(f"{service} {usec}\n" for service, usec in cpu.items()))
    if prom is not None:
        (directory / "cpu.prom").write_text(prom)


def sample(ok=True, cache="MISS"):
    return json.dumps({"label": "open", "kind": "leaf", "target": "store", "path": "/x", "ok": ok, "status": 200, "headers": {"x-cache": cache}})


class Table(unittest.TestCase):
    def setUp(self):
        self.dir = pathlib.Path(tempfile.mkdtemp())

    def unit(self):
        done = subprocess.run(["python3", "-I", str(BASELINE), "unit", str(self.dir)], capture_output=True, text=True)
        self.assertEqual(done.returncode, 0, done.stderr)
        return json.loads((self.dir / "unit.json").read_text()), (self.dir / "unit.md").read_text()

    def test_every_figure_is_the_difference_per_view_less_the_background(self):
        # idle: 10 s, 20 statements and 10 API requests -> 2 statements and 1 request per second of background.
        snapshot(self.dir / "idle/before", 1000, "100 50.0 0", es(0, 0, {}), 10, 0, 0, 0, cpu={"api": 0, "postgres": 0})
        snapshot(self.dir / "idle/after", 1010, "120 52.0 0", es(0, 0, {}), 10, 10, 0, 0, cpu={"api": 100_000, "postgres": 0})
        # listing-miss: 20 s (40 statements of background), 4 views, 2 of them misses, one failed.
        snapshot(self.dir / "listing-miss/before", 2000, "1000 500.0 0", es(10, 100, {"store-page": (4, 40), "store-facets": (6, 60)}),
                 100, 50, 0, 0, cpu={"api": 1_000_000, "postgres": 0})
        snapshot(self.dir / "listing-miss/after", 2020, "1080 540.0 0", es(22, 220, {"store-page": (8, 80), "store-facets": (14, 140)}),
                 108, 90, 2, 6, cpu={"api": 3_000_000, "postgres": 400_000})
        (self.dir / "listing-miss/samples.jsonl").write_text("\n".join([sample(), sample(), sample(cache="HIT"), sample(ok=False, cache="HIT")]) + "\n")
        rows, md = self.unit()
        listing = rows[1]
        self.assertEqual((listing["row"], listing["views"], listing["failed"], listing["miss_share"]), ("listing-miss", 4, 1, 0.5))
        v = listing["per_view"]
        self.assertAlmostEqual(v["sql_calls"], (80 - 40) / 4)
        self.assertAlmostEqual(v["sql_ms"], (40 - 0.2 * 20) / 4)
        self.assertAlmostEqual(v["api_requests"], (40 - 20) / 4)  # the requests of the handler vars, not those of every handler
        self.assertAlmostEqual(v["es_queries"], 12 / 4)
        self.assertAlmostEqual(v["es_group:store-facets"], 8 / 4)
        self.assertAlmostEqual(v["es_group_ms:store-page"], 40 / 4)
        self.assertAlmostEqual(v["redis_calls"], 8 / 4)
        self.assertAlmostEqual(v["varnish_miss"], 6 / 4)
        self.assertAlmostEqual(v["cpu_ms:api"], (2000 - 10 * 20) / 4)
        self.assertAlmostEqual(v["cpu_ms:postgres"], 400 / 4)
        self.assertFalse(listing["sql_evicted"])
        self.assertIn("| listing-miss | 4 | 1 | 50% | 10.0 | 9.00 | 3.00 |", md)
        self.assertIn("store-facets", md)

    def test_cadvisor_is_summed_per_workload_and_a_counter_that_fell_has_no_figure(self):
        def prom(api_a, api_b, pg):
            return (f'container_cpu_usage_seconds_total{{container="api",namespace="shop",pod="api-7d9f8b6c4-x2k9q"}} {api_a} 1\n'
                    f'container_cpu_usage_seconds_total{{container="api",namespace="shop",pod="api-7d9f8b6c4-abcde"}} {api_b} 1\n'
                    f'container_cpu_usage_seconds_total{{container="",namespace="shop",pod="api-7d9f8b6c4-abcde"}} 999 1\n'
                    f'container_cpu_usage_seconds_total{{container="POD",namespace="shop",pod="postgres-0"}} 999 1\n'
                    f'container_cpu_usage_seconds_total{{container="postgres",namespace="shop",pod="postgres-0"}} {pg} 1\n')
        snapshot(self.dir / "product-hit/before", 0, "10 1.0 0", es(0, 0, {}), 0, 0, 0, 0, prom=prom(1.0, 2.0, 5.0))
        # postgres restarted: its counter fell, so it has no figure (never a negative one); pg_stat_statements evicted entries.
        snapshot(self.dir / "product-hit/after", 10, "30 3.0 2", es(0, 0, {}), 0, 0, 2, 0, prom=prom(1.5, 2.5, 1.0))
        (self.dir / "product-hit/samples.jsonl").write_text(sample(cache="HIT") + "\n" + sample(cache="HIT") + "\n")
        rows, md = self.unit()
        v = rows[0]["per_view"]
        self.assertAlmostEqual(v["cpu_ms:api"], 1000 / 2)
        self.assertNotIn("cpu_ms:postgres", v)
        self.assertTrue(rows[0]["sql_evicted"])
        self.assertIn("10.0*", md)
        self.assertIn("Bez wiersza idle", md)

    def test_the_rows_of_k6_count_iterations_and_requests(self):
        for row, result in (("cart", {"iterations": 10, "failed_checks": 1, "dropped": 1}),
                            ("panel", {"panel": {"requests": 20, "server_error_rate": 0.1, "other_4xx": 1}})):
            snapshot(self.dir / f"{row}/before", 0, "0 0 0", es(0, 0, {}), 0, 0, 0, 0)
            snapshot(self.dir / f"{row}/after", 10, "40 4.0 0", es(0, 0, {}), 0, 20, 0, 0)
            (self.dir / row / ("unit.json" if row == "cart" else "panel.json")).write_text(json.dumps(result))
        rows, _ = self.unit()
        cart, panel = rows
        self.assertEqual((cart["views"], cart["failed"]), (10, 2))
        self.assertEqual((panel["views"], panel["failed"]), (20, 3))
        self.assertAlmostEqual(panel["per_view"]["sql_calls"], 2.0)

    def test_a_row_of_k6_without_its_result_has_no_views_and_the_table_is_still_written(self):
        snapshot(self.dir / "checkout/before", 0, "0 0 0", es(0, 0, {}), 0, 0, 0, 0)
        snapshot(self.dir / "checkout/after", 10, "40 4.0 0", es(0, 0, {}), 0, 20, 0, 0)
        (self.dir / "checkout/unit.json").write_text("")
        rows, md = self.unit()
        self.assertEqual(rows[0]["views"], 0)
        self.assertIn("| checkout | 0 |", md)

    def test_a_stats_group_first_used_in_the_row_counts_from_zero(self):
        snapshot(self.dir / "listing-miss/before", 0, "0 0 0", es(5, 10, {"panel-products": (5, 10)}), 0, 0, 0, 0)
        snapshot(self.dir / "listing-miss/after", 10, "0 0 0", es(9, 18, {"panel-products": (5, 10), "store-page": (4, 8)}), 0, 0, 0, 0)
        (self.dir / "listing-miss/samples.jsonl").write_text(sample() + "\n" + sample() + "\n")
        rows, _ = self.unit()
        self.assertAlmostEqual(rows[0]["per_view"]["es_group:store-page"], 2.0)
        self.assertAlmostEqual(rows[0]["per_view"]["es_group_ms:store-page"], 4.0)

    def test_no_row_is_an_error(self):
        done = subprocess.run(["python3", "-I", str(BASELINE), "unit", str(self.dir)], capture_output=True, text=True)
        self.assertEqual(done.returncode, 2)
        self.assertIn("no rows with both snapshots", done.stderr)


def run_script(env, cwd=None):
    return subprocess.run(["sh", str(SCRIPT)], capture_output=True, text=True, env={**os.environ, **env}, cwd=cwd, timeout=120)


class Refusals(unittest.TestCase):
    def test_wrong_settings_are_refused_before_anything_runs(self):
        out = tempfile.mkdtemp()
        for env, text in (({}, "set UNIT_OUT"),
                          ({"UNIT_OUT": out, "UNIT_ROWS": "listing-miss nonsense"}, "an unknown row: nonsense"),
                          ({"UNIT_OUT": out, "UNIT_RATE": "0"}, "not a positive number"),
                          ({"UNIT_OUT": out, "UNIT_BACKEND": "nonsense"}, "UNIT_BACKEND is compose or cluster"),
                          ({"UNIT_OUT": out, "UNIT_BACKEND": "cluster"}, "needs UNIT_POD"),
                          ({"UNIT_OUT": out, "UNIT_BACKEND": "cluster", "UNIT_POD": "p"}, "needs UNIT_STORE_ORIGIN")):
            with self.subTest(text):
                done = run_script({"UNIT_OUT": "", **env})
                self.assertEqual(done.returncode, 2, done.stderr)
                self.assertIn(text, done.stderr)


# The stub of docker for the backend cluster: every call is a line of $STUB_LOG; kubectl answers the counters (they grow by one
# step per snapshot, from $STUB_DIR/n), the pods, the nodes and the files the rows leave in the pod of the clients.
DOCKER = r"""#!/bin/sh
printf '%s\n' "$*" | tr '\n' ' ' >> "$STUB_LOG"; echo >> "$STUB_LOG"
n="$(cat "$STUB_DIR/n" 2>/dev/null || echo 0)"
case "$*" in
  *"exec postgres-0 -c postgres -- psql"*)
    n=$((n + 1)); echo "$n" > "$STUB_DIR/n"
    echo "$((n * 100)) $((n * 10)).5 0" ;;
  *"exec statefulset/elasticsearch"*)
    printf '{"_all":{"total":{"search":{"query_total":%s,"query_time_in_millis":%s,"groups":{"store-page":{"query_total":%s,"query_time_in_millis":1}}}}}}' "$((n * 4))" "$((n * 8))" "$((n * 4))" ;;
  *"exec statefulset/redis"*) echo "cmdstat_get:calls=$((n * 3)),usec=1" ;;
  *"get pods -l app.kubernetes.io/name=api"*) printf 'api-7d9f8b6c4-x2k9q\napi-7d9f8b6c4-abcde\n' ;;
  *"get pods -l app.kubernetes.io/name=varnish"*) printf 'varnish-5c6d7e8f9-qwert\n' ;;
  *"exec api-7d9f8b6c4-x2k9q -c api"* | *"exec api-7d9f8b6c4-abcde -c api"*) echo "caddy_http_request_duration_seconds_count{handler=\"vars\",server=\"srv0\"} $((n * 5))" ;;
  *"exec varnish-5c6d7e8f9-qwert -- varnishstat"*) printf 'MAIN.client_req %s\nMAIN.cache_hit 0\nMAIN.cache_miss %s\n' "$n" "$n" ;;
  *"get nodes"*) echo node-1 ;;
  *"get --raw /api/v1/nodes/node-1/proxy/metrics/cadvisor"*)
    echo "container_cpu_usage_seconds_total{container=\"api\",namespace=\"shop\",pod=\"api-7d9f8b6c4-x2k9q\"} $n 1"
    echo "container_cpu_usage_seconds_total{container=\"py\",namespace=\"shop\",pod=\"perf-measure-1-unit-x\"} 100 1"
    echo "container_cpu_usage_seconds_total{container=\"api\",namespace=\"other\",pod=\"api-7d9f8b6c4-x2k9q\"} 100 1" ;;
  *"exec p -c py -- cat /w/listing-miss.jsonl"*)
    printf '%s\n' '{"label":"open","kind":"leaf","target":"store","path":"/a","ok":true,"status":200,"headers":{"x-cache":"MISS"}}' \
      '{"label":"open","kind":"leaf","target":"store","path":"/b","ok":true,"status":200,"headers":{"x-cache":"MISS"}}' ;;
  *"exec p -c py -- cat /w/unit.json"*) echo '{"iterations": 4, "failed_checks": 0, "dropped": 0}' ;;
  *"exec p -c py -- cat /w/"*) echo '{}' ;;
esac
exit 0
"""


class Cluster(unittest.TestCase):
    def test_the_rows_run_in_the_pod_and_the_counters_are_read_from_the_services_of_the_cluster(self):
        tmp = pathlib.Path(tempfile.mkdtemp())
        (tmp / "bin").mkdir()
        (tmp / "bin/docker").write_text(DOCKER)
        (tmp / "bin/docker").chmod(0o755)
        (tmp / "kubeconfig").write_text("apiVersion: v1\n")
        log = tmp / "log"
        # A row of an earlier run in the same UNIT_OUT is not in the table of this one.
        snapshot(tmp / "out/search-miss/before", 0, "0 0 0", es(0, 0, {}), 0, 0, 0, 0)
        snapshot(tmp / "out/search-miss/after", 10, "9 9 0", es(0, 0, {}), 0, 0, 0, 0)
        done = run_script({"PATH": f"{tmp / 'bin'}:{os.environ['PATH']}", "STUB_LOG": str(log), "STUB_DIR": str(tmp), "KUBECONFIG": str(tmp / "kubeconfig"),
                           "UNIT_OUT": str(tmp / "out"), "UNIT_BACKEND": "cluster", "UNIT_POD": "p", "UNIT_STORE_ORIGIN": "https://store.example",
                           "UNIT_ROWS": "cart listing-miss panel", "UNIT_SECONDS": "1", "UNIT_SEED": "7"})
        self.assertEqual(done.returncode, 0, done.stdout + done.stderr)
        # The rows in the fixed order whatever UNIT_ROWS says: panel right after idle, while the session logged in with the pod is fresh
        # (here without a mix, so it is skipped).
        self.assertEqual([line.split()[1] for line in done.stdout.splitlines() if line.startswith("unit-cost: ") and "(from " in line],
                         ["idle", "panel", "listing-miss", "cart"])
        calls = log.read_text()
        self.assertIn("urls http://varnish http://varnish urls.json --listings 90 --products 10 --seed 7", calls)
        self.assertIn("--kinds leaf,department --target store --fit", calls)
        self.assertIn("exec p -c k6 -- env STORE_URL=http://store:3000 CHECKOUT_URL=http://store-checkout:3000 API_URL=http://api STORE_ORIGIN=https://store.example UNIT_DATA_OUT=/out/unit-data.json", calls)
        self.assertIn("UNIT_FLOW=cart UNIT_RATE=10 UNIT_SECONDS=1", calls)
        rows = json.loads((tmp / "out/unit.json").read_text())
        self.assertEqual([r["row"] for r in rows], ["idle", "listing-miss", "cart"])
        listing = rows[1]
        self.assertEqual((listing["views"], listing["miss_share"]), (2, 1.0))
        # Two replicas of the API summed; the pod of the clients and other namespaces left out of the CPU.
        self.assertEqual(sorted(k for k in listing["per_view"] if k.startswith("cpu_ms:")), ["cpu_ms:api"])
        self.assertIn("es_group:store-page", listing["per_view"])
        self.assertTrue((tmp / "out/listing-miss/before/caddy.txt").read_text().count("srv0") == 2)
        self.assertIn("| cart | 4 | 0 |", (tmp / "out/unit.md").read_text())


if __name__ == "__main__":
    unittest.main()
