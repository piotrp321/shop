"""The initContainer network-ready (shop.networkReady) of the Job and CronJob pods, issue #1081.

The NetworkPolicy controller of k3s (kube-router) admits a new pod into each policy that selects a server only ~200 ms after its
first container starts, and rejects its connections before that ("Connection refused"). A short-lived pod that connects as soon
as it starts therefore waits in network-ready until a TCP connection from the pod to each service it uses succeeds.

The script is files/scripts/network-ready.sh, the targets its arguments; scripts/measure.sh puts the same file into its Jobs
(tests/test_measure.py). The render: every Job and CronJob of the chart is either in NETWORK (with the services its containers use) or in EXEMPT (with
the reason), so a new Job that is in neither fails the test; network-ready probes exactly those services, on a port the Service
of that name exposes, from a pod that the policy of the service admits, and runs before every container that is not a wait for
a rollout. The script: against stubs of nc, date and sleep, it goes on once every service connected, retries a refused one every
0.2 s and fails with the service it could not reach once 60 s passed.

The cases: prod, prod-backup (the backup switched on), ci and load."""

import os
import pathlib
import subprocess
import tempfile
import unittest

from support import REPO, by_logical, of_kind, pod_spec

CASES = ("prod", "prod-backup", "ci", "load")
SCRIPT = REPO / "infra/k8s/charts/shop/files/scripts/network-ready.sh"
KUBECTL = "registry.k8s.io/kubectl:"

# Job or CronJob -> the services its containers connect to.
NETWORK = {
    "cart-purge-expired": {"postgres"},
    "order-expiry": {"postgres"},
    "queue-check": {"postgres"},
    "rate-limit-check": {"redis"},
    "sitemap-generate": {"postgres", "garage", "varnish"},
    "reindex": {"postgres", "elasticsearch", "rabbitmq"},
    "backup": {"postgres", "garage"},
    "restore": {"postgres", "garage", "redis", "rabbitmq", "elasticsearch"},
    "demo-data": {"postgres", "elasticsearch", "garage", "keycloak"},
    "initialize": {"postgres", "elasticsearch", "garage", "varnish", "store"},
    "purge-caches": {"varnish", "store"},
    "backfill": {"postgres"},
}
# Job or CronJob -> why it has no network-ready. The first four start with a wait that retries the same service with no deadline
# of its own: during an installation the service may still be starting, which a deadline of 60 s would not survive.
EXEMPT = {
    "garage-init": "wait-for-garage retries until Garage answers",
    "migrate": "wait-for-postgres and wait-for-elasticsearch retry until they answer",
    "keycloak-config": "wait-for-keycloak retries until Keycloak answers",
    "load": "api-reachable retries until the API answers",
    "backup-verify": "its Postgres is a sidecar on 127.0.0.1 and restic reaches R2 outside the cluster",
}
RETRYING_WAITS = {"garage-init": "wait-for-garage", "migrate": "wait-for-postgres", "keycloak-config": "wait-for-keycloak", "load": "api-reachable"}


def jobs(case):
    return by_logical(case, "Job", "CronJob")


def network_ready(workload):
    found = [c for c in (pod_spec(workload).get("initContainers") or []) if c["name"] == "network-ready"]
    return found[0] if found else None


def targets(container):
    """The host:port pairs: the arguments of the script (sh -c <script> network-ready <host:port>...)."""
    assert container["command"] == ["sh", "-c"] and container["args"][1] == "network-ready", container
    return container["args"][2:]


def service_ports(case):
    return {d["metadata"]["name"]: {p["port"] for p in d["spec"]["ports"]} for d in of_kind(case, "Service")}


def policy_clients(case):
    """<service> -> the app.kubernetes.io/name of the pods its policy <service>-clients admits."""
    found = {}
    for policy in of_kind(case, "NetworkPolicy"):
        name = policy["metadata"]["name"]
        if not name.endswith("-clients"):
            continue
        rule = policy["spec"]["ingress"][0]["from"][0]["podSelector"]["matchExpressions"][0]
        found[name[: -len("-clients")]] = set(rule["values"])
    return found


class TheRenderTest(unittest.TestCase):
    def test_every_job_and_cronjob_is_listed(self):
        for case in CASES:
            for name in jobs(case):
                self.assertIn(name, NETWORK.keys() | EXEMPT.keys(), f"{case}: a new Job {name}: add it to NETWORK with its services (and shop.networkReady to it) or to EXEMPT with the reason")

    def test_the_lists_name_only_jobs_of_the_render(self):
        rendered = set().union(*(jobs(case).keys() for case in CASES))
        self.assertEqual(set(), (NETWORK.keys() | EXEMPT.keys()) - rendered)

    def test_the_job_waits_for_exactly_its_services(self):
        for case in CASES:
            for name, workload in jobs(case).items():
                if name not in NETWORK:
                    continue
                container = network_ready(workload)
                self.assertIsNotNone(container, f"{case} {name}")
                self.assertEqual(NETWORK[name], {t.split(":")[0] for t in targets(container)}, f"{case} {name}")

    def test_the_port_is_one_of_the_service(self):
        for case in CASES:
            ports = service_ports(case)
            for name, workload in jobs(case).items():
                if name not in NETWORK:
                    continue
                for target in targets(network_ready(workload)):
                    host, port = target.split(":")
                    self.assertIn(host, ports, f"{case} {name}: no Service {host}")
                    self.assertIn(int(port), ports[host], f"{case} {name}: {target}")

    def test_the_policy_of_each_service_admits_the_job(self):
        # A service whose policy does not admit the pod would refuse it for good: the wait would always fail.
        for case in CASES:
            clients = policy_clients(case)
            self.assertIn("postgres", clients, case)
            for name, workload in jobs(case).items():
                if name not in NETWORK:
                    continue
                for service in NETWORK[name]:
                    if service in clients:
                        self.assertIn(name, clients[service], f"{case} {name} -> {service}")

    def test_it_runs_before_every_container_but_the_waits_for_a_rollout(self):
        for case in CASES:
            for name, workload in jobs(case).items():
                if name not in NETWORK:
                    continue
                inits = (pod_spec(workload).get("initContainers") or [])
                index = [c["name"] for c in inits].index("network-ready")
                for before in inits[:index]:
                    self.assertTrue(before["image"].startswith(KUBECTL), f"{case} {name}: {before['name']} runs before network-ready")

    def test_it_runs_in_the_image_of_the_waits_with_the_resources_of_an_init_container(self):
        for case in CASES:
            for name, workload in jobs(case).items():
                if name not in NETWORK:
                    continue
                container = network_ready(workload)
                wait = pod_spec(by_logical(case, "Job")["migrate"])["initContainers"][0]
                self.assertEqual("wait-for-postgres", wait["name"])
                self.assertEqual(wait["image"], container["image"], f"{case} {name}")
                self.assertEqual(wait["resources"], container["resources"], f"{case} {name}")
                self.assertNotIn("env", container, f"{case} {name}: it reads no secret")
                self.assertNotIn("volumeMounts", container, f"{case} {name}")

    def test_the_script_is_the_one_file_that_scripts_measure_sh_uses_too(self):
        for case in CASES:
            for name, workload in jobs(case).items():
                if name in NETWORK:
                    self.assertEqual(SCRIPT.read_text(), network_ready(workload)["args"][0], f"{case} {name}")

    def test_an_exempt_job_starts_with_its_retrying_wait(self):
        for case in CASES:
            for name, workload in jobs(case).items():
                if name not in RETRYING_WAITS:
                    continue
                inits = (pod_spec(workload).get("initContainers") or [])
                self.assertEqual(RETRYING_WAITS[name], inits[0]["name"] if inits else None, f"{case} {name}")
                self.assertIn("until ", " ".join(inits[0].get("args", []) + inits[0].get("command", [])), f"{case} {name}")
                self.assertIsNone(network_ready(workload), f"{case} {name}")


# The stubs: nc fails (a refused connection) as many times for a host as the file refuse-<host> says, and logs every call; date
# prints the seconds of the file clock and adds the step of the file step to it; sleep logs its argument.
NC = """#!/bin/sh
host="$4"
echo "nc $*" >> "$STUB_DIR/log"
left="$(cat "$STUB_DIR/refuse-$host" 2>/dev/null || echo 0)"
if [ "$left" -gt 0 ]; then
  echo $((left - 1)) > "$STUB_DIR/refuse-$host"
  exit 1
fi
exit 0
"""
DATE = """#!/bin/sh
now="$(cat "$STUB_DIR/clock")"
echo $((now + $(cat "$STUB_DIR/step"))) > "$STUB_DIR/clock"
echo "$now"
"""
SLEEP = """#!/bin/sh
echo "sleep $*" >> "$STUB_DIR/log"
"""


class TheScriptTest(unittest.TestCase):
    def arguments(self):
        return network_ready(jobs("ci")["reindex"])["args"]

    def run_script(self, refuse, step=0):
        with tempfile.TemporaryDirectory() as stub_dir:
            stubs = pathlib.Path(stub_dir)
            for name, body in (("nc", NC), ("date", DATE), ("sleep", SLEEP)):
                (stubs / name).write_text(body)
                (stubs / name).chmod(0o755)
            (stubs / "clock").write_text("1000")
            (stubs / "step").write_text(str(step))
            for host, times in refuse.items():
                (stubs / f"refuse-{host}").write_text(str(times))
            env = dict(os.environ, PATH=f"{stub_dir}:{os.environ['PATH']}", STUB_DIR=stub_dir)
            result = subprocess.run(["sh", "-c", *self.arguments()], env=env, capture_output=True, text=True, timeout=30)
            log = (stubs / "log").read_text().splitlines() if (stubs / "log").exists() else []
            return result, log

    def test_every_service_that_accepts_at_once_passes_without_a_sleep(self):
        result, log = self.run_script({})
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual(["nc -z -w 1 postgres 5432", "nc -z -w 1 elasticsearch 9200", "nc -z -w 1 rabbitmq 5672"], log)
        self.assertIn("network-ready: rabbitmq:5672 accepts connections from this pod (try 1)", result.stdout)

    def test_a_refused_service_is_tried_again_every_200_ms_and_then_passes(self):
        result, log = self.run_script({"elasticsearch": 2})
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual(
            ["nc -z -w 1 postgres 5432", "nc -z -w 1 elasticsearch 9200", "sleep 0.2", "nc -z -w 1 elasticsearch 9200", "sleep 0.2",
             "nc -z -w 1 elasticsearch 9200", "nc -z -w 1 rabbitmq 5672"],
            log,
        )
        self.assertIn("network-ready: elasticsearch:9200 accepts connections from this pod (try 3)", result.stdout)

    def test_after_60_s_the_pod_fails_with_the_service_it_could_not_reach(self):
        # Every call of date moves the clock by 10 s: the first one sets the deadline (1060), the seventh reaches it.
        result, log = self.run_script({"rabbitmq": 1000}, step=10)
        self.assertEqual(1, result.returncode)
        self.assertIn("network-ready: rabbitmq:5672 did not accept a connection from this pod within 60 s (6 tries)", result.stderr)
        self.assertEqual(6, log.count("nc -z -w 1 rabbitmq 5672"), log)

    def test_the_deadline_counts_from_the_start_for_all_services(self):
        # postgres takes the first 60 s: elasticsearch gets one try, not 60 s of its own.
        result, log = self.run_script({"postgres": 5, "elasticsearch": 1000}, step=10)
        self.assertEqual(1, result.returncode)
        self.assertIn("network-ready: elasticsearch:9200 did not accept a connection from this pod within 60 s (1 tries)", result.stderr)
        self.assertNotIn("nc -z -w 1 rabbitmq 5672", log)


if __name__ == "__main__":
    unittest.main()
