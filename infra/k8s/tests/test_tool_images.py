"""The images of the tools (scripts/tools.sh): every default is pinned by a tag and by the digest of its index, so a tag
moved in the registry does not change what the checks, the smoke test and the server scripts run."""

import re
import subprocess
import unittest

from support import DIGEST, REPO

TOOLS = (REPO / "infra" / "k8s" / "scripts" / "tools.sh").read_text()
# NAME_IMAGE="${NAME_IMAGE:-<default>}"
DEFAULT = re.compile(r'^([A-Z0-9_]+_IMAGE)="\$\{\1:-([^"]+)\}"$', re.M)
PINNED = re.compile(r"[^@:\s]+:[^@:\s]+" + DIGEST)


def unpinned(text):
    """The image variables whose default is not `<name>:<tag>@sha256:<digest>`."""
    return [name for name, image in DEFAULT.findall(text) if not PINNED.fullmatch(image)]


class ToolImages(unittest.TestCase):
    def test_every_image_variable_is_read_by_the_test(self):
        assigned = set(re.findall(r"^([A-Z0-9_]+_IMAGE)=", TOOLS, re.M))
        self.assertEqual(assigned, {name for name, _ in DEFAULT.findall(TOOLS)})
        self.assertGreaterEqual(len(assigned), 15)

    def test_every_default_has_a_tag_and_a_digest(self):
        self.assertEqual([], unpinned(TOOLS))

    def test_a_default_without_a_digest_or_without_a_tag_is_found(self):
        for image in ("alpine/helm:3.22.1", "alpine/helm@sha256:" + "a" * 64, "alpine/helm:3.22.1@sha256:abc", "alpine/helm"):
            with self.subTest(image=image):
                self.assertEqual(["HELM_IMAGE"], unpinned(f'HELM_IMAGE="${{HELM_IMAGE:-{image}}}"\n'))

    def test_another_k3s_or_kubernetes_version_without_its_image_is_refused(self):
        # The digests are of the pinned version: another version with the pinned digest would run the pinned image.
        script = REPO / "infra" / "k8s" / "scripts" / "tools.sh"
        cases = (
            ({}, 0),
            ({"K3S_VERSION": "v1.37.0-k3s1"}, 2),
            ({"KUBERNETES_VERSION": "1.37.0"}, 2),
            ({"K3S_VERSION": "v1.37.0-k3s1", "K3S_IMAGE": "rancher/k3s:v1.37.0-k3s1"}, 2),
            ({"K3S_VERSION": "v1.37.0-k3s1", "K3S_IMAGE": "rancher/k3s:v1.37.0-k3s1", "KUBECTL_IMAGE": "registry.k8s.io/kubectl:v1.37.0"}, 0),
        )
        for env, code in cases:
            with self.subTest(env=env):
                run = subprocess.run(["sh", "-c", f'. "{script}"'], env={"PATH": "/usr/bin:/bin", "REPO_ROOT": str(REPO), **env}, capture_output=True, text=True)
                self.assertEqual(code, run.returncode, run.stderr)


if __name__ == "__main__":
    unittest.main()
