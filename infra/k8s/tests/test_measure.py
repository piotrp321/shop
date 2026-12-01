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
KUBECTL = r"""#!/bin/sh
echo "$@" >> "$STUB_DIR/docker.log"
case "$*" in
  *" python -I "*) cat > /dev/null ;;
  *" get jobs -o json"*) echo '{"items": []}' ;;
  *" get deployment api-profiler "*)
    [ "${STUB_PROFILER:-}" != unreadable ] || exit 1
    printf '%s' "${STUB_PROFILER:-0}" ;;
  *" get job perf-measure"*)
    if [ -e "$STUB_DIR/fetched" ] || [ -n "${STUB_NO_EXEC:-}" ]; then echo 1/; else echo /; fi ;;
  *" exec "*)
    [ -z "${STUB_NO_EXEC:-}" ] || exit 1
    case "$*" in
      *" test -e /w/ready"*) ;;
      *" cat /w/measure.log"*) cat "$STUB_FULL" ;;
      *" touch /w/fetched"*) touch "$STUB_DIR/fetched" ;;
      *) exit 1 ;;
    esac ;;
  *" logs job/perf-measure"*) cat "$STUB_TAIL" ;;
  *" apply "*) cat > /dev/null ;;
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

    def test_a_stage_missing_from_the_whole_log_fails_the_run(self):
        full = section("single") + section("open-leaf-1") + "##DONE\n"
        result, _ = self.measure(full, full)
        self.assertEqual(1, result.returncode, result.stdout + result.stderr)
        self.assertIn("stage(s): open-product-2", result.stderr)


if __name__ == "__main__":
    unittest.main()
