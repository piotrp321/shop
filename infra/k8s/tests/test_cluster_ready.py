"""all_ready of scripts/smoke.sh and scripts/load.sh: the cluster is ready when every version Job is complete, every StatefulSet rolled
out and every Deployment has its replicas of the chart rolled out and ready, but none for api-profiler (0 replicas unless switched
on, make profiler). The smoke test runs the default profile with one replica each; the load script takes the replicas the Deployment
asks for (the load profile runs several of store, store-checkout and worker-notifications), at least one. A Deployment with no replicas has no status counters at all: kubectl prints empty fields for them, which must count
as 0, not shift the other fields. The function is cut out of the script and runs against a stub of kc that prints the lines of a real
kubectl for the jsonpath of the script."""

import subprocess
import unittest

from support import REPO
from test_smoke_demo_data import cut_out

SCRIPTS = {"smoke": REPO / "infra/k8s/scripts/smoke.sh", "load": REPO / "infra/k8s/scripts/load.sh"}

# name generation observedGeneration spec.replicas status.replicas updatedReplicas readyReplicas availableReplicas
READY = "api 2 2 1 1 1 1 1\nstore 3 3 1 1 1 1 1\n"
# kubectl prints nothing for the counters a Deployment scaled to 0 has no more.
PROFILER_OFF = "api-profiler 1 1 0    \n"

STUB = r"""
kc() {
  case "$*" in
    *"get jobs"*) printf 'garage-init-r=1\nmigrate-r=1\nkeycloak-config-r=1\ninitialize-r=1\npurge-caches-r=1\nbackfill-r=1\n' ;;
    *"get deployments"*) printf '%s' "$DEPLOYMENTS" ;;
    *"get statefulsets"*) case "$*" in
      *currentRevision*) echo "postgres 1 1 1 1 1 postgres-1 postgres-1" ;;
      *) echo "1 1" ;;
    esac ;;
    *) echo "unexpected kc $*" >&2; return 1 ;;
  esac
}
"""


class AllReady(unittest.TestCase):
    def ready(self, script, deployments):
        text = SCRIPTS[script].read_text()
        functions = [cut_out("all_ready", text)]
        if script == "smoke":
            functions.insert(0, cut_out("statefulsets_in_rollout", text))
        body = "\n".join([STUB, *functions, "all_ready"])
        result = subprocess.run(["sh", "-c", body], env={"PATH": "/usr/bin:/bin", "DEPLOYMENTS": deployments},
                                capture_output=True, text=True, timeout=30)
        self.assertEqual("", result.stderr)
        return result.returncode == 0

    def test_one_replica_each_and_the_profiler_off_is_ready(self):
        for script in SCRIPTS:
            with self.subTest(script):
                self.assertTrue(self.ready(script, READY + PROFILER_OFF))
                self.assertTrue(self.ready(script, PROFILER_OFF + READY))

    def test_a_deployment_that_is_not_rolled_out_or_ready_is_not_ready(self):
        for line in ("api 3 2 1 1 1 1 1",      # the controller has not seen the last spec
                     "api 2 2 1 2 1 1 1",      # the old pod is still there
                     "api 2 2 1 1 0 1 1",      # the new pod is not created
                     "api 2 2 1 1 1   ",       # nothing is ready yet
                     "api 2 2 1 1 1 0 0",
                     "api 2 2 0    ",          # a Deployment of the chart without its replica
                     "api 2 2 1 1 1 1",        # a line kubectl did not print in full
                     "api"):
            for script in SCRIPTS:
                with self.subTest(script=script, line=line):
                    self.assertFalse(self.ready(script, READY + line + "\n" + PROFILER_OFF))

    def test_the_smoke_test_wants_exactly_one_replica(self):
        self.assertFalse(self.ready("smoke", READY + "api 2 2 2 2 2 2 2\n" + PROFILER_OFF))   # more replicas than the chart has

    def test_the_load_script_waits_for_all_the_replicas_a_deployment_asks_for(self):
        self.assertTrue(self.ready("load", READY + "worker-notifications 2 2 4 4 4 4 4\n" + PROFILER_OFF))
        for line in ("api 2 2 2 2 2 1 1",      # one of two replicas is not ready
                     "api 2 2 2 2 1 1 1",      # one of two replicas is not updated
                     "api 2 2 2 3 2 2 2",      # a surplus replica of the old version is still there
                     "api 2 2 2 2 2 2 1"):     # one of two replicas is not available
            with self.subTest(line=line):
                self.assertFalse(self.ready("load", READY + line + "\n" + PROFILER_OFF))

    def test_a_profiler_that_still_runs_is_not_ready(self):
        for line in ("api-profiler 2 2 0 1  1 1",   # scaled to 0, its pod still terminating
                     "api-profiler 2 2 1 1 1 1 1"):  # switched on: the smoke test never does, the chart has none
            for script in SCRIPTS:
                with self.subTest(script=script, line=line):
                    self.assertFalse(self.ready(script, READY + line + "\n"))


if __name__ == "__main__":
    unittest.main()
