"""scripts/measure.sh and scripts/measure-lib.sh: only reading scenarios may run, and a measurement is complete only when the Job
and the tools finished and every ordered stage has its whole result (a single ##END, the exit code of k6 behind a pipe, a timed
out Job and a log of the Job cut to its end by the rotation of the kubelet must not pass for a result).
docker is a stub that logs its calls: a refused run must not call it (nothing is created in the cluster); in Results it plays
kubectl against a Job that has ended its stages."""

import os
import pathlib
import subprocess
import tempfile
import time
import unittest

from support import REPO

SCRIPTS = REPO / "infra/k8s/scripts"
LIB = SCRIPTS / "measure-lib.sh"


def lib(snippet, *args):
    return subprocess.run(["sh", "-c", f". {LIB}\n{snippet}", "sh", *args], capture_output=True, text=True)


class Validation(unittest.TestCase):
    def test_read_only_runs_are_accepted(self):
        for runs in ("read:home:10,category:20,product:35,search:25 product:product:100", "p:product:1"):
            with self.subTest(runs=runs):
                self.assertEqual(0, lib('k6_runs_valid "$1"', runs).returncode)

    def test_everything_else_is_refused_with_the_reason(self):
        for runs in (
            "mix:cart:100",
            "read:home:10,cart:5",
            "read:product:50 write:cart_add:50",
            "read:search_filtered:10",
            "read:home:0",
            "read:home:ten",
            "read:home",
            "read:",
            "BAD:home:10",
            "read:home:10;cart:5",
            "",
        ):
            with self.subTest(runs=runs):
                result = lib('k6_runs_valid "$1"', runs)
                self.assertEqual(1, result.returncode)
                self.assertIn("measure:", result.stderr)

    def test_a_refused_run_creates_nothing_in_the_cluster(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp = pathlib.Path(tmp)
            (tmp / "kube").mkdir()
            (tmp / "kube/config").write_text("apiVersion: v1\n")
            (tmp / "out").mkdir()
            (tmp / "bin").mkdir()
            log = tmp / "docker.log"
            stub = tmp / "bin/docker"
            stub.write_text(f'#!/bin/sh\necho "$@" >> {log}\nexit 1\n')
            stub.chmod(0o755)
            environment = dict(
                os.environ,
                PATH=f"{tmp / 'bin'}:{os.environ['PATH']}",
                KUBE_DIR=str(tmp / "kube"),
                MEASURE_OUT=str(tmp / "out"),
                MEASURE_STAGES="k6",
                MEASURE_K6_RUNS="mix:cart:100",
            )
            result = subprocess.run(["sh", str(SCRIPTS / "measure.sh")], env=environment, input="tak\n", capture_output=True, text=True)
            self.assertEqual(2, result.returncode, result.stdout + result.stderr)
            self.assertIn("cart", result.stderr)
            self.assertFalse(log.exists(), "docker (kubectl) was called before the validation")
            self.assertEqual([], list((tmp / "out").iterdir()))


class ShopSettings(unittest.TestCase):
    def test_the_settings_of_shop_js_are_accepted(self):
        for env in ("", "CAPACITY_SCALE=0.8 DISCOVER_PRODUCTS=600", "CAPACITY_SCALES=0.5,1,1.5 SHOP_SCENARIOS=browse,api_listing", "DISCOVER_CHUNKS=a-1:b_2",
                    "TRAFFIC=uniform ZIPF_S=1.2 BOT_SHARE=0 POOL_PRODUCTS=200000 POOL_CHUNKS=50 POOL_PHRASES=1000"):
            with self.subTest(env=env):
                result = lib('shop_env_valid "$1"', env)
                self.assertEqual(0, result.returncode, result.stderr)

    def test_a_setting_of_the_stage_itself_or_a_value_that_could_break_the_manifest_is_refused(self):
        for env in (
            "PANEL_TOKEN=/tmp/token.json", "STAFF_PASSWORD=x",  # the panel session comes from the login of the Job only
            "STORE_URL=http://elsewhere", "CHECKOUT_URL=http://x", "API_URL=http://x", "KEYCLOAK_URL=http://x", "STORE_ORIGIN=https://x",
            "SHOP_PROFILE=soak", "SHOP_RESULT=/tmp/x", "HOME=/", "K6_PROMETHEUS_RW_SERVER_URL=http://x", "K6_NO_THRESHOLDS=true",
            # the seed and the pool of the stage: LOAD_SEED from the environment, the file the Job reads itself
            "LOAD_SEED=2", "POOL_FILE=/tmp/pool.json", "DISCOVER_PAGE_PRODUCTS=5000",
            "CAPACITY_SCALE", "=1", "lower=1", "1ABC=1", "CAPACITY_SCALE=",
            'CAPACITY_SCALE="1"', "CAPACITY_SCALE=1}", "CAPACITY_SCALE=$(id)", "CAPACITY_SCALE=1#x", "CAPACITY_SCALE=a\\nb",
            # only the settings load/shop.js reads: never a variable of the process of the Job
            "PATH=/x", "LD_PRELOAD=x", "TZ=UTC", "MIX=x",
            # the length of the run is whole seconds, a step longer than the ramp of 10 s
            "SHOP_SECONDS=10.5", "SHOP_SECONDS=0", "CAPACITY_STEP_SECONDS=abc", "CAPACITY_STEP_SECONDS=10",
        ):
            with self.subTest(env=env):
                result = lib('shop_env_valid "$1"', env)
                self.assertEqual(1, result.returncode)
                self.assertIn("measure:", result.stderr)

    def test_the_length_of_a_run_is_that_of_its_profile(self):
        for profile, env, seconds in (
            ("nominal", "", 600), ("spike", "", 600), ("nominal", "SHOP_SECONDS=120", 120),
            ("capacity", "", 1080), ("capacity", "CAPACITY_SCALES=0.5,1 CAPACITY_STEP_SECONDS=60", 120), ("capacity", "CAPACITY_SCALE=0.8", 1800),
            ("capacity", "CAPACITY_SCALE=0.8 SHOP_SECONDS=900", 900), ("overload", "CAPACITY_SCALE=1", 720),
            ("soak", "CAPACITY_SCALE=0.8", 7200), ("soak", "CAPACITY_SCALE=0.8 SHOP_SECONDS=3600", 3600),
        ):
            with self.subTest(profile=profile, env=env):
                result = lib('shop_seconds "$1" "$2"', profile, env)
                self.assertEqual((0, str(seconds)), (result.returncode, result.stdout.strip()), result.stderr)

    def test_the_token_is_needed_when_the_writes_or_the_freshness_run(self):
        for env, needed in (("", True), ("CAPACITY_SCALE=1", True), ("SHOP_SCENARIOS=browse,writes", True), ("SHOP_SCENARIOS=freshness", True),
                            ("SHOP_SCENARIOS=browse,api_listing,checkout", False), ("SHOP_SCENARIOS=api_listing", False)):
            with self.subTest(env=env):
                self.assertEqual(0 if needed else 1, lib('shop_writes_panel "$1"', env).returncode)

    def refused(self, **extra):
        with tempfile.TemporaryDirectory() as tmp:
            tmp = pathlib.Path(tmp)
            (tmp / "kube").mkdir()
            (tmp / "kube/config").write_text("apiVersion: v1\n")
            (tmp / "out").mkdir()
            (tmp / "bin").mkdir()
            log = tmp / "docker.log"
            stub = tmp / "bin/docker"
            stub.write_text(f'#!/bin/sh\necho "$@" >> {log}\nexit 1\n')
            stub.chmod(0o755)
            environment = dict(os.environ)
            environment.update(PATH=f"{tmp / 'bin'}:{os.environ['PATH']}", KUBE_DIR=str(tmp / "kube"), MEASURE_OUT=str(tmp / "out"),
                               MEASURE_STAGES="shop", **extra)
            result = subprocess.run(["sh", str(SCRIPTS / "measure.sh")], env=environment, input="tak\n", capture_output=True, text=True)
            self.assertEqual(2, result.returncode, result.stdout + result.stderr)
            self.assertFalse(log.exists(), "docker (kubectl) was called before the validation")
            self.assertEqual([], list((tmp / "out").iterdir()))
            return result.stderr

    def test_a_refused_shop_run_creates_nothing_in_the_cluster(self):
        self.assertIn("unknown MEASURE_SHOP_PROFILE", self.refused(MEASURE_SHOP_PROFILE="stress"))
        self.assertIn("PANEL_TOKEN is set by the stage", self.refused(MEASURE_SHOP_ENV="PANEL_TOKEN=/tmp/token.json"))
        # The Job would be killed before k6 ends (7200 s of soak, its setup and the copy of the result): refused, not started.
        self.assertIn("MEASURE_TIMEOUT of at least 9000", self.refused(MEASURE_SHOP_PROFILE="soak", MEASURE_SHOP_ENV="CAPACITY_SCALE=0.8"))
        self.assertIn("MEASURE_TIMEOUT of at least 2400", self.refused(MEASURE_TIMEOUT="2399"))


class Outcome(unittest.TestCase):
    def log(self, text):
        handle = tempfile.NamedTemporaryFile("w", suffix=".log", delete=False)
        self.addCleanup(os.unlink, handle.name)
        handle.write(text)
        handle.close()
        return handle.name

    def test_one_end_marker_is_not_a_complete_measurement(self):
        early = self.log("##BEGIN single\n##END single\n##BEGIN burst\nTraceback\n")
        result = lib('log_problem "$1"', early)
        self.assertEqual(1, result.returncode)
        self.assertIn("##DONE", result.stdout)

    def test_a_failed_marker_is_not_a_complete_measurement(self):
        broken = self.log("##BEGIN k6-read\n##FAILED k6-read exit=137\n##END k6-read\n##DONE\n")
        result = lib('log_problem "$1"', broken)
        self.assertEqual(1, result.returncode)
        self.assertIn("##FAILED k6-read exit=137", result.stdout)

    def test_the_closing_marker_without_failures_is_complete(self):
        done = self.log("##BEGIN single\n##END single\n##RC single exit=1\n##K6 read exit=99\n##DONE\n")
        self.assertEqual(0, lib('log_problem "$1"', done).returncode)

    def test_no_log_is_not_complete(self):
        self.assertEqual(1, lib('log_problem "$1"', self.log("")).returncode)

    def test_k6_exit_codes(self):
        result = self.log("{}")
        empty = self.log("")
        cases = (
            ("0", result, "##K6 read exit=0"),
            ("99", result, "##K6 read exit=99"),  # a threshold crossed: the expected end of a ramp at saturation
            ("99", empty, "##FAILED k6-read exit=99 without"),
            ("0", "/nonexistent", "##FAILED k6-read exit=0 without"),
            ("107", result, "##FAILED k6-read exit=107"),  # a script error
            ("137", result, "##FAILED k6-read exit=137"),  # killed (memory)
            ("1", result, "##FAILED k6-read exit=1"),
        )
        for code, ramp, expected in cases:
            with self.subTest(code=code, ramp=ramp):
                self.assertIn(expected, lib('k6_outcome read "$1" "$2"', code, ramp).stdout)

    def test_baseline_exit_codes(self):
        meta = self.log("{}")
        empty = self.log("")
        cases = (
            ("0", meta, "##RC single exit=0"),
            ("1", meta, "##RC single exit=1"),  # failed requests or an aborted run, the meta file is written first
            ("1", empty, "##FAILED single exit=1"),  # a crash: no meta file
            ("2", meta, "##FAILED single exit=2"),
            ("0", empty, "##FAILED single exit=0"),
        )
        for code, file, expected in cases:
            with self.subTest(code=code, meta=file):
                self.assertIn(expected, lib('baseline_outcome single "$1" "$2"', code, file).stdout)

    def test_the_script_keeps_the_exit_code_of_k6_and_fails_the_run_on_a_bad_Job(self):
        text = (SCRIPTS / "measure.sh").read_text()
        self.assertNotIn("saturate.js 2>&1 | tail", text)
        self.assertIn("k6_outcome", text)
        wait = text[text.index("wait_job() {") : text.index("failed_job=0\n")]
        for outcome in ("failed", "timeout"):
            self.assertIn(f"outcome={outcome}", wait)
        self.assertIn('[ "$outcome" != succeeded ]', wait)
        self.assertIn("log_problem", wait)
        self.assertIn("stages_problem", wait)

    def test_every_ordered_stage_needs_its_whole_section_and_result(self):
        with tempfile.TemporaryDirectory() as out:
            pathlib.Path(out, "single.jsonl").write_text("{}\n")
            pathlib.Path(out, "burst.jsonl").write_text("{}\n")
            whole = self.log("##BEGIN single\n##END single\n##BEGIN burst\n##END burst\n##DONE\n")
            self.assertEqual(0, lib('stages_problem "$1" "$2" "single burst"', whole, out).returncode)
            cases = (
                ("##BEGIN single\n##END single\n##DONE\n", "single burst", " burst"),  # the stage is not in the log at all
                ("{}\n##END single\n##BEGIN burst\n##END burst\n##DONE\n", "single burst", " single"),  # the log cut to its end
                ("##BEGIN single\n##END single\n##BEGIN burst\n{}\n##DONE\n", "single burst", " burst"),  # no closing marker
                ("##BEGIN open-leaf-1\n##END open-leaf-1\n##DONE\n", "open-leaf-1", " open-leaf-1"),  # no result file
            )
            for text, stages, missing in cases:
                with self.subTest(text=text):
                    result = lib('stages_problem "$1" "$2" "$3"', self.log(text), out, stages)
                    self.assertEqual(1, result.returncode)
                    self.assertIn(f"stage(s):{missing}", result.stdout)
            self.assertEqual(1, lib('stages_problem "$1" "$2" single', "/nonexistent", out).returncode)

    def test_the_Job_holds_its_results_until_they_are_copied(self):
        with tempfile.TemporaryDirectory() as pod:
            started = time.monotonic()
            self.assertEqual(0, lib('hold_results "$1" 1', pod).returncode)
            self.assertGreaterEqual(time.monotonic() - started, 1)  # nobody copied them: it waits, at most the given seconds
            self.assertTrue(pathlib.Path(pod, "ready").exists())
            pathlib.Path(pod, "fetched").touch()
            started = time.monotonic()
            self.assertEqual(0, lib('hold_results "$1" 60', pod).returncode)
            self.assertLess(time.monotonic() - started, 5)


# kubectl in docker: the Job of the measurement has ended its stages and waits (hold_results) for the copy of its log, then
# succeeds. STUB_FULL is what `kubectl exec ... cat` reads from the pod, STUB_TAIL what `kubectl logs` keeps after the rotation;
# STUB_NO_EXEC=1 is a pod that cannot be reached by exec (the Job then succeeds at once, as after the end of hold_results).
# The Job of W13 is built from the CronJob queue-check (STUB_NO_QUEUE_CHECK=1: there is none, late: it goes
# after the start), ends as STUB_W13_STATE (1/ by
# default, /1 failed, / never ends) and its log is STUB_W13_LOG.
KUBECTL = r"""#!/bin/sh
echo "$@" >> "$STUB_DIR/docker.log"
case "$*" in
  *" python -I "*) cat > /dev/null ;;
  *" get jobs -o json"*) echo '{"items": []}' ;;
  *" get deployment api-profiler "*)
    [ "${STUB_PROFILER:-}" != unreadable ] || exit 1
    printf '%s' "${STUB_PROFILER:-0}" ;;
  *" get job perf-measure-"*"-w13 "*) printf '%s' "${STUB_W13_STATE-1/}" ;;
  *" get job perf-measure-"*"-shop "*)
    if [ -n "${STUB_SHOP_STATE:-}" ]; then echo "$STUB_SHOP_STATE"; elif [ -e "$STUB_DIR/fetched" ] || [ -n "${STUB_NO_EXEC:-}" ]; then echo 1/; else echo /; fi ;;
  *" get job perf-measure"*)
    if [ -e "$STUB_DIR/fetched" ] || [ -n "${STUB_NO_EXEC:-}" ]; then echo 1/; else echo /; fi ;;
  *" get deployment store "*) printf '%s' "${STUB_ORIGIN-https://shop.example.test}" ;;
  *" get deployment api "*)
    case "$*" in
      *KEYCLOAK_PUBLIC_URL*) printf '%s' "${STUB_KEYCLOAK-https://auth.example.test}" ;;
      *ADMIN_URL*) printf '%s' "${STUB_ADMIN-https://admin.example.test}" ;;
    esac ;;
  *" get cronjob queue-check"*)
    case "${STUB_NO_QUEUE_CHECK:-}/$*" in 1/* | late/*" -o jsonpath="*) exit 1 ;; esac
    case "$*" in
      *".image}"*) printf '%s' 'ghcr.io/example/api:abc' ;;
      *".env}"*) printf '%s' '[{"name":"APP_ENV","value":"prod"}]' ;;
      *".envFrom}"*) printf '%s' '[{"secretRef":{"name":"shop-env"}}]' ;;
      *".initContainers}"*) printf '%s' '[{"name":"wait-postgres","image":"busybox","command":["sh","-c","nc -z -w 2 postgres 5432"]}]' ;;
    esac ;;
  *" logs job/perf-measure-"*"-w13"*) printf '%b\n' "${STUB_W13_LOG-[OK] the generated data is consistent\n##VERIFY exit=0\nfailed: 0\nevents: ready 0\n##MESSAGES exit=0}" ;;
  *" exec "*)
    [ -z "${STUB_NO_EXEC:-}" ] || exit 1
    case "$*" in
      *" test -e /w/ready"* | *" test -e /tmp/r/ready"*) ;;
      *" cat /w/measure.log"* | *" cat /tmp/r/measure.log"*) cat "$STUB_FULL" ;;
      *" touch /w/fetched"* | *" touch /tmp/r/fetched"*) touch "$STUB_DIR/fetched" ;;
      *) exit 1 ;;
    esac ;;
  *" logs job/perf-measure"*) cat "$STUB_TAIL" ;;
  *" delete job perf-measure-"*"-shop --ignore-not-found --cascade=foreground"*) [ -z "${STUB_SHOP_DELETE_FAILS:-}" ] || exit 1 ;;
  *" apply "*)
    manifest="$(cat)"
    printf '%s\n---\n' "$manifest" >> "$STUB_DIR/applied.yaml"
    case "$manifest" in *"-w13"*) [ -z "${STUB_W13_APPLY_FAILS:-}" ] || exit 1 ;; esac ;;
esac
exit 0
"""


def section(stage):
    return f"##BEGIN {stage}\nreport {stage}\n##URLS {stage}\n[]\n##META {stage}\n{{}}\n##JSONL {stage}\n{{\"stage\": \"{stage}\"}}\n##END {stage}\n##RC {stage} exit=0\n"


class Results(unittest.TestCase):
    STAGES = ("single", "open-product-2", "open-leaf-1")

    def measure(self, full, tail, stale=(), **extra):
        tmp = pathlib.Path(self.enterContext(tempfile.TemporaryDirectory()))
        (tmp / "kube").mkdir()
        (tmp / "kube/config").write_text("apiVersion: v1\n")
        (tmp / "out").mkdir()
        for name in stale:  # the results of an earlier run in the same MEASURE_OUT
            (tmp / "out" / name).write_text('{"stage": "earlier run"}\n')
        (tmp / "bin").mkdir()
        (tmp / "full.log").write_text(full)
        (tmp / "tail.log").write_text(tail)
        stub = tmp / "bin/docker"
        stub.write_text(KUBECTL)
        stub.chmod(0o755)
        environment = dict(
            os.environ,
            PATH=f"{tmp / 'bin'}:{os.environ['PATH']}",
            STUB_DIR=str(tmp),
            STUB_FULL=str(tmp / "full.log"),
            STUB_TAIL=str(tmp / "tail.log"),
            KUBE_DIR=str(tmp / "kube"),
            MEASURE_OUT=str(tmp / "out"),
            MEASURE_RATES="2",
            MEASURE_LISTING_RATES="1",
            **{"MEASURE_STAGES": "single open", **extra},
        )
        result = subprocess.run(["sh", str(SCRIPTS / "measure.sh")], env=environment, input="tak\n", capture_output=True, text=True, timeout=60)
        return result, tmp / "out"

    def test_no_measurement_while_the_diagnostic_api_runs_or_cannot_be_read(self):
        for state, reason in (("1", "api-profiler runs (1 replica)"), ("unreadable", "cannot read the Deployment api-profiler")):
            result, out = self.measure(section("single") + "##DONE\n", "", STUB_PROFILER=state)
            self.assertEqual(1, result.returncode, result.stderr)
            self.assertIn(reason, result.stderr)
            self.assertIn("nothing changed", result.stderr)
            self.assertNotIn(" apply ", (out.parent / "docker.log").read_text())
        # Stopped (0) and missing (an older revision, empty) are no reason to refuse: the other tests run with 0.
        result, _ = self.measure(section("single") + section("open-product-2") + section("open-leaf-1") + "##DONE\n", "", STUB_PROFILER="")
        self.assertNotIn("api-profiler", result.stderr)

    def test_the_results_come_whole_from_the_pod_whatever_the_rotation_kept(self):
        full = "".join(section(stage) for stage in self.STAGES) + "##DONE\n"
        tail = section("open-leaf-1") + "##DONE\n"  # kubectl logs: only the end of the log past the rotation
        result, out = self.measure(full, tail)
        self.assertEqual(0, result.returncode, result.stdout + result.stderr)
        for stage in self.STAGES:
            with self.subTest(stage=stage):
                self.assertEqual(f'{{"stage": "{stage}"}}\n', (out / f"{stage}.jsonl").read_text())
                self.assertEqual("{}\n", (out / f"{stage}.meta.json").read_text())
        self.assertEqual(full, (out / "measure.log").read_text())
        job = (out / "measure-job.sh").read_text()
        self.assertIn("stages 2>&1 | tee /w/measure.log\nhold_results /w ", job)
        self.assertEqual(0, subprocess.run(["sh", "-n", str(out / "measure-job.sh")]).returncode)

    def test_a_log_cut_by_the_rotation_fails_the_run_and_names_the_stages(self):
        tail = section("open-leaf-1") + "##DONE\n"
        result, out = self.measure("", tail, STUB_NO_EXEC="1")
        self.assertEqual(1, result.returncode, result.stdout + result.stderr)
        self.assertIn("single open-product-2", result.stderr)
        self.assertNotIn("measure: done", result.stdout)

    def test_a_result_of_an_earlier_run_is_not_taken_for_this_one(self):
        empty = "##BEGIN single\nreport\n##URLS single\n[]\n##META single\n{}\n##JSONL single\n##END single\n##RC single exit=0\n"
        full = empty + section("open-product-2") + section("open-leaf-1") + "##DONE\n"
        result, out = self.measure(full, full, stale=("single.jsonl", "single.meta.json", "single.txt", "single.urls.json"))
        self.assertEqual(1, result.returncode, result.stdout + result.stderr)
        self.assertIn("stage(s): single", result.stderr)
        for name in ("single.jsonl", "single.meta.json", "single.txt", "single.urls.json"):
            with self.subTest(file=name):
                self.assertNotIn("earlier run", (out / name).read_text())

    def test_a_missing_result_file_is_a_failure_and_its_error_is_no_result(self):
        """The output of the stages goes 2>&1 into the log: the error of cat must not land in the section JSONL as data."""
        result, out = self.measure("", "", STUB_NO_EXEC="1", MEASURE_STAGES="single open burst")
        job = (out / "measure-job.sh").read_text()
        for stage in ("single", "open-product-2", "open-leaf-1", "burst"):
            with self.subTest(stage=stage):
                self.assertIn(f"need_file {stage} {stage}.jsonl; echo '##META {stage}'", job)  # in the report, not in a data file
                self.assertIn(f"echo '##JSONL {stage}'; cat {stage}.jsonl 2>/dev/null; echo '##END {stage}'", job)
        self.assertNotIn("cat /out/ramp.json 2>&1", (SCRIPTS / "measure.sh").read_text())
        self.assertIn("cat /out/ramp.json 2>/dev/null", (SCRIPTS / "measure.sh").read_text())
        with tempfile.TemporaryDirectory() as pod:
            run = subprocess.run(["sh", "-c", f". {LIB}\nneed_file single single.jsonl; cat single.jsonl 2>/dev/null"], cwd=pod, capture_output=True, text=True)
            self.assertEqual("##FAILED single no single.jsonl\n", run.stdout + run.stderr)

    def shop(self, full, **extra):
        settings = {"MEASURE_STAGES": "shop", "MEASURE_SHOP_PROFILE": "capacity", "MEASURE_DEMO_PROFILE": "server",
                    "MEASURE_SHOP_ENV": "CAPACITY_SCALES=0.5,1 DISCOVER_PRODUCTS=600", **extra}
        return self.measure(full, "", **settings)

    def test_the_stage_shop_runs_shop_js_with_the_session_of_its_own_login(self):
        full = "##BEGIN shop\nverdict: ok\n##K6 shop exit=0\n##JSONL shop\n{\"profile\": \"capacity\"}\n##END shop\n##DONE\n"
        result, out = self.shop(full)
        self.assertEqual(0, result.returncode, result.stdout + result.stderr)
        self.assertEqual('{"profile": "capacity"}\n', (out / "shop.jsonl").read_text())
        self.assertEqual(full, (out / "measure-shop.log").read_text())
        self.assertIn("it WRITES", result.stdout)
        applied = (out.parent / "applied.yaml").read_text()
        self.assertNotIn("kind: Secret", applied)  # the password stays in shop-secrets, the session in the pod
        config = next(part for part in applied.split("---\n") if "kind: ConfigMap" in part and "-shop\n" in part)
        self.assertIn("  kc_login.py: |\n    ", config)
        job = applied[applied.index("kind: Job"):]
        # An initContainer logs the test account in with the password of the Secret of the chart and leaves the session to k6.
        login = job[job.index("        - name: login\n"):job.index("      containers:")]
        for line in ("python3 -I /m/kc_login.py staff --json --account test-admin --keycloak", "--keycloak-via http://keycloak:8080 > /token/token.json",
                     "- https://auth.example.test\n", "- https://admin.example.test\n",
                     "{name: STAFF_PASSWORD, valueFrom: {secretKeyRef: {name: shop-secrets, key: PANEL_TEST_PASSWORD}}}", "{name: token, mountPath: /token}"):
            self.assertIn(line, login)
        self.assertIn("- name: token\n          emptyDir: {medium: Memory, sizeLimit: 1Mi}", job)
        for line in ('{name: STORE_ORIGIN, value: "https://shop.example.test"}', '{name: SHOP_PROFILE, value: "capacity"}',
                     '{name: CAPACITY_SCALES, value: "0.5,1"}', '{name: DISCOVER_PRODUCTS, value: "600"}', '{name: API_URL, value: "http://api"}',
                     "{name: PANEL_TOKEN, value: /token/token.json}", "monitoring-alloy.monitoring.svc.cluster.local:9091/api/v1/metrics/write"):
            self.assertIn(line, job)
        self.assertIn('{name: LOAD_SEED, value: "1"}', job)
        self.assertNotIn("name: POOL_FILE", job)  # pool.js must not read the file it writes
        script = (out / "measure-shop-job.sh").read_text()
        # The pool of the pages first, then shop.js on it; a pool that could not be read is the failure of the stage.
        self.assertIn("k6 run --quiet pool.js > /tmp/k6.out 2>&1 &&\n  POOL_FILE=/out/pool.json k6 run --quiet --out experimental-prometheus-rw --tag testid=perf-measure-", script)
        self.assertIn("k6_outcome shop $rc /out/shop.json", script)
        self.assertEqual(0, subprocess.run(["sh", "-n", str(out / "measure-shop-job.sh")]).returncode)

    def test_the_addresses_of_the_login_come_plain_from_the_deployment_api_or_nothing_starts(self):
        for name, value in (("STUB_KEYCLOAK", ""), ("STUB_ADMIN", "ftp://x"), ("STUB_KEYCLOAK", 'https://x" evil'), ("STUB_ADMIN", "https://x\n  evil: y")):
            with self.subTest(name=name, value=value):
                result, out = self.shop("##DONE\n", **{name: value})
                self.assertEqual(1, result.returncode, result.stdout + result.stderr)
                self.assertIn("no plain KEYCLOAK_PUBLIC_URL and ADMIN_URL", result.stderr)
                self.assertFalse((out.parent / "applied.yaml").exists())

    def test_a_run_without_the_writes_has_no_login(self):
        full = "##BEGIN shop\n##K6 shop exit=99\n##JSONL shop\n{}\n##END shop\n##DONE\n"
        result, out = self.shop(full, MEASURE_SHOP_ENV="SHOP_SCENARIOS=browse,api_listing")
        self.assertEqual(0, result.returncode, result.stdout + result.stderr)  # a threshold crossed (99) is a result
        applied = (out.parent / "applied.yaml").read_text()
        job = applied[applied.index("kind: Job"):]
        self.assertNotIn("- name: login", job)
        self.assertNotIn("PANEL_TOKEN", job)
        self.assertNotIn(" get deployment api ", (out.parent / "docker.log").read_text())

    def test_a_failed_k6_or_no_store_address_fails_the_stage(self):
        result, _ = self.shop("##BEGIN shop\n##FAILED k6-shop exit=107\n##JSONL shop\n##END shop\n##DONE\n")
        self.assertEqual(1, result.returncode)
        self.assertIn("##FAILED k6-shop exit=107", result.stderr)
        for origin, reason in (("", "no plain STORE_URL"), ("ftp://x", "no http(s) address"), ('https://x" evil', "no plain STORE_URL")):
            with self.subTest(origin=origin):
                result, out = self.shop("", STUB_ORIGIN=origin)
                self.assertEqual(1, result.returncode)
                self.assertIn(reason, result.stderr)
                self.assertFalse((out.parent / "applied.yaml").exists())

    SHOP_LOG = "##BEGIN shop\n##K6 shop exit=0\n##JSONL shop\n{}\n##END shop\n##DONE\n"

    def w13_job(self, out):
        applied = (out.parent / "applied.yaml").read_text() if (out.parent / "applied.yaml").exists() else ""
        jobs = [part for part in applied.split("---\n") if "kind: Job" in part and "-w13\n" in part]
        return jobs[0] if jobs else None

    def test_after_the_stage_shop_W13_is_checked_in_a_Job_of_the_image_of_the_API(self):
        result, out = self.shop(self.SHOP_LOG, MEASURE_DEMO_PROFILE="medium")
        self.assertEqual(0, result.returncode, result.stdout + result.stderr)
        job = self.w13_job(out)
        self.assertIsNotNone(job)
        # The image, the environment and the wait for Postgres of the CronJob queue-check, its own resources (not a live pod).
        for line in ('image: "ghcr.io/example/api:abc"', 'env: [{"name":"APP_ENV","value":"prod"}]', 'envFrom: [{"secretRef":{"name":"shop-env"}}]',
                     'initContainers: [{"name":"wait-postgres"', "limits: {memory: 1Gi}", "app.kubernetes.io/name: perf-measure-w13",
                     "bin/console demo-data:verify --demo-profile=medium --only-orders --wait-load-orders=2400 --scoped; "
                     "echo \"##VERIFY exit=$?\"; bin/console app:messaging:check; echo \"##MESSAGES exit=$?\""):
            self.assertIn(line, job)
        report = (out / "w13.txt").read_text()
        self.assertIn("the generated data is consistent", report)
        self.assertIn("failed: 0", report)
        parameters = (out / "run-parameters.txt").read_text()
        self.assertIn("demo_profile=medium w13_wait=2400", parameters)
        self.assertIn("w13_mode=scoped", parameters)
        self.assertIn("w13=passed (not checked: the search index against the database, duplicate payments)", parameters)
        self.assertIn("measure: W13 passed", result.stdout)
        calls = (out.parent / "docker.log").read_text()
        # After the Job of the stage (its result copied), and the Job of W13 is deleted at the end.
        self.assertLess(calls.index("touch /tmp/r/fetched"), calls.index("get cronjob queue-check -o jsonpath={.spec.jobTemplate.spec.template.spec.containers[0].image}"))
        self.assertTrue(any(" delete job " in line and "-w13" in line for line in calls.splitlines()))
        self.assertIn("-w13 -c w13", calls)  # the log of the container, not a line of kubectl about the init container
        # The wait of the script ends before the deadline of the Job: the pod and its log are still there.
        self.assertIn("activeDeadlineSeconds: 10200", job)
        self.assertEqual(0, subprocess.run(["sh", "-n", "-c", job[job.index("[sh, -c, '") + 10 : job.index("']")]]).returncode)

    def test_the_wait_of_W13_comes_from_its_variable_from_0_to_MEASURE_TIMEOUT(self):
        for wait in ("0", "60", "7200"):
            with self.subTest(wait=wait):
                result, out = self.shop(self.SHOP_LOG, MEASURE_DEMO_PROFILE="server", MEASURE_W13_WAIT=wait)
                self.assertEqual(0, result.returncode, result.stdout + result.stderr)
                self.assertIn(f"--demo-profile=server --only-orders --wait-load-orders={wait} --scoped;", self.w13_job(out))

    def test_the_check_after_a_run_is_scoped_and_MEASURE_W13_full_makes_it_the_full_one(self):
        result, out = self.shop(self.SHOP_LOG, MEASURE_DEMO_PROFILE="server", MEASURE_W13="full")
        self.assertEqual(0, result.returncode, result.stdout + result.stderr)
        job = self.w13_job(out)
        self.assertIn("--wait-load-orders=2400; echo", job)
        self.assertNotIn("--scoped", job)
        self.assertIn("w13_mode=full", (out / "run-parameters.txt").read_text())

    def test_the_stage_w13_alone_is_the_full_check_without_any_measurement_or_write_of_the_load(self):
        result, out = self.measure("", "", MEASURE_STAGES="w13", MEASURE_DEMO_PROFILE="server", MEASURE_W13_WAIT="0")
        self.assertEqual(0, result.returncode, result.stdout + result.stderr)
        job = self.w13_job(out)
        self.assertIn("--only-orders --wait-load-orders=0; echo", job)
        self.assertNotIn("--scoped", job)
        self.assertIn("w13=passed", (out / "run-parameters.txt").read_text())
        applied = (out.parent / "applied.yaml").read_text()
        self.assertNotIn("-shop", applied)
        self.assertNotIn("kind: Secret", applied)
        calls = (out.parent / "docker.log").read_text()
        self.assertNotIn("get deployment store", calls)
        # The same stage can be told to be scoped (after a run that was measured by hand).
        result, out = self.measure("", "", MEASURE_STAGES="w13", MEASURE_DEMO_PROFILE="server", MEASURE_W13="scoped")
        self.assertEqual(0, result.returncode, result.stdout + result.stderr)
        self.assertIn("--wait-load-orders=2400 --scoped; echo", self.w13_job(out))

    def test_the_consent_prompt_of_the_stage_w13_alone_announces_the_record_it_writes_and_no_measurement(self):
        result, out = self.measure("", "", MEASURE_STAGES="w13", MEASURE_DEMO_PROFILE="server", MEASURE_W13_WAIT="0")
        self.assertEqual(0, result.returncode, result.stdout + result.stderr)
        self.assertNotIn("baseline.py", result.stdout)
        self.assertNotIn("no data", result.stdout)
        self.assertIn("record of the verification", result.stdout)
        self.assertIn("sequential reads of the tables of the orders, the payments and the stock", result.stdout)
        # A measurement of the catalog changes no data at all.
        result, out = self.measure("", "", MEASURE_STAGES="single")
        self.assertIn("load/baseline.py (GET only)", result.stdout)
        self.assertIn("no data", result.stdout)

    def test_a_scoped_check_that_cannot_rely_on_a_full_verification_is_a_measurement_without_W13(self):
        log = "[ERROR] no full verification is recorded: run demo-data:verify (a full one, e.g. with --only-orders) first; nothing was checked\n##VERIFY exit=1\nfailed: 0\n##MESSAGES exit=0"
        result, out = self.shop(self.SHOP_LOG, MEASURE_DEMO_PROFILE="server", STUB_W13_LOG=log)
        self.assertEqual(1, result.returncode, result.stdout + result.stderr)
        self.assertIn("demo-data:verify exit 1", result.stderr)
        self.assertIn("no full verification is recorded", (out / "w13.txt").read_text())
        self.assertIn("w13=failed", (out / "run-parameters.txt").read_text())

    def test_a_violation_or_a_failed_check_is_a_measurement_without_W13(self):
        for case, settings, reason in (
            ("violations", {"STUB_W13_LOG": "[ERROR] 1 violation(s):\n * A paid order has no active reservation\n##VERIFY exit=1\nfailed: 0\n##MESSAGES exit=0"},
             "demo-data:verify exit 1"),
            ("messages in failed", {"STUB_W13_LOG": "##VERIFY exit=0\nfailed: 3, the oldest since 2026-12-02T10:00:00+00:00\n##MESSAGES exit=1"},
             "no line 'failed: 0'"),
            ("messages unreadable", {"STUB_W13_LOG": "##VERIFY exit=0\nThe messages could not be read: refused\n##MESSAGES exit=2"},
             "app:messaging:check exit 2"),
            ("a log without the results", {"STUB_W13_LOG": "Killed"}, "demo-data:verify exit none"),
            ("the Job failed", {"STUB_W13_STATE": "/1"}, "the Job perf-measure-"),
            ("no CronJob queue-check", {"STUB_NO_QUEUE_CHECK": "late"}, "the CronJob queue-check could not be read"),
            ("the Job refused", {"STUB_W13_APPLY_FAILS": "1"}, "-w13 could not be created"),
            ("a Job of the stage that may still write", {"STUB_SHOP_STATE": "/1", "STUB_SHOP_DELETE_FAILS": "1"}, "could not be deleted, it may still write"),
        ):
            with self.subTest(case=case):
                result, out = self.shop(self.SHOP_LOG, MEASURE_DEMO_PROFILE="server", **settings)
                self.assertEqual(1, result.returncode, result.stdout + result.stderr)
                self.assertIn("without W13", result.stderr)
                self.assertIn(reason, result.stderr)
                self.assertNotIn("measure: done", result.stdout)
                self.assertIn("w13=failed", (out / "run-parameters.txt").read_text())

    def test_a_standing_queue_without_failed_messages_is_no_violation_of_W13(self):
        log = "##VERIFY exit=0\nfailed: 0\nevents: ready 4900, the oldest 400 s, STANDS\n##MESSAGES exit=1"
        result, out = self.shop(self.SHOP_LOG, MEASURE_DEMO_PROFILE="server", STUB_W13_LOG=log)
        self.assertEqual(0, result.returncode, result.stdout + result.stderr)
        self.assertIn("w13=passed", (out / "run-parameters.txt").read_text())
        self.assertIn("STANDS", (out / "w13.txt").read_text())

    def test_W13_is_checked_after_a_failed_stage_shop_too_once_its_Job_is_gone(self):
        result, out = self.shop("##BEGIN shop\n##FAILED k6-shop exit=107\n##JSONL shop\n##END shop\n##DONE\n", MEASURE_DEMO_PROFILE="server")
        self.assertEqual(1, result.returncode)
        self.assertIsNotNone(self.w13_job(out))
        self.assertNotIn("--cascade=foreground", (out.parent / "docker.log").read_text())  # its Job ended: nothing to stop
        # A Job of the stage that failed or timed out may still write: it is deleted, its pod gone, before the check.
        result, out = self.shop(self.SHOP_LOG, MEASURE_DEMO_PROFILE="server", STUB_SHOP_STATE="/1")
        self.assertEqual(1, result.returncode)
        self.assertIsNotNone(self.w13_job(out))
        calls = (out.parent / "docker.log").read_text().splitlines()
        stop = next(i for i, line in enumerate(calls) if " delete job perf-measure-" in line and "-shop " in line and "--cascade=foreground --wait=true" in line)
        read = next(i for i, line in enumerate(calls) if "get cronjob queue-check -o jsonpath=" in line)
        self.assertLess(stop, read)

    def test_stages_without_shop_check_nothing(self):
        full = "".join(section(stage) for stage in self.STAGES) + "##DONE\n"
        result, out = self.measure(full, full)
        self.assertEqual(0, result.returncode, result.stdout + result.stderr)
        self.assertIsNone(self.w13_job(out))
        self.assertFalse((out / "w13.txt").exists())
        self.assertNotIn("w13=", (out / "run-parameters.txt").read_text())
        self.assertNotIn("get cronjob queue-check", (out.parent / "docker.log").read_text())

    def test_no_CronJob_queue_check_or_a_bad_setting_of_W13_refuses_the_stage_shop(self):
        result, out = self.shop(self.SHOP_LOG, MEASURE_DEMO_PROFILE="server", STUB_NO_QUEUE_CHECK="1")
        self.assertEqual(1, result.returncode)
        self.assertIn("no CronJob queue-check", result.stderr)
        self.assertIn("nothing changed", result.stderr)
        self.assertFalse((out.parent / "applied.yaml").exists())
        for setting in ({"MEASURE_DEMO_PROFILE": ""}, {"MEASURE_DEMO_PROFILE": "Server; rm"}, {"MEASURE_DEMO_PROFILE": "server", "MEASURE_W13_WAIT": "-1"},
                        {"MEASURE_DEMO_PROFILE": "server", "MEASURE_W13_WAIT": "1h"}, {"MEASURE_DEMO_PROFILE": "server", "MEASURE_W13_WAIT": "08"},
                        {"MEASURE_DEMO_PROFILE": "server", "MEASURE_W13_WAIT": "7201"}, {"MEASURE_DEMO_PROFILE": "server", "MEASURE_W13": "partial"}):
            with self.subTest(setting=setting):
                result, out = self.shop(self.SHOP_LOG, **setting)
                self.assertEqual(2, result.returncode, result.stdout + result.stderr)
                self.assertIn("MEASURE_", result.stderr)
                self.assertFalse((out.parent / "docker.log").exists())

    def test_a_stage_missing_from_the_whole_log_fails_the_run(self):
        full = section("single") + section("open-leaf-1") + "##DONE\n"
        result, _ = self.measure(full, full)
        self.assertEqual(1, result.returncode, result.stdout + result.stderr)
        self.assertIn("stage(s): open-product-2", result.stderr)


def network_ready(job):
    """The initContainer network-ready of a Job manifest of measure.sh: (its image, its script without the indentation, its
    targets), or None. The layout is the one measure.sh writes (network_ready)."""
    lines = job.splitlines()
    try:
        start = lines.index("        - name: network-ready")
    except ValueError:
        return None
    block = lines[start + 1 : lines.index("      containers:", start)]
    image = next(line.split("image: ", 1)[1] for line in block if line.startswith("          image: "))
    args = block.index("          args:")
    assert block[args - 1] == "          command: [sh, -c]" and block[args + 1] == "            - |", block
    end = block.index("            - network-ready")
    script = "".join(line[14:] + "\n" for line in block[args + 2 : end])
    targets = []
    for line in block[end + 1 :]:
        if not line.startswith("            - "):
            break
        targets.append(line[len("            - "):])
    return image, script, targets


class NetworkReady(unittest.TestCase):
    """The Jobs of measure.sh run while the shop is closed, when the rule shop-closed selects every pod (store, varnish, api and
    keycloak among them): their first connections would be refused for ~200 ms (issue #1081). Each starts with network-ready,
    the file of the chart in the alpine image of the chart, for exactly the Services its commands use."""

    SCRIPT = (REPO / "infra/k8s/charts/shop/files/scripts/network-ready.sh").read_text()
    ALPINE = next(line.split(": ", 1)[1] for line in (REPO / "infra/k8s/charts/shop/values.yaml").read_text().splitlines() if line.startswith("  alpine: "))

    def jobs(self, **settings):
        results = Results()
        results.enterContext = self.enterContext
        _, out = results.measure("", "", STUB_NO_EXEC="1", **settings)
        applied = (out.parent / "applied.yaml").read_text()
        return {part.split("\n  name: ", 1)[1].split("\n", 1)[0]: part for part in applied.split("---\n") if "kind: Job" in part}

    def check(self, job, targets):
        found = network_ready(job)
        self.assertIsNotNone(found, job)
        image, script, actual = found
        self.assertEqual(self.ALPINE, image)
        self.assertEqual(self.SCRIPT, script)
        self.assertEqual(targets, actual)
        self.assertIn("limits: {memory: 128Mi}", job[job.index("- name: network-ready") : job.index("      containers:")])
        self.assertEqual(0, subprocess.run(["sh", "-n", "-c", script]).returncode)

    def test_the_jobs_of_the_reading_stages_wait_for_store_and_varnish(self):
        for stages, suffix in (("single open burst", ""), ("k6", "-k6")):
            with self.subTest(stages=stages):
                jobs = self.jobs(MEASURE_STAGES=stages)
                self.assertEqual(1, len(jobs), list(jobs))
                name, job = next(iter(jobs.items()))
                self.assertTrue(name.startswith("perf-measure-") and name.endswith(suffix), name)
                self.check(job, ["store:3000", "varnish:80"])

    def test_the_job_of_the_stage_shop_waits_for_store_api_and_keycloak_and_w13_for_postgres(self):
        jobs = self.jobs(MEASURE_STAGES="shop", MEASURE_DEMO_PROFILE="server")
        shop = jobs[next(name for name in jobs if name.endswith("-shop"))]
        self.check(shop, ["store:3000", "store-checkout:3000", "api:80", "keycloak:8080"])
        # The routes of the checkout go to store-checkout, as the ingress sends them (load/lib/config.js, CHECKOUT_PATHS).
        self.assertIn('{name: CHECKOUT_URL, value: "http://store-checkout:3000"}', shop)
        # W13 takes the initContainers of the CronJob queue-check (network-ready for postgres in the chart): its two commands read
        # only Postgres (demo-data:verify --only-orders; app:messaging:check, the Doctrine transports and failed).
        w13 = jobs[next(name for name in jobs if name.endswith("-w13"))]
        self.assertIn('initContainers: [{"name":"wait-postgres"', w13)
        self.assertIsNone(network_ready(w13))


if __name__ == "__main__":
    unittest.main()
