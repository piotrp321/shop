"""The disk limit of the store (docs/features/small-fixes/spec.md, D4): the writable layer of the container counts to
its `ephemeral-storage`, and the limit guards the disk of the node (the ISR cache stays in memory). prod (and its copy
load) request 256Mi and limit 2Gi; the chart defaults and the profile ci have no entry (helm merges maps, so an entry in
the defaults would reach ci and the throwaway clusters)."""

import unittest

from support import by_logical, containers

FIELDS = {"requests": "256Mi", "limits": "2Gi"}


# The second Deployment of the store image (docs/features/overload-protection/spec.md, R6) has the same writable layer.
STORE_DEPLOYMENTS = ("store", "store-checkout")


def store_resources(case, deployment="store"):
    (container,) = [c for c in containers(by_logical(case, "Deployment")[deployment]) if c["name"] == deployment]
    return container["resources"]


class StoreEphemeralStorageTest(unittest.TestCase):
    def test_prod_and_load_request_256mi_and_limit_2gi(self):
        for case in ("prod", "load"):
            for deployment in STORE_DEPLOYMENTS:
                resources = store_resources(case, deployment)
                for field, value in FIELDS.items():
                    self.assertEqual(value, resources[field].get("ephemeral-storage"), f"{case} {deployment} {field}")

    def test_ci_and_therefore_the_chart_defaults_have_no_ephemeral_storage(self):
        for deployment in STORE_DEPLOYMENTS:
            resources = store_resources("ci", deployment)
            for field in FIELDS:
                self.assertNotIn("ephemeral-storage", resources.get(field, {}), f"ci {deployment} {field}")


if __name__ == "__main__":
    unittest.main()
