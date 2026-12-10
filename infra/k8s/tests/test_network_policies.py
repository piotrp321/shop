"""The NetworkPolicies of the services of data (security audit 2026-12-02, SA-06; templates/network-policies.yaml): each takes
connections only from the pods that use it and from Alloy on its metrics port, and every pod of the image of the api is a client of
all of them, so a new Job of the api that is not on the list is found here and not by an outage."""

import unittest

from support import WORKLOADS, by_logical, logical, of_kind, pod_spec

SERVICES = ("postgres", "redis", "elasticsearch", "rabbitmq", "garage", "mailpit")
METRICS = {"postgres": 5432, "redis": 6379, "elasticsearch": 9200, "rabbitmq": 15692}
# The clients that are not pods of the image of the api.
OTHERS = {
    "postgres": {"keycloak"},
    "redis": {"store", "store-checkout"},
    "elasticsearch": {"smoke-tools"},
    "rabbitmq": set(),
    "garage": {"garage", "garage-init", "imgproxy"},
    "mailpit": {"keycloak", "smoke-tools"},
}
SMOKE = {"smoke-tools"}
# The pod of the image of the api that scripts/measure.sh creates (W13): a client of every service, as the pods of the chart.
SCRIPT_API = {"perf-measure-w13"}
CASES = ("prod", "ci", "load")


def from_namespace(rule):
    """The namespace a rule admits pods of, None for a rule of this namespace, "*" for a rule of any source (no from)."""
    if "from" not in rule:
        return "*"
    selector = rule["from"][0].get("namespaceSelector")
    return selector["matchLabels"]["kubernetes.io/metadata.name"] if selector else None


def policies(case):
    return {doc["metadata"]["name"]: doc for doc in of_kind(case, "NetworkPolicy")}


def clients(policy):
    (rule,) = [r for r in policy["spec"]["ingress"] if "ports" not in r]
    (peer,) = rule["from"]
    (expression,) = peer["podSelector"]["matchExpressions"]
    assert expression["key"] == "app.kubernetes.io/name" and expression["operator"] == "In", expression
    assert "namespaceSelector" not in peer, peer
    return set(expression["values"])


def api_pods(case):
    found = set()
    for workload in of_kind(case, *WORKLOADS):
        spec = pod_spec(workload)
        for container in spec["containers"] + spec.get("initContainers", []):
            image = container["image"].split("@")[0].rsplit(":", 1)[0]
            if image.endswith(("/api", "/profiler")):
                found.add(logical(workload))
    return found


class NetworkPoliciesTest(unittest.TestCase):
    def test_each_service_of_data_takes_connections_only_from_its_clients(self):
        for case in CASES:
            found = policies(case)
            api = api_pods(case)
            for service in SERVICES:
                policy = found[f"{service}-clients"]
                self.assertEqual({"app.kubernetes.io/name": service, "app.kubernetes.io/instance": "shop"},
                                 policy["spec"]["podSelector"]["matchLabels"], case)
                self.assertEqual(["Ingress"], policy["spec"]["policyTypes"], case)
                self.assertLessEqual(api, clients(policy), f"{case} {service}: a pod of the api image is not a client")
        # ci renders every pod of the api image: the other clients are exactly those of the table.
        api = api_pods("ci")
        for service in SERVICES:
            self.assertEqual(OTHERS[service], clients(policies("ci")[f"{service}-clients"]) - api - SCRIPT_API, service)
            self.assertLessEqual(SCRIPT_API, clients(policies("ci")[f"{service}-clients"]), service)

    def test_only_the_pods_of_the_api_image_reach_the_purge_listener_of_varnish(self):
        # F12 of docs/features/frontend-cache/spec.md: the store traffic and the catalog reads use port 80, Alloy 9464, a purge 8090.
        for case in CASES:
            policy = policies(case)["varnish-purge"]
            self.assertEqual({"app.kubernetes.io/name": "varnish", "app.kubernetes.io/instance": "shop"},
                             policy["spec"]["podSelector"]["matchLabels"], case)
            self.assertEqual(["Ingress"], policy["spec"]["policyTypes"], case)
            anyone, purge = policy["spec"]["ingress"]
            self.assertNotIn("from", anyone, case)
            self.assertEqual({80, 9464}, {p["port"] for p in anyone["ports"]}, case)
            self.assertEqual([{"protocol": "TCP", "port": 8090}], purge["ports"], case)
            (peer,) = purge["from"]
            (expression,) = peer["podSelector"]["matchExpressions"]
            self.assertEqual(("app.kubernetes.io/name", "In"), (expression["key"], expression["operator"]), case)
            self.assertEqual(api_pods(case) | SCRIPT_API, set(expression["values"]), case)

    def test_only_alloy_reads_the_metrics_port_and_nothing_else(self):
        for case in CASES:
            for service in SERVICES:
                rules = [r for r in policies(case)[f"{service}-clients"]["spec"]["ingress"] if from_namespace(r) == "monitoring"]
                if service not in METRICS:
                    self.assertEqual([], rules, f"{case} {service}")
                    continue
                (rule,) = rules
                self.assertEqual([{"protocol": "TCP", "port": METRICS[service]}], rule["ports"], f"{case} {service}")
                (peer,) = rule["from"]
                self.assertEqual({"kubernetes.io/metadata.name": "monitoring"}, peer["namespaceSelector"]["matchLabels"])
                self.assertEqual({"app.kubernetes.io/name": "alloy", "app.kubernetes.io/instance": "monitoring-alloy"},
                                 peer["podSelector"]["matchLabels"])

    def test_every_client_is_a_workload_of_the_chart_or_a_pod_of_the_smoke_test(self):
        # A name with a typo would leave its pods without the service.
        names = set(by_logical("ci", *WORKLOADS))
        for service in SERVICES:
            self.assertEqual(set(), clients(policies("ci")[f"{service}-clients"]) - names - SMOKE - SCRIPT_API, service)

    def test_varnish_reaches_only_the_web_endpoint_of_garage(self):
        """Varnish reads the sitemap from the web endpoint of Garage (3902) and is not a client of the S3 port or of any other service."""
        rules = [r for r in policies("ci")["garage-clients"]["spec"]["ingress"] if "ports" in r and "podSelector" in r["from"][0] and "namespaceSelector" not in r["from"][0]]
        (rule,) = rules
        self.assertEqual([{"protocol": "TCP", "port": 3902}], rule["ports"])
        (expression,) = rule["from"][0]["podSelector"]["matchExpressions"]
        self.assertEqual(["varnish"], expression["values"])
        for case in CASES:
            for service in SERVICES:
                self.assertNotIn("varnish", clients(policies(case)[f"{service}-clients"]), f"{case} {service}")

    def test_the_panel_varnish_and_mailpit_are_clients_of_nothing(self):
        for service in SERVICES:
            self.assertFalse({"admin", "varnish", "mailpit", "load"} & clients(policies("ci")[f"{service}-clients"]), service)

    def test_only_traefik_reaches_the_s3_api_of_garage_from_outside_the_namespace(self):
        # S1 of docs/features/csv-transfer/spec.md: the host files.<domain> is the S3 API of Garage; nothing else of kube-system.
        for case in CASES:
            for service in SERVICES:
                rules = [r for r in policies(case)[f"{service}-clients"]["spec"]["ingress"] if from_namespace(r) == "kube-system"]
                if service != "garage":
                    self.assertEqual([], rules, f"{case} {service}")
                    continue
                (rule,) = rules
                self.assertEqual([{"protocol": "TCP", "port": 3900}], rule["ports"], case)
                (peer,) = rule["from"]
                self.assertEqual({"app.kubernetes.io/name": "traefik"}, peer["podSelector"]["matchLabels"], case)
            # Varnish is the entry of the store host: its port 80 (and 9464) admit any source, as before it had a policy.
            others = [r for n, p in policies(case).items() for r in p["spec"].get("ingress", [])
                      if from_namespace(r) not in (None, "monitoring", "kube-system") and not (n == "varnish-purge" and from_namespace(r) == "*")]
            self.assertEqual([], others, case)


if __name__ == "__main__":
    unittest.main()
