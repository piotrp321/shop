"""make -C infra/k8s otp-remove: scripts/otp-remove.sh (the confirmation, kubectl exec into Keycloak) against a stub of
docker, and scripts/otp-remove-keycloak.sh (kcadm in the Keycloak container) against a stub of kcadm."""

import os
import pathlib
import subprocess
import tempfile
import unittest

from support import REPO
from test_create_admin import DOCKER, stub

HOST_SCRIPT = REPO / "infra/k8s/scripts/otp-remove.sh"
KEYCLOAK_SCRIPT = REPO / "infra/k8s/scripts/otp-remove-keycloak.sh"
ADMIN_PASSWORD = "bootstrap-admin-password-123"

# Stub of kcadm.sh: one line per call in $STUB_LOG; answers the login flow of the realm (STUB_FLOW), the search for the
# user (STUB_USER_ID), the credentials of the user (STUB_CREDENTIALS, lines id,type) and fails on STUB_FAIL.
KCADM = r"""#!/bin/sh
echo "$*" >> "$STUB_LOG"
[ "$1 $2" != "config credentials" ] || printf '%s' "${KC_CLI_PASSWORD:-}" > "$STUB_DIR/login"
if [ -n "${STUB_FAIL:-}" ]; then
  case "$*" in *"$STUB_FAIL"*) echo "stub: failing on purpose" >&2; exit 1 ;; esac
fi
case "$1 $2" in
  "get realms/backoffice") echo "${STUB_FLOW-browser}" ;;
  "get users") [ -z "${STUB_USER_ID:-}" ] || echo "$STUB_USER_ID" ;;
  "get users/"*"/credentials") printf '%s' "${STUB_CREDENTIALS:-}" ;;
esac
"""


class OtpRemoveInKeycloakTest(unittest.TestCase):
    def run_script(self, *args, **env):
        with tempfile.TemporaryDirectory() as tmp:
            kcadm = stub(tmp, "kcadm.sh", KCADM)
            log = pathlib.Path(tmp) / "log"
            log.write_text("")
            variables = {
                "PATH": os.environ["PATH"],
                "HOME": tmp,
                "KCADM": str(kcadm),
                "STUB_LOG": str(log),
                "STUB_DIR": tmp,
                "STUB_USER_ID": "id-jan",
                "KC_BOOTSTRAP_ADMIN_USERNAME": "admin",
                "KC_BOOTSTRAP_ADMIN_PASSWORD": ADMIN_PASSWORD,
                **env,
            }
            result = subprocess.run(["sh", str(KEYCLOAK_SCRIPT), *args], env=variables, capture_output=True, text=True)
            login = pathlib.Path(tmp) / "login"
            return result, log.read_text().splitlines(), login.read_text() if login.exists() else None

    def changes(self, calls):
        return [call for call in calls if call.split()[0] in ("create", "update", "delete", "add-roles", "set-password")]

    def test_removes_only_the_otp_credentials_of_the_user(self):
        result, calls, login = self.run_script("jan", STUB_CREDENTIALS="c-pass,password\nc-otp1,otp\nc-otp2,otp\nc-web,webauthn\n")
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual(ADMIN_PASSWORD, login)
        self.assertEqual(
            ["delete users/id-jan/credentials/c-otp1 -r backoffice", "delete users/id-jan/credentials/c-otp2 -r backoffice"],
            [" ".join(call.split()[:4]) for call in self.changes(calls)],
        )
        self.assertIn("removed 2 OTP", result.stdout)
        self.assertIn("backofficeOtp: required", result.stdout)

    def test_looks_for_the_login_exactly(self):
        _, calls, _ = self.run_script("jan")
        search = next(call for call in calls if call.startswith("get users "))
        for part in ("username=jan", "exact=true", "backoffice"):
            self.assertIn(part, search.split())

    def test_a_user_without_otp_changes_nothing(self):
        result, calls, _ = self.run_script("jan", STUB_CREDENTIALS="c-pass,password\n")
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual([], self.changes(calls))
        self.assertIn("has no OTP", result.stdout)

    def test_a_realm_that_requires_totp_is_refused_before_anything_else(self):
        for flow in ("browser-otp", "", "browser x"):
            result, calls, _ = self.run_script("jan", STUB_FLOW=flow, STUB_CREDENTIALS="c-otp,otp\n")
            self.assertEqual(4, result.returncode, flow)
            self.assertEqual([], self.changes(calls), flow)
            self.assertFalse([call for call in calls if call.startswith("get users")], flow)
            self.assertIn("keycloak.backofficeOtp: conditional", result.stderr, flow)
            self.assertIn("nothing changed", result.stderr, flow)

    def test_no_such_user_changes_nothing(self):
        result, calls, _ = self.run_script("jan", STUB_USER_ID="", STUB_CREDENTIALS="c-otp,otp\n")
        self.assertEqual(3, result.returncode)
        self.assertEqual([], self.changes(calls))
        self.assertIn("no user jan", result.stderr)

    def test_a_failure_of_kcadm_stops_it_with_an_error(self):
        for failing, changed in (("config credentials", 0), ("get realms", 0), ("get users", 0), ("credentials/c-otp1", 1)):
            result, calls, _ = self.run_script("jan", STUB_FAIL=failing, STUB_CREDENTIALS="c-otp1,otp\nc-otp2,otp\n")
            self.assertNotEqual(0, result.returncode, failing)
            self.assertNotIn("removed", result.stdout, failing)
            self.assertEqual(changed, len(self.changes(calls)), failing)
        result, _, _ = self.run_script("jan", STUB_FAIL="credentials/c-otp2", STUB_CREDENTIALS="c-otp1,otp\nc-otp2,otp\n")
        self.assertEqual(1, result.returncode)
        self.assertIn("after 1 removed", result.stderr)

    def test_never_prints_or_passes_the_password_of_the_administrator(self):
        result, calls, _ = self.run_script("jan", STUB_CREDENTIALS="c-otp,otp\n")
        for call in calls:
            self.assertNotIn(ADMIN_PASSWORD, call)
        self.assertNotIn(ADMIN_PASSWORD, result.stdout + result.stderr)

    def test_without_a_login_it_stops(self):
        result, calls, _ = self.run_script()
        self.assertEqual(2, result.returncode)
        self.assertEqual([], calls)


class OtpRemoveTest(unittest.TestCase):
    def run_script(self, *args, answer="tak\n", kube_dir=True, **env):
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
                "TOOLS_CACHE": str(pathlib.Path(tmp) / "cache"),
                **({"KUBE_DIR": str(kube)} if kube_dir is True else {"KUBE_DIR": kube_dir} if kube_dir else {}),
                **env,
            }
            result = subprocess.run(["sh", str(HOST_SCRIPT), *args], input=answer, env=variables, capture_output=True, text=True)
            stdin = pathlib.Path(tmp) / "stdin"
            return result, log.read_text().splitlines(), stdin.read_text() if stdin.exists() else None

    def test_with_tak_it_runs_the_script_in_the_keycloak_container(self):
        result, calls, stdin = self.run_script("jan")
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual(1, len(calls), calls)
        call = calls[0].split()
        self.assertEqual(["deploy/keycloak", "-c", "keycloak", "--", "sh", "-s", "--", "jan"], call[call.index("exec") + 2:])
        self.assertEqual(["-n", "shop"], call[call.index("exec") - 2:call.index("exec")])
        self.assertEqual(KEYCLOAK_SCRIPT.read_text(), stdin)

    def test_it_says_what_it_will_do_before_it_asks(self):
        result, _, _ = self.run_script("jan", answer="nie\n")
        before = result.stdout.split("type tak")[0]
        for part in ("jan", "backoffice", "OTP", "conditional", "required", "shop"):
            self.assertIn(part, before)

    def test_without_the_word_tak_nothing_runs(self):
        for answer in ("nie\n", "\n", "", "TAK\n", "tak tak\n"):
            result, calls, _ = self.run_script("jan", answer=answer)
            self.assertEqual(1, result.returncode, repr(answer))
            self.assertEqual([], calls, repr(answer))
            self.assertIn("nothing changed", result.stderr, repr(answer))

    def test_the_exit_code_of_keycloak_is_passed_on(self):
        for status in ("3", "4"):
            result, _, _ = self.run_script("jan", STUB_STATUS=status)
            self.assertEqual(int(status), result.returncode)

    def test_the_login_is_required_and_checked(self):
        for args in ((), ("",), ("Jan",), ("jan kowalski",), ("-jan",)):
            result, calls, _ = self.run_script(*args)
            self.assertEqual(2, result.returncode, args)
            self.assertEqual([], calls, args)

    def test_the_kubeconfig_is_required(self):
        result, calls, _ = self.run_script("jan", kube_dir=None)
        self.assertEqual(2, result.returncode)
        self.assertIn("KUBE_DIR", result.stderr)
        self.assertEqual([], calls)
        result, calls, _ = self.run_script("jan", kube_dir="/nonexistent")
        self.assertEqual(1, result.returncode)
        self.assertEqual([], calls)


if __name__ == "__main__":
    unittest.main()
