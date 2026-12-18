"""The images of prod as Argo CD renders them: the profile prod and the images values file of the branch deploy-images
(scripts/images-values.sh), with no --set. Every image built by us is <registry>/<app>:<sha>@<digest> from the file (keycloak and elasticsearch: <registry>/<app>@<digest>); an
ordinary deployment has no profiler image, so api-profiler is not rendered."""

import unittest

from support import DIGESTS, REVISION, WORKLOADS, images, of_kind

REGISTRY = "ghcr.io/piotrp321/shop"


class ImagesFileRender(unittest.TestCase):
    def own_images(self, case):
        found = []
        for workload in of_kind(case, *WORKLOADS):
            found += [image for image in images(workload) if image.startswith(REGISTRY + "/")]
        return found

    def test_every_image_of_ours_is_the_sha_and_the_digest_of_the_file(self):
        # Keycloak and Elasticsearch by the digest alone: their single pod restarts only when the image changes.
        expected = {
            f"{REGISTRY}/{app}@{digest}" if app in ("keycloak", "elasticsearch") else f"{REGISTRY}/{app}:{REVISION}@{digest}"
            for app, digest in DIGESTS.items() if app != "profiler"
        }
        found = self.own_images("prod-images-file")
        self.assertEqual(expected, set(found))
        self.assertTrue(found)

    def test_no_image_is_a_tag_without_a_digest_or_latest(self):
        for image in self.own_images("prod-images-file"):
            self.assertRegex(image, r"(/keycloak|/elasticsearch|:[0-9a-f]{40})@sha256:[0-9a-f]{64}$")
            self.assertNotIn("latest", image)

    def test_without_the_profiler_image_there_is_no_api_profiler(self):
        self.assertNotIn("api-profiler", {d["metadata"]["name"] for d in of_kind("prod-images-file", "Deployment")})
        self.assertIn("api-profiler", {d["metadata"]["name"] for d in of_kind("prod", "Deployment")})

if __name__ == "__main__":
    unittest.main()
