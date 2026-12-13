import base64
import json
import os
import unittest

from support import REPO, name, of_kind, pod_spec

FILES = REPO / "infra/k8s/charts/shop/files"
# configmap -> {key: original file in the repository}; the chart reads the originals through symlinks in files/.
MIRRORED = {
    "varnish-vcl": {"default.vcl": "infra/varnish/default.vcl"},
    "garage-config": {"garage.toml": "infra/garage/garage.toml", "init.sh": "infra/garage/init.sh"},
    "postgres-init": {"10-create-databases.sh": "infra/postgres/init/10-create-databases.sh", "20-monitoring.sh": "infra/postgres/init/20-monitoring.sh"},
    "postgres-config": {"postgresql.conf": "infra/postgres/postgresql.conf"},
}


def config_map(case, config_name):
    return next(d for d in of_kind(case, "ConfigMap") if name(d) == config_name)


class FilesTest(unittest.TestCase):
    def test_files_of_the_repository_are_symlinks_that_stay_inside_it(self):
        links = [p for p in FILES.rglob("*") if p.is_symlink()]
        self.assertGreaterEqual(len(links), 5)
        for link in links:
            target = link.resolve(strict=True)
            self.assertTrue(target.is_relative_to(REPO.resolve()), f"{link} leaves the repository")
            self.assertFalse(target.is_relative_to(FILES.resolve()), f"{link} points back into the chart")

    def test_plain_files_are_only_the_scripts_of_the_chart(self):
        for path in FILES.rglob("*"):
            if path.is_file() and not path.is_symlink():
                self.assertEqual("scripts", path.relative_to(FILES).parts[0], str(path))

    def test_helm_reads_the_originals_through_the_symlinks(self):
        for case in ("prod", "ci"):
            for config, keys in MIRRORED.items():
                data = config_map(case, config)["data"]
                for key, original in keys.items():
                    self.assertEqual((REPO / original).read_text(), data[key], f"{config}/{key}")

    def test_the_login_themes_are_in_the_chart_and_mounted_in_keycloak_at_their_paths(self):
        themes = REPO / "infra/keycloak/themes"
        expected = {str(p.relative_to(themes)) for p in themes.rglob("*") if p.is_file()}
        self.assertEqual({"worf-panel", "worf-store"}, {path.split("/")[0] for path in expected})
        for case in ("prod", "ci"):
            document = config_map(case, "keycloak-theme")
            keys = (document.get("data") or {}) | (document.get("binaryData") or {})
            self.assertEqual({path.replace("/", "__") for path in expected}, set(keys), case)
            for theme in ("worf-panel", "worf-store"):
                css = f"{theme}/login/resources/css/worf.css"
                self.assertEqual((themes / css).read_text(), keys[css.replace("/", "__")], case)
            for binary in ("worf-panel/login/resources/fonts/hanken-grotesk-latin-wght.woff2", "worf-panel/login/resources/img/auth-photo.webp"):
                self.assertEqual((themes / binary).read_bytes(), base64.b64decode(keys[binary.replace("/", "__")]), case)
            keycloak = next(d for d in of_kind(case, "Deployment") if name(d) == "keycloak")
            items = next(v for v in pod_spec(keycloak)["volumes"] if v["name"] == "theme")["configMap"]["items"]
            self.assertEqual({(path.replace("/", "__"), path) for path in expected}, {(i["key"], i["path"]) for i in items}, case)
            mount = next(m for m in pod_spec(keycloak)["containers"][0]["volumeMounts"] if m["name"] == "theme")
            self.assertEqual("/opt/keycloak/themes", mount["mountPath"])

    def test_realm_files_are_symlinks_to_the_realms_of_compose(self):
        for realm in ("shop", "backoffice"):
            link = FILES / "realms" / f"{realm}.json"
            self.assertEqual((REPO / f"infra/keycloak/realms/{realm}.json").resolve(), link.resolve())


class RealmsTest(unittest.TestCase):
    def expected(self, realm, store_url, admin_url):
        text = (REPO / f"infra/keycloak/realms/{realm}.json").read_text()
        text = text.replace("${STORE_URL}", store_url).replace("${ADMIN_URL}", admin_url)
        document = json.loads(text)
        document.pop("users")
        return document

    def test_realms_are_rendered_without_users_and_with_the_addresses(self):
        for case, store, admin in (("prod", "https://worf.pl", "https://admin.worf.pl"),
                                   ("ci", "http://localhost", "http://admin.localhost")):
            data = config_map(case, "keycloak-realms")["data"]
            for realm in ("shop", "backoffice"):
                rendered = json.loads(data[f"{realm}.json"])
                self.assertNotIn("users", rendered, f"{case} {realm}")
                if case == "ci":
                    self.assertEqual(self.expected(realm, store, admin), rendered, f"{case} {realm}")
        text = config_map("ci", "keycloak-realms")["data"]["shop.json"]
        self.assertNotIn("${STORE_URL}", text)
        self.assertIn("${STORE_CLIENT_SECRET}", text)

    def test_the_demo_accounts_are_not_in_any_rendered_file(self):
        for case in ("prod", "ci"):
            for doc in of_kind(case, "ConfigMap"):
                for key, value in doc["data"].items():
                    for account in ("jan.kowalski@example.com", "anna.nowak@example.com"):
                        self.assertNotIn(account, value, f"{case} {name(doc)}/{key}")


if __name__ == "__main__":
    unittest.main()
