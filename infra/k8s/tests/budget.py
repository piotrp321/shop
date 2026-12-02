"""The resource budget of the node (docs/features/runtime-config/spec.md: Z1, Z2 and D1, the decision of the owner of 2026-11-29), as
functions over the documents of a render. The tests of test_workloads.py apply it to the render of prod and, to show that it catches what it
must, to copies of that render with one fault each.

The rule of the node: the requests of the memory of every pod that can exist at the same time, plus the monitoring, the system (k3s, the
kernel outside the cgroups of the pods, Argo CD, kube-system: measured, 2.8 GiB) and the reserve of the node (the threshold of the eviction
and a margin: 1 GiB) do not exceed the memory of the node (22.9 GiB), and their requests of the CPU stay up to 7 vCPU of the 8 for the steady
pods and the generator, up to 8 with the Jobs. The scheduler places a pod by its requests, so every scenario can be scheduled and a pod that
stays within its request is not the one the kubelet evicts. The limits are the ceilings of single services and may sum above the node
(overcommit): a pod needs a limit at least its request and at most the memory that the node gives the pods, and what the overcommit costs
is watched in Grafana (restarts and OOM kills, container_memory_rss and container_memory_cache, the memory PSI of the node), not computed.

A pod counts as Kubernetes counts it: the larger of the sum of its containers and sidecars (init containers with restartPolicy Always) and
of its largest init container with the sidecars started before it (the init containers run one after another, before the containers), for
every kind of workload. The scenarios are the sets of pods that can exist at the same time,
each named in the message of an error with its components:
  ordinary    the Deployments and StatefulSets (replicas times the pods), the monitoring, and the CronJobs that are not suspended and can run
              at once: their schedules and activeDeadlineSeconds are laid over a day, a CronJob with concurrencyPolicy Forbid is one pod, and the
              minute with the largest requests of memory counts for the memory, the minute with the largest requests of CPU for the CPU (a
              CronJob without a deadline runs all the time);
  reindex     ordinary and the Job of the suspended CronJob reindex (`make reindex`: the shop is open);
  generator   ordinary and the generator of the demo data (the Job that `make generate` makes of the suspended CronJob demo-data). The shop is
              closed then (the NetworkPolicy shop-closed), but its pods run on. It does not run together with the reindex: both take the
              lock of scripts/shop-closed.sh;
  deployment  ordinary, the Job of make reindex (a deployment may run during a rebuild), the Jobs of a version of one sync wave (migrate, ...
              run in parallel) and the extra pod of every Deployment of that wave (rollingUpdate maxSurge), one scenario for every wave that has
              any.
The CronJobs restore and load are started by hand and are in no scenario.
"""

import copy
import re

from support import JOBS, REPO, containers, logical, name, pod_spec, quantity_bytes, quantity_cpu, wave

MIB = 2**20
GIB = 2**30
NODE_MEMORY = 22.9 * GIB
SYSTEM_MEMORY = 2.8 * GIB
RESERVE_MEMORY = GIB
# What the node gives the pods: the most one pod may be limited to.
POD_MEMORY = NODE_MEMORY - SYSTEM_MEMORY - RESERVE_MEMORY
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
# Varnish keeps its cache (VARNISH_SIZE) in its own memory, and the threads, the VCL and the transient storage come on top.
VARNISH_OVERHEAD = 64 * MIB

STEADY_KINDS = ("Deployment", "StatefulSet")
# Everything that makes a pod. A kind of this list that the budget does not count is an error: a pod it leaves out is a pod it cannot see.
POD_KINDS = ("Deployment", "StatefulSet", "DaemonSet", "ReplicaSet", "ReplicationController", "Job", "CronJob", "Pod")
DAY = 1440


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


def varnish_bytes(value):
    """A size of VARNISH_SIZE (K, M, G: powers of 1024)."""
    match = re.fullmatch(r"(\d+)([KMG])", str(value).strip())
    assert match, f"not a size of Varnish: {value}"
    return int(match.group(1)) * {"K": 2**10, "M": 2**20, "G": 2**30}[match.group(2)]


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
    """The sizes of one pod of the workload: (request, limit, CPU request) of the pod as Kubernetes counts it (the larger of the sum of
    the containers and of the largest init container), and (request, limit) of the containers alone (what the service has for itself). A
    container without the memory limit or the requests is a problem, and so is a limit of the pod above what the node gives the pods."""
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
    # An init container with restartPolicy Always is a sidecar: it runs on next to the containers, so Kubernetes adds it to their sum,
    # and an ordinary init container after it runs next to the sidecars started before it.
    sidecars, init = [], []
    for container in spec.get("initContainers", []):
        size = sizes(container)
        if container.get("restartPolicy") == "Always":
            sidecars.append(size)
        else:
            init.append(tuple(size[i] + sum(s[i] for s in sidecars) for i in range(3)))
    main_request, main_limit = sum(s[0] for s in main), sum(s[1] for s in main)
    request = max(main_request + sum(s[0] for s in sidecars), max((s[0] for s in init), default=0))
    limit = max(main_limit + sum(s[1] for s in sidecars), max((s[1] for s in init), default=0))
    if limit > POD_MEMORY:
        problems.append(f"{who}: the memory limit {gib(limit)} is above what the node gives the pods ({gib(POD_MEMORY)}), so it is no limit")
    cpu = max(sum(s[2] for s in main + sidecars), max((s[2] for s in init), default=0))
    return {"request": request, "limit": limit, "cpu": cpu, "main_request": main_request, "main_limit": main_limit}


def cron_field(text, low, high):
    """The values of a field of a cron schedule: `*`, `*/n`, `a`, `a-b`, `a-b/n`, `a/n` and lists of them."""
    values = set()
    for part in text.split(","):
        step = 1
        if "/" in part:
            part, step_text = part.split("/", 1)
            step = int(step_text)
        if part == "*":
            first, last = low, high
        elif "-" in part:
            first, last = (int(x) for x in part.split("-", 1))
        else:
            first = int(part)
            last = high if step != 1 else first
        values.update(range(first, last + 1, step))
    return values


def cron_starts(schedule):
    """The minutes of a day (0..1439) at which a CronJob starts: the minute and the hour fields, every day (days are not narrowed: the
    schedule that runs less often is counted as if it ran every day)."""
    minute, hour = schedule.split()[:2]
    return sorted(h * 60 + m for h in cron_field(hour, 0, 23) for m in cron_field(minute, 0, 59))


def cron_minutes(doc):
    """The minutes of a day in which a pod of the CronJob can be running: from every start for its activeDeadlineSeconds (Forbid: one pod)."""
    deadline = doc["spec"]["jobTemplate"]["spec"].get("activeDeadlineSeconds")
    if deadline is None:
        return set(range(DAY))
    length = max(1, -(-deadline // 60))
    if length >= DAY:
        return set(range(DAY))
    return {(start + i) % DAY for start in cron_starts(doc["spec"]["schedule"]) for i in range(length)}


class Plan:
    """What a render holds, sorted into the parts of the scenarios; `problems` are the faults that belong to no scenario."""

    def __init__(self, docs, monitoring):
        self.problems = []
        self.steady = []  # one entry per Deployment or StatefulSet: dict(kind, object, label, doc, replicas, sizes)
        self.crons = []  # the CronJobs that are not suspended: dict(label, doc, sizes)
        self.manual = {}  # label -> sizes of the suspended CronJobs
        self.version_jobs = []  # dict(label, wave, sizes)
        self.monitoring = {"label": "monitoring", "request": monitoring[1], "cpu": monitoring[0]}
        for doc in docs:
            kind = doc["kind"]
            if kind not in POD_KINDS:
                continue
            who = f"{kind} {name(doc)}"
            if kind in STEADY_KINDS:
                self.steady.append({"kind": kind, "object": name(doc), "label": label(doc), "doc": doc,
                                    "replicas": doc["spec"].get("replicas", 1), "sizes": pod(doc, self.problems, who)})
            elif kind == "CronJob":
                suspended = doc["spec"].get("suspend", False)
                if not suspended and doc["spec"].get("concurrencyPolicy") != "Forbid":
                    self.problems.append(f"{who}: its Jobs may run in parallel (concurrencyPolicy is not Forbid), and the budget counts one pod")
                sizes = pod(doc, self.problems, who)
                if suspended:
                    self.manual[label(doc)] = sizes
                else:
                    self.crons.append({"label": label(doc), "doc": doc, "sizes": sizes})
            elif kind == "Job" and label(doc) in JOBS:
                self.version_jobs.append({"label": label(doc), "wave": wave(doc), "sizes": pod(doc, self.problems, who)})
            else:
                self.problems.append(f"{who}: a pod of the kind {kind} that the budget does not count")

    def component(self, label_, sizes, count=1):
        return {"label": label_, "request": count * sizes["request"], "cpu": count * sizes["cpu"]}

    def busiest(self, key):
        """The CronJobs that run at once in the minute of the day with the largest sum of `key` of their pods, and that minute."""
        busiest, at = [], 0
        for minute in range(DAY):
            active = [c for c in self.crons if minute in c["minutes"]]
            if sum(c["sizes"][key] for c in active) > sum(c["sizes"][key] for c in busiest):
                busiest, at = active, minute
        return busiest, at

    def ordinary(self):
        """The steady pods, the monitoring and the CronJobs of the minute of the day with the largest requests of memory; the CPU of the
        CronJobs of the minute with the largest requests of CPU is kept apart (`cron_cpu`), since it may be another minute."""
        parts = [self.component(s["label"], s["sizes"], s["replicas"]) for s in self.steady] + [self.monitoring]
        busiest, at = self.busiest("request")
        by_cpu, _ = self.busiest("cpu")
        self.cron_cpu = sum(c["sizes"]["cpu"] for c in by_cpu)
        crons = [dict(self.component(c["label"], c["sizes"]), cron=True) for c in busiest]
        return parts, crons, f"{at // 60:02d}:{at % 60:02d}"

    def scenarios(self):
        for cron in self.crons:
            cron["minutes"] = cron_minutes(cron["doc"])
        base, crons, at = self.ordinary()
        ordinary = base + crons
        result = [("ordinary", f"steady pods and monitoring, and the CronJobs of {at} that run at once", ordinary, base)]
        if "reindex" in self.manual:
            result.append(("reindex", "ordinary and the Job of make reindex (the shop is open)", ordinary + [self.component("reindex", self.manual["reindex"])], base))
        if "demo-data" in self.manual:
            generator = self.component("demo-data", self.manual["demo-data"])
            result.append(("generator", "ordinary and the generator of the demo data (the shop is closed, its pods run on)",
                           ordinary + [generator], base + [generator]))
        surging = {}
        for s in self.steady:
            strategy = s["doc"]["spec"].get("strategy", {})
            if s["kind"] == "Deployment" and strategy.get("type", "RollingUpdate") == "RollingUpdate":
                surge = strategy.get("rollingUpdate", {}).get("maxSurge", 1)
                surging.setdefault(wave(s["doc"]), []).append(self.component(f"{s['label']} (surge)", s["sizes"], surge))
        jobs = {}
        for j in self.version_jobs:
            jobs.setdefault(j["wave"], []).append(self.component(j["label"], j["sizes"]))
        # A deployment may run while make reindex rebuilds the index (docs/features/async-indexing/spec.md), so its waves count with it.
        rebuild = [self.component("reindex", self.manual["reindex"])] if "reindex" in self.manual else []
        for number in sorted(set(surging) | set(jobs)):
            extra = rebuild + jobs.get(number, []) + surging.get(number, [])
            result.append((f"deployment wave {number}",
                           f"ordinary, the Job of make reindex, the version Jobs of the wave in parallel and the Deployments of the wave "
                           f"that roll at once (maxSurge): {', '.join(c['label'] for c in extra)}", ordinary + extra, base))
        return result


def violations(docs, monitoring, scenario=None):
    """The faults of the budget of the node in the render `docs`: those of single services, and those of every scenario (docstring of the
    module), each with its scenario, the components and the sums in the message. monitoring is (CPU requests, memory requests) of the monitoring,
    as support.monitoring_budget() gives them. `scenario` limits the result to the scenarios whose name starts so (and to the faults of single
    services for "ordinary"). Empty: it fits."""
    plan = Plan(docs, monitoring)
    problems = list(plan.problems) + services(plan)
    for name_, description, components, steady_cpu in plan.scenarios():
        memory = sum(c["request"] for c in components)
        total = memory + SYSTEM_MEMORY + RESERVE_MEMORY
        where = f"scenario {name_} ({description})"
        if total > NODE_MEMORY:
            parts = ", ".join(f"{c['label']} {gib(c['request'])}" for c in sorted(components, key=lambda c: -c["request"]) if c["request"])
            problems.append(
                f"{where}: the requests of the memory {gib(memory)} (monitoring included) + system {gib(SYSTEM_MEMORY)} + reserve "
                f"{gib(RESERVE_MEMORY)} = {gib(total)} exceed the memory of the node {gib(NODE_MEMORY)} by {gib(total - NODE_MEMORY)}; "
                f"components: {parts}")
        cpu = sum(c["cpu"] for c in components if not c.get("cron")) + plan.cron_cpu
        pods_cpu = sum(c["cpu"] for c in steady_cpu)
        if name_ in ("ordinary", "generator") and pods_cpu > CPU_STEADY:
            problems.append(
                f"{where}: the requests of CPU of the steady pods and the monitoring{' and the generator' if name_ == 'generator' else ''} "
                f"{pods_cpu:.2f} vCPU exceed {CPU_STEADY} vCPU")
        if cpu > CPU_ALLOCATABLE:
            problems.append(f"{where}: the requests of CPU {cpu:.2f} vCPU exceed the {CPU_ALLOCATABLE} vCPU of the node")
    if scenario is not None:
        problems = [p for p in problems if p.startswith(f"scenario {scenario}") or (scenario == "ordinary" and not p.startswith("scenario "))]
    return problems


def services(plan):
    """The rules of single services: what their configuration needs, and the settings that must agree with the request and the limit.
    A service is a Deployment or a StatefulSet, by its kind and the name of the object (the label can be shared or changed)."""
    problems = []
    seen = {}
    for s in plan.steady:
        key = (s["kind"], s["object"])
        if key in seen:
            problems.append(f"{s['kind']} {s['object']}: twice in the render")
        seen[key] = s
        service, request, limit = s["label"], s["sizes"]["main_request"], s["sizes"]["main_limit"]
        container = containers(s["doc"])[0]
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
        elif service == "redis-cache":
            problems += redis_cache(container, request, limit)
        elif service == "varnish":
            problems += varnish(container, request, limit)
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


def last_value(args, flag):
    """The value of the last `flag` in the arguments (Redis reads them in order, a later one wins), or None."""
    for i in range(len(args) - 2, -1, -1):
        if args[i] == flag:
            return args[i + 1]
    return None


def redis(container, request, limit):
    """maxmemory with noeviction (no key may disappear: they are sessions and limiters), a pod that holds the copy of the fork."""
    args = container.get("args", [])
    memory, policy = last_value(args, "--maxmemory"), last_value(args, "--maxmemory-policy")
    if memory is None or policy is None:
        return [f"redis: no --maxmemory or --maxmemory-policy in its arguments {args}: without a maxmemory a full Redis is killed by the memory limit and loses every key"]
    maxmemory = redis_bytes(memory)
    problems = []
    if policy != "noeviction":
        problems.append(f"redis: the policy is not noeviction (arguments {args}): every key (a session, a limiter) is one that must not disappear")
    if limit < 2 * maxmemory + REDIS_OVERHEAD:
        problems.append(
            f"redis: the limit {gib(limit)} is below 2 x maxmemory {gib(maxmemory)} + overhead {gib(REDIS_OVERHEAD)} "
            f"(the copy of the pages while the RDB is written)")
    if request < maxmemory:
        problems.append(f"redis: the request {gib(request)} is below maxmemory {gib(maxmemory)}: a full Redis is memory that cannot be reclaimed")
    return problems


def redis_cache(container, request, limit):
    """The cache Redis: maxmemory with allkeys-lru (every key is a cache entry the store renders again) and nothing on a disk (no RDB, so
    no fork: the request and the limit hold maxmemory and the overhead; a full cache is memory that cannot be reclaimed)."""
    args = container.get("args", [])
    memory, policy = last_value(args, "--maxmemory"), last_value(args, "--maxmemory-policy")
    if memory is None or policy is None:
        return [f"redis-cache: no --maxmemory or --maxmemory-policy in its arguments {args}: without a maxmemory the cache grows until the limit kills it"]
    maxmemory = redis_bytes(memory)
    problems = []
    if policy != "allkeys-lru":
        problems.append(f"redis-cache: the policy is not allkeys-lru (arguments {args}): a full cache must evict, not refuse the writes")
    if last_value(args, "--save") != "" or last_value(args, "--appendonly") != "no":
        problems.append(f"redis-cache: it keeps the cache on a disk (arguments {args}): it needs --save \"\" and --appendonly no")
    needed = maxmemory + REDIS_OVERHEAD
    if request < needed:
        problems.append(f"redis-cache: the request {gib(request)} is below maxmemory {gib(maxmemory)} + overhead {gib(REDIS_OVERHEAD)}: a full cache is memory that cannot be reclaimed")
    if limit < needed:
        problems.append(f"redis-cache: the limit {gib(limit)} is below maxmemory {gib(maxmemory)} + overhead {gib(REDIS_OVERHEAD)}")
    return problems


def varnish(container, request, limit):
    """The cache of Varnish is memory of the pod that cannot be reclaimed once it fills: the request holds it with the overhead."""
    size = next((e.get("value") for e in container.get("env", []) if e["name"] == "VARNISH_SIZE"), None)
    if size is None:
        return ["varnish: no VARNISH_SIZE, so the cache is the default of the image"]
    cache = varnish_bytes(size)
    problems = []
    if request < cache + VARNISH_OVERHEAD:
        problems.append(
            f"varnish: the request {gib(request)} is below VARNISH_SIZE {gib(cache)} + overhead {gib(VARNISH_OVERHEAD)}: "
            f"a full cache is memory that cannot be reclaimed")
    if limit < cache + VARNISH_OVERHEAD:
        problems.append(f"varnish: the limit {gib(limit)} is below VARNISH_SIZE {gib(cache)} + overhead {gib(VARNISH_OVERHEAD)}")
    return problems


def faulty(docs, change):
    """A deep copy of the render with `change(docs)` applied: one fault for the test of a rule."""
    copied = copy.deepcopy(docs)
    change(copied)
    return copied


def find(docs, kind, service):
    return next(d for d in docs if d["kind"] == kind and logical(d) == service)
