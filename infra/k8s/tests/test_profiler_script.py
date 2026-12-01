"""scripts/profiler.sh: the profiles of api-profiler are kept 48 h on its volume, also after ON=0; CLEAN=1 deletes them all; a wrong
CLEAN changes nothing. docker is a stub that plays kubectl and logs its calls."""

import os
import pathlib
import subprocess
import tempfile
import unittest

from support import REPO

SCRIPT = REPO / "infra/k8s/scripts/profiler.sh"

# kubectl in docker: a running pod of api-profiler unless STUB_NO_POD is set.
KUBECTL = r"""#!/bin/sh
echo "$@" >> "$STUB_DIR/docker.log"
case "$*" in
  *" get pods "*) [ -n "${STUB_NO_POD:-}" ] || echo pod/api-profiler-0 ;;
esac
exit 0
"""


class Profiler(unittest.TestCase):
    def run_script(self, action, **extra):
        tmp = pathlib.Path(self.enterContext(tempfile.TemporaryDirectory()))
        (tmp / "kube").mkdir()
        (tmp / "kube/config").write_text("apiVersion: v1\n")
        (tmp / "bin").mkdir()
        stub = tmp / "bin/docker"
        stub.write_text(KUBECTL)
        stub.chmod(0o755)
        environment = dict(os.environ, PATH=f"{tmp / 'bin'}:{os.environ['PATH']}", STUB_DIR=str(tmp), KUBE_DIR=str(tmp / "kube"), **extra)
        result = subprocess.run(["sh", str(SCRIPT), action], env=environment, capture_output=True, text=True, timeout=30)
        log = tmp / "docker.log"
        return result, log.read_text().splitlines() if log.exists() else []

    def deletions(self, calls):
        return [call for call in calls if " find /var/profiler/symfony /var/profiler/spx " in call]

    def test_stop_and_start_delete_only_the_profiles_older_than_48_hours(self):
        for action in ("0", "1"):
            with self.subTest(ON=action):
                result, calls = self.run_script(action)
                self.assertEqual(0, result.returncode, result.stderr)
                deletions = self.deletions(calls)
                self.assertEqual(1, len(deletions), calls)
                self.assertTrue(deletions[0].endswith(" -mindepth 1 -mmin +2880 -delete"), deletions[0])
        result, calls = self.run_script("0")
        self.assertIn("profiles of the last 48 h stay", result.stdout)
        self.assertTrue(any(" scale deployment/api-profiler --replicas=0" in call for call in calls))

    def test_clean_deletes_every_profile(self):
        for action in ("0", "1"):
            with self.subTest(ON=action):
                result, calls = self.run_script(action, PROFILER_CLEAN="1")
                self.assertEqual(0, result.returncode, result.stderr)
                deletions = self.deletions(calls)
                self.assertEqual(1, len(deletions), calls)
                self.assertTrue(deletions[0].endswith(" -mindepth 1 -delete"), deletions[0])

    def test_a_stopped_pod_deletes_nothing_and_says_so(self):
        result, calls = self.run_script("0", PROFILER_CLEAN="1", STUB_NO_POD="1")
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual([], self.deletions(calls))
        self.assertIn("nothing was deleted (ON=1 CLEAN=1", result.stdout)

    def test_a_wrong_clean_changes_nothing(self):
        for value in ("yes", "2", "1 "):
            with self.subTest(CLEAN=value):
                result, calls = self.run_script("0", PROFILER_CLEAN=value)
                self.assertEqual(2, result.returncode)
                self.assertIn("CLEAN is 1 or empty", result.stderr)
                self.assertEqual([], calls)


if __name__ == "__main__":
    unittest.main()
