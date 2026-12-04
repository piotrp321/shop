"""make -C infra/k8s orders-remove: scripts/orders-remove.sh against a stub of docker (kubectl runs in a container). The SQL
(infra/postgres/remove-test-orders.sql) is checked on a running Postgres, not here: these tests cover the dry run first,
the word tak and the arguments."""

import os
import pathlib
import subprocess
import tempfile
import unittest

from support import REPO
from test_create_admin import DOCKER, stub

SCRIPT = REPO / "infra/k8s/scripts/orders-remove.sh"
SQL = REPO / "infra/postgres/remove-test-orders.sql"


class OrdersRemoveTest(unittest.TestCase):
    def run_script(self, numbers="R-5100166 R-5100167", answer="tak\n", kube_dir=True, **env):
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
                "NUMBERS": numbers,
                **({"KUBE_DIR": str(kube)} if kube_dir is True else {"KUBE_DIR": kube_dir} if kube_dir else {}),
                **env,
            }
            result = subprocess.run(["sh", str(SCRIPT)], input=answer, env=variables, capture_output=True, text=True)
            stdin = pathlib.Path(tmp) / "stdin"
            return result, log.read_text().splitlines(), stdin.read_text() if stdin.exists() else None

    @staticmethod
    def apply(call):
        return call.split("apply=", 1)[1].split()[0]

    def test_with_tak_it_runs_the_dry_run_and_then_the_removal_in_postgres(self):
        result, calls, stdin = self.run_script()
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual(["off", "on"], [self.apply(call) for call in calls])
        for call in calls:
            self.assertIn("-n shop exec -i postgres-0 -c postgres -- psql", call)
            self.assertIn("numbers=R-5100166 R-5100167", call)
            self.assertIn("-d shop", call)
        self.assertEqual(SQL.read_text(), stdin)

    def test_repeated_numbers_are_given_once(self):
        result, calls, _ = self.run_script(numbers=" R-2  R-1 R-2 ")
        self.assertEqual(0, result.returncode, result.stderr)
        for call in calls:
            self.assertIn("numbers=R-1 R-2 ", call)

    def test_without_the_word_tak_only_the_dry_run_runs(self):
        for answer in ("nie\n", "\n", "", "TAK\n", "tak tak\n"):
            result, calls, _ = self.run_script(answer=answer)
            self.assertEqual(1, result.returncode, repr(answer))
            self.assertEqual(["off"], [self.apply(call) for call in calls], repr(answer))
            self.assertIn("nothing changed", result.stderr, repr(answer))

    def test_a_refused_dry_run_never_asks(self):
        result, calls, _ = self.run_script(STUB_STATUS="3")
        self.assertEqual(1, result.returncode)
        self.assertEqual(["off"], [self.apply(call) for call in calls])
        self.assertNotIn("type tak", result.stdout)

    def test_the_numbers_are_required_and_checked(self):
        for numbers in ("", " ", "5100166", "R-", "R-12a", "R-1;DROP", "R-1 x"):
            result, calls, _ = self.run_script(numbers=numbers)
            self.assertEqual(2, result.returncode, numbers)
            self.assertEqual([], calls, numbers)

    def test_the_kubeconfig_is_required(self):
        result, calls, _ = self.run_script(kube_dir=None)
        self.assertEqual(2, result.returncode)
        self.assertEqual([], calls)
        result, calls, _ = self.run_script(kube_dir="/nonexistent")
        self.assertEqual(1, result.returncode)
        self.assertEqual([], calls)

    def test_the_sql_rolls_back_unless_apply_is_on_and_refuses_anything_but_a_test_order(self):
        sql = SQL.read_text()
        self.assertIn("\\if :apply\nCOMMIT;\n\\else\nROLLBACK;\n\\endif", sql)
        for guard in ("o.status <> 'cancelled'", "o.owner_type <> 'guest'", "o.paid_at IS NOT NULL", "p.status NOT IN ('failed', 'cancelled')",
                      "r.status <> 'released'", "found <> requested"):
            self.assertIn(guard, sql)
        self.assertNotIn("inventory_stock", sql.split("\\set ON_ERROR_STOP on", 1)[1])


if __name__ == "__main__":
    unittest.main()
