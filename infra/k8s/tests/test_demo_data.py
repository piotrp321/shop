"""The CronJob `demo-data` in the render (docs/features/demo-scale/spec.md, "Job generatora na serwerze (chart)"; docs/features/demo-data/
spec.md, "k3d"): a suspended CronJob in the profiles prod, ci and load, whose Jobs (created by make generate, make load and the smoke
test with DEMO_DATA_CONFIRM and DEMO_DATA_PROFILE) run files/scripts/demo-data.sh, which runs bin/generate-demo (it deletes the data of every module) or
bin/seed-demo under a guard of the free space. It exists only where demoData.enabled is true, runs the api image with the secret of the
stack and the login of the Keycloak administrator, has its own resources and one time limit for every profile, is never
repeated, gets the time to stop the generator on TERM, makes Postgres end the sessions of a generator that is gone, and the secret of
the read access to the photo pool reaches no other container.

The cases: prod (the anchor and the photo pool of the server), ci and load, ci-no-demo-data (ci with the switch off), ci-demo-data (an
anchor, the secret of the photo pool and other resources). The chart names no profile: the Job gets it from the one who creates it."""

import unittest

from support import DIGESTS, REPO, REVISION, WORKLOADS, by_logical, containers, docs, env_of, logical, name, of_kind, pod_spec, wave

PHOTOS_SECRET = "demo-photos"
PHOTOS_KEYS = ("DEMO_PHOTOS_ENDPOINT", "DEMO_PHOTOS_BUCKET", "DEMO_PHOTOS_ACCESS_KEY_ID", "DEMO_PHOTOS_SECRET_ACCESS_KEY")
STACK_SECRET = "shop-secrets"
SCRIPT = "infra/k8s/charts/shop/files/scripts/demo-data.sh"
PROD_ANCHOR = "2026-11-19T00:00:00Z"
ALL_CASES = ("prod", "ci", "load", "ci-demo-data")


def demo_data(case):
    return by_logical(case, "CronJob")["demo-data"]


def container(case):
    (only,) = containers(demo_data(case))
    return only


def secret_refs(container_):
    """The (variable, secret, key) of the secretKeyRefs and the (*, secret, *) of the envFrom of a container."""
    found = []
    for variable in container_.get("env", []):
        ref = variable.get("valueFrom", {}).get("secretKeyRef")
        if ref:
            found.append((variable["name"], ref["name"], ref["key"]))
    for source in container_.get("envFrom", []):
        if "secretRef" in source:
            found.append(("*", source["secretRef"]["name"], "*"))
    return found


def everything_but_demo_data(case):
    return [doc for doc in docs(case) if not (doc["kind"] == "CronJob" and logical(doc) == "demo-data")]


class CronJobTest(unittest.TestCase):
    def test_the_cronjob_is_suspended_so_that_it_never_runs_by_itself(self):
        for case in ALL_CASES:
            spec = demo_data(case)["spec"]
            self.assertIs(True, spec["suspend"], case)
            self.assertEqual("Forbid", spec["concurrencyPolicy"], case)
            self.assertNotIn("startingDeadlineSeconds", spec, case)

    def test_a_failed_run_is_never_repeated(self):
        for case in ALL_CASES:
            job = demo_data(case)["spec"]["jobTemplate"]["spec"]
            self.assertEqual(0, job["backoffLimit"], case)
            self.assertEqual("Never", job["template"]["spec"]["restartPolicy"], case)

    def test_the_jobs_carry_the_label_of_the_generator_themselves(self):
        """The Job has the label of the generator from the jobTemplate, not only from the template of its pod (kubectl get jobs
        -l app.kubernetes.io/name=demo-data lists the Jobs of the generator)."""
        for case in ALL_CASES:
            labels = demo_data(case)["spec"]["jobTemplate"].get("metadata", {}).get("labels", {})
            self.assertEqual("demo-data", labels.get("app.kubernetes.io/name"), case)

    def test_the_job_of_a_run_stays_until_the_next_make_generate_deletes_it(self):
        """The Job demo-data-run gets the TTL of the other operator Jobs (24 h): make generate deletes the finished one before a new run,
        and make open does not need it (it has no precondition)."""
        for case in ALL_CASES:
            spec = demo_data(case)["spec"]
            self.assertEqual(86400, spec["jobTemplate"]["spec"].get("ttlSecondsAfterFinished"), case)
            # The CronJob keeps its newest Job that completed: the only Job demo-data-run of a run.
            self.assertGreaterEqual(spec["successfulJobsHistoryLimit"], 1, case)

    def test_the_jobs_get_nothing_that_argo_cd_tracks(self):
        """A Job made with kubectl create job --from=cronjob/demo-data gets the labels and the annotations of the jobTemplate. Argo CD 3
        (argocd/install/argocd.yaml sets no application.resourceTrackingMethod, so the annotation argocd.argoproj.io/tracking-id tracks)
        puts its annotation only on the CronJob, so the Job is no resource of the application shop and no synchronization prunes it."""
        for case in ALL_CASES:
            metadata = demo_data(case)["spec"]["jobTemplate"].get("metadata", {})
            self.assertEqual({}, metadata.get("annotations", {}), case)
        install = (REPO / "infra/k8s/argocd/install/argocd.yaml").read_text()
        self.assertNotIn("resourceTrackingMethod", install)
        self.assertNotIn("instanceLabelKey", install)
        # The chart argo-cd 8.0 brought Argo CD 3.0, whose default tracking is the annotation.
        (version,) = [line.split(":", 1)[1].strip() for line in install.splitlines() if line.startswith("  version:")]
        self.assertGreaterEqual(int(version.split(".")[0]), 8, version)

    def test_nothing_in_the_template_confirms_a_run(self):
        """DEMO_DATA_CONFIRM comes only from the one who creates the Job (make generate, make load, the smoke test)."""
        for case in ALL_CASES:
            self.assertNotIn("DEMO_DATA_CONFIRM", str(demo_data(case)), case)

    def test_the_chart_names_no_profile_and_no_floor_of_the_free_space(self):
        """The profile and the floor come from the one who creates the Job (DEMO_DATA_PROFILE, DEMO_DATA_MIN_FREE_GB), so the command of
        the CronJob has the anchor at most, and one time limit serves every profile."""
        for case in ALL_CASES:
            command = container(case)["command"]
            self.assertEqual(["sh", "/scripts/demo-data.sh"], command[:2], case)
            self.assertFalse([word for word in command[2:] if not word.startswith("--anchor=")], case)
            self.assertNotIn("DEMO_DATA_PROFILE", str(demo_data(case)), case)
            self.assertNotIn("DEMO_DATA_MIN_FREE_GB", str(demo_data(case)), case)
            self.assertEqual(86400, demo_data(case)["spec"]["jobTemplate"]["spec"]["activeDeadlineSeconds"], case)

    def test_postgres_ends_the_sessions_of_a_generator_that_is_gone(self):
        for case in ALL_CASES:
            self.assertEqual("-c client_connection_check_interval=10s", env_of(container(case))["PGOPTIONS"], case)


class AccessTest(unittest.TestCase):
    def test_it_reads_the_password_of_the_administrator_of_keycloak_from_the_secret_of_the_stack(self):
        # The other keys of the secret it reads (those of the api): tests/test_secrets.py.
        for case in ("prod", "ci"):
            self.assertIn(("KC_BOOTSTRAP_ADMIN_PASSWORD", STACK_SECRET, "KC_BOOTSTRAP_ADMIN_PASSWORD"), secret_refs(container(case)), case)


class PhotoPoolSecretTest(unittest.TestCase):
    def test_without_a_name_there_is_no_reference_to_the_photo_pool(self):
        for case in ("ci", "load"):
            for variable in container(case).get("env", []):
                self.assertNotIn("DEMO_PHOTOS", variable["name"], case)
            self.assertNotIn(PHOTOS_SECRET, str(docs(case)), case)

    def test_the_secret_gives_the_four_read_variables_to_the_container_of_the_cronjob(self):
        for case in ("ci-demo-data", "prod"):
            refs = [ref for ref in secret_refs(container(case)) if ref[1] == PHOTOS_SECRET]
            self.assertEqual(sorted((key, PHOTOS_SECRET, key) for key in PHOTOS_KEYS), sorted(refs), case)

    def test_the_references_are_optional_so_that_a_job_of_the_seed_starts_without_the_secret(self):
        for case in ("ci-demo-data", "prod"):
            for variable in container(case)["env"]:
                ref = variable.get("valueFrom", {}).get("secretKeyRef")
                if ref and ref["name"] == PHOTOS_SECRET:
                    self.assertIs(True, ref.get("optional"), f"{case} {variable['name']}")

    def test_no_other_container_has_the_secret_and_nothing_mounts_it(self):
        for case in ("ci-demo-data", "prod"):
            for doc in of_kind(case, *WORKLOADS):
                spec = pod_spec(doc)
                for each in spec["containers"] + spec.get("initContainers", []):
                    belongs = doc["kind"] == "CronJob" and logical(doc) == "demo-data" and each["name"] == "demo-data"
                    found = any(ref[1] == PHOTOS_SECRET for ref in secret_refs(each))
                    self.assertEqual(belongs, found, f"{case} {logical(doc)}/{each['name']}")
                self.assertNotIn(PHOTOS_SECRET, str(spec.get("volumes", [])), f"{case} {logical(doc)}")
            # The chart does not create the secret (make generate makes it in the cluster for a run), and nothing else names it.
            self.assertFalse([doc for doc in docs(case) if doc["kind"] == "Secret" and PHOTOS_SECRET in doc["metadata"]["name"]], case)

    def test_the_write_token_of_the_pool_is_nowhere(self):
        for case in ("ci-demo-data", "ci", "load", "prod"):
            self.assertNotIn("DEMO_PHOTOS_WRITE", str(docs(case)), case)


if __name__ == "__main__":
    unittest.main()
