"""The CI workflows (.github/workflows/ci.yml and quick.yml, read as JSON from scripts/render.sh): the required checks `checks`
and `e2e` of main report their result for every change, the report of the CI time (docs/features/ci/spec.md) only looks at
the run, and a manual run has a group of its own, so it neither cancels nor is cancelled by another run.

The levels of a ci.yml run (the output `level` of the job `scope`): `normal` is the CI of a pull request into main, of a push
to main and of a manual run; `verified` a push to main whose tree a full run already passed. The tests evaluate the
conditions of the jobs for each level and run the shell of the scope job against fake scripts, and each rule has a breaking
attempt: `checks` or `e2e` reported where they were not produced, the evidence uploaded for anything but a full green run,
or a push to main skipped for any reason but the exit 0 of ci-verified.sh.

quick.yml is the check `quick` of pull requests into develop: one job, no step that runs on a draft, a failed task fails it,
and no job of ci.yml carries that name or runs for a pull request into develop."""

import copy
import json
import os
import re
import subprocess
import tempfile
import unittest

from support import RENDER, REPO

workflow = json.loads((RENDER / "workflows" / "ci.yml.json").read_text())
quick = json.loads((RENDER / "workflows" / "quick.yml.json").read_text())
# The gates `checks` and `e2e` are never skipped by a level: they run in every run that is not cancelled and either require
# (the name of the required check) or only echo (another name). The report is for the runs that ran the full CI.
GATE_IF = "${{ !cancelled() }}"
REPORT_IF = "${{ !cancelled() && needs.scope.outputs.level != 'verified' }}"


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
    if "github.run_id" not in group or "workflow_dispatch" not in group:
        found.append(f"a manual run needs a concurrency group of its own (github.run_id): {group}")
    if "workflow_dispatch" not in wf["on"]:
        found.append("the trigger workflow_dispatch is missing")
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
        self.assertTrue(problems(self.changed(lambda w: w["jobs"]["ci-report"].update({"if": "${{ !cancelled() }}"}))))
        self.assertTrue(problems(self.changed(lambda w: w["jobs"]["ci-report"].update({"needs": ["checks"]}))))
        self.assertTrue(problems(self.changed(lambda w: w["jobs"]["ci-report"].update({"if": "${{ !cancelled() && needs.checks.result != 'skipped' }}"}))))

    def test_a_manual_run_in_the_group_of_the_commit_is_found(self):
        found = problems(self.changed(lambda w: w["concurrency"].update({"group": "ci-${{ github.sha }}"})))
        self.assertTrue(any("concurrency group" in line for line in found), found)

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


class Context(dict):
    """The values of the expression contexts (needs.*, matrix.*); a name that is not given is the empty string, like GitHub."""

    def __missing__(self, key):
        return ""


def evaluate(expression, needs_results=None, **values):
    """The few operators of the conditions (!cancelled(), success(), ==, !=, &&, ||, !, contains(fromJSON('[..]'), x)) on
    the names of the contexts that the keyword arguments give (dots become underscores: needs_scope_outputs_level).
    `needs_results` are the results of the jobs that the job needs: success() holds only when all are `success` (GitHub:
    a job without a status function runs only then), failure() when one failed; without them the functions hold.
    The run is never cancelled here."""
    context = Context({name.replace("_", "."): value for name, value in values.items()})
    results = needs_results
    ok = results is None or all(result == "success" for result in results)
    bad = results is not None and any(result == "failure" for result in results)
    python = expression.strip().removeprefix("${{").removesuffix("}}")
    python = python.replace("!cancelled()", " True ").replace("success()", f" {ok} ").replace("failure()", f" {bad} ")
    python = python.replace("always()", " True ")
    python = re.sub(r"!(?!=)", " not ", python)
    python = re.sub(r"contains\(fromJSON\('(\[[^']*\])'\),\s*([\w.]+)\)", r"(\2 in \1)", python)
    python = re.sub(r"\b(?:needs|matrix)(?:\.[\w-]+)+", lambda m: f"C[{m.group(0)!r}]", python)
    python = python.replace("&&", " and ").replace("||", " or ")
    python = re.sub(r"\btrue\b", "True", python)
    python = re.sub(r"\bfalse\b", "False", python)
    return eval(python, {"__builtins__": {}}, {"C": context})  # noqa: S307 - our own workflow, fixed vocabulary


LEVELS = ("normal", "verified", "")
LEVEL = "needs.scope.outputs.level"


def level_values(level, scope="full", k8s="yes", **more):
    return {"needs_scope_outputs_level": level, "needs_scope_outputs_scope": scope, "needs_scope_outputs_k8s": k8s, **more}


def runs(wf, job, level, **more):
    """Whether the job starts at the level (its `if` holds); a job without `if` always starts when its needs did. The needs
    all succeeded unless `needs_<job>_result` says otherwise."""
    condition = wf["jobs"][job].get("if")
    needs = wf["jobs"][job].get("needs") or []
    results = [more.get(f"needs_{name}_result", "success") for name in ([needs] if isinstance(needs, str) else needs)]
    return True if condition is None else bool(evaluate(condition, needs_results=results, **level_values(level, **more)))


def step_runs(step, level):
    """Whether a step of a gate job runs at the level; its condition only reads the level."""
    condition = step.get("if")
    return True if condition is None else bool(evaluate(condition, **level_values(level)))


def check_name(wf, job, level):
    """The name of the check the job reports at the level."""
    name = wf["jobs"][job].get("name", job)
    # A name that is only partly an expression (`checks part ${{ matrix.name }}`) is never the bare word `quick`.
    return evaluate(name, **level_values(level)) if name.startswith("${{") else name


def level_problems(wf):
    """What breaks the rules of the levels; empty for the real workflow."""
    found = []
    jobs = wf["jobs"]
    # What runs where: (job, level) -> must it start. The gates are never skipped by a level (a skipped job counts as passed,
    # under whatever name GitHub shows for it).
    wanted = {}
    for level in LEVELS:
        for gate in ("checks", "e2e"):
            wanted[(gate, level)] = True
        for job in ("checks-part", "e2e-shard", "ci-report"):
            wanted[(job, level)] = level != "verified"
    for (job, level), expected in wanted.items():
        if job not in jobs:
            found.append(f"the job {job} is missing")
        elif runs(wf, job, level) != expected:
            found.append(f"{job} {'does not run' if expected else 'runs'} at the level {level!r}")
    if "quick" in jobs or any(check_name(wf, job, level) == "quick" for job in jobs for level in LEVELS):
        found.append("a job of ci.yml is named quick: the check belongs to quick.yml")
    # The checks `checks` and `e2e` are required by main-merge: a job skipped by `if:` under its real name counts as passed on
    # the head commit. So the names exist only where the tests ran or the gate reports a failure: the normal level and an
    # empty level (a scope job that gave no outputs).
    for level in LEVELS:
        for gate in ("checks", "e2e"):
            named = [job for job in jobs if check_name(wf, job, level) == gate]
            if level == "verified" and named:
                found.append(f"a job is named {gate} at the level {level!r}: {named}")
            if level in ("normal", "") and named != [gate]:
                found.append(f"the jobs named {gate} at the level {level!r} are {named}, not the job {gate}")
    if "edited" in wf["on"]["pull_request"].get("types", []):
        found.append("a changed base or title starts a run (edited), which would skip its gates under their names")
    # Every gate has one step that requires and one that only echoes, exactly one of them per level: the real one where the
    # gate applies (the normal level, and everywhere the level is missing, so a scope job that produced no level fails the
    # gate), the echo elsewhere. The name follows the same split.
    for gate, others, parts in (("checks", "PARTS_RESULT", "checks-part"), ("e2e", "SHARDS_RESULT", "e2e-shard")):
        job = jobs.get(gate)
        if job is None:
            continue
        real = [step for step in job["steps"] if "SCOPE_RESULT" in step.get("env", {})]
        echo = [step for step in job["steps"] if step not in real]
        if len(real) != 1 or len(echo) != 1:
            found.append(f"{gate} must have one step that requires and one that only echoes")
            continue
        if not echo[0]["run"].lstrip().startswith("echo ") or "exit" in echo[0]["run"] or "continue-on-error" in echo[0]:
            found.append(f"the echo step of {gate} must only echo")
        script = real[0]["run"]
        for needle in ('"$SCOPE_RESULT" != success', f'"${others}" != success', 'exit "$status"'):
            if needle not in script:
                found.append(f"the step that requires of {gate} does not check {needle}")
        results = real[0]["env"]
        if results.get("SCOPE_RESULT") != "${{ needs.scope.result }}":
            found.append(f"the step that requires of {gate} does not read the result of scope")
        if results.get(others) != "${{ needs." + parts + ".result }}":
            found.append(f"the step that requires of {gate} does not read the result of {parts}")
        if sorted(job.get("needs") or []) != sorted(["scope", parts]):
            found.append(f"{gate} must wait for scope and {parts}: needs is {job.get('needs')!r}")
        if "continue-on-error" in job:
            found.append(f"{gate} can fail without failing the check")
        for level in LEVELS:
            applies = level in ("normal", "")
            if step_runs(real[0], level) != applies:
                found.append(f"the step that requires of {gate} {'does not run' if applies else 'runs'} at the level {level!r}")
            if step_runs(echo[0], level) != (not applies):
                found.append(f"the echo step of {gate} {'runs' if applies else 'does not run'} at the level {level!r}")
            # The name of the required check goes with the step that requires, no other.
            if (check_name(wf, gate, level) == gate) != applies:
                found.append(f"{gate} is named {check_name(wf, gate, level)!r} at the level {level!r}")
    # The parts: the same work as before the levels went (the scope of the change decides).
    matrix = jobs["checks-part"]["strategy"]["matrix"]["include"]
    env = jobs["checks-part"]["env"]
    old_part_active = (
        "${{ (needs.scope.outputs.scope == 'full' && (matrix.name != 'k8s' || needs.scope.outputs.k8s == 'yes'))"
        " || needs.scope.outputs.scope == matrix.also }}"
    )
    for part in matrix:
        for scope in ("full", "docs", "tooling", "k8s"):
            for k8s in ("yes", "no"):
                normal = level_values("normal", scope, k8s, matrix_name=part["name"], matrix_apps=part["apps"], matrix_also=part["also"])
                if bool(evaluate(env["PART_ACTIVE"], **normal)) != bool(evaluate(old_part_active, **normal)):
                    found.append(f"PART_ACTIVE of {part['name']} differs from the expected one (scope {scope}, k8s {k8s})")
                if bool(evaluate(env["FULL_CI"], **normal)) != (scope == "full" and part["apps"] != ""):
                    found.append(f"FULL_CI of {part['name']} differs from the expected one (scope {scope})")
    # The evidence: only a full green run of the normal level.
    evidence = jobs.get("evidence")
    if evidence is None:
        return found + ["the job evidence is missing"]
    if sorted(evidence.get("needs") or []) != ["checks", "e2e", "scope"]:
        found.append(f"evidence must wait for scope, checks and e2e: needs is {evidence.get('needs')!r}")
    # The conditions are evaluated with the status functions modelled from the results of the needs (success() holds only when
    # scope, checks and e2e all succeeded), so a condition that relies on the function alone is judged by what it does.
    for level in LEVELS:
        for scope in ("full", "docs", "tooling", "k8s", ""):
            for scope_result in ("success", "failure", "skipped"):
                for checks, e2e in (("success", "success"), ("success", "skipped"), ("failure", "success"), ("success", "failure"),
                                    ("skipped", "skipped"), ("cancelled", "success"), ("success", "cancelled")):
                    expected = (level, scope, scope_result, checks, e2e) == ("normal", "full", "success", "success", "success")
                    results = [scope_result, checks, e2e]
                    values = level_values(level, scope, needs_scope_result=scope_result, needs_checks_result=checks, needs_e2e_result=e2e)
                    if bool(evaluate(evidence["if"], needs_results=results, **values)) != expected:
                        found.append(
                            f"evidence {'does not run' if expected else 'runs'} for level {level!r}, scope {scope!r}, "
                            f"scope job {scope_result}, checks {checks}, e2e {e2e}"
                        )
    scripts = " ".join(step.get("run", "") for step in evidence["steps"])
    if 'git rev-parse "$GITHUB_SHA^{tree}"' not in scripts:
        found.append("evidence does not take the tree of the commit that was tested")
    upload = [step for step in evidence["steps"] if step.get("uses", "").startswith("actions/upload-artifact@")]
    if len(upload) != 1 or upload[0]["with"].get("name") != "ci-verified-${{ steps.tree.outputs.tree }}" or "if" in upload[0]:
        found.append("evidence does not upload the artifact ci-verified-<tree> unconditionally")
    if evidence.get("permissions") != {"contents": "read"}:
        found.append("evidence needs only contents: read")
    # The triggers and permissions: pull requests into develop belong to quick.yml.
    if "develop" in json.dumps(wf["on"]):
        found.append("a trigger names develop (quick.yml runs there)")
    if wf["on"]["push"].get("branches") != ["main"]:
        found.append("the push trigger is not exactly main")
    if wf["on"]["pull_request"].get("branches") != ["main"]:
        found.append("the pull request trigger is not exactly the base main")
    if "epic/" in json.dumps(wf["on"]):
        found.append("a trigger names an epic branch (epic branches have no automatic CI)")
    if "workflow_dispatch" not in wf["on"]:
        found.append("no manual run (workflow_dispatch)")
    if "actions" in wf["permissions"]:
        found.append("the workflow level has a permission actions")
    for name, job in jobs.items():
        if ("actions" in job.get("permissions", {})) != (name == "scope"):
            found.append(f"the permission actions: {'missing in' if name == 'scope' else 'given to'} the job {name}")
    if jobs["scope"].get("permissions") != {"contents": "read", "actions": "read"}:
        found.append("scope must have exactly contents: read and actions: read")
    return found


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


class Levels(unittest.TestCase):
    def changed(self, change):
        copied = copy.deepcopy(workflow)
        change(copied)
        return copied

    def assert_caught(self, change, expected):
        found = level_problems(self.changed(change))
        self.assertTrue(any(expected in line for line in found), f"{expected!r} not in {found}")

    def test_the_real_workflow_has_no_level_problems(self):
        self.assertEqual([], level_problems(workflow))

    def test_the_conditions_of_the_parts_by_level(self):
        self.assertFalse(runs(workflow, "e2e-shard", "verified"))
        self.assertTrue(runs(workflow, "e2e-shard", "normal"))
        self.assertTrue(runs(workflow, "e2e-shard", ""), "a failed scope job must still make the required checks report")
        # The gates are not skipped by any level, nor by a failed or skipped need: they report.
        for job in ("checks", "e2e"):
            for level in LEVELS:
                for result in ("success", "failure", "skipped"):
                    kwargs = {f"needs_{n}_result": result for n in workflow["jobs"][job]["needs"]}
                    self.assertTrue(runs(workflow, job, level, **kwargs), (job, level, result))

    def real_step(self, gate, wf=None):
        wf = wf or workflow
        return next(step for step in wf["jobs"][gate]["steps"] if "SCOPE_RESULT" in step.get("env", {}))

    def run_step(self, step, **env):
        return subprocess.run(["sh", "-c", step["run"]], env={"PATH": os.environ["PATH"], **env}, capture_output=True, text=True).returncode

    def test_every_gate_is_green_only_with_the_scope_job_and_its_parts(self):
        for gate, parts in (("checks", "PARTS_RESULT"), ("e2e", "SHARDS_RESULT")):
            step = self.real_step(gate)
            for scope in ("success", "failure", "skipped", "cancelled", ""):
                for part in ("success", "failure", "skipped", "cancelled", ""):
                    green = (scope, part) == ("success", "success")
                    code = self.run_step(step, SCOPE_RESULT=scope, LEVEL="quick", **{parts: part})
                    self.assertEqual(green, code == 0, (gate, scope, part))

    def test_a_failed_scope_job_fails_the_gate_that_applies_under_its_real_name(self):
        # The real states of a failed `scope`: it failed after writing its outputs (level normal, result failure), or it gave
        # no outputs at all (the level is empty).
        states = (("normal", "failure"), ("", "failure"), ("", "skipped"), ("", "cancelled"))
        for level, result in states:
            for gate, parts in (("checks", "PARTS_RESULT"), ("e2e", "SHARDS_RESULT")):
                self.assertEqual(gate, check_name(workflow, gate, level), (gate, level))
                self.assertTrue(runs(workflow, gate, level, needs_scope_result=result), (gate, level, result))
                self.assertTrue(step_runs(self.real_step(gate), level), (gate, level))
                code = self.run_step(self.real_step(gate), SCOPE_RESULT=result, LEVEL=level, **{parts: "success"})
                self.assertNotEqual(0, code, (gate, level, result))

    def test_a_gate_that_loses_its_failure_path_is_found(self):
        # Mutations of the structure: the real step skipped where the gate applies, the echo where it does not, a gate that
        # echoes under the required name.
        for gate in ("checks", "e2e"):
            self.assert_caught(lambda w, gate=gate: self.real_step(gate, w).update({"if": "false"}), f"the step that requires of {gate} does not run at the level")
            self.assert_caught(lambda w, gate=gate: self.real_step(gate, w).update({"if": "true"}), f"the step that requires of {gate} runs at the level")
            self.assert_caught(
                lambda w, gate=gate: [s.update({"if": "true"}) for s in w["jobs"][gate]["steps"] if "SCOPE_RESULT" not in s.get("env", {})],
                f"the echo step of {gate} runs at the level",
            )
            self.assert_caught(
                lambda w, gate=gate: [s.update({"run": "true"}) for s in w["jobs"][gate]["steps"] if "SCOPE_RESULT" not in s.get("env", {})],
                f"the echo step of {gate} must only echo",
            )
            self.assert_caught(lambda w, gate=gate: w["jobs"][gate].update({"continue-on-error": True}), "can fail without failing")
            self.assert_caught(lambda w, gate=gate: w["jobs"][gate]["steps"].pop(0), f"{gate} must have one step that requires and one that only echoes")
            self.assert_caught(lambda w, gate=gate: self.real_step(gate, w)["env"].update({"SCOPE_RESULT": "success"}), "does not read the result of scope")
        self.assert_caught(lambda w: self.real_step("checks", w).update({"run": "exit 0"}), "does not check")

    def test_the_evidence_follows_the_results_of_its_needs_not_only_a_status_function(self):
        condition = workflow["jobs"]["evidence"]["if"]
        base = level_values("normal", "full", needs_scope_result="success", needs_checks_result="success", needs_e2e_result="success")
        self.assertTrue(evaluate(condition, needs_results=["success"] * 3, **base))
        for name in ("scope", "checks", "e2e"):
            for result in ("failure", "skipped", "cancelled"):
                values = {**base, f"needs_{name}_result": result}
                results = [values[f"needs_{n}_result"] for n in ("scope", "checks", "e2e")]
                self.assertFalse(evaluate(condition, needs_results=results, **values), (name, result))
        # A condition that checks only the results (no status function) or only the function (not the results) is no worse or
        # better than the real one by itself: the function alone must not let a gate that only echoed count (the level does).
        self.assert_caught(
            lambda w: w["jobs"]["evidence"].update({"if": "${{ always() && needs.scope.outputs.level == 'normal' && needs.scope.outputs.scope == 'full' }}"}),
            "evidence runs for level",
        )

    def test_the_ways_to_a_fake_green_or_a_wasted_run_are_found(self):
        self.assert_caught(lambda w: w["jobs"]["e2e-shard"].update({"if": "${{ !cancelled() }}"}), "e2e-shard runs at the level 'verified'")
        # A gate skipped by a level, under any name (the required name may be shown for a skipped job).
        for gate in ("checks", "e2e"):
            for level in ("verified", "normal"):
                self.assert_caught(
                    lambda w, gate=gate, level=level: w["jobs"][gate].update({"if": f"${{{{ !cancelled() && needs.scope.outputs.level != '{level}' }}}}"}),
                    f"{gate} does not run at the level '{level}'",
                )
        self.assert_caught(lambda w: w["jobs"]["checks-part"].update({"if": "${{ !cancelled() }}"}), "checks-part runs at the level 'verified'")
        self.assert_caught(lambda w: w["jobs"].update(quick={"steps": []}), "a job of ci.yml is named quick")
        self.assert_caught(lambda w: w["on"]["pull_request"]["branches"].append("develop"), "names develop")

    def test_checks_and_e2e_exist_under_their_names_only_where_they_ran(self):
        for gate in ("checks", "e2e"):
            for level in ("normal", ""):
                self.assertEqual(gate, check_name(workflow, gate, level))
            self.assertNotEqual(gate, check_name(workflow, gate, "verified"))
            # It runs (a skipped job counts as passed) and only echoes, under the other name.
            self.assertTrue(runs(workflow, gate, "verified"))
            self.assertFalse(step_runs(next(st for st in workflow["jobs"][gate]["steps"] if "SCOPE_RESULT" in st.get("env", {})), "verified"))

    def test_a_gate_skipped_under_its_real_name_or_an_edited_trigger_is_found(self):
        for gate in ("checks", "e2e"):
            self.assert_caught(lambda w: w["jobs"][gate].pop("name"), f"a job is named {gate} at the level 'verified'")
            self.assert_caught(lambda w: w["jobs"][gate].update(name=gate), f"a job is named {gate} at the level 'verified'")
            self.assert_caught(lambda w: w["jobs"][gate].update(name="renamed"), f"are [], not the job {gate}")
        self.assert_caught(lambda w: w["on"]["pull_request"]["types"].append("edited"), "(edited)")

    def test_the_evidence_only_for_a_full_green_run_of_the_normal_level(self):
        for change, expected in (
            (lambda w: w["jobs"]["evidence"].update({"if": "${{ success() && needs.scope.outputs.level == 'normal' }}"}), "evidence runs for level"),
            (lambda w: w["jobs"]["evidence"].update({"if": "${{ success() && needs.scope.outputs.scope == 'full' && needs.checks.result == 'success' && needs.e2e.result == 'success' }}"}), "evidence runs for level"),
            (lambda w: w["jobs"]["evidence"].update({"if": "${{ needs.scope.outputs.level == 'normal' && needs.scope.outputs.scope == 'full' && needs.checks.result == 'success' }}"}), "evidence runs for level"),
            (lambda w: w["jobs"]["evidence"].update({"if": "${{ always() && needs.scope.outputs.level == 'normal' && needs.scope.outputs.scope == 'full' && needs.checks.result == 'success' && needs.e2e.result == 'success' }}"}), "evidence runs for level"),
            (lambda w: w["jobs"]["evidence"]["needs"].remove("e2e"), "evidence must wait"),
            (lambda w: w["jobs"]["evidence"]["steps"][-1].update({"if": "always()"}), "unconditionally"),
            (lambda w: w["jobs"]["evidence"]["steps"][-1]["with"].update({"name": "ci-verified"}), "unconditionally"),
            (lambda w: w["jobs"]["evidence"].update({"permissions": {"contents": "read", "actions": "write"}}), "contents: read"),
        ):
            with self.subTest(expected):
                self.assert_caught(change, expected)

    def test_the_evidence_names_the_tree_of_the_tested_commit(self):
        script = next(s["run"] for s in workflow["jobs"]["evidence"]["steps"] if s.get("id") == "tree")
        self.assertIn('git rev-parse "$GITHUB_SHA^{tree}"', script)
        self.assertIn("ci-verified.txt", script)

    def test_the_permission_actions_is_only_in_the_scope_job(self):
        self.assert_caught(lambda w: w["permissions"].update({"actions": "read"}), "workflow level")
        self.assert_caught(lambda w: w["jobs"]["checks"].update({"permissions": {"actions": "read"}}), "given to the job checks")
        self.assert_caught(lambda w: w["jobs"]["scope"]["permissions"].update({"packages": "write"}), "scope must have exactly")
        self.assert_caught(lambda w: w["jobs"]["scope"].pop("permissions"), "missing in the job scope")


class ScopeStep(unittest.TestCase):
    """The shell of the two steps of the job `scope`, run against fake scope.sh and ci-verified.sh: which level and scope
    each event gets."""

    def setUp(self):
        self.steps = {step.get("id"): step for step in workflow["jobs"]["scope"]["steps"] if step.get("id")}

    def run_step(self, step_id, env, scope="docs", k8s="no", verified=None, run=None):
        """The outputs of the step; `verified` is the exit status of a fake ci-verified.sh (None: the script is missing)."""
        with tempfile.TemporaryDirectory() as tmp:
            scripts = os.path.join(tmp, ".github", "scripts")
            os.makedirs(scripts)
            with open(os.path.join(scripts, "scope.sh"), "w") as file:
                file.write(f'#!/bin/sh\nif [ "$1" = --k8s ]; then echo {k8s}; else echo {scope}; fi\n')
            if verified is not None:
                with open(os.path.join(scripts, "ci-verified.sh"), "w") as file:
                    file.write(f'#!/bin/sh\necho "called with $1" >> "$PWD/verified.calls"\nexit {verified}\n')
            output = os.path.join(tmp, "output")
            open(output, "w").close()
            base = {"PATH": os.environ["PATH"], "GITHUB_OUTPUT": output, "PR_BASE_SHA": "b", "PR_HEAD_SHA": "h", "PUSH_BEFORE_SHA": "p",
                    "GITHUB_SHA": "c" * 40, "GH_TOKEN": "x", "BASE_REF": "", "HEAD_REF": "", "IS_DRAFT": "false", "LEVEL": "normal"}
            result = subprocess.run(["sh", "-eu", "-c", run or self.steps[step_id]["run"]], cwd=tmp, env={**base, **env}, capture_output=True, text=True)
            self.assertEqual(0, result.returncode, result.stderr)
            with open(output) as written:
                outputs = dict(line.split("=", 1) for line in written.read().split())
            calls = os.path.exists(os.path.join(tmp, "verified.calls"))
            return outputs, calls

    def scope(self, event, level="normal", ref="", base="", head="", scope="docs", k8s="no", verified=None, run=None):
        env = {"GITHUB_EVENT_NAME": event, "GITHUB_REF": ref, "LEVEL": level, "BASE_REF": base, "HEAD_REF": head}
        return self.run_step("scope", env, scope, k8s, verified, run)

    def test_a_promotion_into_main_is_always_the_full_ci_with_the_k8s_part(self):
        for head in ("promote/2026-12-01", "promote/x/y"):
            out, _ = self.scope("pull_request", base="main", head=head, scope="docs", k8s="no")
            self.assertEqual({"scope": "full", "k8s": "yes", "level": "normal"}, out)
        for base, head in (("main", "feature/promote/x"), ("main", "promotex"), ("main", "promote")):
            out, _ = self.scope("pull_request", base=base, head=head, scope="docs", k8s="no")
            self.assertEqual("docs", out["scope"], (base, head))
            self.assertEqual("no", out["k8s"], (base, head))

    def test_a_push_to_main_is_skipped_only_when_the_script_says_verified(self):
        out, called = self.scope("push", ref="refs/heads/main", verified=0, scope="full", k8s="yes")
        self.assertEqual("verified", out["level"])
        self.assertTrue(called)
        for status in (1, 2, 3, 127):
            out, called = self.scope("push", ref="refs/heads/main", verified=status, scope="full", k8s="yes")
            self.assertEqual({"scope": "full", "k8s": "yes", "level": "normal"}, out, status)
            self.assertTrue(called)
        out, _ = self.scope("push", ref="refs/heads/main", verified=None, scope="full", k8s="yes")
        self.assertEqual("normal", out["level"], "a missing script is not a verification")

    def test_the_script_is_not_asked_for_anything_but_a_push_to_main(self):
        for event, ref, base, head in (
            ("push", "refs/heads/epic/x", "", ""),   # not a trigger, but the script is still never asked
            ("push", "refs/heads/develop", "", ""),
            ("push", "refs/heads/main2", "", ""),
            ("workflow_dispatch", "refs/heads/main", "", ""),
            ("pull_request", "refs/pull/1/merge", "main", "promote/x"),
        ):
            out, called = self.scope(event, ref=ref, base=base, head=head, verified=0, scope="full", k8s="yes")
            self.assertEqual("normal", out["level"], (event, ref))
            self.assertFalse(called, (event, ref))

    def test_a_workflow_that_skips_a_push_for_another_reason_is_found(self):
        """The two tests above fail for these variants: with an exit status of 1 they would give the level verified."""
        run = self.steps["scope"]["run"]
        call = 'if sh .github/scripts/ci-verified.sh "$GITHUB_SHA"; then'
        self.assertEqual(1, run.count(call))
        for broken in (
            run.replace(call, 'if sh .github/scripts/ci-verified.sh "$GITHUB_SHA" || true; then'),
            run.replace(call, 'if ! sh .github/scripts/ci-verified.sh "$GITHUB_SHA"; then'),
            run.replace(call, 'if true; then'),
        ):
            out, _ = self.scope("push", ref="refs/heads/main", verified=1, scope="full", k8s="yes", run=broken)
            self.assertEqual("verified", out["level"])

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
