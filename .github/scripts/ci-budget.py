#!/usr/bin/env python3
"""Reports the time of a CI run against its budget, as Markdown for the step summary.

It measures three things: the wall time of the run (from the creation of its first job to the end of its last), its
critical path (the job that ends last, and its longest steps) and the runner time (the sum of the durations of the
jobs, which is what the CI costs when several runs overlap), with a lower bound of the wall time for 1, 2 and 3 runs at
once (GitHub runs 20 jobs of this account at a time). The budgets and the median of the last runs of `main` are the
reference. In mode `report` (the default of .github/ci-budget.json) an exceeded budget is only a ::warning::; in mode
`enforce` it is an ::error:: and the exit status is 1. Without job data the script never fails: a GitHub API problem
must not stop the work.

Usage: ci-budget.py --config <ci-budget.json> [--history <jobs.jsonl>]... <jobs.jsonl>
       ci-budget.py --config <ci-budget.json> --repo <owner/name> --run <id>
A jobs file holds the jobs of one run, one JSON object per line (`gh api repos/<repo>/actions/runs/<id>/jobs
--paginate --jq '.jobs[]'`). With --repo and --run the script fetches them with `gh` (needs GH_TOKEN), together with the
jobs of the last full runs of `main`, up to `history_runs` of them.
Exit status: 0 printed, 1 a budget exceeded in mode enforce, 2 a usage error or an unreadable config.
"""

import json
import statistics
import subprocess
import sys
from datetime import datetime

SLOTS = 20
GATE_JOBS = ("checks", "e2e")
# The report is not part of what it measures: neither in this run nor in the past runs of the history.
REPORT_JOB = "ci-report"


def counted(job):
    """A finished job that belongs to the measurement."""
    return bool(job.get("started_at") and job.get("completed_at") and job.get("conclusion") and job.get("name") != REPORT_JOB)


def usage(message):
    print(f"usage: ci-budget.py --config <file> [--history <jobs.jsonl>]... <jobs.jsonl> | --repo <r> --run <id>\nci-budget: {message}", file=sys.stderr)
    return 2


def parse_time(value):
    return datetime.fromisoformat(value.replace("Z", "+00:00")) if value else None


def read_jobs(path):
    """The finished jobs of a file of JSON lines; lines that are not job objects and unfinished jobs are left out."""
    jobs = []
    try:
        with open(path) as handle:
            for line in handle:
                try:
                    job = json.loads(line)
                except ValueError:
                    continue
                if isinstance(job, dict) and counted(job):
                    jobs.append(job)
    except OSError:
        return []
    return jobs


def seconds(start, end):
    return (parse_time(end) - parse_time(start)).total_seconds()


def measure(jobs):
    """Wall time, runner time, critical job and its longest steps of one run."""
    start = min(parse_time(job.get("created_at") or job["started_at"]) for job in jobs)
    # The required checks `checks` and `e2e` only wait for the parts, so the critical path is the last of the others.
    working = [job for job in jobs if job["name"] not in GATE_JOBS] or jobs
    last = max(working, key=lambda job: parse_time(job["completed_at"]))
    steps = [
        (seconds(step["started_at"], step["completed_at"]), step["name"])
        for step in last.get("steps", [])
        if step.get("started_at") and step.get("completed_at")
    ]
    return {
        "wall": (max(parse_time(job["completed_at"]) for job in jobs) - start).total_seconds(),
        "runner": sum(seconds(job["started_at"], job["completed_at"]) for job in jobs),
        "jobs": len(jobs),
        "critical": last["name"],
        "critical_seconds": seconds(last["started_at"], last["completed_at"]),
        "queue": max(seconds(job.get("created_at") or job["started_at"], job["started_at"]) for job in jobs),
        "steps": sorted(steps, reverse=True)[:3],
    }


def fmt(total):
    total = round(total)
    return f"{total // 60}m {total % 60:02d}s"


def fetch(repo, run_id, history_runs):
    """The jobs of a run and of the last full runs of main, with gh. Returns (jobs, [history jobs])."""

    def gh(*args):
        result = subprocess.run(["gh", "api", *args], capture_output=True, text=True, timeout=120)
        return result.stdout if result.returncode == 0 else ""

    def jobs_of(run):
        jobs = []
        for line in gh(f"repos/{repo}/actions/runs/{run}/jobs", "--paginate", "--jq", ".jobs[]").splitlines():
            try:
                job = json.loads(line)
            except ValueError:
                continue
            if counted(job):
                jobs.append(job)
        return jobs

    history = []
    runs = gh(
        f"repos/{repo}/actions/workflows/ci.yml/runs?branch=main&event=push&status=success&per_page=40",
        "--jq",
        ".workflow_runs[].id",
    ).split()
    for run in runs:
        if len(history) >= history_runs:
            break
        if str(run) == str(run_id):
            continue
        jobs = jobs_of(run)
        # A full run has the E2E shards; a documentation-only run takes seconds and would drag the median down.
        if any(job["name"].startswith("e2e shard") and job["conclusion"] == "success" and seconds(job["started_at"], job["completed_at"]) > 60 for job in jobs):
            history.append(jobs)
    return jobs_of(run_id), history


def main(args):
    config_path = None
    histories = []
    repo = run_id = None
    rest = []
    it = iter(args)
    for arg in it:
        if arg in ("--config", "--history", "--repo", "--run"):
            value = next(it, None)
            if value is None:
                return usage(f"{arg} needs a value")
            if arg == "--config":
                config_path = value
            elif arg == "--history":
                histories.append(value)
            elif arg == "--repo":
                repo = value
            else:
                run_id = value
        else:
            rest.append(arg)
    if config_path is None or (repo is None) != (run_id is None) or (repo is None and len(rest) != 1) or (repo and rest):
        return usage("expected --config and either a jobs file or --repo with --run")
    try:
        with open(config_path) as handle:
            config = json.load(handle)
        mode = config["mode"]
        wall_budget = float(config["wall_minutes"]) * 60
        runner_budget = float(config["runner_minutes"]) * 60
        history_runs = int(config["history_runs"])
        if mode not in ("report", "enforce"):
            raise ValueError(f"mode must be report or enforce, got {mode}")
    except (OSError, ValueError, KeyError, TypeError) as error:
        print(f"ci-budget: cannot read config {config_path}: {error}", file=sys.stderr)
        return 2

    if repo:
        jobs, history = fetch(repo, run_id, history_runs)
    else:
        jobs = read_jobs(rest[0])
        history = [read_jobs(path) for path in histories]
        history = [run for run in history if run]
    print("## CI time against the budget\n")
    if not jobs:
        print("Nothing to report: no job data (the run, the file or the GitHub API gave none), no budget checked.")
        return 0

    run = measure(jobs)
    walls = [measure(old)["wall"] for old in history]
    runners = [measure(old)["runner"] for old in history]
    print(f"| | now | budget | median of {len(history)} runs of main |\n|---|---|---|---|")
    print(f"| wall time | {fmt(run['wall'])} | {fmt(wall_budget)} | {fmt(statistics.median(walls)) if walls else '-'} |")
    print(f"| runner time | {fmt(run['runner'])} | {fmt(runner_budget)} | {fmt(statistics.median(runners)) if runners else '-'} |")
    print(f"| jobs | {run['jobs']} | | |")
    print(f"\nCritical path: `{run['critical']}` ({fmt(run['critical_seconds'])}), longest wait for a runner {fmt(run['queue'])}.")
    for duration, name in run["steps"]:
        print(f"- {fmt(duration)}  {name}")
    print("\nWall time with 1, 2 and 3 runs at once (lower bound: the work of all runs over the 20 job slots):\n")
    print("| runs | wall time |\n|---|---|")
    for count in (1, 2, 3):
        print(f"| {count} | {fmt(max(run['wall'], run['runner'] * count / SLOTS))} |")

    over = []
    if run["wall"] > wall_budget:
        over.append(f"wall time {fmt(run['wall'])} is over the budget of {fmt(wall_budget)}")
    if run["runner"] > runner_budget:
        over.append(f"runner time {fmt(run['runner'])} is over the budget of {fmt(runner_budget)}")
    level = "error" if mode == "enforce" else "warning"
    for message in over:
        print(f"::{level}::CI {message}")
    return 1 if over and mode == "enforce" else 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
