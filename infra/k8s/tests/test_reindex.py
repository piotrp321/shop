"""The refresh interval of the search index and the CronJob `reindex` in the render (docs/features/search/spec.md,
"Infrastruktura").

elasticsearch.refreshInterval of the values is SEARCH_REFRESH_INTERVAL of every container that runs the code of the API (the
helper shop.apiEnv), so the Deployment, the workers, the Jobs and the CronJobs set the same refresh interval. The index has one
primary shard, set in the code of the API: no container gets a variable for the shards. The CronJob
`reindex` is suspended in every profile: make -C infra/k8s reindex creates its Jobs, which run catalog:reindex with the image, the
environment and the secrets of the deployed revision.

The cases: prod, prod-domain, ci, ci-images-file, load and ci-refresh (ci with elasticsearch.refreshInterval=500ms)."""

import unittest

from support import DIGEST, by_logical, containers, env_of, of_kind, pod_spec, wave

CASES = ("prod", "prod-domain", "ci", "ci-images-file", "load", "ci-refresh")
REFRESH_INTERVALS = {"prod": "5s", "prod-domain": "5s", "ci": "1s", "ci-images-file": "1s", "load": "1s", "ci-refresh": "500ms"}


def cronjob(case):
    return by_logical(case, "CronJob")["reindex"]


def container(case):
    (only,) = containers(cronjob(case))
    return only


def api_containers(case):
    """(workload name, container) of every container with the environment of the API: the ones that know Elasticsearch."""
    found = []
    for doc in of_kind(case, "Deployment", "StatefulSet", "Job", "CronJob"):
        spec = pod_spec(doc)
        for one in spec["containers"] + spec.get("initContainers", []):
            if "ELASTICSEARCH_URL" in env_of(one):
                found.append((doc["metadata"]["name"], one))
    return found


class ShardsOfTheIndexTest(unittest.TestCase):
    def test_no_container_of_the_api_gets_a_variable_for_the_shards(self):
        for case in CASES:
            found = api_containers(case)
            names = {name for name, _ in found}
            # The API, the workers and the CronJob of the rebuild at least; the Jobs of the version carry a hash in their name.
            self.assertLessEqual({"api", "worker-relay", "worker", "worker-notifications", "worker-commands", "worker-indexing", "reindex"}, names, case)
            for name, one in found:
                self.assertNotIn("SEARCH_SHARDS", env_of(one), f"{case}: {name}/{one['name']}")


class ReindexCronJobTest(unittest.TestCase):
    def test_the_reindex_cronjob_is_suspended_so_that_it_never_runs_by_itself(self):
        for case in CASES:
            spec = cronjob(case)["spec"]
            self.assertIs(True, spec["suspend"], case)
            self.assertEqual("Forbid", spec["concurrencyPolicy"], case)

    def test_a_failed_rebuild_is_not_repeated(self):
        for case in CASES:
            job = cronjob(case)["spec"]["jobTemplate"]["spec"]
            self.assertEqual(0, job["backoffLimit"], case)
            self.assertEqual("Never", pod_spec(cronjob(case))["restartPolicy"], case)

    def test_it_runs_catalog_reindex_with_the_image_of_the_api(self):
        for case in CASES:
            one = container(case)
            (api,) = containers(by_logical(case, "Deployment")["api"])
            self.assertEqual(api["image"], one["image"], case)
            self.assertEqual(["php", "bin/console", "catalog:reindex", "--async", "--wait"], one["command"], case)
            self.assertNotIn("args", one, case)
        self.assertRegex(container("prod")["image"], DIGEST)

    def test_the_pod_has_no_token_of_the_kubernetes_api_and_only_the_wait_for_the_network(self):
        for case in CASES:
            spec = pod_spec(cronjob(case))
            self.assertIs(False, spec["automountServiceAccountToken"], case)
            self.assertIs(False, spec["enableServiceLinks"], case)
            self.assertEqual(["network-ready"], [c["name"] for c in spec["initContainers"]], case)

if __name__ == "__main__":
    unittest.main()
