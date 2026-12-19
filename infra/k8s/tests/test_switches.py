"""The switches of D10 (demoNotice, customerAccounts, orderMail) and the mail of Keycloak in the render."""

import json
import unittest

from support import REPO, WORKLOADS, by_logical, containers, env_of, logical, name, of_kind, pod_spec

# case of scripts/render.sh: (demoNotice, customerAccounts, orderMail, keycloak.mail). The cases prod and ci are the
# profiles as they are.
SWITCHES = {
    "prod": (True, True, "mailpit", "brevo"),
    "prod-noaccounts": (True, False, "mailpit", "brevo"),
    "prod-nodemo": (False, True, "mailpit", "brevo"),
    "prod-order-brevo": (True, True, "brevo", "brevo"),
    "ci": (True, False, "mailpit", "mailpit"),
    "ci-accounts": (True, True, "mailpit", "mailpit"),
    "ci-keycloak-brevo": (True, False, "mailpit", "brevo"),
}
# The Secret with the Brevo SMTP login and key: the prod profile names it, the case ci-keycloak-brevo sets it.
BREVO_SECRET = {case: "shop-brevo-smtp" for case in SWITCHES if case.startswith("prod")} | {"ci-keycloak-brevo": "smoke-brevo"}
BREVO_DSN = "smtp://$(BREVO_SMTP_LOGIN):$(BREVO_SMTP_PASSWORD)@smtp-relay.brevo.com:587?timeout=10"
MAILPIT_DSN = "smtp://mailpit:1025?timeout=10"
DOMAIN = {"prod": "worf.pl", "ci": "localhost"}
REALMS = REPO / "infra/keycloak/realms"
# The brute force detection of a realm (docs/features/identity-hardening/spec.md, D2).
BRUTE_FORCE = ("bruteForceProtected", "permanentLockout", "maxTemporaryLockouts", "bruteForceStrategy", "failureFactor",
               "waitIncrementSeconds", "maxFailureWaitSeconds", "maxDeltaTimeSeconds", "quickLoginCheckMilliSeconds",
               "minimumQuickLoginWaitSeconds")


def profile(case):
    return case.split("-", 1)[0]


def all_containers(doc):
    spec = pod_spec(doc)
    return spec.get("initContainers", []) + spec["containers"]


def realm_data(case):
    config = next(d for d in of_kind(case, "ConfigMap") if name(d) == "keycloak-realms")
    return config["data"]


def secret_ref(entry):
    return entry.get("valueFrom", {}).get("secretKeyRef")


STORE_DEPLOYMENTS = ("store", "store-checkout")


def flows(public, standard):
    """The flags of the flows of a client the job sets on every run: never implicit, never a password grant."""
    return {"publicClient": public, "standardFlowEnabled": standard, "implicitFlowEnabled": False, "directAccessGrantsEnabled": False}


class StoreSwitchesTest(unittest.TestCase):
    def test_the_store_gets_the_demo_notice_and_the_customer_accounts(self):
        # Both Deployments of the store image: `/api/site`, which reads them, is served by store-checkout (overload-protection R6).
        for case, (demo, accounts, _, _) in SWITCHES.items():
            for deployment in STORE_DEPLOYMENTS:
                env = env_of(containers(by_logical(case, "Deployment")[deployment])[0])
                self.assertEqual(str(demo).lower(), env.get("STORE_DEMO_NOTICE"), f"{case} {deployment}")
                self.assertEqual(str(accounts).lower(), env.get("STORE_CUSTOMER_ACCOUNTS"), f"{case} {deployment}")


class OrderMailTest(unittest.TestCase):
    def mailer_containers(self, case):
        found = {}
        for doc in of_kind(case, *WORKLOADS):
            for container in all_containers(doc):
                if "MAILER_DSN" in env_of(container):
                    found[f"{logical(doc)}/{container['name']}"] = container
        return found

    def test_every_container_of_the_api_image_sends_where_order_mail_says(self):
        for case, (_, _, order_mail, _) in SWITCHES.items():
            found = self.mailer_containers(case)
            workloads = {key.split("/")[0] for key in found}
            self.assertLessEqual({"api", "worker-relay", "worker", "worker-notifications", "worker-payments", "worker-scheduled", "worker-jobs", "worker-indexing", "migrate", "initialize", "purge-caches", "cart-purge-expired", "transfers-purge", "order-expiry", "sitemap-generate"}, workloads, case)
            for key, container in found.items():
                entries = container["env"]
                env = env_of(container)
                names = [e["name"] for e in entries]
                if order_mail == "mailpit":
                    self.assertEqual(MAILPIT_DSN, env["MAILER_DSN"], f"{case} {key}")
                    self.assertNotIn("BREVO_SMTP_LOGIN", names, f"{case} {key}")
                    self.assertNotIn("BREVO_SMTP_PASSWORD", names, f"{case} {key}")
                    self.assertNotIn("MAIL_DROP_RESERVED_DOMAINS", names, f"{case} {key}")
                    continue
                self.assertEqual(BREVO_DSN, env["MAILER_DSN"], f"{case} {key}")
                # Real mail never goes to the domains reserved for examples (docs/features/demo-traffic/spec.md, D4).
                self.assertEqual("1", env.get("MAIL_DROP_RESERVED_DOMAINS"), f"{case} {key}")
                for variable in ("BREVO_SMTP_LOGIN", "BREVO_SMTP_PASSWORD"):
                    entry = entries[names.index(variable)]
                    self.assertEqual({"name": BREVO_SECRET[case], "key": variable}, secret_ref(entry), f"{case} {key} {variable}")
                    # Kubernetes expands $(VAR) only from the variables defined before it.
                    self.assertLess(names.index(variable), names.index("MAILER_DSN"), f"{case} {key} {variable}")


class RealmSettingsTest(unittest.TestCase):
    """The values the job keycloak-config sets on every run, rendered next to the realm files."""

    def expected_smtp(self, case, keycloak_mail):
        common = {"from": f"konto@{DOMAIN[profile(case)]}", "fromDisplayName": "Worf", "ssl": "false"}
        if keycloak_mail == "mailpit":
            return common | {"host": "mailpit", "port": "1025", "auth": "false", "starttls": "false", "user": "", "password": ""}
        return common | {
            "host": "smtp-relay.brevo.com",
            "port": "587",
            "auth": "true",
            "starttls": "true",
            "user": "${SMTP_USER}",
            "password": "${SMTP_PASSWORD}",
        }

    @staticmethod
    def security_settings(realm):
        # The security settings of the realm file the job sets on every run (docs/features/identity-hardening/spec.md, D7).
        document = json.loads((REALMS / f"{realm}.json").read_text())
        keys = (*BRUTE_FORCE, "revokeRefreshToken", "refreshTokenMaxReuse", "eventsEnabled", "eventsExpiration",
                "eventsListeners", "enabledEventTypes", "adminEventsEnabled", "adminEventsDetailsEnabled")
        return {key: document[key] for key in keys}

    def test_the_realms_lock_an_account_only_for_a_time_after_failed_logins(self):
        # docs/features/identity-hardening/spec.md, D2: ten failures lock the account for a minute, each further ten for a
        # minute longer, up to 15 minutes; never for good (an attacker must not close an account), and the job sets the
        # values in an existing realm too.
        for realm in ("shop", "backoffice"):
            settings = json.loads(realm_data("prod")[f"{realm}.settings.json"])
            self.assertEqual(
                {"bruteForceProtected": True, "permanentLockout": False, "maxTemporaryLockouts": 0,
                 "bruteForceStrategy": "MULTIPLE", "failureFactor": 10, "waitIncrementSeconds": 60,
                 "maxFailureWaitSeconds": 900, "maxDeltaTimeSeconds": 3600, "quickLoginCheckMilliSeconds": 0,
                 "minimumQuickLoginWaitSeconds": 60},
                {key: settings[key] for key in BRUTE_FORCE}, realm)

    def test_the_realms_rotate_refresh_tokens_and_keep_events(self):
        for realm in ("shop", "backoffice"):
            settings = json.loads(realm_data("prod")[f"{realm}.settings.json"])
            self.assertTrue(settings["revokeRefreshToken"], realm)
            self.assertEqual(0, settings["refreshTokenMaxReuse"], realm)
            self.assertTrue(settings["eventsEnabled"] and settings["adminEventsEnabled"], realm)
            self.assertEqual(30 * 24 * 3600, settings["eventsExpiration"], realm)
            self.assertIn("LOGIN_ERROR", settings["enabledEventTypes"], realm)

    def test_the_shop_realm_gets_registration_from_customer_accounts_email_verification_password_policy_and_smtp(self):
        for case, (_, accounts, _, keycloak_mail) in SWITCHES.items():
            settings = json.loads(realm_data(case)["shop.settings.json"])
            self.assertEqual(
                {
                    "registrationAllowed": accounts,
                    "verifyEmail": True,
                    "passwordPolicy": json.loads((REALMS / "shop.json").read_text())["passwordPolicy"],
                    "loginTheme": "worf-store",
                    "displayName": "Worf",
                    # The lifespan of the verification link (docs/features/deploy/spec.md, D9).
                    "attributes": json.loads((REALMS / "shop.json").read_text())["attributes"],
                    "smtpServer": self.expected_smtp(case, keycloak_mail),
                }
                | self.security_settings("shop"),
                settings,
                case,
            )

    def test_the_backoffice_realm_gets_only_the_password_policy_the_smtp_and_the_theme(self):
        # The login flow is not a setting: the job pins browser-totp when it is ready (docs/features/admin-totp/spec.md).
        for case, (_, _, _, keycloak_mail) in SWITCHES.items():
            settings = json.loads(realm_data(case)["backoffice.settings.json"])
            self.assertEqual(
                {
                    "passwordPolicy": json.loads((REALMS / "backoffice.json").read_text())["passwordPolicy"],
                    "smtpServer": self.expected_smtp(case, keycloak_mail),
                    "loginTheme": "worf-panel",
                }
                | self.security_settings("backoffice"),
                settings,
                case,
            )
            self.assertEqual("browser-totp", json.loads(realm_data(case)["backoffice.json"])["browserFlow"], case)

    def test_the_clients_get_their_addresses_from_the_domain_and_the_store_its_secret(self):
        for case, store, admin in (
            ("prod", "https://store.worf.pl", "https://admin.worf.pl"),
            ("prod-domain", "https://store.other.example.net", "https://admin.other.example.net"),
            ("ci", "http://localhost", "http://admin.localhost"),
        ):
            data = realm_data(case)
            self.assertEqual(
                {
                    "secret": "${STORE_CLIENT_SECRET}",
                    "redirectUris": [f"{store}/auth/callback"],
                    "webOrigins": [],
                    "attributes": {"post.logout.redirect.uris": f"{store}/", "pkce.code.challenge.method": "S256"},
                }
                | flows(public=False, standard=True),
                json.loads(data["shop.client.store.json"]),
                case,
            )
            self.assertEqual(
                {
                    "redirectUris": [f"{admin}/auth/callback"],
                    "webOrigins": [admin],
                    "attributes": {"post.logout.redirect.uris": f"{admin}/", "pkce.code.challenge.method": "S256"},
                }
                | flows(public=True, standard=True),
                json.loads(data["backoffice.client.admin.json"]),
                case,
            )
            self.assertEqual(
                {"secret": "${BACKOFFICE_API_CLIENT_SECRET}", "redirectUris": [], "webOrigins": [], "serviceAccountsEnabled": True}
                | flows(public=False, standard=False),
                json.loads(data["backoffice.client.backoffice-api.json"]),
                case,
            )
            for realm in ("shop", "backoffice"):
                # Keycloak makes admin-cli in every realm; its password grant is off in an existing realm too (SA-09).
                self.assertEqual(
                    {"redirectUris": [], "webOrigins": []} | flows(public=True, standard=False),
                    json.loads(data[f"{realm}.client.admin-cli.json"]),
                    case,
                )
            self.assertEqual(
                {"shop.json", "backoffice.json", "shop.settings.json", "backoffice.settings.json", "shop.client.store.json",
                 "backoffice.client.admin.json", "backoffice.client.backoffice-api.json", "shop.localization.pl.json",
                 "shop.client.admin-cli.json", "backoffice.client.admin-cli.json", "shop.client.shop-accounts.json"}
                | {f"backoffice.test-account.test-{role}.json" for role in ("admin", "support", "warehouse", "marketing")},
                set(data),
                case,
            )

    def test_no_value_of_the_secret_is_in_a_config_map(self):
        values = [v for v in of_kind("ci", "Secret")[0]["stringData"].values()]
        for case in ("ci", "ci-keycloak-brevo"):
            for config in of_kind(case, "ConfigMap"):
                for key, text in config["data"].items():
                    for value in values:
                        self.assertNotIn(value, text, f"{case} {name(config)}/{key}")

    def test_the_job_gets_the_brevo_login_and_key_only_when_keycloak_sends_through_brevo(self):
        for case, (_, _, _, keycloak_mail) in SWITCHES.items():
            container = containers(by_logical(case, "Job")["keycloak-config"])[0]
            refs = {e["name"]: secret_ref(e) for e in container.get("env", []) if secret_ref(e) and secret_ref(e)["name"] != "shop-secrets"}
            if keycloak_mail == "mailpit":
                self.assertEqual({}, refs, case)
            else:
                self.assertEqual(
                    {
                        "SMTP_USER": {"name": BREVO_SECRET[case], "key": "BREVO_SMTP_LOGIN"},
                        "SMTP_PASSWORD": {"name": BREVO_SECRET[case], "key": "BREVO_SMTP_PASSWORD"},
                    },
                    refs,
                    case,
                )


class SwitchJobNamesTest(unittest.TestCase):
    """D11: a switch the job depends on gives it a new name; the others keep it."""

    def names(self, case):
        return {logical(d): d["metadata"]["name"] for d in of_kind(case, "Job")}

    def test_customer_accounts_runs_keycloak_config_again(self):
        for old, new in (("prod-noaccounts", "prod"), ("ci", "ci-accounts")):
            self.assertNotEqual(self.names(old)["keycloak-config"], self.names(new)["keycloak-config"], new)
            self.assertEqual(self.names(old)["migrate"], self.names(new)["migrate"], new)

    def test_the_mail_of_keycloak_runs_keycloak_config_again(self):
        self.assertNotEqual(self.names("ci")["keycloak-config"], self.names("ci-keycloak-brevo")["keycloak-config"])

    def test_order_mail_runs_the_jobs_of_the_api_image_again_but_not_keycloak_config(self):
        old, new = self.names("prod"), self.names("prod-order-brevo")
        for job in ("migrate", "initialize", "purge-caches"):
            self.assertNotEqual(old[job], new[job], job)
        self.assertEqual(old["keycloak-config"], new["keycloak-config"])

if __name__ == "__main__":
    unittest.main()
