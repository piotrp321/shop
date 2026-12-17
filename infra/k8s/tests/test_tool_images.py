"""The images of the tools (scripts/tools.sh): every default is pinned by a tag and by the digest of its index, so a tag
moved in the registry does not change what the checks, the smoke test and the server scripts run."""

import re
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


if __name__ == "__main__":
    unittest.main()
