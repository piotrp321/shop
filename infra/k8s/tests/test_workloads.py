import json
import re
import unittest

import budget
from support import (
    DIGEST, DIGESTS, REPO, REVISION, by_logical, containers, docs, env_of, images, monitoring_budget, of_kind, pod_spec,
    quantity_bytes, quantity_cpu, waits_for,
)

STATEFUL = {"postgres", "elasticsearch", "rabbitmq", "redis", "garage"}
STATELESS = {"api", "worker", "worker-commands", "store", "admin", "imgproxy", "varnish", "keycloak", "mailpit"}
VERSION_JOBS = {"garage-init", "migrate", "keycloak-config", "initialize", "purge-caches", "backfill"}


# A service line of the compose file: its name, and the anchor of a definition that others reuse (`worker: &worker`).
SERVICE_LINE = r"^  ([a-z][a-z-]*):(?: &[a-z-]+)?\s*$"


def compose_services():
    text = (REPO / "infra/docker-compose.yml").read_text()
    block = text.split("\nservices:\n", 1)[1].split("\nvolumes:\n", 1)[0]
    return re.findall(SERVICE_LINE, block, re.M)


def compose_service(service):
    text = (REPO / "infra/docker-compose.yml").read_text()
    return re.search(rf"^  {service}:(?: &[a-z-]+)?\n(.*?)(?={SERVICE_LINE}|\Z)", text, re.M | re.S).group(0)


def compose_images():
    """The images of the compose file: `image:` of the services and FROM of the inline Dockerfiles (garage-init)."""
    text = (REPO / "infra/docker-compose.yml").read_text()
    # Not the image the workers share with the api (`${COMPOSE_PROJECT_NAME:-shop}-worker`): our own build, tagged by compose.
    return set(re.findall(r"^    image: ([^\s$]\S*)$", text, re.M)) | set(re.findall(r"^        FROM (\S+)", text, re.M))


class WorkloadsTest(unittest.TestCase):
    def test_every_compose_service_but_rabbitmq_init_is_a_workload_of_the_same_name(self):
        names = set(by_logical("ci", "Deployment", "StatefulSet", "Job"))
        expected = set(compose_services()) - {"rabbitmq-init", "e2e"}
        self.assertEqual(set(), expected - names)
        self.assertNotIn("rabbitmq-init", names)
        self.assertEqual(STATEFUL | STATELESS, names - VERSION_JOBS)

    def test_services_exist_for_the_compose_names(self):
        services = {s["metadata"]["name"] for s in of_kind("ci", "Service")}
        self.assertEqual(set(), (STATEFUL | STATELESS) - {"worker", "worker-commands"} - services)

    def test_stateful_services_are_statefulsets_with_local_path_volumes(self):
        found = by_logical("prod", "StatefulSet")
        self.assertEqual(STATEFUL, set(found))
        for name, sts in found.items():
            claims = sts["spec"]["volumeClaimTemplates"]
            self.assertTrue(claims, name)
            for claim in claims:
                self.assertEqual("local-path", claim["spec"]["storageClassName"], name)

    def test_stateless_services_are_single_replica_deployments(self):
        found = by_logical("prod", "Deployment")
        self.assertEqual(STATELESS, set(found))
        for name, deployment in found.items():
            self.assertEqual(1, deployment["spec"]["replicas"], name)

    def test_keycloak_is_recreated_and_every_other_deployment_never_loses_capacity(self):
        # Keycloak does not support two versions on one database (its schema migrates at the start), so its old pod
        # stops before the new one starts; the other Deployments keep the old pod until the new one is ready.
        for case in ("prod", "ci"):
            found = by_logical(case, "Deployment")
            self.assertIn("keycloak", found, case)
            for name, deployment in found.items():
                strategy = deployment["spec"]["strategy"]
                if name == "keycloak":
                    self.assertEqual({"type": "Recreate"}, strategy, f"{case}: {name}")
                else:
                    self.assertEqual("RollingUpdate", strategy["type"], f"{case}: {name}")
                    self.assertEqual(0, strategy["rollingUpdate"]["maxUnavailable"], f"{case}: {name}")

    def test_every_service_has_a_readiness_probe(self):
        for case in ("prod", "ci"):
            for name, workload in by_logical(case, "Deployment", "StatefulSet").items():
                self.assertIn("readinessProbe", containers(workload)[0], f"{case} {name}")

    def test_images_are_those_of_compose(self):
        """The images we do not build: name:tag as in compose, pinned by the digest of the image (never by the tag alone)."""
        # prod-backup: the tools of the backup are rendered only with it, and prod has it off until it is configured.
        used = {image for workload in of_kind("prod-backup", "Deployment", "StatefulSet", "Job", "CronJob") for image in images(workload)}
        own = {image for image in used if image.startswith("ghcr.io/piotrp321/shop/")}
        third_party = used - own
        for image in third_party:
            self.assertRegex(image, r"^[^@\s]+:[^@\s:/]+" + DIGEST + "$")
        tags = {image.split("@")[0] for image in third_party}
        for image in compose_images() - {"curlimages/curl:8.18.0"}:
            self.assertIn(image, tags)
        self.assertIn("alpine:3.22", tags)
        # The images of the tools of the backup have no counterpart in compose (the backup is a function of the server).
        self.assertIn("restic/restic:0.19.1", tags)
        self.assertIn("rclone/rclone:1.75.2", tags)
        # Elasticsearch is the image of its Dockerfile, which compose builds too: the official image is not in the chart.
        self.assertRegex(compose_service("elasticsearch"), r"\n    build:\n      context: \./infra/elasticsearch\n")
        self.assertEqual([], [image for image in used if "docker.elastic.co" in image])
        self.assertEqual({"api", "store", "admin", "elasticsearch"}, {image.split("/")[-1].split(":")[0] for image in own})

    def test_every_image_of_ci_is_pinned_but_ours_which_smoke_imports_by_tag(self):
        for workload in of_kind("ci", "Deployment", "StatefulSet", "Job", "CronJob"):
            for image in images(workload):
                if image.startswith("shop-smoke/"):
                    self.assertRegex(image, rf"^shop-smoke/[a-z]+:{REVISION}$")
                else:
                    self.assertRegex(image, DIGEST + "$")

    def test_elasticsearch_runs_the_image_built_from_its_dockerfile(self):
        for case, image, policy in (
            ("prod", f"ghcr.io/piotrp321/shop/elasticsearch:{REVISION}@{DIGESTS['elasticsearch']}", "IfNotPresent"),
            ("ci", f"shop-smoke/elasticsearch:{REVISION}", "Never"),
        ):
            container = containers(by_logical(case, "StatefulSet")["elasticsearch"])[0]
            self.assertEqual(image, container["image"], case)
            self.assertEqual(policy, container["imagePullPolicy"], case)

    def test_the_dockerfile_of_elasticsearch_pins_the_official_image_and_installs_the_plugin(self):
        elastic = (REPO / "infra/elasticsearch/Dockerfile").read_text()
        self.assertRegex(elastic, r"(?m)^FROM docker\.elastic\.co/elasticsearch/elasticsearch:[0-9.]+@sha256:[0-9a-f]{64}$")
        self.assertIn("elasticsearch-plugin install --batch analysis-stempel", elastic)

    def test_nothing_installs_plugins_when_a_pod_starts(self):
        for case in ("prod", "ci"):
            for workload in of_kind(case, "Deployment", "StatefulSet", "Job", "CronJob"):
                spec = pod_spec(workload)
                for container in spec["containers"] + spec.get("initContainers", []):
                    line = " ".join(container.get("command", []) + container.get("args", []))
                    self.assertNotIn("elasticsearch-plugin", line, f"{case} {workload['metadata']['name']}/{container['name']}")
        volumes = [v["name"] for v in pod_spec(by_logical("prod", "StatefulSet")["elasticsearch"]).get("volumes", [])]
        self.assertNotIn("plugins", volumes)

    def test_application_images_use_the_revision_and_the_digest(self):
        for name in ("api", "worker", "worker-commands", "store", "admin"):
            app = "api" if name.startswith("worker") else name
            image = containers(by_logical("prod", "Deployment")[name])[0]["image"]
            self.assertEqual(f"ghcr.io/piotrp321/shop/{app}:{REVISION}@{DIGESTS[app]}", image)
            image = containers(by_logical("ci", "Deployment")[name])[0]["image"]
            self.assertEqual(f"shop-smoke/{app}:{REVISION}", image)

    def test_keycloak_runs_in_start_mode_behind_the_proxy(self):
        main = containers(by_logical("prod", "Deployment")["keycloak"])[0]
        line = " ".join(main.get("command", []) + main.get("args", []))
        self.assertIn(" start", " " + line)
        self.assertNotIn("start-dev", line)
        self.assertNotIn("--import-realm", line)
        env = env_of(main)
        self.assertEqual("xforwarded", env["KC_PROXY_HEADERS"])
        self.assertEqual("true", env["KC_HTTP_ENABLED"])
        self.assertEqual("true", env["KC_HOSTNAME_BACKCHANNEL_DYNAMIC"])
        self.assertTrue(env["KC_HOSTNAME"].startswith("https://auth."))
        self.assertEqual("http://auth.localhost", env_of(containers(by_logical("ci", "Deployment")["keycloak"])[0])["KC_HOSTNAME"])

    def test_elasticsearch_is_single_node_without_security(self):
        env = env_of(containers(by_logical("prod", "StatefulSet")["elasticsearch"])[0])
        self.assertEqual("single-node", env["discovery.type"])
        self.assertEqual("false", env["xpack.security.enabled"])

    def test_worker_consumes_the_transports_of_compose(self):
        """Each worker runs the command line of its compose service, in the profiles prod and ci, and its probe waits for it."""
        for name in ("worker", "worker-commands"):
            compose = json.loads(re.search(r"^    command: (\[.*\])$", compose_service(name), re.M).group(1))
            container = containers(by_logical("prod", "Deployment")[name])[0]
            self.assertEqual(["php", *compose], container["command"], name)
            self.assertEqual(["php", *compose], containers(by_logical("ci", "Deployment")[name])[0]["command"], name)
            # The probe waits for PID 1 to be this very consumer: the same command line, up to the last limit.
            probe = container["readinessProbe"]["exec"]["command"][-1]
            self.assertIn(f"grep -q '^php {' '.join(compose)}'", probe, name)
            # The healthcheck of compose waits for the same line.
            self.assertIn(f"grep -q '^php {' '.join(compose)}'", compose_service(name), name)

    def test_the_two_workers_consume_every_transport_but_failed(self):
        """A transport of messenger.yaml that no worker consumes would never be handled: the test fails for it."""
        config = (REPO / "apps/api/config/packages/messenger.yaml").read_text()
        block = config.split("        transports:\n", 1)[1].split("        routing:", 1)[0]
        transports = set(re.findall(r"^            ([a-z_]+):\n", block, re.M))
        self.assertLessEqual({"outbox", "events", "scheduled", "payment_simulator", "promotions", "jobs", "failed"}, transports)
        for case in ("prod", "ci"):
            consumed = []
            for name in ("worker", "worker-commands"):
                command = containers(by_logical(case, "Deployment")[name])[0]["command"]
                self.assertEqual(["php", "bin/console", "messenger:consume"], command[:3], name)
                consumed += [word for word in command[3:] if not word.startswith("--")]
            self.assertEqual(sorted(transports - {"failed"}), sorted(consumed), case)

    def test_the_events_worker_relays_the_outbox_first_and_waits_for_rabbitmq_and_the_commands_worker_does_not(self):
        for case in ("prod", "ci"):
            deployments = by_logical(case, "Deployment")
            worker = containers(deployments["worker"])[0]["command"]
            self.assertEqual(["outbox", "events"], [w for w in worker[3:] if not w.startswith("--")], case)
            commands = containers(deployments["worker-commands"])[0]["command"]
            # The webhooks of the simulator before the cancellations: the worker starts from the first transport after each message.
            self.assertLess(commands.index("payment_simulator"), commands.index("scheduled"), case)
            self.assertEqual({"migrate"}, set(waits_for(deployments["worker-commands"])), case)
            self.assertEqual({"migrate", "rabbitmq"}, set(waits_for(deployments["worker"])), case)
            for container in pod_spec(deployments["worker-commands"]).get("initContainers", []):
                self.assertNotIn("5672", " ".join(container.get("command", []) + container.get("args", [])), f"{case} {container['name']}")

    def test_both_workers_stop_by_themselves_after_a_day_or_at_192_megabytes(self):
        for case in ("prod", "ci"):
            for name in ("worker", "worker-commands"):
                command = containers(by_logical(case, "Deployment")[name])[0]["command"]
                self.assertIn("--time-limit=86400", command, f"{case} {name}")
                self.assertIn("--memory-limit=192M", command, f"{case} {name}")

    def test_the_workers_together_take_no_more_than_the_one_worker_did(self):
        """500m of requests, 512Mi of requests and 1Gi of limits in prod and load."""
        for case in ("prod", "load"):
            requests_cpu = requests_memory = limits_memory = 0
            for name in ("worker", "worker-commands"):
                resources = containers(by_logical(case, "Deployment")[name])[0]["resources"]
                requests_cpu += quantity_cpu(resources["requests"]["cpu"])
                requests_memory += quantity_bytes(resources["requests"]["memory"])
                limits_memory += quantity_bytes(resources["limits"]["memory"])
            self.assertLessEqual(requests_cpu, 0.5, case)
            self.assertLessEqual(requests_memory, 512 * 2**20, case)
            self.assertLessEqual(limits_memory, 2**30, case)

    def test_environment_of_the_api_has_the_public_urls_from_the_domain(self):
        env = env_of(containers(by_logical("ci", "Deployment")["api"])[0])
        self.assertEqual("prod", env["APP_ENV"])
        self.assertEqual("http://localhost", env["STORE_URL"])
        self.assertEqual("http://admin.localhost", env["ADMIN_URL"])
        self.assertEqual("http://img.localhost", env["IMGPROXY_PUBLIC_URL"])
        self.assertEqual("http://auth.localhost", env["KEYCLOAK_PUBLIC_URL"])
        self.assertEqual("http://api.localhost", env["PAYMENT_SIMULATOR_PUBLIC_URL"])
        self.assertEqual("http://keycloak:8080", env["KEYCLOAK_INTERNAL_URL"])
        prod = env_of(containers(by_logical("prod", "Deployment")["api"])[0])
        self.assertTrue(prod["STORE_URL"].startswith("https://"))

    def test_admin_gets_its_urls_for_config_js(self):
        env = env_of(containers(by_logical("ci", "Deployment")["admin"])[0])
        self.assertEqual("http://api.localhost", env["VITE_API_URL"])
        self.assertEqual("http://auth.localhost", env["VITE_KEYCLOAK_URL"])
        self.assertEqual("http://admin.localhost", env["VITE_ADMIN_URL"])
        self.assertEqual("http://localhost", env["VITE_STORE_URL"])

    def test_admin_links_to_the_same_store_address_as_the_store_knows(self):
        for case in ("ci", "prod"):
            with self.subTest(case=case):
                admin = env_of(containers(by_logical(case, "Deployment")["admin"])[0])
                store = env_of(containers(by_logical(case, "Deployment")["store"])[0])
                self.assertEqual(store["STORE_URL"], admin["VITE_STORE_URL"])

    def assertFits(self, violations):
        """One line per fault, with the name of the service and the sums, so that the output of `make check` says what to change."""
        if violations:
            self.fail("the resources of prod break the budget of the node (infra/k8s/environments/prod/values.yaml, header):\n - " + "\n - ".join(violations))

    def test_prod_fits_the_server(self):
        """The rule of the node (tests/budget.py: Z1 and D1 variant A): the limits of the steady pods of the shop and of the application
        monitoring (Alloy, its operator, kube-state-metrics, node-exporter), the system and the reserve of the node in the memory of the
        node; the requests of CPU up to 7 vCPU; every limit above its request and every cache of files in Postgres or Elasticsearch only."""
        monitoring_cpu, monitoring_memory = monitoring_budget()
        self.assertGreater(monitoring_cpu, 0)
        self.assertGreater(monitoring_memory, 0)
        self.assertFits(budget.violations(docs("prod"), monitoring_budget()))

    def test_prod_fits_the_server_while_the_generator_runs(self):
        """The same rule with the generator of the demo data at its full limit and one pod of every Job that can run besides it (the
        scenario `generator` of tests/budget.py): the shop is closed then, but its pods run on."""
        self.assertFits(budget.violations(docs("prod"), monitoring_budget(), generator=True))

    def test_ci_profile_is_light(self):
        es = env_of(containers(by_logical("ci", "StatefulSet")["elasticsearch"])[0])
        self.assertIn("-Xmx512m", es["ES_JAVA_OPTS"])
        kc_ci = env_of(containers(by_logical("ci", "Deployment")["keycloak"])[0])["JAVA_OPTS_KC_HEAP"]
        kc_prod = env_of(containers(by_logical("prod", "Deployment")["keycloak"])[0])["JAVA_OPTS_KC_HEAP"]
        self.assertNotEqual(kc_ci, kc_prod)
        cpu = sum(
            quantity_cpu(c["resources"]["requests"]["cpu"])
            for w in of_kind("ci", "Deployment", "StatefulSet")
            for c in containers(w)
        )
        self.assertLessEqual(cpu, 2)

    def test_ci_mail_goes_to_mailpit(self):
        env = env_of(containers(by_logical("ci", "Deployment")["api"])[0])
        self.assertEqual("smtp://mailpit:1025?timeout=10", env["MAILER_DSN"])


if __name__ == "__main__":
    unittest.main()


class AppArmorTest(unittest.TestCase):
    """containerd/containerd#12886 on Ubuntu 26.04: the AppArmor profile of containerd denies signals between the
    processes of an exec probe. The readiness probe of RabbitMQ (gosu + the Erlang CLI) then times out, so its container
    runs unconfined; every other container keeps the default profile."""

    UNCONFINED = {"rabbitmq"}

    def test_only_the_listed_containers_run_without_the_apparmor_profile(self):
        for case in ("prod", "ci"):
            for kind in ("Deployment", "StatefulSet", "Job", "CronJob"):
                for workload in of_kind(case, kind):
                    spec = pod_spec(workload)
                    for container in spec["containers"] + spec.get("initContainers", []):
                        profile = container.get("securityContext", {}).get("appArmorProfile")
                        where = f"{case} {kind} {workload['metadata']['name']} {container['name']}"
                        if container["name"] in self.UNCONFINED and kind == "StatefulSet":
                            self.assertEqual({"type": "Unconfined"}, profile, where)
                        else:
                            self.assertIsNone(profile, where)
                    self.assertNotIn("appArmorProfile", spec.get("securityContext", {}), f"{case} {kind} pod")


class BudgetRuleTest(unittest.TestCase):
    """The rule of the node catches its bypasses: each case breaks a copy of the render of prod in one way (tests/budget.py) and the rule
    must name it. The render of prod itself is judged by test_prod_fits_the_server; what is wrong there is not hidden by these cases,
    because each one looks only for the fault it injected."""

    def assertCaught(self, change, fragment, generator=False):
        base = budget.violations(docs("prod"), monitoring_budget(), generator)
        broken = budget.violations(budget.faulty(docs("prod"), change), monitoring_budget(), generator)
        new = [v for v in broken if v not in base]
        self.assertTrue(any(fragment in v for v in new), f"no new violation with '{fragment}': {new}")
        return new

    def test_a_limit_below_the_request(self):
        def change(copy):
            budget.containers(budget.find(copy, "Deployment", "api"))[0]["resources"]["limits"]["memory"] = "128Mi"
        self.assertCaught(change, "api (api): the memory limit 0.12 GiB is below the request")

    def test_a_cache_of_files_for_a_service_that_is_not_postgres_or_elasticsearch(self):
        def change(copy):
            budget.containers(budget.find(copy, "Deployment", "worker"))[0]["resources"]["limits"]["memory"] = "4Gi"
        new = self.assertCaught(change, "worker: the limit 4.00 GiB is")
        self.assertTrue(any("only Postgres and Elasticsearch get" in v for v in new))

    def test_a_service_without_a_measured_allowance(self):
        def change(copy):
            budget.find(copy, "Deployment", "mailpit")["metadata"]["labels"]["app.kubernetes.io/name"] = "mailbox"
        self.assertCaught(change, "mailbox: no allowance of the transient memory")

    def test_the_limits_above_the_memory_of_the_node_name_the_services_and_the_sum(self):
        def change(copy):
            budget.containers(budget.find(copy, "StatefulSet", "elasticsearch"))[0]["resources"]["limits"]["memory"] = "12Gi"
        new = self.assertCaught(change, "exceed the memory of the node")
        message = next(v for v in new if "exceed the memory of the node" in v)
        self.assertIn("elasticsearch 12.00 GiB", message)
        self.assertIn("= ", message)

    def test_replicas_are_counted(self):
        def change(copy):
            budget.find(copy, "Deployment", "api")["spec"]["replicas"] = 4
        self.assertCaught(change, "exceed the memory of the node")

    def test_a_pod_without_a_limit_is_not_left_out(self):
        def change(copy):
            extra = budget.find(copy, "Deployment", "mailpit")
            extra["metadata"]["name"] = extra["metadata"]["labels"]["app.kubernetes.io/name"] = "extra"
            budget.containers(extra)[0]["resources"] = {"requests": {"cpu": "10m", "memory": "16Mi"}}
            copy.append(extra)
        self.assertCaught(change, "extra (mailpit): no memory limit")

    def test_a_sidecar_is_counted_and_every_container_needs_a_limit(self):
        def sidecar(copy):
            budget.containers(budget.find(copy, "Deployment", "store")).append(
                {"name": "sidecar", "image": "x", "resources": {"requests": {"cpu": "1m", "memory": "1Mi"}, "limits": {"memory": "6Gi"}}})
        self.assertCaught(sidecar, "exceed the memory of the node")

        def unlimited(copy):
            budget.containers(budget.find(copy, "Deployment", "store")).append(
                {"name": "sidecar", "image": "x", "resources": {"requests": {"cpu": "1m", "memory": "1Mi"}}})
        self.assertCaught(unlimited, "store (sidecar): no memory limit")

        def init(copy):
            spec = budget.pod_spec(budget.find(copy, "Deployment", "store"))
            spec["initContainers"] = [{"name": "wait", "image": "x", "resources": {"requests": {"cpu": "1m", "memory": "1Mi"}}}]
        self.assertCaught(init, "store (wait): no memory limit")

    def test_a_workload_of_a_kind_the_budget_does_not_count(self):
        def change(copy):
            daemon = budget.find(copy, "Deployment", "mailpit")
            daemon["kind"] = "DaemonSet"
            daemon["metadata"]["name"] = daemon["metadata"]["labels"]["app.kubernetes.io/name"] = "daemon"
            copy.append(daemon)
        self.assertCaught(change, "DaemonSet daemon: a pod of the kind DaemonSet that the budget does not count")

        def job(copy):
            job = budget.find(copy, "Deployment", "mailpit")
            job["kind"] = "Job"
            job["metadata"]["name"] = job["metadata"]["labels"]["app.kubernetes.io/name"] = "stray"
            copy.append(job)
        self.assertCaught(job, "Job stray: a pod of the kind Job")

    def test_a_cronjob_that_may_run_in_parallel(self):
        def change(copy):
            budget.find(copy, "CronJob", "queue-check")["spec"]["concurrencyPolicy"] = "Allow"
        self.assertCaught(change, "queue-check: its Jobs may run in parallel", generator=True)

    def test_the_init_container_of_a_job_that_works_there_is_counted(self):
        def change(copy):
            spec = budget.pod_spec(budget.find(copy, "CronJob", "queue-check"))
            spec["initContainers"] = [{"name": "work", "image": "x", "resources": {"requests": {"cpu": "1m", "memory": "1Mi"}, "limits": {"memory": "9Gi"}}}]
        self.assertCaught(change, "queue-check 9.00 GiB", generator=True)

    def test_the_requests_of_cpu(self):
        def change(copy):
            budget.containers(budget.find(copy, "StatefulSet", "elasticsearch"))[0]["resources"]["requests"]["cpu"] = "6"
        self.assertCaught(change, "the requests of CPU in the ordinary work of the shop")

    def test_the_generator_counts_with_its_full_limit_and_only_in_its_scenario(self):
        def change(copy):
            budget.containers(budget.find(copy, "CronJob", "demo-data"))[0]["resources"]["limits"]["memory"] = "40Gi"
        broken = budget.faulty(docs("prod"), change)
        self.assertTrue(any("exceed the memory" in v and "demo-data 40.00 GiB" in v for v in budget.violations(broken, monitoring_budget(), True)))
        self.assertFalse([v for v in budget.violations(broken, monitoring_budget()) if "demo-data" in v])

    def test_postgres_takes_what_its_configuration_takes(self):
        def change(copy):
            args = budget.containers(budget.find(copy, "StatefulSet", "postgres"))[0]["args"]
            args[3] = "shared_buffers=8GB"
        new = self.assertCaught(change, "postgres: the request")
        self.assertTrue(any("shared_buffers 8.00 GiB" in v for v in new))

    def test_the_planner_is_not_told_of_a_cache_the_pod_does_not_have(self):
        def change(copy):
            args = budget.containers(budget.find(copy, "StatefulSet", "postgres"))[0]["args"]
            args[5] = "effective_cache_size=64GB"
        self.assertCaught(change, "postgres: effective_cache_size 64.00 GiB is more than the limit")

    def test_redis_has_a_maxmemory_a_policy_that_keeps_the_keys_and_room_for_the_fork(self):
        def container(copy):
            return budget.containers(budget.find(copy, "StatefulSet", "redis"))[0]

        def without(copy):
            container(copy)["args"] = ["redis-server", "--maxmemory-policy", "noeviction"]
        self.assertCaught(without, "redis: no --maxmemory")

        def evicting(copy):
            container(copy)["args"] = ["redis-server", "--maxmemory", "128mb", "--maxmemory-policy", "volatile-lru"]
        self.assertCaught(evicting, "redis: the policy is not noeviction")

        def small(copy):
            container(copy)["args"] = ["redis-server", "--maxmemory", "400mb", "--maxmemory-policy", "noeviction"]
        self.assertCaught(small, "redis: the limit")

    def test_a_heap_above_the_request_of_a_jvm_service(self):
        def change(copy):
            env = budget.containers(budget.find(copy, "StatefulSet", "elasticsearch"))[0]["env"]
            next(e for e in env if e["name"] == "ES_JAVA_OPTS")["value"] = "-Xms8g -Xmx8g"
        self.assertCaught(change, "elasticsearch: the request")


class ExplicitSettingsTest(unittest.TestCase):
    """The settings whose defaults depend on the CPUs of the machine or on nothing at all are written down, and compose and the chart say
    the same (docs/features/runtime-config/spec.md, Z5 and the sections of the services): the threads of FrankenPHP, the workers of
    imgproxy, the size of the cache of Varnish, the memory and the policy of Redis."""

    CASES = ("prod", "ci", "load")

    def compose_environment(self, service, variable):
        match = re.search(rf'^      {variable}: "?([^"\n]+)"?$', compose_service(service), re.M)
        self.assertIsNotNone(match, f"{variable} is not in the {service} of compose")
        return match.group(1)

    def test_the_threads_of_frankenphp_are_16(self):
        caddyfile = (REPO / "apps/api/docker/frankenphp/Caddyfile").read_text()
        block = re.search(r"^\tfrankenphp \{\n(.*?)^\t\}", caddyfile, re.M | re.S)
        self.assertIsNotNone(block, "the global block of the Caddyfile has no `frankenphp { ... }`")
        self.assertRegex(block.group(1), r"(?m)^\t\tnum_threads 16$")

    def test_the_workers_of_imgproxy_are_the_same_in_the_chart_and_in_compose(self):
        expected = self.compose_environment("imgproxy", "IMGPROXY_WORKERS")
        self.assertEqual("4", expected)
        for case in self.CASES:
            with self.subTest(case=case):
                env = env_of(containers(by_logical(case, "Deployment")["imgproxy"])[0])
                self.assertEqual(expected, env.get("IMGPROXY_WORKERS"))

    def test_the_cache_of_varnish_is_the_same_in_the_chart_and_in_compose(self):
        expected = self.compose_environment("varnish", "VARNISH_SIZE")
        self.assertEqual("256M", expected)
        for case in self.CASES:
            with self.subTest(case=case):
                env = env_of(containers(by_logical(case, "Deployment")["varnish"])[0])
                self.assertEqual(expected, env.get("VARNISH_SIZE"))
        # The cache is memory of the pod: it fits in the limit of prod with room for the threads, the VCL and the transient storage.
        limit = quantity_bytes(containers(by_logical("prod", "Deployment")["varnish"])[0]["resources"]["limits"]["memory"])
        self.assertLessEqual(2 * quantity_bytes(expected.replace("M", "Mi")), limit)

    def test_redis_has_the_same_maxmemory_and_policy_in_the_chart_and_in_compose(self):
        match = re.search(r"^    command: (\[.*\])$", compose_service("redis"), re.M)
        self.assertIsNotNone(match, "the redis of compose has no command")
        expected = json.loads(match.group(1))
        self.assertEqual(["redis-server", "--maxmemory", "128mb", "--maxmemory-policy", "noeviction"], expected)
        for case in self.CASES:
            with self.subTest(case=case):
                self.assertEqual(expected, containers(by_logical(case, "StatefulSet")["redis"])[0].get("args"))

    def test_the_volumes_of_prod_hold_what_server_measured(self):
        """local-path does not enforce the size, so the claims say what the data needs: the database after the generation of the profile
        server (63 GB) and the WAL up to max_wal_size (8 GB), the index of the search twice (9.9 GB: the alias is moved to a second one
        during a reindex), both with a fifth to spare (docs/reports/runtime-config-baseline-2026-11-27.md, 9)."""
        claims = {
            name: quantity_bytes(sts["spec"]["volumeClaimTemplates"][0]["spec"]["resources"]["requests"]["storage"])
            for name, sts in by_logical("prod", "StatefulSet").items() if name in ("postgres", "elasticsearch")
        }
        self.assertGreaterEqual(claims["postgres"], 1.2 * (63 + 8) * 10**9)
        self.assertGreaterEqual(claims["elasticsearch"], 1.2 * 2 * 9.9 * 10**9)
