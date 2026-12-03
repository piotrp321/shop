"""make -C infra/k8s access: scripts/access.sh (the file of the token, the confirmation) with a stub of docker that runs
scripts/access.py here, against a fake API of Cloudflare on the loopback (no traffic to Cloudflare)."""

import http.server
import json
import os
import pathlib
import subprocess
import sys
import tempfile
import threading
import unittest

from support import REPO

SCRIPT = REPO / "infra/k8s/scripts/access.sh"
TOKEN = "cf-Token_0123456789abcdefghijklmnopqrstuv"
ACCOUNT = "0123456789abcdef0123456789abcdef"
APP = "app-admin"
BYPASS = {"name": "shop-access-bypass", "decision": "bypass", "include": [{"everyone": {}}]}

# Stub of docker run ... <image> python -I scripts/access.py <args>: logs its arguments and runs access.py with the python of
# the tests, the standard input passed on.
DOCKER = """#!/bin/sh
echo "$*" >> "$STUB_LOG"
while [ "$#" -gt 0 ] && [ "$1" != scripts/access.py ]; do shift; done
shift
exec "$STUB_PYTHON" -I "$STUB_SCRIPT" "$@"
"""


class FakeCloudflare(http.server.BaseHTTPRequestHandler):
    """The account: two Access applications, the one of admin.worf.pl with an Allow policy; every request is recorded."""

    def log_message(self, *args):
        pass

    def answer(self, status, body):
        data = json.dumps(body).encode()
        self.send_response(status)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(data)))
        self.end_headers()
        self.wfile.write(data)

    def handle_any(self):
        state = self.server.state
        path = self.path.split("?")[0]
        length = int(self.headers.get("Content-Length") or 0)
        body = json.loads(self.rfile.read(length)) if length else None
        state["requests"].append((self.command, path, self.headers.get("Authorization"), body))
        if self.headers.get("Authorization") != f"Bearer {TOKEN}":
            return self.answer(403, {"success": False, "errors": [{"code": 10000, "message": "Authentication error"}]})
        if state.get("fail") == self.command:
            return self.answer(500, {"success": False, "errors": [{"code": 1, "message": "internal"}]})
        base = f"/accounts/{ACCOUNT}/access/apps"
        if self.command == "GET" and path == base:
            return self.answer(200, {"success": True, "result": state["apps"], "result_info": {"total_pages": 1}})
        if path == f"{base}/{APP}/policies":
            if self.command == "GET":
                return self.answer(200, {"success": True, "result": state["policies"], "result_info": {"total_pages": 1}})
            if self.command == "POST":
                policy = {**body, "id": f"p{len(state['policies']) + 1}"}
                state["policies"].append(policy)
                return self.answer(200, {"success": True, "result": policy})
        if self.command == "DELETE" and path.startswith(f"{base}/{APP}/policies/"):
            state["policies"] = [p for p in state["policies"] if p["id"] != path.rsplit("/", 1)[1]]
            return self.answer(200, {"success": True, "result": {}})
        return self.answer(404, {"success": False, "errors": [{"code": 7003, "message": "not found"}]})

    do_GET = do_POST = do_DELETE = handle_any


class AccessTest(unittest.TestCase):
    def setUp(self):
        self.server = http.server.ThreadingHTTPServer(("127.0.0.1", 0), FakeCloudflare)
        self.server.state = {
            "requests": [],
            "apps": [{"id": "app-shop", "domain": "worf.pl"}, {"id": APP, "domain": "admin.worf.pl", "self_hosted_domains": ["admin.worf.pl"]}],
            "policies": [{"id": "p-allow", "name": "admins", "decision": "allow", "include": [{"email": {"email": "a@b.c"}}], "precedence": 1}],
        }
        threading.Thread(target=self.server.serve_forever, daemon=True).start()
        self.tmp = tempfile.TemporaryDirectory()
        base = pathlib.Path(self.tmp.name)
        (base / "bin").mkdir()
        docker = base / "bin/docker"
        docker.write_text(DOCKER)
        docker.chmod(0o755)
        self.env_file = base / "cloudflare.env"
        self.env_file.write_text(f'CLOUDFLARE_API_TOKEN="{TOKEN}"\nCLOUDFLARE_ACCOUNT_ID={ACCOUNT}\n')
        self.log = base / "log"
        self.log.write_text("")
        self.base = base

    def tearDown(self):
        self.server.shutdown()
        self.server.server_close()
        self.tmp.cleanup()

    def run_access(self, *args, answer="tak\n", **env):
        variables = {
            "PATH": f"{self.base / 'bin'}:{os.environ['PATH']}",
            "HOME": str(self.base),
            "TOOLS_CACHE": str(self.base / "cache"),
            "CLOUDFLARE_ENV_FILE": str(self.env_file),
            "CLOUDFLARE_API_BASE": f"http://127.0.0.1:{self.server.server_address[1]}",
            "STUB_LOG": str(self.log),
            "STUB_PYTHON": sys.executable,
            "STUB_SCRIPT": str(REPO / "infra/k8s/scripts/access.py"),
            **env,
        }
        result = subprocess.run(["sh", str(SCRIPT), *args], input=answer, env=variables, capture_output=True, text=True)
        self.assertNotIn(TOKEN, result.stdout + result.stderr + self.log.read_text())
        return result

    def changes(self):
        return [(method, path) for method, path, _, _ in self.server.state["requests"] if method != "GET"]

    def bypass(self):
        return [p for p in self.server.state["policies"] if p["name"] == "shop-access-bypass"]

    def test_off_adds_the_bypass_once_and_leaves_the_rest(self):
        result = self.run_access("0")
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertIn("type tak", result.stdout)
        self.assertTrue(result.stdout.rstrip().endswith("access: off"), result.stdout)
        policy = self.bypass()[0]
        self.assertEqual({**BYPASS, "precedence": 2, "id": policy["id"]}, policy)
        self.assertEqual("allow", self.server.state["policies"][0]["decision"])
        self.assertEqual([("POST", f"/accounts/{ACCOUNT}/access/apps/{APP}/policies")], self.changes())
        self.assertIn("admin.worf.pl", result.stdout)
        again = self.run_access("0")
        self.assertEqual(0, again.returncode, again.stderr)
        self.assertIn("already", again.stdout)
        self.assertTrue(again.stdout.rstrip().endswith("access: off"))
        self.assertEqual(1, len(self.bypass()))
        self.assertEqual(1, len(self.changes()))

    def test_on_removes_only_the_bypass(self):
        self.server.state["policies"].append({**BYPASS, "id": "p-bypass", "precedence": 2})
        result = self.run_access("1", answer="")
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertNotIn("type tak", result.stdout)
        self.assertTrue(result.stdout.rstrip().endswith("access: on"), result.stdout)
        self.assertEqual(["p-allow"], [p["id"] for p in self.server.state["policies"]])
        self.assertEqual([("DELETE", f"/accounts/{ACCOUNT}/access/apps/{APP}/policies/p-bypass")], self.changes())
        again = self.run_access("1", answer="")
        self.assertEqual(0, again.returncode, again.stderr)
        self.assertIn("nothing changed", again.stdout)
        self.assertEqual(1, len(self.changes()))

    def test_the_token_goes_only_to_the_header(self):
        self.run_access("0")
        self.assertTrue(self.server.state["requests"])
        for _, path, authorization, body in self.server.state["requests"]:
            self.assertEqual(f"Bearer {TOKEN}", authorization)
            self.assertNotIn(TOKEN, path + json.dumps(body))

    def test_without_tak_nothing_changes(self):
        for answer in ("nie\n", "", "TAK\n"):
            result = self.run_access("0", answer=answer)
            self.assertEqual(1, result.returncode, repr(answer))
            self.assertIn("nothing changed", result.stderr)
        self.assertEqual([], self.server.state["requests"])

    def test_a_missing_file_or_variable_is_an_error_without_a_call(self):
        cases = [("", {"CLOUDFLARE_ENV_FILE": str(self.base / "none.env")}, "does not exist"),
                 (f"CLOUDFLARE_ACCOUNT_ID={ACCOUNT}\n", {}, "CLOUDFLARE_API_TOKEN"),
                 (f"CLOUDFLARE_API_TOKEN={TOKEN}\n", {}, "CLOUDFLARE_ACCOUNT_ID"),
                 (f"CLOUDFLARE_API_TOKEN=\nCLOUDFLARE_ACCOUNT_ID={ACCOUNT}\n", {}, "CLOUDFLARE_API_TOKEN")]
        for content, env, message in cases:
            self.env_file.write_text(content)
            result = self.run_access("0", **env)
            self.assertEqual(2, result.returncode, message)
            self.assertIn(message, result.stderr)
            self.assertIn("nothing changed", result.stderr)
        self.assertEqual([], self.server.state["requests"])
        self.assertEqual("", self.log.read_text())

    def test_bad_arguments(self):
        for args in ((), ("2",), ("0", "bad domain"), ("0", "-x.pl")):
            result = self.run_access(*args)
            self.assertEqual(2, result.returncode, args)
        self.assertEqual([], self.server.state["requests"])

    def test_no_application_of_the_host_or_an_error_of_the_api_changes_nothing(self):
        result = self.run_access("0", "other.pl")
        self.assertEqual(1, result.returncode)
        self.assertIn("0 Access applications of admin.other.pl", result.stderr)
        self.server.state["fail"] = "POST"
        result = self.run_access("0")
        self.assertEqual(1, result.returncode)
        self.assertIn("HTTP 500", result.stderr)
        self.assertEqual([], self.bypass())

    def test_a_policy_of_that_name_that_is_not_a_bypass_is_left_alone(self):
        self.server.state["policies"].append({"id": "p-x", "name": "shop-access-bypass", "decision": "allow", "include": [{"everyone": {}}]})
        for on in ("0", "1"):
            result = self.run_access(on)
            self.assertEqual(1, result.returncode)
            self.assertIn("not a Bypass", result.stderr)
        self.assertEqual([], self.changes())


if __name__ == "__main__":
    unittest.main()
