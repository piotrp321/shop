"""The job keycloak-config (files/scripts/keycloak-config.sh) against a stub of kcadm, with the rendered realm files."""

import json
import marshal
import os
import pathlib
import subprocess
import sys
import tempfile
import unittest

from support import REPO, name, of_kind

SCRIPT = REPO / "infra/k8s/charts/shop/files/scripts/keycloak-config.sh"

# Stub of kcadm.sh (Python, so that it keeps the state of the login flows of the realm backoffice between the calls): one
# line per call in $STUB_LOG (the arguments), the body read with `-f -` in $STUB_DIR/stdin-<n>, the password of the
# login in $STUB_DIR/login. Answers the reads like kcadm does (pretty JSON, csv without quotes in the order of --fields).
# $STUB_DIR/state.marshal is the realm backoffice: the pinned flow, the top-level flows with their executions (a subflow
# and its executions in the list of its top-level flow, as Keycloak lists them), the configs, the roles and the groups
# of totp-exempt and the users (enabled, groups, realm roles; the group panel-test-accounts has the id group-test).
# STUB_FAIL fails every call that contains it, or only the n-th of the job runs (STUB_FAIL_NTH).
KCADM = r"""#!PYTHON
import marshal, os, sys


def json():
    # Only the calls that parse or print JSON pay for the import (json pulls in re: tens of ms per process, and the job makes
    # ~60 calls); the state between the calls is kept with marshal, a built-in module.
    import json
    return json

args = sys.argv[1:]
line = " ".join(args)
directory = os.environ["STUB_DIR"]
with open(os.environ["STUB_LOG"], "a") as log:
    log.write(line + "\n")
with open(os.environ["STUB_LOG"]) as log:
    n = len(log.read().splitlines())
body = None
if "-f" in args and args[args.index("-f") + 1] == "-":
    body = sys.stdin.read()
    with open(f"{directory}/stdin-{n}", "w") as f:
        f.write(body)
failing = os.environ.get("STUB_FAIL")
if failing and failing in line:
    with open(f"{directory}/matches", "a+") as matches:
        matches.write("x")
        matches.seek(0)
        count = len(matches.read())
    if count == int(os.environ.get("STUB_FAIL_NTH", count)):
        print("stub: failing on purpose", file=sys.stderr)
        sys.exit(1)

state_file = f"{directory}/state.marshal"
with open(state_file, "rb") as f:
    state = marshal.load(f)


def save():
    with open(state_file, "wb") as f:
        marshal.dump(state, f)


def option(name):
    return args[args.index(name) + 1] if name in args else None


def sets():
    return dict(args[i + 1].split("=", 1) for i, a in enumerate(args) if a == "-s")


def csv(rows):
    fields = option("--fields").split(",")
    for row in rows:
        print(",".join("" if row.get(field) is None else str(row[field]).lower() if isinstance(row[field], bool) else str(row[field]) for field in fields))


def top(alias):
    # The top-level flow of an alias (itself, or the flow its subflow is in).
    for name, flow in state["flows"].items():
        if name == alias or alias in flow.get("subflows", []):
            return name
    sys.exit(f"stub: no flow {alias}")


verb, resource = args[0], args[1] if len(args) > 1 else ""
resource = resource.replace("%20", " ")
parts = resource.split("/")
if verb == "config":
    with open(f"{directory}/login", "w") as f:
        f.write(os.environ.get("KC_CLI_PASSWORD", ""))
elif (verb, resource) == ("get", "realms") and "-r" not in args:
    print("[ " + ", ".join('{\n  "realm" : "%s"\n}' % r for r in os.environ["STUB_REALMS"].split(",")) + " ]")
elif (verb, resource) == ("create", "partialImport"):
    added = int(os.environ.get("STUB_ADDED", "0"))
    results = ['{\n    "action" : "ADDED",\n    "resourceType" : "CLIENT"\n  }'] * added
    results.append('{\n    "action" : "SKIPPED",\n    "resourceType" : "CLIENT"\n  }')
    print('{\n  "overwritten" : 0,\n  "added" : %d,\n  "skipped" : 4,\n  "results" : [ %s ]\n}' % (added, ", ".join(results)))
elif (verb, resource) == ("get", "clients"):
    client = option("-q").split("=", 1)[1]
    if client != os.environ.get("STUB_MISSING_CLIENT"):
        print(f"id-{client}")
elif (verb, resource) == ("get", "realms/backoffice"):
    print(state["pinned"])
elif (verb, resource) == ("update", "realms/backoffice"):
    if "browserFlow" in sets():
        state["pinned"] = sets()["browserFlow"]
elif option("-r") != "backoffice":
    pass
elif (verb, resource) == ("get", "authentication/flows"):
    csv({"alias": alias, "id": flow["id"]} for alias, flow in state["flows"].items())
elif (verb, resource) == ("create", "authentication/flows"):
    state["flows"][sets()["alias"]] = {"id": "flow-" + sets()["alias"], "executions": [], "subflows": []}
elif verb == "delete" and parts[:2] == ["authentication", "flows"]:
    state["flows"] = {a: f for a, f in state["flows"].items() if f["id"] != parts[2]}
elif parts[:2] == ["authentication", "flows"] and parts[3:] == ["executions"] and verb == "get":
    csv(state["flows"][top(parts[2])]["executions"])
elif parts[:2] == ["authentication", "flows"] and parts[3:] == ["executions"] and verb == "update":
    change = json().loads(body)
    execution = next(e for e in state["flows"][top(parts[2])]["executions"] if e["id"] == change["id"])
    execution.update(requirement=change["requirement"], priority=change["priority"])
elif parts[:2] == ["authentication", "flows"] and parts[3] == "executions" and verb == "create":
    flow = state["flows"][top(parts[2])]
    level = 0 if parts[2] in state["flows"] else 1
    index = len([e for e in flow["executions"] if e["level"] == level])
    execution = {"id": f"ex-{len(flow['executions'])}", "level": level, "index": index, "priority": index, "requirement": "DISABLED"}
    if parts[4] == "flow":
        execution.update(providerId=None, displayName=sets()["alias"])
        flow["subflows"].append(sets()["alias"])
    else:
        execution.update(providerId=sets()["provider"], displayName=sets()["provider"])
        if level == 1:
            execution["requirement"] = "REQUIRED" if index == 0 else "DISABLED"
    flow["executions"].append(execution)
elif verb == "create" and parts[:2] == ["authentication", "executions"]:
    config = json().loads(body)
    config_id = f"config-{len(state['configs'])}"
    state["configs"][config_id] = config
    for flow in state["flows"].values():
        for execution in flow["executions"]:
            if execution["id"] == parts[2]:
                execution.update(authenticationConfig=config_id, alias=config["alias"])
elif (verb, parts[:2]) == ("update", ["authentication", "config"]):
    state["configs"][parts[2]] = {k: v for k, v in json().loads(body).items() if k != "id"}
elif (verb, parts[:2]) == ("get", ["authentication", "config"]):
    print(json().dumps({"id": parts[2]} | state["configs"][parts[2]], indent=2, separators=(",", " : ")))
elif (verb, resource) == ("get", "roles"):
    csv({"name": r, "composite": bool(c)} for r, c in state["roles"].items())
elif verb == "get" and parts[0] == "roles" and parts[2] == "composites":
    csv({"name": r} for r in state["roles"][parts[1]])
elif verb == "get" and parts[0] == "roles" and parts[2] == "groups":
    csv({"name": g} for g in state["exempt_groups"])
elif (verb, resource) == ("get", "group-by-path/panel-test-accounts"):
    csv([{"id": "group-test"}])
elif (verb, resource) == ("get", "groups/group-test/members"):
    csv({"username": u} for u, user in state["users"].items() if "/panel-test-accounts" in user["groups"])
elif (verb, resource) == ("get", "users"):
    queries = dict(args[i + 1].split("=", 1) for i, a in enumerate(args) if a == "-q")
    username = queries["username"]
    csv([{"id": "user-" + username}] if username in state["users"] else [])
elif (verb, resource) == ("create", "users"):
    user = json().loads(body)
    username, credentials = user.pop("username"), user.pop("credentials")
    state["users"][username] = {**user, "roles": [], "password": credentials[0]["value"]}
elif verb == "add-roles" and "--cclientid" not in args:
    roles = state["users"][option("--uusername")]["roles"]
    roles += [args[i + 1] for i, a in enumerate(args) if a == "--rolename" and args[i + 1] not in roles]
save()
"""


def execution(id, level, index, provider, requirement, config=None, display=None):
    return {"id": id, "level": level, "index": index, "priority": 10 * (index + 1), "providerId": provider,
            "displayName": display or provider, "requirement": requirement,
            "alias": None if config is None else "totp-unless-exempt", "authenticationConfig": config}


# The flow browser-totp of the realm file (alias, subflow, executions), with the requirement of its TOTP form.
def browser_totp(requirement="REQUIRED", alias="browser-totp", config="config-file"):
    return alias, {
        "id": f"flow-{alias}",
        "subflows": [f"{alias} forms"],
        "executions": [
            execution("ex-cookie", 0, 0, "auth-cookie", "ALTERNATIVE"),
            execution("ex-forms", 0, 1, None, "ALTERNATIVE", display=f"{alias} forms"),
            execution("ex-password", 1, 0, "auth-username-password-form", "REQUIRED"),
            execution("ex-otp", 1, 1, "auth-conditional-otp-form", requirement, config=config),
        ],
    }


# The flow browser-otp before docs/features/admin-totp: an OTP form for every account.
def browser_otp(requirement="REQUIRED"):
    return "browser-otp", {
        "id": "flow-browser-otp",
        "subflows": ["browser-otp forms"],
        "executions": [
            execution("old-cookie", 0, 0, "auth-cookie", "ALTERNATIVE"),
            execution("old-forms", 0, 1, None, "ALTERNATIVE", display="browser-otp forms"),
            execution("old-password", 1, 0, "auth-username-password-form", "REQUIRED"),
            execution("old-otp", 1, 1, "auth-otp-form", requirement),
        ],
    }


# The built-in flow reset credentials as the realm file has it (the step of the e-mail forces the login, no step resets the
# one-time code) and as a realm made before it has it (the e-mail logs the user in, the conditional subflow resets the code).
def reset_credentials(forced=True):
    steps = [execution("r-choose", 0, 0, "reset-credentials-choose-user", "REQUIRED"),
             execution("r-email", 0, 1, "reset-credential-email", "REQUIRED", config="config-reset" if forced else None),
             execution("r-password", 0, 2, "reset-password", "REQUIRED")]
    if forced:
        return {"id": "flow-reset", "subflows": [], "executions": steps}
    return {"id": "flow-reset", "subflows": ["Reset - Conditional OTP"], "executions": steps + [
        execution("r-sub", 0, 3, None, "CONDITIONAL", display="Reset - Conditional OTP"),
        execution("r-cond", 1, 0, "conditional-user-configured", "REQUIRED"),
        execution("r-otp", 1, 1, "reset-otp", "REQUIRED")]}


BUILT_IN = {"browser": {"id": "flow-browser", "subflows": [], "executions": [execution("b-cookie", 0, 0, "auth-cookie", "ALTERNATIVE")]},
            "direct grant": {"id": "flow-direct-grant", "subflows": [], "executions": []},
            "reset credentials": reset_credentials()}
CONFIG = {"config-file": {"alias": "totp-unless-exempt", "config": {"skipOtpRole": "totp-exempt", "defaultOtpOutcome": "force"}},
          "config-reset": {"alias": "reset-force-login", "config": {"force-login": "true"}}}
ROLES = {"default-roles-backoffice": ["offline_access", "uma_authorization"], "offline_access": [], "uma_authorization": [],
         "admin": [], "totp-exempt": []}


# The test accounts of the panel as the job creates them (the stub keeps the password to compare it).
def test_users(enabled=True, password=None):
    """The test accounts as the job creates them: the profile of the realm file (Keycloak asks an account without its e-mail
    and name to fill them in after the password, so the tools could not log in), the state of the chart, its password."""
    realm = json.loads((REPO / "infra/keycloak/realms/backoffice.json").read_text())
    profile = {user["username"]: {key: user[key] for key in ("email", "emailVerified", "firstName", "lastName")}
               for user in realm["users"] if "/panel-test-accounts" in user.get("groups", [])}
    return {f"test-{role}": {**profile[f"test-{role}"], "enabled": enabled, "groups": ["/panel-test-accounts"],
                             "roles": ["admin", "totp-exempt"] if role == "admin" else ["totp-exempt"],
                             "password": password or PANEL_PASSWORD}
            for role in ("admin", "support", "warehouse", "marketing")}


def state(pinned="browser-totp", flows=(browser_totp(),), configs=None, roles=None, exempt_groups=(), users=None):
    """The realm backoffice in Keycloak; by default as created from the realm file, without the users the chart drops."""
    return {"pinned": pinned, "flows": BUILT_IN | dict(flows), "configs": CONFIG if configs is None else configs,
            "roles": ROLES if roles is None else roles, "exempt_groups": list(exempt_groups), "users": users or {}}


EXPECTED_SHAPE = "0,0,auth-cookie,ALTERNATIVE\n0,1,browser-totp forms,ALTERNATIVE\n1,0,auth-username-password-form,REQUIRED\n1,1,auth-conditional-otp-form,totp-unless-exempt"
LOGOUT = "create logout-all -r backoffice"
PIN = "update realms/backoffice --merge -s browserFlow=browser-totp"

ADMIN_PASSWORD = 'admin-"pass\\word'
STORE_SECRET = 'store-"secret\\$x'
API_SECRET = 'api-"secret\\x'
ACCOUNTS_SECRET = 'accounts-"secret\\y'
PANEL_PASSWORD = 'panel-"test\\password'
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
    def run_job(self, realms="master", case="ci", files=None, keycloak=None, runs=1, **env):
        """Runs the job `runs` times against one Keycloak (keycloak: the realm backoffice, state()); the calls and the
        bodies are those of the last run, the state of the realm backoffice after it is in self.after."""
        with tempfile.TemporaryDirectory() as tmp:
            root = pathlib.Path(tmp)
            (root / "realms").mkdir()
            for key, text in (realm_files(case) | (files or {})).items():
                (root / "realms" / key).write_text(text)
            kcadm = root / "kcadm.sh"
            kcadm.write_text(KCADM.replace("#!PYTHON", f"#!{sys.executable} -IS", 1))
            kcadm.chmod(0o755)
            (root / "state.marshal").write_bytes(marshal.dumps(keycloak or state()))
            log = root / "log"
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
                "BACKOFFICE_API_CLIENT_SECRET": API_SECRET,
                "KEYCLOAK_ACCOUNTS_CLIENT_SECRET": ACCOUNTS_SECRET,
                "PANEL_TEST_PASSWORD": PANEL_PASSWORD,
                **env,
            }
            for _ in range(runs):
                log.write_text("")
                for body in root.glob("stdin-*"):
                    body.unlink()
                result = subprocess.run(["sh", str(SCRIPT)], env=variables, capture_output=True, text=True)
            self.after = marshal.loads((root / "state.marshal").read_bytes())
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
        secrets = {"${STORE_CLIENT_SECRET}": STORE_SECRET, "${BACKOFFICE_API_CLIENT_SECRET}": API_SECRET, "${KEYCLOAK_ACCOUNTS_CLIENT_SECRET}": ACCOUNTS_SECRET}
        for client in document.get("clients", []):
            client["secret"] = secrets.get(client.get("secret"), client.get("secret"))
            if client["secret"] is None:
                del client["secret"]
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
            api = json.loads(files["backoffice.client.backoffice-api.json"]) | {"secret": API_SECRET}
            self.assertEqual(api, self.body(bodies, "update clients/id-backoffice-api -r backoffice "), realms)
            for call in calls:
                if call.startswith("update "):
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
        # The footer of the theme worf-store links the store and its privacy policy with this text.
        self.assertEqual(store_url, texts["storeUrl"])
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

    def test_the_verification_link_of_the_realm_shop_lives_a_day_on_every_run(self):
        # The registration link of a customer (store-design spec, „Strony logowania realmu shop”); the import does not
        # change the attributes of an existing realm.
        settings = json.loads(realm_files("ci")["shop.settings.json"])
        self.assertEqual("86400", settings["attributes"]["actionTokenGeneratedByUserLifespan.verify-email"])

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
            for secret in (ADMIN_PASSWORD, STORE_SECRET, API_SECRET, ACCOUNTS_SECRET, SMTP_PASSWORD, PANEL_PASSWORD):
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

    def test_nothing_is_deleted_or_overwritten_in_a_realm_of_the_current_shape(self):
        for realms in ("master", "master,shop,backoffice"):
            result, calls, _, _ = self.run_job(realms=realms)
            self.assertEqual(0, result.returncode, result.stderr)
            for call in calls:
                self.assertFalse(call.startswith("delete"), call)
                self.assertNotIn("OVERWRITE", call)

    def test_a_failing_call_fails_the_job(self):
        for failing in ("partialImport", "update realms/shop", "update clients/id-store", "config credentials",
                        "get authentication/flows", "add-roles --uusername", "get roles", "get realms/backoffice",
                        "required-actions/CONFIGURE_TOTP", "create users", "add-roles --uusername test-admin"):
            result, _, _, _ = self.run_job(realms="master,shop,backoffice", STUB_FAIL=failing)
            self.assertNotEqual(0, result.returncode, failing)
        for failing in ("create authentication/flows", "create authentication/executions", "update authentication/flows",
                        "delete authentication/flows", "update realms/backoffice --merge -s", "create logout-all"):
            result, _, _, _ = self.run_job(realms="master,shop,backoffice", keycloak=state("browser-otp", [browser_otp()]),
                                           STUB_FAIL=failing)
            self.assertNotEqual(0, result.returncode, failing)

    def test_a_placeholder_of_a_variable_left_in_a_realm_file_stops_before_any_change(self):
        """A client must never get a secret known from the repository (docs/features/admin-totp/spec.md)."""
        for text in ('{"secret": "${OTHER_SECRET}"}', '{"secret": "${BACKOFFICE_API_CLIENT_SECRET}"}'):
            env = {"BACKOFFICE_API_CLIENT_SECRET": ""} if "BACKOFFICE" in text else {}
            result, calls, _, _ = self.run_job(files={"backoffice.client.backoffice-api.json": text}, **env)
            self.assertNotEqual(0, result.returncode, text)
            self.assertIn("backoffice.client.backoffice-api.json", result.stderr, text)
            self.assertEqual([], [call for call in calls if call.startswith(("update ", "create ", "add-roles", "delete "))], text)
        # The message keys of Keycloak (${role_...}) are not placeholders.
        self.assertIn("${role_", realm_files("ci")["shop.json"])

    # The TOTP of the panel in the realm backoffice (docs/features/admin-totp/spec.md, "Job").

    def test_the_service_account_of_the_api_gets_its_roles_on_every_run(self):
        for realms in ("master", "master,shop,backoffice"):
            result, calls, _, _ = self.run_job(realms=realms)
            self.assertEqual(0, result.returncode, result.stderr)
            self.assertIn(
                "add-roles --uusername service-account-backoffice-api --cclientid realm-management --rolename view-users"
                " --rolename query-users --rolename manage-users --rolename manage-realm -r backoffice",
                calls,
            )

    def test_configure_totp_is_not_a_default_action_on_every_run(self):
        result, calls, _, _ = self.run_job(realms="master,shop,backoffice")
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertIn("update authentication/required-actions/CONFIGURE_TOTP --merge -s defaultAction=false -r backoffice", calls)

    def test_the_reset_of_the_password_forces_the_login_and_does_not_reset_the_code_on_every_run(self):
        """T16: the link of the reset must not log the user in without the one-time code."""
        document = json.loads(realm_files("ci")["backoffice.json"])
        reset = next(f for f in document["authenticationFlows"] if f["alias"] == "reset credentials")
        self.assertEqual(["reset-credentials-choose-user", "reset-credential-email", "reset-password"],
                         [e["authenticator"] for e in reset["authenticationExecutions"]])
        forced = next(c for c in document["authenticatorConfig"] if c["alias"] == "reset-force-login")
        self.assertEqual({"force-login": "true"}, forced["config"])
        settings = json.loads(realm_files("ci")["backoffice.settings.json"])
        self.assertEqual("worf-panel", settings["loginTheme"])
        self.assertNotIn("resetPasswordAllowed", settings, "the job switches the reminder on only after the flow is safe")
        enable = "update realms/backoffice --merge -s resetPasswordAllowed=true -r backoffice"

        # The first run on a realm of the older shape makes the flow safe, and only then switches the reminder on.
        older = state(flows=[browser_totp(), ("reset credentials", reset_credentials(forced=False))])
        _, calls, _, _ = self.run_job(realms="master,shop,backoffice", keycloak=older)
        safe = [i for i, c in enumerate(calls) if c.startswith(("update authentication/flows/reset%20credentials", "create authentication/executions/r-email/config"))]
        self.assertEqual(2, len(safe))
        self.assertGreater(calls.index(enable), max(safe))

        older = state(flows=[browser_totp(), ("reset credentials", reset_credentials(forced=False))])
        result, calls, _, _ = self.run_job(realms="master,shop,backoffice", keycloak=older, runs=2)
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual(1, calls.count(enable), "every run switches the reminder on")
        flow = self.after["flows"]["reset credentials"]
        self.assertEqual("DISABLED", next(e for e in flow["executions"] if e["id"] == "r-sub")["requirement"])
        email = next(e for e in flow["executions"] if e["id"] == "r-email")
        self.assertEqual({"force-login": "true"}, self.after["configs"][email["authenticationConfig"]]["config"])
        self.assertEqual([], [c for c in calls if c.startswith(("update authentication/flows", "update authentication/config", "create authentication/executions"))],
                         "the second run changes nothing")

    def test_the_pinned_flow_of_the_current_shape_is_left_as_it_is_with_the_switch_of_the_panel(self):
        """T1: the job never changes the requirement of the TOTP form, the state the panel sets."""
        for requirement in ("REQUIRED", "DISABLED"):
            keycloak = state(flows=[browser_totp(requirement)], users=test_users())
            result, calls, _, _ = self.run_job(realms="master,shop,backoffice", keycloak=keycloak, runs=2)
            self.assertEqual(0, result.returncode, result.stderr)
            self.assertEqual(keycloak, self.after, requirement)
            changes = [c for c in calls if c.startswith(("create authentication", "update authentication/flows", "delete", LOGOUT, PIN))]
            self.assertEqual([], changes, requirement)
            self.assertIn(f"the TOTP of the panel is {requirement}", result.stdout)

    def test_the_first_migration_builds_the_flow_and_ends_every_session_before_and_after_pinning_it(self):
        """From browser-otp (in either mode) or the built-in browser: TOTP required, which is stricter (T6)."""
        for pinned, flows in (("browser-otp", [browser_otp("REQUIRED")]), ("browser-otp", [browser_otp("DISABLED")]),
                              ("browser", [browser_otp("REQUIRED")])):
            result, calls, bodies, _ = self.run_job(realms="master,shop,backoffice", keycloak=state(pinned, flows))
            self.assertEqual(0, result.returncode, result.stderr)
            where = f"{pinned} {flows[0][1]['executions'][3]['requirement']}"
            self.assertEqual("browser-totp", self.after["pinned"], where)
            self.assertNotIn("browser-otp", self.after["flows"], where)
            self.assertIn("browser", self.after["flows"], where)
            self.assertEqual(EXPECTED_SHAPE, self.shape(self.after), where)
            self.assertEqual("REQUIRED", self.otp(self.after)["requirement"], where)
            config = self.after["configs"][self.otp(self.after)["authenticationConfig"]]
            self.assertEqual({"alias": "totp-unless-exempt", "config": {"skipOtpRole": "totp-exempt", "defaultOtpOutcome": "force"}}, config)
            order = [c for c in calls if c in (LOGOUT, PIN) or c.startswith("delete authentication/flows/flow-browser-otp")]
            self.assertEqual([LOGOUT, PIN, LOGOUT, "delete authentication/flows/flow-browser-otp -r backoffice"], order, where)
            # The requirement of every execution is set with the priority Keycloak gave it.
            for call, text in bodies:
                if call.startswith("update authentication/flows/browser-totp/executions"):
                    self.assertEqual({"id", "requirement", "priority"}, set(json.loads(text)), call)

    def test_a_failed_first_logout_stops_before_the_pinning_and_the_next_run_does_it_all(self):
        keycloak = state("browser-otp", [browser_otp()])
        result, calls, _, _ = self.run_job(realms="master,shop,backoffice", keycloak=keycloak, STUB_FAIL=LOGOUT)
        self.assertNotEqual(0, result.returncode)
        self.assertEqual("browser-otp", self.after["pinned"])
        self.assertNotIn(PIN, calls)
        result, calls, _, _ = self.run_job(realms="master,shop,backoffice", keycloak=keycloak, runs=2,
                                           STUB_FAIL=LOGOUT, STUB_FAIL_NTH="1")
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual([LOGOUT, PIN, LOGOUT], [c for c in calls if c in (LOGOUT, PIN)])
        self.assertEqual("browser-totp", self.after["pinned"])
        self.assertEqual(["browser", "direct grant", "reset credentials", "browser-totp"], list(self.after["flows"]))

    def test_a_failed_second_logout_fails_the_job_after_the_pinning(self):
        keycloak = state("browser-otp", [browser_otp()])
        result, calls, _, _ = self.run_job(realms="master,shop,backoffice", keycloak=keycloak, STUB_FAIL=LOGOUT, STUB_FAIL_NTH="2")
        self.assertNotEqual(0, result.returncode)
        self.assertEqual([LOGOUT, PIN, LOGOUT], [c for c in calls if c in (LOGOUT, PIN)])
        self.assertEqual("browser-totp", self.after["pinned"])

    def test_an_older_shape_of_the_flow_hands_its_switch_over_to_the_new_alias(self):
        """A change of the shape in the repository gets a new alias: the state set in the panel stays (T1)."""
        for requirement, logout in (("DISABLED", False), ("REQUIRED", False)):
            old = browser_totp(requirement, alias="browser-totp-old", config="config-old")
            configs = CONFIG | {"config-old": CONFIG["config-file"]}
            result, calls, _, _ = self.run_job(realms="master,shop,backoffice",
                                               keycloak=state("browser-totp-old", [old], configs=configs))
            self.assertEqual(0, result.returncode, result.stderr)
            self.assertEqual("browser-totp", self.after["pinned"], requirement)
            self.assertEqual(requirement, self.otp(self.after)["requirement"])
            self.assertNotIn("browser-totp-old", self.after["flows"], requirement)
            self.assertEqual(logout, LOGOUT in calls, requirement)

    def test_an_incomplete_flow_that_is_not_pinned_is_built_again(self):
        """Left by an interrupted run (backoffLimit): a flow with no TOTP form, a missing config, a wrong requirement."""
        _, partial = browser_totp()
        partial["executions"] = partial["executions"][:3]
        _, no_config = browser_totp(config="config-missing")
        _, wrong = browser_totp()
        wrong["executions"][2]["requirement"] = "DISABLED"
        for flow in (partial, no_config, wrong):
            configs = CONFIG | {"config-missing": {"alias": "totp-unless-exempt", "config": {}}}
            result, calls, _, _ = self.run_job(realms="master,shop,backoffice",
                                               keycloak=state("browser-otp", [browser_otp(), ("browser-totp", flow)], configs=configs))
            self.assertEqual(0, result.returncode, result.stderr)
            self.assertIn("delete authentication/flows/flow-browser-totp -r backoffice", calls)
            self.assertEqual(EXPECTED_SHAPE, self.shape(self.after))
            self.assertEqual("browser-totp", self.after["pinned"])
            self.assertIn("the incomplete flow browser-totp removed", result.stdout)

    def test_a_pinned_flow_of_another_shape_fails_the_job_without_a_change(self):
        _, password = browser_totp()
        password["executions"][2]["requirement"] = "ALTERNATIVE"
        _, extra = browser_totp()
        extra["executions"].append(execution("ex-extra", 1, 2, "auth-otp-form", "REQUIRED"))
        _, other_role = browser_totp(config="config-other")
        configs = CONFIG | {"config-other": {"alias": "totp-unless-exempt", "config": {"skipOtpRole": "admin", "defaultOtpOutcome": "force"}}}
        for flow in (password, extra, other_role):
            keycloak = state(flows=[("browser-totp", flow)], configs=configs)
            result, calls, _, _ = self.run_job(realms="master,shop,backoffice", keycloak=keycloak)
            self.assertNotEqual(0, result.returncode)
            self.assertIn("is not of the shape of the repository", result.stderr)
            self.assertIn(EXPECTED_SHAPE, result.stderr)
            self.assertEqual(keycloak, self.after)

    def test_only_a_role_given_directly_exempts_an_account(self):
        """T5: totp-exempt in a composite role or in a group, or a TOTP form of the realm with another config, fails the job
        before the flow is pinned or an older one removed."""
        other = browser_totp(alias="browser-other", config="config-other")
        cases = {
            "in default roles": state("browser-otp", [browser_otp()], roles=ROLES | {"default-roles-backoffice": ["offline_access", "totp-exempt"]}),
            "in a role": state("browser-otp", [browser_otp()], roles=ROLES | {"admin": ["totp-exempt"]}),
            "in a group": state("browser-otp", [browser_otp()], exempt_groups=["staff"]),
            "another config": state("browser-otp", [browser_otp(), other], configs=CONFIG | {
                "config-other": {"alias": "x", "config": {"skipOtpRole": "totp-exempt", "defaultOtpOutcome": "skip"}}}),
        }
        for where, keycloak in cases.items():
            result, calls, _, _ = self.run_job(realms="master,shop,backoffice", keycloak=keycloak)
            self.assertNotEqual(0, result.returncode, where)
            self.assertIn("nothing pinned", result.stderr, where)
            self.assertEqual("browser-otp", self.after["pinned"], where)
            self.assertIn("browser-otp", self.after["flows"], where)
            self.assertNotIn(LOGOUT, calls, where)

    def shape(self, keycloak):
        rows = []
        for e in keycloak["flows"]["browser-totp"]["executions"]:
            step = e["providerId"] or e["displayName"]
            last = e["alias"] if e["providerId"] == "auth-conditional-otp-form" else e["requirement"]
            rows.append(f"{e['level']},{e['index']},{step},{last}")
        return "\n".join(rows)

    def otp(self, keycloak):
        return next(e for e in keycloak["flows"]["browser-totp"]["executions"] if e["providerId"] == "auth-conditional-otp-form")

    # The test accounts of the panel (docs/features/admin-totp/spec.md, T12, Job step 6).

    def test_the_missing_test_accounts_are_created_in_their_group_as_the_chart_says(self):
        for case, enabled in (("ci", True), ("prod", False)):
            for realms in ("master", "master,shop,backoffice"):
                result, calls, _, _ = self.run_job(realms=realms, case=case, SMTP_USER="smtp-user", SMTP_PASSWORD="smtp-key")
                self.assertEqual(0, result.returncode, result.stderr)
                self.assertEqual(test_users(enabled), self.after["users"], f"{case} {realms}")
                self.assertEqual(4, len([c for c in calls if c.startswith("create users")]))
                self.assertIn("the test account test-admin created", result.stdout)
                # Created after the TOTP of the panel is in place.
                pinned = max(i for i, c in enumerate(calls) if "CONFIGURE_TOTP" in c)
                self.assertGreater(min(i for i, c in enumerate(calls) if c.startswith("create users")), pinned)

    def test_an_existing_test_account_keeps_its_state_and_its_password(self):
        """make test-accounts switches them during a window: a deployment must not undo it (T12)."""
        users = test_users() | {"test-admin": test_users(enabled=False, password="older")["test-admin"]}
        users["test-support"]["roles"] = []
        result, calls, _, _ = self.run_job(realms="master,shop,backoffice", keycloak=state(users=users), runs=2)
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual([], [c for c in calls if c.startswith("create users")])
        self.assertEqual(test_users(), self.after["users"] | {"test-admin": test_users()["test-admin"]})
        self.assertEqual({"enabled": False, "password": "older"},
                         {k: self.after["users"]["test-admin"][k] for k in ("enabled", "password")})

    def test_a_test_login_outside_the_group_or_another_member_of_the_group_changes_no_account(self):
        outside = {"test-admin": {"enabled": True, "groups": [], "roles": ["admin"], "password": "own"}}
        member = {"jan": {"enabled": True, "groups": ["/panel-test-accounts"], "roles": ["support"], "password": "own"}}
        for where, users, message in (("outside", outside, "is not in the group panel-test-accounts"),
                                      ("member", member, "has the account jan, which is no test account")):
            keycloak = state(users=users)
            result, calls, _, _ = self.run_job(realms="master,shop,backoffice", keycloak=keycloak)
            self.assertNotEqual(0, result.returncode, where)
            self.assertIn(message, result.stderr, where)
            self.assertEqual(users, self.after["users"], where)
            self.assertEqual([], [c for c in calls if c.startswith(("create users", "add-roles --uusername test-"))], where)

    def test_the_settings_of_the_test_accounts_are_checked_before_any_change(self):
        for env, message in (({"PANEL_TEST_PASSWORD": ""}, "PANEL_TEST_PASSWORD"),):
            result, calls, _, _ = self.run_job(realms="master,shop,backoffice", **env)
            self.assertNotEqual(0, result.returncode, env)
            self.assertIn(message, result.stderr)
            self.assertEqual([], [c for c in calls if c.startswith(("update ", "create ", "add-roles", "delete "))], env)

    def test_a_client_of_the_file_missing_in_keycloak_fails_the_job(self):
        result, _, _, _ = self.run_job(realms="master,shop,backoffice", STUB_MISSING_CLIENT="store")
        self.assertNotEqual(0, result.returncode)
        self.assertIn("client store", result.stderr)


if __name__ == "__main__":
    unittest.main()
