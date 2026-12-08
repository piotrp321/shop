"""make -C infra/k8s test-accounts: scripts/test-accounts.sh (ROTATE and its confirmation, the password from the Secret,
kubectl exec into Keycloak) against a stub of docker, and scripts/test-accounts-keycloak.sh (kcadm in the Keycloak
container) against a stub of kcadm (docs/features/admin-totp/spec.md, T12)."""

import base64
import os
import pathlib
import re
import subprocess
import tempfile
import unittest

from support import REPO, name, of_kind
from test_create_admin import stub

HOST_SCRIPT = REPO / "infra/k8s/scripts/test-accounts.sh"
KEYCLOAK_SCRIPT = REPO / "infra/k8s/scripts/test-accounts-keycloak.sh"
ADMIN_PASSWORD = "bootstrap-admin-password-123"
PANEL_PASSWORD = "Panel-test.password_42~"
ACCOUNTS = ["test-admin", "test-support", "test-warehouse", "test-marketing"]

# Stub of kcadm.sh: one line per call in $STUB_LOG; every account is found (id-<login>) and is in the group, except the
# logins of STUB_MISSING and STUB_OUTSIDE (in another group); `enabled` reads STUB_ENABLED; the body of a password reset
# goes to $STUB_DIR/password-<id>; fails on STUB_FAIL.
KCADM = r"""#!/bin/sh
echo "$*" >> "$STUB_LOG"
[ "$1 $2" != "config credentials" ] || printf '%s' "${KC_CLI_PASSWORD:-}" > "$STUB_DIR/login"
if [ -n "${STUB_FAIL:-}" ]; then
  case "$*" in *"$STUB_FAIL"*) echo "stub: failing on purpose" >&2; exit 1 ;; esac
fi
case "$1 $2" in
  "get users")
    login="$(printf '%s\n' "$@" | sed -n 's/^username=//p')"
    case " ${STUB_MISSING:-} " in *" $login "*) ;; *) echo "id-$login" ;; esac ;;
  "get users/"*"/groups")
    id="${2#users/}" id="${id%/groups}"
    case " ${STUB_OUTSIDE:-} " in *" ${id#id-} "*) echo "/other" ;; *) echo "/panel-test-accounts" ;; esac ;;
  "get users/"*) echo "${STUB_ENABLED:-false}" ;;
  "update users/"*"/reset-password") id="${2#users/}"; cat > "$STUB_DIR/password-${id%/reset-password}" ;;
esac
"""


def accounts_of(path, variable):
    return re.search(rf'^\s*{variable}="([^"]*)"', path.read_text(), re.M).group(1).split()


class TestAccountsInKeycloakTest(unittest.TestCase):
    def run_script(self, mode, password=None, **env):
        with tempfile.TemporaryDirectory() as tmp:
            kcadm = stub(tmp, "kcadm.sh", KCADM)
            log = pathlib.Path(tmp) / "log"
            log.write_text("")
            variables = {
                "PATH": os.environ["PATH"],
                "HOME": tmp,
                "TMPDIR": tmp,
                "KCADM": str(kcadm),
                "STUB_LOG": str(log),
                "STUB_DIR": tmp,
                "KC_BOOTSTRAP_ADMIN_USERNAME": "admin",
                "KC_BOOTSTRAP_ADMIN_PASSWORD": ADMIN_PASSWORD,
                **env,
            }
            # As test-accounts.sh sends it: the script on the standard input of `sh -s`, the password line in front.
            script = (f"password='{password}'\n" if password else "") + KEYCLOAK_SCRIPT.read_text()
            result = subprocess.run(["sh", "-s", "--", mode], input=script, env=variables, capture_output=True, text=True)
            login = pathlib.Path(tmp) / "login"
            bodies = {path.name.removeprefix("password-id-"): path.read_text() for path in pathlib.Path(tmp).glob("password-*")}
            return result, log.read_text().splitlines(), login.read_text() if login.exists() else None, bodies

    def changes(self, calls):
        return [" ".join(call.split()[:4]) for call in calls if call.split()[0] in ("create", "update", "delete", "add-roles", "remove-roles", "set-password")]

    def test_the_accounts_are_those_of_keycloak_config(self):
        self.assertEqual(ACCOUNTS, accounts_of(KEYCLOAK_SCRIPT, "accounts"))
        realms = next(d for d in of_kind("ci", "ConfigMap") if name(d) == "keycloak-realms")["data"]
        created = [key.removeprefix("backoffice.test-account.").removesuffix(".json") for key in realms
                   if key.startswith("backoffice.test-account.")]
        self.assertEqual(sorted(ACCOUNTS), sorted(created))

    def test_on_enables_every_test_account_and_changes_nothing_else(self):
        result, calls, login, bodies = self.run_script("on")
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual(ADMIN_PASSWORD, login)
        self.assertEqual([f"update users/id-{account} -r backoffice" for account in ACCOUNTS], self.changes(calls))
        for call in self.changes(calls):
            self.assertIn("enabled=true", next(c for c in calls if c.startswith(call)))
        self.assertEqual({}, bodies)

    def test_off_disables_every_test_account_and_ends_its_sessions(self):
        result, calls, _, _ = self.run_script("off")
        self.assertEqual(0, result.returncode, result.stderr)
        expected = []
        for account in ACCOUNTS:
            expected += [f"update users/id-{account} -r backoffice", f"create users/id-{account}/logout -r backoffice"]
        self.assertEqual(expected, self.changes(calls))
        self.assertTrue(all("enabled=false" in call for call in calls if call.startswith("update users/")))
        self.assertIn("test-marketing disabled, its sessions ended", result.stdout)

    def test_status_prints_each_account_and_changes_nothing(self):
        result, calls, _, _ = self.run_script("status", STUB_ENABLED="true")
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual([], self.changes(calls))
        self.assertEqual([f"{account} enabled=true" for account in ACCOUNTS], result.stdout.splitlines())

    def test_every_account_is_looked_up_exactly_in_the_realm_backoffice(self):
        _, calls, _, _ = self.run_script("status")
        searches = [call.split() for call in calls if call.startswith("get users ")]
        self.assertEqual([f"username={account}" for account in ACCOUNTS], [next(p for p in s if p.startswith("username=")) for s in searches])
        for search in searches:
            self.assertIn("exact=true", search)
            self.assertIn("backoffice", search)

    def test_an_account_missing_or_outside_the_group_changes_nothing(self):
        for env in ({"STUB_MISSING": "test-marketing"}, {"STUB_OUTSIDE": "test-marketing"}, {"STUB_OUTSIDE": "test-admin"}):
            for mode in ("on", "off"):
                result, calls, _, bodies = self.run_script(mode, password=PANEL_PASSWORD, **env)
                self.assertEqual(3, result.returncode, (env, mode))
                self.assertEqual([], self.changes(calls), (env, mode))
                self.assertEqual({}, bodies)
                self.assertIn("nothing changed", result.stderr)

    def test_with_a_password_it_is_set_first_through_a_file_and_never_shown(self):
        for mode in ("on", "off"):
            result, calls, _, bodies = self.run_script(mode, password=PANEL_PASSWORD)
            self.assertEqual(0, result.returncode, result.stderr)
            self.assertEqual(set(ACCOUNTS), set(bodies))
            for body in bodies.values():
                self.assertEqual('{"type": "password", "value": "%s", "temporary": false}' % PANEL_PASSWORD, body)
            changes = self.changes(calls)
            self.assertEqual(f"update users/id-test-admin/reset-password -r backoffice", changes[0])
            for call in calls:
                self.assertNotIn(PANEL_PASSWORD, call)
                self.assertNotIn(ADMIN_PASSWORD, call)
            self.assertNotIn(PANEL_PASSWORD, result.stdout + result.stderr)

    def test_a_failure_of_kcadm_stops_it_with_an_error(self):
        for failing in ("config credentials", "users/id-test-support/groups", "update users/id-test-warehouse", "logout", "reset-password"):
            result, _, _, _ = self.run_script("off", password=PANEL_PASSWORD, STUB_FAIL=failing)
            self.assertNotEqual(0, result.returncode, failing)
            self.assertNotEqual(3, result.returncode, failing)

    def test_a_bad_mode_changes_nothing(self):
        for mode in ("", "enable", "ON"):
            result, calls, _, _ = self.run_script(mode)
            self.assertEqual(2, result.returncode, mode)
            self.assertEqual([], calls, mode)


# Stub of docker (the kubectl wrapper of tools.sh): one line of arguments per call in $STUB_LOG; the read of the Secret prints
# STUB_SECRET (the base64 value of PANEL_TEST_PASSWORD); the exec keeps its standard input in $STUB_DIR/stdin and exits with
# STUB_STATUS.
DOCKER = r"""#!/bin/sh
echo "$*" >> "$STUB_LOG"
case "$*" in
  *"get secret shop-secrets"*) printf '%s' "${STUB_SECRET:-}" ;;
  *" exec "*) cat > "$STUB_DIR/stdin"; echo "inside keycloak"; exit "${STUB_STATUS:-0}" ;;
esac
"""


class TestAccountsTest(unittest.TestCase):
    def run_script(self, *args, answer="", kube_dir=True, secret=PANEL_PASSWORD, **env):
        with tempfile.TemporaryDirectory() as tmp:
            bin_dir = pathlib.Path(tmp) / "bin"
            bin_dir.mkdir()
            stub(bin_dir, "docker", DOCKER)
            kube = pathlib.Path(tmp) / "kube"
            kube.mkdir()
            (kube / "config").write_text("apiVersion: v1\n")
            log = pathlib.Path(tmp) / "log"
            log.write_text("")
            variables = {
                "PATH": f"{bin_dir}:{os.environ['PATH']}",
                "HOME": tmp,
                "STUB_LOG": str(log),
                "STUB_DIR": tmp,
                "STUB_SECRET": base64.b64encode(secret.encode()).decode(),
                "TOOLS_CACHE": str(pathlib.Path(tmp) / "cache"),
                **({"KUBE_DIR": str(kube)} if kube_dir is True else {"KUBE_DIR": kube_dir} if kube_dir else {}),
                **env,
            }
            result = subprocess.run(["sh", str(HOST_SCRIPT), *args], input=answer, env=variables, capture_output=True, text=True)
            stdin = pathlib.Path(tmp) / "stdin"
            return result, log.read_text().splitlines(), stdin.read_text() if stdin.exists() else None

    def exec_call(self, calls):
        execs = [call.split() for call in calls if " exec " in f" {call} "]
        self.assertEqual(1, len(execs), calls)
        call = execs[0]
        self.assertEqual(["-n", "shop"], call[call.index("exec") - 2:call.index("exec")])
        return call[call.index("exec") + 2:]

    def test_on_and_off_run_the_script_in_the_keycloak_container_without_asking(self):
        for flag, mode in (("1", "on"), ("0", "off")):
            result, calls, stdin = self.run_script(flag)
            self.assertEqual(0, result.returncode, result.stderr)
            self.assertEqual(["deploy/keycloak", "-c", "keycloak", "--", "sh", "-s", "--", mode], self.exec_call(calls))
            self.assertEqual(KEYCLOAK_SCRIPT.read_text(), stdin)
            self.assertFalse([call for call in calls if "secret" in call])
            self.assertNotIn("type tak", result.stdout)

    def test_rotate_says_what_it_will_do_and_without_tak_nothing_runs(self):
        for answer in ("nie\n", "\n", "", "TAK\n", "tak tak\n"):
            result, calls, _ = self.run_script("1", "1", answer=answer)
            self.assertEqual(1, result.returncode, repr(answer))
            self.assertEqual([], calls, repr(answer))
            self.assertIn("nothing changed", result.stderr)
            before = result.stdout.split("type tak")[0]
            for part in ("PANEL_TEST_PASSWORD", "shop-secrets", "test accounts", "enables"):
                self.assertIn(part, before)

    def test_rotate_with_tak_sends_the_password_of_the_secret_on_the_standard_input_only(self):
        result, calls, stdin = self.run_script("0", "1", answer="tak\n")
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual(["deploy/keycloak", "-c", "keycloak", "--", "sh", "-s", "--", "off"], self.exec_call(calls))
        self.assertEqual(f"password='{PANEL_PASSWORD}'\n" + KEYCLOAK_SCRIPT.read_text(), stdin)
        for call in calls:
            self.assertNotIn(PANEL_PASSWORD, call)
        self.assertNotIn(PANEL_PASSWORD, result.stdout + result.stderr)

    def test_rotate_refuses_a_password_it_cannot_send_safely(self):
        for secret in ("", "it's", "a b", "x$(id)", 'quote"', "line\nbreak"):
            result, calls, stdin = self.run_script("1", "1", answer="tak\n", secret=secret)
            self.assertEqual(1, result.returncode, repr(secret))
            self.assertIsNone(stdin, repr(secret))
            self.assertIn("nothing changed", result.stderr)
            self.assertFalse([call for call in calls if " exec " in f" {call} "], repr(secret))

    def test_the_exit_code_of_keycloak_is_passed_on(self):
        for status in ("1", "3"):
            result, _, _ = self.run_script("1", STUB_STATUS=status)
            self.assertEqual(int(status), result.returncode)

    def test_bad_arguments_change_nothing(self):
        for args in ((), ("",), ("2",), ("on",), ("1", "2"), ("1", "yes")):
            result, calls, _ = self.run_script(*args, answer="tak\n")
            self.assertEqual(2, result.returncode, args)
            self.assertEqual([], calls, args)

    def test_the_kubeconfig_is_required(self):
        result, calls, _ = self.run_script("1", kube_dir=None)
        self.assertEqual(2, result.returncode)
        self.assertIn("KUBE_DIR", result.stderr)
        self.assertEqual([], calls)
        result, calls, _ = self.run_script("1", kube_dir="/nonexistent")
        self.assertEqual(1, result.returncode)
        self.assertEqual([], calls)


if __name__ == "__main__":
    unittest.main()
