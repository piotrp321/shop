"""make -C infra/k8s staff-token: scripts/staff-token.sh against a stub of docker (kubectl) and of python3 (kc_login.py):
the password of the Secret reaches the login only by the name STAFF_PASSWORD, the session only the file of TOKEN_FILE
(docs/features/admin-totp/spec.md, T14)."""

import base64
import os
import pathlib
import stat
import subprocess
import tempfile
import unittest

from support import REPO
from test_create_admin import stub

SCRIPT = REPO / "infra/k8s/scripts/staff-token.sh"
PASSWORD = "Panel-test.password_42~"
SESSION = '{"access_token": "a", "refresh_token": "r", "token_url": "https://auth.example.test/t"}\n'

# Stub of docker (the kubectl wrapper of tools.sh): one line of arguments per call in $STUB_LOG; the env of the Deployment api
# from STUB_KEYCLOAK and STUB_ADMIN, the Secret from STUB_SECRET (base64).
DOCKER = r"""#!/bin/sh
echo "$*" >> "$STUB_LOG"
case "$*" in
  *"get secret shop-secrets"*) printf '%s' "${STUB_SECRET-}" ;;
  *"get deployment api"*KEYCLOAK_PUBLIC_URL*) printf '%s' "${STUB_KEYCLOAK-https://auth.example.test}" ;;
  *"get deployment api"*ADMIN_URL*) printf '%s' "${STUB_ADMIN-https://admin.example.test}" ;;
esac
"""

# Stub of python3 (kc_login.py): its arguments in $STUB_DIR/login, the password it got in $STUB_DIR/password; prints the
# session unless STUB_LOGIN_FAILS.
PYTHON = r"""#!/bin/sh
echo "$*" > "$STUB_DIR/login"
printf '%s' "${STAFF_PASSWORD-}" > "$STUB_DIR/password"
[ -z "${STUB_LOGIN_FAILS:-}" ] || { echo "login: refused" >&2; exit 1; }
printf '%s' "$STUB_SESSION"
"""


class StaffTokenTest(unittest.TestCase):
    def run_script(self, token_file=None, secret=PASSWORD, **env):
        tmp = pathlib.Path(self.enterContext(tempfile.TemporaryDirectory()))
        (tmp / "bin").mkdir()
        stub(tmp / "bin", "docker", DOCKER)
        stub(tmp / "bin", "python3", PYTHON)
        (tmp / "kube").mkdir()
        (tmp / "kube/config").write_text("apiVersion: v1\n")
        (tmp / "log").write_text("")
        variables = {
            "PATH": f"{tmp / 'bin'}:{os.environ['PATH']}",
            "HOME": str(tmp),
            "STUB_LOG": str(tmp / "log"),
            "STUB_DIR": str(tmp),
            "STUB_SECRET": base64.b64encode(secret.encode()).decode(),
            "STUB_SESSION": SESSION,
            "KUBE_DIR": str(tmp / "kube"),
            "TOKEN_FILE": str(tmp / "token.json") if token_file is None else token_file,
            **env,
        }
        result = subprocess.run(["sh", str(SCRIPT)], env=variables, capture_output=True, text=True)
        return result, tmp

    def test_the_session_goes_to_the_file_with_mode_0600_and_the_password_only_by_name(self):
        result, tmp = self.run_script()
        self.assertEqual(0, result.returncode, result.stderr)
        token = tmp / "token.json"
        self.assertEqual(SESSION, token.read_text())
        self.assertEqual(0o600, stat.S_IMODE(token.stat().st_mode))
        self.assertEqual(PASSWORD, (tmp / "password").read_text())
        login = (tmp / "login").read_text()
        self.assertIn("e2e/support/kc_login.py staff --json --account test-admin --keycloak https://auth.example.test --admin https://admin.example.test", login)
        for text in (login, (tmp / "log").read_text(), result.stdout + result.stderr):
            self.assertNotIn(PASSWORD, text)
            self.assertNotIn('"r"', text)
        self.assertEqual(["token.json"], [path.name for path in tmp.iterdir() if path.name.startswith("token")])

    def test_a_failed_login_writes_nothing(self):
        result, tmp = self.run_script(STUB_LOGIN_FAILS="1")
        self.assertEqual(1, result.returncode)
        self.assertIn("nothing written", result.stderr)
        self.assertEqual([], [path.name for path in tmp.iterdir() if path.name.startswith("token")])

    def test_wrong_settings_or_cluster_values_call_no_login(self):
        for env, code, reason in (
            ({"TOKEN_FILE": ""}, 2, "set TOKEN_FILE"),
            ({"TOKEN_FILE": str(REPO / "load/token.json")}, 2, "outside the repository"),
            ({"TOKEN_FILE": "/nonexistent/dir/token.json"}, 2, "does not exist"),
            ({"KUBE_DIR": ""}, 2, "set KUBE_DIR"),
            ({"STUB_KEYCLOAK": ""}, 1, "KEYCLOAK_PUBLIC_URL and ADMIN_URL"),
            ({"STUB_ADMIN": "ftp://x"}, 1, "KEYCLOAK_PUBLIC_URL and ADMIN_URL"),
            ({"secret": ""}, 1, "no PANEL_TEST_PASSWORD"),
        ):
            with self.subTest(env=env):
                secret = env.pop("secret", PASSWORD)
                token_file = env.pop("TOKEN_FILE", None)
                result, tmp = self.run_script(token_file=token_file, secret=secret, **env)
                self.assertEqual(code, result.returncode, result.stderr)
                self.assertIn(reason, result.stderr)
                self.assertFalse((tmp / "login").exists())
                self.assertFalse((REPO / "load/token.json").exists())


if __name__ == "__main__":
    unittest.main()
