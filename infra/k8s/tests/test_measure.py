"""scripts/measure.sh and scripts/measure-lib.sh: only reading scenarios may run, and a measurement is complete only when the Job
and the tools finished and every ordered stage has its whole result (a single ##END, the exit code of k6 behind a pipe, a timed
out Job and a log of the Job cut to its end by the rotation of the kubelet must not pass for a result).
docker is a stub that logs its calls: a refused run must not call it (nothing is created in the cluster); in Results it plays
kubectl against a Job that has ended its stages."""

import json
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
    # As the Job prints it: the list of addresses without a final new line, then the output of run and report under ##TXT.
    return (f"##BEGIN {stage}\n##URLS {stage}\n{{\"entries\": []}}\n##TXT {stage}\nreport {stage}\n##META {stage}\n{{}}\n"
            f"##JSONL {stage}\n{{\"stage\": \"{stage}\"}}\n##END {stage}\n##RC {stage} exit=0\n")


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

    def test_the_results_come_whole_from_the_pod_whatever_the_rotation_kept(self):
        full = "".join(section(stage) for stage in self.STAGES) + "##DONE\n"
        tail = section("open-leaf-1") + "##DONE\n"  # kubectl logs: only the end of the log past the rotation
        result, out = self.measure(full, tail)
        self.assertEqual(0, result.returncode, result.stdout + result.stderr)
        for stage in self.STAGES:
            with self.subTest(stage=stage):
                self.assertEqual(f'{{"stage": "{stage}"}}\n', (out / f"{stage}.jsonl").read_text())
                self.assertEqual("{}\n", (out / f"{stage}.meta.json").read_text())
                self.assertEqual({"entries": []}, json.loads((out / f"{stage}.urls.json").read_text()))
                self.assertEqual(f"report {stage}\n", (out / f"{stage}.txt").read_text())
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


class ListingOptions(unittest.TestCase):
    """MEASURE_LISTING_KINDS, MEASURE_TARGET, MEASURE_BURST_KINDS and MEASURE_BURST_BACKGROUND: a wrong value is refused before the
    cluster is touched; the kinds are those of load/baseline.py."""

    def refused(self, **variables):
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
            environment = dict(os.environ, PATH=f"{tmp / 'bin'}:{os.environ['PATH']}", KUBE_DIR=str(tmp / "kube"), MEASURE_OUT=str(tmp / "out"), **variables)
            result = subprocess.run(["sh", str(SCRIPTS / "measure.sh")], env=environment, input="tak\n", capture_output=True, text=True)
            self.assertFalse(log.exists(), "docker (kubectl) was called before the validation")
            return result

    def test_the_kinds_of_listing_are_those_of_baseline(self):
        text = (REPO / "load/baseline.py").read_text()
        line = next(line for line in text.splitlines() if line.strip().startswith("kinds = [\"home\""))
        kinds = [k.strip(' "') for k in line.split("[", 1)[1].rsplit("]", 1)[0].split(",")]
        self.assertEqual(" ".join(kinds), lib('printf %s "$LISTING_KINDS"').stdout)

    def test_good_kinds_are_accepted_and_bad_ones_refused(self):
        for kinds, scope in (("leaf,leaf_filter", "listing"), ("home,home_deep,department,department_deep,leaf,leaf_filter,phrase,phrase_deep,phrase_filter", "listing"),
                             ("product,leaf", "any")):
            with self.subTest(kinds=kinds):
                self.assertEqual(0, lib('listing_kinds_valid "$1" "$2"', kinds, scope).returncode)
        for kinds, scope in (("", "listing"), ("product", "listing"), ("leaf,leaf", "listing"), ("leaf,", "listing"), (",leaf", "listing"),
                             ("leaf,,phrase", "listing"), ("leaf;touch", "listing"), ("Leaf", "listing"), ("cart", "any"), ("leaf filter", "listing")):
            with self.subTest(kinds=kinds):
                result = lib('listing_kinds_valid "$1" "$2"', kinds, scope)
                self.assertEqual(1, result.returncode)
                self.assertIn("measure:", result.stderr)

    def test_wrong_values_are_refused_with_exit_2_before_the_cluster(self):
        for variables in ({"MEASURE_LISTING_KINDS": "cart"}, {"MEASURE_LISTING_KINDS": "leaf,leaf"}, {"MEASURE_TARGET": "varnish"},
                          {"MEASURE_TARGET": "api;x"}, {"MEASURE_BURST_KINDS": "cart"}, {"MEASURE_BURST_BACKGROUND": "-1"},
                          {"MEASURE_BURST_BACKGROUND": "015"}, {"MEASURE_BURST_BACKGROUND": "ten"}, {"MEASURE_LISTING_RATES": "0"}):
            with self.subTest(variables=variables):
                result = self.refused(**variables)
                self.assertEqual(2, result.returncode, result.stdout + result.stderr)
                self.assertIn("measure:", result.stderr)


# baseline.py in the Job: urls writes a list, run writes the samples and the meta file; STUB_BG_RC is the exit code of the run of the
# background (burst-bg), STUB_BG_NO_META a run that crashed before the meta file. The background runs 2 s and the Job waits 0.5 s
# (instead of 30 s) before the burst, so that the order of the starts is fixed. Every call is logged with the time it started and ended.
BASELINE = r"""#!/bin/sh
echo "start $*" >> "$STUB_DIR/calls.log"
cmd="$1"; shift
case "$cmd" in
  urls) out="$3"; echo '{"entries":[1]}' > "$out" ;;
  run)
    out="$2"
    case "$out" in
      burst-bg.jsonl)
        sleep 2
        echo '{"s":1}' > "$out"
        [ -n "${STUB_BG_NO_META:-}" ] || echo '{}' > "$out.meta.json"
        echo "end $cmd $out" >> "$STUB_DIR/calls.log"
        exit "${STUB_BG_RC:-0}" ;;
    esac
    echo '{"s":1}' > "$out"; echo '{}' > "$out.meta.json" ;;
  report) echo "report $1" ;;
esac
echo "end $cmd $*" >> "$STUB_DIR/calls.log"
"""


class GeneratedJob(unittest.TestCase):
    """The script of the Job as measure.sh writes it, run with a stub of baseline.py in a directory of its own (the paths of the pod
    and the 30 s before the burst are replaced)."""

    def generate(self, **variables):
        tmp = pathlib.Path(self.enterContext(tempfile.TemporaryDirectory()))
        (tmp / "kube").mkdir()
        (tmp / "kube/config").write_text("apiVersion: v1\n")
        (tmp / "out").mkdir()
        (tmp / "bin").mkdir()
        (tmp / "full.log").write_text("")
        (tmp / "tail.log").write_text("")
        stub = tmp / "bin/docker"
        stub.write_text(KUBECTL)
        stub.chmod(0o755)
        environment = dict(os.environ, PATH=f"{tmp / 'bin'}:{os.environ['PATH']}", STUB_DIR=str(tmp), STUB_FULL=str(tmp / "full.log"),
                           STUB_TAIL=str(tmp / "tail.log"), STUB_NO_EXEC="1", KUBE_DIR=str(tmp / "kube"), MEASURE_OUT=str(tmp / "out"),
                           MEASURE_SEED="1000", MEASURE_RATES="2", MEASURE_LISTING_RATES="1 3", MEASURE_STEP_SECONDS="10", **variables)
        subprocess.run(["sh", str(SCRIPTS / "measure.sh")], env=environment, input="tak\n", capture_output=True, text=True, timeout=60)
        return tmp, (tmp / "out/measure-job.sh").read_text()

    def execute(self, tmp, job, **env):
        pod = tmp / "pod"
        pod.mkdir()
        (tmp / "baseline").write_text(BASELINE)
        job = (job.replace(". /m/lib.sh", f". {LIB}").replace("apk add --no-cache curl > /dev/null", ":")
               .replace("python3 /m/baseline.py", f"sh {tmp / 'baseline'}").replace("/w", str(pod)).replace("sleep 30", "sleep 0.5")
               .replace("hold_results", ": hold_results"))
        (tmp / "job.sh").write_text(job)
        result = subprocess.run(["sh", str(tmp / "job.sh")], env=dict(os.environ, STUB_DIR=str(tmp), **env), capture_output=True, text=True, timeout=60)
        return result, (pod / "measure.log").read_text(), (tmp / "calls.log").read_text().splitlines()

    def test_the_report_of_each_stage_comes_after_its_list_under_its_own_marker(self):
        tmp, job = self.generate(MEASURE_STAGES="single open burst", MEASURE_BURST_BACKGROUND="5")
        result, log, _ = self.execute(tmp, job)
        self.assertEqual(0, result.returncode, result.stderr)
        for stage in ("single", "open-product-2", "open-leaf-1", "burst", "burst-bg"):
            with self.subTest(stage=stage):
                section = log[log.index(f"##URLS {stage}\n"):log.index(f"##META {stage}\n")]
                urls, _, rest = section.partition(f"##TXT {stage}\n")
                self.assertEqual({"entries": [1]}, json.loads(urls.removeprefix(f"##URLS {stage}\n")))
                self.assertIn(f"report {stage}.jsonl", rest)

    def test_no_two_lists_share_a_seed_and_each_leaves_out_the_lists_before_it(self):
        _, job = self.generate(MEASURE_STAGES="single open burst", MEASURE_BURST_BACKGROUND="5")
        lines = [line for line in job.splitlines() if "$B urls" in line]
        names = ["single", "open-product-2", "open-leaf-1", "open-leaf-3", "burst", "burst-bg"]
        self.assertEqual(len(names), len(lines))
        for i, (name, line) in enumerate(zip(names, lines)):
            with self.subTest(list=name):
                self.assertIn(f" {name}-urls.json ", line)
                self.assertIn(f"--seed {1000 + i}", line)
                earlier = " ".join(f"{n}-urls.json" for n in names[:i])
                if earlier:
                    self.assertIn(f"--exclude {earlier} ", line)
                else:
                    self.assertNotIn("--exclude", line)

    def test_the_target_and_the_kinds_reach_every_run_and_the_default_is_as_before(self):
        _, job = self.generate(MEASURE_STAGES="open burst")
        runs = [line for line in job.splitlines() if "$B run" in line]
        self.assertTrue(all("--target" not in line for line in runs), runs)
        self.assertIn("--kinds leaf,leaf_filter;", job)
        self.assertNotIn("burst-bg", job)
        _, job = self.generate(MEASURE_STAGES="open burst", MEASURE_TARGET="store", MEASURE_LISTING_KINDS="phrase,phrase_filter",
                               MEASURE_BURST_KINDS="leaf,phrase", MEASURE_BURST_BACKGROUND="15")
        runs = [line for line in job.splitlines() if "$B run" in line]
        self.assertEqual(5, len(runs), runs)  # product 2, listings 1 and 3, the background, the burst
        for line in runs:
            with self.subTest(run=line):
                self.assertIn("--target store", line)
        self.assertIn("open-phrase-1.jsonl --mode open --rate 1 --duration 10 --kinds phrase,phrase_filter --target store;", job)
        self.assertIn("--mode burst --n 100 --rounds 3 --pause 90 --kinds leaf,phrase --target store;", job)
        self.assertIn("burst-bg.jsonl --mode open --rate 15 --duration 390 --kinds phrase,phrase_filter --target store", job)

    def test_the_background_runs_around_the_burst_and_has_its_own_whole_section(self):
        tmp, job = self.generate(MEASURE_STAGES="burst", MEASURE_BURST_BACKGROUND="15")
        result, log, calls = self.execute(tmp, job)
        self.assertEqual(0, result.returncode, result.stderr)
        started = [c for c in calls if c.startswith("start run")]
        self.assertIn("burst-bg.jsonl", started[0])  # the background leaves first
        self.assertIn("burst.jsonl", started[1])
        self.assertLess(calls.index(next(c for c in calls if c.startswith("start run burst-urls.json"))),
                        calls.index("end run burst-bg.jsonl"))  # the burst runs while the background is still sending
        out = tmp / "out"
        self.assertNotIn("##FAILED", log)
        self.assertIn("##RC burst-bg exit=0", log)
        self.assertEqual(0, lib('log_problem "$1"', str(tmp / "pod/measure.log")).returncode)
        (out / "burst.jsonl").write_text("{}\n")
        (out / "burst-bg.jsonl").write_text("{}\n")
        self.assertEqual(0, lib('stages_problem "$1" "$2" "burst burst-bg"', str(tmp / "pod/measure.log"), str(out)).returncode)
        self.assertLess(log.index("##END burst\n"), log.index("##BEGIN burst-bg\n"))

    def test_a_background_that_crashed_fails_the_measurement(self):
        for env in ({"STUB_BG_RC": "3"}, {"STUB_BG_NO_META": "1"}):
            with self.subTest(env=env):
                tmp, job = self.generate(MEASURE_STAGES="burst", MEASURE_BURST_BACKGROUND="15")
                _, log, _ = self.execute(tmp, job, **env)
                self.assertIn("##FAILED burst-bg", log)
                self.assertEqual(1, lib('log_problem "$1"', str(tmp / "pod/measure.log")).returncode)
        tmp, job = self.generate(MEASURE_STAGES="burst", MEASURE_BURST_BACKGROUND="15")
        _, log, _ = self.execute(tmp, job, STUB_BG_RC="1")  # failed requests: a result, not a crash
        self.assertIn("##RC burst-bg exit=1", log)


class Exclusion(unittest.TestCase):
    """baseline.py urls against a stub of the API: --exclude leaves out every address of the earlier lists, --kinds and --products
    give the number of addresses asked for each target, also when a kind runs out and after an exclusion."""

    def setUp(self):
        import http.server
        import json
        import threading
        import urllib.parse

        requests = self.requests_list = []
        leaves = [{"id": f"c{i}", "path": f"dzial/c{i}", "children": []} for i in range(30)]
        tree = [{"id": "d", "path": "dzial", "children": leaves}]
        items = [{"name": f"Produkt {w}", "slug": f"p-{w}"} for w in ("alfa", "beta", "gamma", "delta", "epsilon", "zeta")]

        class Api(http.server.BaseHTTPRequestHandler):
            def do_GET(self):
                url = urllib.parse.urlparse(self.path)
                requests.append(url.path)
                if url.path == "/api/v1/categories":
                    body = tree
                elif url.path == "/api/v1/products":
                    body = {"items": items, "total": 6, "facets": {"options": [{"axis": "Kolor", "values": [{"value": "czarny"}, {"value": "biały"}]}],
                                                                  "price": {"min": 1000, "max": 90000}}}
                elif url.path == "/api/v1/sitemap/product-chunks":
                    body = {"chunks": [{"key": f"k{c}"} for c in range(10)]}
                elif url.path == "/api/v1/sitemap/products":
                    chunk = urllib.parse.parse_qs(url.query)["chunk"][0]
                    body = {"items": [{"slug": f"s-{chunk}-{i}"} for i in range(60)]}
                else:
                    self.send_error(404)
                    return
                data = json.dumps(body).encode()
                self.send_response(200)
                self.send_header("Content-Type", "application/json")
                self.end_headers()
                self.wfile.write(data)

            def log_message(self, *args):
                pass

        self.server = http.server.ThreadingHTTPServer(("127.0.0.1", 0), Api)
        threading.Thread(target=self.server.serve_forever, daemon=True).start()
        self.addCleanup(self.server.server_close)
        self.addCleanup(self.server.shutdown)
        self.api = f"http://127.0.0.1:{self.server.server_address[1]}"
        self.tmp = pathlib.Path(self.enterContext(tempfile.TemporaryDirectory()))

    def urls(self, out, *extra):
        return subprocess.run(["python3", "-I", str(REPO / "load/baseline.py"), "urls", self.api, "http://store", str(self.tmp / out), *extra],
                              capture_output=True, text=True, timeout=60)

    def paths(self, name):
        import json
        return {e["path"] for e in json.loads((self.tmp / name).read_text())["entries"]}

    def test_a_list_leaves_out_the_addresses_of_the_lists_before_it(self):
        self.assertEqual(0, self.urls("a.json", "--listings", "60", "--products", "10", "--seed", "1").returncode)
        result = self.urls("b.json", "--listings", "60", "--products", "10", "--seed", "1", "--exclude", str(self.tmp / "a.json"))
        self.assertEqual(0, result.returncode, result.stderr)  # the same seed: without the exclusion the lists would be equal
        self.assertEqual(set(), self.paths("a.json") & self.paths("b.json"))
        result = self.urls("c.json", "--listings", "60", "--products", "10", "--seed", "2", "--exclude", str(self.tmp / "a.json"), str(self.tmp / "b.json"))
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual(set(), (self.paths("a.json") | self.paths("b.json")) & self.paths("c.json"))

    def entries(self, name, target="api"):
        import json
        return [e for e in json.loads((self.tmp / name).read_text())["entries"] if e["target"] == target]

    def test_the_listings_are_of_the_given_kinds_even_when_one_runs_out(self):
        # home has one address: the other kind fills the list, so one target holds the number of listings asked for
        for kinds in ("leaf,leaf_filter", "home,leaf_filter", "home,leaf"):
            with self.subTest(kinds=kinds):
                result = self.urls("k.json", "--listings", "25", "--products", "0", "--kinds", kinds, "--seed", "3")
                self.assertEqual(0, result.returncode, result.stderr)
                entries = self.entries("k.json")
                self.assertEqual(25, len(entries))
                self.assertEqual(set(), {e["kind"] for e in entries} - set(kinds.split(",")))

    def test_a_kind_that_cannot_fill_the_list_is_an_error_and_no_list(self):
        result = self.urls("h.json", "--listings", "5", "--products", "0", "--kinds", "home", "--seed", "3")
        self.assertEqual(2, result.returncode)
        self.assertIn("different listings", result.stderr)
        self.assertFalse((self.tmp / "h.json").exists())

    def test_an_unknown_kind_is_refused(self):
        result = self.urls("u.json", "--listings", "5", "--kinds", "leaf,cart")
        self.assertEqual(2, result.returncode)
        self.assertIn("unknown kind", result.stderr)

    def test_one_target_holds_every_product_asked_for_also_after_an_exclusion(self):
        # 120 is not a multiple of the 50 products taken from one sitemap chunk; the second list leaves out the first one
        self.assertEqual(0, self.urls("p1.json", "--listings", "0", "--products", "120", "--seed", "4").returncode)
        result = self.urls("p2.json", "--listings", "0", "--products", "120", "--seed", "4", "--exclude", str(self.tmp / "p1.json"))
        self.assertEqual(0, result.returncode, result.stderr)
        for name in ("p1.json", "p2.json"):
            entries = self.entries(name)
            self.assertEqual(120, len(entries))
            self.assertEqual({"product"}, {e["kind"] for e in entries})
        self.assertEqual(set(), self.paths("p1.json") & self.paths("p2.json"))

    def test_no_product_asked_reads_no_sitemap(self):
        result = self.urls("n.json", "--listings", "5", "--products", "0", "--kinds", "leaf")
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual(5, len(self.entries("n.json")))
        self.assertEqual([], [r for r in self.requests_list if "sitemap" in r])

    def test_an_exclusion_that_cannot_be_read_is_an_error_and_no_list(self):
        (self.tmp / "bad.json").write_text("not json")
        for name in ("bad.json", "missing.json"):
            with self.subTest(name=name):
                result = self.urls("d.json", "--listings", "10", "--products", "5", "--exclude", str(self.tmp / name))
                self.assertEqual(2, result.returncode)
                self.assertIn("cannot read the addresses to leave out", result.stderr)
                self.assertFalse((self.tmp / "d.json").exists())



class OpenModeMemory(unittest.TestCase):
    """baseline.py run --mode open keeps its memory flat over a long run: a finished request thread is joined while the run
    goes on (under Python 3.13 an unjoined finished thread keeps its stack, about 10 KB each, so a W9 run of 54 000 requests
    grew the pod to 0.9 of its 1 GiB limit), and the stop rule counts failures as they come instead of rescanning every sample
    at every send (which made the late sends grow with the length of the run)."""

    def load(self):
        import importlib.util
        spec = importlib.util.spec_from_file_location("baseline_under_test", REPO / "load/baseline.py")
        module = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(module)
        return module

    def test_finished_threads_are_joined_during_the_run_and_the_stop_rule_still_holds(self):
        import argparse
        import threading
        baseline = self.load()
        tracked, worst = [], [0]

        class Tracked(threading.Thread):
            def __init__(self, *args, **kwargs):
                waiting = sum(1 for t in tracked if not t.is_alive() and not t.joined)
                worst[0] = max(worst[0], waiting)
                super().__init__(*args, **kwargs)
                self.joined = False
                tracked.append(self)

            def join(self, timeout=None):
                super().join(timeout)
                self.joined = not self.is_alive()

        baseline.threading.Thread = Tracked
        fail_from = [None]

        def fetch(base, entry, label, scheduled=None):
            index = int(entry["path"].rsplit("=", 1)[1])
            ok = fail_from[0] is None or index < fail_from[0]
            return {"label": label, "kind": entry["kind"], "target": "api", "path": entry["path"], "headers": {}, "status": 200 if ok else 503,
                    "late": 0.0, "total": 0.001, "ok": ok}

        baseline.fetch = fetch
        tmp = pathlib.Path(self.enterContext(tempfile.TemporaryDirectory()))
        urls = tmp / "urls.json"
        urls.write_text(json.dumps({"api": "http://api", "store": "http://store",
                                    "entries": [{"kind": "leaf", "target": "api", "path": f"/x?i={i}"} for i in range(1500)]}))

        def run(rate, duration, out):
            args = argparse.Namespace(urls=str(urls), out=str(tmp / out), mode="open", rate=rate, duration=duration, kinds=None, target=None,
                                      n=None, rounds=3, pause=0)
            with self.assertRaises(SystemExit) as stop:
                baseline.run(args)
            return stop.exception.code, json.loads((tmp / (out + ".meta.json")).read_text())

        code, meta = run(500, 3, "a.jsonl")
        self.assertEqual(0, code)
        self.assertEqual(1500, meta["finished"])
        self.assertTrue(all(t.joined for t in tracked))
        self.assertLess(worst[0], 300, "finished request threads wait for the end of the run to be joined")

        fail_from[0] = 100  # every request from the 100th on fails: the run stops once more than 20% of the finished ones failed
        code, meta = run(500, 3, "b.jsonl")
        self.assertEqual(1, code)
        self.assertIn("more than 20%", meta["aborted"])
        self.assertLess(meta["sent"], 200)


if __name__ == "__main__":
    unittest.main()
