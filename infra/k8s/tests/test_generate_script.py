"""make -C infra/k8s generate, open and close: scripts/generate.sh, scripts/open.sh and scripts/close.sh (docs/features/demo-scale/spec.md)
against a stub of docker that plays the cluster for kubectl (the CronJobs demo-data and load, the Jobs, the node, the rule shop-closed,
the Secret of the photo pool, Postgres and Elasticsearch, all in a state file), curl of the probe and the python of tools.sh. date and
sleep share a clock in a file, so the waits take no time. Every change in the cluster is an event of the state. make generate never
touches the rule shop-closed: open and close are their own targets."""

import base64
import json
import os
import pathlib
import subprocess
import tempfile
import unittest

from support import REPO

GENERATE = REPO / "infra/k8s/scripts/generate.sh"
OPEN = REPO / "infra/k8s/scripts/open.sh"
CLOSE = REPO / "infra/k8s/scripts/close.sh"
API_URL = "https://api.worf.pl/"
STORE_URL = "https://worf.pl/"
START = 1795000000
GB = 10**9
JOB = "demo-data-run"
READ_ACCESS = {
    "DEMO_PHOTOS_ENDPOINT": "https://endpoint-7f3a1c.r2.example.com",
    "DEMO_PHOTOS_BUCKET": "bucket-3c4d9e-photos",
    "DEMO_PHOTOS_ACCESS_KEY_ID": "readkeyid5e6f7a8b9c",
    "DEMO_PHOTOS_SECRET_ACCESS_KEY": "readsecret9c0d1e2f3a4b5c6d",
}
WRITE_ACCESS = {"DEMO_PHOTOS_WRITE_ACCESS_KEY_ID": "writekeyid1234abcd", "DEMO_PHOTOS_WRITE_SECRET_ACCESS_KEY": "writesecret5678efgh"}

# The stub of docker: `docker run ... <image> <arguments>`. The python image runs python in this process; the curl image answers the
# probe; the kubectl image plays the cluster of $STUB_DIR/state.json. Every call is a JSON line in $STUB_LOG ({"image", "args",
# "stdin"}). state["trigger"] = {"call": n, "action": kill|INT|TERM|fail} acts on the n-th call of kubectl: fail makes it fail without
# any effect (a lost connection); a signal goes to the process group of the target once the call took effect.
# state["held"]: the connections of Traefik opened before the rule exist (the rule made or replaced sets it, deleting the pods of Traefik in
# kube-system clears it), and the probe says closed only without them.
# state["inject_at_call"] = {"call": n, "changes": {...}} changes the state right before the n-th call of kubectl and
# state["inject_after"] = {"event", "changes"} right after the event (another process between two calls); state["inject_job_after"] =
# {"event", "job"} makes the Job demo-data-run right after the event (another generator, or one made by hand).
DOCKER = r'''#!/usr/local/bin/python3 -SI
import json, os, signal, sys

args = sys.argv[1:]
i = 1
while args[i].startswith("-"):
    i += 2 if args[i] in ("-u", "-e", "-v", "-w", "--network", "--entrypoint") else 1
image, rest = args[i], args[i + 1:]
if image.startswith("python:"):
    assert rest[:3] == ["python", "-I", "-c"], rest
    sys.argv = ["-c"] + rest[4:]
    exec(compile(rest[3], "<py>", "exec"), {"__name__": "__main__"})
    sys.exit(0)

root = os.environ["STUB_DIR"]
state_path = os.path.join(root, "state.json")
with open(state_path) as f:
    state = json.load(f)
with open(os.path.join(root, "clock")) as f:
    clock = int(f.read())
stdin = sys.stdin.read() if "-f" in rest and "-" in rest else ""
with open(os.environ["STUB_LOG"], "a") as f:
    f.write(json.dumps({"image": image.split(":")[0], "args": rest, "stdin": stdin}) + "\n")


def save():
    with open(state_path, "w") as f:
        json.dump(state, f)


def fail(message):
    sys.stderr.write(message + "\n")
    sys.exit(1)


def option(name):
    for index, arg in enumerate(rest):
        if arg == name and index + 1 < len(rest):
            return rest[index + 1]
        if arg.startswith(name + "="):
            return arg.split("=", 1)[1]
    return None


def named(text, wanted):
    """The event is the one wanted: exactly, or a Job of that name with its time stamp (`create Job load` for `create Job load-2026...`)."""
    return text == wanted or (wanted.startswith("create Job ") and text.startswith(wanted + "-"))


def event(text):
    state["events"].append(text)
    inject = state.get("inject_job_after")
    if inject and named(text, inject["event"]):
        state["jobs"][JOB] = inject["job"]
        state["inject_job_after"] = None
    inject = state.get("inject_after")
    if inject and named(text, inject["event"]):
        state.update(inject["changes"])
        state["inject_after"] = None


JOB = "demo-data-run"


def job_state(job):
    if job["outcome"] != "Running" and clock >= job["created_at"] + job["duration"]:
        return job["outcome"]
    return "Running"


def job_doc(name):
    job = state["jobs"][name]
    now = job_state(job)
    meta = {"name": name, "labels": job.get("labels", {})}
    if job.get("owner"):
        meta["ownerReferences"] = [{"apiVersion": "batch/v1", "kind": job.get("owner_kind", "CronJob"), "name": job["owner"], "controller": True}]
    return {"apiVersion": "batch/v1", "kind": "Job", "metadata": meta, "spec": {"activeDeadlineSeconds": job["deadline"]},
            "status": {"conditions": [] if now == "Running" else [{"type": now, "status": "True"}]}}


if image.startswith("curlimages/curl"):
    closed = state["netpol"] is not None and not state.get("held")
    spec = state["probes"].get(rest[-1], "auto")
    sys.stdout.write(("502" if closed else "200") if spec == "auto" else spec)
    sys.exit(0)

state["kubectl_calls"] += 1
inject = state.get("inject_at_call")
if inject and inject["call"] == state["kubectl_calls"]:
    state.update(inject["changes"])
    state["inject_at_call"] = None
save()
trigger = state.get("trigger") or {}
if trigger.get("call") == state["kubectl_calls"]:
    if trigger["action"] == "fail":
        fail("The connection to the server was refused - did you specify the right host or port?")
    def interrupt(sig=getattr(signal, "SIG" + trigger["action"].upper())):
        sys.stdout.flush()
        if str(os.getpgrp()) == os.environ.get("STUB_RUNNER_PGID"):
            os._exit(99)
        if sig != signal.SIGKILL:
            signal.signal(sig, signal.SIG_IGN)
        os.killpg(os.getpgrp(), sig)
    import atexit
    atexit.register(interrupt)

namespace = None
if rest[:1] == ["-n"]:
    namespace, rest = rest[1], rest[2:]
verb = rest[0]
words = [a for a in rest[2:] if not a.startswith("-") and a not in (option("-o"), option("-l"), option("-p"))]

if verb == "config":
    print("https://203.0.113.7:6443", end="")
elif verb == "get" and rest[1] == "--raw":
    value = state["nodes"][rest[2].split("/")[4]]
    print(json.dumps({"node": {"fs": {"availableBytes": value}}}))
elif verb == "get":
    kind, output = rest[1], option("-o") or ""
    if kind == "cronjob":
        cron = state["cronjobs"].get(words[0])
        if cron is None:
            sys.exit(0)
        env = [{"name": k, "valueFrom": {"secretKeyRef": {"name": cron["photos"], "key": k, "optional": True}}}
               for k in ("DEMO_PHOTOS_ENDPOINT", "DEMO_PHOTOS_BUCKET", "DEMO_PHOTOS_ACCESS_KEY_ID", "DEMO_PHOTOS_SECRET_ACCESS_KEY")] if cron.get("photos") else []
        if output.startswith("jsonpath"):
            print(cron.get("photos") or "", end="")
        else:
            print(json.dumps({"spec": {"suspend": cron["suspend"], "jobTemplate": {"spec": {"activeDeadlineSeconds": cron["deadline"], "template": {
                "spec": {"containers": [{"name": words[0], "image": cron.get("image", "ghcr.io/piotrp321/shop-api:" + "a" * 40 + "@sha256:" + "b" * 64), "command": cron["command"], "env": [{"name": "APP_ENV", "value": "prod"}] + env}]}}}}}}))
    elif kind in ("jobs", "job"):
        if words:
            if words[0] not in state["jobs"]:
                if "--ignore-not-found" in rest:
                    sys.exit(0)
                fail(f'Error from server (NotFound): jobs.batch "{words[0]}" not found')
            print(json.dumps(job_doc(words[0])))
        else:
            print(json.dumps({"items": [job_doc(n) for n in state["jobs"]]}))
    elif kind == "nodes":
        print(" ".join(state["nodes"]), end="")
    elif kind == "networkpolicy":
        print("networkpolicy.networking.k8s.io/shop-closed" if state["netpol"] is not None else "", end="")
    elif kind == "secret":
        print(f"secret/{words[0]}" if words[0] in state["secrets"] else "", end="")
    elif kind == "pods":
        selector = option("-l")
        job = state["jobs"].get(selector.split("=", 1)[1])
        print(job.get("message", "") if job and job_state(job) != "Running" else "", end="")
    else:
        fail("unknown kind " + kind)
elif verb == "create" and rest[1] == "job":
    source = option("--from").split("/", 1)[1]
    cron = state["cronjobs"][source]
    print(json.dumps({"apiVersion": "batch/v1", "kind": "Job", "metadata": {
        "name": rest[2], "labels": {"app.kubernetes.io/name": source, "app.kubernetes.io/instance": "shop"},
        "annotations": {"cronjob.kubernetes.io/instantiate": "manual"},
        "ownerReferences": [{"apiVersion": "batch/v1", "kind": "CronJob", "name": source, "controller": True}]},
        "spec": {"activeDeadlineSeconds": cron["deadline"], "template": {"spec": {"containers": [{"name": source, "env": []}]}}}}))
elif verb == "set":
    doc = json.loads(stdin)
    for pair in [a for a in rest if "=" in a and not a.startswith("-")]:
        key, value = pair.split("=", 1)
        for container in doc["spec"]["template"]["spec"]["containers"]:
            container["env"] = [e for e in container["env"] if e["name"] != key] + [{"name": key, "value": value}]
    print(json.dumps(doc))
elif verb == "create":
    doc = json.loads(stdin)
    kind, name = doc["kind"], doc["metadata"]["name"]
    if kind == "Secret":
        if name in state["secrets"]:
            fail(f'Error from server (AlreadyExists): secrets "{name}" already exists')
        state["secrets"][name] = doc
    elif kind == "NetworkPolicy":
        if state["netpol"] is not None:
            fail(f'Error from server (AlreadyExists): networkpolicies "{name}" already exists')
        state["netpol"] = doc
        state["held"] = True
    elif kind == "Job":
        if name in state["jobs"]:
            fail(f'Error from server (AlreadyExists): jobs.batch "{name}" already exists')
        outcome = next((o for prefix, o in state["outcomes"].items() if name.startswith(prefix)))
        env = {e["name"]: e.get("value") for e in doc["spec"]["template"]["spec"]["containers"][0]["env"]}
        state["jobs"][name] = dict(outcome, labels=doc["metadata"].get("labels", {}), env=env, created_at=clock, doc=doc,
                                   deadline=doc["spec"]["activeDeadlineSeconds"], owner=doc["metadata"]["ownerReferences"][0]["name"])
    event(f"create {kind} {name}")
    save()
elif verb == "replace":
    doc = json.loads(stdin)
    kind, name = doc["kind"], doc["metadata"]["name"]
    assert kind == "NetworkPolicy", kind
    if state["netpol"] is None:
        fail(f'Error from server (NotFound): networkpolicies "{name}" not found')
    state["netpol"] = doc
    state["held"] = True
    event(f"replace {kind} {name}")
    save()
elif verb == "delete":
    # An event only for what was there (--ignore-not-found deletes nothing else).
    kind = rest[1]
    if kind == "pods":
        assert namespace == "kube-system" and option("-l") == "app.kubernetes.io/name=traefik" and "--wait=true" in rest, rest
        state["held"] = False
        existed = True
    elif kind == "networkpolicy":
        existed, state["netpol"] = state["netpol"] is not None, None
    elif kind == "secret":
        existed = state["secrets"].pop(words[0], None) is not None
    elif kind == "job":
        existed = state["jobs"].pop(words[0], None) is not None
    if existed:
        event("delete " + " ".join([kind] + words[:1]))
    save()
elif verb == "exec":
    target, command = rest[1], rest[rest.index("--") + 1:]
    text = " ".join(command)
    if target == "statefulset/postgres":
        if "pg_total_relation_size" in text:
            print(state["pg"]["freed"], end="")
        else:
            print(state["pg"]["counts"])
    elif target == "statefulset/elasticsearch":
        if "store.size" in text:
            print(state["es"]["store_sizes"] + "\n" + state["es"].get("code", "200"))
        else:
            print(json.dumps([{"index": i, "docs.count": str(n)} for i, n in state["es"]["indices"].items()]))
    else:
        fail("unknown kubectl exec " + " ".join(rest))
elif verb == "logs":
    print("stub log of " + rest[1])
else:
    fail("unknown kubectl call " + " ".join(rest))
'''

DATE = r'''#!/bin/sh
clock="$(cat "$STUB_DIR/clock")"
for argument in "$@"; do
  case "$argument" in +%s) echo "$clock"; exit 0 ;; +*) exec /bin/date -u -d "@$clock" "$argument" ;; esac
done
exec /bin/date -u -d "@$clock"
'''

SLEEP = r'''#!/bin/sh
clock="$(cat "$STUB_DIR/clock")"
echo $((clock + ${1%.*})) > "$STUB_DIR/clock"
'''


def demo_data_cronjob(profile="medium", photos="demo-photos", min_free=32, deadline=21600):
    command = ["sh", "/scripts/demo-data.sh", f"--profile={profile}", "--anchor=2026-11-19T00:00:00Z", f"--min-free-gb={min_free}"]
    return {"suspend": True, "deadline": deadline, "command": command, "photos": photos}


def finished_job(outcome="Complete", owner="demo-data", **more):
    return {"labels": {"app.kubernetes.io/name": owner}, "env": {}, "deadline": 1800, "created_at": 0, "duration": 0, "outcome": outcome,
            "owner": owner, **more}


def initial_state(**changes):
    state = {
        "cronjobs": {"demo-data": demo_data_cronjob(), "load": {"suspend": True, "deadline": 900, "command": None, "photos": None}},
        "jobs": {"migrate-2b": finished_job(owner=None)},
        "outcomes": {"demo-data-": {"outcome": "Complete", "duration": 3700, "message": "exit 0: done"},
                     "load-": {"outcome": "Complete", "duration": 120, "message": ""}},
        "nodes": {"server-0": 175 * GB},
        "netpol": None,
        "secrets": {},
        "probes": {API_URL: "auto", STORE_URL: "auto"},
        # The tables the reset truncates take 4 GB with their indexes, the index behind the alias products 2 GB (two lines of bytes).
        "pg": {"counts": "1000191|1000001", "freed": str(4 * GB)},
        "es": {"store_sizes": f"{GB}\n{GB}\n"},
        "events": [], "kubectl_calls": 0,
    }
    state.update(changes)
    return state


CLOSED = {"apiVersion": "networking.k8s.io/v1", "kind": "NetworkPolicy", "metadata": {"name": "shop-closed"}}


class Cluster:
    def __init__(self, tmp, state):
        self.root = pathlib.Path(tmp)
        self.bin = self.root / "bin"
        self.bin.mkdir()
        for name, text in (("docker", DOCKER), ("date", DATE), ("sleep", SLEEP)):
            (self.bin / name).write_text(text)
            (self.bin / name).chmod(0o755)
        (self.root / "clock").write_text(str(START))
        self.kube = self.root / "kube"
        self.kube.mkdir()
        (self.kube / "config").write_text("apiVersion: v1\n")
        self.home = self.root / "home"
        (self.home / ".config/shop").mkdir(parents=True)
        self.photos = self.home / ".config/shop/demo-photos.env"
        self.photos.write_text("".join(f"{k}={v}\n" for k, v in {**READ_ACCESS, **WRITE_ACCESS}.items()))
        self.log = self.root / "log"
        self.log.write_text("")
        self.write(state)

    def write(self, state):
        (self.root / "state.json").write_text(json.dumps(state))

    def change(self, **changes):
        state = self.state()
        state.update(changes)
        self.write(state)

    def environment(self, **env):
        variables = {"PATH": f"{self.bin}:{os.environ['PATH']}", "HOME": str(self.home), "STUB_LOG": str(self.log),
                     "STUB_DIR": str(self.root), "TOOLS_CACHE": str(self.root / "cache"), "KUBE_DIR": str(self.kube),
                     "GENERATE_PROBE_URL": f"{API_URL} {STORE_URL}", "PROFILE": "medium", "GENERATE_POLL": "600",
                     "GENERATE_PROBE_POLL": "15", "STUB_RUNNER_PGID": str(os.getpgrp())}
        variables.update(env)
        return {k: v for k, v in variables.items() if v is not None}

    def run(self, script=GENERATE, answer="tak\n", shell_options=(), **env):
        """The script in a session of its own (a trigger signals its process group)."""
        return subprocess.run(["sh", *shell_options, str(script)], input=answer, env=self.environment(**env), capture_output=True,
                              text=True, timeout=300, start_new_session=True)

    def open(self, **env):
        return self.run(OPEN, answer="", **env)

    def close(self, **env):
        return self.run(CLOSE, answer="", **env)

    def state(self):
        return json.loads((self.root / "state.json").read_text())

    def calls(self):
        return [json.loads(line) for line in self.log.read_text().splitlines()]

    def kubectl_calls(self):
        return [c["args"] for c in self.calls() if c["image"] == "registry.k8s.io/kubectl"]

    def events(self):
        return self.state()["events"]

    def advance(self, seconds):
        (self.root / "clock").write_text(str(int((self.root / "clock").read_text()) + seconds))


class Case(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()

    def tearDown(self):
        self.tmp.cleanup()

    def cluster(self, **changes):
        return Cluster(tempfile.mkdtemp(dir=self.tmp.name), initial_state(**changes))

    def assert_unchanged(self, cluster, result, code=1):
        """A refusal: no change in the cluster."""
        self.assertEqual(code, result.returncode, result.stdout + result.stderr)
        self.assertIn("nothing was changed", result.stderr)
        self.assertEqual([], cluster.events(), result.stderr)


GENERATION = ["create Secret demo-photos", f"create Job {JOB}"]
# The Secret of the photo pool is deleted when the target ends.
SECRET_GONE = ["delete secret demo-photos"]
RULE = "networkpolicy.networking.k8s.io/shop-closed"


def run_all(runs):
    """The runs (callables) in parallel: the stub is cheap, the targets mostly wait on it."""
    from concurrent.futures import ThreadPoolExecutor
    with ThreadPoolExecutor(max_workers=max(4, (os.cpu_count() or 2) * 2)) as pool:
        return list(pool.map(lambda run: run(), runs))



class Arguments(Case):
    def test_a_missing_or_malformed_profile_is_exit_2_before_the_cluster(self):
        for profile in (None, "", "Medium", "medium;rm", "../x"):
            with self.subTest(profile=profile):
                cluster = self.cluster()
                result = cluster.run(PROFILE=profile)
                self.assertEqual(2, result.returncode, result.stderr)
                self.assertIn("PROFILE", result.stderr)
                self.assertEqual([], cluster.calls())

    def test_the_kubeconfig_and_the_settings_are_checked_before_the_cluster_by_every_target(self):
        for env, words, scripts in (({"KUBE_DIR": ""}, "KUBE_DIR", (GENERATE, OPEN, CLOSE)),
                                    ({"KUBE_DIR": "/nonexistent"}, "KUBE_DIR", (GENERATE, OPEN, CLOSE)),
                                    ({"GENERATE_POLL": "2m"}, "GENERATE_POLL", (GENERATE, OPEN, CLOSE)),
                                    ({"GENERATE_PROBE_URL": ""}, "GENERATE_PROBE_URL", (OPEN, CLOSE)),
                                    ({"GENERATE_PROBE_URL": "ftp://worf.pl/"}, "GENERATE_PROBE_URL", (OPEN, CLOSE)),
                                    ({"GENERATE_PROBE_HOST": "api.localhost"}, "GENERATE_PROBE_HOST", (OPEN, CLOSE))):
            for script in scripts:
                with self.subTest(env=env, script=script.name):
                    cluster = self.cluster()
                    result = cluster.run(script, **env)
                    self.assertEqual(2, result.returncode, result.stderr)
                    self.assertIn(words, result.stderr)
                    self.assertEqual([], cluster.calls())

    def test_generate_needs_no_probe_settings(self):
        cluster = self.cluster()
        result = cluster.run(GENERATE_PROBE_URL=None, GENERATE_PROBE_HOST=None)
        self.assertEqual(0, result.returncode, result.stderr)


class Refusals(Case):
    def test_a_profile_other_than_the_one_of_the_cronjob_or_seed_is_refused(self):
        for profile in ("server", "small"):
            with self.subTest(profile=profile):
                cluster = self.cluster()
                result = cluster.run(PROFILE=profile)
                self.assert_unchanged(cluster, result)
                self.assertIn("demoData.profile", result.stderr)

    def test_a_missing_or_running_cronjob_is_refused(self):
        crons = initial_state()["cronjobs"]
        for cronjobs, words in (({"load": crons["load"]}, "no CronJob demo-data"),
                                ({**crons, "demo-data": dict(crons["demo-data"], suspend=False)}, "not suspended")):
            with self.subTest(words=words):
                cluster = self.cluster(cronjobs=cronjobs)
                result = cluster.run()
                self.assert_unchanged(cluster, result)
                self.assertIn(words, result.stderr)

    def test_an_active_generator_job_is_refused_and_not_deleted(self):
        for outcome in ("Running",):
            cluster = self.cluster(jobs={**initial_state()["jobs"], JOB: finished_job(outcome, previous=True)})
            result = cluster.run()
            self.assert_unchanged(cluster, result)
            self.assertIn(f"the Job {JOB} is active", result.stderr)
            self.assertTrue(cluster.state()["jobs"][JOB]["previous"])

    def test_an_active_job_other_than_a_short_check_is_refused(self):
        """A reindex, a restore, a migration or a Job made by hand must not run under the generator (active_jobs of shop-closed.sh)."""
        for name, owner in (("reindex-1", None), ("migrate-9z", None), ("queue-check-123", None),
                            ("cart-purge-expired-2934", "cart-purge-expired")):
            with self.subTest(name=name):
                cluster = self.cluster(jobs={**initial_state()["jobs"], name: finished_job("Running", owner)})
                result = cluster.run()
                self.assert_unchanged(cluster, result)
                self.assertIn(f"Jobs are active in the namespace shop: {name}", result.stderr)

    def test_the_jobs_of_the_short_checks_and_a_closed_shop_block_nothing(self):
        jobs = {**initial_state()["jobs"], **{f"{c}-1": finished_job("Running", c)
                                              for c in ("rate-limit-check", "queue-check", "order-expiry", "sitemap-generate")}}
        for netpol in (None, CLOSED):
            with self.subTest(netpol=netpol):
                cluster = self.cluster(jobs=jobs, netpol=netpol)
                result = cluster.run()
                self.assertEqual(0, result.returncode, result.stderr)
                self.assertEqual(GENERATION + SECRET_GONE, cluster.events())

    def test_the_file_of_the_photo_pool_is_required_only_for_a_profile_whose_cronjob_reads_the_secret(self):
        for content in (None, "DEMO_PHOTOS_ENDPOINT=x\n", "".join(f"{k}={v}\n" for k, v in WRITE_ACCESS.items())):
            with self.subTest(content=content):
                cluster = self.cluster()
                if content is None:
                    cluster.photos.unlink()
                else:
                    cluster.photos.write_text(content)
                self.assert_unchanged(cluster, cluster.run(), code=2)
        crons = initial_state()["cronjobs"]
        for profile, cronjobs in (("seed", crons), ("medium", {**crons, "demo-data": demo_data_cronjob(photos=None)})):
            with self.subTest(profile=profile):
                cluster = self.cluster(cronjobs=cronjobs)
                cluster.photos.unlink()
                result = cluster.run(PROFILE=profile, answer="nie\n")
                self.assert_unchanged(cluster, result)
                self.assertIn("not confirmed", result.stderr)

    def test_every_node_must_have_the_room(self):
        cluster = self.cluster(nodes={"server-0": 175 * GB, "agent-1": 10 * GB})
        result = cluster.run()
        self.assert_unchanged(cluster, result)
        self.assertIn("agent-1", result.stderr)


class DiskRule(Case):
    """available = the free space of the node + what the reset frees (the tables it truncates and the index behind the alias products); needed =
    1.1 x diskPeakGb of the profile (medium 23 GB: 25.3 GB; server 131 GB: 144.1 GB); the seed has no requirement. Besides the rule, a
    profile is refused when the plain free space of a node is below the minFreeGb of the CronJob (the Job would refuse to start); the cases
    of the rule use a floor of 1 GB, so that the floor does not decide them."""

    MEDIUM = 253 * GB // 10

    def state_with(self, free, freed=0, profile="medium", **more):
        more.setdefault("min_free", 1)
        crons = initial_state()["cronjobs"]
        return dict(cronjobs={**crons, "demo-data": demo_data_cronjob("server" if profile == "server" else "medium", **more)},
                    nodes={"server-0": free}, pg={"counts": "1|1", "freed": str(freed)}, es={"store_sizes": ""})

    def run_asking(self, profile="medium", **kwargs):
        cluster = self.cluster(**self.state_with(profile=profile, **kwargs))
        return cluster, cluster.run(PROFILE=profile, answer="nie\n")

    def test_the_room_is_the_free_space_plus_what_the_reset_frees(self):
        for profile, free, freed, refused in (("medium", self.MEDIUM, 0, False), ("medium", self.MEDIUM - 1, 0, True),
                                              ("medium", 20 * GB, 5_300_000_000, False), ("medium", 20 * GB, 5_300_000_000 - 1, True),
                                              ("medium", GB, self.MEDIUM - GB, False), ("server", 144 * GB, 0, True),
                                              ("server", 144_100_000_000, 0, False), ("server", 100 * GB, 44_100_000_000, False)):
            with self.subTest(profile=profile, free=free, freed=freed):
                cluster, result = self.run_asking(profile, free=free, freed=freed)
                self.assert_unchanged(cluster, result)
                if refused:
                    self.assertIn("needs at least", result.stderr)
                    self.assertNotIn("not confirmed", result.stderr)
                else:
                    self.assertIn("not confirmed", result.stderr)

    def test_the_indices_of_the_search_count_as_freed(self):
        cluster = self.cluster(**{**self.state_with(20 * GB, 0), "es": {"store_sizes": f"{2 * GB}\n{4 * GB}\n"}})
        result = cluster.run(answer="nie\n")
        self.assertIn("not confirmed", result.stderr)

    def test_the_seed_has_no_requirement(self):
        cluster, result = self.run_asking("seed", free=1 * GB)
        self.assert_unchanged(cluster, result)
        self.assertIn("not confirmed", result.stderr)

    def test_a_plain_free_space_below_the_min_free_gb_of_the_cronjob_is_refused_before_anything_is_deleted(self):
        """The Job refuses to start (exit 74) below its floor, whatever the reset frees; refused here the previous Job stays."""
        cluster, result = self.run_asking(free=30 * GB, freed=100 * GB, min_free=32)
        self.assert_unchanged(cluster, result)
        self.assertIn("30.00 GB free, below the 32 GB (demoData.minFreeGb)", result.stderr)
        self.assertNotIn("not confirmed", result.stderr)
        cluster, result = self.run_asking(free=32 * GB, freed=0, min_free=32)
        self.assertIn("not confirmed", result.stderr)

    def test_the_seed_has_no_floor_and_the_floor_is_said_in_the_disk_line(self):
        cluster, result = self.run_asking("seed", free=1 * GB, min_free=32)
        self.assertIn("not confirmed", result.stderr)
        self.assertIn("the Job itself needs none (the seed) of plain free space", result.stdout)
        cluster, result = self.run_asking(free=40 * GB, min_free=32)
        self.assertIn("the Job itself needs 32 GB (demoData.minFreeGb) of plain free space", result.stdout)

    def test_a_floor_that_cannot_be_read_from_the_cronjob_is_refused_for_a_profile(self):
        cluster = self.cluster(**self.state_with(175 * GB, 0))
        cluster.change(cronjobs={**cluster.state()["cronjobs"], "demo-data": {**demo_data_cronjob(), "command": ["sh", "/scripts/demo-data.sh", "--profile=medium"]}})
        result = cluster.run(answer="nie\n")
        self.assert_unchanged(cluster, result)
        self.assertIn("--min-free-gb", result.stderr)

    def test_a_free_space_that_is_not_a_number_is_refused(self):
        for free in ("a lot", "fail"):
            with self.subTest(free=free):
                cluster, result = self.run_asking(free=free)
                self.assert_unchanged(cluster, result)
                self.assertIn("free space", result.stderr)

    def test_what_the_reset_frees_must_be_readable_for_a_profile_but_not_for_the_seed(self):
        for state in ({"pg": {"counts": "1|1", "freed": "x"}}, {"pg": {"counts": "1|1", "freed": ""}},
                      {"es": {"store_sizes": "n/a\n"}}):
            for profile, refused in (("medium", True), ("seed", False)):
                with self.subTest(state=state, profile=profile):
                    cluster = self.cluster(**{**self.state_with(175 * GB, 0), **state})
                    result = cluster.run(PROFILE=profile, answer="nie\n")
                    self.assert_unchanged(cluster, result)
                    self.assertIn("the disk rule needs" if refused else "not confirmed", result.stderr)

    def test_it_says_the_numbers_of_the_rule(self):
        cluster = self.cluster(**self.state_with(20 * GB, 6 * GB))
        out = cluster.run(answer="nie\n").stdout
        for part in ("the reset frees 6.00 GB", "server-0 20.00 GB free, 26.00 GB with what the reset frees", "25.30 GB (1.1 x diskPeakGb 23"):
            self.assertIn(part, out)


class Confirmation(Case):
    def test_without_the_word_tak_nothing_changes(self):
        for answer in ("nie\n", "", "TAK\n", "tak tak\n", " tak\n"):
            with self.subTest(answer=answer):
                cluster = self.cluster()
                result = cluster.run(answer=answer)
                self.assert_unchanged(cluster, result)
                self.assertIn("not confirmed", result.stderr)

    def test_it_names_the_host_the_profile_and_what_is_deleted_before_it_asks(self):
        for netpol, shop in ((None, "open"), (CLOSED, "closed")):
            with self.subTest(shop=shop):
                cluster = self.cluster(pg={"counts": "191|0", "freed": str(4 * GB)}, netpol=netpol)
                before = cluster.run(answer="nie\n").stdout.split("type tak")[0]
                for part in ("https://203.0.113.7:6443", "PROFILE=medium", "191 products", "0 orders", "175.00 GB",
                             f"the shop stays as it is, {shop}"):
                    self.assertIn(part, before)


class Run(Case):
    def test_a_profile_replaces_the_data_and_leaves_the_shop_as_it_was(self):
        for netpol in (None, CLOSED):
            with self.subTest(netpol=netpol):
                cluster = self.cluster(netpol=netpol)
                result = cluster.run()
                self.assertEqual(0, result.returncode, result.stdout + result.stderr)
                self.assertEqual(GENERATION + SECRET_GONE, cluster.events())
                state = cluster.state()
                self.assertEqual(netpol, state["netpol"])
                self.assertEqual({}, state["secrets"])
                self.assertEqual("medium", state["jobs"][JOB]["env"]["DEMO_DATA_CONFIRM"])
                self.assertIn("1000191 products", result.stdout)
                self.assertIn("1000001 orders", result.stdout)
                self.assertNotIn("shop is open", result.stdout)

    def test_it_neither_probes_nor_runs_the_load_job_nor_restarts_traefik(self):
        cluster = self.cluster()
        cluster.run()
        self.assertEqual([], [c for c in cluster.calls() if c["image"].startswith("curlimages")])
        self.assertEqual([], [a for a in cluster.kubectl_calls() if "pods" in a and "delete" in a])
        self.assertNotIn("configmap", " ".join(" ".join(a) for a in cluster.kubectl_calls()))

    def test_the_seed_runs_the_same_job_without_the_photo_pool(self):
        cluster = self.cluster()
        cluster.photos.unlink()
        result = cluster.run(PROFILE="seed")
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual("seed", cluster.state()["jobs"][JOB]["env"]["DEMO_DATA_CONFIRM"])
        self.assertNotIn("create Secret demo-photos", cluster.events())

    def test_a_job_that_fails_says_the_step_and_that_the_shop_is_unchanged(self):
        for netpol in (None, CLOSED):
            for outcome, words in (({"outcome": "Failed", "duration": 60, "message": "exit 75: the free space of / fell"}, "exit 75: the free space"),
                                   ({"outcome": "Failed", "duration": 60, "message": ""}, "no reason"),
                                   ({"outcome": "Running", "duration": 0}, "did not complete")):
                with self.subTest(outcome=outcome, netpol=netpol):
                    cluster = self.cluster(outcomes={**initial_state()["outcomes"], "demo-data-": outcome}, netpol=netpol)
                    result = cluster.run()
                    self.assertEqual(1, result.returncode, result.stderr)
                    self.assertEqual(GENERATION + SECRET_GONE, cluster.events())
                    self.assertEqual(netpol, cluster.state()["netpol"])
                    self.assertIn(words, result.stderr)
                    self.assertIn("the rule shop-closed was not touched: the shop is as it was", result.stderr)
                    self.assertIn("make reindex", result.stderr)
                    # Regeneration and the seed are never offered as the way out.
                    self.assertNotIn("PROFILE=seed", result.stderr)
                    self.assertNotIn("generate again", result.stderr)

    def test_a_job_that_refused_before_it_started_says_the_data_is_as_it_was(self):
        """Exit 64 and 74 of the Job are worded "nothing was started": the data was not touched, so the text must not say it may be replaced."""
        for message in ("exit 74: the free space of / is 20.00 GB, below the floor of 32 GB (demoData.minFreeGb); nothing was started",
                        "exit 64: DEMO_DATA_CONFIRM is empty; nothing was started"):
            with self.subTest(message=message):
                outcome = {"outcome": "Failed", "duration": 5, "message": message}
                cluster = self.cluster(outcomes={**initial_state()["outcomes"], "demo-data-": outcome})
                result = cluster.run()
                self.assertEqual(1, result.returncode, result.stderr)
                self.assertIn("the data is as it was", result.stderr)
                self.assertNotIn("replaced in part", result.stderr)
                self.assertIn(message, result.stderr)

    def test_a_failure_before_the_job_says_the_data_is_as_it_was(self):
        whole = self.cluster()
        whole.run()
        kubectl = whole.kubectl_calls()
        (made,) = [i + 1 for i, c in enumerate(whole.calls()) if '"Secret"' in c["stdin"]]
        cluster = self.cluster(trigger={"call": made, "action": "fail"})
        result = cluster.run()
        self.assertEqual(1, result.returncode, result.stderr)
        self.assertIn("the data is as it was", result.stderr)
        self.assertEqual([], [e for e in cluster.events() if e.startswith("create Job")])
        self.assertGreater(len(kubectl), made)

    def test_the_job_carries_no_tracking_of_argo_cd(self):
        """Argo CD 3 tracks by the annotation argocd.argoproj.io/tracking-id: the Job of the generator gets only what kubectl create
        job --from gives it (the labels of the jobTemplate, the owner CronJob), no annotation of Argo CD."""
        cluster = self.cluster()
        cluster.run()
        created = [json.loads(c["stdin"]) for c in cluster.calls() if c["stdin"] and c["args"][-3:] == ["create", "-f", "-"]]
        for job in [d for d in created if d["kind"] == "Job"]:
            self.assertEqual({"cronjob.kubernetes.io/instantiate": "manual"}, job["metadata"]["annotations"])
            self.assertEqual("CronJob", job["metadata"]["ownerReferences"][0]["kind"])
            self.assertNotIn("argocd.argoproj.io", json.dumps(job))


class PhotoPool(Case):
    def leaks(self, cluster, result):
        texts = [result.stdout, result.stderr] + [" ".join(c["args"]) for c in cluster.calls()]
        return [v for v in [*READ_ACCESS.values(), *WRITE_ACCESS.values()] for text in texts if v in text]

    def test_the_secret_has_the_four_read_values_only_through_the_standard_input(self):
        for options in ((), ("-x",)):
            with self.subTest(options=options):
                cluster = self.cluster()
                result = cluster.run(shell_options=options)
                self.assertEqual(0, result.returncode, result.stderr[-2000:])
                self.assertEqual([], self.leaks(cluster, result))
                (secret,) = [json.loads(c["stdin"]) for c in cluster.calls() if '"Secret"' in c["stdin"]]
                self.assertEqual({k: base64.b64encode(v.encode()).decode() for k, v in READ_ACCESS.items()}, secret["data"])
                for value in WRITE_ACCESS.values():
                    self.assertNotIn(base64.b64encode(value.encode()).decode(), json.dumps(secret))


class Open(Case):
    """make open deletes the rule shop-closed and probes. It has no other precondition."""

    def closed(self, **changes):
        changes.setdefault("netpol", CLOSED)
        return self.cluster(**changes)

    def test_it_deletes_the_rule_and_checks_the_probe(self):
        cluster = self.closed()
        result = cluster.open()
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual(["delete networkpolicy shop-closed"], cluster.events())
        self.assertIsNone(cluster.state()["netpol"])
        self.assertIn("the shop is open", result.stdout)

    def test_it_is_idempotent(self):
        cluster = self.closed()
        self.assertEqual(0, cluster.open().returncode)
        result = cluster.open()
        self.assertEqual(0, result.returncode, result.stderr)
        # The second time there is no rule to delete.
        self.assertEqual(["delete networkpolicy shop-closed"], cluster.events())

    def test_it_looks_at_no_job_no_data_and_no_index(self):
        """After a generator that failed, was stopped, or still runs, with the data in any state: the shop opens."""
        secret = {"kind": "Secret", "metadata": {"name": "demo-photos"}}
        for jobs in ({}, {JOB: finished_job("Failed")}, {JOB: finished_job("Running")}, {JOB: finished_job()},
                     {"cart-purge-expired-2934": finished_job("Running", "cart-purge-expired")}):
            with self.subTest(jobs=list(jobs)):
                cluster = self.closed(jobs={**initial_state()["jobs"], **jobs}, secrets={"demo-photos": secret},
                                      pg={"counts": "garbage", "freed": "x"}, es={"store_sizes": "x"})
                result = cluster.open()
                self.assertEqual(0, result.returncode, result.stderr)
                self.assertEqual(["delete networkpolicy shop-closed"], cluster.events())
                self.assertEqual([], [a for a in cluster.kubectl_calls() if "exec" in a or "jobs" in a or "job" in a])
                self.assertIn("demo-photos", cluster.state()["secrets"])

    def test_a_rule_that_cannot_be_deleted_is_exit_1_and_the_rule_stays(self):
        cluster = self.closed(trigger={"call": 1, "action": "fail"})
        result = cluster.open()
        self.assertEqual(1, result.returncode, result.stderr)
        self.assertEqual(CLOSED, cluster.state()["netpol"])
        self.assertIn("could not be deleted", result.stderr)

    def test_a_probe_that_does_not_say_open_is_exit_1(self):
        cluster = self.closed(probes={API_URL: "auto", STORE_URL: "000"})
        result = cluster.open(GENERATE_OPEN_WAIT="60")
        self.assertEqual(1, result.returncode, result.stderr)
        self.assertIn("does not say open", result.stderr)


class PreviousRun(Case):
    """A finished Job demo-data-run is deleted (with its pod: --cascade=foreground --wait=true) right before the new one is made, after
    tak and the Secret; an active one is never deleted: the fixed name is the only protection against two generators."""

    def with_previous(self, outcome="Complete", **changes):
        return self.cluster(jobs={**initial_state()["jobs"], JOB: finished_job(outcome, previous=True)}, **changes)

    def test_a_finished_previous_run_is_replaced_right_before_the_new_job_after_the_secret(self):
        for outcome in ("Complete", "Failed"):
            with self.subTest(outcome=outcome):
                cluster = self.with_previous(outcome)
                result = cluster.run()
                self.assertEqual(0, result.returncode, result.stderr)
                events = cluster.events()
                deleted = events.index(f"delete job {JOB}")
                self.assertEqual(f"create Job {JOB}", events[deleted + 1])
                self.assertLess(events.index("create Secret demo-photos"), deleted)
                self.assertNotIn("previous", cluster.state()["jobs"][JOB])
                calls = cluster.kubectl_calls()
                (at,) = [i for i, c in enumerate(calls) if c[2:4] == ["delete", "job"]]
                self.assertEqual(["-n", "shop", "delete", "job", JOB, "--cascade=foreground", "--wait=true", "--ignore-not-found"], calls[at])
                # The active Jobs are read again after tak, right before the Secret (one may have started since the checks).
                reread = max(i for i, c in enumerate(calls) if c == ["-n", "shop", "get", "jobs", "-o", "json"])
                self.assertEqual(["delete", "secret"], calls[reread + 1][2:4])

    def test_without_tak_the_previous_run_stays(self):
        cluster = self.with_previous()
        self.assert_unchanged(cluster, cluster.run(answer="nie\n"))
        self.assertTrue(cluster.state()["jobs"][JOB]["previous"])

    def test_a_job_that_started_after_the_checks_stops_the_run_before_the_secret(self):
        baseline = self.with_previous()
        baseline.run()
        calls = baseline.kubectl_calls()
        reread = 1 + max(i for i, c in enumerate(calls) if c == ["-n", "shop", "get", "jobs", "-o", "json"])
        for name in (JOB, "reindex-1"):
            with self.subTest(name=name):
                jobs = {**initial_state()["jobs"], JOB: finished_job(previous=True), name: dict(finished_job("Running", None), other=True)}
                cluster = self.with_previous(inject_at_call={"call": reread, "changes": {"jobs": jobs}})
                result = cluster.run()
                self.assertEqual(1, result.returncode, result.stderr)
                self.assertIn(f"Jobs are active in the namespace shop now: {name}", result.stderr)
                self.assertTrue(cluster.state()["jobs"][name]["other"])
                self.assertEqual([], cluster.events())
                self.assertIn("the data is as it was", result.stderr)

    def test_a_job_of_the_same_name_made_meanwhile_ends_the_run_without_a_second_one(self):
        other = dict(finished_job("Running"), other=True)
        cluster = self.with_previous(inject_job_after={"event": f"delete job {JOB}", "job": other})
        result = cluster.run()
        self.assertEqual(1, result.returncode, result.stderr)
        self.assertIn("could not be created", result.stderr)
        self.assertTrue(cluster.state()["jobs"][JOB]["other"])
        self.assertEqual({}, cluster.state()["secrets"])


class Interruptions(Case):
    """make generate stopped at every call of kubectl: by INT or TERM (its trap), by KILL (no trap) or by a call that fails (a lost
    connection). The Job of the new run fails after a minute. A signal before tak changes nothing; the rule shop-closed is never touched;
    the Job of the run before is intact until it is deleted. The Secret of the photo pool is gone after every path the target can catch."""

    ACTIONS = ("INT", "TERM", "KILL", "fail")

    def setUp(self):
        super().setUp()
        failing = {**initial_state()["outcomes"], "demo-data-": {"outcome": "Failed", "duration": 60, "message": "exit 1: the generator failed"}}
        self.start = initial_state(jobs={**initial_state()["jobs"], JOB: finished_job(previous=True)}, outcomes=failing, netpol=CLOSED)
        asked = Cluster(tempfile.mkdtemp(dir=self.tmp.name), self.start)
        asked.run(answer="nie\n", GENERATE_POLL="30")
        self.before_tak = asked.state()["kubectl_calls"]
        whole = Cluster(tempfile.mkdtemp(dir=self.tmp.name), self.start)
        self.assertEqual(1, whole.run(GENERATE_POLL="30").returncode)
        self.calls = whole.kubectl_calls()

    def interrupted(self, call, action):
        def run():
            cluster = Cluster(tempfile.mkdtemp(dir=self.tmp.name), dict(self.start, trigger={"call": call, "action": action}))
            generated = cluster.run(GENERATE_POLL="30")
            return call, action, generated, cluster.state()
        return run

    def test_the_rule_and_the_previous_run_are_never_touched_and_the_secret_does_not_stay(self):
        self.assertGreater(len(self.calls), self.before_tak + 3, self.calls)
        runs = [self.interrupted(call, action) for call in range(1, len(self.calls) + 1) for action in self.ACTIONS]
        for call, action, generated, after in run_all(runs):
            kubectl = self.calls[call - 1]
            with self.subTest(call=call, action=action, kubectl=kubectl):
                self.assertNotEqual(0, generated.returncode, generated.stderr)
                self.assertEqual(CLOSED, after["netpol"])
                self.assertFalse([e for e in after["events"] if "NetworkPolicy" in e or "networkpolicy" in e], after["events"])
                # A signal before tak ends it without a change; a read before tak that fails only says less in the question.
                self.assertTrue(call > self.before_tak or action == "fail" or not after["events"], after["events"])
                if f"delete job {JOB}" not in after["events"]:
                    self.assertNotIn(f"create Job {JOB}", after["events"])
                    self.assertTrue(after["jobs"][JOB].get("previous"))
                if action in ("INT", "TERM") or (action == "fail" and kubectl[2:4] != ["delete", "secret"]):
                    self.assertEqual({}, after["secrets"], generated.stderr)


class Secret(Case):
    def test_the_secret_is_deleted_after_a_failure_and_not_touched_before_tak(self):
        outcomes = {**initial_state()["outcomes"], "demo-data-": {"outcome": "Failed", "duration": 60, "message": "exit 75: no room"}}
        cluster = self.cluster(outcomes=outcomes)
        self.assertEqual(1, cluster.run().returncode)
        self.assertEqual({}, cluster.state()["secrets"])
        self.assertEqual("delete secret demo-photos", cluster.events()[-1])
        cluster = self.cluster(secrets={"demo-photos": {"kind": "Secret", "metadata": {"name": "demo-photos"}}})
        self.assert_unchanged(cluster, cluster.run(answer="nie\n"))

    def test_a_hangup_of_the_terminal_deletes_the_secret_too(self):
        """HUP (the terminal or the SSH session of the operator closed) ends make generate like INT and TERM."""
        outcomes = {**initial_state()["outcomes"], "demo-data-": {"outcome": "Running", "duration": 0}}
        whole = self.cluster(outcomes=outcomes)
        whole.run(GENERATE_POLL="3600")
        kubectl = [c for c in whole.calls() if c["image"] == "registry.k8s.io/kubectl"]
        (made,) = [i for i, c in enumerate(kubectl) if '"Secret"' in c["stdin"]]
        for call in (made + 1, made + 4):
            with self.subTest(after=kubectl[call - 1]["args"]):
                cluster = self.cluster(outcomes=outcomes, trigger={"call": call, "action": "HUP"})
                result = cluster.run(GENERATE_POLL="3600")
                self.assertEqual(129, result.returncode, result.stderr)
                self.assertIn("create Secret demo-photos", cluster.events())
                self.assertEqual({}, cluster.state()["secrets"])

    def test_a_secret_left_by_a_killed_run_is_replaced(self):
        cluster = self.cluster(secrets={"demo-photos": {"kind": "Secret", "metadata": {"name": "demo-photos"}}})
        result = cluster.run()
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual(["delete secret demo-photos"] + GENERATION, cluster.events()[:3])


def allowed(policy, source_namespace, source_labels, destination_labels, port, protocol="TCP", namespace="shop"):
    """Whether the ingress rules of a NetworkPolicy of the namespace `shop` let a connection through, as Kubernetes reads them: the policy
    applies to the pods its podSelector selects, a rule lets through the peers that one of its `from` entries selects (the namespaceSelector
    and the podSelector of one entry both must match; a podSelector alone is the namespace of the policy) and, when it has ports, those ports."""
    def matches(selector, labels):
        return all(labels.get(k) == v for k, v in (selector or {}).get("matchLabels", {}).items()) and not (selector or {}).get("matchExpressions")

    if not matches(policy["spec"]["podSelector"], destination_labels):
        return True  # a pod the policy does not select is not closed by it
    namespace_labels = {"kubernetes.io/metadata.name": source_namespace}
    for rule in policy["spec"].get("ingress", []):
        ports = rule.get("ports")  # no ports or an empty list: every port
        if ports and not any(p.get("protocol", "TCP") == protocol and p["port"] == port for p in ports):
            continue
        for peer in rule.get("from", []):
            if "namespaceSelector" in peer:
                if matches(peer["namespaceSelector"], namespace_labels) and matches(peer.get("podSelector"), source_labels):
                    return True
            elif source_namespace == namespace and matches(peer.get("podSelector"), source_labels):
                return True
    return False


class ClosedShopAndMonitoring(Case):
    """The rule shop-closed lets Alloy of the namespace monitoring reach its targets in the shop (the exporters of the databases and of
    Redis, the metrics of RabbitMQ and of FrankenPHP: a measurement of the performance program runs with the shop closed) and nothing else from outside the shop."""

    PORTS = (5432, 9200, 6379, 15692, 9180)

    ALLOY = {"app.kubernetes.io/name": "alloy", "app.kubernetes.io/instance": "monitoring-alloy"}
    POSTGRES = {"app.kubernetes.io/name": "postgres"}
    ELASTICSEARCH = {"app.kubernetes.io/name": "elasticsearch"}
    API = {"app.kubernetes.io/name": "api"}

    def rule(self):
        cluster = self.cluster()
        cluster.close()
        created = [json.loads(c["stdin"]) for c in cluster.calls() if c["stdin"] and c["args"][-3:] == ["create", "-f", "-"]]
        (rule,) = [d for d in created if d["kind"] == "NetworkPolicy"]
        return rule

    def test_alloy_reaches_postgres_and_elasticsearch_on_their_ports(self):
        rule = self.rule()
        self.assertTrue(allowed(rule, "monitoring", self.ALLOY, self.POSTGRES, 5432))
        self.assertTrue(allowed(rule, "monitoring", self.ALLOY, self.ELASTICSEARCH, 9200))

    def test_alloy_reaches_every_target_it_scrapes_in_the_shop(self):
        """A measurement runs with the shop closed (docs/features/performance-program/plan.md, rule 3): every target of Alloy in the
        namespace shop (a Service of the chart, whose pods carry its name) is let through, or its metrics are missing exactly then.
        Postgres is reached through the DSN of a Secret, so its port is named here."""
        import re

        monitoring = (REPO / "infra/k8s/argocd/apps/monitoring.yaml").read_text()
        targets = {(m.group(1), int(m.group(2))) for m in re.finditer(r"\b([a-z0-9-]+)\.shop\.svc\.cluster\.local:(\d+)", monitoring)}
        targets.add(("postgres", 5432))
        self.assertGreaterEqual(len(targets), 5, targets)
        rule = self.rule()
        for service, port in sorted(targets):
            with self.subTest(service=service, port=port):
                self.assertTrue(allowed(rule, "monitoring", self.ALLOY, {"app.kubernetes.io/name": service}, port))

    def test_nothing_else_of_monitoring_and_nothing_else_of_alloy_gets_in(self):
        rule = self.rule()
        # Other ports of the shop (the API, the store, Keycloak, AMQP and the management of RabbitMQ, the ingress) and the neighbours
        # of the ports of the rule.
        for port in (80, 443, 3000, 5672, 8080, 9000, 9201, 5433, 6380, 9181, 15672, 15691):
            with self.subTest(port=port):
                self.assertFalse(allowed(rule, "monitoring", self.ALLOY, self.API, port))
        # The same ports with UDP, which the rule does not name.
        for port in self.PORTS:
            self.assertFalse(allowed(rule, "monitoring", self.ALLOY, self.POSTGRES, port, protocol="UDP"))
        # Another pod of monitoring on the two ports (the operator, kube-state-metrics, node-exporter) and an Alloy that is not that Alloy.
        for labels in ({"app.kubernetes.io/name": "alloy-operator", "app.kubernetes.io/instance": "monitoring"},
                       {"app.kubernetes.io/name": "kube-state-metrics", "app.kubernetes.io/instance": "monitoring"},
                       {"app.kubernetes.io/name": "node-exporter", "app.kubernetes.io/instance": "monitoring"},
                       {"app.kubernetes.io/name": "alloy"}, {"app.kubernetes.io/instance": "monitoring-alloy"}, {}):
            for port in self.PORTS:
                with self.subTest(labels=labels, port=port):
                    self.assertFalse(allowed(rule, "monitoring", labels, self.POSTGRES, port))
        # The labels of Alloy in another namespace (the namespace is the label that the API server sets, so a pod cannot give itself one).
        for namespace in ("kube-system", "default", "monitoring-other", "shop-other", "argocd"):
            for port in self.PORTS + (80,):
                with self.subTest(namespace=namespace, port=port):
                    self.assertFalse(allowed(rule, namespace, self.ALLOY, self.POSTGRES, port))

    def test_the_pods_of_the_shop_still_reach_each_other(self):
        rule = self.rule()
        for port in (80, 3000, 5432, 6379, 8080, 9200):
            self.assertTrue(allowed(rule, "shop", self.API, self.POSTGRES, port))

    def test_traefik_gets_in_on_8080_only_and_the_public_is_still_shut_out(self):
        """Keycloak, the panel and imgproxy listen on 8080, so the login of the panel works while the shop is closed; the API and the
        store (every other port) are shut: their hosts answer 502."""
        rule = self.rule()
        traefik = {"app.kubernetes.io/name": "traefik"}
        self.assertTrue(allowed(rule, "kube-system", traefik, {"app.kubernetes.io/name": "keycloak"}, 8080))
        self.assertFalse(allowed(rule, "kube-system", traefik, {"app.kubernetes.io/name": "keycloak"}, 8080, protocol="UDP"))
        for port in (80, 443, 3000, 5432, 6379, 9000, 9180, 9200, 8081, 8079):
            with self.subTest(port=port):
                self.assertFalse(allowed(rule, "kube-system", traefik, self.API, port))
        for namespace, labels in (("kube-system", {}), ("kube-system", {"app.kubernetes.io/name": "metrics-server"}),
                                  ("default", traefik), ("monitoring", traefik), ("shop-other", traefik)):
            for port in (80, 3000, 8080, 5432):
                with self.subTest(namespace=namespace, labels=labels, port=port):
                    self.assertFalse(allowed(rule, namespace, labels, self.API, port))

    def test_only_keycloak_the_panel_and_imgproxy_listen_on_the_port_of_traefik(self):
        """Traefik gets in on 8080 to every pod of the shop that listens there: the login of the panel (Keycloak and the static
        panel) works while the shop is closed, and imgproxy serves only signed images. The API, the store and Varnish must never
        listen on 8080, or the closed shop would let the public in."""
        from support import logical, of_kind, pod_spec

        for case in ("prod", "ci", "load"):
            listening = set()
            for workload in of_kind(case, "Deployment", "StatefulSet", "Job", "CronJob"):
                spec = pod_spec(workload)
                for container in spec["containers"] + spec.get("initContainers", []):
                    if any(port.get("containerPort") == 8080 for port in container.get("ports", [])):
                        listening.add(logical(workload))
            self.assertEqual({"keycloak", "admin", "imgproxy"}, listening, case)

    def test_only_the_targets_of_alloy_listen_on_the_ports_of_the_rule(self):
        """The rule has no destination of its own (it applies to every pod of the shop), so the ports are what restricts it: no other
        workload of the chart may declare one of them. api-profiler runs the Caddyfile of the API, so its port 9180 serves the same
        metrics only (no route of the API). redis-cache listens on 6379 like redis: in the window Alloy reaches it too, which holds
        only the ISR cache of public pages of the catalog (templates/redis-cache.yaml), no data of a session or a customer."""
        from support import logical, of_kind, pod_spec

        for case in ("prod", "ci", "load"):
            listening = {}
            for workload in of_kind(case, "Deployment", "StatefulSet", "Job", "CronJob"):
                spec = pod_spec(workload)
                for container in spec["containers"] + spec.get("initContainers", []):
                    for port in container.get("ports", []):
                        if port.get("containerPort") in self.PORTS:
                            listening.setdefault(port["containerPort"], set()).add(logical(workload))
            self.assertEqual({5432: {"postgres"}, 9200: {"elasticsearch"}, 6379: {"redis", "redis-cache"}, 15692: {"rabbitmq"}, 9180: {"api"}},
                             listening, case)


class Close(Case):
    """make close makes the one rule shop-closed (or replaces the one that is there) and probes closed. It has no other precondition and
    touches no data and no Job."""

    def test_it_makes_the_rule_and_checks_the_probe(self):
        cluster = self.cluster()
        result = cluster.close()
        self.assertEqual(0, result.returncode, result.stdout + result.stderr)
        self.assertEqual(["create NetworkPolicy shop-closed", "delete pods"], cluster.events())
        self.assertIn("the shop is closed", result.stdout)
        (made,) = [json.loads(c["stdin"]) for c in cluster.calls() if '"NetworkPolicy"' in c["stdin"]]
        # No labels and no annotations: Argo CD 3 tracks by an annotation, so the rule is not its.
        self.assertEqual({"name": "shop-closed"}, made["metadata"])
        self.assertEqual(made, cluster.state()["netpol"])

    def test_a_rule_that_is_there_is_replaced_with_the_current_one(self):
        fresh = self.cluster()
        fresh.close()
        cluster = self.cluster(netpol=CLOSED)
        result = cluster.close()
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual(["replace NetworkPolicy shop-closed", "delete pods"], cluster.events())
        self.assertEqual(fresh.state()["netpol"], cluster.state()["netpol"])

    def test_it_looks_at_no_job_and_no_data(self):
        jobs = {**initial_state()["jobs"], JOB: finished_job("Running")}
        cluster = self.cluster(jobs=jobs, pg={"counts": "garbage", "freed": "x"})
        self.assertEqual(0, cluster.close().returncode)
        self.assertEqual([], [a for a in cluster.kubectl_calls() if "exec" in a or "jobs" in a or "job" in a])

    def test_a_cluster_that_cannot_be_read_or_written_leaves_the_old_rule(self):
        whole = self.cluster(netpol=CLOSED)
        whole.close()
        kubectl = whole.kubectl_calls()
        self.assertEqual(3, len(kubectl), kubectl)
        for call in (1, 2):
            with self.subTest(call=call):
                cluster = self.cluster(netpol=CLOSED, trigger={"call": call, "action": "fail"})
                result = cluster.close()
                self.assertEqual(1, result.returncode, result.stderr)
                self.assertEqual(CLOSED, cluster.state()["netpol"])
                self.assertEqual([], cluster.events())

    def test_the_connections_opened_before_the_rule_end_with_the_pods_of_traefik(self):
        """A rule does not cut the connections Traefik already holds: without the restart the probe does not say closed."""
        cluster = self.cluster()
        self.assertEqual(0, cluster.close().returncode)
        calls = cluster.kubectl_calls()
        self.assertEqual(["-n", "kube-system", "delete", "pods", "-l", "app.kubernetes.io/name=traefik", "--wait=true"], calls[-1])
        self.assertLess(cluster.events().index("create NetworkPolicy shop-closed"), cluster.events().index("delete pods"))

    def test_pods_of_traefik_that_cannot_be_deleted_fail_before_the_probe(self):
        cluster = self.cluster(trigger={"call": 3, "action": "fail"})
        result = cluster.close()
        self.assertEqual(1, result.returncode, result.stderr)
        self.assertIn("the pods of Traefik could not be deleted", result.stderr)
        self.assertEqual(["create NetworkPolicy shop-closed"], cluster.events())
        self.assertEqual([], [c for c in cluster.calls() if c["image"].startswith("curlimages/curl")])

    def test_a_probe_that_does_not_say_closed_fails(self):
        cluster = self.cluster(probes={API_URL: "200", STORE_URL: "auto"})
        result = cluster.close(GENERATE_CLOSE_WAIT="30")
        self.assertEqual(1, result.returncode, result.stderr)
        self.assertIn("does not say closed", result.stderr)

    def test_open_undoes_it(self):
        cluster = self.cluster()
        cluster.close()
        self.assertEqual(0, cluster.open().returncode)
        self.assertIsNone(cluster.state()["netpol"])


if __name__ == "__main__":
    unittest.main()
