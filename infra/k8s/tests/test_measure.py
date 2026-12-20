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
                          ({"MEASURE_STAGES": "unit", "MEASURE_UNIT_PANEL_MIX": "/nonexistent/mix.json"}, "MEASURE_UNIT_PANEL_MIX cannot be read")):
            with self.subTest(text):
                done, calls = self.run_measure(**env)
                self.assertEqual(done.returncode, 2, done.stderr)
                self.assertIn(text, done.stderr)
                self.assertEqual(calls, "")


if __name__ == "__main__":
    unittest.main()
