"""make -C infra/k8s accounts: scripts/accounts.sh (docs/features/demo-data/spec.md, "Konta w Keycloak") against the stub of the cluster of
test_generate_script.py. It reconciles the generated accounts through the Job demo-data-run (DEMO_DATA_CONFIRM=accounts), changes no data
of the shop and asks for tak."""

import unittest

from test_generate_script import CLOSED, JOB, Case, finished_job, initial_state
from support import REPO

ACCOUNTS = REPO / "infra/k8s/scripts/accounts.sh"
CREATED = [f"create Job {JOB}"]


class Accounts(Case):
    def test_a_missing_or_malformed_profile_or_the_seed_is_exit_2_before_the_cluster(self):
        for profile in (None, "", "Medium", "../x", "seed"):
            with self.subTest(profile=profile):
                cluster = self.cluster()
                result = cluster.run(ACCOUNTS, PROFILE=profile)
                self.assertEqual(2, result.returncode, result.stderr)
                self.assertEqual([], cluster.calls())

    def test_a_profile_other_than_the_one_of_the_cronjob_is_refused(self):
        cluster = self.cluster()
        result = cluster.run(ACCOUNTS, PROFILE="server")
        self.assert_unchanged(cluster, result)
        self.assertIn("demoData.profile", result.stderr)

    def test_a_missing_or_running_cronjob_is_refused(self):
        crons = initial_state()["cronjobs"]
        for cronjobs, words in (({"load": crons["load"]}, "no CronJob demo-data"),
                                ({**crons, "demo-data": dict(crons["demo-data"], suspend=False)}, "not suspended")):
            with self.subTest(words=words):
                cluster = self.cluster(cronjobs=cronjobs)
                result = cluster.run(ACCOUNTS)
                self.assert_unchanged(cluster, result)
                self.assertIn(words, result.stderr)

    def test_an_active_generator_or_another_job_is_refused_and_not_deleted(self):
        cluster = self.cluster(jobs={**initial_state()["jobs"], JOB: finished_job("Running", previous=True)})
        result = cluster.run(ACCOUNTS)
        self.assert_unchanged(cluster, result)
        self.assertIn(f"the Job {JOB} is active", result.stderr)
        self.assertTrue(cluster.state()["jobs"][JOB]["previous"])
        cluster = self.cluster(jobs={**initial_state()["jobs"], "reindex-1": finished_job("Running", None)})
        result = cluster.run(ACCOUNTS)
        self.assert_unchanged(cluster, result)
        self.assertIn("Jobs are active in the namespace shop: reindex-1", result.stderr)

    def test_without_the_word_tak_nothing_changes(self):
        for answer in ("nie\n", "", "TAK\n", " tak\n"):
            with self.subTest(answer=answer):
                cluster = self.cluster()
                result = cluster.run(ACCOUNTS, answer=answer)
                self.assert_unchanged(cluster, result)
                self.assertIn("not confirmed", result.stderr)

    def test_it_says_what_it_reconciles_and_that_the_shop_is_not_touched_before_it_asks(self):
        cluster = self.cluster()
        before = cluster.run(ACCOUNTS, answer="nie\n").stdout.split("type tak")[0]
        for part in ("https://203.0.113.7:6443", "PROFILE=medium", "Keycloak", "demo-data-generated", "not touched"):
            self.assertIn(part, before)

    def test_the_job_is_made_with_the_confirmation_accounts_and_nothing_else_changes(self):
        for netpol in (None, CLOSED):
            with self.subTest(netpol=netpol):
                cluster = self.cluster(netpol=netpol)
                result = cluster.run(ACCOUNTS)
                self.assertEqual(0, result.returncode, result.stdout + result.stderr)
                self.assertEqual(CREATED, cluster.events())
                state = cluster.state()
                self.assertEqual("accounts", state["jobs"][JOB]["env"]["DEMO_DATA_CONFIRM"])
                self.assertEqual(netpol, state["netpol"])
                self.assertEqual({}, state["secrets"])

    def test_a_finished_previous_run_is_replaced(self):
        cluster = self.cluster(jobs={**initial_state()["jobs"], JOB: finished_job("Complete", previous=True)})
        result = cluster.run(ACCOUNTS)
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual([f"delete job {JOB}", f"create Job {JOB}"], cluster.events())
        self.assertNotIn("previous", cluster.state()["jobs"][JOB])

    def test_a_job_that_fails_says_why_and_that_a_new_run_does_the_same(self):
        for outcome in ({"outcome": "Failed", "duration": 60, "message": "exit 1: boom"}, {"outcome": "Running", "duration": 0}):
            with self.subTest(outcome=outcome):
                cluster = self.cluster(outcomes={**initial_state()["outcomes"], "demo-data-": outcome})
                result = cluster.run(ACCOUNTS)
                self.assertEqual(1, result.returncode, result.stderr)
                self.assertEqual(CREATED, cluster.events())
                self.assertIn("did not complete", result.stderr)
                self.assertIn("run it again", result.stderr)


if __name__ == "__main__":
    unittest.main()
