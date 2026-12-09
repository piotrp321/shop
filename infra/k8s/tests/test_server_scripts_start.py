"""The server scripts start: with a kubeconfig that is missing, a list of files or a relative path each one stops on its own
check of KUBECONFIG (exit 2), before it touches a cluster. A shell error before that check (an unset variable under set -u,
a function a sourced file no longer defines) would break the script on the server, where nothing else runs it."""
import os
import subprocess
import unittest

from support import REPO

SCRIPTS = REPO / "infra/k8s/scripts"
# The scripts that read KUBECONFIG first, and the arguments that get them past their own argument checks.
CASES = {
    "open.sh": [],
    "close.sh": [],
    "generate.sh": [],
    "reindex.sh": [],
    "profiler.sh": ["on"],
    "otp-reset.sh": ["admin"],
    "staff-token.sh": [],
    "pg-top.sh": [],
}


class ServerScriptsStartTest(unittest.TestCase):
    def run_script(self, script, kubeconfig):
        env = {"PATH": os.environ["PATH"], "HOME": "/tmp", "KUBECONFIG": kubeconfig, "TOKEN_FILE": "/tmp/token",
               "GENERATE_PROBE_URL": "https://shop.invalid/", "PROFILE": "seed"}
        return subprocess.run(["sh", str(SCRIPTS / script), *CASES[script]], env=env, stdin=subprocess.DEVNULL,
                              capture_output=True, text=True, timeout=60)

    def test_every_script_stops_on_its_check_of_the_kubeconfig(self):
        for kubeconfig, message in (("/nonexistent/config", "no kubeconfig at /nonexistent/config"),
                                    ("/a/config:/b/config", "names several files"),
                                    ("relative/config", "must be an absolute path")):
            for script in CASES:
                with self.subTest(script=script, kubeconfig=kubeconfig):
                    result = self.run_script(script, kubeconfig)
                    self.assertEqual(2, result.returncode, result.stderr)
                    self.assertIn(message, result.stderr)
                    self.assertNotIn("unbound variable", result.stderr)


if __name__ == "__main__":
    unittest.main()
