"""The server scripts start: with a kubeconfig that is missing, a list of files or a relative path each one stops on its own
check of KUBECONFIG (exit 2), before it touches a cluster. A shell error before that check (an unset variable under set -u,
a function a sourced file no longer defines) would break the script on the server, where nothing else runs it."""
import os
import subprocess
import tempfile
import unittest

from support import REPO

SCRIPTS = REPO / "infra/k8s/scripts"
# The scripts that read KUBECONFIG first, and the arguments that get them past their own argument checks.
CASES = {
    "open.sh": [],
    "close.sh": [],
    "generate.sh": [],
    "generate-progress.sh": [],
    "reindex.sh": [],
    "profiler.sh": ["on"],
    "demo-traffic.sh": ["0"],
    "otp-reset.sh": ["admin"],
    "staff-token.sh": [],
    "pg-top.sh": [],
    "pg-activity.sh": [],
    "hot-threads.sh": [],
    "traces.sh": ["0.05"],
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


class UnknownProfileTest(unittest.TestCase):
    """generate and accounts take the profile from the command: one that is not in profiles.yaml stops them (exit 2, nothing changed)
    before any command reaches the cluster (PATH has no kubectl or docker)."""

    def test_a_profile_that_is_not_in_the_profiles_file_stops_before_the_cluster(self):
        with tempfile.TemporaryDirectory() as tmp:
            kubeconfig = os.path.join(tmp, "config")
            open(kubeconfig, "w").close()
            for script in ("generate.sh", "accounts.sh"):
                for profile in ("bogus", "Medium", "medium full", "seed;x"):
                    with self.subTest(script=script, profile=profile):
                        env = {"PATH": "/usr/bin:/bin", "HOME": tmp, "KUBECONFIG": kubeconfig, "PROFILE": profile}
                        result = subprocess.run(["sh", str(SCRIPTS / script)], env=env, stdin=subprocess.DEVNULL,
                                                capture_output=True, text=True, timeout=60)
                        self.assertEqual(2, result.returncode, result.stderr)
                        self.assertIn("nothing was changed", result.stderr)

    def test_a_known_profile_is_listed_when_the_name_is_wrong(self):
        with tempfile.TemporaryDirectory() as tmp:
            kubeconfig = os.path.join(tmp, "config")
            open(kubeconfig, "w").close()
            env = {"PATH": "/usr/bin:/bin", "HOME": tmp, "KUBECONFIG": kubeconfig, "PROFILE": "bogus"}
            result = subprocess.run(["sh", str(SCRIPTS / "generate.sh")], env=env, stdin=subprocess.DEVNULL, capture_output=True,
                                    text=True, timeout=60)
            self.assertIn("the profile bogus is not in", result.stderr)
            self.assertIn("(the profiles: small, medium, server, full)", result.stderr)


if __name__ == "__main__":
    unittest.main()
