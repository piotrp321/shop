"""indexing-scale.sh (the Makefile target that sets the replicas of worker-indexing over SSH) against a stub of ssh that answers like
kubectl of the server: that it reads the annotation shop/max-replicas and refuses above it without a change, that it scales and waits for
the rollout, and that every way it can go wrong (no HOST, no or a wrong REPLICAS, a server that cannot be reached, no annotation, a
failed scale, a rollout that does not end) ends with a code other than 0 and a message."""

import unittest

from test_server_scripts import ServerScripts

HOST = "deploy@203.0.113.7"

# Stub of ssh: the line of arguments of every call in $STUB_LOG; the read of the Deployment answers "<replicas> <annotation>"
# (STUB_READ; the second read, after the rollout, answers STUB_READ_AFTER when it is set, like a Deployment that a deploy changed in
# the meantime), STUB_SSH_FAIL fails every call like an unreachable host, STUB_SCALE_FAIL and STUB_ROLLOUT_FAIL fail those calls,
# STUB_READ_AFTER_FAIL the read after the rollout.
SSH = r"""#!/bin/sh
printf '%s\n' "$(printf '%s' "$*" | tr '\n' ' ')" >> "$STUB_LOG"
[ -z "${STUB_SSH_FAIL:-}" ] || { echo "ssh: connect to host: Connection timed out" >&2; exit 255; }
case "$*" in
  *"get deployment worker-indexing"*)
    if [ "$(grep -c 'get deployment worker-indexing' "$STUB_LOG")" -gt 1 ]; then
      [ -z "${STUB_READ_AFTER_FAIL:-}" ] || exit 1
      [ -z "${STUB_READ_AFTER+x}" ] || { printf '%s' "$STUB_READ_AFTER"; exit 0; }
    fi
    printf '%s' "${STUB_READ-4 8}" ;;
  *"scale deployment worker-indexing"*) [ -z "${STUB_SCALE_FAIL:-}" ] || exit 1; echo "deployment.apps/worker-indexing scaled" ;;
  *"rollout status deployment worker-indexing"*) [ -z "${STUB_ROLLOUT_FAIL:-}" ] || exit 1; echo "successfully rolled out" ;;
  *) echo "stub: unexpected call" >&2; exit 1 ;;
esac
"""


class IndexingScale(ServerScripts):
    def setUp(self):
        super().setUp()
        (self.bin / "ssh").write_text(SSH)

    def scale(self, *args, **env):
        return self.run_script("indexing-scale.sh", *args, **env)

    def changes(self):
        return [call for call in self.calls() if "scale deployment" in call or "rollout status" in call]

    def assertRefused(self, result, code, message):
        self.assertEqual(code, result.returncode, result.stdout + result.stderr)
        self.assertIn("indexing-scale:", result.stderr)
        self.assertIn(message, result.stderr)
        self.assertNotIn("all ready", result.stdout)

    def test_it_scales_up_to_the_annotation_and_waits_for_every_replica(self):
        result = self.scale(HOST, "8")
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertIn("4 -> 8 replica(s), all ready (at most 8)", result.stdout)
        calls = self.calls()
        self.assertEqual(4, len(calls))
        self.assertIn("kubectl -n shop get deployment worker-indexing -o 'jsonpath={.spec.replicas} {.metadata.annotations.shop/max-replicas}'", calls[0])
        self.assertIn("kubectl -n shop scale deployment worker-indexing --replicas=8", calls[1])
        self.assertIn("kubectl -n shop rollout status deployment worker-indexing --timeout=300s", calls[2])
        # After the rollout the annotation and the replicas are read again: a deploy in the meantime can have changed the maximum.
        self.assertIn("kubectl -n shop get deployment worker-indexing -o 'jsonpath={.spec.replicas} {.metadata.annotations.shop/max-replicas}'", calls[3])

    def test_it_scales_down(self):
        result = self.scale(HOST, "1", STUB_READ="8 8")
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertIn("8 -> 1 replica(s)", result.stdout)

    def test_above_the_annotation_is_refused_without_a_change(self):
        self.assertRefused(self.scale(HOST, "9"), 1, "above 8")
        self.assertEqual([], self.changes())

    def test_a_deployment_without_the_annotation_is_refused_without_a_change(self):
        for read in ("4 ", "4", "4 eight", ""):
            with self.subTest(read=read):
                self.log.write_text("")
                self.assertRefused(self.scale(HOST, "2", STUB_READ=read), 1, "no annotation shop/max-replicas")
                self.assertEqual([], self.changes())

    def test_wrong_arguments_change_nothing(self):
        cases = [((), "set HOST"), (("deploy",), "must be <user>@<address>"), (("-oProxyCommand=x@y", "2"), "is not <user>@<address>"),
                 ((HOST,), "set REPLICAS"), ((HOST, "0"), "is not a positive integer"), ((HOST, "-1"), "is not a positive integer"),
                 ((HOST, "02"), "is not a positive integer"), ((HOST, "2; reboot"), "is not a positive integer"), ((HOST, "100"), "is above 99")]
        for args, message in cases:
            with self.subTest(args=args):
                self.assertRefused(self.scale(*args), 2, message)
        self.assertEqual([], self.calls())

    def test_a_wrong_timeout_changes_nothing(self):
        self.assertRefused(self.scale(HOST, "2", INDEXING_SCALE_TIMEOUT="5m"), 2, "INDEXING_SCALE_TIMEOUT")
        self.assertEqual([], self.calls())

    def test_an_unreachable_server_changes_nothing(self):
        self.assertRefused(self.scale(HOST, "2", STUB_SSH_FAIL="1"), 1, "could not read the Deployment worker-indexing")

    def test_a_failed_scale_is_a_failure_without_the_wait(self):
        result = self.scale(HOST, "2", STUB_SCALE_FAIL="1")
        self.assertRefused(result, 1, "kubectl scale of worker-indexing to 2 failed")
        self.assertFalse(any("rollout status" in call for call in self.calls()))

    def test_replicas_that_do_not_become_ready_are_a_failure(self):
        result = self.scale(HOST, "8", STUB_ROLLOUT_FAIL="1", INDEXING_SCALE_TIMEOUT="60")
        self.assertRefused(result, 1, "not every replica became ready in 60 s")

    def test_a_maximum_that_a_deploy_lowered_in_the_meantime_is_an_error_without_a_revert(self):
        # The read after the rollout: the Deployment has 8 replicas and the maximum is now 4.
        result = self.scale(HOST, "8", STUB_READ_AFTER="8 4")
        self.assertRefused(result, 1, "has 8 replica(s), above 4")
        self.assertIn("workers.indexing.maxReplicas", result.stderr)
        self.assertIn("indexing-scale", result.stderr)
        self.assertIn("REPLICAS=4", result.stderr)
        self.assertEqual(2, len(self.changes()), "scale and rollout status only: the replicas are not set back")
        self.assertFalse([call for call in self.calls() if "--replicas=4" in call])

    def test_a_lowered_maximum_that_the_replicas_still_fit_is_a_success_with_the_new_maximum(self):
        result = self.scale(HOST, "4", STUB_READ_AFTER="4 6")
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertIn("4 replica(s), all ready (at most 6)", result.stdout)

    def test_replicas_changed_by_someone_else_above_the_maximum_are_an_error(self):
        self.assertRefused(self.scale(HOST, "2", STUB_READ_AFTER="9 8"), 1, "has 9 replica(s), above 8")

    def test_a_read_after_the_rollout_that_fails_or_has_no_annotation_is_an_error_that_says_the_state_is_unverified(self):
        for env in ({"STUB_READ_AFTER_FAIL": "1"}, {"STUB_READ_AFTER": "2"}, {"STUB_READ_AFTER": "2 eight"}, {"STUB_READ_AFTER": ""}):
            with self.subTest(env=env):
                self.log.write_text("")
                result = self.scale(HOST, "2", **env)
                self.assertRefused(result, 1, "could not verify")
                self.assertIn("scaled to 2", result.stderr)


if __name__ == "__main__":
    unittest.main()
