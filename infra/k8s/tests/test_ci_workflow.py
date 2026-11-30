"""The CI workflow (.github/workflows/ci.yml, read as JSON from scripts/render.sh): the required checks `checks` and
`e2e` report their result for every change, and the report of the CI time (docs/features/ci-duration/spec.md, D10, R8)
only looks at the run: no required check waits for it, it never fails the run in mode report, and a manual run has a
group of its own, so it neither cancels nor is cancelled by another run."""

import copy
import json
import unittest

from support import RENDER

workflow = json.loads((RENDER / "workflows" / "ci.yml.json").read_text())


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
        if job.get("if") != "${{ !cancelled() }}":
            found.append(f"{required} does not report when a part failed: if is {job.get('if')!r}")
    report = jobs.get("ci-report")
    if report is None:
        found.append("the job ci-report is missing")
    else:
        if sorted(report.get("needs") or []) != ["checks", "e2e"]:
            found.append(f"ci-report must wait for checks and e2e, needs is {report.get('needs')!r}")
        if report.get("if") != "${{ !cancelled() }}":
            found.append("ci-report must run also after a failed run: if is not '!cancelled()'")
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
        self.assertTrue(problems(self.changed(lambda w: w["jobs"]["ci-report"].update({"needs": ["checks"]}))))

    def test_a_manual_run_in_the_group_of_the_commit_is_found(self):
        found = problems(self.changed(lambda w: w["concurrency"].update({"group": "ci-${{ github.sha }}"})))
        self.assertTrue(any("concurrency group" in line for line in found), found)

    def test_a_missing_report_job_is_found(self):
        self.assertTrue(problems(self.changed(lambda w: w["jobs"].pop("ci-report"))))


if __name__ == "__main__":
    unittest.main()
