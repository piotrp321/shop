"""The job keycloak-config (files/scripts/keycloak-config.sh) against a stub of kcadm, with the rendered realm files."""

import json
import os
import pathlib
import subprocess
import tempfile
import unittest

from support import REPO, name, of_kind

SCRIPT = REPO / "infra/k8s/charts/shop/files/scripts/keycloak-config.sh"

# Stub of kcadm.sh: one line per call in $STUB_LOG (the arguments), the body read with `-f -` in $STUB_DIR/stdin-<n>,
# the password of the login in $STUB_DIR/login. Answers the reads like kcadm does (pretty JSON, csv without quotes).
KCADM = r"""#!/bin/sh
echo "$*" >> "$STUB_LOG"
n="$(wc -l < "$STUB_LOG" | tr -d ' ')"
case " $* " in *" -f - "*) cat > "$STUB_DIR/stdin-$n" ;; esac
if [ -n "${STUB_FAIL:-}" ]; then
  case "$*" in *"$STUB_FAIL"*) echo "stub: failing on purpose" >&2; exit 1 ;; esac
fi
case "$1 $2" in
  "config credentials") printf '%s' "${KC_CLI_PASSWORD:-}" > "$STUB_DIR/login" ;;
  "get realms")
    printf '[ '
    sep=""
    for realm in $(echo "$STUB_REALMS" | tr ',' ' '); do printf '%s{\n  "realm" : "%s"\n}' "$sep" "$realm"; sep=", "; done
    printf ' ]\n' ;;
  "create partialImport")
    printf '{\n  "overwritten" : 0,\n  "added" : %s,\n  "skipped" : 4,\n  "results" : [ ' "${STUB_ADDED:-0}"
    i=0
    while [ "$i" -lt "${STUB_ADDED:-0}" ]; do printf '{\n    "action" : "ADDED",\n    "resourceType" : "CLIENT"\n  }, '; i=$((i + 1)); done
    printf '{\n    "action" : "SKIPPED",\n    "resourceType" : "CLIENT"\n  } ]\n}\n' ;;
  "get clients")
    for arg in "$@"; do
      case "$arg" in clientId=*) client="${arg#clientId=}" ;; esac
    done
    [ "$client" = "${STUB_MISSING_CLIENT:-}" ] || echo "id-$client" ;;
  "get authentication/flows/browser-otp/executions") printf '%b' "${STUB_EXECUTIONS-$EXECUTIONS}" ;;
esac
"""

# The executions of the flow browser-otp as kcadm lists them with --fields id,providerId,priority (the subflow has no
# providerId).
EXECUTIONS = "ex-cookie,auth-cookie,10\\nex-forms,,20\\nex-otp,auth-otp-form,20\\nex-password,auth-username-password-form,10\\n"

ADMIN_PASSWORD = 'admin-"pass\\word'
STORE_SECRET = 'store-"secret\\$x'
SMTP_USER = "8a1b2c001@smtp-brevo.com"
SMTP_PASSWORD = 'xsmtpsib-"key\\0'


# D11: the password policy of the realms (the files of the repository are the source, the job copies it).
PASSWORD_POLICY = {
    "shop": "length(12) and maxLength(128) and notUsername and notEmail",
    "backoffice": "length(12) and maxLength(128) and notUsername and notEmail and passwordHistory(5)",
}


def realm_files(case):
    return next(d for d in of_kind(case, "ConfigMap") if name(d) == "keycloak-realms")["data"]


class KeycloakConfigTest(unittest.TestCase):
    def run_job(self, realms="master", case="ci", files=None, **env):
        with tempfile.TemporaryDirectory() as tmp:
            root = pathlib.Path(tmp)
            (root / "realms").mkdir()
            for key, text in (realm_files(case) | (files or {})).items():
                (root / "realms" / key).write_text(text)
            kcadm = root / "kcadm.sh"
            kcadm.write_text(KCADM)
            kcadm.chmod(0o755)
            log = root / "log"
            log.write_text("")
            variables = {
                "PATH": os.environ["PATH"],
                "HOME": tmp,
                "KCADM": str(kcadm),
                "REALMS_DIR": str(root / "realms"),
                "STUB_LOG": str(log),
                "STUB_DIR": tmp,
                "STUB_REALMS": realms,
                "KC_BOOTSTRAP_ADMIN_USERNAME": "admin",
                "KC_BOOTSTRAP_ADMIN_PASSWORD": ADMIN_PASSWORD,
                "STORE_CLIENT_SECRET": STORE_SECRET,
                "EXECUTIONS": EXECUTIONS,
                **env,
            }
            result = subprocess.run(["sh", str(SCRIPT)], env=variables, capture_output=True, text=True)
            calls = log.read_text().splitlines()
            # (call, body) of every call that read a body from its standard input.
            bodies = []
            for index, call in enumerate(calls, start=1):
                body = root / f"stdin-{index}"
                if body.exists():
                    bodies.append((call, body.read_text()))
            login = (root / "login").read_text() if (root / "login").exists() else None
            return result, calls, bodies, login

    def body(self, bodies, prefix):
        found = [text for call, text in bodies if call.startswith(prefix)]
        self.assertEqual(1, len(found), f"one call starting with '{prefix}' with a body: {[call for call, _ in bodies]}")
        return json.loads(found[0])

    def expected_realm(self, realm, case="ci"):
        document = json.loads(realm_files(case)[f"{realm}.json"])
        for client in document.get("clients", []):
            if client.get("secret") == "${STORE_CLIENT_SECRET}":
                client["secret"] = STORE_SECRET
        return document

    def test_a_missing_realm_is_created_from_its_file_with_the_secret_of_the_store(self):
        result, calls, bodies, _ = self.run_job(realms="master")
        self.assertEqual(0, result.returncode, result.stderr)
        created = [json.loads(text) for call, text in bodies if call.startswith("create realms -f -")]
        self.assertEqual([self.expected_realm("shop"), self.expected_realm("backoffice")], created)
        self.assertEqual([], [call for call in calls if "partialImport" in call])
        self.assertIn("realm shop created", result.stdout)

    def test_an_existing_realm_gets_only_the_missing_resources(self):
        result, calls, bodies, _ = self.run_job(realms="master,shop,backoffice", STUB_ADDED="1")
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual([], [call for call in calls if call.startswith("create realms")])
        for realm in ("shop", "backoffice"):
            self.assertEqual(self.expected_realm(realm), self.body(bodies, f"create partialImport -r {realm} -s ifResourceExists=SKIP"))
        self.assertIn("realm shop exists: 1 added, 1 skipped, nothing overwritten", result.stdout)

    def test_an_upgrade_without_new_resources_says_so(self):
        result, _, _, _ = self.run_job(realms="master,shop,backoffice")
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertIn("realm backoffice exists: 0 added, 1 skipped, nothing overwritten", result.stdout)
        self.assertIn("keycloak-config: done", result.stdout)

    def test_the_values_of_the_configuration_are_set_on_every_run(self):
        files = realm_files("ci")
        for realms in ("master", "master,shop,backoffice"):
            result, calls, bodies, _ = self.run_job(realms=realms)
            self.assertEqual(0, result.returncode, result.stderr)
            for realm in ("shop", "backoffice"):
                self.assertEqual(json.loads(files[f"{realm}.settings.json"]), self.body(bodies, f"update realms/{realm} "), realms)
            store = json.loads(files["shop.client.store.json"]) | {"secret": STORE_SECRET}
            self.assertEqual(store, self.body(bodies, "update clients/id-store -r shop "), realms)
            self.assertEqual(json.loads(files["backoffice.client.admin.json"]), self.body(bodies, "update clients/id-admin -r backoffice "))
            # The execution of a flow has no --merge (its read is the list of the flow): the body has the id, the
            # requirement and the priority it keeps (test_the_otp_form_of_browser_otp_...).
            for call in calls:
                if call.startswith("update ") and not call.startswith("update authentication/flows/browser-otp/executions "):
                    self.assertIn("--merge", call.split(), call)
            # The values of a realm are set after it is created or its missing resources are added.
            made = [i for i, call in enumerate(calls) if call.startswith(("create realms", "create partialImport"))]
            for realm, index in zip(("shop", "backoffice"), made):
                updates = [i for i, call in enumerate(calls) if call.startswith(f"update realms/{realm} ")]
                self.assertGreater(updates[0], index, f"{realms} {realm}")

    def test_the_texts_of_the_realm_are_set_on_every_run_also_in_an_existing_realm(self):
        # docs/features/legal-content/spec.md, L7: an import never changes the texts of an existing realm.
        files = realm_files("ci")
        store_url = json.loads(files["shop.client.store.json"])["redirectUris"][0].removesuffix("/auth/callback")
        texts = json.loads(files["shop.localization.pl.json"])
        self.assertEqual(json.loads(files["shop.json"])["localizationTexts"]["pl"], texts)
        self.assertIn(f"Polityka prywatności: {store_url}/polityka-prywatnosci", texts["requiredFields"])
        self.assertNotIn("${", files["shop.localization.pl.json"])
        self.assertEqual([], [key for key in files if key.startswith("backoffice.localization.")])
        for realms in ("master", "master,shop,backoffice"):
            result, calls, bodies, _ = self.run_job(realms=realms)
            self.assertEqual(0, result.returncode, result.stderr)
            self.assertEqual(texts, self.body(bodies, "create localization/pl -r shop "), realms)
            self.assertEqual([], [call for call in calls if call.startswith("create localization/") and "-r backoffice" in call])
            made = next(i for i, call in enumerate(calls) if call.startswith(("create realms -f", "create partialImport -r shop")))
            localized = next(i for i, call in enumerate(calls) if call.startswith("create localization/pl -r shop "))
            self.assertGreater(localized, made, realms)
            self.assertIn("realm shop: the texts pl set", result.stdout)

    def test_the_password_policy_of_the_realm_files_is_set_in_every_run_also_in_an_existing_realm(self):
        for case in ("ci", "prod"):
            files = realm_files(case)
            for realm, policy in PASSWORD_POLICY.items():
                self.assertEqual(policy, json.loads(files[f"{realm}.json"])["passwordPolicy"], case)
                self.assertEqual(policy, json.loads(files[f"{realm}.settings.json"])["passwordPolicy"], case)
        for realms in ("master", "master,shop,backoffice"):
            result, _, bodies, _ = self.run_job(realms=realms)
            self.assertEqual(0, result.returncode, result.stderr)
            for realm, policy in PASSWORD_POLICY.items():
                self.assertEqual(policy, self.body(bodies, f"update realms/{realm} ")["passwordPolicy"], f"{realms} {realm}")

    def test_the_brevo_login_and_key_go_into_the_smtp_of_the_realms(self):
        result, _, bodies, _ = self.run_job(case="ci-keycloak-brevo", SMTP_USER=SMTP_USER, SMTP_PASSWORD=SMTP_PASSWORD)
        self.assertEqual(0, result.returncode, result.stderr)
        for realm in ("shop", "backoffice"):
            smtp = self.body(bodies, f"update realms/{realm} ")["smtpServer"]
            self.assertEqual((SMTP_USER, SMTP_PASSWORD, "smtp-relay.brevo.com", "true"), (smtp["user"], smtp["password"], smtp["host"], smtp["auth"]))

    def test_a_placeholder_without_its_secret_stops_before_any_change(self):
        result, calls, _, _ = self.run_job(case="ci-keycloak-brevo", SMTP_USER=SMTP_USER)
        self.assertNotEqual(0, result.returncode)
        self.assertIn("SMTP_PASSWORD", result.stderr)
        self.assertEqual([], [call for call in calls if call.startswith(("update ", "create "))])

    def test_no_secret_is_in_the_arguments_or_in_the_output(self):
        for realms in ("master", "master,shop,backoffice"):
            result, calls, _, login = self.run_job(
                realms=realms, case="ci-keycloak-brevo", SMTP_USER=SMTP_USER, SMTP_PASSWORD=SMTP_PASSWORD
            )
            self.assertEqual(0, result.returncode, result.stderr)
            self.assertEqual(ADMIN_PASSWORD, login, "the password of the administrator is given in KC_CLI_PASSWORD")
            for secret in (ADMIN_PASSWORD, STORE_SECRET, SMTP_PASSWORD):
                for call in calls:
                    self.assertNotIn(secret, call)
                self.assertNotIn(secret, result.stdout + result.stderr)

    def test_the_deletion_of_the_account_is_enabled_in_the_realm_shop_on_every_run(self):
        """The account console of the realm shop deletes the account (CUSTOMER-ACCOUNT): the required action
        delete_account and the role delete-account of the client account in the default roles, which partialImport
        does not set in an existing realm."""
        shop = json.loads(realm_files("ci")["shop.json"])
        self.assertTrue(next(a for a in shop["requiredActions"] if a["alias"] == "delete_account")["enabled"])
        default = next(r for r in shop["roles"]["realm"] if r["name"] == "default-roles-shop")
        self.assertIn("delete-account", default["composites"]["client"]["account"])
        for realms in ("master", "master,shop,backoffice"):
            result, calls, _, _ = self.run_job(realms=realms)
            self.assertEqual(0, result.returncode, result.stderr)
            deletion = [
                "update authentication/required-actions/delete_account -r shop --merge -s enabled=true",
                "add-roles -r shop --rname default-roles-shop --cclientid account --rolename delete-account",
            ]
            self.assertEqual(deletion, [call for call in calls if "delete_account" in call or "delete-account" in call], realms)
            settings = next(i for i, call in enumerate(calls) if call.startswith("update realms/shop "))
            self.assertGreater(calls.index(deletion[0]), settings, realms)
            self.assertIn("realm shop: the deletion of the account in the account console is enabled", result.stdout)

    def test_nothing_is_deleted_or_overwritten(self):
        for realms in ("master", "master,shop,backoffice"):
            _, calls, _, _ = self.run_job(realms=realms)
            for call in calls:
                self.assertFalse(call.startswith("delete"), call)
                self.assertNotIn("OVERWRITE", call)

    def test_a_failing_call_fails_the_job(self):
        for failing in ("partialImport", "update realms/shop", "update clients/id-store", "config credentials",
                        "get authentication/flows", "update authentication/flows"):
            result, _, _, _ = self.run_job(realms="master,shop,backoffice", STUB_FAIL=failing)
            self.assertNotEqual(0, result.returncode, failing)

    def test_the_otp_form_of_browser_otp_gets_the_requirement_of_the_mode_on_every_run_and_keeps_its_priority(self):
        for case, requirement in (("ci", "REQUIRED"), ("ci-otp-conditional", "REQUIRED"), ("ci-otp-off", "DISABLED")):
            for realms in ("master", "master,shop,backoffice"):
                result, calls, bodies, _ = self.run_job(realms=realms, case=case)
                self.assertEqual(0, result.returncode, result.stderr)
                self.assertEqual(
                    {"id": "ex-otp", "requirement": requirement, "priority": 20},
                    self.body(bodies, "update authentication/flows/browser-otp/executions -r backoffice -f -"),
                    f"{case} {realms}",
                )
                self.assertFalse([call for call in calls if "authentication/flows" in call and "-r shop" in call], case)
                self.assertIn(f"the OTP form of the flow browser-otp is {requirement}", result.stdout)
        # Keycloak sets the priority of the update too: the one it has stays, whatever it is.
        executions = "ex-otp,auth-otp-form,35\\nex-password,auth-username-password-form,10\\n"
        _, _, bodies, _ = self.run_job(realms="master,shop,backoffice", STUB_EXECUTIONS=executions)
        self.assertEqual(35, self.body(bodies, "update authentication/flows/browser-otp/executions")["priority"])

    def test_a_flow_browser_otp_without_the_otp_form_fails_the_job(self):
        result, calls, _, _ = self.run_job(realms="master,shop,backoffice", STUB_EXECUTIONS="ex-cookie,auth-cookie,10\\n")
        self.assertNotEqual(0, result.returncode)
        self.assertIn("has no OTP form", result.stderr)
        # No flow is changed; the settings of the realm shop, set before the realm backoffice (its required action
        # delete_account among them), are not part of the flow.
        self.assertFalse([call for call in calls if call.startswith("update authentication/flows")])

    def test_an_otp_form_file_without_a_known_requirement_stops_before_any_change(self):
        for text in ('{"requirement": "OPTIONAL"}', '{"requirement": ""}', "{}", '{"requirement": "REQUIRED", "x": 1}'):
            result, calls, _, _ = self.run_job(realms="master,shop,backoffice", files={"backoffice.otp-form.json": text})
            self.assertNotEqual(0, result.returncode, text)
            self.assertIn("backoffice.otp-form.json", result.stderr, text)
            self.assertEqual([], [call for call in calls if call.startswith(("update ", "create "))], text)

    def test_a_client_of_the_file_missing_in_keycloak_fails_the_job(self):
        result, _, _, _ = self.run_job(realms="master,shop,backoffice", STUB_MISSING_CLIENT="store")
        self.assertNotEqual(0, result.returncode)
        self.assertIn("client store", result.stderr)


if __name__ == "__main__":
    unittest.main()
