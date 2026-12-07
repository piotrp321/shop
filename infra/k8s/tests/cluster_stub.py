"""A stub of docker that plays a cluster for kubectl (Jobs, Deployments, CronJobs and the applications of Argo CD in a state file)
and runs the python of tools.sh, for the tests of the scripts that drive Jobs through kubectl (scripts/rerun.sh)."""

import json
import os
import pathlib
import subprocess

from support import REPO

RERUN = REPO / "infra/k8s/scripts/rerun.sh"

# The stub of docker: `docker run ... <image> <arguments>`. The python image runs python itself; the kubectl image plays the
# cluster of $STUB_DIR/state.json. Every kubectl call is a JSON line (its arguments) in $STUB_LOG.
DOCKER = r'''#!/usr/bin/env python3
import json, os, sys

args = sys.argv[1:]
assert args[0] == "run", args
i = 1
while args[i].startswith("-"):
    i += 2 if args[i] in ("-u", "-e", "-v", "-w", "--network") else 1
image, rest = args[i], args[i + 1:]
if image.startswith("python:"):
    os.execvp(rest[0], rest)

state_path = os.path.join(os.environ["STUB_DIR"], "state.json")
with open(state_path) as f:
    state = json.load(f)
with open(os.environ["STUB_LOG"], "a") as f:
    f.write(json.dumps(rest) + "\n")


def save():
    with open(state_path, "w") as f:
        json.dump(state, f)


def option(name, default=None):
    """The value of an option given as `--name value` or `--name=value`."""
    for index, arg in enumerate(rest):
        if arg == name:
            return rest[index + 1]
        if arg.startswith(name + "="):
            return arg.split("=", 1)[1]
    return default


def outcome(job):
    for prefix, result, log in state["outcomes"]:
        if job.startswith(prefix):
            return result, log
    return "Complete", ""


def job_doc(name):
    job = state["jobs"][name]
    conditions = [] if job["state"] == "Running" else [{"type": job["state"], "status": "True"}]
    return {"apiVersion": "batch/v1", "kind": "Job",
            "metadata": {"name": name, "namespace": "shop", "uid": "u-" + name, "resourceVersion": "1", "labels": job["labels"],
                         **({"ownerReferences": [{"apiVersion": "batch/v1", "kind": "CronJob", "name": job["owner"], "uid": "c-" + job["owner"]}]}
                            if job.get("owner") else {})},
            "spec": {"activeDeadlineSeconds": job["deadline"], "selector": {"matchLabels": {"controller-uid": "u"}},
                     "template": {"metadata": {"labels": dict(job["labels"], **{"controller-uid": "u", "batch.kubernetes.io/job-name": name})},
                                  "spec": {"containers": [{"name": "c", "env": [{"name": k, "value": v} for k, v in job["env"].items()]}]}}},
            "status": {"conditions": conditions}}


def fail(message, code=1):
    sys.stderr.write(message + "\n")
    sys.exit(code)


if rest[:2] == ["-n", "argocd"] or rest[:2] == ["-n", "shop"] or rest[:2] == ["-n", "other"]:
    namespace, rest = rest[1], rest[2:]
else:
    namespace = None
verb = rest[0]
if state.get("broken") and verb != "set":
    fail("The connection to the server was refused")

if verb == "get":
    kind = rest[1]
    names = [a for a in rest[2:] if not a.startswith("-") and a not in (option("-o"), option("-l"))]
    if kind == "crd":
        print("customresourcedefinition.apiextensions.k8s.io/applications.argoproj.io" if state["argocd"] else "")
    elif kind == "application":
        app = state["apps"].get(names[0])
        if app is None:
            print("")
        else:
            doc = {"metadata": {"name": names[0]}, "spec": {"syncPolicy": {"automated": app["automated"]} if app["automated"] is not None else {}},
                   "status": {"operationState": {"phase": app.get("phase", "Succeeded")}}}
            if app.get("operation"):
                doc["operation"] = {"sync": {}}
            print(json.dumps(doc))
    elif kind in ("jobs", "job"):
        if not names:
            # A Job that finishes after n listings of the Jobs of the namespace.
            for job in state["jobs"].values():
                if job["state"] == "Running" and job.get("complete_after_lists") is not None:
                    job["complete_after_lists"] -= 1
                    if job["complete_after_lists"] <= 0:
                        job["state"] = "Complete"
            save()
        if names:
            if names[0] not in state["jobs"]:
                fail(f'Error from server (NotFound): jobs.batch "{names[0]}" not found')
            print(json.dumps(job_doc(names[0])))
        else:
            selector = dict(part.split("=") for part in option("-l").split(",")) if option("-l") else {}
            items = [job_doc(n) for n, j in state["jobs"].items() if all(j["labels"].get(k) == v for k, v in selector.items())]
            print(json.dumps({"items": items}))
    elif kind == "deployment":
        print(json.dumps({"items": [{"metadata": {"name": n}, "spec": {"replicas": state["deployments"][n]}} for n in names]}))
    elif kind == "cronjob":
        print(json.dumps({"items": [{"metadata": {"name": n}, "spec": {"suspend": state["cronjobs"][n]["suspend"]}} for n in names]}))
    elif kind == "pods":
        print("")
    else:
        fail("unknown kind " + kind)
elif verb == "create" and rest[1] == "job":
    name, source = rest[2], option("--from").split("/", 1)[1]
    if source not in state["cronjobs"]:
        fail(f'Error from server (NotFound): cronjobs.batch "{source}" not found')
    cron = state["cronjobs"][source]
    # As kubectl create job --from: the Job is owned by the CronJob.
    print(json.dumps({"apiVersion": "batch/v1", "kind": "Job",
                      "metadata": {"name": name, "labels": {"app.kubernetes.io/name": source},
                                   "ownerReferences": [{"apiVersion": "batch/v1", "kind": "CronJob", "name": source, "uid": "c-" + source}]},
                      "spec": {"activeDeadlineSeconds": cron["deadline"],
                               "template": {"spec": {"containers": [{"name": "c", "env": [{"name": k, "value": v} for k, v in cron["env"].items()]}]}}}}))
elif verb == "set":
    doc = json.load(sys.stdin)
    changed = False
    for pair in [a for a in rest if "=" in a and not a.startswith("-")]:
        key, value = pair.split("=", 1)
        for container in doc["spec"]["template"]["spec"]["containers"]:
            changed = changed or {"name": key, "value": value} not in container["env"]
            container["env"] = [e for e in container["env"] if e["name"] != key] + [{"name": key, "value": value}]
    # As kubectl: an object that the variables do not change is not printed at all.
    if changed:
        print(json.dumps(doc))
elif verb == "create":
    doc = json.load(sys.stdin)
    name = doc["metadata"]["name"]
    if name in state["jobs"]:
        fail(f'Error from server (AlreadyExists): jobs.batch "{name}" already exists')
    result, log = outcome(name)
    env = {e["name"]: e["value"] for e in doc["spec"]["template"]["spec"]["containers"][0]["env"]}
    owners = doc["metadata"].get("ownerReferences") or [{}]
    state["jobs"][name] = {"labels": doc["metadata"].get("labels", {}), "state": result, "log": log, "env": env, "owner": owners[0].get("name"),
                           "deadline": doc["spec"].get("activeDeadlineSeconds", 1800)}
    state["created"].append(name)
    save()
elif verb == "delete":
    state["jobs"].pop(rest[2], None)
    state["deleted"].append(rest[2])
    save()
elif verb == "logs":
    name = rest[1].split("/", 1)[1]
    print(state["jobs"][name]["log"], end="")
elif verb == "scale":
    state["deployments"][rest[2]] = int(option("--replicas"))
    save()
elif verb == "patch":
    kind, name, patch = rest[1], rest[2], json.loads(option("-p"))
    if kind == "cronjob":
        state["cronjobs"][name]["suspend"] = patch["spec"]["suspend"]
    elif option("--type") == "json":
        # As the apiserver: `remove` of a path that is not there is an error, and nothing changes.
        assert patch == [{"op": "remove", "path": "/spec/syncPolicy/automated"}], patch
        if state["apps"][name]["automated"] is None:
            fail(f'The request is invalid: the server rejected our request due to an error in our request: remove operation does not apply: '
                 f'doc is missing path: "/spec/syncPolicy/automated" (application {name})')
        state["apps"][name]["automated"] = None
    else:
        # A merge patch: automated null removes the key, a missing key stays missing.
        state["apps"][name]["automated"] = patch["spec"]["syncPolicy"]["automated"]
    save()
elif verb == "rollout":
    name = rest[2].split("/", 1)[1]
    if name in state.get("rollout_fails", []):
        fail(f'error: deployment "{name}" exceeded its progress deadline')
else:
    fail("unknown kubectl call " + " ".join(rest))
'''



def initial_state():
    version = {"shop/job-kind": "version"}
    return {
        "argocd": False,
        "apps": {},
        "jobs": {
            name: {"labels": {"app.kubernetes.io/name": logical, **version}, "state": "Complete", "log": "", "env": {}, "deadline": 1800}
            for name, logical in (("garage-init-1a", "garage-init"), ("migrate-2b", "migrate"), ("keycloak-config-3c", "keycloak-config"),
                                  ("initialize-4d", "initialize"), ("purge-caches-5e", "purge-caches"))
        },
        "deployments": {"api": 1, "worker-relay": 1, "worker": 1, "worker-notifications": 1, "worker-payments": 1, "worker-scheduled": 1, "worker-jobs": 1, "worker-indexing": 1, "store": 1, "store-checkout": 1, "keycloak": 1},
        "cronjobs": {},
        "outcomes": [],
        "created": [],
        "deleted": [],
    }


class ClusterStub:
    def __init__(self, tmp, state):
        self.root = pathlib.Path(tmp)
        self.bin = self.root / "bin"
        self.bin.mkdir()
        (self.bin / "docker").write_text(DOCKER)
        (self.bin / "docker").chmod(0o755)
        # sleep of the waiting loop: the stub answers at once, nothing to wait for.
        (self.bin / "sleep").write_text("#!/bin/sh\nexit 0\n")
        (self.bin / "sleep").chmod(0o755)
        self.kube = self.root / "kube"
        self.kube.mkdir()
        (self.kube / "config").write_text("apiVersion: v1\n")
        self.log = self.root / "log"
        self.log.write_text("")
        (self.root / "state.json").write_text(json.dumps(state))

    def run(self, script, *args, answer="tak\n", kube_dir=True, **env):
        variables = {
            "PATH": f"{self.bin}:{os.environ['PATH']}",
            "HOME": str(self.root),
            "STUB_LOG": str(self.log),
            "STUB_DIR": str(self.root),
            "TOOLS_CACHE": str(self.root / "cache"),
            **({"KUBE_DIR": str(self.kube)} if kube_dir is True else {"KUBE_DIR": kube_dir} if kube_dir else {}),
            **env,
        }
        return subprocess.run(["sh", str(script), *args], input=answer, env=variables, capture_output=True, text=True)

    def state(self):
        return json.loads((self.root / "state.json").read_text())

    def calls(self):
        return [json.loads(line) for line in self.log.read_text().splitlines()]
