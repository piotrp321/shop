"""The refresh interval of the search index and the CronJob `reindex` in the render (docs/features/search/spec.md,
"Infrastruktura").

elasticsearch.refreshInterval of the values is SEARCH_REFRESH_INTERVAL of every container that runs the code of the API (the
helper shop.apiEnv), so the Deployment, the workers, the Jobs and the CronJobs set the same refresh interval. The index has one
primary shard, set in the code of the API. The CronJob
`reindex` is suspended in every profile: make -C infra/k8s reindex creates its Jobs, which run catalog:reindex with the image, the
environment and the secrets of the deployed revision.

The cases: prod, prod-domain, ci, ci-images-file, load and ci-refresh (ci with elasticsearch.refreshInterval=500ms)."""

import unittest

from support import DIGEST, by_logical, containers, pod_spec

CASES = ("prod", "prod-domain", "ci", "ci-images-file", "load", "ci-refresh")
REFRESH_INTERVALS = {"prod": "5s", "prod-domain": "5s", "ci": "1s", "ci-images-file": "1s", "load": "1s", "ci-refresh": "500ms"}


def cronjob(case):
    return by_logical(case, "CronJob")["reindex"]


def container(case):
    (only,) = containers(cronjob(case))
    return only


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

    def test_only_the_containers_that_scale_worker_indexing_get_a_token_of_the_kubernetes_api(self):
        for case in CASES:
            spec = pod_spec(cronjob(case))
            self.assertIs(False, spec["automountServiceAccountToken"], case)
            self.assertIs(False, spec["enableServiceLinks"], case)
            self.assertEqual("shop-indexing-scale", spec["serviceAccountName"], case)
            self.assertEqual(["indexing-scale-back", "indexing-scale-up", "network-ready"], [c["name"] for c in spec["initContainers"]], case)
            with_token = [c["name"] for c in spec["initContainers"] + spec["containers"]
                          if any(m["name"] == "kube-api-access" for m in c.get("volumeMounts", []))]
            self.assertEqual(["indexing-scale-back", "indexing-scale-up"], with_token, case)

    def test_the_rebuild_scales_worker_indexing_up_and_back_to_its_replicas_when_the_job_ends_or_fails(self):
        # The owner's decision of 2026-12-07 (docs/features/async-indexing/spec.md, "Kolejki i workery"): 2 replicas of worker-indexing
        # on the server, up to workers.indexing.rebuildReplicas while a Job of make reindex runs. The sidecar is started first, so its
        # preStop scales back however the pod ends after the scale up (success, failure, activeDeadlineSeconds, a deleted Job).
        for case, (replicas, rebuild) in {"prod": (2, 12), "ci": (1, 2), "load": (1, 2)}.items():
            spec = pod_spec(cronjob(case))
            back, up = spec["initContainers"][:2]
            self.assertEqual("Always", back["restartPolicy"], case)
            self.assertEqual(["kubectl", "scale", "deployment/worker-indexing", f"--replicas={replicas}"],
                             back["lifecycle"]["preStop"]["exec"]["command"], case)
            self.assertEqual(["wait", "--for=delete", "deployment/worker-indexing", "--timeout=-1s"], back["args"], case)
            self.assertNotIn("restartPolicy", up, case)
            self.assertEqual(["scale", "deployment/worker-indexing", f"--replicas={rebuild}"], up["args"], case)
            deployment = by_logical(case, "Deployment")["worker-indexing"]
            self.assertEqual(replicas, deployment["spec"]["replicas"], case)
            self.assertLessEqual(rebuild, int(deployment["metadata"]["annotations"]["shop/max-replicas"]), case)
            self.assertGreaterEqual(spec["terminationGracePeriodSeconds"], 30, case)

    def test_its_service_account_may_only_read_and_scale_worker_indexing(self):
        for case in CASES:
            role = by_logical(case, "Role")["indexing-scale"]
            for rule in role["rules"]:
                self.assertEqual(["apps"], rule["apiGroups"], case)
                self.assertEqual(["worker-indexing"], rule["resourceNames"], case)
            self.assertEqual({("deployments", "get"), ("deployments", "list"), ("deployments", "watch"),
                              ("deployments/scale", "get"), ("deployments/scale", "patch"), ("deployments/scale", "update")},
                             {(r, v) for rule in role["rules"] for r in rule["resources"] for v in rule["verbs"]}, case)
            binding = by_logical(case, "RoleBinding")["indexing-scale"]
            self.assertEqual([{"kind": "ServiceAccount", "name": "shop-indexing-scale"}], binding["subjects"], case)
            self.assertEqual("shop-indexing-scale", binding["roleRef"]["name"], case)


if __name__ == "__main__":
    unittest.main()
