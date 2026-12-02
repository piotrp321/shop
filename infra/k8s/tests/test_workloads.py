import json
import re
import unittest

import budget
from support import (
    DIGEST, DIGESTS, REPO, REVISION, by_logical, containers, docs, env_of, images, monitoring_budget, of_kind, pod_spec,
    quantity_bytes, quantity_cpu, waits_for,
)

STATEFUL = {"postgres", "elasticsearch", "rabbitmq", "redis", "garage"}
STATELESS = {
    "api", "worker", "worker-commands", "worker-indexing", "store", "store-checkout", "admin", "imgproxy", "varnish", "keycloak", "mailpit",
    "redis-cache",
}
WORKERS = ("worker", "worker-commands", "worker-indexing")
VERSION_JOBS = {"garage-init", "migrate", "keycloak-config", "initialize", "purge-caches", "backfill"}
# Diagnostics of the cluster with no service of compose: the API with the profilers (templates/api-profiler.yaml), 0 replicas unless
# switched on, recreated because its volume of profiles is ReadWriteOnce.
DIAGNOSTIC = {"api-profiler"}


# A service line of the compose file: its name, and the anchor of a definition that others reuse (`worker: &worker`).
SERVICE_LINE = r"^  ([a-z][a-z-]*):(?: &[a-z-]+)?\s*$"


def compose_services():
    text = (REPO / "infra/docker-compose.yml").read_text()
    block = text.split("\nservices:\n", 1)[1].split("\nvolumes:\n", 1)[0]
    return re.findall(SERVICE_LINE, block, re.M)


def compose_service(service):
    text = (REPO / "infra/docker-compose.yml").read_text()
    return re.search(rf"^  {service}:(?: &[a-z-]+)?\n(.*?)(?={SERVICE_LINE}|\Z)", text, re.M | re.S).group(0)


def messenger_transports():
    config = (REPO / "apps/api/config/packages/messenger.yaml").read_text()
    block = config.split("        transports:\n", 1)[1].split("        routing:", 1)[0]
    return set(re.findall(r"^            ([a-z_]+):\n", block, re.M))


def consumed_transports(commands):
    """The transports (with repetitions) the command lines of `messenger:consume` name."""
    return [word for command in commands for word in command[3:] if not word.startswith("--")]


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
        self.assertEqual(STATEFUL | STATELESS, names - VERSION_JOBS - DIAGNOSTIC)

    def test_services_exist_for_the_compose_names(self):
        services = {s["metadata"]["name"] for s in of_kind("ci", "Service")}
        self.assertEqual(set(), (STATEFUL | STATELESS) - set(WORKERS) - services)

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
        self.assertEqual(STATELESS | DIAGNOSTIC, set(found))
        for name, deployment in found.items():
            if name in DIAGNOSTIC:
                self.assertEqual(0, deployment["spec"]["replicas"], name)
                continue
            if name in ("worker-indexing", "store"):
                continue  # their replicas are values of the chart (tests/test_indexing.py, StoreCacheTest)
            self.assertEqual(1, deployment["spec"]["replicas"], name)

    def test_the_diagnostic_api_runs_the_environment_profiler_with_the_env_of_api(self):
        # APP_ENV comes from a replacement in the text of the env of api: a change of that text must not leave it prod.
        for case in ("prod", "ci"):
            found = by_logical(case, "Deployment")
            api, profiler = (containers(found[name])[0] for name in ("api", "api-profiler"))
            names = [e["name"] for e in profiler["env"]]
            self.assertEqual(1, names.count("APP_ENV"), case)
            self.assertEqual("profiler", env_of(profiler)["APP_ENV"], case)
            # Only port-forward reaches it, never the proxy in front of the cluster: it trusts no header with the address of the client.
            expected = {k: v for k, v in env_of(api).items() if k != "CLIENT_IP_HEADER"}
            self.assertEqual({**expected, "APP_ENV": "profiler", "PROFILER_DIR": "/var/profiler/symfony",
                              "DIAGNOSTIC_FROM": "127.0.0.1/8 ::1"}, env_of(profiler), case)

    def test_keycloak_is_recreated_and_every_other_deployment_never_loses_capacity(self):
        # Keycloak does not support two versions on one database (its schema migrates at the start), so its old pod
        # stops before the new one starts; the other Deployments keep the old pod until the new one is ready.
        for case in ("prod", "ci"):
            found = by_logical(case, "Deployment")
            self.assertIn("keycloak", found, case)
            for name, deployment in found.items():
                strategy = deployment["spec"]["strategy"]
                if name == "keycloak" or name in DIAGNOSTIC:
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
        self.assertEqual({"api", "store", "admin", "elasticsearch", "profiler"}, {image.split("/")[-1].split(":")[0] for image in own})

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
        for name in ("api", "worker", "worker-commands", "worker-indexing", "store", "store-checkout", "admin"):
            app = "api" if name.startswith("worker") else "store" if name == "store-checkout" else name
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
        for name in WORKERS:
            compose = json.loads(re.search(r"^    command: (\[.*\])$", compose_service(name), re.M).group(1))
            container = containers(by_logical("prod", "Deployment")[name])[0]
            self.assertEqual(["php", *compose], container["command"], name)
            self.assertEqual(["php", *compose], containers(by_logical("ci", "Deployment")[name])[0]["command"], name)
            # The probe waits for PID 1 to be this very consumer: the same command line, up to the last limit.
            probe = container["readinessProbe"]["exec"]["command"][-1]
            self.assertIn(f"grep -q '^php {' '.join(compose)}'", probe, name)
            # The healthcheck of compose waits for the same line.
            self.assertIn(f"grep -q '^php {' '.join(compose)}'", compose_service(name), name)

    def test_the_workers_consume_every_transport_but_failed(self):
        """A transport of messenger.yaml that no worker consumes would never be handled: the test fails for it, in the chart and in compose."""
        transports = messenger_transports()
        self.assertLessEqual(
            {"outbox", "events", "scheduled", "payment_simulator", "promotions", "jobs", "indexing", "indexing_finalize", "failed"}, transports
        )
        for case in ("prod", "ci"):
            commands = [containers(by_logical(case, "Deployment")[name])[0]["command"] for name in WORKERS]
            for command in commands:
                self.assertEqual(["php", "bin/console", "messenger:consume"], command[:3], case)
            consumed = consumed_transports(commands)
            self.assertEqual(set(), transports - {"failed"} - set(consumed), case)
            self.assertEqual(sorted(transports - {"failed"}), sorted(consumed), case)
        # compose: the same transports, each by one worker.
        compose = [["php", *json.loads(re.search(r"^    command: (\[.*\])$", compose_service(name), re.M).group(1))] for name in WORKERS]
        for command in compose:
            self.assertEqual(["php", "bin/console", "messenger:consume"], command[:3])
        self.assertEqual(sorted(transports - {"failed"}), sorted(consumed_transports(compose)))

    def test_a_transport_that_no_worker_consumes_is_found(self):
        """The negative case of the test above: the helper names a transport without a consumer, and a transport two workers consume twice."""
        commands = [["php", "bin/console", "messenger:consume", "outbox", "events", "--time-limit=86400"]]
        self.assertEqual({"orphan"}, {"outbox", "events", "orphan"} - set(consumed_transports(commands)))
        twice = commands + [["php", "bin/console", "messenger:consume", "events", "--time-limit=86400"]]
        self.assertEqual(["events", "events", "outbox"], sorted(consumed_transports(twice)))

    def test_the_indexing_worker_takes_the_finalization_first_and_the_commands_worker_leaves_indexing_alone(self):
        for case in ("prod", "ci"):
            deployments = by_logical(case, "Deployment")
            indexing = deployments["worker-indexing"]
            words = [w for w in containers(indexing)[0]["command"][3:] if not w.startswith("--")]
            # The Postgres transport first: after every message the worker starts from the first transport, so a finalization
            # never waits behind the batches of the queue.
            self.assertEqual(["indexing_finalize", "indexing"], words, case)
            commands = [w for w in containers(deployments["worker-commands"])[0]["command"][3:] if not w.startswith("--")]
            self.assertEqual(["payment_simulator", "scheduled", "promotions", "jobs"], commands, case)
            events = [w for w in containers(deployments["worker"])[0]["command"][3:] if not w.startswith("--")]
            self.assertEqual(["outbox", "events"], events, case)
            # It needs the broker, like the events worker.
            self.assertEqual({"migrate", "rabbitmq"}, set(waits_for(indexing)), case)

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

    def test_all_workers_stop_by_themselves_after_a_day_or_at_192_megabytes(self):
        for case in ("prod", "ci"):
            for name in WORKERS:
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

    def violations_of(self, scenario):
        """prod and prod-indexing (prod with eight replicas of worker-indexing, the most a rebuild scales them to,
        docs/features/async-indexing/spec.md, criterion 12), each fault with its case."""
        return [f"{case}: {v}" for case in ("prod", "prod-indexing") for v in budget.violations(docs(case), monitoring_budget(), scenario)]

    def test_prod_fits_the_server(self):
        """The rule of the node (tests/budget.py: Z1 and D1) in the scenario `ordinary`: the requests of the memory of the steady pods of
        the shop, of the application monitoring (Alloy, its operator, kube-state-metrics, node-exporter) and of the CronJobs that can run at
        once, the system and the reserve of the node in the memory of the node; the requests of CPU up to 7 vCPU; every limit between its
        request and what the node gives the pods; what the configuration of Postgres, Redis, Varnish and the JVMs needs."""
        monitoring_cpu, monitoring_memory = monitoring_budget()
        self.assertGreater(monitoring_cpu, 0)
        self.assertGreater(monitoring_memory, 0)
        self.assertFits(self.violations_of("ordinary"))

    def test_prod_fits_the_server_while_the_shop_is_reindexed(self):
        """The scenario `reindex`: ordinary and the Job of make reindex, the shop open."""
        self.assertFits(self.violations_of("reindex"))

    def test_prod_fits_the_server_while_the_generator_runs(self):
        """The scenario `generator`: ordinary and the generator of the demo data; the shop is closed then, but its pods run on."""
        self.assertFits(self.violations_of("generator"))

    def test_prod_fits_the_server_during_a_deployment(self):
        """The scenarios `deployment wave N`: ordinary, the Jobs of a version of one wave in parallel and the maxSurge pods of the
        Deployments of that wave."""
        self.assertFits(self.violations_of("deployment"))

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

    def assertCaught(self, change, fragment):
        base = budget.violations(docs("prod"), monitoring_budget())
        broken = budget.violations(budget.faulty(docs("prod"), change), monitoring_budget())
        new = [v for v in broken if v not in base]
        self.assertTrue(any(fragment in v for v in new), f"no new violation with '{fragment}': {new}")
        return new

    def test_a_limit_below_the_request(self):
        def change(copy):
            budget.containers(budget.find(copy, "Deployment", "api"))[0]["resources"]["limits"]["memory"] = "128Mi"
        self.assertCaught(change, "api (api): the memory limit 0.12 GiB is below the request")

    def test_the_limits_may_sum_above_the_node(self):
        """The overcommit of the limits is allowed (D1): limits of the steady pods far above the node, each below what the node gives the
        pods, are no fault."""
        def change(copy):
            for kind, service in (("Deployment", "worker"), ("Deployment", "store"), ("StatefulSet", "postgres")):
                budget.containers(budget.find(copy, kind, service))[0]["resources"]["limits"]["memory"] = "12Gi"
        broken = budget.violations(budget.faulty(docs("prod"), change), monitoring_budget())
        self.assertEqual(budget.violations(docs("prod"), monitoring_budget()), broken)

    def test_a_limit_above_what_the_node_gives_the_pods(self):
        def change(copy):
            budget.containers(budget.find(copy, "StatefulSet", "elasticsearch"))[0]["resources"]["limits"]["memory"] = "20Gi"
        self.assertCaught(change, "StatefulSet elasticsearch: the memory limit 20.00 GiB is above what the node gives the pods")

    def test_the_requests_above_the_memory_of_the_node_name_the_services_and_the_sum(self):
        def change(copy):
            resources = budget.containers(budget.find(copy, "StatefulSet", "elasticsearch"))[0]["resources"]
            resources["requests"]["memory"] = resources["limits"]["memory"] = "16Gi"
        new = self.assertCaught(change, "exceed the memory of the node")
        message = next(v for v in new if "exceed the memory of the node" in v)
        self.assertIn("the requests of the memory", message)
        self.assertIn("elasticsearch 16.00 GiB", message)
        self.assertIn("= ", message)

    def test_replicas_are_counted(self):
        def change(copy):
            budget.find(copy, "Deployment", "api")["spec"]["replicas"] = 30
        self.assertCaught(change, "api 15.00 GiB")

    def test_a_pod_without_a_limit_is_not_left_out(self):
        def change(copy):
            extra = budget.copy.deepcopy(budget.find(copy, "Deployment", "mailpit"))
            extra["metadata"]["name"] = extra["metadata"]["labels"]["app.kubernetes.io/name"] = "extra"
            budget.containers(extra)[0]["resources"] = {"requests": {"cpu": "10m", "memory": "16Mi"}}
            copy.append(extra)
        self.assertCaught(change, "extra (mailpit): no memory limit")

    def test_a_sidecar_is_counted_and_every_container_needs_a_limit(self):
        def sidecar(copy):
            budget.containers(budget.find(copy, "Deployment", "store")).append(
                {"name": "sidecar", "image": "x", "resources": {"requests": {"cpu": "1m", "memory": "9Gi"}, "limits": {"memory": "9Gi"}}})
        self.assertCaught(sidecar, "exceed the memory of the node")

        def unlimited(copy):
            budget.containers(budget.find(copy, "Deployment", "store")).append(
                {"name": "sidecar", "image": "x", "resources": {"requests": {"cpu": "1m", "memory": "1Mi"}}})
        self.assertCaught(unlimited, "store (sidecar): no memory limit")

        def init(copy):
            spec = budget.pod_spec(budget.find(copy, "Deployment", "store"))
            spec["initContainers"] = [{"name": "wait", "image": "x", "resources": {"requests": {"cpu": "1m", "memory": "1Mi"}}}]
        self.assertCaught(init, "store (wait): no memory limit")

        def big_init(copy):
            spec = budget.pod_spec(budget.find(copy, "Deployment", "store"))
            spec["initContainers"] = [{"name": "wait", "image": "x", "resources": {"requests": {"cpu": "1m", "memory": "9Gi"}, "limits": {"memory": "9Gi"}}}]
        # Two replicas of store in prod, so the pod of 9 GiB counts twice.
        self.assertCaught(big_init, "store 18.00 GiB")

    def test_a_native_sidecar_counts_with_the_containers(self):
        """An init container with restartPolicy Always runs on next to the containers (backup-verify has one): Kubernetes adds it to their
        sum, so a sidecar of 10Gi next to a container of 10Gi is a pod of 20Gi."""
        def change(copy):
            store = budget.find(copy, "Deployment", "store")
            budget.containers(store)[0]["resources"]["limits"]["memory"] = "10Gi"
            budget.pod_spec(store)["initContainers"] = [{"name": "proxy", "image": "x", "restartPolicy": "Always",
                                                         "resources": {"requests": {"cpu": "1m", "memory": "1Mi"}, "limits": {"memory": "10Gi"}}}]
        self.assertCaught(change, "Deployment store: the memory limit 20.00 GiB is above what the node gives the pods")

    def test_the_cpu_of_cronjobs_counts_in_its_own_busiest_minute(self):
        """A CronJob at 12:03 with much CPU and little memory: the minute with the most memory of the CronJobs is 00:20 (sitemap-cut with the CronJobs of every five minutes), the CPU of 12:03
        still counts."""
        def change(copy):
            noon = budget.copy.deepcopy(budget.find(copy, "CronJob", "queue-check"))
            noon["metadata"]["name"] = noon["metadata"]["labels"]["app.kubernetes.io/name"] = "noon"
            noon["spec"]["schedule"] = "3 12 * * *"
            budget.containers(noon)[0]["resources"] = {"requests": {"cpu": "3", "memory": "1Mi"}, "limits": {"memory": "64Mi"}}
            copy.append(noon)
        self.assertCaught(change, "scenario ordinary (steady pods and monitoring, and the CronJobs of 00:20 that run at once): the requests of CPU")

    def test_an_init_container_counts_in_every_kind_of_pod(self):
        """The probes of the review: an init container of 9Gi in a Deployment (admin) and in a StatefulSet (redis)."""
        def init(kind, service):
            def change(copy):
                spec = budget.pod_spec(budget.find(copy, kind, service))
                spec["initContainers"] = [{"name": "work", "image": "x", "resources": {"requests": {"cpu": "1m", "memory": "9Gi"}, "limits": {"memory": "9Gi"}}}]
            return change
        self.assertCaught(init("Deployment", "admin"), "scenario ordinary")
        self.assertCaught(init("Deployment", "admin"), "admin 9.00 GiB")
        self.assertCaught(init("StatefulSet", "redis"), "redis 9.00 GiB")

    def test_a_cronjob_of_the_ordinary_work_counts_with_its_request(self):
        """The probe of the review: queue-check at 9Gi."""
        def change(copy):
            resources = budget.containers(budget.find(copy, "CronJob", "queue-check"))[0]["resources"]
            resources["requests"]["memory"] = resources["limits"]["memory"] = "9Gi"
        new = self.assertCaught(change, "queue-check 9.00 GiB")
        self.assertTrue(any(v.startswith("scenario ordinary") for v in new), new)

    def test_a_version_job_counts_in_the_scenario_of_its_wave(self):
        """The probe of the review: migrate at 9Gi, with the other Jobs of wave 0 and the Deployments that roll."""
        def change(copy):
            resources = budget.containers(budget.find(copy, "Job", "migrate"))[0]["resources"]
            resources["requests"]["memory"] = resources["limits"]["memory"] = "9Gi"
        new = self.assertCaught(change, "migrate 9.00 GiB")
        self.assertTrue(any(v.startswith("scenario deployment wave 0") and "garage-init" in v for v in new), new)

    def test_the_deployments_that_roll_at_once_count_with_their_surge(self):
        def change(copy):
            budget.find(copy, "Deployment", "api")["spec"]["strategy"]["rollingUpdate"]["maxSurge"] = 20
        new = self.assertCaught(change, "api (surge) 10.00 GiB")
        self.assertTrue(any(v.startswith("scenario deployment wave 1") for v in new), new)

    def test_the_reindex_counts_with_its_request(self):
        """The probe of the review: the Job of make reindex at 9Gi."""
        def change(copy):
            resources = budget.containers(budget.find(copy, "CronJob", "reindex"))[0]["resources"]
            resources["requests"]["memory"] = resources["limits"]["memory"] = "9Gi"
        new = self.assertCaught(change, "reindex 9.00 GiB")
        self.assertTrue(any(v.startswith("scenario reindex") for v in new), new)
        self.assertFalse([v for v in new if v.startswith("scenario generator") and "reindex 9.00 GiB" in v], new)

    def test_the_cronjobs_that_run_at_once_follow_their_schedules(self):
        """backup (03:00, two hours) and backup-verify (05:00) follow each other: one counts, not both; at the minute 0 the checks overlap."""
        monitoring = monitoring_budget()
        plan = budget.Plan(docs("prod-backup"), monitoring)
        for cron in plan.crons:
            cron["minutes"] = budget.cron_minutes(cron["doc"])
        by_label = {c["label"]: c["minutes"] for c in plan.crons}
        self.assertFalse(by_label["backup"] & by_label["backup-verify"])
        self.assertTrue(by_label["backup"] & by_label["queue-check"])
        self.assertEqual({0, 5, 10}, set(budget.cron_starts("*/5 0 * * *")[:3]))
        self.assertEqual([0, 120], budget.cron_starts("0 0,2 * * *"))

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
        self.assertCaught(change, "queue-check: its Jobs may run in parallel")

    def test_the_requests_of_cpu(self):
        def change(copy):
            budget.containers(budget.find(copy, "StatefulSet", "elasticsearch"))[0]["resources"]["requests"]["cpu"] = "6"
        self.assertCaught(change, "scenario ordinary")

    def test_the_generator_counts_with_its_request_and_only_in_its_scenario(self):
        def change(copy):
            resources = budget.containers(budget.find(copy, "CronJob", "demo-data"))[0]["resources"]
            resources["requests"]["memory"] = resources["limits"]["memory"] = "9Gi"
        broken = budget.faulty(docs("prod"), change)
        generator = budget.violations(broken, monitoring_budget(), "generator")
        self.assertTrue(any("exceed the memory" in v and "demo-data 9.00 GiB" in v for v in generator), generator)
        for scenario in ("ordinary", "reindex", "deployment"):
            self.assertFalse([v for v in budget.violations(broken, monitoring_budget(), scenario) if "demo-data" in v], scenario)

    def test_a_second_object_with_the_label_of_a_service_is_judged_on_its_own(self):
        """A Deployment that carries the label of another one does not hide behind it (the services are told apart by kind and object)."""
        def change(copy):
            extra = budget.copy.deepcopy(budget.find(copy, "Deployment", "worker"))
            extra["metadata"]["name"] = "elasticsearch-extra"
            extra["metadata"]["labels"]["app.kubernetes.io/name"] = "elasticsearch"
            copy.append(extra)
        self.assertCaught(change, "elasticsearch: no -Xmx in its Java options")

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
            container(copy)["args"] = ["redis-server", "--maxmemory", "600mb", "--maxmemory-policy", "noeviction"]
        self.assertCaught(small, "redis: the limit")

        def later_flag(copy):
            container(copy)["args"] = ["redis-server", "--maxmemory", "128mb", "--maxmemory-policy", "noeviction", "--maxmemory-policy", "allkeys-lru"]
        self.assertCaught(later_flag, "redis: the policy is not noeviction")

        def later_size(copy):
            container(copy)["args"] = ["redis-server", "--maxmemory", "128mb", "--maxmemory-policy", "noeviction", "--maxmemory", "900mb"]
        self.assertCaught(later_size, "redis: the limit")

    def test_the_cache_redis_evicts_keeps_nothing_on_a_disk_and_its_request_holds_maxmemory(self):
        def container(copy):
            return budget.containers(budget.find(copy, "Deployment", "redis-cache"))[0]

        def args(*extra):
            return ["redis-server", "--maxmemory", "256mb", "--maxmemory-policy", "allkeys-lru", "--save", "", "--appendonly", "no", *extra]

        def without(copy):
            container(copy)["args"] = ["redis-server", "--maxmemory-policy", "allkeys-lru", "--save", "", "--appendonly", "no"]
        self.assertCaught(without, "redis-cache: no --maxmemory")

        def keeping(copy):
            container(copy)["args"] = args("--maxmemory-policy", "noeviction")
        self.assertCaught(keeping, "redis-cache: the policy is not allkeys-lru")

        def saving(copy):
            container(copy)["args"] = args("--save", "3600 1")
        self.assertCaught(saving, "redis-cache: it keeps the cache on a disk")

        def appending(copy):
            container(copy)["args"] = args("--appendonly", "yes")
        self.assertCaught(appending, "redis-cache: it keeps the cache on a disk")

        def without_save(copy):
            container(copy)["args"] = ["redis-server", "--maxmemory", "256mb", "--maxmemory-policy", "allkeys-lru", "--appendonly", "no"]
        self.assertCaught(without_save, "redis-cache: it keeps the cache on a disk")

        def larger(copy):
            container(copy)["args"] = args("--maxmemory", "512mb")
        self.assertCaught(larger, "redis-cache: the request")

        def small_limit(copy):
            container(copy)["resources"]["limits"]["memory"] = "300Mi"
        self.assertCaught(small_limit, "redis-cache: the limit")

    def test_the_cache_of_varnish_is_held_by_its_request(self):
        def change(copy):
            budget.containers(budget.find(copy, "Deployment", "varnish"))[0]["resources"]["requests"]["memory"] = "64Mi"
        self.assertCaught(change, "varnish: the request 0.06 GiB is below VARNISH_SIZE")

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
        self.assertEqual(16, self.api_threads())

    def test_the_threads_of_frankenphp_are_the_api_share_of_the_budget_of_the_connections(self):
        """Every thread of the API keeps a persistent connection to PostgreSQL (docs/features/api-runtime/spec.md, R5, P6): the share
        of the API in the budget comment of values.yaml is num_threads, and nothing lets the pool grow past it."""
        budget = re.search(r"# The budget of the connections .*?: the API (\d+) ", (REPO / "infra/k8s/charts/shop/values.yaml").read_text(), re.S)
        self.assertIsNotNone(budget, "values.yaml has no budget of the connections with the share of the API")
        self.assertEqual(self.api_threads(), int(budget.group(1)))
        caddyfile = (REPO / "apps/api/docker/frankenphp/Caddyfile").read_text()
        self.assertNotIn("max_threads", caddyfile, "max_threads would let the API hold more connections than the budget says")

    def api_threads(self):
        caddyfile = (REPO / "apps/api/docker/frankenphp/Caddyfile").read_text()
        block = re.search(r"^\tfrankenphp \{\n(.*?)^\t\}", caddyfile, re.M | re.S)
        self.assertIsNotNone(block, "the global block of the Caddyfile has no `frankenphp { ... }`")
        threads = re.search(r"(?m)^\t\tnum_threads (\d+)$", block.group(1))
        self.assertIsNotNone(threads, "the Caddyfile has no num_threads")
        return int(threads.group(1))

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
        # Both start the server with the password of their secret (tests/test_secrets.py, RedisPasswordTest), then the settings.
        match = re.search(r"^    command: (\[.*\])$", compose_service("redis"), re.M)
        self.assertIsNotNone(match, "the redis of compose has no command")
        command = json.loads(match.group(1))
        self.assertEqual(["sh", "-c"], command[:2])
        start = 'exec docker-entrypoint.sh redis-server --requirepass "$$REDIS_PASSWORD" '
        self.assertIn(start, command[2])
        expected = command[2][command[2].index(start) + len(start):].split(" ")
        self.assertEqual(["--maxmemory", "512mb", "--maxmemory-policy", "noeviction"], expected)
        for case in self.CASES:
            with self.subTest(case=case):
                self.assertEqual(
                    ["redis-server", "--requirepass", "$(REDISCLI_AUTH)", *expected],
                    containers(by_logical(case, "StatefulSet")["redis"])[0].get("args"))

    def test_the_cache_redis_is_the_same_in_the_chart_and_in_compose(self):
        match = re.search(r"^    command: (\[.*\])$", compose_service("redis-cache"), re.M)
        self.assertIsNotNone(match, "the redis-cache of compose has no command")
        expected = json.loads(match.group(1))
        self.assertEqual(
            ["redis-server", "--maxmemory", "256mb", "--maxmemory-policy", "allkeys-lru", "--save", "", "--appendonly", "no"], expected)
        for case in self.CASES:
            with self.subTest(case=case):
                self.assertEqual(expected, containers(by_logical(case, "Deployment")["redis-cache"])[0].get("args"))


class StoreCacheTest(unittest.TestCase):
    """The ISR cache of the store is shared by its replicas in the cache Redis (docs/features/product-page/spec.md, "Cache ISR"):
    both Deployments of the store read it, never the Redis of the sessions, and prod runs two replicas of store."""

    def test_both_deployments_of_the_store_keep_the_cache_in_the_cache_redis(self):
        for case in ("prod", "ci", "load"):
            for name in ("store", "store-checkout"):
                with self.subTest(case=case, name=name):
                    env = env_of(containers(by_logical(case, "Deployment")[name])[0])
                    self.assertEqual("redis://redis-cache:6379", env.get("REDIS_CACHE_URL"))
                    self.assertEqual("redis://redis:6379", env.get("REDIS_URL"))

    def test_prod_and_load_run_two_replicas_of_store_and_one_of_store_checkout(self):
        expected = {"prod": 2, "load": 2, "ci": 1}
        for case, replicas in expected.items():
            with self.subTest(case=case):
                deployments = by_logical(case, "Deployment")
                self.assertEqual(replicas, deployments["store"]["spec"]["replicas"])
                self.assertEqual(1, deployments["store-checkout"]["spec"]["replicas"])

    def test_the_cache_redis_has_no_volume(self):
        for case in ("prod", "ci"):
            with self.subTest(case=case):
                self.assertNotIn("volumes", pod_spec(by_logical(case, "Deployment")["redis-cache"]))
