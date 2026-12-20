"""PERF: the limit of the old space of V8 (`store.maxOldSpaceMiB`, NODE_OPTIONS) is set on `store` only, not on `store-checkout`."""

import unittest

from support import containers, env_of, logical, of_kind


def node_options(case, workload):
    deployment = next(d for d in of_kind(case, "Deployment") if logical(d) == workload)
    return env_of(containers(deployment)[0]).get("NODE_OPTIONS")


class StoreNodeHeapTest(unittest.TestCase):
    def test_store_has_the_limit_of_the_old_space_above_its_memory_limit(self):
        for case in ("prod", "ci"):
            self.assertEqual("--max-old-space-size=2048", node_options(case, "store"), case)

    def test_store_checkout_keeps_the_default_of_v8(self):
        """512 MiB of the container leave no room for a heap that grows as on a machine without a limit."""
        for case in ("prod", "ci"):
            self.assertIsNone(node_options(case, "store-checkout"), case)


if __name__ == "__main__":
    unittest.main()
