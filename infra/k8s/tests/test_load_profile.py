"""The profile `load` (environments/load/values.yaml) of the load measurement (docs/features/hardening/spec.md, D15): the
profile `ci` (a cluster without an IP policy, local images) with the resources of the pods of `prod` and the header of
the client address, which the pods trust without the allow list because the measurement says so (D3).

The case `load` is `ci` rendered with environments/load/values.yaml on top (scripts/render.sh, the same arguments as
scripts/load.sh)."""

import unittest

from support import WORKLOADS, containers, env_of, images, logical, name, of_kind, pod_spec

HEADER = "CF-Connecting-IP"
IPALLOWLIST = "shop-ipallowlist@kubernetescrd"
def resources(case):
    """The resources of every container of every workload, by `<workload>/<container>` (init containers included)."""
    found = {}
    for doc in of_kind(case, *WORKLOADS):
        spec = pod_spec(doc)
        for container in spec.get("initContainers", []) + spec["containers"]:
            found[f"{logical(doc)}/{container['name']}"] = container.get("resources")
    return found


def java_options(case):
    """The heap settings of the two JVM services: they size the pods like the resources do."""
    found = {}
    for doc in of_kind(case, "Deployment", "StatefulSet"):
        if logical(doc) in ("elasticsearch", "keycloak"):
            env = env_of(containers(doc)[0])
            found[logical(doc)] = {key: value for key, value in env.items() if "JAVA" in key or "OPTS" in key}
    return found


class LoadProfileTest(unittest.TestCase):
    def test_every_pod_has_the_resources_it_has_in_prod(self):
        # The CronJob demo-data is in both profiles, sized differently: for the measurement (test_the_generator_has_resources_of_its_own) and for the server (prod).
        # api-profiler is rendered only with the digest of the profiler, which the load profile is not given; demo-traffic only on
        # the server (its orders would distort a measurement).
        load = resources("load")
        prod = {key: value for key, value in resources("prod").items() if not key.startswith(("api-profiler/", "demo-traffic/"))}
        generator = {key: load.pop(key) for key in [key for key in load if key.startswith("demo-data/")]}
        self.assertEqual({"demo-data/demo-data", "demo-data/network-ready"}, set(generator))
        self.assertEqual({"demo-data/demo-data", "demo-data/network-ready"}, {key for key in prod if key.startswith("demo-data/")})
        prod.pop("demo-data/demo-data")
        self.assertEqual(prod.pop("demo-data/network-ready"), generator["demo-data/network-ready"])
        self.assertEqual(set(prod), set(load))
        for key in prod:
            self.assertEqual(prod[key], load[key], key)

    def test_the_api_and_the_store_trust_the_header_of_the_client_address_and_nothing_else_does(self):
        found = {}
        for doc in of_kind("load", *WORKLOADS):
            for container in pod_spec(doc)["containers"]:
                value = env_of(container).get("CLIENT_IP_HEADER")
                if value is not None:
                    found[f"{logical(doc)}/{container['name']}"] = value
        self.assertEqual({"api/api": HEADER, "store/store": HEADER, "store-checkout/store-checkout": HEADER}, found)

if __name__ == "__main__":
    unittest.main()
