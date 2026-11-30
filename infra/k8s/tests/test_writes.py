"""scripts/writes.sh, scripts/writes-token.sh, scripts/writes-lib.sh and scripts/writes_check.py (docs/features/perf-writes/spec.md):
the writes on the deployed shop stay inside the cluster (R1), touch only objects of their own (R2), never let a token, a password or a
one-time code reach an argument, a log or a result and always delete the Secret of the token (R3), let the pod of Z2 write only after
its initial values were copied and checked (R4), start Z1 only with the test identities of mail and payment (R9), refuse while other
Jobs run or without the word tak (R12), keep the parameters and the logs of a run (R13), and report the violations of the check of the
orders that are new after Z1.

docker is a stub (a Python script): the image of python runs the real python3 in infra/k8s, the image of kubectl plays a cluster from
fixtures and records every call (docker.log) and every manifest it is given (the directory state)."""

import hashlib
import json
import os
import pathlib
import shutil
import signal
import subprocess
import sys
import tempfile
import time
import unittest

import support
from support import REPO

K8S = REPO / "infra/k8s"
SCRIPTS = K8S / "scripts"
sys.path.insert(0, str(SCRIPTS))
import writes_check  # noqa: E402

TOKEN = "REFRESH-TOKEN-7f3c9a1e5b"
PASSWORD = "PASSWORD-q8w7e6r5"
CLIENT_SECRET = "CLIENT-SECRET-3d9e1a7c"
TOTP = "TOTP-904512"
BREVO = "smtp://BREVO-SECRET-VALUE@smtp-relay.brevo.com:587"
PRODUCT = "0198a3c4-7b2e-7d10-9f00-1234567890ab"

SNAPSHOT = json.dumps(
    {
        "runId": "z2-test",
        "variants": [
            {"variantId": "v-1", "productId": "p-1", "initial": {"gross": 12999, "physical": 4, "reserved": 0}},
            {"variantId": "v-2", "productId": "p-2", "initial": {"gross": 4500, "physical": 0, "reserved": 0}},
        ],
    }
).encode()
PASSED = json.dumps({"verdict": {"passed": True, "reasons": []}})
NOT_PASSED = json.dumps({"verdict": {"passed": False, "reasons": ["2 variants differ from their initial values"]}})


def api_container(**env):
    values = {"MAILER_DSN": "smtp://mailpit:1025?timeout=10", "PAYMENT_PROVIDER_BASE_URL": "http://api",
              "PAYMENT_WEBHOOK_BASE_URL": "http://api", "KEYCLOAK_PUBLIC_URL": "https://auth.worf.pl",
              "ADMIN_URL": "https://admin.worf.pl", **env}
    return {"name": "api", "image": "ghcr.io/x/shop-api@sha256:" + "a" * 64,
            "env": [{"name": k, "value": v} for k, v in values.items() if v is not None]}


def deployment(name, *containers, init=()):
    return {"kind": "Deployment", "metadata": {"name": name},
            "spec": {"template": {"spec": {"initContainers": list(init), "containers": list(containers)}}}}


def cronjob(name, *containers):
    return {"kind": "CronJob", "metadata": {"name": name},
            "spec": {"jobTemplate": {"spec": {"template": {"spec": {"containers": list(containers)}}}}}}


def deployments(cron=None, **env):
    """The Deployments and CronJobs of the cluster (kubectl get deployments,cronjobs -o json); `cron`: the variables of the
    CronJob order-expiry only."""
    worker = dict(api_container(**env), name="worker")
    expiry = dict(api_container(**(env if cron is None else cron)), name="order-expiry")
    return {"items": [deployment("api", api_container(**env)), deployment("worker-commands", worker),
                      deployment("store", {"name": "store", "image": "ghcr.io/x/shop-store", "env": []}),
                      cronjob("order-expiry", expiry)]}


def template(cronjob, container):
    return {
        "apiVersion": "batch/v1", "kind": "Job",
        "metadata": {"name": "x", "namespace": "shop", "annotations": {"cronjob.kubernetes.io/instantiate": "manual"},
                     "ownerReferences": [{"kind": "CronJob", "name": cronjob}], "labels": {"app.kubernetes.io/name": cronjob}},
        "spec": {"backoffLimit": 1, "activeDeadlineSeconds": 7200,
                 "template": {"metadata": {"labels": {"app.kubernetes.io/name": cronjob}},
                              "spec": {"restartPolicy": "OnFailure", "containers": [container]}}},
    }


TEMPLATES = {
    "load": template("load", {"name": "load", "image": "grafana/k6:1.4.0", "args": ["run", "/scripts/steady.js"],
                              "env": [{"name": "API_URL", "value": "http://api"}, {"name": "STORE_URL", "value": "http://store:3000"}],
                              "resources": {"requests": {"cpu": "500m"}, "limits": {"memory": "1Gi"}}}),
    "demo-data": template("demo-data", {"name": "demo-data", "image": "ghcr.io/x/shop-api",
                                        "command": ["sh", "/scripts/demo-data.sh", "--profile=server", "--anchor=2026-11-20T00:00:00Z",
                                                    "--min-free-gb=20"],
                                        "env": [{"name": "DEMO_DATA_CONFIRM", "value": "yes"}, {"name": "APP_ENV", "value": "prod"}]}),
    "queue-check": template("queue-check", {"name": "queue-check", "image": "ghcr.io/x/shop-api",
                                            "command": ["bin/console", "app:messaging:check"]}),
}

# The cluster of the stub: STUB_* variables choose the case, the directory STUB_DIR keeps what it was given.
STUB = r'''#!/usr/bin/env python3
import hashlib, json, os, pathlib, sys, time
stub = pathlib.Path(os.environ["STUB_DIR"])
state = stub / "state"
state.mkdir(exist_ok=True)
argv = sys.argv[1:]
with open(stub / "docker.log", "a") as log:
    log.write(" ".join(argv) + "\n")
if "pyimg" in argv:
    rest = argv[argv.index("pyimg") + 1:]
    os.chdir(os.environ["STUB_K8S"])
    os.execvp(sys.executable, [sys.executable] + rest[1:])
args = argv[argv.index("kubeimg") + 1:]
if args[:2] == ["-n", "shop"]:
    args = args[2:]
fixtures = json.loads(os.environ["STUB_FIXTURES"])
env = os.environ.get
# Two calls of one pipe (kubectl exec | kubectl create secret) run at once: the counter is read and written under a lock.
import fcntl
with open(state / "counter", "a+") as counter:
    fcntl.flock(counter, fcntl.LOCK_EX)
    counter.seek(0)
    n = int(counter.read() or 0) + 1
    counter.seek(0)
    counter.truncate()
    counter.write(str(n))

def done(text="", code=0):
    sys.stdout.write(text)
    sys.exit(code)

def keep(kind):
    (state / f"{n:03d}-{kind}").write_bytes(sys.stdin.buffer.read())

verb = args[0]
if verb == "get" and args[1] == "secret":
    template = [a for a in args if a.startswith("go-template=")][0]
    case = env("STUB_SECRET", "fresh")
    if (state / "secret").exists():
        value = (state / "secret").read_bytes()
        done(f"{len(value) * 4 // 3}" if "creationTimestamp" not in template else "")
    if case == "none":
        done("", 1)
    stamp = time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime(time.time() - (900 if case == "old" else 5)))
    done(f"{stamp} {0 if case == 'empty' else 44}")
if verb == "delete":
    done()
if verb == "get" and args[1] == "deployments,cronjobs":
    done(json.dumps(fixtures["deployments"]))
if verb == "get" and args[1:3] == ["deployment", "keycloak"]:
    if env("STUB_ACCOUNT") == "no-keycloak":
        done("", 1)
    done("quay.io/keycloak/keycloak:26.8.2" if ".image}" in args[-1] else "shop-secrets")
if verb == "get" and args[1] == "deployment":
    done(json.dumps(fixtures["deployments"]["items"][0]))
if verb == "get" and args[1] == "jobs":
    done(json.dumps(fixtures["jobs"]))
if verb == "create" and args[1] == "job":
    job = json.loads(json.dumps(fixtures["templates"][args[3].split("/")[1]]))
    job["metadata"]["name"] = args[2]
    done(json.dumps(job))
if verb == "create" and args[1] == "secret":
    (state / "secret").write_bytes(sys.stdin.buffer.read())
    done()
if verb == "create":
    manifest = sys.stdin.buffer.read()
    (state / f"{n:03d}-create").write_bytes(manifest)
    if env("STUB_CREATE_FAIL") and json.loads(manifest)["metadata"]["name"].endswith(env("STUB_CREATE_FAIL")):
        sys.stderr.write("error: the server is currently unable to handle the request\n")
        sys.exit(1)
    done()
if verb == "apply":
    keep("apply")
    done()
if verb == "wait":
    done()
if verb == "get" and args[1] == "job" and "json" in args[3:]:
    name = args[2]
    failed = name.endswith("-queue-before") and env("STUB_QUEUE") == "unhealthy"
    condition = "Failed" if failed else "Complete"
    done(json.dumps({"spec": {"activeDeadlineSeconds": 120}, "status": {"conditions": [{"type": condition, "status": "True"}]}}))
if verb == "get" and args[1] == "job":
    name = args[2]
    if "{.status.active}" in args[4]:
        done("" if (state / f"fetched-{name}").exists() else "1")
    if env("STUB_NOT_READY") and name.endswith(env("STUB_NOT_READY")):
        done("1/")
    if (state / f"fetched-{name}").exists():
        done("/1" if env("STUB_K6") == "failed" else "1/")
    done("/")
if verb == "top":
    done(f"NAME CPU(cores) MEMORY(bytes)\n{args[1]}-x 120m 300Mi\n")
if verb == "get" and args[1] == "pods":
    done("Running")
if verb == "logs":
    name = args[1].split("/", 1)[1]
    if name.endswith("-verify-before"):
        done(env("STUB_VERIFY_BEFORE", "##VERIFY exit=0\n [OK] the generated data is consistent\n"))
    if env("STUB_NOT_READY") and name.endswith(env("STUB_NOT_READY")):
        done(json.loads(os.environ["STUB_RUN_LOGS"])[env("STUB_NOT_READY")])
    if name.endswith("-verify-after"):
        done(env("STUB_VERIFY_AFTER", "##VERIFY exit=0\n [OK] the generated data is consistent\n"))
    done("queues: healthy\n")
if verb == "exec" and "/m/panel_token.py" in args:
    (state / "login-stdin").write_bytes(sys.stdin.buffer.read())
    if env("STUB_LOGIN") == "fail":
        sys.stderr.write("panel_token: the login failed: invalid credentials\n")
        sys.exit(1)
    done(os.environ["STUB_TOKEN"] + "\n")
if verb == "exec" and args[1].startswith("perf-writes-account-"):
    action = args[-1]
    (state / f"account.{action}").touch()
    if env("STUB_ACCOUNT") == f"{action}-slow":
        time.sleep(3)
    if env("STUB_ACCOUNT") == f"{action}-fails":
        sys.stderr.write("writes-account: kcadm: 401 Unauthorized\n")
        sys.exit(1)
    done(os.environ["STUB_CLIENT_SECRET"] if action == "create" else "")
if verb == "exec":
    name = args[1].split("/", 1)[1]
    command = args[args.index("--") + 1:]
    if command[:2] == ["test", "-e"]:
        if command[2] == "/w/snapshot-ready":
            done("", 0 if name.endswith("-z2") and env("STUB_SNAPSHOT") != "never" else 1)
        never = any(env(v) and name.endswith(env(v)) for v in ("STUB_NOT_READY", "STUB_HOLD"))
        done("", 0 if command[2] == "/w/ready" and not never else 1)
    if command[0] == "touch":
        (state / ("fetched-" + name if command[1] == "/w/fetched" else command[1].rsplit("/", 1)[1])).touch()
        done()
    snapshot = os.environ["STUB_SNAPSHOT_JSON"].encode()
    if command == ["sha256sum", "/w/initial.json"]:
        digest = "0" * 64 if env("STUB_SHA") == "wrong" else hashlib.sha256(snapshot).hexdigest()
        done(f"{digest}  /w/initial.json\n")
    if command == ["cat", "/w/initial.json"]:
        sys.stdout.buffer.write(snapshot)
        sys.exit(0)
    if command == ["cat", "/w/run.log"]:
        done(json.loads(os.environ["STUB_RUN_LOGS"])[name.rsplit("-", 1)[1] if not name.endswith("-index-check") else "index-check"])
    if "messenger:stats" in command:
        done("transport  count\n indexing  3\n")
    if command[0] == "cat" and command[1] != "/w/refresh":
        results = json.loads(os.environ["STUB_RESULTS"])
        key = command[1].rsplit("/", 1)[1]
        if key not in results:
            done("", 1)
        if key.endswith(".gz"):
            import gzip
            sys.stdout.buffer.write(gzip.compress(results[key].encode()))
            sys.exit(0)
        done(results[key])
sys.stderr.write("stub: unexpected call: " + " ".join(args) + "\n")
sys.exit(97)
'''

RUN_LOGS = {
    "z2": "##BEGIN snapshot\n##SNAPSHOT exit=0\n##BEGIN writes\nchecks passed\n##WRITES exit=0\n##DONE\n",
    "restore": "##BEGIN restore\n##RESTORE exit=0\n##DONE\n",
    "steady": f'##BEGIN steady\ntime="2026-11-30T17:00:00Z" level=info msg="ordered-product {PRODUCT} rower-gorski-29" source=console\n'
              "##K6 steady exit=0\n##DONE\n",
    "index-check": "##BEGIN index-check\n##INDEX exit=0\n##DONE\n",
}
RESULTS = {"writes.json": PASSED, "restore.json": PASSED, "index-check.json": PASSED, "steady.json": "{}"}
CSV_HEAD = ("metric_name,timestamp,metric_value,check,error,error_code,expected_response,group,method,name,proto,scenario,service,"
            "status,subproto,tls_version,url,extra_tags,metadata\n")


def csv_row(metric, second, value, name="product", status="200", scenario="read_steady"):
    return f"{metric},{second},{value},,,,true,,GET,{name},HTTP/1.1,{scenario},,{status},,,,,\n"


# Reads of steady.js beside the writes of the window 1000-1010 s (in ms 1000000-1010000 of writes.json), the check and the restore
# until 1020 s, then the quiet window after them.
READS_CSV = CSV_HEAD + "".join((
    csv_row("http_req_duration", 990, 100), csv_row("http_req_failed", 990, 0),
    csv_row("http_req_duration", 999, 300, name="category"), csv_row("http_req_failed", 999, 0, name="category"),
    csv_row("http_req_duration", 995, 9999, name="setup", scenario=""),
    csv_row("http_req_duration", 1000, 200), csv_row("http_req_failed", 1000, 0),
    csv_row("http_req_duration", 1005, 800, status="503"), csv_row("http_req_failed", 1005, 1, status="503"),
    csv_row("http_req_duration", 1008, 0, status="0"), csv_row("http_req_failed", 1008, 1, status="0"),
    csv_row("dropped_iterations", 1009, 2, name=""),
    csv_row("http_req_duration", 1012, 150), csv_row("http_req_failed", 1012, 0),
    csv_row("http_req_duration", 1015, 400), csv_row("http_req_failed", 1015, 0),
    csv_row("http_req_duration", 1025, 120), csv_row("http_req_failed", 1025, 0),
))
WINDOWED = json.dumps({"verdict": {"passed": True, "reasons": []}, "changes": {"unanswered": 0},
                       "window": {"started_at_ms": 1000000, "ended_at_ms": 1010000, "restored_at_ms": 1020000}})
CONSISTENT = "##VERIFY exit=0\n [OK] the generated data is consistent\n"


def violations(*lines):
    return "##VERIFY exit=1\n [ERROR] %d violation(s):\n%s" % (len(lines), "".join(f" * {line}\n" for line in lines))


class Cluster(unittest.TestCase):
    """A run of a script against the stub; the directories kube, out and stub are its own."""

    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.tmp = pathlib.Path(tmp.name)
        for directory in ("kube", "out", "stub", "bin", "cache", "work"):
            (self.tmp / directory).mkdir()
        (self.tmp / "kube/config").write_text("apiVersion: v1\n")
        docker = self.tmp / "bin/docker"
        docker.write_text(STUB.replace("#!/usr/bin/env python3", "#!" + sys.executable, 1))
        docker.chmod(0o755)
        self.fixtures = {"deployments": deployments(), "jobs": {"items": []}, "templates": TEMPLATES}
        self.stub = {"STUB_RUN_LOGS": json.dumps(RUN_LOGS), "STUB_RESULTS": json.dumps(RESULTS)}

    def environment(self, **variables):
        environment = dict(
            os.environ,
            PATH=f"{self.tmp / 'bin'}:{os.environ['PATH']}",
            TMPDIR=str(self.tmp / "work"),
            TOOLS_CACHE=str(self.tmp / "cache"),
            PYTHON_IMAGE="pyimg",
            KUBECTL_IMAGE="kubeimg",
            KUBE_DIR=str(self.tmp / "kube"),
            WRITES_OUT=str(self.tmp / "out"),
            WRITES_POLL="1",
            STUB_DIR=str(self.tmp / "stub"),
            STUB_K8S=str(K8S),
            STUB_TOKEN=TOKEN,
            STUB_CLIENT_SECRET=CLIENT_SECRET,
            STUB_SNAPSHOT_JSON=SNAPSHOT.decode(),
            STUB_FIXTURES=json.dumps(self.fixtures),
            **self.stub,
        )
        environment.update(variables)
        return environment

    def writes(self, part, answer="tak\n", **variables):
        return subprocess.run(["sh", str(SCRIPTS / "writes.sh")], env=self.environment(WRITES_PART=part, **variables),
                              input=answer, capture_output=True, text=True, timeout=120)

    def calls(self):
        log = self.tmp / "stub/docker.log"
        return log.read_text().splitlines() if log.exists() else []

    def kubectl(self):
        """The kubectl calls, without the options of docker and the namespace."""
        return [line.split(" kubeimg ", 1)[1].removeprefix("-n shop ") for line in self.calls() if " kubeimg " in line]

    def given(self, kind):
        """The manifests given to kubectl create -f - (kind create) or apply -f - (kind apply), in order."""
        return [p.read_text() for p in sorted((self.tmp / "stub/state").glob(f"*-{kind}"))]

    def jobs(self):
        return [json.loads(text) for text in self.given("create")]

    def everything(self, result):
        """Every text a run leaves: its output, the arguments of every call, the manifests and the files of WRITES_OUT."""
        texts = [result.stdout, result.stderr, "\n".join(self.calls())] + self.given("create") + self.given("apply")
        texts += [p.read_text(errors="replace") for p in (self.tmp / "out").rglob("*") if p.is_file()]
        return "\n".join(texts)

    def secret_deleted(self):
        return any(call.startswith("delete secret perf-writes-token") for call in self.kubectl())

    def created_nothing(self):
        return not any(c.startswith(("create -f", "apply", "create secret")) for c in self.kubectl())


class Z2(Cluster):
    def test_a_run_copies_the_initial_values_before_the_pod_writes_and_passes(self):
        result = self.writes("z2", WRITE_RATE="2", WRITE_SECONDS="60")
        self.assertEqual(0, result.returncode, result.stdout + result.stderr)
        out = self.tmp / "out"
        self.assertEqual(SNAPSHOT, (out / "initial.json").read_bytes())
        calls = self.kubectl()
        permit = calls.index("exec job/" + self.jobs()[1]["metadata"]["name"] + " -- touch /w/permit")
        copied = calls.index("exec job/" + self.jobs()[1]["metadata"]["name"] + " -- cat /w/initial.json")
        checked = calls.index("exec job/" + self.jobs()[1]["metadata"]["name"] + " -- sha256sum /w/initial.json")
        self.assertLess(copied, checked)
        self.assertLess(checked, permit)
        self.assertIn("2 variants", result.stderr)
        for name in ("run-parameters.txt", "z2.log", "writes.json", "restore.json", "queue-before.log", "queue-after.log", "z2-job.json"):
            self.assertTrue((out / name).is_file(), name)
        params = (out / "run-parameters.txt").read_text()
        self.assertIn("settings= WRITE_RATE=2 WRITE_SECONDS=60", params)
        self.assertIn("finished=", params)

    def test_the_pod_writes_only_after_a_permit_and_never_without_one(self):
        script = (self.tmp / "out").joinpath("z2-pod.sh")
        self.writes("z2", WRITE_RATE="2")
        text = script.read_text()
        self.assertLess(text.index("writes-snapshot.js"), text.index("/w/permit"))
        self.assertLess(text.index("/w/permit"), text.index("writes.js >"))
        self.assertIn('if [ ! -e /w/permit ] || [ -e /w/refused ]; then echo "##FAILED permit', text)

    def test_initial_values_that_do_not_match_the_file_of_the_pod_refuse_the_writes(self):
        result = self.writes("z2", WRITE_RATE="2", STUB_SHA="wrong")
        self.assertEqual(1, result.returncode, result.stdout + result.stderr)
        state = self.tmp / "stub/state"
        self.assertFalse((state / "permit").exists())
        self.assertTrue((state / "refused").exists())
        self.assertIn("the initial values could not be copied or checked: no write was allowed", result.stderr)

    def test_initial_values_that_are_not_a_snapshot_refuse_the_writes(self):
        result = self.writes("z2", WRITE_RATE="2", STUB_SNAPSHOT_JSON='{"runId": "x", "variants": []}')
        self.assertEqual(1, result.returncode)
        self.assertFalse((self.tmp / "stub/state/permit").exists())
        self.assertTrue((self.tmp / "stub/state/refused").exists())

    def test_a_pod_that_never_wrote_its_initial_values_is_no_result(self):
        result = self.writes("z2", WRITE_RATE="2", STUB_SNAPSHOT="never")
        self.assertEqual(1, result.returncode)
        self.assertIn("the pod never wrote its initial values", result.stderr)

    def test_an_incomplete_restore_fails_and_says_how_to_resume_it(self):
        self.stub["STUB_RESULTS"] = json.dumps({**RESULTS, "restore.json": NOT_PASSED})
        result = self.writes("z2", WRITE_RATE="2")
        self.assertEqual(1, result.returncode)
        self.assertIn("restore: not passed: 2 variants differ from their initial values", result.stderr)
        self.assertIn("make -C infra/k8s writes-restore WRITES_INITIAL=" + str(self.tmp / "out/initial.json"), result.stderr)

    def test_a_run_refused_before_any_write_says_the_restore_is_not_confirmed_not_that_writes_were_made(self):
        # R5: the setup of writes.js throws before any write, so restore.json is missing; the hint must not claim changed values.
        self.stub["STUB_RESULTS"] = json.dumps({k: v for k, v in RESULTS.items() if k != "restore.json"})
        result = self.writes("z2", WRITE_RATE="2")
        self.assertEqual(1, result.returncode)
        self.assertIn("the restore is not confirmed", result.stderr)
        self.assertNotIn("the restore is not complete", result.stderr)
        self.assertIn("make -C infra/k8s writes-restore WRITES_INITIAL=" + str(self.tmp / "out/initial.json"), result.stderr)

    def test_an_unanswered_write_after_a_passed_restore_says_to_confirm_it_again_later(self):
        # A write without an answer may still be saved by the API after the restore checked the sample.
        unanswered = json.dumps({"verdict": {"passed": False, "reasons": ["1 writes without an answer or with a 5xx"]},
                                 "changes": {"unanswered": 1}})
        self.stub["STUB_RESULTS"] = json.dumps({**RESULTS, "writes.json": unanswered})
        result = self.writes("z2", WRITE_RATE="2")
        self.assertEqual(1, result.returncode)
        self.assertIn("restore: passed", result.stderr)
        self.assertIn("1 writes had no answer", result.stderr)
        self.assertIn("make -C infra/k8s writes-restore WRITES_INITIAL=" + str(self.tmp / "out/initial.json"), result.stderr)

    def test_a_passed_run_without_unanswered_writes_gives_no_hint(self):
        self.stub["STUB_RESULTS"] = json.dumps({**RESULTS, "writes.json": json.dumps(
            {"verdict": {"passed": True, "reasons": []}, "changes": {"unanswered": 0}})})
        result = self.writes("z2", WRITE_RATE="2")
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertNotIn("writes-restore WRITES_INITIAL", result.stderr)

    def test_the_writes_go_on_with_the_refresh_token_the_snapshot_renewed_and_it_never_leaves_the_pod(self):
        # The refresh token of make writes-token expires 15 min after its issue; the snapshot of a large sample takes longer, while
        # the session renewed in writes-snapshot.js lives on (Keycloak rotates the refresh token): writes.js starts with that one.
        result = self.writes("z2", WRITE_RATE="2")
        self.assertEqual(0, result.returncode, result.stderr)
        pod = (self.tmp / "out/z2-pod.sh").read_text()
        self.assertIn("SNAPSHOT_FILE=/w/initial.json REFRESH_FILE=/w/refresh k6 run", pod)
        refresh = pod.index('ADMIN_REFRESH_TOKEN="$(cat /w/refresh)"')
        self.assertLess(pod.index("[ -s /w/refresh ]"), pod.index(": > /w/snapshot-ready"), "no permit without the renewed token")
        self.assertLess(pod.index("rm -f /w/refresh"), pod.index("k6 run --quiet writes.js"))
        self.assertLess(refresh, pod.index("k6 run --quiet writes.js"))
        self.assertFalse(any("/w/refresh" in call for call in self.kubectl()), "the token is never copied out of the pod")

    def test_reads_of_the_store_run_beside_the_writes_and_are_split_into_the_windows_of_the_writes(self):
        self.stub["STUB_RESULTS"] = json.dumps({**RESULTS, "writes.json": WINDOWED, "reads.csv.gz": READS_CSV, "reads.json": "{}"})
        result = self.writes("z2", WRITE_RATE="2", READS_RATE="15", READS_BEFORE="90", READS_AFTER="60")
        self.assertEqual(0, result.returncode, result.stderr)
        pod = (self.tmp / "out/z2-pod.sh").read_text()
        start = pod.index("STEADY_RATE=15 CHECKOUT_VUS=0")
        self.assertLess(pod.index("##FAILED permit"), start, "the reads start only after the permit")
        self.assertIn("MIX=home:10,category:35,product:35,search:20", pod)
        self.assertIn("--out csv=/w/reads.csv.gz steady.js", pod[start:])
        # Its own summary divides by STEADY_SECONDS (the deadline of the Job), not by the time it read: it stays in the pod.
        self.assertIn("STEADY_RESULT=/tmp/reads.json", pod)
        self.assertFalse(any("reads.json" in call for call in self.kubectl()), self.kubectl())
        self.assertIn("STEADY_MAX_VUS=150", pod)
        self.assertLess(pod.index("sleep 90"), pod.index("k6 run --quiet writes.js"))
        self.assertLess(pod.index("k6 run --quiet writes.js"), pod.index("sleep 60"))
        self.assertLess(pod.index("sleep 60"), pod.index('kill -TERM "$reads"'))
        windows = json.loads((self.tmp / "out/reads-windows.json").read_text())
        self.assertEqual([2, 3, 2, 1], [windows[w]["requests"] for w in ("before", "during", "check_restore", "after")])
        self.assertEqual({"failed": 2, "status_5xx": 1, "no_answer": 1, "dropped_iterations": 2},
                         {k: windows["during"][k] for k in ("failed", "status_5xx", "no_answer", "dropped_iterations")})
        self.assertIn("reads", (self.tmp / "out/run-parameters.txt").read_text())

    def test_reads_without_a_result_fail_the_run_but_not_its_restore(self):
        self.stub["STUB_RESULTS"] = json.dumps({**RESULTS, "writes.json": WINDOWED})
        result = self.writes("z2", WRITE_RATE="2", READS_RATE="15")
        self.assertEqual(1, result.returncode, result.stderr)
        self.assertIn("the reads beside the writes have no result", result.stderr)
        self.assertNotIn("writes-restore", result.stderr)

    def test_a_mix_of_reads_that_writes_or_a_wrong_setting_is_refused_before_anything_is_created(self):
        for variables in ({"READS_RATE": "15", "READS_MIX": "cart:10,product:90"}, {"READS_RATE": "15", "READS_MIX": "product"},
                          {"READS_RATE": "x"}, {"READS_RATE": "15", "READS_BEFORE": "1.5"}, {"READS_RATE": "15", "READS_MIX": "home:10,"},
                          {"READS_RATE": "15", "READS_MIX": ",home:10"}, {"READS_RATE": "15", "READS_MIX": "home:10,,product:5"},
                          # the token of the snapshot must reach writes.js within the idle time of the realm (900 s)
                          {"READS_RATE": "15", "READS_BEFORE": "301"}):
            with self.subTest(variables=variables):
                shutil.rmtree(self.tmp / "stub")
                (self.tmp / "stub").mkdir()
                result = self.writes("z2", WRITE_RATE="2", **variables)
                self.assertEqual(2, result.returncode, result.stderr)
                self.assertTrue(self.created_nothing())
                self.assertTrue(self.secret_deleted())

    def test_the_resources_and_the_queues_are_sampled_while_the_pod_runs(self):
        result = self.writes("z2", WRITE_RATE="2")
        self.assertEqual(0, result.returncode, result.stderr)
        top = (self.tmp / "out/top.log").read_text()
        self.assertIn("pod-x 120m 300Mi", top)
        self.assertIn("node-x 120m 300Mi", top)
        self.assertIn("indexing  3", (self.tmp / "out/queues.log").read_text())
        self.assertIn("exec deploy/worker-commands -- timeout 20 php -d memory_limit=128M bin/console messenger:stats", self.kubectl())

    def test_the_deadline_of_the_k6_job_covers_every_stage_of_its_pod(self):
        self.stub["STUB_RESULTS"] = json.dumps({**RESULTS, "writes.json": WINDOWED, "reads.csv.gz": READS_CSV, "reads.json": "{}"})
        # The bounds of the stages: the start, the setup and maxDuration of writes-snapshot.js, the permit, the setup and maxDuration
        # of writes.js with its restore (load/writes.js, lib/restore.js), hold_results.
        def bound(seconds=60, freshness=120, write=60, check=120, sample=40, permit=300, reads=0):
            return 300 + 900 + 60 + permit + 600 + (seconds + freshness + write + check + 300 + check + 30 * sample) + 600 + reads
        for variables, expected in (
            ({}, bound()),
            # The reads beside the writes: their setup (5 min of lib/http.js), the time before and after the writes, their stop.
            ({"READS_RATE": "15", "READS_BEFORE": "90", "READS_AFTER": "60"}, bound(reads=300 + 90 + 60 + 60)),
            ({"READS_RATE": "15"}, bound(reads=300 + 120 + 120 + 60)),
            ({"WRITE_SECONDS": "1800", "WRITE_SAMPLE": "100", "CHECK_TIMEOUT_SECONDS": "600", "FRESHNESS_TIMEOUT_SECONDS": "30.5",
              "WRITE_TIMEOUT_SECONDS": "0.2", "WRITES_PERMIT_WAIT": "120"},
             bound(seconds=1800, freshness=31, write=1, check=600, sample=100, permit=120)),
        ):
            with self.subTest(variables=variables):
                for directory in ("out", "stub"):
                    shutil.rmtree(self.tmp / directory)
                    (self.tmp / directory).mkdir()
                result = self.writes("z2", WRITE_RATE="2", **variables)
                self.assertEqual(0, result.returncode, result.stderr)
                self.assertEqual(expected, self.jobs()[1]["spec"]["activeDeadlineSeconds"])
                self.assertGreater(expected, 3600, "above the former fixed limit")

    def test_the_bounds_of_the_deadline_are_those_of_the_k6_scripts(self):
        load = REPO / "load"
        script = (SCRIPTS / "writes.sh").read_text()
        for path, texts in (
            ("writes.js", ["number('WRITE_SECONDS', 60)", "number('FRESHNESS_TIMEOUT_SECONDS', 120)", "number('CHECK_TIMEOUT_SECONDS', 120)",
                           "Math.max(1, number('WRITE_TIMEOUT_SECONDS', 60))", "setupTimeout: '10m'",
                           "settings.checkTimeoutSeconds +\n  300 +\n  (settings.restore ? restoreBudgetSeconds"]),
            ("lib/write-sample.js", ["Math.floor(number('WRITE_SAMPLE', 40))"]),
            ("writes-snapshot.js", ["setupTimeout: '15m'", "maxDuration: '1m'"]),
            ("lib/http.js", ["setupTimeout: '5m'"]),
            ("lib/restore.js", ["return checkTimeoutSeconds + 30 * variants;"]),
            ("writes-restore.js", ["number('CHECK_TIMEOUT_SECONDS', 120)", "checkTimeoutSeconds) + 120}s"]),
        ):
            text = (load / path).read_text()
            for expected in texts:
                self.assertIn(expected, text, path)
        self.assertNotIn("setupTimeout", (load / "writes-restore.js").read_text(), "the setup of k6 is 60 s")
        for expected in ("setting_or WRITE_SECONDS 60", "setting_or FRESHNESS_TIMEOUT_SECONDS 120", "setting_or WRITE_TIMEOUT_SECONDS 60",
                         "setting_or CHECK_TIMEOUT_SECONDS 120", "setting_or WRITE_SAMPLE 40"):
            self.assertIn(expected, script)

    def test_an_interrupt_after_the_permit_keeps_the_job_and_says_how_to_resume(self):
        process = subprocess.Popen(["sh", str(SCRIPTS / "writes.sh")],
                                   env=self.environment(WRITES_PART="z2", WRITE_RATE="2", STUB_HOLD="-z2"),
                                   stdin=subprocess.PIPE, stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True)
        try:
            process.stdin.write("tak\n")
            process.stdin.flush()
            deadline = time.time() + 60
            while not (self.tmp / "stub/state/permit").exists() and time.time() < deadline:
                time.sleep(0.1)
            time.sleep(0.5)
            process.send_signal(signal.SIGINT)
            _, stderr = process.communicate(timeout=60)
        finally:
            process.kill()
        self.assertNotEqual(0, process.returncode)
        z2 = self.jobs()[1]["metadata"]["name"]
        deletions = [c for c in self.kubectl() if c.startswith("delete ") and not c.startswith("delete secret")]
        self.assertEqual(1, len(deletions), self.kubectl())
        self.assertNotIn(z2, deletions[0])
        self.assertIn("-queue-before", deletions[0])
        self.assertIn(f"the Job {z2} still writes", stderr)
        self.assertIn("make -C infra/k8s writes-restore WRITES_INITIAL=" + str(self.tmp / "out/initial.json"), stderr)
        self.assertTrue(self.secret_deleted())

    def test_an_interrupt_before_the_permit_deletes_everything_without_a_restore(self):
        process = subprocess.Popen(["sh", str(SCRIPTS / "writes.sh")],
                                   env=self.environment(WRITES_PART="z2", WRITE_RATE="2", STUB_HOLD="-z2", STUB_SNAPSHOT="never"),
                                   stdin=subprocess.PIPE, stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True)
        try:
            process.stdin.write("tak\n")
            process.stdin.flush()
            deadline = time.time() + 60
            while not any(c.startswith("get pods") for c in self.kubectl()) and time.time() < deadline:
                time.sleep(0.1)
            time.sleep(0.5)
            process.send_signal(signal.SIGINT)
            _, stderr = process.communicate(timeout=60)
        finally:
            process.kill()
        z2 = self.jobs()[1]["metadata"]["name"]
        self.assertTrue(any(c.startswith("delete ") and z2 in c for c in self.kubectl()), self.kubectl())
        self.assertNotIn("writes-restore", stderr)

    def test_the_k6_job_is_the_template_of_load_with_a_reference_to_the_token(self):
        self.writes("z2", WRITE_RATE="2")
        job = self.jobs()[1]
        self.assertEqual("perf-writes", job["metadata"]["labels"]["app.kubernetes.io/name"])
        self.assertNotIn("ownerReferences", job["metadata"])
        pod = job["spec"]["template"]["spec"]
        self.assertFalse(pod["automountServiceAccountToken"])
        container = pod["containers"][0]
        self.assertEqual(TEMPLATES["load"]["spec"]["template"]["spec"]["containers"][0]["resources"], container["resources"])
        self.assertEqual(["sh", "/m/run.sh"], container["command"])
        token = [e for e in container["env"] if e["name"] == "ADMIN_REFRESH_TOKEN"]
        self.assertEqual([{"name": "ADMIN_REFRESH_TOKEN", "valueFrom": {"secretKeyRef": {"name": "perf-writes-token", "key": "refresh"}}}], token)

    def test_the_secret_is_deleted_once_the_pod_runs_and_at_the_end(self):
        result = self.writes("z2", WRITE_RATE="2")
        calls = self.kubectl()
        deletions = [i for i, c in enumerate(calls) if c.startswith("delete secret perf-writes-token")]
        first_pod = next(i for i, c in enumerate(calls) if c.startswith("get pods"))
        self.assertEqual(2, len(deletions), calls)
        self.assertEqual(first_pod + 1, deletions[0])
        self.assertIn("the Secret perf-writes-token is deleted", result.stderr)


# A kcadm of the account pod: the clients of the realm are lines of $FAKE/clients; FAKE_KCADM chooses a failure.
FAKE_KCADM = r"""#!/bin/sh
echo "$*" >> "$FAKE/calls"
case "$1 $2" in
  "config credentials") exit 0 ;;
  "get clients")
    [ "$FAKE_KCADM" != get-fails ] || { echo "HTTP 503" >&2; exit 1; }
    cat "$FAKE/clients" 2> /dev/null; exit 0 ;;
  "create clients") cat > /dev/null; echo id-new >> "$FAKE/clients"; exit 0 ;;
  "add-roles -r") exit 0 ;;
esac
case "$1 $2" in
  "delete clients/"*)
    [ "$FAKE_KCADM" = delete-ignored ] || { grep -v "^${2#clients/}\$" "$FAKE/clients" > "$FAKE/left" || true; mv "$FAKE/left" "$FAKE/clients"; }
    exit 0 ;;
  "get clients/"*) printf 'S3CR3T\r\n'; exit 0 ;;
esac
echo "fake kcadm: unexpected $*" >&2
exit 3
"""


class AccountPodScript(unittest.TestCase):
    """The script of the account pod (writes-account.sh, account_pod_script) against a fake kcadm."""

    def setUp(self):
        self.tmp = pathlib.Path(tempfile.mkdtemp())
        self.addCleanup(shutil.rmtree, self.tmp)
        script = subprocess.run(["sh", "-c", f". {SCRIPTS / 'writes-account.sh'}; account_pod_script"],
                                capture_output=True, text=True, check=True).stdout
        (self.tmp / "account.sh").write_text(script)
        (self.tmp / "kcadm").write_text(FAKE_KCADM)
        (self.tmp / "kcadm").chmod(0o755)

    def run_pod(self, action, clients=(), failure=""):
        (self.tmp / "clients").write_text("".join(c + "\n" for c in clients))
        environment = {"PATH": os.environ["PATH"], "FAKE": str(self.tmp), "KCADM": str(self.tmp / "kcadm"),
                       "FAKE_KCADM": failure, "KC_BOOTSTRAP_ADMIN_PASSWORD": "pw"}
        return subprocess.run(["sh", str(self.tmp / "account.sh"), action], capture_output=True, text=True, env=environment)

    def clients(self):
        return (self.tmp / "clients").read_text().split()

    def test_delete_removes_every_client_and_passes(self):
        result = self.run_pod("delete", ["id-a", "id-b"])
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual([], self.clients())

    def test_delete_without_a_client_passes(self):
        self.assertEqual(0, self.run_pod("delete").returncode)

    def test_a_listing_that_fails_is_no_deletion(self):
        for action in ("delete", "create"):
            with self.subTest(action=action):
                result = self.run_pod(action, ["id-a"], "get-fails")
                self.assertNotEqual(0, result.returncode)
                self.assertEqual("", result.stdout)

    def test_a_client_still_there_after_its_deletion_fails(self):
        result = self.run_pod("delete", ["id-a"], "delete-ignored")
        self.assertEqual(1, result.returncode)
        self.assertIn("still there", result.stderr)

    def test_create_replaces_an_old_client_and_prints_only_the_secret(self):
        result = self.run_pod("create", ["id-old"])
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual("S3CR3T", result.stdout)
        self.assertEqual(["id-new"], self.clients())
        calls = (self.tmp / "calls").read_text()
        self.assertIn("delete clients/id-old -r backoffice", calls)
        self.assertIn("add-roles -r backoffice --uusername service-account-perf-writes --rolename admin", calls)
        self.assertNotIn("pw", calls, "the password only in KC_CLI_PASSWORD")


class Account(Cluster):
    """WRITES_AUTH=account: a temporary client perf-writes instead of the owner's login."""

    def test_the_run_creates_the_client_after_tak_and_the_queues_and_deletes_it_at_the_end(self):
        result = self.writes("z2", WRITE_RATE="2", WRITES_AUTH="account", STUB_SECRET="none")
        self.assertEqual(0, result.returncode, result.stdout + result.stderr)
        calls = self.kubectl()
        create = next(i for i, c in enumerate(calls) if c.startswith("exec perf-writes-account-") and c.endswith("create"))
        delete = next(i for i, c in enumerate(calls) if c.startswith("exec perf-writes-account-") and c.endswith("delete"))
        queues = next(i for i, c in enumerate(calls) if c.startswith("create -f"))
        z2 = next(i for i, c in enumerate(calls) if c.startswith("create -f") and i > create)
        self.assertLess(queues, create, "the client only after the check of the queues")
        self.assertLess(create, z2)
        self.assertLess(max(i for i, c in enumerate(calls) if c.startswith("get job")), delete, "deleted after the run")
        self.assertEqual(CLIENT_SECRET, (self.tmp / "stub/state/secret").read_text())
        self.assertIn("create secret generic perf-writes-token --from-file=client-secret=/dev/stdin", calls)
        self.assertIn("the temporary client perf-writes is deleted", result.stderr)

    def test_the_pod_gets_the_client_secret_and_no_refresh_token(self):
        self.writes("z2", WRITE_RATE="2", WRITES_AUTH="account")
        container = self.jobs()[1]["spec"]["template"]["spec"]["containers"][0]
        names = [e["name"] for e in container["env"]]
        self.assertNotIn("ADMIN_REFRESH_TOKEN", names)
        self.assertIn({"name": "ADMIN_CLIENT_SECRET", "valueFrom": {"secretKeyRef": {"name": "perf-writes-token", "key": "client-secret"}}},
                      container["env"])
        pod = (self.tmp / "out/z2-pod.sh").read_text()
        self.assertNotIn("ADMIN_REFRESH_TOKEN", pod)
        self.assertNotIn("[ -s /w/refresh ]", pod)

    def test_the_client_secret_is_never_written_anywhere(self):
        result = self.writes("z2", WRITE_RATE="2", WRITES_AUTH="account")
        self.assertNotIn(CLIENT_SECRET, self.everything(result))
        visible = "\n".join([result.stdout, result.stderr] + self.calls() + self.given("apply") + self.given("create"))
        self.assertNotIn(CLIENT_SECRET, visible)
        self.assertNotIn(CLIENT_SECRET, "".join(p.read_text(errors="replace") for p in (self.tmp / "out").rglob("*") if p.is_file()))

    def test_the_account_pod_has_no_token_of_the_cluster_and_the_admin_password_only_from_the_secret(self):
        self.writes("z2", WRITE_RATE="2", WRITES_AUTH="account")
        pods = [m for m in self.given("apply") if "kind: Pod" in m and "perf-writes-account-" in m]
        self.assertTrue(pods)
        for pod in pods:
            self.assertIn("automountServiceAccountToken: false", pod)
            self.assertIn("secretRef: {name: shop-secrets}", pod)
            self.assertIn("image: quay.io/keycloak/keycloak:26.8.2", pod)
        script = next(m for m in self.given("apply") if "account.sh: |" in m)
        self.assertIn('"serviceAccountsEnabled": true', script)
        self.assertIn('"included.custom.audience": "backoffice-api"', script)
        self.assertIn("--rolename admin", script)

    def test_a_client_that_cannot_be_created_refuses_before_any_write_and_is_deleted(self):
        result = self.writes("z2", WRITE_RATE="2", WRITES_AUTH="account", STUB_ACCOUNT="create-fails")
        self.assertEqual(1, result.returncode)
        self.assertIn("could not be created", result.stderr)
        self.assertEqual(1, len(self.jobs()), "only the check of the queues, no k6 Job")
        self.assertTrue(any(c.startswith("exec perf-writes-account-") and c.endswith("delete") for c in self.kubectl()))
        self.assertTrue(self.secret_deleted())

    def test_a_deletion_that_is_not_confirmed_fails_the_run_and_says_how_to_delete(self):
        result = self.writes("z2", WRITE_RATE="2", WRITES_AUTH="account", STUB_ACCOUNT="delete-fails")
        self.assertEqual(1, result.returncode)
        self.assertIn("make -C infra/k8s writes-account-delete", result.stderr)

    def interrupted(self, when, **variables):
        process = subprocess.Popen(["sh", str(SCRIPTS / "writes.sh")],
                                   env=self.environment(WRITES_PART="z2", WRITE_RATE="2", WRITES_AUTH="account", **variables),
                                   stdin=subprocess.PIPE, stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True)
        try:
            process.stdin.write("tak\n")
            process.stdin.flush()
            deadline = time.time() + 60
            while not (self.tmp / "stub/state" / when).exists() and time.time() < deadline:
                time.sleep(0.1)
            time.sleep(0.5)
            process.send_signal(signal.SIGINT)
            _, stderr = process.communicate(timeout=60)
        finally:
            process.kill()
        self.assertNotEqual(0, process.returncode)
        return stderr

    def test_an_interrupt_while_the_client_is_made_deletes_the_client_its_pod_and_the_secret(self):
        stderr = self.interrupted("account.create", STUB_ACCOUNT="create-slow")
        calls = self.kubectl()
        made = next(c.split()[1] for c in calls if c.startswith("exec perf-writes-account-") and c.endswith("create"))
        self.assertIn(f"delete pod {made} --ignore-not-found --wait=false", calls)
        self.assertIn(f"delete configmap {made} --ignore-not-found", calls)
        self.assertTrue(any(c.startswith("exec perf-writes-account-") and c.endswith("delete") for c in calls), calls)
        self.assertEqual(1, len(self.jobs()), "no k6 Job")
        self.assertTrue(self.secret_deleted())
        self.assertIn("the temporary client perf-writes is deleted", stderr)

    def test_an_interrupt_after_the_permit_keeps_the_client_for_the_kept_job(self):
        stderr = self.interrupted("permit", STUB_HOLD="-z2")
        self.assertFalse(any(c.startswith("exec perf-writes-account-") and c.endswith("delete") for c in self.kubectl()), self.kubectl())
        self.assertIn("the temporary client perf-writes stays for the kept Job", stderr)
        self.assertIn("make -C infra/k8s writes-account-delete", stderr)
        self.assertIn("make -C infra/k8s writes-restore WRITES_AUTH=account", stderr)

    def test_without_tak_or_with_a_wrong_mode_no_client_is_made(self):
        for answer, variables, code in (("nie\n", {}, 1), ("tak\n", {"WRITES_AUTH": "login"}, 2)):
            with self.subTest(answer=answer, **variables):
                for path in (self.tmp / "stub").rglob("*"):
                    if path.is_file():
                        path.unlink()
                result = self.writes("z2", answer=answer, WRITE_RATE="2", **{"WRITES_AUTH": "account", **variables})
                self.assertEqual(code, result.returncode, result.stderr)
                self.assertFalse(any("perf-writes-account-" in c for c in self.kubectl()), self.kubectl())

    def test_the_restore_uses_the_account_too(self):
        initial = self.tmp / "initial.json"
        initial.write_bytes(SNAPSHOT)
        result = self.writes("restore", WRITES_INITIAL=str(initial), WRITES_AUTH="account", STUB_SECRET="none")
        self.assertEqual(0, result.returncode, result.stdout + result.stderr)
        job = next(j for j in self.jobs() if j["metadata"]["name"].endswith("-restore"))
        container = job["spec"]["template"]["spec"]["containers"][0]
        self.assertIn("ADMIN_CLIENT_SECRET", [e["name"] for e in container["env"]])
        self.assertTrue(any(c.startswith("exec perf-writes-account-") and c.endswith("delete") for c in self.kubectl()))

    def test_the_delete_target_deletes_the_client_and_the_secret(self):
        result = subprocess.run(["sh", str(SCRIPTS / "writes-account-delete.sh")], env=self.environment(),
                                capture_output=True, text=True, timeout=120)
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertTrue(self.secret_deleted())
        self.assertTrue(any(c.startswith("exec perf-writes-account-") and c.endswith("delete") for c in self.kubectl()))
        failed = subprocess.run(["sh", str(SCRIPTS / "writes-account-delete.sh")], env=self.environment(STUB_ACCOUNT="delete-fails"),
                                capture_output=True, text=True, timeout=120)
        self.assertEqual(1, failed.returncode)

    def test_the_delete_target_refuses_while_a_job_of_writes_runs(self):
        self.fixtures["jobs"] = {"items": [{"metadata": {"name": "perf-writes-z2-20261130220000-z2"}, "status": {"active": 1}}]}
        result = subprocess.run(["sh", str(SCRIPTS / "writes-account-delete.sh")], env=self.environment(),
                                capture_output=True, text=True, timeout=120)
        self.assertEqual(1, result.returncode, result.stderr)
        self.assertIn("still runs", result.stderr)
        self.assertFalse(any(c.startswith(("exec ", "delete ", "apply")) for c in self.kubectl()), self.kubectl())


class Refusals(Cluster):
    def assert_refused(self, result, message):
        self.assertEqual(1, result.returncode, result.stdout + result.stderr)
        self.assertIn(message, result.stderr)
        self.assertTrue(self.created_nothing(), self.kubectl())

    def test_no_secret_old_or_empty_refuses_and_deletes_it(self):
        for case, message in (("none", "there is no Secret perf-writes-token"), ("old", "more than 300 s"), ("empty", "is empty")):
            with self.subTest(case=case):
                (self.tmp / "stub/docker.log").unlink(missing_ok=True)
                self.assert_refused(self.writes("z2", WRITE_RATE="2", STUB_SECRET=case), message)
                self.assertTrue(self.secret_deleted())

    def test_active_jobs_refuse(self):
        self.fixtures["jobs"] = {"items": [{"metadata": {"name": "reindex-29123"}, "status": {}},
                                           {"metadata": {"name": "queue-check-29124", "ownerReferences": [{"kind": "CronJob", "name": "queue-check"}]},
                                            "status": {}}]}
        result = self.writes("z2", WRITE_RATE="2")
        self.assert_refused(result, "Jobs are active in the namespace shop: reindex-29123")
        self.assertNotIn("queue-check-29124", result.stderr)
        self.assertTrue(self.secret_deleted())

    def test_without_tak_nothing_runs(self):
        for answer in ("nie\n", "", "TAK\n"):
            with self.subTest(answer=answer):
                result = self.writes("z2", answer=answer, WRITE_RATE="2")
                self.assert_refused(result, "not confirmed")
                self.assertIn("Z2: price changes", result.stdout)
                self.assertTrue(self.secret_deleted())
                self.assertEqual([], list((self.tmp / "out").iterdir()))

    def test_unhealthy_queues_before_the_run_refuse(self):
        result = self.writes("z2", WRITE_RATE="2", STUB_QUEUE="unhealthy")
        self.assertEqual(1, result.returncode)
        self.assertIn("the queues are not healthy before the run", result.stderr)
        self.assertEqual(1, len(self.jobs()), "only the Job of the queue check")
        self.assertTrue(self.secret_deleted())

    def test_wrong_arguments_change_nothing_but_delete_the_secret(self):
        for variables, message in (
            ({"WRITE_RATE": ""}, "WRITE_RATE must be a number"),
            ({"WRITE_RATE": "2;id"}, "WRITE_RATE must be a number"),
            ({"WRITE_RATE": "2", "WRITE_SECONDS": "60 x"}, "WRITE_SECONDS must be a number"),
            ({"WRITE_RATE": "2", "WRITES_OUT": str(K8S)}, "outside the repository"),
        ):
            with self.subTest(variables=variables):
                (self.tmp / "stub/docker.log").unlink(missing_ok=True)
                result = self.writes("z2", **variables)
                self.assertEqual(2, result.returncode, result.stderr)
                self.assertIn(message, result.stderr)
                self.assertEqual(["delete secret perf-writes-token --ignore-not-found"], self.kubectl())

    def test_an_unknown_part_is_refused_without_a_call(self):
        result = self.writes("z3")
        self.assertEqual(2, result.returncode)
        self.assertEqual([], self.calls())

    def test_an_interrupt_at_the_question_deletes_the_secret(self):
        process = subprocess.Popen(["sh", str(SCRIPTS / "writes.sh")], env=self.environment(WRITES_PART="z2", WRITE_RATE="2"),
                                   stdin=subprocess.PIPE, stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True)
        try:
            deadline = time.time() + 60
            while not any(c.startswith("get jobs") for c in self.kubectl()) and time.time() < deadline:
                time.sleep(0.1)
            time.sleep(0.5)
            process.send_signal(signal.SIGINT)
            process.communicate(timeout=60)
        finally:
            process.kill()
        self.assertNotEqual(0, process.returncode)
        self.assertTrue(self.secret_deleted(), self.kubectl())
        self.assertTrue(self.created_nothing())


class Restore(Cluster):
    def initial(self, content=SNAPSHOT):
        path = self.tmp / "initial.json"
        path.write_bytes(content)
        return str(path)

    def test_the_restore_takes_the_initial_values_into_its_pod_and_passes(self):
        result = self.writes("restore", WRITES_INITIAL=self.initial())
        self.assertEqual(0, result.returncode, result.stdout + result.stderr)
        self.assertIn("restore of the Z2 run", result.stdout)
        self.assertIn(hashlib.sha256(SNAPSHOT).hexdigest(), result.stdout)
        config = self.given("apply")[0]
        self.assertIn("load.tgz", config)
        self.assertIn("WRITE_SNAPSHOT=/tmp/l/load/initial.json", (self.tmp / "out/restore-pod.sh").read_text())
        self.assertFalse((self.tmp / "out/initial.json").exists(), "the initial values of a restore are not copied again")

    def test_the_deadline_of_the_restore_job_covers_every_stage_of_its_pod(self):
        result = self.writes("restore", WRITES_INITIAL=self.initial(), CHECK_TIMEOUT_SECONDS="600")
        self.assertEqual(0, result.returncode, result.stderr)
        # The start, the setup of k6 (60), maxDuration of writes-restore.js (lib/restore.js: check + 30 a variant, + 120), hold_results.
        self.assertEqual(300 + 60 + (600 + 30 * 2 + 120) + 600, self.jobs()[1]["spec"]["activeDeadlineSeconds"])

    def test_initial_values_that_cannot_be_restored_from_are_refused(self):
        for content in (b"", b"{", b'{"runId": "x", "variants": [{"variantId": "v"}]}'):
            with self.subTest(content=content):
                result = self.writes("restore", WRITES_INITIAL=self.initial(content))
                self.assertEqual(2, result.returncode, result.stderr)
                self.assertTrue(self.created_nothing())

    def test_a_failed_restore_says_how_to_resume_it(self):
        self.stub["STUB_RESULTS"] = json.dumps({**RESULTS, "restore.json": NOT_PASSED})
        path = self.initial()
        result = self.writes("restore", WRITES_INITIAL=path)
        self.assertEqual(1, result.returncode)
        self.assertIn("writes-restore WRITES_INITIAL=" + path, result.stderr)


class Z1(Cluster):
    def test_a_run_checks_the_orders_the_queues_and_the_index(self):
        result = self.writes("z1", STEADY_RATE="0.5", CHECKOUT_VUS="2", STEADY_SECONDS="60", WRITES_EXPIRY_WAIT="600")
        self.assertEqual(0, result.returncode, result.stdout + result.stderr)
        out = self.tmp / "out"
        self.assertEqual(f"{PRODUCT} rower-gorski-29\n", (out / "ordered.txt").read_text())
        self.assertEqual("", (out / "violations-new.txt").read_text())
        names = [job["metadata"]["name"].split("-z1-", 1)[1].split("-", 1)[1] for job in self.jobs()]
        self.assertEqual(["queue-before", "verify-before", "steady", "verify-after", "queue-after", "index-check"], names)
        after = self.jobs()[3]["spec"]["template"]["spec"]["containers"][0]["command"][2]
        self.assertIn("--wait-load-orders=600", after)
        self.assertIn("LOG_ORDERED=1", (out / "z1-pod.sh").read_text())
        self.assertFalse(self.secret_deleted(), "z1 has no token")
        self.assertNotIn("ADMIN_REFRESH_TOKEN", json.dumps(self.jobs()))

    def test_only_the_violations_new_after_the_run_fail_it(self):
        old = "orders: 3 orders without a payment"
        new = "orders: order load-17 has a line without a variant"
        result = self.writes("z1", STEADY_RATE="0.5", CHECKOUT_VUS="2", STUB_VERIFY_BEFORE=violations(old),
                             STUB_VERIFY_AFTER=violations(old, new))
        self.assertEqual(1, result.returncode, result.stdout + result.stderr)
        self.assertEqual(new + "\n", (self.tmp / "out/violations-new.txt").read_text())
        self.assertIn("1 new violations of demo-data:verify", result.stderr)

    def test_the_same_violations_before_and_after_pass(self):
        old = "orders: 3 orders without a payment"
        result = self.writes("z1", STEADY_RATE="0.5", CHECKOUT_VUS="2", STUB_VERIFY_BEFORE=violations(old),
                             STUB_VERIFY_AFTER=violations(old))
        self.assertEqual(0, result.returncode, result.stdout + result.stderr)

    def test_a_check_without_a_result_before_the_run_refuses_it(self):
        result = self.writes("z1", STEADY_RATE="0.5", CHECKOUT_VUS="2", STUB_VERIFY_BEFORE="PHP Fatal error\n##VERIFY exit=255\n")
        self.assertEqual(1, result.returncode)
        self.assertIn("demo-data:verify gave no result before the run", result.stderr)
        self.assertFalse(any("-steady" in json.dumps(job["metadata"]) for job in self.jobs()), "no order was placed")

    def test_a_run_of_k6_below_the_rate_is_no_measurement(self):
        logs = dict(RUN_LOGS, steady=RUN_LOGS["steady"].replace("##K6 steady exit=0", "##K6 steady exit=99"))
        self.stub["STUB_RUN_LOGS"] = json.dumps(logs)
        result = self.writes("z1", STEADY_RATE="0.5", CHECKOUT_VUS="2")
        self.assertEqual(1, result.returncode)
        self.assertIn("steady.js is no measurement at the rate", result.stderr)
        self.assertTrue((self.tmp / "out/verify-after.log").is_file(), "the checks run whatever k6 did")

    def test_a_log_of_steady_that_is_not_whole_fails_the_index_check_of_the_ordered_products(self):
        result = self.writes("z1", STEADY_RATE="0.5", CHECKOUT_VUS="2", STUB_NOT_READY="steady")
        self.assertEqual(1, result.returncode, result.stdout + result.stderr)
        self.assertIn("is not whole", result.stderr)
        self.assertTrue((self.tmp / "out/verify-after.log").is_file(), "the checks still run")

    def test_a_check_that_cannot_be_created_after_the_run_fails_it_and_the_other_checks_still_run(self):
        for name in ("-verify-after", "-steady"):
            with self.subTest(name=name):
                for directory in ("out", "stub"):
                    shutil.rmtree(self.tmp / directory)
                    (self.tmp / directory).mkdir()
                result = self.writes("z1", STEADY_RATE="0.5", CHECKOUT_VUS="2", STUB_CREATE_FAIL=name)
                self.assertEqual(1, result.returncode, result.stdout + result.stderr)
                names = [json.loads(m)["metadata"]["name"] for m in self.given("create")]
                self.assertTrue(any(n.endswith("-queue-after") for n in names), names)
                self.assertTrue(any(n.endswith("-verify-after") for n in names), names)
                self.assertIn("could not be created" if name == "-steady" else "demo-data:verify gave no result after the run", result.stderr)

    def test_without_the_test_identities_nothing_starts_and_no_value_is_printed(self):
        for env in ({"MAILER_DSN": BREVO}, {"PAYMENT_PROVIDER_BASE_URL": "https://secure.payu.com"}, {"PAYMENT_WEBHOOK_BASE_URL": None},
                    {"cron": {"MAILER_DSN": BREVO}}):
            with self.subTest(env=env):
                (self.tmp / "stub/docker.log").unlink(missing_ok=True)
                self.fixtures["deployments"] = deployments(**env)
                result = self.writes("z1", STEADY_RATE="0.5", CHECKOUT_VUS="2")
                self.assertEqual(1, result.returncode, result.stderr)
                self.assertIn("test identities (R9)", result.stderr)
                self.assertNotIn("BREVO-SECRET-VALUE", result.stdout + result.stderr)
                self.assertNotIn("payu", result.stdout + result.stderr)
                self.assertTrue(self.created_nothing())
                self.assertFalse(any(c.startswith("get jobs") for c in self.kubectl()), "refused before anything else")


class Boundaries(Cluster):
    """R1, R2, R3 over the runs of every part."""

    def runs(self):
        initial = self.tmp / "initial.json"
        initial.write_bytes(SNAPSHOT)
        yield "z2", self.writes("z2", WRITE_RATE="2")
        yield "restore", self.writes("restore", WRITES_INITIAL=str(initial))
        yield "z1", self.writes("z1", STEADY_RATE="0.5", CHECKOUT_VUS="2")

    def test_every_address_is_inside_the_cluster_and_the_shop_stays_closed(self):
        for part, result in self.runs():
            with self.subTest(part=part):
                self.assertEqual(0, result.returncode, result.stderr)
                given = "\n".join(self.given("create") + self.given("apply"))
                scripts = "\n".join(p.read_text() for p in (self.tmp / "out").glob("*-pod.sh"))
                for text in (given, scripts):
                    self.assertNotIn("worf.pl", text)
                    self.assertNotIn("KEYCLOAK_HOST", text)
                self.assertIn("export API_URL=http://api KEYCLOAK_URL=http://keycloak:8080", scripts)
                lowered = "\n".join(self.kubectl()).lower()
                self.assertNotIn("networkpolicy", lowered)
                self.assertNotIn("ingress", lowered)
            for path in (self.tmp / "out").iterdir():
                path.unlink()

    def test_only_objects_of_the_run_are_created_and_deleted(self):
        for part, result in self.runs():
            with self.subTest(part=part):
                self.assertEqual(0, result.returncode, result.stderr)
        for call in self.kubectl():
            verb = call.split()[0]
            self.assertIn(verb, ("get", "create", "apply", "delete", "exec", "logs", "top"), call)
            if verb == "delete":
                targets = call.split()[1:]
                self.assertTrue(targets[:2] == ["secret", "perf-writes-token"]
                                or all(t.startswith(("job/perf-writes-", "configmap/perf-writes-", "--")) for t in targets), call)
            if verb == "exec":
                # Its own pods, and the reading of the queues in worker-commands only.
                self.assertTrue(call.split()[1].startswith("job/perf-writes-")
                                or call == "exec deploy/worker-commands -- timeout 20 php -d memory_limit=128M bin/console messenger:stats", call)
        for job in self.jobs():
            self.assertTrue(job["metadata"]["name"].startswith("perf-writes-"), job["metadata"]["name"])

    def test_the_token_is_never_written_anywhere(self):
        for part, result in self.runs():
            with self.subTest(part=part):
                self.assertNotIn(TOKEN, self.everything(result))


class Token(Cluster):
    def login(self, lines=f"anna\n{PASSWORD}\n{TOTP}\n", **variables):
        tty = self.tmp / "tty"
        tty.write_text(lines)
        return subprocess.run(["sh", str(SCRIPTS / "writes-token.sh")], env=self.environment(**{"WRITES_TTY": str(tty), **variables}),
                              capture_output=True, text=True, timeout=120)

    def test_the_lines_go_to_the_pod_and_the_token_to_the_secret_and_nowhere_else(self):
        result = self.login()
        self.assertEqual(0, result.returncode, result.stdout + result.stderr)
        state = self.tmp / "stub/state"
        self.assertEqual(f"anna\n{PASSWORD}\n{TOTP}\n", (state / "login-stdin").read_text())
        self.assertEqual(TOKEN + "\n", (state / "secret").read_text())
        visible = "\n".join([result.stdout, result.stderr] + self.calls() + self.given("apply"))
        for secret in (PASSWORD, TOTP, TOKEN):
            self.assertNotIn(secret, visible)
        self.assertIn("Secret perf-writes-token is ready", result.stdout)

    def test_the_login_pod_reaches_keycloak_inside_the_cluster_with_the_public_host(self):
        self.login()
        login = next(c for c in self.kubectl() if "/m/panel_token.py" in c)
        self.assertIn("--via http://keycloak:8080", login)
        self.assertIn("--keycloak https://auth.worf.pl", login)
        self.assertIn("--credentials-stdin --refresh-only", login)
        pod = self.given("apply")[1]
        self.assertIn("automountServiceAccountToken: false", pod)
        self.assertIn("enableServiceLinks: false", pod)

    def test_a_failed_login_deletes_the_secret_and_the_pod(self):
        result = self.login(STUB_LOGIN="fail")
        self.assertEqual(1, result.returncode)
        self.assertIn("the login failed", result.stderr)
        calls = self.kubectl()
        self.assertTrue(any(c.startswith("delete pod perf-writes-login-") for c in calls))
        self.assertTrue(any(c.startswith("delete configmap perf-writes-login-") for c in calls))
        last_create = max(i for i, c in enumerate(calls) if c.startswith("create secret"))
        self.assertTrue(any(c.startswith("delete secret") for c in calls[last_create:]), calls)
        self.assertNotIn(PASSWORD, result.stdout + result.stderr)

    def test_without_a_terminal_nothing_is_created(self):
        result = self.login(WRITES_TTY=str(self.tmp / "missing"))
        self.assertEqual(2, result.returncode)
        self.assertEqual([], self.calls())


def lib(snippet, *args):
    return subprocess.run(["sh", "-c", f". {SCRIPTS / 'writes-lib.sh'}\n{snippet}", "sh", *args], capture_output=True, text=True)


class Lib(unittest.TestCase):
    def file(self, text):
        handle = tempfile.NamedTemporaryFile("w", suffix=".log", delete=False)
        self.addCleanup(os.unlink, handle.name)
        handle.write(text)
        handle.close()
        return handle.name

    def test_the_state_of_a_check(self):
        for text, state in (
            (CONSISTENT, "consistent"),
            (violations("a"), "violations"),
            ("##VERIFY exit=0\n", "error"),
            ("##VERIFY exit=1\nUnknown option --load-orders\n", "error"),
            ("##VERIFY exit=255\n [OK] the generated data is consistent\n", "error"),
            (" [OK] the generated data is consistent\n", "error"),
            ("", "error"),
        ):
            with self.subTest(text=text):
                self.assertEqual(state, lib('verify_state "$1"', self.file(text)).stdout.strip())

    def test_new_violations_are_the_lines_not_there_before_exactly(self):
        before = self.file(violations("a: 3 orders", "b: x"))
        after = self.file(violations("b: x", "a: 4 orders", "c: y", "c: y"))
        self.assertEqual(["a: 4 orders", "c: y"], lib('new_violations "$1" "$2"', before, after).stdout.split("\n")[:-1])
        self.assertEqual("", lib('new_violations "$1" "$1"', before).stdout)

    def test_the_ordered_products_each_once(self):
        log = self.file(RUN_LOGS["steady"] * 2 + 'msg="ordered-product nope"\n')
        self.assertEqual(f"{PRODUCT} rower-gorski-29\n", lib('ordered_products "$1"', log).stdout)

    def test_the_exit_code_of_a_marker(self):
        log = self.file("##WRITES exit=3\n##WRITES exit=0\n##RESTORE exit=1\n")
        self.assertEqual("0", lib('marker_exit "$1" WRITES', log).stdout.strip())
        self.assertEqual("", lib('marker_exit "$1" INDEX', log).stdout.strip())


class Check(unittest.TestCase):
    def test_identities_need_the_values_of_the_cluster_as_plain_values(self):
        self.assertEqual([], writes_check.identity_problems(deployments()["items"]))
        secret = deployments()
        secret["items"][1]["spec"]["template"]["spec"]["containers"][0]["env"][0] = {"name": "MAILER_DSN", "valueFrom": {"secretKeyRef": {}}}
        self.assertEqual(["worker-commands/worker: MAILER_DSN is not the one of the cluster"], writes_check.identity_problems(secret["items"]))
        # A plain value of env wins over envFrom (Kubernetes), so the secret of the chart beside it changes nothing; a variable
        # that only envFrom could set is not one of the cluster.
        from_env = deployments()
        api = from_env["items"][0]["spec"]["template"]["spec"]["containers"][0]
        api["envFrom"] = [{"secretRef": {"name": "x"}}]
        self.assertEqual([], writes_check.identity_problems(from_env["items"]))
        api["env"] = [item for item in api["env"] if item["name"] != "MAILER_DSN"]
        self.assertEqual(["api/api: MAILER_DSN is not the one of the cluster"], writes_check.identity_problems(from_env["items"]))
        self.assertEqual(["order-expiry/order-expiry: MAILER_DSN is not the one of the cluster"],
                         writes_check.identity_problems(deployments(cron={"MAILER_DSN": BREVO})["items"]))
        init = deployments()
        init["items"][1]["spec"]["template"]["spec"]["initContainers"] = [dict(api_container(MAILER_DSN=BREVO), name="migrate")]
        self.assertEqual(["worker-commands/migrate: MAILER_DSN is not the one of the cluster"], writes_check.identity_problems(init["items"]))
        self.assertEqual(["no container api in a Deployment api: the image of the API is unknown"],
                         writes_check.identity_problems(deployments()["items"][1:]))

    def test_identities_of_the_rendered_chart(self):
        """The chart as it is deployed: Mailpit passes, Brevo is refused in the API and in the CronJobs with its image."""
        self.assertEqual([], writes_check.identity_problems(support.of_kind("prod", "Deployment", "CronJob")))
        brevo = writes_check.identity_problems(support.of_kind("prod-order-brevo", "Deployment", "CronJob"))
        self.assertIn("api/api: MAILER_DSN is not the one of the cluster", brevo)
        self.assertIn("order-expiry/order-expiry: MAILER_DSN is not the one of the cluster", brevo)
        self.assertTrue(all(problem.endswith("MAILER_DSN is not the one of the cluster") for problem in brevo), brevo)

    def test_the_unanswered_writes_of_a_result_are_counted_or_unknown(self):
        self.assertEqual(3, writes_check.unanswered_of({"changes": {"unanswered": 3}}))
        self.assertEqual(0, writes_check.unanswered_of({"changes": {"unanswered": 0}}))
        for broken in ({}, {"changes": {}}, {"changes": {"unanswered": -1}}, {"changes": {"unanswered": "1"}},
                       {"changes": {"unanswered": True}}, [], None):
            with self.subTest(broken=broken):
                self.assertIsNone(writes_check.unanswered_of(broken))

    def test_the_window_of_the_writes_is_read_or_unknown(self):
        self.assertEqual((1000000, 1010000, 1020000), writes_check.window_of(json.loads(WINDOWED)))
        # no end of the restore (it failed or never ran), or one before the end of the writes: no quiet window after them
        unrestored = json.loads(WINDOWED)
        for restored in (None, 1009999, True):
            with self.subTest(restored=restored):
                unrestored["window"]["restored_at_ms"] = restored
                self.assertEqual((1000000, 1010000, None), writes_check.window_of(unrestored))
        for broken in ({}, {"window": {}}, {"window": {"started_at_ms": 5, "ended_at_ms": 4}},
                       {"window": {"started_at_ms": None, "ended_at_ms": 4}}, {"window": {"started_at_ms": True, "ended_at_ms": 4}}, []):
            with self.subTest(broken=broken):
                self.assertIsNone(writes_check.window_of(broken))

    def test_the_reads_are_split_into_before_during_and_after_the_writes(self):
        windows = writes_check.read_windows(READS_CSV.splitlines(keepends=True), 1000000, 1010000, 1020000)
        self.assertEqual({"requests": 2, "failed": 0, "seconds": 10}, {k: windows["before"][k] for k in ("requests", "failed", "seconds")})
        self.assertEqual({"product": {"requests": 1, "p95_ms": 100.0}, "category": {"requests": 1, "p95_ms": 300.0}},
                         windows["before"]["flows"])
        during = windows["during"]
        self.assertEqual({"p50": 200.0, "p95": 800.0, "p99": 800.0, "max": 800.0}, during["duration_ms"])
        self.assertEqual(0.3, during["per_second"])
        self.assertEqual({"requests": 2, "seconds": 10.0}, {k: windows["check_restore"][k] for k in ("requests", "seconds")})
        self.assertEqual({"requests": 1, "seconds": 5}, {k: windows["after"][k] for k in ("requests", "seconds")})
        # Without the end of the restore everything after the writes is the check and the restore, never the quiet window.
        unrestored = writes_check.read_windows(READS_CSV.splitlines(keepends=True), 1000000, 1010000, None)
        self.assertEqual([3, 0], [unrestored[w]["requests"] for w in ("check_restore", "after")])
        empty = writes_check.read_windows(CSV_HEAD.splitlines(keepends=True), 1000000, 1010000, 1020000)
        self.assertEqual({"requests": 0, "duration_ms": None, "per_second": None},
                         {k: empty["during"][k] for k in ("requests", "duration_ms", "per_second")})

    def test_a_snapshot_is_summed_up_or_refused(self):
        self.assertEqual(f"2 {hashlib.sha256(SNAPSHOT).hexdigest()}", writes_check.snapshot_summary(SNAPSHOT)[0])
        good = json.loads(SNAPSHOT)
        for broken in (
            b"not json",
            json.dumps({"variants": good["variants"]}).encode(),
            json.dumps({**good, "variants": []}).encode(),
            json.dumps({**good, "variants": good["variants"] * 2}).encode(),
            json.dumps({**good, "variants": [{**good["variants"][0], "initial": {"gross": "12.99", "physical": 1, "reserved": 0}}]}).encode(),
            json.dumps({**good, "variants": [{**good["variants"][0], "variantId": 7}]}).encode(),
        ):
            with self.subTest(broken=broken[:60]):
                summary, problem = writes_check.snapshot_summary(broken)
                self.assertIsNone(summary)
                self.assertTrue(problem)

    def test_the_check_job_keeps_the_profile_and_drops_the_generator(self):
        job = writes_check.verify_job(json.loads(json.dumps(TEMPLATES["demo-data"])), "perf-writes-z1-x-verify-after", 4200, 600)
        container = job["spec"]["template"]["spec"]["containers"][0]
        self.assertEqual("sh", container["command"][0])
        self.assertEqual(
            "bin/console demo-data:verify --demo-profile=server --anchor=2026-11-20T00:00:00Z --no-accounts --only-orders --load-orders "
            '--wait-load-orders=600; echo "##VERIFY exit=$?"', container["command"][2])
        self.assertEqual(["APP_ENV"], [e["name"] for e in container["env"]])
        self.assertNotIn("ownerReferences", job["metadata"])
        self.assertEqual("perf-writes", job["spec"]["template"]["metadata"]["labels"]["app.kubernetes.io/name"])
        self.assertEqual(4200, job["spec"]["activeDeadlineSeconds"])
        self.assertEqual(0, job["spec"]["backoffLimit"])

    def test_a_generator_command_without_a_single_profile_is_refused(self):
        for command in (["sh", "/scripts/demo-data.sh"], ["sh", "x", "--profile=a", "--profile=b"], ["sh", "x", "--profile=a;rm"]):
            with self.subTest(command=command), self.assertRaises(SystemExit):
                writes_check.verify_command(command, None)


if __name__ == "__main__":
    unittest.main()
