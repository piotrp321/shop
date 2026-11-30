"""The phases of the smoke test with a rebuild of the search index that goes on while a revision is deployed (scripts/smoke.sh
`check_deploy_during_rebuild` and `check_rebuild_of_another_document_version`; docs/features/async-indexing/spec.md):

  - A: worker-indexing at zero replicas, catalog:reindex --async --batch-size 1 (one batch per product waits in the queue), the chart
    upgraded to a new revision, its Job migrate completes while the run is active, two replicas take the batches and the run succeeds with
    the alias on the new index and a document per product;
  - B: the index of the run gets _meta.document_version 99; while the run still waits in the queue, catalog:search-index:setup (the command of
    the Job migrate) refuses the deployment as incompatible; then one replica takes the batches: the run fails, the alias stays on the
    previous index and the index of the run is deleted.

The functions of the phases are cut out of smoke.sh (the script itself needs Docker and a cluster) and run against a stub of kubectl that
answers by the command and logs every call. The run is the state of the stub: it is `running` while worker-indexing has no replica and
what STUB_FINAL says once it has one. Elasticsearch, the helm upgrade and the waits that read the whole cluster are stubs of the test."""

import os
import pathlib
import subprocess
import tempfile
import unittest

from support import REPO
from test_smoke_demo_data import cut_out

SMOKE = REPO / "infra/k8s/scripts/smoke.sh"
FUNCTIONS = ("kc", "sql", "count", "wait_no_pods", "run_field", "run_failure", "expect_run_active", "start_rebuild", "wait_run_final",
             "wait_new_job", "alias_indices", "check_deploy_during_rebuild", "check_rebuild_of_another_document_version")
RUN = "0b8e63b4-3a5c-4a39-a3a8-2f4d1d9b7c11"

# The scenario is the variables STUB_*: STUB_PRODUCTS (the products, default 5), STUB_FINAL (what the run ends as once a replica of
# worker-indexing exists: succeeded or failed), STUB_NO_RUN_ID (the command prints no run), STUB_BATCHES (the batches of the run, default
# the products), STUB_DIES_AT_INSTALL (the run fails as soon as the chart is upgraded), STUB_ALIAS_MOVES (the alias is on the new index
# whatever the run ended as), STUB_INDEX_STAYS (Elasticsearch still has the index of the run), STUB_DOCUMENTS (the documents the run
# counted, default the products), STUB_LISTED_AFTER (what the API lists after the run, default 12), STUB_SET_VERSION_FAILS, STUB_SETUP
# (what catalog:search-index:setup does: refuses, the default, passes, or fails for another reason).
KUBECTL = r"""#!/bin/sh
printf '%s\n' "$*" >> "$STUB_LOG"
d="$STUB_DIR"
products="${STUB_PRODUCTS:-5}"
run_status() {
  if [ -n "${STUB_DIES_AT_INSTALL:-}" ] && [ -e "$d/installed" ]; then echo failed
  elif [ -e "$d/workers-up" ]; then echo "${STUB_FINAL:-succeeded}"
  else echo running; fi
}
case "$*" in
  *"scale deployment/worker-indexing --replicas=0"*) rm -f "$d/workers-up" ;;
  *"scale deployment/worker-indexing --replicas="*) touch "$d/workers-up" ;;
  *"get pods -l app.kubernetes.io/name=worker-indexing"*) ;;
  *"catalog:reindex --async --batch-size 1"*)
    if [ -n "${STUB_REINDEX_FAILS:-}" ]; then echo "The search index was not rebuilt: a run is active."; exit 1; fi
    if [ -n "${STUB_NO_RUN_ID:-}" ]; then echo "All batches sent."; exit 0; fi
    touch "$d/started"
    echo " Run 0b8e63b4-3a5c-4a39-a3a8-2f4d1d9b7c11: all batches sent (1 products per batch)." ;;
  *"catalog:search-index:setup"*)
    case "${STUB_SETUP:-refuses}" in
      passes) echo " [OK] The rebuild run 0b8e63b4 writes the index of this version"; exit 0 ;;
      other) echo " [ERROR] No alive nodes. All the 1 nodes seem to be down."; exit 1 ;;
      *) printf ' [ERROR] The rebuild run 0b8e63b4 writes the index "products-new", which this version cannot confirm (another index\n         definition or document version, or no longer there): this deployment is incompatible\n         with the rebuild and is refused, nothing changed.\n'; exit 1 ;;
    esac ;;
  *"get jobs -l app.kubernetes.io/name=migrate"*) printf 'migrate-old 1\n'; [ ! -e "$d/installed" ] || printf 'migrate-new 1\n' ;;
  *"SELECT count(*) FROM catalog_product"*) echo "$products" ;;
  *"SELECT status FROM catalog_search_rebuild_run"*) run_status ;;
  *"SELECT total_batches FROM catalog_search_rebuild_run"*) echo "${STUB_BATCHES:-$products}" ;;
  *"SELECT done_batches FROM catalog_search_rebuild_run"*) if [ -e "$d/workers-up" ]; then echo "$products"; else echo 0; fi ;;
  *"SELECT documents FROM catalog_search_rebuild_run"*) echo "${STUB_DOCUMENTS:-$products}" ;;
  *"SELECT target_index FROM catalog_search_rebuild_run"*) echo products-new ;;
  *"SELECT failure FROM catalog_search_rebuild_run"*) echo "the index is of another version of the documents" ;;
esac
exit 0
"""

# The functions of the test that stand for what needs a pod, the helm upgrade or the whole cluster.
STUBS = r"""
log() { :; }
es() {
  printf 'es %s\n' "$*" >> "$STUB_LOG"
  case "$2" in
    /_alias/products)
      alias=products-old
      # The alias moves when the run ended as succeeded (or when the scenario moves it), and only after the run was started.
      if [ -e "$STUB_DIR/started" ]; then
        if [ -n "${STUB_ALIAS_MOVES:-}" ] || { [ -e "$STUB_DIR/workers-up" ] && [ "${STUB_FINAL:-succeeded}" = succeeded ]; }; then alias=products-new; fi
      fi
      printf '200\n{"%s":{"aliases":{"products":{}}}}\n' "$alias" ;;
    /products-new) if [ -n "${STUB_INDEX_STAYS:-}" ]; then printf '200\n{}\n'; else printf '404\n{}\n'; fi ;;
  esac
}
es_set_document_version() {
  printf 'es_set_document_version %s\n' "$*" >> "$STUB_LOG"
  [ -z "${STUB_SET_VERSION_FAILS:-}" ]
}
listed_products() { if [ -e "$STUB_DIR/installed" ]; then echo "${STUB_LISTED_AFTER:-12}"; else echo 12; fi; }
job_name() { echo migrate-old; }
retag() { printf 'retag %s\n' "$*" >> "$STUB_LOG"; }
import_images() { printf 'import_images %s\n' "$*" >> "$STUB_LOG"; }
install() { printf 'install %s\n' "$*" >> "$STUB_LOG"; touch "$STUB_DIR/installed"; }
wait_ready() { printf 'wait_ready %s\n' "$*" >> "$STUB_LOG"; }
check_failures() { return 0; }
dump_state() { echo "dump_state" >> "$STUB_LOG"; }
"""


class Phase(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.base = pathlib.Path(self.tmp.name)
        (self.base / "bin").mkdir()
        for name, text in (("kubectl", KUBECTL), ("sleep", "#!/bin/sh\nexit 0\n")):
            (self.base / "bin" / name).write_text(text)
            (self.base / "bin" / name).chmod(0o755)
        self.log = self.base / "log"

    def tearDown(self):
        self.tmp.cleanup()

    def run_phase(self, phase, **env):
        # A fresh cluster for every run: worker-indexing at its one replica of the chart, no upgrade yet.
        for name in ("workers-up", "installed", "started"):
            (self.base / name).unlink(missing_ok=True)
        (self.base / "workers-up").touch()
        self.log.write_text("")
        text = SMOKE.read_text()
        script = "\n".join(["set -eu", "namespace=shop", "serving_revision=r2", STUBS] + [cut_out(n, text) for n in FUNCTIONS] + [phase])
        variables = {"PATH": f"{self.base / 'bin'}:{os.environ['PATH']}", "STUB_LOG": str(self.log), "STUB_DIR": str(self.base), "SMOKE_POLL": "1", **env}
        return subprocess.run(["sh", "-c", script], env=variables, capture_output=True, text=True, timeout=60)

    def deploy(self, **env):
        return self.run_phase("check_deploy_during_rebuild", **env)

    def other_version(self, **env):
        return self.run_phase("check_rebuild_of_another_document_version", **env)

    def calls(self):
        return self.log.read_text().splitlines()

    def index(self, fragment, start=0):
        """The position of the first call after `start` that contains the fragment (the test fails when there is none)."""
        for position, call in enumerate(self.calls()):
            if position >= start and fragment in call:
                return position
        self.fail(f"no call with '{fragment}' after {start}: {self.calls()}")

    def count(self, fragment):
        return len([call for call in self.calls() if fragment in call])

    # A: a deployment while the run waits in the queue

    def test_the_chart_is_upgraded_while_the_run_waits_and_two_replicas_end_it(self):
        result = self.deploy()
        self.assertEqual(0, result.returncode, result.stderr)
        stopped = self.index("scale deployment/worker-indexing --replicas=0")
        started = self.index("catalog:reindex --async --batch-size 1", stopped)
        retag = self.index("retag r2 r5", started)
        imported = self.index("import_images r5", retag)
        upgraded = self.index("install r5", imported)
        stopped_again = self.index("scale deployment/worker-indexing --replicas=0", upgraded)
        migrate = self.index("get jobs -l app.kubernetes.io/name=migrate", stopped_again)
        two = self.index("scale deployment/worker-indexing --replicas=2", migrate)
        rollout = self.index("rollout status deployment/worker-indexing", two)
        final = self.index("SELECT status FROM catalog_search_rebuild_run", rollout)
        one = self.index("scale deployment/worker-indexing --replicas=1", final)
        self.assertEqual(len(self.calls()) - 1, self.index("wait_ready upgrade r5 during a rebuild", one), "the cluster is settled last")
        self.assertIn("the Job migrate-new (catalog:search-index:setup) completed while the run " + RUN + " was active", result.stdout)
        self.assertIn("alias products is on products-new with 5 documents", result.stdout)

    def test_the_later_upgrades_go_on_from_the_revision_the_phase_leaves(self):
        self.assertIn('retag "$serving_revision" r3', SMOKE.read_text())
        self.assertIn('retag "$serving_revision" r4', SMOKE.read_text())
        self.assertIn('api:$serving_revision True', SMOKE.read_text())
        result = self.run_phase('check_deploy_during_rebuild; echo "serving $serving_revision"')
        self.assertIn("serving r5", result.stdout)

    def test_a_run_that_is_not_waiting_with_a_batch_per_product_fails_before_the_upgrade(self):
        result = self.deploy(STUB_BATCHES="3")
        self.assertNotEqual(0, result.returncode)
        self.assertIn("does not wait with 5 batches in the queue", result.stderr)
        self.assertEqual(0, self.count("install "))

    def test_a_command_that_fails_or_names_no_run_fails_before_the_upgrade(self):
        for variables, text in (({"STUB_REINDEX_FAILS": "1"}, "catalog:reindex --async failed:\nThe search index was not rebuilt: a run is active."),
                                ({"STUB_NO_RUN_ID": "1"}, "did not name the run")):
            with self.subTest(variables):
                result = self.deploy(**variables)
                self.assertNotEqual(0, result.returncode)
                self.assertIn(text, result.stderr)
                self.assertEqual(0, self.count("install "))

    def test_a_run_that_ended_during_the_deployment_fails_the_phase_before_the_replicas_are_scaled_up(self):
        result = self.deploy(STUB_DIES_AT_INSTALL="1")
        self.assertNotEqual(0, result.returncode)
        self.assertIn("the run " + RUN + " is 'failed', not active", result.stderr)
        self.assertEqual(0, self.count("--replicas=2"))

    def test_a_run_that_does_not_succeed_fails_the_phase_with_its_reason(self):
        result = self.deploy(STUB_FINAL="failed")
        self.assertNotEqual(0, result.returncode)
        self.assertIn("is failed: the index is of another version of the documents", result.stderr)
        self.assertEqual(0, self.count("wait_ready"))

    def test_a_run_that_counted_other_documents_than_the_products_fails_the_phase(self):
        result = self.deploy(STUB_DOCUMENTS="4")
        self.assertNotEqual(0, result.returncode)
        self.assertIn("indexed 4 documents, the database has 5 products", result.stderr)

    def test_an_api_that_lists_other_products_after_the_run_fails_the_phase(self):
        result = self.deploy(STUB_LISTED_AFTER="11")
        self.assertNotEqual(0, result.returncode)
        self.assertIn("lists 11 products after the run, 12 before it", result.stderr)

    def test_the_wait_for_a_new_job_fails_with_the_old_job_only(self):
        result = self.run_phase("wait_new_job migrate migrate-old 0")
        self.assertNotEqual(0, result.returncode)
        self.assertIn("no new Job migrate (other than migrate-old) completed in 0 s", result.stderr)

    def test_the_wait_for_the_end_of_a_run_fails_at_its_limit(self):
        result = self.run_phase("kc scale deployment/worker-indexing --replicas=0; wait_run_final " + RUN + " 0")
        self.assertNotEqual(0, result.returncode)
        self.assertIn("the run " + RUN + " is still running (batches 0 of 5) after 0 s", result.stderr)

    # B: an index of another version of the documents

    def test_the_index_of_the_run_gets_the_version_2_before_a_replica_takes_a_batch(self):
        result = self.other_version(STUB_FINAL="failed")
        self.assertEqual(0, result.returncode, result.stderr)
        stopped = self.index("scale deployment/worker-indexing --replicas=0")
        started = self.index("catalog:reindex --async --batch-size 1", stopped)
        changed = self.index("es_set_document_version products-new 99", started)
        refused = self.index("exec deployment/api -- bin/console catalog:search-index:setup", changed)
        one = self.index("scale deployment/worker-indexing --replicas=1", refused)
        self.assertGreater(self.index("SELECT status FROM catalog_search_rebuild_run", one), one)
        self.assertEqual(0, self.count("install "), "no deployment in this phase")
        self.assertIn("the alias products stays on products-old and products-new is deleted", result.stdout)
        self.assertIn("catalog:search-index:setup (the Job migrate) refuses a deployment beside the run", result.stdout)

    def test_a_setup_that_passes_beside_the_run_on_an_index_of_another_version_fails_the_phase_before_the_replica(self):
        result = self.other_version(STUB_FINAL="failed", STUB_SETUP="passes")
        self.assertNotEqual(0, result.returncode)
        self.assertIn("catalog:search-index:setup succeeded beside the run on an index of another document version", result.stderr)
        self.assertEqual(0, self.count("--replicas=1"))

    def test_a_setup_that_fails_for_another_reason_fails_the_phase_before_the_replica(self):
        result = self.other_version(STUB_FINAL="failed", STUB_SETUP="other")
        self.assertNotEqual(0, result.returncode)
        self.assertIn("catalog:search-index:setup failed, but not as an incompatible deployment", result.stderr)
        self.assertIn("No alive nodes", result.stderr)
        self.assertEqual(0, self.count("--replicas=1"))

    def test_a_run_that_succeeds_on_an_index_of_another_version_fails_the_phase(self):
        result = self.other_version(STUB_FINAL="succeeded")
        self.assertNotEqual(0, result.returncode)
        self.assertIn("is succeeded, not failed, on an index of another document version", result.stderr)

    def test_an_alias_that_moved_to_the_index_of_the_failed_run_fails_the_phase(self):
        result = self.other_version(STUB_FINAL="failed", STUB_ALIAS_MOVES="1")
        self.assertNotEqual(0, result.returncode)
        self.assertIn("the alias products is on 'products-new' after the failed run, not on products-old", result.stderr)

    def test_an_index_of_the_failed_run_that_is_not_deleted_fails_the_phase(self):
        result = self.other_version(STUB_FINAL="failed", STUB_INDEX_STAYS="1")
        self.assertNotEqual(0, result.returncode)
        self.assertIn("the index products-new of the failed run still exists (Elasticsearch answers '200')", result.stderr)

    def test_a_mapping_that_cannot_be_changed_fails_the_phase_before_the_replica_is_started(self):
        result = self.other_version(STUB_FINAL="failed", STUB_SET_VERSION_FAILS="1")
        self.assertNotEqual(0, result.returncode)
        self.assertIn("_meta.document_version of products-new could not be set to 99", result.stderr)
        self.assertEqual(0, self.count("--replicas=1"))

    # Where the phases stand in smoke.sh

    def test_the_phases_come_after_make_reindex_and_before_the_failing_migration(self):
        text = SMOKE.read_text()
        main = text[text.index('log "make reindex: the rebuild'):]
        order = [main.index(fragment) for fragment in (
            "check_reindex\n", "serving_revision=r2\n", "check_deploy_during_rebuild\n", "check_rebuild_of_another_document_version\n",
            'log "upgrade r3: a migration that fails"')]
        self.assertEqual(sorted(order), order)

    def test_the_images_of_the_revision_r5_are_removed_with_the_others(self):
        self.assertIn("for tag in r1 r2 r3 r4 r5; do", SMOKE.read_text())


if __name__ == "__main__":
    unittest.main()
