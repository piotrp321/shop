"""scripts/images-values.sh: the values file with the revision and the digests of the images built by us, the file that
Argo CD, the smoke test and the render check all use. Wrong input fails and writes nothing; the same input gives the
same bytes."""

import os
import pathlib
import subprocess
import tempfile
import unittest

from support import DIGESTS, REPO, REVISION

SCRIPT = REPO / "infra/k8s/scripts/images-values.sh"
ENV = {f"DIGEST_{app.upper()}": digest for app, digest in DIGESTS.items()}


def run(sha, out, **overrides):
    env = {"PATH": os.environ["PATH"], **ENV, **overrides}
    env = {k: v for k, v in env.items() if v is not None}
    return subprocess.run(["sh", str(SCRIPT), sha, str(out)], env=env, capture_output=True, text=True)


class ImagesValues(unittest.TestCase):
    def setUp(self):
        self.dir = tempfile.TemporaryDirectory()
        self.out = pathlib.Path(self.dir.name) / "values-images.yaml"

    def tearDown(self):
        self.dir.cleanup()

    def test_writes_the_revision_and_the_four_digests(self):
        result = run(REVISION, self.out)
        self.assertEqual(0, result.returncode, result.stderr)
        lines = self.out.read_text().splitlines()
        self.assertEqual(["image:", f"  tag: {REVISION}", "  digests:"], lines[1:4])
        self.assertEqual([f"    {app}: {digest}" for app, digest in DIGESTS.items()], lines[4:])
        self.assertIn(REVISION, lines[0])

    def assert_nothing_written(self, result):
        self.assertNotEqual(0, result.returncode)
        self.assertFalse(self.out.exists())
        self.assertEqual([], os.listdir(self.dir.name), "a temporary file is left")

    def test_a_missing_or_malformed_digest_fails_and_writes_nothing(self):
        for app in DIGESTS:
            # The profiler is built only by a deployment with profiler=true: its digest may be missing, never malformed.
            missing = () if app == "profiler" else (None, "")
            for bad in missing + ("latest", "sha256:abc", "sha256:" + "A" * 64, "sha256:" + "a" * 65, "sha512:" + "a" * 64, "a" * 64):
                with self.subTest(app=app, digest=bad):
                    result = run(REVISION, self.out, **{f"DIGEST_{app.upper()}": bad})
                    self.assert_nothing_written(result)
                    self.assertIn(f"DIGEST_{app.upper()}", result.stderr)

    def test_without_the_digest_of_the_profiler_the_file_has_no_profiler(self):
        result = run(REVISION, self.out, DIGEST_PROFILER=None)
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual([f"    {app}: {digest}" for app, digest in DIGESTS.items() if app != "profiler"],
                         self.out.read_text().splitlines()[4:])

    def test_a_revision_that_is_not_a_full_sha_fails_and_writes_nothing(self):
        for bad in ("", "main", "latest", REVISION[:7], REVISION.upper(), REVISION + "0", "g" * 40):
            with self.subTest(sha=bad):
                self.assert_nothing_written(run(bad, self.out))

    def test_an_unwritable_target_fails(self):
        result = run(REVISION, pathlib.Path(self.dir.name) / "no-such-dir" / "values.yaml")
        self.assertNotEqual(0, result.returncode)


if __name__ == "__main__":
    unittest.main()
