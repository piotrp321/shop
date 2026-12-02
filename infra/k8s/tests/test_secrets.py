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
    "PAYMENT_DEMO_CARD_API_KEY", "PAYMENT_DEMO_CARD_WEBHOOK_SECRET",
}
# The step of the accounts of the generator logs in to Keycloak as its administrator.
DEMO_DATA = API | {"KC_BOOTSTRAP_ADMIN_PASSWORD"}
GARAGE_KEYS = {"GARAGE_ACCESS_KEY_ID", "GARAGE_SECRET_ACCESS_KEY"}
STORE = {"STORE_CLIENT_SECRET", "STORE_SESSION_SECRET", "STORE_REVALIDATE_SECRET"}
KEYS = {
    ("postgres", "postgres"): {"POSTGRES_PASSWORD", "SHOP_DB_PASSWORD", "KEYCLOAK_DB_PASSWORD", "EXPORTER_DB_PASSWORD"},
    ("migrate", "postgres-setup"): {"POSTGRES_PASSWORD", "EXPORTER_DB_PASSWORD"},
    ("backup", "dump"): {"POSTGRES_PASSWORD"},
    ("restore", "databases"): {"POSTGRES_PASSWORD"},
    ("backup", "objects"): GARAGE_KEYS,
    ("restore", "objects"): GARAGE_KEYS,
    ("rabbitmq", "rabbitmq"): {"RABBITMQ_DEFAULT_PASS"},
    ("restore", "rabbitmq"): {"RABBITMQ_DEFAULT_PASS"},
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


if __name__ == "__main__":
    unittest.main()
