"""scripts/measure.sh (make -C infra/k8s measure) on a stub of docker: the settings of the stages w1 and unit it refuses (exit 2, a
message) before the cluster is touched (no call of docker: kubectl of tools.sh is `docker run <kubectl image> ...`). The stages
themselves need a cluster; the unit cost they run is tested by load/test/test_unit_cost.py (the backend cluster on a stub)."""

import os
import pathlib
import subprocess
import tempfile
import unittest

from support import REPO

SCRIPT = REPO / "infra/k8s/scripts/measure.sh"


class Refusals(unittest.TestCase):
    def setUp(self):
        self.tmp = pathlib.Path(tempfile.mkdtemp())
        (self.tmp / "bin").mkdir()
        (self.tmp / "bin/docker").write_text('#!/bin/sh\necho "$*" >> "$STUB_LOG"\nexit 0\n')
        (self.tmp / "bin/docker").chmod(0o755)
        (self.tmp / "kubeconfig").write_text("apiVersion: v1\n")
        (self.tmp / "out").mkdir()

    def run_measure(self, **env):
        log = self.tmp / "log"
        done = subprocess.run(["sh", str(SCRIPT)], capture_output=True, text=True, timeout=60,
                              env={**os.environ, "PATH": f"{self.tmp / 'bin'}:{os.environ['PATH']}", "STUB_LOG": str(log),
                                   "KUBECONFIG": str(self.tmp / "kubeconfig"), "MEASURE_OUT": str(self.tmp / "out"), **env})
        return done, log.read_text() if log.exists() else ""

    def test_wrong_settings_of_w1_and_unit_are_refused_before_the_cluster_is_touched(self):
        for env, text in (({"MEASURE_STAGES": "w1", "MEASURE_TIMEOUT": "1000"}, "the stage w1 needs up to 1206 s"),
                          ({"MEASURE_STAGES": "w1", "MEASURE_W1_RATE": "0"}, "not a positive number: 0"),
                          ({"MEASURE_STAGES": "unit", "MEASURE_UNIT_ROWS": "idle cart nonsense"}, "an unknown row of MEASURE_UNIT_ROWS: nonsense"),
                          ({"MEASURE_STAGES": "unit", "MEASURE_UNIT_SECONDS": "x"}, "not a positive number: x"),
                          ({"MEASURE_STAGES": "shop", "MEASURE_SHOP_ENV": "RUN_SEED=x1"}, "RUN_SEED is a whole number, got 'x1'"),
                          ({"MEASURE_STAGES": "shop", "MEASURE_SHOP_ENV": "SHOP_LEVEL=middle"}, "SHOP_LEVEL is ambitious or basic, got 'middle'"),
                          ({"MEASURE_STAGES": "shop", "MEASURE_SHOP_ENV": "LOAD_SEED=3"}, "LOAD_SEED is set by the stage shop itself"),
                          ({"MEASURE_STAGES": "shop", "MEASURE_SHOP_K6_CPU": "0"}, "MEASURE_SHOP_K6_CPU is a positive number or millicores"),
                          ({"MEASURE_STAGES": "shop", "MEASURE_SHOP_K6_CPU": "2cores"}, "MEASURE_SHOP_K6_CPU is a positive number or millicores"),
                          ({"MEASURE_STAGES": "shop", "MEASURE_SHOP_K6_MEMORY": "3G"}, "MEASURE_SHOP_K6_MEMORY is <number>Mi or <number>Gi, got '3G'"),
                          ({"MEASURE_STAGES": "unit", "MEASURE_UNIT_PANEL_MIX": "/nonexistent/mix.json"}, "MEASURE_UNIT_PANEL_MIX cannot be read")):
            with self.subTest(text):
                done, calls = self.run_measure(**env)
                self.assertEqual(done.returncode, 2, done.stderr)
                self.assertIn(text, done.stderr)
                self.assertEqual(calls, "")


class Script(unittest.TestCase):
    """The text of the script: what its stages need a cluster to show."""

    text = SCRIPT.read_text()

    def test_the_stage_shop_reads_the_pages_through_varnish_with_the_host_of_the_ingress(self):
        self.assertIn('{name: STORE_URL, value: "http://varnish"}', self.text)
        self.assertIn('{name: STORE_HOST, value: "$store_host"}', self.text)
        self.assertIn('{name: CHECKOUT_URL, value: "http://store-checkout:3000"}', self.text)
        self.assertNotIn('{name: STORE_URL, value: "http://store:3000"}', self.text)
        self.assertIn("varnish_counters", self.text)

    def test_the_run_seed_is_the_start_of_the_run_unless_given_and_is_recorded(self):
        self.assertIn('*) shop_env="${shop_env:+$shop_env }RUN_SEED=$(date -u +%s)" ;;', self.text)
        self.assertIn('run_seed=$run_seed', self.text)
        self.assertIn('for setting in $shop_env; do', self.text)  # the setting reaches the Job as an environment variable

    def test_the_limits_of_the_k6_container_of_the_stage_shop_are_set_by_variables_and_recorded(self):
        self.assertIn('limits: {cpu: "$shop_k6_cpu", memory: $shop_k6_memory}', self.text)
        self.assertIn('shop_k6_cpu="${MEASURE_SHOP_K6_CPU:-2}"', self.text)
        self.assertIn('shop_k6_memory="${MEASURE_SHOP_K6_MEMORY:-3Gi}"', self.text)
        self.assertIn("shop_k6_cpu=$shop_k6_cpu shop_k6_memory=$shop_k6_memory", self.text)

    def test_the_unit_stage_has_its_own_seed(self):
        self.assertIn("unit_seed=$((seed + 100000))", self.text)
        self.assertIn('UNIT_SEED="$unit_seed"', self.text)
        self.assertNotIn('UNIT_SEED="$seed"', self.text)

    def test_the_report_of_a_stage_goes_to_its_txt_file(self):
        stages = self.text.count("echo '##URLS ")
        self.assertEqual(self.text.count("echo '##TXT "), stages)
        self.assertIn('/^##TXT /    { ext = "txt"; next }', self.text)

    def hits(self, before, after):
        directory = pathlib.Path(tempfile.mkdtemp())
        (directory / "before").write_text(before)
        (directory / "after").write_text(after)
        function = self.text[self.text.index("varnish_hits() {"):]
        function = function[:function.index("\n}\n") + 3]
        done = subprocess.run(["sh", "-c", f'{function}\nvarnish_hits "$1" "$2"', "sh", str(directory / "before"), str(directory / "after")],
                              capture_output=True, text=True, timeout=30)
        self.assertEqual(done.returncode, 0, done.stderr)
        return done.stdout

    def test_varnish_hits_are_the_difference_of_the_counters(self):
        before = "MAIN.client_req 10 x\nMAIN.cache_hit 4 x\nMAIN.cache_miss 3 x\n"
        after = "MAIN.client_req 110 x\nMAIN.cache_hit 84 x\nMAIN.cache_miss 13 x\n"
        self.assertIn("client_req=100 cache_hit=80 cache_miss=10 hit_share_of_requests=80.0%", self.hits(before, after))

    def test_varnish_hits_refuse_counters_that_do_not_match(self):
        before = "MAIN.client_req 10 x\nMAIN.cache_hit 4 x\nMAIN.cache_miss 3 x\n"
        after = "MAIN.client_req 110 x\nMAIN.cache_hit 84 x\nMAIN.cache_miss 13 x\n"
        for name, b, a in (("unread before", "", after), ("a counter fell", after, before), ("nothing read", "", "")):
            with self.subTest(name):
                self.assertIn("unknown", self.hits(b, a))


if __name__ == "__main__":
    unittest.main()
