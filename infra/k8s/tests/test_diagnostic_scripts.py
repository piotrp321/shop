"""The diagnostic scripts of the server on a stub of docker (kubectl is a shell function of tools.sh that runs `docker run <image>
...`): scripts/traces.sh (make traces RATE=), scripts/hot-threads.sh and scripts/pg-activity.sh. What they would do on a cluster is
the list of kubectl calls; the cluster itself is not needed."""

import os
import pathlib
import subprocess
import tempfile
import unittest

from support import REPO

SCRIPTS = REPO / "infra/k8s/scripts"

# One line of arguments per call in $STUB_LOG. `kubectl get <kind>/<name>` prints the file $STUB_DIR/<kind>_<name> (its containers
# as traces.sh asks for them: "<container> ,<VAR>,<VAR>,"), nothing when there is none (--ignore-not-found); `exec ... curl` prints
# $STUB_CURL; `rollout status` ends with $STUB_ROLLOUT (0); every other call succeeds silently.
DOCKER = r"""#!/bin/sh
printf '%s\n' "$*" | tr '\n' ' ' >> "$STUB_LOG"
echo >> "$STUB_LOG"
case "$*" in
  *" get "*)
    for word in "$@"; do
      case "$word" in deployment/* | cronjob/*) file="$STUB_DIR/$(echo "$word" | tr / _)"; [ ! -f "$file" ] || cat "$file" ;; esac
    done ;;
  *" rollout status "*) exit "${STUB_ROLLOUT:-0}" ;;
  *" exec "*curl*) printf '%s' "${STUB_CURL:-}" ;;
esac
exit 0
"""

API = "api ,APP_ENV,SHOP_DB_HOST,SENTRY_DSN,SENTRY_RELEASE,\n"


class StubTest(unittest.TestCase):
    def setUp(self):
        self.tmp = pathlib.Path(tempfile.mkdtemp())
        (self.tmp / "bin").mkdir()
        docker = self.tmp / "bin/docker"
        docker.write_text(DOCKER)
        docker.chmod(0o755)
        self.kubeconfig = self.tmp / "config"
        self.kubeconfig.write_text("")
        self.log = self.tmp / "log"
        self.log.write_text("")

    def tearDown(self):
        subprocess.run(["rm", "-rf", str(self.tmp)], check=True)

    def workload(self, name, containers):
        (self.tmp / name.replace("/", "_")).write_text(containers)

    def run_script(self, script, *args, **env):
        environment = {"PATH": f"{self.tmp / 'bin'}:{os.environ['PATH']}", "HOME": str(self.tmp), "KUBECONFIG": str(self.kubeconfig),
                       "STUB_LOG": str(self.log), "STUB_DIR": str(self.tmp), **env}
        return subprocess.run(["sh", str(SCRIPTS / script), *args], env=environment, stdin=subprocess.DEVNULL, capture_output=True,
                              text=True, timeout=60)

    def calls(self, word):
        return [line for line in self.log.read_text().splitlines() if f" {word} " in line]


class TracesTest(StubTest):
    def test_a_rate_is_set_on_the_containers_with_a_dsn_and_the_deployments_are_rolled_out(self):
        self.workload("deployment/api", API)
        self.workload("deployment/store", "store ,PORT,SENTRY_DSN,\n")
        self.workload("deployment/admin", "admin ,VITE_API_URL,\n")
        self.workload("cronjob/order-expiry", "order-expiry ,APP_ENV,SENTRY_DSN,\nsidecar ,X,\n")

        result = self.run_script("traces.sh", "0.05")

        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual(
            ["deployment/api -c api SENTRY_TRACES_SAMPLE_RATE=0.05", "deployment/store -c store SENTRY_TRACES_SAMPLE_RATE=0.05",
             "cronjob/order-expiry -c order-expiry SENTRY_TRACES_SAMPLE_RATE=0.05"],
            [line.split(" set env ", 1)[1].strip() for line in self.calls("set")])
        self.assertEqual(["deployment/api", "deployment/store"], [line.split(" rollout status ", 1)[1].split()[0] for line in self.calls("rollout")])
        self.assertIn("deployment/admin has no SENTRY_DSN", result.stdout)
        self.assertIn("deployment/store-checkout does not exist", result.stdout)
        self.assertIn("RATE=0", result.stdout)

    def test_rate_zero_takes_the_variable_away_as_the_chart_has_it(self):
        # The store takes any value, 0 too, as traces on: 0 is never written.
        self.workload("deployment/store", "store ,PORT,SENTRY_DSN,SENTRY_TRACES_SAMPLE_RATE,\n")
        for rate in ("0", "0.0", "0.0000"):
            with self.subTest(rate=rate):
                self.log.write_text("")
                result = self.run_script("traces.sh", rate)
                self.assertEqual(0, result.returncode, result.stderr)
                self.assertEqual(["deployment/store -c store SENTRY_TRACES_SAMPLE_RATE-"],
                                 [line.split(" set env ", 1)[1].strip() for line in self.calls("set")])

    def test_no_workload_with_a_dsn_is_a_failure(self):
        self.workload("deployment/api", "api ,APP_ENV,\n")
        result = self.run_script("traces.sh", "0.05")
        self.assertEqual(1, result.returncode)
        self.assertIn("no workload has SENTRY_DSN", result.stderr)
        self.assertEqual([], self.calls("set"))

    def test_a_rollout_that_does_not_end_is_a_failure(self):
        self.workload("deployment/api", API)
        result = self.run_script("traces.sh", "0.05", STUB_ROLLOUT="1")
        self.assertEqual(1, result.returncode)
        self.assertIn("deployment/api did not roll out", result.stderr)

    def test_a_wrong_rate_stops_before_the_cluster(self):
        for rate in ("", "1.5", "2", "-0.1", "0,05", ".05", "0.00001", "abc", "1.01"):
            with self.subTest(rate=rate):
                result = self.run_script("traces.sh", rate)
                self.assertEqual(2, result.returncode, result.stderr)
                self.assertIn("RATE is a number from 0 to 1", result.stderr)
        self.assertEqual("", self.log.read_text())


class HotThreadsTest(StubTest):
    def test_the_threads_are_asked_for_with_the_parameters_and_printed(self):
        result = self.run_script("hot-threads.sh", HOT_THREADS="5", HOT_THREADS_INTERVAL="1s", HOT_THREADS_TYPE="wait",
                                 STUB_CURL="::: {node}\n   Hot threads at ...\n200")
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual("::: {node}\n   Hot threads at ...\n", result.stdout)
        self.assertIn("_nodes/hot_threads?threads=5&interval=1s&type=wait&ignore_idle_threads=true", self.log.read_text())

    def test_an_error_of_elasticsearch_is_a_failure(self):
        result = self.run_script("hot-threads.sh", STUB_CURL='{"error":"security_exception"}\n403')
        self.assertEqual(1, result.returncode)
        self.assertIn("Elasticsearch answered 403", result.stderr)

    def test_wrong_parameters_stop_before_the_cluster(self):
        for variable, value in (("HOT_THREADS", "0"), ("HOT_THREADS", "x"), ("HOT_THREADS_INTERVAL", "500"),
                                ("HOT_THREADS_INTERVAL", "5m"), ("HOT_THREADS_TYPE", "mem")):
            with self.subTest(variable=variable, value=value):
                result = self.run_script("hot-threads.sh", **{variable: value})
                self.assertEqual(2, result.returncode, result.stderr)
                self.assertIn(variable, result.stderr)
        self.assertEqual("", self.log.read_text())


class PgActivityTest(StubTest):
    def test_the_queries_of_the_activity_run_in_the_pod_of_postgres(self):
        result = self.run_script("pg-activity.sh")
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertIn("exec -i postgres-0 -c postgres -- psql -X -q -v ON_ERROR_STOP=1 -U postgres -d postgres", self.log.read_text())


if __name__ == "__main__":
    unittest.main()
