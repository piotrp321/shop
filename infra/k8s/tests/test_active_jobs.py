"""active_jobs of scripts/shop-closed.sh (what generate, reindex and accounts refuse on): a running Job of the CronJob order-expiry
does not count (#911), a running Job made by hand does. kc prints the Jobs of the test, py is the python of the host."""

import json
import os
import subprocess
import unittest

from support import REPO

LIB = REPO / "infra/k8s/scripts/shop-closed.sh"


def job(name, owner=None, done=False):
    return {
        "metadata": {"name": name, "ownerReferences": [{"kind": "CronJob", "name": owner}] if owner else []},
        "status": {"conditions": [{"type": "Complete", "status": "True"}] if done else []},
    }


class ActiveJobs(unittest.TestCase):
    def active(self, *jobs):
        script = f'set -eu\n. "{LIB}"\nkc() {{ printf %s "$KC_JOBS"; }}\npy() {{ python3 -I "$@"; }}\nactive_jobs'
        env = {"PATH": os.environ["PATH"], "KC_JOBS": json.dumps({"items": list(jobs)})}
        result = subprocess.run(["sh", "-c", script, "sh"], env=env, capture_output=True, text=True, timeout=60)
        self.assertEqual(0, result.returncode, result.stderr)
        return result.stdout.split()

    def test_a_running_job_of_order_expiry_does_not_block(self):
        self.assertEqual([], self.active(job("order-expiry-29925312", owner="order-expiry")))

    def test_a_job_made_by_hand_blocks_even_with_the_name_of_order_expiry(self):
        self.assertEqual(["order-expiry-by-hand"], self.active(job("order-expiry-by-hand"), job("order-expiry-1", owner="order-expiry")))

    def test_a_finished_job_does_not_block(self):
        self.assertEqual([], self.active(job("reindex-1", done=True)))
