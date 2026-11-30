"""The checks and the manifests of scripts/writes.sh and scripts/writes-token.sh (docs/features/perf-writes/spec.md), run by the
function py of tools.sh (python -I in the image python, the repository at /repo): what they read comes on the standard input, as a
file outside the repository is not in that container. Standard library only; tests/test_writes.py.

  identities                 R9: Deployments and CronJobs (kubectl get deployments,cronjobs -o json) on stdin. Every container
                             (also init) of the image of the API (the container api of the Deployment api) must have MAILER_DSN
                             exactly the Mailpit of the cluster and PAYMENT_PROVIDER_BASE_URL and PAYMENT_WEBHOOK_BASE_URL exactly
                             http://api, each as a plain value of its env: Kubernetes takes env over envFrom, so the secret of
                             the chart beside it cannot change them, while a value from a secret or one only envFrom may set is
                             refused. Prints the problems (workload, container, variable; never a value) and exits 1, or exits 0.
  public-urls                the Deployment api on stdin: prints KEYCLOAK_PUBLIC_URL and ADMIN_URL of its container api, one a
                             line (public addresses, not secrets), or exits 1
  age <timestamp>            the seconds since an RFC 3339 time of the cluster (the creationTimestamp of the Secret)
  snapshot                   R4: the file of writes-snapshot.js on stdin; prints `<variants> <sha256>`, or the problem and exits 1
  unanswered                 writes.json on stdin: prints changes.unanswered (the writes without an answer, which the API may
                             still save after the restore), or exits 1 when it is not a count
  window                     writes.json on stdin: prints `<started> <ended> <restored>`, the window of the writes in ms since the
                             epoch (from the first write to the last answer) and the end of the check and the restore after them
                             (`-` when the restore did not end), or exits 1
  reads --started --ended [--restored]
                             the gzipped CSV output of steady.js beside the writes on stdin: prints its requests split into the
                             windows before and during the writes, during the check and the restore after them (check_restore) and
                             after the restore (after; none without --restored) (JSON: count, rate, failures, 5xx, no answer, dropped
                             iterations, percentiles of the duration, every flow). The CSV has whole seconds, so a request in the
                             second of a bound may fall into the window next to it.
  verdict                    a result of k6 (writes.json, restore.json, index-check.json) on stdin: prints `passed`, or `not passed:`
                             and the reasons of its verdict, and exits 1
  k6-job --name --config --deadline [--token [refresh|account]] [--out]
                             a Job of the CronJob load (kubectl create job --from=cronjob/load --dry-run=client -o json) on stdin,
                             as a Job of this tool: its image, resources, init container and settings, the command sh /m/run.sh
                             of the ConfigMap --config, the volumes /w (and /out with --out) and, with --token, ADMIN_REFRESH_TOKEN
                             (key refresh) or with --token account ADMIN_CLIENT_SECRET (key client-secret) from the Secret
                             perf-writes-token
  verify-job --name --deadline [--wait <s>]
                             a Job of the CronJob demo-data on stdin, as a Job of this tool that runs demo-data:verify with the
                             profile and the anchor of the command of the CronJob, --no-accounts --only-orders --load-orders (and
                             --wait-load-orders); the exit code of the command is written to the log, the Job itself always
                             completes, so violations do not fail it (no alert of the CronJob) and are read from its log

Both Job manifests lose the owner (the CronJob) and get the label app.kubernetes.io/name perf-writes: Kubernetes, the alerts of the
CronJobs and active_jobs of shop-closed.sh then see them as Jobs of their own, which make writes deletes at its end.
"""

import argparse
import csv
import gzip
import datetime
import hashlib
import json
import re
import shlex
import sys

MAILPIT = "smtp://mailpit:1025?timeout=10"
INTERNAL_API = "http://api"
TOKEN_SECRET = "perf-writes-token"
NAME = "perf-writes"


def fail(message):
    print(f"writes: {message}", file=sys.stderr)
    sys.exit(1)


def plain_env(container):
    """The variables of a container with a plain value; a variable from a secret or a field is None."""
    return {item["name"]: item.get("value") if "valueFrom" not in item else None for item in container.get("env") or []}


def pod_spec(workload):
    if workload.get("kind") == "CronJob":
        return workload["spec"]["jobTemplate"]["spec"]["template"]["spec"]
    return workload["spec"]["template"]["spec"]


def api_image(workloads):
    for workload in workloads:
        if workload.get("kind") == "Deployment" and workload["metadata"]["name"] == "api":
            for container in pod_spec(workload)["containers"]:
                if container["name"] == "api":
                    return container["image"]
    return None


def identity_problems(workloads):
    image = api_image(workloads)
    if image is None:
        return ["no container api in a Deployment api: the image of the API is unknown"]
    problems = []
    checked = 0
    wanted = {"MAILER_DSN": MAILPIT, "PAYMENT_PROVIDER_BASE_URL": INTERNAL_API, "PAYMENT_WEBHOOK_BASE_URL": INTERNAL_API}
    for workload in workloads:
        if workload.get("kind") not in ("Deployment", "CronJob"):
            problems.append(f"{workload['metadata']['name']}: a {workload.get('kind')!r}, not a Deployment or a CronJob")
            continue
        name = workload["metadata"]["name"]
        spec = pod_spec(workload)
        for container in (spec.get("initContainers") or []) + spec["containers"]:
            if container.get("image") != image:
                continue
            checked += 1
            # env wins over envFrom in Kubernetes: a plain value of env is the one the container gets.
            env = plain_env(container)
            for variable, value in wanted.items():
                if env.get(variable) != value:
                    problems.append(f"{name}/{container['name']}: {variable} is not the one of the cluster")
    if checked == 0:
        problems.append("no container with the image of the API")
    return problems


def utc(timestamp):
    if not re.fullmatch(r"\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ", timestamp):
        fail(f"not a time of the cluster: {timestamp!r}")
    return datetime.datetime.strptime(timestamp, "%Y-%m-%dT%H:%M:%SZ").replace(tzinfo=datetime.timezone.utc)


def snapshot_summary(data):
    try:
        snapshot = json.loads(data)
    except ValueError as error:
        return None, f"the initial values are not JSON: {error}"
    if not isinstance(snapshot, dict) or not isinstance(snapshot.get("runId"), str) or not snapshot["runId"]:
        return None, "the initial values have no runId"
    variants = snapshot.get("variants")
    if not isinstance(variants, list) or not variants:
        return None, "the initial values have no variant"
    seen = set()
    for i, variant in enumerate(variants, 1):
        if not isinstance(variant, dict):
            return None, f"variant {i} is not an object"
        for field in ("variantId", "productId"):
            if not isinstance(variant.get(field), str) or not variant[field]:
                return None, f"variant {i} has no {field}"
        initial = variant.get("initial")
        if not isinstance(initial, dict) or not all(isinstance(initial.get(f), int) for f in ("gross", "physical", "reserved")):
            return None, f"variant {i} has no initial price and stock"
        if variant["variantId"] in seen:
            return None, f"variant {i} is there twice"
        seen.add(variant["variantId"])
    return f"{len(variants)} {hashlib.sha256(data).hexdigest()}", None


def unanswered_of(result):
    """changes.unanswered of a result of writes.js, or None when it is not a count."""
    changes = result.get("changes") if isinstance(result, dict) else None
    count = changes.get("unanswered") if isinstance(changes, dict) else None
    return count if isinstance(count, int) and not isinstance(count, bool) and count >= 0 else None


def window_of(result):
    """The window of the writes of a result of writes.js, (started, ended, restored) in ms since the epoch, or None; restored (the
    end of the check and the restore after the writes) is None when the restore did not end."""
    def number(value):
        return isinstance(value, (int, float)) and not isinstance(value, bool) and value > 0
    window = result.get("window") if isinstance(result, dict) else None
    bounds = (window.get("started_at_ms"), window.get("ended_at_ms")) if isinstance(window, dict) else (None, None)
    if not all(number(b) for b in bounds) or bounds[0] > bounds[1]:
        return None
    restored = window.get("restored_at_ms")
    return (*bounds, restored if number(restored) and restored >= bounds[1] else None)


def nearest_rank(values, share):
    """The percentile of sorted values by the nearest rank."""
    return float(values[max(0, -(-len(values) * share // 100) - 1)])


def read_windows(lines, started, ended, restored):
    """The requests of the scenario read_steady (k6 CSV rows) before and during the window of the writes [started, ended] in ms, during
    the check and the restore after it (until restored) and after the restore; without restored (the restore did not end) everything
    after the writes is check_restore, never the quiet window. A failed request is one of http_req_failed (409 and 429 are expected
    answers of the shop, lib/http.js)."""
    windows = {name: {"durations": [], "failed": 0, "status_5xx": 0, "no_answer": 0, "dropped_iterations": 0, "flows": {}, "seconds": []}
               for name in ("before", "during", "check_restore", "after")}
    for row in csv.DictReader(lines):
        try:
            at = int(float(row["timestamp"])) * 1000
            value = float(row["metric_value"])
        except (KeyError, TypeError, ValueError):
            continue
        window = windows["before" if at < started else "during" if at <= ended else
                         "check_restore" if restored is None or at <= restored else "after"]
        metric = row.get("metric_name")
        if metric == "dropped_iterations":
            window["dropped_iterations"] += int(value)
        if row.get("scenario") != "read_steady":
            continue
        window["seconds"].append(at // 1000)
        if metric == "http_req_failed" and value >= 1:
            window["failed"] += 1
        if metric == "http_req_duration":
            window["durations"].append(value)
            window["flows"].setdefault(row.get("name") or "-", []).append(value)
            status = row.get("status") or "0"
            if status.startswith("5"):
                window["status_5xx"] += 1
            elif status == "0":
                window["no_answer"] += 1
    result = {}
    for name, window in windows.items():
        last = max(window["seconds"]) if window["seconds"] else None
        seconds = {"before": (started // 1000 - min(window["seconds"])) if window["seconds"] else 0,
                   "during": (ended - started) / 1000,
                   "check_restore": (restored - ended) / 1000 if restored is not None else (last - ended // 1000) if last else 0,
                   "after": (last - restored // 1000) if last and restored is not None else 0}[name]
        durations = sorted(window["durations"])
        result[name] = {
            "seconds": seconds,
            "requests": len(durations),
            "per_second": round(len(durations) / seconds, 2) if durations and seconds > 0 else None,
            "failed": window["failed"],
            "status_5xx": window["status_5xx"],
            "no_answer": window["no_answer"],
            "dropped_iterations": window["dropped_iterations"],
            "duration_ms": {"p50": nearest_rank(durations, 50), "p95": nearest_rank(durations, 95), "p99": nearest_rank(durations, 99),
                            "max": durations[-1]} if durations else None,
            "flows": {flow: {"requests": len(values), "p95_ms": nearest_rank(sorted(values), 95)} for flow, values in window["flows"].items()},
        }
    return result


def own_job(job, name, deadline):
    meta = job["metadata"]
    meta["name"] = name
    for key in ("ownerReferences", "annotations", "creationTimestamp"):
        meta.pop(key, None)
    meta["labels"] = {**(meta.get("labels") or {}), "app.kubernetes.io/name": NAME}
    spec = job["spec"]
    spec["backoffLimit"] = 0
    spec["activeDeadlineSeconds"] = deadline
    template = spec["template"]
    template["metadata"]["labels"] = {**(template["metadata"].get("labels") or {}), "app.kubernetes.io/name": NAME}
    pod = template["spec"]
    pod["restartPolicy"] = "Never"
    pod["automountServiceAccountToken"] = False
    pod["enableServiceLinks"] = False
    job.pop("status", None)
    return pod


def k6_job(job, name, config, deadline, token, out):
    pod = own_job(job, name, deadline)
    containers = pod["containers"]
    if len(containers) != 1:
        fail(f"the CronJob load has {len(containers)} containers, one expected")
    k6 = containers[0]
    k6.pop("args", None)
    k6["command"] = ["sh", "/m/run.sh"]
    if token:
        # The refresh token of the owner's login, or the client secret of the temporary service account (writes-account.sh).
        variable, key = ("ADMIN_CLIENT_SECRET", "client-secret") if token == "account" else ("ADMIN_REFRESH_TOKEN", "refresh")
        k6["env"] = [item for item in k6.get("env") or [] if item["name"] not in ("ADMIN_REFRESH_TOKEN", "ADMIN_CLIENT_SECRET")] + [
            {"name": variable, "valueFrom": {"secretKeyRef": {"name": TOKEN_SECRET, "key": key}}}
        ]
    mounts = [{"name": "m", "mountPath": "/m", "readOnly": True}, {"name": "w", "mountPath": "/w"}]
    volumes = [{"name": "m", "configMap": {"name": config}}, {"name": "w", "emptyDir": {}}]
    if out:
        mounts.append({"name": "out", "mountPath": "/out"})
        volumes.append({"name": "out", "emptyDir": {}})
    k6["volumeMounts"] = mounts
    pod["volumes"] = volumes
    return job


def verify_command(command, wait):
    profile = [part.split("=", 1)[1] for part in command if part.startswith("--profile=")]
    anchor = [part.split("=", 1)[1] for part in command if part.startswith("--anchor=")]
    if len(profile) != 1 or not re.fullmatch(r"[a-z0-9-]+", profile[0]):
        fail("the command of the CronJob demo-data has no single --profile=<profile>")
    if len(anchor) > 1 or (anchor and not re.fullmatch(r"[0-9T:.Z+-]+", anchor[0])):
        fail("the command of the CronJob demo-data has an unexpected --anchor")
    verify = ["bin/console", "demo-data:verify", f"--demo-profile={profile[0]}", *(f"--anchor={a}" for a in anchor)]
    verify += ["--no-accounts", "--only-orders", "--load-orders"]
    if wait is not None:
        verify.append(f"--wait-load-orders={wait}")
    # The exit code goes to the log; the Job completes whatever it is, so violations are a result, not a failed Job.
    return ["sh", "-c", f"{shlex.join(verify)}; echo \"##VERIFY exit=$?\""]


def verify_job(job, name, deadline, wait):
    pod = own_job(job, name, deadline)
    containers = pod["containers"]
    if len(containers) != 1:
        fail(f"the CronJob demo-data has {len(containers)} containers, one expected")
    container = containers[0]
    container["command"] = verify_command(container.get("command") or [], wait)
    container.pop("args", None)
    # The generator's own settings: the variable that lets it delete data and the guard of the free space are not for a check.
    container["env"] = [item for item in container.get("env") or [] if item["name"] != "DEMO_DATA_CONFIRM"]
    return job


def main():
    parser = argparse.ArgumentParser()
    sub = parser.add_subparsers(dest="command", required=True)
    sub.add_parser("identities")
    sub.add_parser("public-urls")
    age = sub.add_parser("age")
    age.add_argument("timestamp")
    sub.add_parser("snapshot")
    sub.add_parser("verdict")
    sub.add_parser("unanswered")
    sub.add_parser("window")
    reads = sub.add_parser("reads")
    reads.add_argument("--started", type=int, required=True)
    reads.add_argument("--ended", type=int, required=True)
    reads.add_argument("--restored", type=int)
    k6 = sub.add_parser("k6-job")
    k6.add_argument("--name", required=True)
    k6.add_argument("--config", required=True)
    k6.add_argument("--deadline", type=int, required=True)
    k6.add_argument("--token", nargs="?", const="refresh", choices=("refresh", "account"))
    k6.add_argument("--out", action="store_true")
    verify = sub.add_parser("verify-job")
    verify.add_argument("--name", required=True)
    verify.add_argument("--deadline", type=int, required=True)
    verify.add_argument("--wait", type=int)
    args = parser.parse_args()

    if args.command == "age":
        print(int((datetime.datetime.now(datetime.timezone.utc) - utc(args.timestamp)).total_seconds()))
        return
    if args.command == "snapshot":
        summary, problem = snapshot_summary(sys.stdin.buffer.read())
        if problem:
            fail(problem)
        print(summary)
        return
    if args.command == "reads":
        try:
            with gzip.open(sys.stdin.buffer, "rt", newline="") as lines:
                print(json.dumps(read_windows(lines, args.started, args.ended, args.restored), indent=2))
        except (OSError, EOFError, csv.Error) as error:
            fail(f"the reads are not a gzipped CSV of k6: {error}")
        return
    try:
        document = json.load(sys.stdin)
    except ValueError as error:
        fail(f"not JSON: {error}")
    if args.command == "verdict":
        verdict = document.get("verdict") if isinstance(document, dict) else None
        if isinstance(verdict, dict) and verdict.get("passed") is True:
            print("passed")
            return
        reasons = verdict.get("reasons") if isinstance(verdict, dict) and isinstance(verdict.get("reasons"), list) else ["no verdict"]
        print("not passed: " + "; ".join(str(reason) for reason in reasons))
        sys.exit(1)
    if args.command == "unanswered":
        count = unanswered_of(document)
        if count is None:
            fail("the result of the writes has no count of the unanswered writes")
        print(count)
        return
    if args.command == "window":
        window = window_of(document)
        if window is None:
            fail("the result of the writes has no window of the writes")
        print(f"{int(window[0])} {int(window[1])} {int(window[2]) if window[2] is not None else '-'}")
        return
    if args.command == "identities":
        problems = identity_problems(document["items"])
        for problem in problems:
            print(problem)
        sys.exit(1 if problems else 0)
    if args.command == "public-urls":
        containers = [c for c in document["spec"]["template"]["spec"]["containers"] if c["name"] == "api"]
        env = plain_env(containers[0]) if containers else {}
        for variable in ("KEYCLOAK_PUBLIC_URL", "ADMIN_URL"):
            value = env.get(variable) or ""
            if not re.fullmatch(r"https?://[A-Za-z0-9.:-]+", value):
                fail(f"{variable} of the Deployment api is not an address")
            print(value)
        return
    if args.command == "k6-job":
        print(json.dumps(k6_job(document, args.name, args.config, args.deadline, args.token, args.out)))
        return
    print(json.dumps(verify_job(document, args.name, args.deadline, args.wait)))


if __name__ == "__main__":
    main()
