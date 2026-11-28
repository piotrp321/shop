"""The resource budget of the node (docs/features/runtime-config/spec.md: Z1, Z2 and D1 variant A, the decision of the owner of
2026-11-26), as functions over the documents of a render. The tests of test_workloads.py apply it to the render of prod and, to show that
it catches what it must, to copies of that render with one fault each.

The rule of the node: the limits of the memory of every pod that can exist at the same time, plus the monitoring, the system (k3s, the
kernel outside the cgroups of the pods, Argo CD, kube-system: measured, 2.8 GiB) and the reserve of the node (the threshold of the eviction
and a margin: 1 GiB) do not exceed the memory of the node (22.9 GiB). Then all the services at their limits fit in the memory, every cgroup
gives back its own file cache at its own limit and the node never reaches the threshold of the eviction. The sum of the requests alone would
not say that: it leaves out the transient allocations of the services that run together.

Two scenarios, both over the same render:
  steady     the Deployments and StatefulSets (replicas times the pods) and the monitoring: the ordinary work of the shop;
  generator  steady, the generator of the demo data (the Job that `make generate` makes of the suspended CronJob demo-data, at its full limit)
             and one pod of every CronJob that is not suspended: the Jobs that run besides it. The shop is closed then (the NetworkPolicy
             shop-closed), but its pods run on and keep their limits. The Jobs of the CronJobs reindex, restore and load are not there:
             `make reindex` takes the lock of `make generate`, the other two are started by hand. The Jobs of a version (migrate, backfill,
             ...) run at a deployment, and a deployment does not happen while the generator runs (scripts/reindex.sh, runbook).
The short Jobs of the CronJobs (seconds long) that run besides the ordinary work are in the scenario generator only; in steady they are
covered by what the sum leaves of the node. A pod counts with its effective limit: the larger of the sum of its containers and of its largest init container
(the init containers run one after another, before the containers).
"""

import copy
import re

from support import JOBS, REPO, containers, logical, name, pod_spec, quantity_bytes, quantity_cpu

MIB = 2**20
GIB = 2**30
NODE_MEMORY = 22.9 * GIB
SYSTEM_MEMORY = 2.8 * GIB
RESERVE_MEMORY = GIB
# The CPU: the requests of the steady pods stay up to 7 vCPU of the 8, the generator included; the Jobs that run besides it use the rest.
CPU_STEADY = 7
CPU_ALLOCATABLE = 8

# Postgres: the memory of a pod that does not depend on the cache of the files (docs/features/runtime-config/spec.md, "Ustawienia"): the
# four processes of the generator build indexes with maintenance_work_mem, the three workers of the autovacuum have their own
# autovacuum_work_mem, and the processes of the connections take about 250 MB.
GENERATOR_PROCESSES = 4
AUTOVACUUM_WORKERS = 3
POSTGRES_PROCESSES = 250 * MIB
# Redis writes its RDB in a forked process whose pages are copied when they change: up to the size of the data, so the limit is twice the
# maxmemory, and what a client buffer and the fragmentation add on top is the overhead.
REDIS_OVERHEAD = 64 * MIB

# What a service may hold above its request: the transient allocations that were measured (docs/reports/runtime-config-baseline-2026-11-27.md,
# 4.1 and 5.1), not a cache of files. Only Postgres and Elasticsearch get a cache of files in their limit (Z1); a limit of another service
# that is higher than its request by more than this is a cache granted to a service that does not need it, and a service that is not in
# the table has no allowance until somebody measures it.
CACHE_SERVICES = ("postgres", "elasticsearch")
TRANSIENT_ALLOWANCE = {
    "keycloak": 0,
    "store": 512 * MIB,
    "api": 1664 * MIB,
    "rabbitmq": 256 * MIB,
    "imgproxy": 448 * MIB,
    "garage": 448 * MIB,
    "worker": 576 * MIB,
    "worker-commands": 336 * MIB,
    "redis": 384 * MIB,
    "varnish": 448 * MIB,
    "mailpit": 224 * MIB,
    "admin": 112 * MIB,
}

STEADY_KINDS = ("Deployment", "StatefulSet")
# Everything that makes a pod. A kind of this list that the budget does not count is an error: a pod it leaves out is a pod it cannot see.
POD_KINDS = ("Deployment", "StatefulSet", "DaemonSet", "ReplicaSet", "ReplicationController", "Job", "CronJob", "Pod")


def spec_of(doc):
    return doc["spec"] if doc["kind"] == "Pod" else pod_spec(doc)


def label(doc):
    return doc["metadata"].get("labels", {}).get("app.kubernetes.io/name") or name(doc)


def gib(value):
    return f"{value / GIB:.2f} GiB"


def pg_bytes(value):
    """A size of a Postgres setting (kB, MB, GB, TB: powers of 1024)."""
    match = re.fullmatch(r"(\d+)(kB|MB|GB|TB)", str(value).strip())
    assert match, f"not a size of Postgres: {value}"
    return int(match.group(1)) * {"kB": 2**10, "MB": 2**20, "GB": 2**30, "TB": 2**40}[match.group(2)]


def redis_bytes(value):
    """A size of a Redis setting (kb, mb, gb: powers of 1024)."""
    match = re.fullmatch(r"(\d+)(kb|mb|gb)", str(value).strip().lower())
    assert match, f"not a size of Redis: {value}"
    return int(match.group(1)) * {"kb": 2**10, "mb": 2**20, "gb": 2**30}[match.group(2)]


def heap(container):
    """-Xmx of a JVM container, in bytes (the options are in the variable of ES or of Keycloak), or None."""
    for variable in ("ES_JAVA_OPTS", "JAVA_OPTS_KC_HEAP"):
        for entry in container.get("env", []):
            if entry["name"] == variable:
                match = re.search(r"-Xmx(\d+)([mMgG])", entry.get("value", ""))
                if match:
                    return int(match.group(1)) * (MIB if match.group(2) in "mM" else GIB)
    return None


def pod(doc, problems, who):
    """(request, limit, CPU request) of the memory of one pod of the workload: the sum of the containers; of a Job also the largest init
    container if it is larger, because a Job works there. A container without the memory limit or the requests is a problem: the budget
    cannot count it."""
    spec = spec_of(doc)

    def sizes(container):
        resources = container.get("resources") or {}
        request = resources.get("requests", {}).get("memory")
        limit = resources.get("limits", {}).get("memory")
        cpu = resources.get("requests", {}).get("cpu")
        where = f"{who} ({container['name']})"
        if limit is None:
            problems.append(f"{where}: no memory limit, so the budget of the node cannot count it")
        if request is None or cpu is None:
            problems.append(f"{where}: no request of memory or of CPU")
        request = quantity_bytes(request) if request is not None else 0
        limit = quantity_bytes(limit) if limit is not None else 0
        if limit < request:
            problems.append(f"{where}: the memory limit {gib(limit)} is below the request {gib(request)}")
        return request, limit, quantity_cpu(cpu) if cpu is not None else 0

    main = [sizes(c) for c in spec["containers"]]
    init = [sizes(c) for c in spec.get("initContainers", [])]
    if doc["kind"] in STEADY_KINDS:
        init = []
    request = max(sum(s[0] for s in main), max((s[0] for s in init), default=0))
    limit = max(sum(s[1] for s in main), max((s[1] for s in init), default=0))
    cpu = max(sum(s[2] for s in main), max((s[2] for s in init), default=0))
    return request, limit, cpu


def pods(docs, generator, problems):
    """The pods of a scenario: a list of (name, kind, count, request, limit, CPU request)."""
    found = []
    for doc in docs:
        kind = doc["kind"]
        if kind not in POD_KINDS:
            continue
        who = f"{kind} {name(doc)}"
        if kind in STEADY_KINDS:
            count = doc["spec"].get("replicas", 1)
        elif kind == "CronJob":
            suspended = doc["spec"].get("suspend", False)
            if label(doc) == "demo-data":
                count = 1 if generator else 0
            else:
                count = 0 if suspended or not generator else 1
            if not suspended and doc["spec"].get("concurrencyPolicy") != "Forbid":
                problems.append(f"{who}: its Jobs may run in parallel (concurrencyPolicy is not Forbid), and the budget counts one pod")
        elif kind == "Job" and label(doc) in JOBS:
            count = 0
        else:
            problems.append(f"{who}: a pod of the kind {kind} that the budget does not count")
            continue
        request, limit, cpu = pod(doc, problems, who)
        found.append((label(doc), kind, count, request, limit, cpu))
    return found


def monitoring_pods(budget):
    return [("monitoring", "Monitoring", 1, 0, budget[1], budget[0])]


def violations(docs, monitoring, generator=False):
    """The list of the faults of the budget of the node in the render `docs`, in the scenario steady (generator False) or generator.
    monitoring is (CPU requests, memory limits) of the monitoring, as support.monitoring_budget() gives them. Empty: it fits."""
    problems = []
    found = pods(docs, generator, problems) + monitoring_pods(monitoring)
    scenario = "with the generator and the Jobs that run besides it" if generator else "in the ordinary work of the shop"

    # The pods one by one.
    by_name = {}
    for service, kind, count, request, limit, cpu in found:
        if kind in STEADY_KINDS:
            by_name[service] = (request, limit, cpu, doc_of(docs, service, kind))
    for service, (request, limit, cpu, doc) in sorted(by_name.items()):
        if service in CACHE_SERVICES:
            continue
        allowance = TRANSIENT_ALLOWANCE.get(service)
        if allowance is None:
            problems.append(f"{service}: no allowance of the transient memory in tests/budget.py; measure it and write it there")
        elif limit - request > allowance:
            problems.append(
                f"{service}: the limit {gib(limit)} is {gib(limit - request)} above the request {gib(request)}, the measured transient "
                f"allocations are {gib(allowance)}: the rest would be a cache of files, which only Postgres and Elasticsearch get")
    problems += services(docs, by_name)

    # The node.
    memory = sum(count * limit for _, _, count, _, limit, _ in found)
    total = memory + SYSTEM_MEMORY + RESERVE_MEMORY
    if total > NODE_MEMORY:
        parts = ", ".join(f"{service} {gib(count * limit)}" for service, _, count, _, limit, _ in sorted(found, key=lambda f: -f[2] * f[4]) if count * limit)
        problems.append(
            f"the limits of the memory {scenario}: {gib(memory)} (monitoring included) + system {gib(SYSTEM_MEMORY)} + reserve "
            f"{gib(RESERVE_MEMORY)} = {gib(total)} exceed the memory of the node {gib(NODE_MEMORY)} by {gib(total - NODE_MEMORY)}; "
            f"by service: {parts}")
    steady_cpu = sum(count * cpu for service, kind, count, _, _, cpu in found if kind in STEADY_KINDS or kind == "Monitoring" or service == "demo-data")
    all_cpu = sum(count * cpu for _, _, count, _, _, cpu in found)
    if steady_cpu > CPU_STEADY:
        problems.append(f"the requests of CPU {scenario}: {steady_cpu:.2f} vCPU (monitoring included) exceed {CPU_STEADY} vCPU")
    if all_cpu > CPU_ALLOCATABLE:
        problems.append(f"the requests of CPU {scenario}: {all_cpu:.2f} vCPU with the Jobs exceed {CPU_ALLOCATABLE} vCPU")
    return problems


def doc_of(docs, service, kind):
    return next(d for d in docs if d["kind"] == kind and label(d) == service)


def services(docs, by_name):
    """The rules of single services: what their configuration needs, and the settings that must agree with their limit."""
    problems = []
    for service, (request, limit, _, doc) in sorted(by_name.items()):
        container = containers(doc)[0]
        if service == "postgres":
            problems += postgres(container, request, limit)
        elif service in ("elasticsearch", "keycloak"):
            xmx = heap(container)
            if xmx is None:
                problems.append(f"{service}: no -Xmx in its Java options, so the size of the heap is the default of the JVM")
            elif request < xmx:
                problems.append(f"{service}: the request {gib(request)} is below its heap {gib(xmx)} (-Xmx), the heap is memory that cannot be reclaimed")
        elif service == "redis":
            problems += redis(container, request, limit)
    return problems


def postgres(container, request, limit):
    """The memory that the configuration of Postgres takes, and the planner told the truth about the cache."""
    problems = []
    args = dict(item.split("=", 1) for item in container["args"][1::2])
    buffers = pg_bytes(args["shared_buffers"])
    cache = pg_bytes(args["effective_cache_size"])
    conf = (REPO / "infra/postgres/postgresql.conf").read_text()
    setting = lambda key: pg_bytes(re.search(rf"^{key}\s*=\s*(\S+)", conf, re.M).group(1).strip("'"))
    maintenance, autovacuum = setting("maintenance_work_mem"), setting("autovacuum_work_mem")
    needed = buffers + GENERATOR_PROCESSES * maintenance + AUTOVACUUM_WORKERS * autovacuum + POSTGRES_PROCESSES
    if request < needed:
        problems.append(
            f"postgres: the request {gib(request)} is below what its configuration takes: shared_buffers {gib(buffers)} + "
            f"{GENERATOR_PROCESSES} x maintenance_work_mem {gib(maintenance)} + {AUTOVACUUM_WORKERS} x autovacuum_work_mem {gib(autovacuum)} + "
            f"processes {gib(POSTGRES_PROCESSES)} = {gib(needed)}")
    if limit < needed:
        problems.append(f"postgres: the limit {gib(limit)} is below what its configuration takes ({gib(needed)}, as above)")
    if cache > limit - POSTGRES_PROCESSES:
        problems.append(
            f"postgres: effective_cache_size {gib(cache)} is more than the limit {gib(limit)} leaves for the cache of the files "
            f"(the limit minus the processes {gib(POSTGRES_PROCESSES)}): the planner counts on a cache that the pod does not have")
    if cache < buffers:
        problems.append(f"postgres: effective_cache_size {gib(cache)} is below shared_buffers {gib(buffers)}")
    return problems


def redis(container, request, limit):
    """maxmemory with noeviction (no key may disappear: they are sessions and limiters), a pod that holds the copy of the fork."""
    args = container.get("args", [])
    if "--maxmemory" not in args or "--maxmemory-policy" not in args:
        return [f"redis: no --maxmemory or --maxmemory-policy in its arguments {args}: without a maxmemory a full Redis is killed by the memory limit and loses every key"]
    maxmemory = redis_bytes(args[args.index("--maxmemory") + 1])
    problems = []
    if args[args.index("--maxmemory-policy") + 1] != "noeviction":
        problems.append("redis: the policy is not noeviction: every key (a session, a limiter) is one that must not disappear")
    if limit < 2 * maxmemory + REDIS_OVERHEAD:
        problems.append(
            f"redis: the limit {gib(limit)} is below 2 x maxmemory {gib(maxmemory)} + overhead {gib(REDIS_OVERHEAD)} "
            f"(the copy of the pages while the RDB is written)")
    if request < maxmemory:
        problems.append(f"redis: the request {gib(request)} is below maxmemory {gib(maxmemory)}: a full Redis is memory that cannot be reclaimed")
    return problems


def faulty(docs, change):
    """A deep copy of the render with `change(docs)` applied: one fault for the test of a rule."""
    copied = copy.deepcopy(docs)
    change(copied)
    return copied


def find(docs, kind, service):
    return next(d for d in docs if d["kind"] == kind and logical(d) == service)
