import json
import pathlib
import re
import subprocess
import tempfile
import unittest

from support import DIGEST, DIGESTS, JOBS, REPO, REVISION, by_logical, containers, env_of, logical, of_kind, pod_spec, wave


def job_names(case):
    return {logical(d): d["metadata"]["name"] for d in of_kind(case, "Job")}


def command_line(workload):
    container = containers(workload)[0]
    return " ".join(container.get("command", []) + container.get("args", []))


class JobNamesTest(unittest.TestCase):
    """D11: version jobs are named <job>-<checksum of the revision and of the configuration of the job>."""

    def test_names_carry_a_checksum(self):
        names = job_names("prod")
        self.assertEqual(set(JOBS), set(names))
        for job, full in names.items():
            self.assertRegex(full, rf"^{re.escape(job)}-[0-9a-f]{{8,10}}$")

    def test_same_state_same_names(self):
        # Two renders of the same values: nothing in the names depends on the time or on chance.
        self.assertEqual(job_names("prod"), job_names("prod-again"))

    def test_a_new_revision_gives_new_jobs(self):
        old, new = job_names("prod"), job_names("prod-rev2")
        for job in JOBS:
            self.assertNotEqual(old[job], new[job], job)
        for job, full in job_names("ci").items():
            self.assertNotEqual(full, job_names("ci-rev2")[job], job)

    def test_unrelated_values_keep_the_names(self):
        self.assertEqual(job_names("prod"), job_names("prod-indexable"))

    def test_a_configuration_of_the_job_changes_its_name(self):
        old, new = job_names("prod"), job_names("prod-domain")
        self.assertNotEqual(old["keycloak-config"], new["keycloak-config"])
        self.assertNotEqual(old["migrate"], new["migrate"])
        self.assertEqual(old["garage-init"], new["garage-init"])

    def test_version_jobs_are_labelled_so_that_the_smoke_test_can_tell_them_from_cron_runs(self):
        for case in ("prod", "ci"):
            for job in of_kind(case, "Job"):
                self.assertEqual("version", job["metadata"]["labels"]["shop/job-kind"], logical(job))
            for cron in of_kind(case, "CronJob"):
                self.assertNotIn("shop/job-kind", cron["spec"]["jobTemplate"].get("metadata", {}).get("labels", {}))

    def test_no_ttl_so_that_the_finished_job_is_kept(self):
        for case in ("prod", "ci"):
            for job in of_kind(case, "Job"):
                self.assertNotIn("ttlSecondsAfterFinished", job["spec"], logical(job))


class JobCommandsTest(unittest.TestCase):
    def test_migrate_migrates_then_sets_up_the_index_then_cuts_the_sitemap(self):
        """The cut of the sitemap chunks (docs/features/admin-queries/spec.md, "Granice mapy strony") is published before the new
        version of the API starts, so the endpoint of the chunks has a version to read from its first request; it needs the table
        the migrations make. The Job is `sh -ec`: a failing cut fails the Job."""
        line = command_line(by_logical("prod", "Job")["migrate"])
        self.assertIn("doctrine:migrations:migrate --no-interaction", line)
        self.assertIn("catalog:search-index:setup", line)
        self.assertIn("bin/console catalog:sitemap:cut", line)
        self.assertLess(line.index("doctrine:migrations:migrate"), line.index("catalog:search-index:setup"))
        self.assertLess(line.index("catalog:search-index:setup"), line.index("catalog:sitemap:cut"))
        self.assertIn("-ec", containers(by_logical("prod", "Job")["migrate"])[0]["command"])

    def test_purge_caches(self):
        self.assertIn("storefront:cache:purge-all", command_line(by_logical("prod", "Job")["purge-caches"]))

    def test_backfill_runs_the_steps_after_the_rollout_with_a_deadline_of_its_own(self):
        """Migrations change the schema only; app:backfill fills the data once api and the three workers run the new version."""
        for case in ("prod", "ci"):
            jobs = by_logical(case, "Job")
            job = jobs["backfill"]
            self.assertEqual(["bin/console", "app:backfill"], containers(job)[0]["command"], case)
            self.assertNotIn("--force", command_line(job), case)
            self.assertEqual("prod", env_of(containers(job)[0])["APP_ENV"], case)
            for worker in ("worker", "worker-commands", "worker-indexing"):
                self.assertGreater(wave(job), wave(by_logical(case, "Deployment")[worker]), f"{case} {worker}")
            self.assertEqual(21600, job["spec"]["activeDeadlineSeconds"], case)
            self.assertEqual(1800, jobs["purge-caches"]["spec"]["activeDeadlineSeconds"], case)

    def test_initialize_runs_the_script_in_prod_mode(self):
        job = by_logical("prod", "Job")["initialize"]
        self.assertIn("initialize.sh", command_line(job))
        self.assertEqual("prod", env_of(containers(job)[0])["APP_ENV"])

    def test_garage_init_runs_the_script_of_compose_with_the_binary_of_the_garage_image(self):
        job = by_logical("prod", "Job")["garage-init"]
        spec = pod_spec(job)
        self.assertIn("init.sh", command_line(job))
        self.assertTrue(containers(job)[0]["image"].startswith("alpine:"))
        images = [v["image"]["reference"] for v in spec["volumes"] if "image" in v]
        self.assertEqual(1, len(images))
        self.assertRegex(images[0], r"^dxflrs/garage:v2\.4\.0" + DIGEST + "$")

    def test_jobs_are_not_retried_forever(self):
        for job in of_kind("prod", "Job"):
            self.assertIn("backoffLimit", job["spec"], logical(job))
            self.assertIn(job["spec"]["template"]["spec"]["restartPolicy"], ("Never", "OnFailure"))


class CronJobTest(unittest.TestCase):
    def test_cart_purge(self):
        for case in ("prod-backup", "ci"):
            crons = by_logical(case, "CronJob")
            # load (tests/test_load_cronjob.py), demo-data (tests/test_demo_data.py) and reindex (tests/test_reindex.py) are in every profile.
            expected = {"cart-purge-expired", "rate-limit-check", "queue-check", "order-expiry", "sitemap-cut", "backup", "backup-verify", "restore", "load",
                        "demo-data", "reindex"}
            self.assertEqual(expected, set(crons), case)
            cron = crons["cart-purge-expired"]
            self.assertEqual("0 * * * *", cron["spec"]["schedule"])
            self.assertEqual("Forbid", cron["spec"]["concurrencyPolicy"])
            self.assertEqual("Europe/Warsaw", cron["spec"]["timeZone"])
            self.assertIn("cart:purge-expired", command_line(cron))
            self.assertEqual(1, wave(cron))
            self.assertIn(f":{REVISION}", containers(cron)[0]["image"])
        self.assertTrue(containers(by_logical("prod", "CronJob")["cart-purge-expired"])[0]["image"].endswith(f":{REVISION}@{DIGESTS['api']}"))


class RateLimitCheckTest(unittest.TestCase):
    """L12, D16 (docs/features/abuse-limits/spec.md): the CronJob that checks the Redis of the rate limiters, whose success the alert
    RateLimitsOff counts."""

    CASES = ("prod", "prod-backup", "prod-nobackup", "prod-noinit", "ci", "load")

    def cron(self, case):
        return by_logical(case, "CronJob")["rate-limit-check"]

    def test_it_is_in_every_profile_and_runs_the_command_every_five_minutes(self):
        for case in self.CASES:
            cron = self.cron(case)
            self.assertEqual("*/5 * * * *", cron["spec"]["schedule"], case)
            self.assertIn("bin/console rate-limit:check", command_line(cron), case)
            self.assertEqual(1, wave(cron), case)

    def test_it_is_never_suspended_in_prod(self):
        for case in ("prod", "prod-backup", "prod-nobackup"):
            self.assertIn(self.cron(case)["spec"].get("suspend", False), (False,), case)

    def test_it_has_the_limits_of_a_check_that_is_not_retried(self):
        for case in self.CASES:
            spec = self.cron(case)["spec"]
            self.assertEqual("Forbid", spec["concurrencyPolicy"], case)
            self.assertEqual(240, spec["startingDeadlineSeconds"], case)
            self.assertEqual(1, spec["successfulJobsHistoryLimit"], case)
            self.assertEqual(3, spec["failedJobsHistoryLimit"], case)
            self.assertEqual(0, spec["jobTemplate"]["spec"]["backoffLimit"], case)
            self.assertEqual(60, spec["jobTemplate"]["spec"]["activeDeadlineSeconds"], case)
            self.assertEqual("Never", pod_spec(self.cron(case))["restartPolicy"], case)

    def test_it_runs_the_image_and_the_environment_of_the_api_with_the_resources_of_a_job(self):
        for case in self.CASES:
            # The other CronJob of the API image has the environment of shop.apiEnv, the Deployment adds its own variables to it.
            container, api = containers(self.cron(case))[0], containers(by_logical(case, "Deployment")["api"])[0]
            purge = containers(by_logical(case, "CronJob")["cart-purge-expired"])[0]
            self.assertEqual(api["image"], container["image"], case)
            self.assertEqual(purge["env"], container["env"], case)
            self.assertEqual(purge["envFrom"], container["envFrom"], case)
            # A check (resources.check), smaller than a Job that changes data (resources.job, cart-purge-expired).
            queue = containers(by_logical(case, "CronJob")["queue-check"])[0]
            self.assertEqual(queue["resources"], container["resources"], case)
            self.assertNotEqual(purge["resources"], container["resources"], case)
            self.assertEqual(env_of(container), {k: v for k, v in env_of(api).items() if k in env_of(container)}, case)
        # resources.check of prod (infra/k8s/environments/prod/values.yaml).
        self.assertEqual({"requests": {"cpu": "20m", "memory": "64Mi"}, "limits": {"memory": "256Mi"}}, containers(self.cron("prod"))[0]["resources"])
        self.assertTrue(containers(self.cron("prod"))[0]["image"].endswith(f":{REVISION}@{DIGESTS['api']}"))

    def test_the_schedule_is_a_value_of_the_chart(self):
        values = (REPO / "infra/k8s/charts/shop/values.yaml").read_text()
        self.assertRegex(values, r'(?m)^rateLimitCheck:\n(?:\s*#.*\n)*  schedule: "\*/5 \* \* \* \*"$')
        schema = json.loads((REPO / "infra/k8s/charts/shop/values.schema.json").read_text())
        self.assertIn("rateLimitCheck", schema["required"])
        self.assertEqual(["schedule"], schema["properties"]["rateLimitCheck"]["required"])
        template = (REPO / "infra/k8s/charts/shop/templates/rate-limit-check.yaml").read_text()
        self.assertIn(".Values.rateLimitCheck.schedule", template)
        self.assertNotIn("*/5", template, "the schedule is not typed into the template")


class SitemapCutCronJobTest(unittest.TestCase):
    """docs/features/admin-queries/spec.md, "Granice mapy strony": the CronJob that cuts the sitemap chunks every hour, so a version is
    at most an hour old while it runs (the Job of the deployment cuts first, the worker when a chunk overflows)."""

    CASES = ("prod", "prod-backup", "prod-nobackup", "prod-noinit", "ci", "load")

    def cron(self, case):
        return by_logical(case, "CronJob")["sitemap-cut"]

    def test_it_is_in_every_profile_hourly_with_the_schedule_of_the_values_and_never_suspended(self):
        for case in self.CASES:
            cron = self.cron(case)
            self.assertEqual("20 * * * *", cron["spec"]["schedule"], case)
            self.assertEqual("Europe/Warsaw", cron["spec"]["timeZone"], case)
            self.assertEqual(1, wave(cron), case)
            self.assertFalse(cron["spec"].get("suspend", False), case)
            self.assertEqual(["bin/console", "catalog:sitemap:cut"], containers(cron)[0]["command"], case)

    def test_runs_do_not_overlap_and_a_run_that_is_far_behind_is_ended(self):
        for case in self.CASES:
            spec = self.cron(case)["spec"]
            self.assertEqual("Forbid", spec["concurrencyPolicy"], case)
            self.assertEqual(1, spec["successfulJobsHistoryLimit"], case)
            self.assertEqual(3, spec["failedJobsHistoryLimit"], case)
            # The next run is an hour away and the command only reads and writes one row: no retry of the Job, the deadline is long
            # (10 s at 10 million products, minutes under load) but ends a run that hangs.
            self.assertEqual(0, spec["jobTemplate"]["spec"]["backoffLimit"], case)
            self.assertEqual(1800, spec["jobTemplate"]["spec"]["activeDeadlineSeconds"], case)
            self.assertEqual("Never", pod_spec(self.cron(case))["restartPolicy"], case)

    def test_it_runs_the_image_and_the_environment_of_the_api_with_the_resources_of_a_job(self):
        for case in self.CASES:
            api = containers(by_logical(case, "Deployment")["api"])[0]
            purge = containers(by_logical(case, "CronJob")["cart-purge-expired"])[0]
            container = containers(self.cron(case))[0]
            self.assertEqual(api["image"], container["image"], case)
            self.assertEqual(purge["env"], container["env"], case)
            self.assertEqual(purge["envFrom"], container["envFrom"], case)
            self.assertEqual(purge["resources"], container["resources"], case)
            self.assertEqual("sitemap-cut", container["name"], case)
        self.assertTrue(containers(self.cron("prod"))[0]["image"].endswith(f":{REVISION}@{DIGESTS['api']}"))

    def test_the_schedule_is_a_value_of_the_chart(self):
        values = (REPO / "infra/k8s/charts/shop/values.yaml").read_text()
        self.assertRegex(values, r'(?m)^sitemapCut:\n(?:\s*#.*\n)*  schedule: "20 \* \* \* \*"\n  timeZone: Europe/Warsaw$')
        schema = json.loads((REPO / "infra/k8s/charts/shop/values.schema.json").read_text())
        self.assertIn("sitemapCut", schema["required"])
        self.assertEqual(["schedule", "timeZone"], schema["properties"]["sitemapCut"]["required"])
        template = (REPO / "infra/k8s/charts/shop/templates/sitemap-cut.yaml").read_text()
        self.assertIn(".Values.sitemapCut.schedule", template)
        self.assertIn(".Values.sitemapCut.timeZone", template)


class MessagingCronJobsTest(unittest.TestCase):
    """W9 (docs/features/async-reliability/spec.md): the CronJobs queue-check (app:messaging:check) and order-expiry
    (ordering:expire-overdue, then payment:close-abandoned), whose failed Jobs and missing successes the alerts of the group
    shop-messaging count."""

    CASES = ("prod", "prod-backup", "prod-nobackup", "prod-noinit", "ci", "load")
    SPECS = {
        # name: (schedule, backoffLimit, activeDeadlineSeconds)
        "queue-check": ("*/5 * * * *", 0, 120),
        "order-expiry": ("2-59/5 * * * *", 1, 600),
    }

    def cron(self, case, name):
        return by_logical(case, "CronJob")[name]

    def test_both_are_in_every_profile_with_the_schedule_of_the_values_and_the_zone(self):
        for case in self.CASES:
            for name, (schedule, _, _) in self.SPECS.items():
                cron = self.cron(case, name)
                self.assertEqual(schedule, cron["spec"]["schedule"], f"{case} {name}")
                self.assertEqual("Europe/Warsaw", cron["spec"]["timeZone"], f"{case} {name}")
                self.assertEqual(1, wave(cron), f"{case} {name}")

    def test_order_expiry_is_shifted_against_queue_check(self):
        """Both are every five minutes, but not in the same minute: two pods of the image of the API do not start together."""
        queue, expiry = (self.SPECS[n][0] for n in ("queue-check", "order-expiry"))
        self.assertNotEqual(queue.split()[0], expiry.split()[0])
        self.assertTrue(expiry.startswith("2-59/5 "))

    def test_they_are_never_suspended_in_prod(self):
        for case in ("prod", "prod-backup", "prod-nobackup"):
            for name in self.SPECS:
                self.assertFalse(self.cron(case, name)["spec"].get("suspend", False), f"{case} {name}")

    def test_the_limits_of_the_runs(self):
        for case in self.CASES:
            for name, (_, backoff, deadline) in self.SPECS.items():
                spec = self.cron(case, name)["spec"]
                self.assertEqual("Forbid", spec["concurrencyPolicy"], f"{case} {name}")
                self.assertEqual(240, spec["startingDeadlineSeconds"], f"{case} {name}")
                self.assertEqual(1, spec["successfulJobsHistoryLimit"], f"{case} {name}")
                self.assertEqual(3, spec["failedJobsHistoryLimit"], f"{case} {name}")
                self.assertEqual(backoff, spec["jobTemplate"]["spec"]["backoffLimit"], f"{case} {name}")
                self.assertEqual(deadline, spec["jobTemplate"]["spec"]["activeDeadlineSeconds"], f"{case} {name}")
                self.assertEqual("Never", pod_spec(self.cron(case, name))["restartPolicy"], f"{case} {name}")

    def test_they_run_the_image_and_the_environment_of_the_api_with_the_resources_of_a_job(self):
        for case in self.CASES:
            api = containers(by_logical(case, "Deployment")["api"])[0]
            purge = containers(by_logical(case, "CronJob")["cart-purge-expired"])[0]
            for name in self.SPECS:
                container = containers(self.cron(case, name))[0]
                self.assertEqual(api["image"], container["image"], f"{case} {name}")
                self.assertEqual(purge["env"], container["env"], f"{case} {name}")
                self.assertEqual(purge["envFrom"], container["envFrom"], f"{case} {name}")
                # queue-check only checks (resources.check, as rate-limit-check), the others change data (resources.job).
                expected = containers(by_logical(case, "CronJob")["rate-limit-check"])[0] if name == "queue-check" else purge
                self.assertEqual(expected["resources"], container["resources"], f"{case} {name}")
                self.assertEqual(name, container["name"], case)
        for name in self.SPECS:
            self.assertTrue(containers(self.cron("prod", name))[0]["image"].endswith(f":{REVISION}@{DIGESTS['api']}"), name)

    def test_queue_check_runs_the_check_of_the_messages(self):
        for case in self.CASES:
            self.assertEqual(["bin/console", "app:messaging:check"], containers(self.cron(case, "queue-check"))[0]["command"], case)

    def test_the_schedules_are_values_of_the_chart(self):
        values = (REPO / "infra/k8s/charts/shop/values.yaml").read_text()
        schema = json.loads((REPO / "infra/k8s/charts/shop/values.schema.json").read_text())
        for key, name, (schedule, _, _) in (("queueCheck", "queue-check", self.SPECS["queue-check"]), ("orderExpiry", "order-expiry", self.SPECS["order-expiry"])):
            self.assertRegex(values, rf'(?m)^{key}:\n(?:\s*#.*\n)*  schedule: "{re.escape(schedule)}"\n  timeZone: Europe/Warsaw$')
            self.assertIn(key, schema["required"])
            self.assertEqual(["schedule", "timeZone"], schema["properties"][key]["required"])
            template = (REPO / f"infra/k8s/charts/shop/templates/{name}.yaml").read_text()
            self.assertIn(f".Values.{key}.schedule", template)
            self.assertIn(f".Values.{key}.timeZone", template)
            self.assertNotIn("*/5", template, "the schedule is not typed into the template")


class OrderExpiryScriptTest(unittest.TestCase):
    """The container of order-expiry runs both commands, always both, and fails when either did: the script of the rendered
    CronJob runs against a stub of bin/console that logs its calls and fails the commands it is told to."""

    STUB = """#!/bin/sh
echo "$1" >> "$STUB_LOG"
case " $STUB_FAIL " in *" $1 "*) exit "${STUB_CODE:-2}" ;; esac
exit 0
"""

    def run_script(self, fail=""):
        command = containers(by_logical("prod", "CronJob")["order-expiry"])[0]["command"]
        self.assertEqual(["sh", "-c"], command[:2], command)
        with tempfile.TemporaryDirectory() as tmp:
            (pathlib.Path(tmp) / "bin").mkdir()
            console = pathlib.Path(tmp) / "bin/console"
            console.write_text(self.STUB)
            console.chmod(0o755)
            log = pathlib.Path(tmp) / "log"
            result = subprocess.run(command, cwd=tmp, capture_output=True, text=True, timeout=30,
                                    env={"PATH": "/usr/bin:/bin", "STUB_LOG": str(log), "STUB_FAIL": fail})
            return result.returncode, (log.read_text().split() if log.exists() else [])

    def test_both_commands_run_in_order_and_success_is_exit_0(self):
        self.assertEqual((0, ["ordering:expire-overdue", "payment:close-abandoned"]), self.run_script())

    def test_when_the_first_fails_the_second_still_runs_and_the_container_fails(self):
        code, calls = self.run_script("ordering:expire-overdue")
        self.assertNotEqual(0, code)
        self.assertEqual(["ordering:expire-overdue", "payment:close-abandoned"], calls)

    def test_when_the_second_fails_the_container_fails(self):
        code, calls = self.run_script("payment:close-abandoned")
        self.assertNotEqual(0, code)
        self.assertEqual(["ordering:expire-overdue", "payment:close-abandoned"], calls)

    def test_when_both_fail_the_container_fails(self):
        code, calls = self.run_script("ordering:expire-overdue payment:close-abandoned")
        self.assertNotEqual(0, code)
        self.assertEqual(2, len(calls))


if __name__ == "__main__":
    unittest.main()
