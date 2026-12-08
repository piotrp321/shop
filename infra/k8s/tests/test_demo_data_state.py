"""status.sh and rerun.sh know the state of the demo data (docs/features/demo-scale/spec.md): the NetworkPolicy
shop-closed (the shop is closed), the Job demo-data-run of make generate, the active Jobs, a Secret of the photo pool that is left
(make generate deletes it on every exit it can catch and replaces one that a KILL left) and the label app.kubernetes.io/name: demo-data of the Job of the generator.
status runs against the stub of ssh of test_server_scripts.py, rerun against the stub of kubectl of
cluster_stub.py; the refusals change nothing, a failing read is an error."""

import json
import tempfile
import unittest

from cluster_stub import RERUN, ClusterStub, initial_state
from test_server_scripts import ServerScripts

HOST = "deploy@203.0.113.7"
CLOSED = "networkpolicy.networking.k8s.io/shop-closed\n"


class StatusDemoData(ServerScripts):
    def status(self, **env):
        return self.run_script("status.sh", HOST, **env)

    def test_a_name_of_a_job_initialize_with_unusual_characters_is_not_put_on_a_command_line(self):
        result = self.status(STUB_INIT_JOBS="initialize;rm\n")
        self.assertEqual(1, result.returncode)
        self.assertIn("unexpected name", result.stderr)
        self.assertFalse([call for call in self.calls() if "--container=initialize" in call])

    def test_the_reads_only_read(self):
        self.status(STUB_CLOSED=CLOSED)
        # The last call reads the test accounts of the panel in the Keycloak container (tests/test_server_scripts.py).
        reads = self.calls()[5:-1]
        self.assertIn("exec -i deploy/keycloak -c keycloak -- sh -s -- status", self.calls()[-1])
        self.assertEqual(6, len(reads), reads)
        for call in reads:
            call = call.split("k3s kubectl", 1)[1]
            self.assertRegex(call, r" (get|logs) ")
            for verb in ("apply", "delete", "create", "exec", "patch", "edit", "replace", "scale"):
                self.assertNotRegex(call, rf"\b{verb}\b")


class RerunDemoData(unittest.TestCase):
    GENERATOR = {"labels": {"app.kubernetes.io/name": "demo-data"}, "state": "Failed", "log": "", "env": {"DEMO_DATA_CONFIRM": "x"}, "deadline": 3600}

    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)

    def cluster(self, **changes):
        state = initial_state()
        state["jobs"]["demo-data-manual-1"] = json.loads(json.dumps(self.GENERATOR))
        state.update(changes)
        return ClusterStub(tempfile.mkdtemp(dir=self.tmp.name), state)

    def test_a_job_with_the_label_of_the_generator_is_refused_and_nothing_is_deleted_or_created(self):
        cluster = self.cluster()
        result = cluster.run(RERUN, "demo-data-manual-1", answer="")
        self.assertNotEqual(0, result.returncode)
        self.assertIn("make generate", result.stderr)
        self.assertIn("demo-data-manual-1", result.stderr)
        state = cluster.state()
        self.assertEqual([], state["deleted"])
        self.assertEqual([], state["created"])
        self.assertIn("demo-data-manual-1", state["jobs"])
        self.assertNotIn("created again", result.stdout)
        for call in cluster.calls():
            verb = call[2] if call[:1] == ["-n"] else call[0]
            self.assertNotIn(verb, ("delete", "create"), call)

    def test_the_label_decides_not_the_name(self):
        cluster = self.cluster()
        state = cluster.state()
        state["jobs"]["migrate-2b"]["labels"]["app.kubernetes.io/name"] = "demo-data"
        (cluster.root / "state.json").write_text(json.dumps(state))
        result = cluster.run(RERUN, "migrate-2b", answer="")
        self.assertNotEqual(0, result.returncode)
        self.assertIn("make generate", result.stderr)
        self.assertEqual([], cluster.state()["deleted"])

    def test_a_cluster_that_cannot_be_read_is_an_error_and_nothing_is_deleted(self):
        cluster = self.cluster(broken=True)
        result = cluster.run(RERUN, "initialize-4d", answer="")
        self.assertEqual(1, result.returncode)
        self.assertEqual([], cluster.state()["deleted"])
        self.assertEqual([], cluster.state()["created"])


if __name__ == "__main__":
    unittest.main()
