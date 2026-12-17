"""The CI workflows (.github/workflows/ci.yml and quick.yml, read as JSON from scripts/render.sh): the required checks `checks`
and `e2e` of main report their result for every change (never skipped by `if:`), `checks` fails when the smoke test or the
store checks of the full scope failed, the report of the CI time (docs/features/ci/spec.md) only looks at the run, and a
manual run has a group of its own. A push to main runs nothing here (deploy.yml deploys it).

quick.yml is the check `quick` of pull requests into develop: one job, no step that runs on a draft, a failed task fails it,
and no job of ci.yml carries that name or runs for a pull request into develop."""

import copy
import json
import os
import subprocess
import tempfile
import unittest

from support import RENDER, REPO

workflow = json.loads((RENDER / "workflows" / "ci.yml.json").read_text())
quick = json.loads((RENDER / "workflows" / "quick.yml.json").read_text())
# The gates `checks` and `e2e` run in every run that is not cancelled, and so does the report.
GATE_IF = "${{ !cancelled() }}"
REPORT_IF = GATE_IF


def problems(wf):
    """What breaks the contract of the required checks and of the report job; empty for the real workflow."""
    found = []
    jobs = wf["jobs"]
    for required in ("checks", "e2e"):
        job = jobs.get(required)
        if job is None:
            found.append(f"the required check {required} is missing")
            continue
        if "ci-report" in (job.get("needs") or []):
            found.append(f"{required} waits for ci-report")
        if job.get("if") != GATE_IF:
            found.append(f"{required} does not report when a part failed: if is {job.get('if')!r}")
    report = jobs.get("ci-report")
    if report is None:
        found.append("the job ci-report is missing")
    else:
        if sorted(report.get("needs") or []) != ["checks", "e2e", "scope"]:
            found.append(f"ci-report must wait for scope, checks and e2e, needs is {report.get('needs')!r}")
        if report.get("if") != REPORT_IF:
            found.append("ci-report must run also after a failed run and not for skipped gates: if is not " + REPORT_IF)
        if report.get("continue-on-error") is not True:
            found.append("ci-report must not fail the run (continue-on-error: true) while the budget is in mode report")
    group = wf["concurrency"]["group"]
    if "github.run_id" not in group:
        found.append(f"a manual run needs a concurrency group of its own (github.run_id): {group}")
    if set(wf["on"]) != {"pull_request", "workflow_dispatch"} or wf["on"]["pull_request"].get("branches") != ["main"]:
        found.append("ci.yml must run for pull requests into main and by hand only")
    checks = jobs.get("checks", {})
    if not {"scope", "checks-part", "smoke", "store-checks"} <= set(checks.get("needs") or []):
        found.append("checks must wait for scope, checks-part, smoke and store-checks")
    script = "".join(step.get("run", "") for step in checks.get("steps", []))
    for result in ("SCOPE_RESULT", "PARTS_RESULT", "SMOKE_RESULT", "STORE_CHECKS_RESULT"):
        if f"${result}" not in script:
            found.append(f"checks does not look at {result}")
    for job in ("smoke", "store-checks"):
        if "continue-on-error" in jobs.get(job, {}):
            found.append(f"{job} can fail without failing checks")
    return found


class CiWorkflow(unittest.TestCase):
    def changed(self, change):
        copied = copy.deepcopy(workflow)
        change(copied)
        return copied

    def test_the_real_workflow_has_no_problems(self):
        self.assertEqual([], problems(workflow))

    def test_a_report_job_that_a_required_check_waits_for_is_found(self):
        found = problems(self.changed(lambda w: w["jobs"]["checks"]["needs"].append("ci-report")))
        self.assertTrue(any("checks waits for ci-report" in line for line in found), found)

    def test_a_required_check_skipped_when_a_part_fails_is_found(self):
        for job in ("checks", "e2e"):
            found = problems(self.changed(lambda w, job=job: w["jobs"][job].update({"if": "${{ success() }}"})))
            self.assertTrue(any(f"{job} does not report" in line for line in found), found)

    def test_a_report_job_that_can_fail_the_run_or_be_skipped_is_found(self):
        self.assertTrue(problems(self.changed(lambda w: w["jobs"]["ci-report"].pop("continue-on-error"))))
        self.assertTrue(problems(self.changed(lambda w: w["jobs"]["ci-report"].update({"if": "${{ success() }}"}))))
        self.assertTrue(problems(self.changed(lambda w: w["jobs"]["ci-report"].update({"needs": ["checks"]}))))
        self.assertTrue(problems(self.changed(lambda w: w["jobs"]["ci-report"].update({"if": "${{ !cancelled() && needs.checks.result != 'skipped' }}"}))))

    def test_a_manual_run_in_the_group_of_the_commit_is_found(self):
        found = problems(self.changed(lambda w: w["concurrency"].update({"group": "ci-${{ github.sha }}"})))
        self.assertTrue(any("concurrency group" in line for line in found), found)

    def test_a_gate_that_lets_a_failed_smoke_test_or_store_check_through_is_found(self):
        self.assertTrue(problems(self.changed(lambda w: w["jobs"]["checks"]["needs"].remove("smoke"))))
        self.assertTrue(problems(self.changed(lambda w: w["jobs"]["store-checks"].update({"continue-on-error": True}))))
        self.assertTrue(problems(self.changed(lambda w: w["jobs"]["checks"]["steps"][0].update(run="exit 0"))))
        self.assertTrue(problems(self.changed(lambda w: w["on"].update(push={"branches": ["main"]}))))

    def test_a_missing_report_job_is_found(self):
        self.assertTrue(problems(self.changed(lambda w: w["jobs"].pop("ci-report"))))

    def test_only_the_quick_level_pulls_ci_images_from_the_registry(self):
        # Any run of the repository can push a tag to the registry (security audit 2026-12-02, N2), so a run that main or a
        # deployment depends on builds every image from the GitHub Actions cache; ghcr-image.sh pulls only with GHCR_PULL=true.
        self.assertEqual("true", quick["env"]["GHCR_PULL"])
        self.assertEqual(["develop"], quick["on"]["pull_request"]["branches"])
        self.assertNotIn("GHCR_PULL", json.dumps(workflow))
        for gate in ("demo-data.yml", "store-checks.yml", "deploy.yml"):
            text = (RENDER / "workflows" / f"{gate}.json").read_text()
            self.assertNotIn("GHCR_PULL", text, gate)
            self.assertNotIn("ghcr-image.sh pull", text, gate)
        # The stack start shared with store-checks.yml waits for prebuilt images only when the caller pulled them.
        action = (REPO / ".github/actions/start-stack/action.yml").read_text()
        self.assertNotIn("GHCR_PULL", action)
        self.assertNotIn("ghcr-image.sh pull", action)
        self.assertNotIn("prebuilt", (RENDER / "workflows" / "store-checks.yml.json").read_text())


def quick_problems(wf):
    """What breaks the contract of the check `quick` (quick.yml); empty for the real workflow."""
    found = []
    if list(wf["jobs"]) != ["quick"]:
        found.append(f"quick.yml must have exactly the job quick: {list(wf['jobs'])}")
        return found
    job = wf["jobs"]["quick"]
    # The job is never skipped (a skipped job counts as a passed required check) and carries the name `quick` only when it
    # tests: a draft gets another name, so no check `quick` exists on it.
    if "if" in job or "continue-on-error" in job or "needs" in job:
        found.append("the job quick must not be skipped, wait for another job or fail silently")
    if job.get("name") != "${{ github.event.pull_request.draft && 'draft (no CI)' || 'quick' }}":
        found.append(f"the name of the job must be quick except on a draft: {job.get('name')!r}")
    # Every step carries a condition, so a draft runs only the echo (and a step that has none would run on it).
    for step in job["steps"]:
        if "if" not in step:
            found.append(f"the step {step.get('name', step.get('uses'))!r} has no condition and would run on a draft")
    triggers = wf["on"]
    if list(triggers) != ["pull_request"] or triggers["pull_request"].get("branches") != ["develop"]:
        found.append("quick.yml must run only for pull requests into develop")
    types = triggers["pull_request"].get("types", [])
    if "edited" in types or "ready_for_review" not in types:
        found.append("the types must have ready_for_review and no edited (a changed base starts no run)")
    wait = [step for step in job["steps"] if "background.sh wait" in step.get("run", "") and "exit " in step.get("run", "")]
    if len(wait) != 1 or '!cancelled()' not in wait[0]["if"]:
        found.append("one step must wait for the tasks of the run, also after a failed step, and fail on any failure")
    return found


def registry_writers(wf):
    """The jobs whose token may push to the registry: by their own permissions, or by those of the workflow."""
    return sorted(
        name for name, job in wf["jobs"].items()
        if job.get("permissions", wf.get("permissions", {})).get("packages") == "write"
    )


def image_pushers(wf):
    """The jobs with a step that pushes a prebuilt CI image (.github/scripts/ghcr-image.sh push)."""
    return sorted(
        name for name, job in wf["jobs"].items()
        if any("ghcr-image.sh push" in step.get("run", "") for step in job.get("steps", []))
    )


class Permissions(unittest.TestCase):
    """The token of a job has only what the job needs: the workflows give `contents: read`, and the registry can be written
    only by the jobs that push a prebuilt CI image."""

    def test_the_workflows_give_only_the_reading_of_the_repository(self):
        for name, wf in (("ci.yml", workflow), ("quick.yml", quick)):
            with self.subTest(workflow=name):
                self.assertEqual({"contents": "read"}, wf["permissions"])

    def test_only_the_jobs_that_push_ci_images_can_write_packages(self):
        self.assertEqual(["checks-part", "e2e-shard"], image_pushers(workflow))
        self.assertEqual(["quick"], image_pushers(quick))
        for name, wf in (("ci.yml", workflow), ("quick.yml", quick)):
            with self.subTest(workflow=name):
                self.assertEqual(image_pushers(wf), registry_writers(wf))
                for job in image_pushers(wf):
                    self.assertEqual({"contents": "read", "packages": "write"}, wf["jobs"][job]["permissions"])

    def test_no_job_has_more_than_reading_besides_the_registry(self):
        for name, wf in (("ci.yml", workflow), ("quick.yml", quick)):
            for job_name, job in wf["jobs"].items():
                with self.subTest(workflow=name, job=job_name):
                    granted = dict(job.get("permissions", {}))
                    granted.pop("packages", None)
                    self.assertEqual(set(), {scope for scope, level in granted.items() if level != "read"})

    def test_a_workflow_that_gives_every_job_the_registry_is_found(self):
        copied = copy.deepcopy(workflow)
        copied["permissions"]["packages"] = "write"
        self.assertNotEqual(image_pushers(copied), registry_writers(copied))


class Quick(unittest.TestCase):
    """quick.yml: the job `quick` and the shell of its plan and wait steps."""

    def changed(self, change):
        copied = copy.deepcopy(quick)
        change(copied)
        return copied

    def step(self, name):
        return next(step for step in quick["jobs"]["quick"]["steps"] if step.get("name", "").startswith(name))

    def test_the_real_workflow_has_no_problems(self):
        self.assertEqual([], quick_problems(quick))

    def test_the_ways_to_a_fake_green_check_are_found(self):
        job = lambda w: w["jobs"]["quick"]
        for change, expected in (
            (lambda w: job(w).update({"if": "${{ !cancelled() }}"}), "must not be skipped"),
            (lambda w: job(w).update(name="quick"), "name of the job"),
            (lambda w: job(w).update({"continue-on-error": True}), "must not be skipped"),
            (lambda w: job(w)["steps"][1].pop("if"), "has no condition"),
            (lambda w: w["jobs"].update(other={"steps": []}), "exactly the job quick"),
            (lambda w: w["on"]["pull_request"]["types"].append("edited"), "no edited"),
            (lambda w: w["on"]["pull_request"].update(branches=["develop", "main"]), "only for pull requests into develop"),
            (lambda w: w["on"].update(push={"branches": ["develop"]}), "only for pull requests into develop"),
            (lambda w: next(s for s in job(w)["steps"] if "exit " in s.get("run", "") and "wait" in s["run"]).update({"if": "success()"}), "must wait for the tasks"),
        ):
            with self.subTest(expected):
                self.assertTrue(any(expected in line for line in quick_problems(self.changed(change))), expected)

    def test_the_plan_names_the_parts_and_the_images_they_need(self):
        plan = self.step("Plan")["run"]
        for parts, expected_parts, images in (
            ("", "", ""),
            ("scripts", "scripts", ""),
            ("api scripts", "api scripts contract", "api store admin"),
            ("store scripts", "store scripts contract", "api store admin"),
            ("varnish scripts", "varnish scripts", ""),
            ("e2e scripts", "e2e scripts", "e2e"),
            ("api store admin varnish e2e scripts", "api store admin varnish e2e scripts contract", "api store admin e2e"),
        ):
            with tempfile.TemporaryDirectory() as tmp:
                os.makedirs(os.path.join(tmp, ".github", "scripts"))
                with open(os.path.join(tmp, ".github", "scripts", "scope.sh"), "w") as file:
                    file.write(f'#!/bin/sh\n[ "$1" = --quick ] && echo "{parts}"\n')
                output = os.path.join(tmp, "output")
                run = subprocess.run(["sh", "-eu", "-c", plan], cwd=tmp, capture_output=True, text=True,
                                     env={"PATH": os.environ["PATH"], "GITHUB_OUTPUT": output, "PR_BASE_SHA": "b", "PR_HEAD_SHA": "h"})
                self.assertEqual(0, run.returncode, run.stderr)
                with open(output) as result:
                    written = dict(line.split("=", 1) for line in result.read().splitlines())
                self.assertEqual({"parts": expected_parts, "images": images}, written, parts)

    def test_a_failed_task_fails_the_wait_step_and_no_task_does_not(self):
        wait = self.step("Wait for the checks")["run"]
        for tasks, green in ((["true"], True), (["true", "false"], False), (["false"], False), ([], True)):
            with tempfile.TemporaryDirectory() as tmp:
                env = {"PATH": os.environ["PATH"], "RUNNER_TEMP": tmp}
                for name, command in zip(("check-api", "tests-store"), tasks):
                    subprocess.run(["sh", str(REPO / ".github/scripts/background.sh"), "start", name, command], env=env, check=True)
                run = subprocess.run(["sh", "-c", wait], cwd=REPO, env=env, capture_output=True, text=True)
                self.assertEqual(green, run.returncode == 0, (tasks, run.stdout, run.stderr))


if __name__ == "__main__":
    unittest.main()
