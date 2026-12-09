"""make -C infra/k8s reindex: scripts/reindex.sh (docs/features/search/spec.md, "Infrastruktura") against a stub of docker that plays a
cluster for kubectl (the CronJob reindex, the Jobs and the index of the alias products in a state file) and runs the python of
tools.sh: the refusals that change nothing, the confirmation, the Job from the CronJob, and what a failed or a useless run says."""

import json
import os
import pathlib
import re
import subprocess
import tempfile
import unittest

from support import REPO

SCRIPT = REPO / "infra/k8s/scripts/reindex.sh"
OLD_INDEX = "products_20261120135319397_b9bde0"
NEW_INDEX = "products_20261125101500123_0a1b2c"
REPORT = "Search index rebuilt: 1000191 documents.\n"

# The stub of docker: `docker run ... <image> <arguments>`. The python image runs python itself; the kubectl image plays the cluster of
# $STUB_DIR/state.json. Every kubectl call is a JSON line (its arguments) in $STUB_LOG.
DOCKER = r'''#!/usr/bin/env python3
import json, os, sys

args = sys.argv[1:]
assert args[0] == "run", args
i = 1
while args[i].startswith("-"):
    i += 2 if args[i] in ("-u", "-e", "-v", "-w", "--network") else 1
image, rest = args[i], args[i + 1:]
if image.startswith("python:"):
    os.execvp(rest[0], rest)

state_path = os.path.join(os.environ["STUB_DIR"], "state.json")
with open(state_path) as f:
    state = json.load(f)
with open(os.environ["STUB_LOG"], "a") as f:
    f.write(json.dumps(rest) + "\n")


def save():
    with open(state_path, "w") as f:
        json.dump(state, f)


def fail(message):
    sys.stderr.write(message + "\n")
    sys.exit(1)


def job_doc(name):
    job = state["jobs"][name]
    conditions = [] if job["state"] == "Running" else [{"type": job["state"], "status": "True"}]
    owner = [{"apiVersion": "batch/v1", "kind": "CronJob", "name": job["owner"]}] if job.get("owner") else []
    return {"kind": "Job", "metadata": {"name": name, "ownerReferences": owner},
            "spec": {"activeDeadlineSeconds": job.get("deadline", 21600)}, "status": {"conditions": conditions}}


assert rest[:2] == ["-n", state["namespace"]], rest
rest = rest[2:]
verb = rest[0]
if state.get("unreachable"):
    fail("The connection to the server was refused")

if verb == "get" and rest[1] == "cronjob":
    if state["cronjob"] is None:
        fail('Error from server (NotFound): cronjobs.batch "reindex" not found')
    assert rest[2:] == ["reindex", "-o", 'jsonpath={.spec.jobTemplate.spec.template.spec.initContainers[?(@.name=="indexing-scale-up")].args[2]} '
                        '{.spec.jobTemplate.spec.template.spec.initContainers[?(@.name=="indexing-scale-back")].lifecycle.preStop.exec.command[3]}'], rest
    # The argument of the init container that scales worker-indexing for the rebuild and that of the preStop of the sidecar that scales
    # it back; None: a CronJob of a chart without it (kubectl prints nothing for a missing field).
    up, back = state["rebuild_replicas"], state["back_replicas"]
    print(("" if up is None else f"--replicas={up}") + " " + ("" if back is None else f"--replicas={back}"), end="")
elif verb == "get" and rest[1] == "deployment" and rest[4] == "jsonpath={.spec.replicas}":
    assert rest[2] == "worker-indexing", rest
    # The replicas after the Job, one answer per question; the last one stays.
    answer = state["replicas_after"][0]
    if len(state["replicas_after"]) > 1:
        state["replicas_after"].pop(0)
        save()
    print(answer, end="")
elif verb == "get" and rest[1] == "deployment":
    assert rest[2:] == ["worker-indexing", "-o", "jsonpath={.status.readyReplicas}"], rest
    if state["indexing_ready"] is None:
        fail('Error from server (NotFound): deployments.apps "worker-indexing" not found')
    # kubectl prints nothing for a Deployment with no ready replica (the field is absent).
    print(state["indexing_ready"] or "", end="")
elif verb == "get" and rest[1] == "jobs":
    print(json.dumps({"items": [job_doc(name) for name in state["jobs"]]}))
    # The Jobs that start after the first listing: while the script waits for the answer.
    if state.get("late_jobs"):
        state["jobs"].update(state.pop("late_jobs"))
        save()
elif verb == "get" and rest[1] == "job":
    print(json.dumps(job_doc(rest[2])))
elif verb == "exec":
    assert rest[1:5] == ["statefulset/elasticsearch", "--", "curl", "-fsS"], rest
    assert rest[5] == "http://localhost:9200/_cat/indices/products?format=json&h=index,pri,docs.count", rest
    answer = state["indices"][0]
    if len(state["indices"]) > 1:
        state["indices"].pop(0)
        save()
    if answer is None:
        fail("curl: (22) The requested URL returned error: 503")
    print(json.dumps(answer))
elif verb == "create" and rest[1] == "job":
    assert rest[3:] == ["--from=cronjob/reindex", "--dry-run=client", "-o", "json"], rest
    print(json.dumps({"kind": "Job", "metadata": {"name": rest[2], "ownerReferences": [{"kind": "CronJob", "name": "reindex"}]}, "spec": {}}))
elif verb == "create":
    assert rest[1:] == ["-f", "-"], rest
    doc = json.load(sys.stdin)
    if state.get("create_fails"):
        fail("Error from server (Forbidden): jobs.batch is forbidden")
    state["jobs"][doc["metadata"]["name"]] = {"state": state["outcome"], "owner": "reindex", "log": state["log"]}
    state["created"].append(doc["metadata"]["name"])
    state["events"].append("job created")
    save()
elif verb == "logs" and rest[2] == "--container=indexing-scale-up":
    print(f"deployment.apps/worker-indexing scaled", end="")
elif verb == "logs":
    assert rest[2] == "--container=reindex", rest
    print(state["jobs"][rest[1].split("/", 1)[1]]["log"], end="")
else:
    fail("unknown kubectl call " + " ".join(rest))
'''


def index(name, shards, documents=1000191):
    return [{"index": name, "pri": str(shards), "docs.count": str(documents)}]


def initial_state(**changes):
    state = {
        "namespace": "shop",
        "cronjob": {},
        # workers.indexing.rebuildReplicas of the deployed chart (the argument of the init container indexing-scale-up of the CronJob).
        "rebuild_replicas": 12,
        # workers.indexing.replicas of the deployed chart (the argument of the preStop of the sidecar indexing-scale-back).
        "back_replicas": 2,
        # The replicas of worker-indexing the script reads after the Job: the scale back is there after a moment.
        "replicas_after": [12, 2],
        # The ready replicas of the Deployment worker-indexing: a number, or None for a cluster without it.
        "indexing_ready": 2,
        "jobs": {
            "migrate-2b": {"state": "Complete"},
            "initialize-6f": {"state": "Complete"},
            "queue-check-29384755": {"state": "Running", "owner": "queue-check"},
        },
        # The answers of Elasticsearch for the index of the alias, one per question; the last one stays.
        # The index of the alias has several shards (before the rebuild of the model with one), the new one has one.
        "indices": [index(OLD_INDEX, 4), index(NEW_INDEX, 1, 2401957)],
        "outcome": "Complete",
        "log": REPORT,
        "created": [],
        "events": [],
    }
    state.update(changes)
    return state


class ReindexScriptTest(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.root = pathlib.Path(self.tmp.name)
        (self.root / "bin").mkdir()
        for name, body in (("docker", DOCKER), ("sleep", "#!/bin/sh\nexit 0\n")):
            (self.root / "bin" / name).write_text(body)
            (self.root / "bin" / name).chmod(0o755)
        self.kube = self.root / "kube"
        self.kube.mkdir()
        (self.kube / "config").write_text("apiVersion: v1\n")
        self.log = self.root / "log"
        self.log.write_text("")

    def tearDown(self):
        self.tmp.cleanup()

    def run_script(self, state=None, answer="tak\n", kube_dir=True, **env):
        (self.root / "state.json").write_text(json.dumps(state or initial_state()))
        variables = {
            "PATH": f"{self.root / 'bin'}:{os.environ['PATH']}",
            "HOME": str(self.root),
            "STUB_LOG": str(self.log),
            "STUB_DIR": str(self.root),
            "TOOLS_CACHE": str(self.root / "cache"),
            **({"KUBE_DIR": str(self.kube)} if kube_dir is True else {"KUBE_DIR": kube_dir} if kube_dir else {}),
            **env,
        }
        return subprocess.run(["sh", str(SCRIPT)], input=answer, env=variables, capture_output=True, text=True)

    def state(self):
        return json.loads((self.root / "state.json").read_text())

    def calls(self):
        return [json.loads(line)[2:] for line in self.log.read_text().splitlines()]

    def changes(self):
        """What the run did to the cluster besides reading: the Job."""
        return self.state()["events"]

    def assert_refused(self, result, *parts):
        self.assertEqual(1, result.returncode, result.stdout + result.stderr)
        for part in parts:
            self.assertIn(part, result.stderr)
        self.assertIn("reindex: nothing changed", result.stderr)
        self.assertEqual([], self.state()["created"])
        self.assertNotIn("job created", self.changes())
        self.assertEqual([], self.changes())

    # --- the run that rebuilds ---

    def test_it_runs_one_job_of_the_cronjob_and_says_the_index_before_and_after(self):
        result = self.run_script()

        self.assertEqual(0, result.returncode, result.stdout + result.stderr)
        (job,) = self.state()["created"]
        self.assertRegex(job, r"^reindex-[0-9]{14}$")
        self.assertEqual(["job created"], self.changes())
        self.assertIn(f"the alias products is on the index {OLD_INDEX}: 4 primary shard(s), 1000191 Lucene documents", result.stdout)
        self.assertIn("a new index with 1 primary shard(s)", result.stdout)
        self.assertIn("[reindex] Search index rebuilt: 1000191 documents.", result.stdout)
        self.assertIn(f"reindex: done: the alias products is on the index {NEW_INDEX}: 1 primary shard(s), 2401957 Lucene documents", result.stdout)
        self.assertIn(f"before: {OLD_INDEX}, 4 primary shard(s)", result.stdout)
        self.assertIn("catalog:reindex --async --wait", result.stdout)
        self.assertIn("by 12 replica(s) of worker-indexing in parallel (the Job scales the Deployment from\n    2 ready replica(s) to 12", result.stdout)
        self.assertIn("[indexing-scale-up]", result.stdout)

    def test_the_job_is_created_only_after_the_checks_and_the_answer(self):
        self.run_script()

        verbs = [" ".join(call[:2]) for call in self.calls()]
        # The checks (the CronJob, the Deployment, the Jobs, the index), then after the answer the Jobs once more, then the Job.
        self.assertEqual(["get cronjob", "get deployment", "get jobs", "exec statefulset/elasticsearch", "get jobs",
                          "create job", "create -f"], verbs[:7])

    def test_a_job_of_a_short_check_is_no_reason_to_refuse(self):
        result = self.run_script()

        self.assertEqual(0, result.returncode, result.stderr)
        self.assertNotIn("queue-check", result.stderr)

    # --- refusals that change nothing ---

    def test_without_kube_dir_it_does_nothing(self):
        result = self.run_script(kube_dir=False)

        self.assertEqual(2, result.returncode)
        self.assertIn("set KUBE_DIR", result.stderr)
        self.assertEqual([], self.calls())

    def test_a_kube_dir_without_a_kubeconfig_is_an_error(self):
        result = self.run_script(kube_dir=str(self.root / "missing"))

        self.assertEqual(1, result.returncode)
        self.assertIn("no kubeconfig", result.stderr)
        self.assertEqual([], self.calls())

    def test_reindex_without_the_word_tak_creates_no_job(self):
        for answer in ("", "\n", "nie\n", "TAK\n", "tak tak\n", "yes\n"):
            with self.subTest(answer=answer):
                self.log.write_text("")
                result = self.run_script(answer=answer)
                self.assert_refused(result, "not confirmed (no 'tak')")

    def test_a_cronjob_that_does_not_scale_worker_indexing_is_refused(self):
        for changes in ({"rebuild_replicas": None}, {"back_replicas": None}, {"rebuild_replicas": None, "back_replicas": None}):
            with self.subTest(**changes):
                self.log.write_text("")
                self.assert_refused(self.run_script(initial_state(**changes)), "does not scale worker-indexing")

    def test_a_cluster_without_the_cronjob_is_refused(self):
        result = self.run_script(initial_state(cronjob=None))

        self.assert_refused(result, "cannot read the CronJob reindex")

    def test_a_cluster_without_a_ready_worker_indexing_is_refused_before_the_question(self):
        # Without the worker the batches would wait in the queue: the Job would only give up for lack of progress, after the question.
        for ready in (0, None):
            with self.subTest(ready=ready):
                self.log.write_text("")
                result = self.run_script(initial_state(indexing_ready=ready))

                self.assert_refused(result, "worker-indexing")
                self.assertNotIn("type tak", result.stdout)
                self.assertEqual([], self.changes())
        self.assert_refused(self.run_script(initial_state(indexing_ready=0)), "has no ready replica")
        self.assert_refused(self.run_script(initial_state(indexing_ready=None)), "cannot read the Deployment worker-indexing")

    def test_a_cluster_that_does_not_answer_is_refused(self):
        result = self.run_script(initial_state(unreachable=True))

        self.assert_refused(result, "cannot read the CronJob reindex")

    def test_an_active_job_is_refused_by_its_name(self):
        for name, owner in (("demo-data-run", "demo-data"), ("reindex-20261125090000", "reindex"), ("migrate-9z", None), ("queue-check-by-hand", None)):
            with self.subTest(job=name):
                self.log.write_text("")
                state = initial_state()
                state["jobs"][name] = {"state": "Running", **({"owner": owner} if owner else {})}
                result = self.run_script(state)
                self.assert_refused(result, f"Jobs are active in the namespace shop: {name}")

    def test_a_job_that_started_while_it_waits_for_the_answer_is_refused(self):
        result = self.run_script(initial_state(late_jobs={"migrate-9z": {"state": "Running"}}))

        self.assert_refused(result, "Jobs are active in the namespace shop: migrate-9z")
        self.assertIn("type tak", result.stdout)
        self.assertEqual([], self.changes())

    def test_an_index_that_cannot_be_read_is_refused(self):
        result = self.run_script(initial_state(indices=[None]))

        self.assert_refused(result, "cannot read the index of the alias products")

    def test_an_alias_on_two_indexes_is_refused(self):
        result = self.run_script(initial_state(indices=[index(OLD_INDEX, 1) + index(NEW_INDEX, 4)]))

        self.assert_refused(result, "exactly one index")

    # --- runs that fail after the confirmation ---

    def test_a_job_that_cannot_be_created_is_a_failure_that_names_the_index(self):
        result = self.run_script(initial_state(create_fails=True))

        self.assertEqual(1, result.returncode)
        self.assertIn("could not be created", result.stderr)
        self.assertIn(f"the alias products stays on {OLD_INDEX}", result.stderr)
        self.assertNotIn("reindex: done", result.stdout)

    def test_a_failed_job_shows_its_log_and_where_the_alias_is(self):
        log = "Another rebuild or setup of the search index is running.\n"
        result = self.run_script(initial_state(outcome="Failed", log=log, indices=[index(OLD_INDEX, 1)]))

        self.assertEqual(1, result.returncode)
        self.assertIn("[reindex] Another rebuild or setup of the search index is running.", result.stdout)
        self.assertRegex(result.stderr, r"FAILED: the Job reindex-[0-9]{14} did not complete")
        self.assertIn("exit code 1: the alias is where it was, 2: its state was unknown", result.stderr)
        self.assertIn(f"the alias products is on (index, primary shards, Lucene documents): {OLD_INDEX} 1 1000191", result.stderr)
        self.assertNotIn("reindex: done", result.stdout)
        self.assertEqual(["job created"], self.changes())

    def test_a_failed_job_is_a_failure_also_when_the_index_cannot_be_read_after_it(self):
        result = self.run_script(initial_state(outcome="Failed", indices=[index(OLD_INDEX, 1), None]))

        self.assertEqual(1, result.returncode)
        self.assertIn("did not complete", result.stderr)

    def test_a_completed_job_that_left_the_alias_on_the_old_index_is_a_failure(self):
        result = self.run_script(initial_state(indices=[index(OLD_INDEX, 1)]))

        self.assertEqual(1, result.returncode)
        self.assertIn(f"the alias products is still on the index {OLD_INDEX}", result.stderr)
        self.assertNotIn("reindex: done", result.stdout)

    def test_a_new_index_with_more_than_one_shard_is_a_failure(self):
        # The index of the alias is never left on a new index of several shards, whatever the CronJob says.
        result = self.run_script(initial_state(indices=[index(OLD_INDEX, 1), index(NEW_INDEX, 4)]))

        self.assertEqual(1, result.returncode)
        self.assertIn(f"the new index {NEW_INDEX} has 4 primary shard(s), not the 1 of the index definition", result.stderr)
        self.assertNotIn("reindex: done", result.stdout)

    def test_an_index_that_cannot_be_read_after_the_job_is_a_failure(self):
        result = self.run_script(initial_state(indices=[index(OLD_INDEX, 1), None]))

        self.assertEqual(1, result.returncode)
        self.assertIn("completed, but the index of the alias products could not be read", result.stderr)

    def test_a_rebuild_of_an_index_of_one_shard_is_a_success(self):
        result = self.run_script(initial_state(indices=[index(OLD_INDEX, 1), index(NEW_INDEX, 1)]))

        self.assertEqual(0, result.returncode, result.stderr)
        self.assertIn("reindex: done", result.stdout)


    # --- the scale back of worker-indexing ---

    def test_it_waits_for_the_scale_back_after_the_job(self):
        result = self.run_script(initial_state(replicas_after=[12, 12, 2]))

        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual(3, sum(1 for call in self.calls() if call[-1] == "jsonpath={.spec.replicas}"))
        self.assertIn("back to 2 when it ends or fails", result.stdout)

    def test_a_rebuild_whose_scale_back_did_not_happen_is_a_failure_that_names_indexing_scale(self):
        result = self.run_script(initial_state(replicas_after=[12]))

        self.assertEqual(1, result.returncode)
        self.assertIn("worker-indexing has 12 replica(s), not the 2 of workers.indexing.replicas", result.stderr)
        self.assertIn("make -C infra/k8s indexing-scale HOST=<user>@<address> REPLICAS=2", result.stderr)
        self.assertIn(f"the index itself was rebuilt: the alias products is on the index {NEW_INDEX}", result.stderr)
        self.assertNotIn("reindex: done", result.stdout)
        self.assertEqual(18, sum(1 for call in self.calls() if call[-1] == "jsonpath={.spec.replicas}"))

    def test_a_failed_job_also_says_a_missing_scale_back(self):
        result = self.run_script(initial_state(outcome="Failed", indices=[index(OLD_INDEX, 1)], replicas_after=[12]))

        self.assertEqual(1, result.returncode)
        self.assertIn("did not complete", result.stderr)
        self.assertIn("make -C infra/k8s indexing-scale", result.stderr)


if __name__ == "__main__":
    unittest.main()
