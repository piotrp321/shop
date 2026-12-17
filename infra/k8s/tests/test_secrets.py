import copy
import unittest

from support import REPO, WORKLOADS, by_logical, containers, init_env_keys, logical, name, of_kind, pod_spec

SECRET = "shop-secrets"
# The keys of the secret of the stack each container reads (security audit 2026-12-02, SA-05; shop.secretEnv). The containers of the
# images of the api (api, profiler) read the keys of the api; every other container reads the keys of this table, and none at all
# when it is not there.
API = {
    "SHOP_DB_PASSWORD", "RABBITMQ_DEFAULT_PASS", "GARAGE_ACCESS_KEY_ID", "GARAGE_SECRET_ACCESS_KEY", "IMGPROXY_KEY", "IMGPROXY_SALT",
    "VARNISH_PURGE_SECRET", "PAYMENT_DEMO_TRANSFER_WEBHOOK_SECRET",
    "PAYMENT_DEMO_CARD_WEBHOOK_SECRET", "REDIS_API_PASSWORD", "ELASTICSEARCH_PASSWORD",
}
# The step of the accounts of the generator logs in to Keycloak as its administrator; the CronJob order-expiry (the commands
# forget-deleted-accounts) asks the realm shop with the client shop-accounts, whose only role is view-users.
DEMO_DATA = API | {"KC_BOOTSTRAP_ADMIN_PASSWORD", "BACKOFFICE_API_CLIENT_SECRET"}
ORDER_EXPIRY = API | {"KEYCLOAK_ACCOUNTS_CLIENT_SECRET"}
# The API and imgproxy have a key of Garage each (imgproxy only reads the product images), and the API and the store a user of
# Redis each: no container reads the key or the password of another one.
GARAGE_KEYS = {"GARAGE_ACCESS_KEY_ID", "GARAGE_SECRET_ACCESS_KEY"}
IMGPROXY_GARAGE_KEYS = {"IMGPROXY_GARAGE_ACCESS_KEY_ID", "IMGPROXY_GARAGE_SECRET_ACCESS_KEY"}
STORE = {"STORE_CLIENT_SECRET", "STORE_SESSION_SECRET", "REDIS_STORE_PASSWORD"}
KEYS = {
    ("postgres", "postgres"): {"POSTGRES_PASSWORD", "SHOP_DB_PASSWORD", "KEYCLOAK_DB_PASSWORD", "EXPORTER_DB_PASSWORD"},
    ("migrate", "postgres-setup"): {"POSTGRES_PASSWORD", "EXPORTER_DB_PASSWORD"},
    ("migrate", "wait-for-elasticsearch"): {"ELASTICSEARCH_PASSWORD"},
    ("rabbitmq", "rabbitmq"): {"RABBITMQ_DEFAULT_PASS"},
    # Redis takes connections only with a password (security audit 2026-12-02, H3): the server, which defines its users.
    ("redis", "redis"): {"REDIS_PASSWORD", "REDIS_API_PASSWORD", "REDIS_STORE_PASSWORD"},
    ("keycloak", "keycloak"): {"KEYCLOAK_DB_PASSWORD", "KC_BOOTSTRAP_ADMIN_PASSWORD"},
    ("keycloak-config", "keycloak-config"): {"KC_BOOTSTRAP_ADMIN_PASSWORD", "STORE_CLIENT_SECRET", "BACKOFFICE_API_CLIENT_SECRET", "PANEL_TEST_PASSWORD", "KEYCLOAK_ACCOUNTS_CLIENT_SECRET"},
    ("elasticsearch", "elasticsearch"): {"ELASTIC_PASSWORD", "ELASTICSEARCH_PASSWORD", "ELASTICSEARCH_EXPORTER_PASSWORD"},
    # The Deployment api manages the staff accounts in Keycloak (docs/features/admin-totp/spec.md), and the two runs of
    # bin/seed-demo (the Jobs initialize and demo-data) create the demo staff there: not the workers, other CronJobs or
    # the profiler of the same image.
    ("api", "api"): API | {"BACKOFFICE_API_CLIENT_SECRET"},
    ("initialize", "initialize"): API | {"BACKOFFICE_API_CLIENT_SECRET"},
    ("garage", "garage"): {"GARAGE_RPC_SECRET", "GARAGE_ADMIN_TOKEN"},
    ("garage-init", "garage-init"): {"GARAGE_RPC_SECRET", "GARAGE_ADMIN_TOKEN"} | GARAGE_KEYS | IMGPROXY_GARAGE_KEYS,
    ("imgproxy", "wait-for-garage-init"): {"GARAGE_ADMIN_TOKEN", "IMGPROXY_GARAGE_ACCESS_KEY_ID"},
    ("imgproxy", "imgproxy"): {"IMGPROXY_KEY", "IMGPROXY_SALT"} | IMGPROXY_GARAGE_KEYS,
    ("store", "store"): STORE,
    ("store-checkout", "store-checkout"): STORE,
    ("varnish", "varnish"): {"VARNISH_PURGE_SECRET"},
    ("demo-data", "demo-data"): DEMO_DATA,
    ("order-expiry", "order-expiry"): ORDER_EXPIRY,
}


def secret_keys(container):
    return {
        e["valueFrom"]["secretKeyRef"]["key"]
        for e in container.get("env", [])
        if e.get("valueFrom", {}).get("secretKeyRef", {}).get("name") == SECRET
    }


def expected_keys(workload, container):
    key = (logical(workload), container["name"])
    if key in KEYS:
        return KEYS[key]
    image = container["image"].split("@")[0].rsplit(":", 1)[0]
    return API if image.endswith(("/api", "/profiler")) else set()


class SecretsTest(unittest.TestCase):
    def test_secret_template_has_every_key_of_init_env(self):
        secrets = [s for s in of_kind("ci", "Secret") if name(s) == "shop-secrets"]
        self.assertEqual(1, len(secrets))
        missing = sorted(set(init_env_keys()) - set(secrets[0].get("stringData", {})))
        self.assertEqual([], missing, "keys of infra/scripts/init-env.sh missing from the secret template")

    def test_init_env_keys_are_read(self):
        keys = init_env_keys()
        self.assertIn("POSTGRES_PASSWORD", keys)
        self.assertIn("PAYMENT_DEMO_CARD_WEBHOOK_SECRET", keys)
        self.assertIn("EXPORTER_DB_PASSWORD", keys)
        self.assertIn("REDIS_PASSWORD", keys)
        self.assertGreaterEqual(len(keys), 20)

    def test_prod_does_not_render_the_secret(self):
        self.assertEqual([], of_kind("prod", "Secret"))
        self.assertIn(SECRET, [name(s) for s in of_kind("ci", "Secret")])

    def test_every_container_reads_only_the_keys_it_uses(self):
        """Security audit 2026-12-02, SA-05: no container gets the whole secret (envFrom), each reads its keys one by one."""
        for case in ("prod", "ci", "load"):
            for workload in of_kind(case, *WORKLOADS):
                spec = pod_spec(workload)
                for container in spec["containers"] + spec.get("initContainers", []):
                    where = f"{case} {logical(workload)}/{container['name']}"
                    self.assertEqual([], [s for s in container.get("envFrom", []) if "secretRef" in s], where)
                    self.assertEqual(expected_keys(workload, container), secret_keys(container), where)

    def test_only_keycloak_its_config_and_the_generator_read_the_admin_password(self):
        """The administrator of the realm master (D4 of docs/features/cluster-isolation): no other pod, in particular not order-expiry."""
        readers = set()
        for workload in of_kind("ci", *WORKLOADS):
            spec = pod_spec(workload)
            for container in spec["containers"] + spec.get("initContainers", []):
                if "KC_BOOTSTRAP_ADMIN_PASSWORD" in secret_keys(container):
                    readers.add((logical(workload), container["name"]))
        self.assertEqual({("keycloak", "keycloak"), ("keycloak-config", "keycloak-config"), ("demo-data", "demo-data")}, readers)

    def test_a_container_that_reads_a_key_it_does_not_use_is_found(self):
        workload = by_logical("ci", "Deployment")["store"]
        store = copy.deepcopy(containers(workload)[0])
        store["env"].append({"name": "SHOP_DB_PASSWORD", "valueFrom": {"secretKeyRef": {"name": SECRET, "key": "SHOP_DB_PASSWORD"}}})
        self.assertNotEqual(expected_keys(workload, store), secret_keys(store))

    def test_the_table_names_only_keys_of_the_secret(self):
        keys = set(init_env_keys())
        for container, expected in KEYS.items():
            self.assertLessEqual(expected, keys, container)
        self.assertLessEqual(API | DEMO_DATA | ORDER_EXPIRY, keys)

    def test_ci_secret_values_are_plain_and_not_empty(self):
        for secret in of_kind("ci", "Secret"):
            for key, value in secret["stringData"].items():
                self.assertTrue(value, f"{name(secret)}/{key}")


class RedisPasswordTest(unittest.TestCase):
    """Redis of the sessions and the limiters takes no command before AUTH (security audit 2026-12-02, H3: a pod that reaches
    redis:6379 could write the sessions of the store and the cache of the limiters). redis-cli reads the password from REDISCLI_AUTH,
    never from -a on its command line, and answers PING with an error and exit code 0 when it is wrong: the probes look for PONG."""

    def test_the_server_requires_the_password_of_the_secret(self):
        for case in ("prod", "ci"):
            redis = containers(by_logical(case, "StatefulSet")["redis"])[0]
            env = {e["name"]: e for e in redis["env"]}
            self.assertEqual({"name": SECRET, "key": "REDIS_PASSWORD"}, env["REDISCLI_AUTH"]["valueFrom"]["secretKeyRef"], case)
            args = redis["args"]
            self.assertEqual("$(REDISCLI_AUTH)", args[args.index("--requirepass") + 1], case)
            self.assertEqual(["sh", "-c", "redis-cli ping | grep -qx PONG"], redis["readinessProbe"]["exec"]["command"], case)

    def test_compose_requires_the_password_of_env_local(self):
        from test_workloads import compose_service
        service = compose_service("redis")
        self.assertIn("    env_file:\n      - path: ./.env.local\n        required: true\n", service)
        self.assertIn('exec docker-entrypoint.sh redis-server --requirepass \\"$$REDIS_PASSWORD\\"', service)
        self.assertIn('REDISCLI_AUTH=\\"$$REDIS_PASSWORD\\" redis-cli ping | grep -qx PONG', service)
        # Never interpolated by compose ($$ is the shell of the container).
        self.assertNotRegex(service, r"(?<!\$)\$\{?REDIS_[A-Z_]*PASSWORD")
        # An empty value would start Redis without a password (--requirepass "") or with a user of an empty one, and its
        # healthcheck would pass.
        for key in ("REDIS_PASSWORD", "REDIS_API_PASSWORD", "REDIS_STORE_PASSWORD"):
            self.assertRegex(service, rf'\\"\$\${{{key}:\?{key} of \.env\.local is empty}}\\" .*&& exec docker-entrypoint\.sh', key)


def acl_users(arguments):
    """The users (ACL) a list of arguments of redis-server defines: name => its rules."""
    users = {}
    for index, argument in enumerate(arguments):
        if argument == "--user":
            rules = []
            for rule in arguments[index + 2:]:
                if rule.startswith("--"):
                    break
                rules.append(rule)
            users[arguments[index + 1]] = rules
    return users


class RedisUsersTest(unittest.TestCase):
    """The API and the store are two users of Redis (ACL), each with a password and keys of its own: a pod that holds the
    password of one reads and writes nothing of the other (the sessions of the store hold the tokens of the customers), and
    neither runs an administrative or dangerous command (FLUSHALL, KEYS, CONFIG, ACL)."""

    USERS = {
        "api": ("REDIS_API_PASSWORD", ["~api:*"]),
        "store": ("REDIS_STORE_PASSWORD", ["~session:*", "~login:*", "~lock:refresh:*", "~login-rate:*"]),
    }
    COMMANDS = ["+@all", "-@admin", "-@dangerous"]

    def assert_users(self, arguments, password, where):
        users = acl_users(arguments)
        self.assertEqual(set(self.USERS), set(users), where)
        for user, (key, patterns) in self.USERS.items():
            self.assertEqual(["on", ">" + password(key), *patterns, *self.COMMANDS], users[user], f"{where} {user}")

    def test_the_chart_defines_the_two_users_with_their_keys(self):
        for case in ("prod", "ci"):
            redis = containers(by_logical(case, "StatefulSet")["redis"])[0]
            self.assert_users(redis["args"], lambda key: f"$({key})", case)

    def test_compose_defines_the_same_users(self):
        import json
        import re
        import shlex
        from test_workloads import compose_service
        command = json.loads(re.search(r"^    command: (\[.*\])$", compose_service("redis"), re.M).group(1))
        arguments = shlex.split(command[2].split("exec docker-entrypoint.sh ", 1)[1].replace("$$", "$"))
        self.assert_users(arguments, lambda key: f"${key}", "compose")

    def test_the_keys_of_the_store_are_the_ones_its_code_writes(self):
        sources = "".join(p.read_text() for p in (REPO / "apps/store/src/auth").glob("*.ts") if not p.name.endswith(".test.ts"))
        import re
        prefixes = set(re.findall(r"=> `([a-z:-]+:)\$\{", sources)) | set(re.findall(r"= `([a-z:-]+:)\$\{", sources))
        self.assertEqual({pattern[1:-1] for pattern in self.USERS["store"][1]}, prefixes)

    def test_the_api_connects_as_its_user_under_its_prefix(self):
        config = (REPO / "apps/api/config/packages/rate_limiter.yaml").read_text()
        import re
        dsns = re.findall(r"rate_limiter\.redis_dsn: '([^']+)'", config)
        self.assertEqual(2, len(dsns))
        for dsn in dsns:
            self.assertTrue(dsn.startswith("redis://api:%env(urlencode:REDIS_API_PASSWORD)%@"), dsn)
        self.assertIn("KEY_PREFIX = 'api:'", (REPO / "apps/api/src/Shared/Infrastructure/Http/RateLimitRedis.php").read_text())


class BrokerUserTest(unittest.TestCase):
    """The user of the applications in RabbitMQ is no administrator of the broker: a hook that runs once the broker listens
    leaves it the tag `management` (the queues and the alarms the probes read), in compose and in the chart alike, also on a
    volume whose user had the tag `administrator`."""

    TAG = 'rabbitmqctl -q set_user_tags "$RABBITMQ_DEFAULT_USER" management'

    def test_the_chart_takes_the_tag_administrator_away_after_every_start(self):
        for case in ("prod", "ci"):
            rabbitmq = containers(by_logical(case, "StatefulSet")["rabbitmq"])[0]
            script = rabbitmq["lifecycle"]["postStart"]["exec"]["command"][-1]
            self.assertTrue(script.rstrip().endswith(self.TAG), case)
            self.assertNotIn("administrator", script, case)

    def test_compose_runs_the_same_hook(self):
        from test_workloads import compose_service
        service = compose_service("rabbitmq")
        hook = service.split("    post_start:\n", 1)[1].split("    healthcheck:", 1)[0]
        # The stack of a developer also lets the user set policies: a test of the relay makes its queue reject publishes.
        self.assertIn(self.TAG.replace("$", "$$") + " policymaker\n", hook)
        self.assertNotIn("administrator", hook)
        self.assertIn("- user: rabbitmq", hook)


class GarageKeysTest(unittest.TestCase):
    """imgproxy has a key of Garage of its own that only reads the buckets of the product images; the key of the API (the
    only one that writes, and the one that reads the CSV files and the invoices) is not in its pod."""

    def test_the_key_of_imgproxy_only_reads_the_product_images(self):
        script = (REPO / "infra/garage/init.sh").read_text()
        grants = [line.strip() for line in script.splitlines() if "IMGPROXY_GARAGE_ACCESS_KEY_ID" in line and "bucket allow" in line]
        self.assertEqual(['product-images | product-images-test) g bucket allow --read "$bucket" --key "$IMGPROXY_GARAGE_ACCESS_KEY_ID" ;;'], grants)
        self.assertEqual((REPO / "infra/k8s/charts/shop/files/garage-init.sh").read_text(), script)

    def test_the_key_of_the_api_owns_only_the_buckets_whose_cors_it_sets(self):
        script = (REPO / "infra/garage/init.sh").read_text()
        grants = [line.strip() for line in script.splitlines() if '--key "$GARAGE_ACCESS_KEY_ID"' in line]
        self.assertEqual([
            'g bucket allow --read --write "$bucket" --key "$GARAGE_ACCESS_KEY_ID"',
            'exports | exports-test | imports | imports-test) g bucket allow --owner "$bucket" --key "$GARAGE_ACCESS_KEY_ID" ;;',
            '*) g bucket deny --owner "$bucket" --key "$GARAGE_ACCESS_KEY_ID" ;;',
        ], grants)

    def test_imgproxy_reads_garage_with_its_own_key(self):
        from test_workloads import compose_service
        mapping = 'AWS_ACCESS_KEY_ID="$IMGPROXY_GARAGE_ACCESS_KEY_ID" AWS_SECRET_ACCESS_KEY="$IMGPROXY_GARAGE_SECRET_ACCESS_KEY"'
        self.assertIn(mapping.replace("$", "$$"), compose_service("imgproxy"))
        for case in ("prod", "ci"):
            imgproxy = next(c for c in containers(by_logical(case, "Deployment")["imgproxy"]) if c["name"] == "imgproxy")
            self.assertIn(mapping, " ".join(imgproxy.get("command", []) + imgproxy.get("args", [])), case)


class ImageScanTest(unittest.TestCase):
    """The scan of the images (Trivy) runs on a schedule and on demand, outside the checks of a pull request, reads only,
    and its scanner is an image pinned by digest."""

    def test_the_workflow_runs_weekly_and_on_demand_and_only_reads(self):
        import json
        from support import RENDER
        workflow = json.loads((RENDER / "workflows" / "image-scan.yml.json").read_text())
        triggers = workflow.get("on", workflow.get(True))
        self.assertEqual({"schedule", "workflow_dispatch"}, set(triggers))
        self.assertEqual({"contents": "read", "packages": "read"}, workflow["permissions"])
        for other in ("quick.yml", "ci.yml", "deploy.yml"):
            self.assertNotIn("scan-images", (REPO / ".github/workflows" / other).read_text(), other)

    def test_trivy_is_pinned_by_digest(self):
        import re
        tools = (REPO / "infra/k8s/scripts/tools.sh").read_text()
        self.assertRegex(tools, r'TRIVY_IMAGE="\$\{TRIVY_IMAGE:-aquasec/trivy:[0-9.]+@sha256:[0-9a-f]{64}\}"')
