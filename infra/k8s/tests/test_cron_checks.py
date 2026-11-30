"""The CronJobs of the short checks rate-limit-check and queue-check in the render: each Job waits in an initContainer until the
service it checks accepts a connection from its own pod. While the shop is closed (the NetworkPolicy shop-closed of make generate)
the first connections of a pod that was just created are refused, and the checks do not retry (backoffLimit 0), so without the
wait a Job fails on the refusal instead of on a broken Redis or database and the alerts RateLimitsOff and MessagingUnhealthy
fire for nothing.

The cases: prod, prod-domain (another domain), ci and load."""

import unittest

from support import by_logical, containers, pod_spec, wave

CASES = ("prod", "prod-domain", "ci", "load")
# CronJob -> (the logical name of what it waits for, the port its command connects to)
WAITS = {"rate-limit-check": ("redis", 6379), "queue-check": ("postgres", 5432)}


def init_container(case, cronjob, name):
    found = [c for c in pod_spec(by_logical(case, "CronJob")[cronjob]).get("initContainers", []) if c["name"] == name]
    return found[0] if found else None


class TheCheckWaitsForItsServiceTest(unittest.TestCase):
    def test_each_check_has_exactly_the_wait_for_its_service(self):
        for case in CASES:
            for cronjob, (service, _port) in WAITS.items():
                names = [c["name"] for c in pod_spec(by_logical(case, "CronJob")[cronjob]).get("initContainers", [])]
                self.assertEqual([f"wait-for-{service}"], names, f"{case} {cronjob}")

    def test_the_wait_connects_to_the_port_with_a_timeout(self):
        for case in CASES:
            for cronjob, (service, port) in WAITS.items():
                wait = init_container(case, cronjob, f"wait-for-{service}")
                self.assertIsNotNone(wait, f"{case} {cronjob}")
                script = "\n".join(wait["args"])
                self.assertIn(f"nc -z -w 2 {service} {port}", script, f"{case} {cronjob}")

    def test_the_wait_is_in_an_earlier_wave_than_the_check(self):
        for case in CASES:
            for cronjob, (service, _port) in WAITS.items():
                dependency = by_logical(case, "StatefulSet", "Deployment")[service]
                self.assertLess(wave(dependency), wave(by_logical(case, "CronJob")[cronjob]), f"{case} {cronjob}")

    def test_a_wait_that_never_ends_ends_with_the_job(self):
        # The Job has no retry; the deadline of the Job ends a wait on a service that never answers.
        for case in CASES:
            for cronjob in WAITS:
                job = by_logical(case, "CronJob")[cronjob]["spec"]["jobTemplate"]["spec"]
                self.assertEqual(0, job["backoffLimit"], f"{case} {cronjob}")
                self.assertIn("activeDeadlineSeconds", job, f"{case} {cronjob}")
                self.assertEqual(1, len(containers(by_logical(case, "CronJob")[cronjob])), f"{case} {cronjob}")


if __name__ == "__main__":
    unittest.main()
