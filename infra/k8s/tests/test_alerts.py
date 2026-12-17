"""The alert rules in the render (docs/features/deploy-ops/spec.md, O6): one PrometheusRule with the alerts of real failures where `alerts.enabled`,
and the rule WorkloadNotReady that looks for every Deployment and StatefulSet that the chart renders. What the expressions do is
tested by promtool on the rules of this render (tests/alerts/alerts.test.yml, step alerts of scripts/check.sh)."""

import re
import unittest

from support import REPO, by_logical, docs, logical, name, of_kind

ALERTS = ["OrderExpiryFailed", "CronJobFailed", "MigrationJobFailed", "ReleaseJobFailed", "ApiErrorRate", "NodeDiskFull", "ClusterSilent", "WorkloadNotReady", "RedisMemoryHigh", "PostgresTransactionTooLong", "PostgresExporterDown"]


def rules(case="prod"):
    found = of_kind(case, "PrometheusRule")
    assert len(found) == 1, f"{case} has {len(found)} PrometheusRule objects"
    groups = found[0]["spec"]["groups"]
    return {rule["alert"]: rule for group in groups for rule in group["rules"]}


def workloads(case):
    return {(d["kind"], name(d)) for d in of_kind(case, "Deployment", "StatefulSet")}


def absent_of(expr):
    """The (kind, name) of every workload that an `absent(...)` of the expression looks for."""
    found = set()
    for metric, selector, kind in (("kube_deployment_spec_replicas", "deployment", "Deployment"), ("kube_statefulset_replicas", "statefulset", "StatefulSet")):
        for match in re.finditer(rf'absent\(\s*{metric}\{{([^}}]*)\}}\s*\)', expr):
            labels = dict(re.findall(r'(\w+)="([^"]*)"', match.group(1)))
            assert labels.get("namespace") == "shop", match.group(0)
            found.add((kind, labels[selector]))
    return found


class RenderTest(unittest.TestCase):
    def test_prod_has_one_prometheus_rule_with_the_alerts(self):
        found = of_kind("prod", "PrometheusRule")
        self.assertEqual(1, len(found))
        self.assertEqual("monitoring.coreos.com/v1", found[0]["apiVersion"])
        self.assertEqual("shop", found[0]["metadata"]["namespace"])
        self.assertCountEqual(ALERTS, rules().keys())

    def test_every_alert_has_a_severity_and_a_message_in_polish(self):
        for alert, rule in rules().items():
            self.assertIn(rule["labels"]["severity"], ("critical", "warning"), alert)
            for field in ("summary", "description"):
                self.assertRegex(rule["annotations"][field], r"[a-ząćęłńóśźż]{3}", f"{alert} {field}")

    def test_cluster_silent_fires_without_any_metric(self):
        self.assertRegex(rules()["ClusterSilent"]["expr"], r"absent\(\s*kube_node_info\s*\)")


class CronJobFailedTest(unittest.TestCase):
    def test_every_cronjob_that_runs_by_its_schedule_has_an_alert_of_a_failed_run(self):
        # The health of these CronJobs in Argo CD is always Healthy (test_argocd), so a failed run shows only in an alert: order-expiry has
        # its own, every other scheduled CronJob is in CronJobFailed. The suspended ones run only by hand.
        for case in ("prod", "prod-noinit"):
            scheduled = {cron for cron, doc in by_logical(case, "CronJob").items() if not doc["spec"].get("suspend", False)}
            covered = set(re.findall(r'owner_name="([^"]+)"', rules(case)["CronJobFailed"]["expr"]))
            self.assertEqual(scheduled - {"order-expiry"}, covered, case)
            self.assertIn('owner_name="order-expiry"', rules(case)["OrderExpiryFailed"]["expr"], case)


class ReleaseJobFailedTest(unittest.TestCase):
    def test_every_job_of_a_version_has_an_alert_of_its_failure(self):
        # migrate has MigrationJobFailed; every other Job of a version (label shop/job-kind: version) is in ReleaseJobFailed.
        for case in ("prod", "prod-noinit"):
            versions = {logical(d) for d in of_kind(case, "Job") if d["metadata"]["labels"].get("shop/job-kind") == "version"}
            covered = set(re.search(r'job_name=~"\(([^)]+)\)-\.\*"', rules(case)["ReleaseJobFailed"]["expr"]).group(1).split("|"))
            self.assertIn("purge-caches", versions, case)
            self.assertEqual({"garage-init", "keycloak-config", "initialize", "purge-caches"} - covered, set(), case)
            self.assertEqual(versions - {"migrate"}, covered & versions, case)
            self.assertNotIn("migrate", covered, case)


class WorkloadNotReadyTest(unittest.TestCase):
    def test_it_has_an_absent_for_every_deployment_and_statefulset_of_the_render(self):
        for case in ("prod", "prod-noinit"):
            expected = workloads(case)
            self.assertGreater(len(expected), 10, case)
            self.assertIn(("StatefulSet", "redis"), expected, case)
            self.assertEqual(expected, absent_of(rules(case)["WorkloadNotReady"]["expr"]), case)

    def test_the_absence_counts_only_while_the_cluster_reports(self):
        # The silence of the whole cluster is ClusterSilent's: the absent of a workload is joined with kube_node_info.
        self.assertRegex(rules()["WorkloadNotReady"]["expr"], r"and on\(\)\s+kube_node_info")


class ScenariosTest(unittest.TestCase):
    def test_every_alert_has_a_scenario_in_which_it_fires_and_one_in_which_it_does_not(self):
        text = (REPO / "infra/k8s/tests/alerts/alerts.test.yml").read_text()
        for alert in ALERTS:
            sections = re.findall(rf"alertname: {alert}\n\s+exp_alerts:( \[\])?", text)
            self.assertIn("", sections, f"{alert} has no scenario in which it fires")
            self.assertIn(" []", sections, f"{alert} has no scenario in which it stays silent")


if __name__ == "__main__":
    unittest.main()
