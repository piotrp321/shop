import copy
import unittest

from support import WORKLOADS, by_logical, containers, init_env_keys, logical, name, of_kind, pod_spec

SECRET = "shop-secrets"
# The keys of the secret of the stack each container reads (security audit 2026-12-02, SA-05; shop.secretEnv). The containers of the
# images of the api (api, profiler) read the keys of the api; every other container reads the keys of this table, and none at all
# when it is not there.
API = {
    "SHOP_DB_PASSWORD", "RABBITMQ_DEFAULT_PASS", "GARAGE_ACCESS_KEY_ID", "GARAGE_SECRET_ACCESS_KEY", "IMGPROXY_KEY", "IMGPROXY_SALT",
    "VARNISH_PURGE_SECRET", "STORE_REVALIDATE_SECRET", "PAYMENT_DEMO_TRANSFER_API_KEY", "PAYMENT_DEMO_TRANSFER_WEBHOOK_SECRET",
    "PAYMENT_DEMO_CARD_API_KEY", "PAYMENT_DEMO_CARD_WEBHOOK_SECRET", "REDIS_PASSWORD",
}
# The step of the accounts of the generator logs in to Keycloak as its administrator.
DEMO_DATA = API | {"KC_BOOTSTRAP_ADMIN_PASSWORD"}
GARAGE_KEYS = {"GARAGE_ACCESS_KEY_ID", "GARAGE_SECRET_ACCESS_KEY"}
STORE = {"STORE_CLIENT_SECRET", "STORE_SESSION_SECRET", "STORE_REVALIDATE_SECRET", "REDIS_PASSWORD", "REDIS_CACHE_PASSWORD"}
KEYS = {
    ("postgres", "postgres"): {"POSTGRES_PASSWORD", "SHOP_DB_PASSWORD", "KEYCLOAK_DB_PASSWORD", "EXPORTER_DB_PASSWORD"},
    ("migrate", "postgres-setup"): {"POSTGRES_PASSWORD", "EXPORTER_DB_PASSWORD"},
    ("backup", "dump"): {"POSTGRES_PASSWORD"},
    ("restore", "databases"): {"POSTGRES_PASSWORD"},
    ("backup", "objects"): GARAGE_KEYS,
    ("restore", "objects"): GARAGE_KEYS,
    ("rabbitmq", "rabbitmq"): {"RABBITMQ_DEFAULT_PASS"},
    ("restore", "rabbitmq"): {"RABBITMQ_DEFAULT_PASS"},
    # Redis takes connections only with its password (security audit 2026-12-02, H3): the server, and redis-cli of the restore.
    ("redis", "redis"): {"REDIS_PASSWORD"},
    ("restore", "redis"): {"REDIS_PASSWORD"},
    # The cache Redis has a password of its own: its pod never learns the one of the sessions.
    ("redis-cache", "redis-cache"): {"REDIS_CACHE_PASSWORD"},
    ("keycloak", "keycloak"): {"KEYCLOAK_DB_PASSWORD", "KC_BOOTSTRAP_ADMIN_PASSWORD"},
    ("keycloak-config", "keycloak-config"): {"KC_BOOTSTRAP_ADMIN_PASSWORD", "STORE_CLIENT_SECRET"},
    ("garage", "garage"): {"GARAGE_RPC_SECRET", "GARAGE_ADMIN_TOKEN"},
    ("garage-init", "garage-init"): {"GARAGE_RPC_SECRET", "GARAGE_ADMIN_TOKEN"} | GARAGE_KEYS,
    ("imgproxy", "wait-for-garage-init"): {"GARAGE_ADMIN_TOKEN", "GARAGE_ACCESS_KEY_ID"},
    ("imgproxy", "imgproxy"): {"IMGPROXY_KEY", "IMGPROXY_SALT"} | GARAGE_KEYS,
    ("store", "store"): STORE,
    ("store-checkout", "store-checkout"): STORE,
    ("varnish", "varnish"): {"VARNISH_PURGE_SECRET"},
    ("demo-data", "demo-data"): DEMO_DATA,
    # The first step of a restore only lists the migrations of the image: no connection.
    ("restore", "migrations"): set(),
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
        self.assertIn("REDIS_CACHE_PASSWORD", keys)
        self.assertGreaterEqual(len(keys), 20)

    def test_prod_does_not_render_the_secret(self):
        self.assertEqual([], of_kind("prod", "Secret"))
        self.assertIn(SECRET, [name(s) for s in of_kind("ci", "Secret")])

    def test_every_container_reads_only_the_keys_it_uses(self):
        """Security audit 2026-12-02, SA-05: no container gets the whole secret (envFrom), each reads its keys one by one."""
        for case in ("prod", "ci", "prod-backup", "load"):
            for workload in of_kind(case, *WORKLOADS):
                spec = pod_spec(workload)
                for container in spec["containers"] + spec.get("initContainers", []):
                    where = f"{case} {logical(workload)}/{container['name']}"
                    self.assertEqual([], [s for s in container.get("envFrom", []) if "secretRef" in s], where)
                    self.assertEqual(expected_keys(workload, container), secret_keys(container), where)

    def test_a_container_that_reads_a_key_it_does_not_use_is_found(self):
        workload = by_logical("ci", "Deployment")["store"]
        store = copy.deepcopy(containers(workload)[0])
        store["env"].append({"name": "SHOP_DB_PASSWORD", "valueFrom": {"secretKeyRef": {"name": SECRET, "key": "SHOP_DB_PASSWORD"}}})
        self.assertNotEqual(expected_keys(workload, store), secret_keys(store))

    def test_the_table_names_only_keys_of_the_secret(self):
        keys = set(init_env_keys())
        for container, expected in KEYS.items():
            self.assertLessEqual(expected, keys, container)
        self.assertLessEqual(API | DEMO_DATA, keys)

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
        self.assertNotRegex(service, r"(?<!\$)\$\{REDIS_PASSWORD")
        # An empty value would start Redis without a password (--requirepass ""), and its healthcheck would pass.
        self.assertIn('\\"$${REDIS_PASSWORD:?REDIS_PASSWORD of .env.local is empty}\\" && exec docker-entrypoint.sh', service)

    def test_the_restore_gives_redis_cli_the_password_in_its_environment(self):
        for case in ("prod-backup",):
            restore = by_logical(case, "CronJob")["restore"]
            redis = next(c for c in pod_spec(restore)["initContainers"] + pod_spec(restore)["containers"] if c["name"] == "redis")
            env = {e["name"]: e for e in redis["env"]}
            self.assertEqual({"name": SECRET, "key": "REDIS_PASSWORD"}, env["REDISCLI_AUTH"]["valueFrom"]["secretKeyRef"])


class RedisCachePasswordTest(unittest.TestCase):
    """The cache Redis of the store (the ISR cache) takes no command before AUTH either, with REDIS_CACHE_PASSWORD: a password
    of its own, so that neither Redis knows the password of the other."""

    def test_the_server_requires_its_own_password(self):
        for case in ("prod", "ci"):
            redis = containers(by_logical(case, "Deployment")["redis-cache"])[0]
            env = {e["name"]: e for e in redis["env"]}
            self.assertEqual({"name": SECRET, "key": "REDIS_CACHE_PASSWORD"}, env["REDISCLI_AUTH"]["valueFrom"]["secretKeyRef"], case)
            args = redis["args"]
            self.assertEqual("$(REDISCLI_AUTH)", args[args.index("--requirepass") + 1], case)
            self.assertEqual(["sh", "-c", "redis-cli ping | grep -qx PONG"], redis["readinessProbe"]["exec"]["command"], case)

    def test_compose_requires_the_password_of_env_local(self):
        from test_workloads import compose_service
        service = compose_service("redis-cache")
        self.assertIn("    env_file:\n      - path: ./.env.local\n        required: true\n", service)
        # An empty value would start Redis without a password (--requirepass ""), and its healthcheck would pass.
        self.assertIn('\\"$${REDIS_CACHE_PASSWORD:?REDIS_CACHE_PASSWORD of .env.local is empty}\\" && exec docker-entrypoint.sh', service)
        self.assertIn('redis-server --requirepass \\"$$REDIS_CACHE_PASSWORD\\"', service)
        self.assertIn('REDISCLI_AUTH=\\"$$REDIS_CACHE_PASSWORD\\" redis-cli ping | grep -qx PONG', service)
        # Never interpolated by compose ($$ is the shell of the container).
        self.assertNotRegex(service, r"(?<!\$)\$\{REDIS_CACHE_PASSWORD")
        # Only its own password: the cache Redis never reads the one of the sessions.
        self.assertNotIn("REDIS_PASSWORD", service.replace("REDIS_CACHE_PASSWORD", ""))


if __name__ == "__main__":
    unittest.main()
