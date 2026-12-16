"""The network of the namespace (templates/network-policies.yaml, docs/features/cluster-isolation/spec.md, D1): every pod is denied
every connection but DNS and the rows of the table of flows. A workload whose environment, arguments or wait containers name a
service and port that its row lacks is found here, not by an outage on the server."""

import json
import re
import unittest

from support import WORKLOADS, by_logical, logical, of_kind, pod_spec

CASES = ("prod", "ci", "load", "prod-order-brevo", "ci-keycloak-brevo")
# Pods made by scripts, not by the chart (scripts/smoke.sh, scripts/measure.sh).
SCRIPT_PODS = {"smoke-tools", "perf-measure", "perf-measure-w13"}
PEERS = {"traefik": "kube-system", "alloy": "monitoring"}
PUBLIC = {"api": 80, "varnish": 80, "store": 3000, "store-checkout": 3000}
PRIVATE = {"10.0.0.0/8", "100.64.0.0/10", "127.0.0.0/8", "169.254.0.0/16", "172.16.0.0/12", "192.168.0.0/16"}
# The pods that may leave the cluster: Sentry, the pool of demo photos, Brevo (SMTP 587).
INTERNET = {"store": {443}, "store-checkout": {443}, "keycloak": {587}, "perf-measure": {443}}  # perf-measure: apk add curl
# The pods that run kubectl (shop.waitRollout and the Job reindex): the only ones that mount a token (test_hardening.py).
KUBE_API = {"initialize", "purge-caches", "reindex"}


def policies(case):
    return {doc["metadata"]["name"]: doc for doc in of_kind(case, "NetworkPolicy")}


def peer_name(peer):
    """The table name of a peer: a pod of this namespace by its name, traefik, alloy, internet or kube-api."""
    if "ipBlock" in peer:
        return "internet" if peer["ipBlock"].get("except") else "kube-api"
    labels = peer["podSelector"].get("matchLabels", {})
    if "namespaceSelector" in peer:
        namespace = peer["namespaceSelector"]["matchLabels"]["kubernetes.io/metadata.name"]
        (found,) = [n for n, ns in PEERS.items() if ns == namespace]
        return found
    return labels["app.kubernetes.io/name"]


def egress(case):
    """{client: {(server, port)}} of the policies <client>-egress."""
    found = {}
    for name, policy in policies(case).items():
        if name.endswith("-egress"):
            client = policy["spec"]["podSelector"]["matchLabels"]["app.kubernetes.io/name"]
            for rule in policy["spec"]["egress"]:
                for peer in rule["to"]:
                    found.setdefault(client, set()).update((peer_name(peer), p["port"]) for p in rule["ports"])
    return found


def ingress(case):
    """{server: {(client, port)}} of the policies <server>-ingress and public-entry (open)."""
    found = {}
    for name, policy in policies(case).items():
        if not (name.endswith("-ingress") or name == "public-entry"):
            continue
        selector = policy["spec"]["podSelector"]
        servers = selector.get("matchLabels", {}).get("app.kubernetes.io/name")
        servers = [servers] if servers else selector["matchExpressions"][0]["values"]
        for rule in policy["spec"]["ingress"]:
            clients = set()
            for peer in rule["from"]:
                if "matchExpressions" in peer.get("podSelector", {}):
                    clients |= set(peer["podSelector"]["matchExpressions"][0]["values"])
                else:
                    clients.add(peer_name(peer))
            for server in servers:
                found.setdefault(server, set()).update((c, p["port"]) for c in clients for p in rule["ports"])
    return found


def services(case):
    """{service: {port: container port}}."""
    return {d["metadata"]["name"]: {p["port"]: p.get("targetPort", p["port"]) for p in d["spec"]["ports"]} for d in of_kind(case, "Service")}


def referenced(case, workload):
    """The (service, container port) that a pod names in its environment, arguments and commands: host:port, a URL without a port
    (80), nc <host> <port>; a variable *_HOST with a service as its value names its first port."""
    known = services(case)
    spec = pod_spec(workload)
    found = set()
    for container in spec["containers"] + spec.get("initContainers", []):
        texts = [e.get("value") or "" for e in container.get("env", [])] + container.get("args", []) + container.get("command", [])
        for text in texts:
            for host, port in re.findall(r"(?<![\w.-])([a-z][a-z-]*)(?::| )(\d{2,5})\b", text):
                if host in known and int(port) in known[host]:
                    found.add((host, known[host][int(port)]))
            for host in re.findall(r"https?://([a-z][a-z-]*)(?=[/\"'\s]|$)", text):
                if host in known:
                    found.add((host, known[host][80]))
        for item in container.get("env", []):
            if item["name"].endswith("_HOST") and item.get("value") in known:
                found.add((item["value"], next(iter(known[item["value"]].values()))))
    return found


class NetworkPoliciesTest(unittest.TestCase):
    def test_every_pod_is_denied_everything_but_dns(self):
        for case in CASES:
            spec = policies(case)["default-deny"]["spec"]
            self.assertEqual({}, spec["podSelector"], case)
            self.assertEqual(["Ingress", "Egress"], spec["policyTypes"], case)
            self.assertNotIn("ingress", spec, case)
            (rule,) = spec["egress"]
            self.assertEqual({53}, {p["port"] for p in rule["ports"]}, case)
            self.assertEqual([{"namespaceSelector": {"matchLabels": {"kubernetes.io/metadata.name": "kube-system"}},
                               "podSelector": {"matchLabels": {"k8s-app": "kube-dns"}}}], rule["to"], case)

    def test_every_service_a_pod_names_is_a_flow_of_the_table(self):
        for case in CASES:
            out = egress(case)
            into = ingress(case)
            for workload in of_kind(case, *WORKLOADS):
                pod = logical(workload)
                for server, port in referenced(case, workload):
                    if server == pod:
                        continue
                    self.assertIn((server, port), out.get(pod, set()), f"{case}: {pod} has no egress to {server}:{port}")
                    self.assertIn((pod, port), into.get(server, set()), f"{case}: {server} takes no {pod} on {port}")

    def test_every_flow_is_a_port_of_a_pod_of_the_chart_or_of_a_script(self):
        names = set(by_logical("ci", *WORKLOADS)) | SCRIPT_PODS
        ports = {}
        for workload in of_kind("ci", *WORKLOADS):
            spec = pod_spec(workload)
            ports.setdefault(logical(workload), set()).update(
                p["containerPort"] for c in spec["containers"] + spec.get("initContainers", []) for p in c.get("ports", []))
        for client, flows in egress("ci").items():
            self.assertIn(client, names, client)
            for server, port in flows:
                if server in ("internet", "kube-api", *PEERS):
                    continue
                self.assertIn(port, ports[server], f"{client} -> {server}:{port}")

    def test_the_public_entry_is_the_switch_of_make_close(self):
        for case in CASES:
            policy = policies(case)["public-entry"]
            selector = policy["spec"]["podSelector"]
            self.assertEqual(selector, json.loads(policy["metadata"]["annotations"]["shop/open-selector"]), case)
            self.assertEqual(set(PUBLIC), set(selector["matchExpressions"][0]["values"]), case)
            (rule,) = policy["spec"]["ingress"]
            self.assertEqual(["traefik"], [peer_name(p) for p in rule["from"]], case)
            # The named port resolves on each pod to its own public port, never to the port of another server.
            self.assertEqual([{"port": "http", "protocol": "TCP"}], rule["ports"], case)
            for workload in of_kind(case, *WORKLOADS):
                if logical(workload) in PUBLIC:
                    named = {p["containerPort"] for c in pod_spec(workload)["containers"] for p in c.get("ports", []) if p.get("name") == "http"}
                    self.assertEqual({PUBLIC[logical(workload)]}, named, f"{case} {logical(workload)}")
            # Without public-entry Traefik reaches none of the public ports (make close then answers 502).
            for server, port in PUBLIC.items():
                self.assertNotIn(("traefik", port), ingress_without_public(case).get(server, set()), f"{case} {server}")

    def test_only_traefik_and_alloy_come_from_outside_the_namespace(self):
        for case in CASES:
            for name, policy in policies(case).items():
                for rule in policy["spec"].get("ingress", []):
                    self.assertTrue(rule.get("from"), f"{case} {name}: a rule without from admits any source")
                    for peer in rule["from"]:
                        self.assertNotIn("ipBlock", peer, f"{case} {name}")
                        if "namespaceSelector" in peer:
                            self.assertIn(peer_name(peer), PEERS, f"{case} {name}")
                            self.assertIn("podSelector", peer, f"{case} {name}: a whole namespace")

    def test_the_internet_excludes_the_private_ranges_and_the_kube_api_is_only_for_kubectl(self):
        for case in CASES:
            api = set(by_logical(case, *WORKLOADS)) & set(api_pods(case))
            for name, policy in policies(case).items():
                for rule in policy["spec"].get("egress", []):
                    for peer in rule["to"]:
                        if "ipBlock" in peer and peer["ipBlock"].get("except"):
                            self.assertEqual("0.0.0.0/0", peer["ipBlock"]["cidr"], name)
                            self.assertEqual(PRIVATE, set(peer["ipBlock"]["except"]), name)
            flows = egress(case)
            leaving = {c: {p for s, p in f if s == "internet"} for c, f in flows.items()}
            leaving = {c: p for c, p in leaving.items() if p}
            for client, ports in leaving.items():
                self.assertLessEqual(ports, {443, 587} if client in api | {"perf-measure-w13"} else INTERNET.get(client, set()), f"{case} {client}")
            kube = {c for c, f in flows.items() if any(s == "kube-api" for s, _ in f)}
            self.assertEqual(KUBE_API & set(by_logical(case, *WORKLOADS)), kube, case)


def ingress_without_public(case):
    found = {}
    for name, policy in policies(case).items():
        if name.endswith("-ingress"):
            server = policy["spec"]["podSelector"]["matchLabels"]["app.kubernetes.io/name"]
            for rule in policy["spec"]["ingress"]:
                for peer in rule["from"]:
                    if "namespaceSelector" in peer:
                        found.setdefault(server, set()).update((peer_name(peer), p["port"]) for p in rule["ports"])
    return found


def api_pods(case):
    found = set()
    for workload in of_kind(case, *WORKLOADS):
        spec = pod_spec(workload)
        for container in spec["containers"]:
            if container["image"].split("@")[0].rsplit(":", 1)[0].endswith(("/api", "/profiler")):
                found.add(logical(workload))
    return found


if __name__ == "__main__":
    unittest.main()
