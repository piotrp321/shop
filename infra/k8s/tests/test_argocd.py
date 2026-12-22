"""The Argo CD manifests of argocd/ (spec: D4, D5, "Serwer, bootstrap i wdrożenie przez Claude Code"; DEPLOY-OPS, O5): the root creates
the five applications; the shop has one source, the branch deploy-images, with the profile and the images file; the CRDs of
Prometheus, the sealed secrets and their controller come in the waves before the shop, the monitoring (Alloy) after it; everything
is pinned (the charts of others by version) or tracks one revision (what is in git)."""

import re
import unittest

from support import REPO, docs

REPO_URL = "https://github.com/piotrp321/shop.git"
BRANCH = "deploy-images"
WAVE = "argocd.argoproj.io/sync-wave"


def named(case):
    return {d["metadata"]["name"]: d for d in docs(case)}


root = named("argocd-root")["root"]
apps = named("argocd-apps")
install = named("argocd-install")


class Root(unittest.TestCase):
    def test_it_tracks_the_apps_directory_of_the_deploy_images_branch(self):
        source = root["spec"]["source"]
        self.assertEqual((REPO_URL, BRANCH, "infra/k8s/argocd/apps"), (source["repoURL"], source["targetRevision"], source["path"]))
        self.assertEqual("argocd", root["spec"]["destination"]["namespace"])
        self.assertTrue((REPO / source["path"]).is_dir())

    def test_the_directory_it_reads_has_only_the_shop_its_secrets_and_the_platform_applications(self):
        self.assertEqual({"shop", "secrets", "sealed-secrets", "prometheus-crds", "monitoring"}, set(apps))
        for application in apps.values():
            self.assertEqual("Application", application["kind"])
            self.assertEqual("argocd", application["metadata"]["namespace"])
        files = sorted(p.name for p in (REPO / "infra/k8s/argocd/apps").iterdir())
        self.assertEqual(["monitoring.yaml", "prometheus-crds.yaml", "sealed-secrets.yaml", "secrets.yaml", "shop.yaml"], files)

    def test_it_synchronizes_by_itself_and_prunes_without_self_heal(self):
        # No selfHeal in root and shop: a change made on the cluster (kubectl scale, sync turned off for a rollback) stays until
        # the next sync from git.
        self.assertEqual({"prune": True}, root["spec"]["syncPolicy"]["automated"])

    def test_no_application_deletes_its_resources_with_itself(self):
        for application in (root, *apps.values()):
            self.assertEqual([], application["metadata"].get("finalizers", []), application["metadata"]["name"])


class Shop(unittest.TestCase):
    shop = apps["shop"]

    def test_one_source_the_chart_of_the_deploy_images_branch(self):
        spec = self.shop["spec"]
        self.assertNotIn("sources", spec)
        source = spec["source"]
        self.assertEqual((REPO_URL, BRANCH, "infra/k8s/charts/shop"), (source["repoURL"], source["targetRevision"], source["path"]))
        self.assertEqual("shop", spec["destination"]["namespace"])
        self.assertEqual("shop", source["helm"]["releaseName"])

    def test_the_only_exceptions_of_the_sync_are_the_switches_of_make_close_and_make_demo_traffic(self):
        # scripts/shop-closed.sh switches the podSelector of public-entry (docs/features/cluster-isolation/spec.md) and
        # scripts/demo-traffic.sh the suspension of the CronJob demo-traffic (docs/features/demo-traffic/spec.md, W8); a sync must keep both.
        self.assertEqual([{"group": "networking.k8s.io", "kind": "NetworkPolicy", "name": "public-entry", "jsonPointers": ["/spec/podSelector"]},
                          {"group": "batch", "kind": "CronJob", "name": "demo-traffic", "jsonPointers": ["/spec/suspend"]}],
                         self.shop["spec"]["ignoreDifferences"])
        self.assertIn("RespectIgnoreDifferences=true", self.shop["spec"]["syncPolicy"]["syncOptions"])

    def test_the_values_are_the_profile_and_the_images_file_in_this_order_and_nothing_else(self):
        helm = self.shop["spec"]["source"]["helm"]
        self.assertEqual(["../../environments/prod/values.yaml", "../../environments/prod/values-images.yaml"], helm["valueFiles"])
        self.assertNotIn("ignoreMissingValueFiles", helm)
        self.assertEqual({"releaseName", "valueFiles"}, set(helm), "parameters or inline values would override the files")
        text = str(self.shop)
        self.assertNotIn("ARGOCD_APP_REVISION", text)

    def test_the_value_files_resolve_inside_the_repository(self):
        chart = REPO / "infra/k8s/charts/shop"
        profile = (chart / "../../environments/prod/values.yaml").resolve()
        self.assertTrue(profile.is_file())
        self.assertTrue(str(profile).startswith(str(REPO.resolve())))
        # The images file exists only on the branch deploy-images (CI adds it to the snapshot).
        self.assertFalse((chart / "../../environments/prod/values-images.yaml").exists())

    def test_creating_the_namespace_and_synchronizing_by_itself(self):
        policy = self.shop["spec"]["syncPolicy"]
        self.assertEqual({"prune": True}, policy["automated"])
        self.assertIn("CreateNamespace=true", policy["syncOptions"])


class Secrets(unittest.TestCase):
    def test_the_sealed_secrets_of_prod_in_the_namespace_shop(self):
        secrets = apps["secrets"]["spec"]
        source = secrets["source"]
        self.assertEqual((REPO_URL, BRANCH, "infra/k8s/environments/prod/secrets"), (source["repoURL"], source["targetRevision"], source["path"]))
        self.assertTrue((REPO / source["path"]).is_dir())
        self.assertEqual("shop", secrets["destination"]["namespace"])
        self.assertIn("SkipDryRunOnMissingResource=true", secrets["syncPolicy"]["syncOptions"])

    def test_the_controller_is_a_published_chart_pinned_by_version(self):
        source = apps["sealed-secrets"]["spec"]["source"]
        self.assertEqual("sealed-secrets", source["chart"])
        self.assertTrue(source["repoURL"].startswith("https://"))
        self.assertRegex(source["targetRevision"], r"^\d+\.\d+\.\d+$")
        # kubeseal and the key of the backup assume this name in kube-system.
        self.assertEqual("sealed-secrets-controller", source["helm"]["valuesObject"]["fullnameOverride"])
        self.assertEqual("kube-system", apps["sealed-secrets"]["spec"]["destination"]["namespace"])

    def test_the_key_of_the_controller_is_not_rotated(self):
        # A rotating key (every 30 days by default) makes the certificate in the repository and the byte comparison with the
        # controller's wrong, and an old backup incomplete.
        self.assertEqual("0", apps["sealed-secrets"]["spec"]["source"]["helm"]["valuesObject"]["keyrenewperiod"])


class Observability(unittest.TestCase):
    """DEPLOY-OPS, O5: the CRDs of Prometheus in the first wave, Alloy (the chart k8s-monitoring) in the last."""

    crds = apps["prometheus-crds"]
    monitoring = apps["monitoring"]

    def test_the_crds_are_a_published_chart_pinned_by_version_and_applied_on_the_server_side(self):
        source = self.crds["spec"]["source"]
        self.assertEqual("prometheus-operator-crds", source["chart"])
        self.assertTrue(source["repoURL"].startswith("https://"))
        self.assertRegex(source["targetRevision"], r"^\d+\.\d+\.\d+$")
        # The CRDs are larger than the annotation of a client-side apply can hold.
        self.assertIn("ServerSideApply=true", self.crds["spec"]["syncPolicy"]["syncOptions"])
        self.assertEqual("-3", self.crds["metadata"]["annotations"][WAVE])

    def test_alloy_is_the_chart_k8s_monitoring_4_pinned_in_the_last_wave_after_the_shop(self):
        source = self.monitoring["spec"]["source"]
        self.assertEqual("k8s-monitoring", source["chart"])
        self.assertTrue(source["repoURL"].startswith("https://"))
        self.assertRegex(source["targetRevision"], r"^4\.\d+\.\d+$")
        self.assertEqual("monitoring", self.monitoring["spec"]["destination"]["namespace"])
        self.assertEqual("monitoring", source["helm"]["releaseName"])
        self.assertGreater(int(self.monitoring["metadata"]["annotations"][WAVE]), int(apps["shop"]["metadata"]["annotations"][WAVE]))
        self.assertEqual("1", self.monitoring["metadata"]["annotations"][WAVE])

    def test_the_namespace_is_created_and_the_resource_of_a_crd_of_the_same_sync_is_not_a_dry_run_error(self):
        options = self.monitoring["spec"]["syncPolicy"]["syncOptions"]
        self.assertIn("CreateNamespace=true", options)
        self.assertIn("SkipDryRunOnMissingResource=true", options)
        self.assertEqual({"prune": True, "selfHeal": True}, self.monitoring["spec"]["syncPolicy"]["automated"])

    def test_the_values_are_in_the_manifest_not_in_the_chart_of_the_shop(self):
        values = self.monitoring["spec"]["source"]["helm"]["valuesObject"]
        self.assertEqual({"grafana-metrics": "prometheus", "grafana-logs": "loki", "grafana-alerting": "prometheus"},
                         {n: d["type"] for n, d in values["destinations"].items()})
        # The metrics are pushed; the rules go to the import API of the Grafana of the stack (test_monitoring.AlertRules).
        metrics = values["destinations"]["grafana-metrics"]
        self.assertFalse(metrics.get("rules", {}).get("enabled"))
        self.assertTrue(metrics["url"].endswith("/api/prom/push"))
        self.assertTrue(values["destinations"]["grafana-alerting"]["rules"]["address"].endswith(".grafana.net/api/convert"))
        text = (REPO / "infra/k8s/environments/prod/values.yaml").read_text()
        self.assertNotIn("grafana", text.lower())


class AllApplications(unittest.TestCase):
    def test_everything_from_git_tracks_the_same_branch_of_the_same_repository(self):
        sources = [a["spec"]["source"] for a in (root, *apps.values())]
        git = [s for s in sources if "chart" not in s]
        self.assertEqual(3, len(git))
        self.assertEqual({(REPO_URL, BRANCH)}, {(s["repoURL"], s["targetRevision"]) for s in git})
        # The published charts (of others) are pinned by their version: Argo CD takes them from their repositories, so they
        # are not on the branch, and nothing of them floats.
        published = {a["metadata"]["name"]: a["spec"]["source"] for a in apps.values() if "chart" in a["spec"]["source"]}
        self.assertEqual({"sealed-secrets", "prometheus-crds", "monitoring"}, set(published))
        for source in published.values():
            self.assertRegex(source["targetRevision"], r"^\d+\.\d+\.\d+$")

    def test_nothing_floats(self):
        for application in (root, *apps.values()):
            source = application["spec"]["source"]
            self.assertNotIn(source["targetRevision"], ("HEAD", "main", "master", "latest", "*", ""), application["metadata"]["name"])


class Install(unittest.TestCase):
    def test_argocd_is_a_pinned_published_chart_installed_by_the_helm_controller_of_k3s(self):
        chart = install["argocd"]
        self.assertEqual("HelmChart", chart["kind"])
        self.assertEqual("kube-system", chart["metadata"]["namespace"])
        spec = chart["spec"]
        self.assertEqual("argo-cd", spec["chart"])
        self.assertRegex(spec["version"], r"^\d+\.\d+\.\d+$")
        self.assertEqual("argocd", spec["targetNamespace"])
        self.assertTrue(spec["createNamespace"])
        self.assertTrue(spec["repo"].startswith("https://"))

    def test_the_root_waits_for_the_health_of_the_applications_of_the_waves(self):
        values = install["argocd"]["spec"]["valuesContent"]
        self.assertIn("resource.customizations.health.argoproj.io_Application: |", values)
        self.assertIn("hs.status = obj.status.health.status", values)
        self.assertIn('hs.status = "Progressing"', values)

    def test_a_claim_that_waits_for_its_first_pod_does_not_hold_back_a_wave(self):
        """Argo CD takes a Pending claim for a resource that is still progressing and waits for it in its wave: api-profiler-profiles
        of the shop (local-path, WaitForFirstConsumer) stays Pending until api-profiler has a pod, so the sync of the shop would never end. The
        health check of claims takes Pending for healthy only with the annotation of the chart; Bound is healthy, Lost degraded."""
        values = install["argocd"]["spec"]["valuesContent"]
        self.assertIn("resource.customizations.health.PersistentVolumeClaim: |", values)
        script = values.split("resource.customizations.health.PersistentVolumeClaim: |", 1)[1]
        script = script.split("resource.customizations.", 1)[0]
        self.assertIn('obj.status.phase == "Bound"', script)
        self.assertIn('obj.status.phase == "Lost"', script)
        self.assertIn('hs.status = "Degraded"', script)
        self.assertIn('["shop/bound-by-first-pod"] == "true"', script)
        self.assertIn('obj.status.phase == "Pending"', script)
        self.assertEqual(1, script.count('hs.status = "Progressing"'))

    def cronjob_health(self):
        values = install["argocd"]["spec"]["valuesContent"]
        self.assertIn("resource.customizations.health.batch_CronJob: |", values)
        return values.split("resource.customizations.health.batch_CronJob: |", 1)[1].split("resource.customizations.", 1)[0]

    def test_a_failed_run_of_a_scheduled_cronjob_of_the_shop_does_not_hold_back_the_sync(self):
        """The built-in check takes a CronJob whose last Job failed for degraded: the shop was Degraded and the sync stopped before
        waves 2 and 3. Only the CronJobs whose failed run an alert reports (OrderExpiryFailed for order-expiry, CronJobFailed for
        the others) are always healthy, and only in the shop."""
        script = self.cronjob_health()
        independent = set(re.findall(r'\["([a-z-]+)"\] = true', script))
        alerts = (REPO / "infra/k8s/charts/shop/templates/00-alerts.yaml").read_text()
        alerted = re.search(r'- alert: CronJobFailed\n\s+expr: \|-\n\s+\{\{- range \$i, \$cronjob := list ([^}]+?) \}\}', alerts)
        self.assertIsNotNone(alerted, "the list of the alert CronJobFailed")
        self.assertIn('cronjob" "order-expiry"', alerts.split("- alert: OrderExpiryFailed", 1)[1].split("- alert:", 1)[0])
        self.assertEqual(set(re.findall(r'"([a-z-]+)"', alerted.group(1))) | {"order-expiry"}, independent)
        self.assertIn('obj.metadata.namespace == "shop" and independent[obj.metadata.name]', script)

    def test_every_other_cronjob_keeps_the_built_in_check(self):
        """The CronJobs of other applications: a failed last run with no Job running is degraded (Argo CD v3.6.1)."""
        script = self.cronjob_health()
        self.assertIn('hs.status = "Degraded"', script)
        self.assertIn("obj.status.lastSuccessfulTime < obj.status.lastScheduleTime", script)
        self.assertIn("not active", script)
        self.assertIn('obj.spec.suspend == true', script)


if __name__ == "__main__":
    unittest.main()
