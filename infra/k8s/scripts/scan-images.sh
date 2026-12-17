#!/bin/sh
# Scans the images of the deployment for known vulnerabilities with Trivy (in its pinned image, TRIVY_IMAGE of tools.sh):
# every image of `images` in charts/shop/values.yaml (by its digest) and, with an images values file, the images built by
# us that the file names (<registry>/<app>@<digest>; the file of the branch deploy-images is what the server runs).
# The workflow .github/workflows/image-scan.yml runs it once a week and on demand; by hand:
#   make -C infra/k8s scan-images [IMAGES_VALUES=<images values file>]
#
# A finding is a vulnerability of severity HIGH or CRITICAL that has a fixed version (the others are not reported: nothing
# can be done about them by an update). Every image is scanned, also after a finding.
#
# Usage: scan-images.sh [<images values file>]
# Environment: GHCR_USER and GHCR_TOKEN (optional: the login of the registry of our images, when they are private),
#   SCAN_SUMMARY (optional: a file the table of the results is appended to, Markdown; GITHUB_STEP_SUMMARY in the workflow).
# Exit codes: 0 no finding; 1 a finding, or an image that could not be scanned; 2 wrong arguments or a missing file.
set -eu

here="$(cd "$(dirname "$0")" && pwd)"
# shellcheck source=tools.sh
. "$here/tools.sh"

file="${1:-}"
if [ $# -gt 1 ]; then
  echo "scan-images: usage: scan-images.sh [<images values file>]" >&2
  exit 2
fi
if [ -n "$file" ] && [ ! -f "$file" ]; then
  echo "scan-images: the file '$file' does not exist" >&2
  exit 2
fi

values="$TOOLS_REPO/infra/k8s/charts/shop/values.yaml"
pinned='[^ ]*@sha256:[0-9a-f]\{64\}'
# The block `images:` of the chart: every line is <name>: <image>:<tag>@<digest> (tests/test_workloads.py).
images="$(sed -n '/^images:$/,/^[a-zA-Z]/p' "$values" | sed -n "s/^  [a-zA-Z0-9]*: \($pinned\)\$/\1/p")"
[ -n "$images" ] || { echo "scan-images: no image in the block images of charts/shop/values.yaml" >&2; exit 1; }
if [ -n "$file" ]; then
  registry="$(sed -n 's/^  registry: //p' "$values" | head -n 1)"
  [ -n "$registry" ] || { echo "scan-images: no image.registry in charts/shop/values.yaml" >&2; exit 1; }
  own="$(sed -n "s#^    \([a-z-]*\): \(sha256:[0-9a-f]\{64\}\)\$#$registry/\1@\2#p" "$file")"
  [ -n "$own" ] || { echo "scan-images: no digest in $file" >&2; exit 1; }
  images="$images
$own"
fi

# The vulnerability database is downloaded once and shared by the scans.
cache="$TOOLS_CACHE/trivy"
mkdir -p "$cache"
summary="${SCAN_SUMMARY:-/dev/null}"
{
  echo "| Image | Result |"
  echo "| --- | --- |"
} >> "$summary"

failed=0
for image in $images; do
  echo
  echo "== $image"
  status=0
  # Trivy reads the image from its registry (no Docker socket). The login goes in by name, never on the command line.
  # The timeout: the first image with Java packages downloads the Java database, minutes over the default 5.
  TRIVY_USERNAME="${GHCR_USER:-}" TRIVY_PASSWORD="${GHCR_TOKEN:-}" docker run --rm -u "$(id -u):$(id -g)" -e HOME=/tmp \
    -e TRIVY_USERNAME -e TRIVY_PASSWORD -v "$cache:/cache" "$TRIVY_IMAGE" image --cache-dir /cache --no-progress \
    --scanners vuln --severity HIGH,CRITICAL --ignore-unfixed --timeout 20m --exit-code 1 "$image" || status=$?
  case "$status" in
    0) echo "| \`$image\` | no finding |" >> "$summary" ;;
    1) echo "| \`$image\` | **HIGH or CRITICAL with a fix** |" >> "$summary"; failed=1 ;;
    *) echo "| \`$image\` | **not scanned** (Trivy ended with $status) |" >> "$summary"; failed=1 ;;
  esac
done

echo
if [ "$failed" -ne 0 ]; then
  echo "scan-images: findings, or images that could not be scanned (the tables are above)" >&2
  exit 1
fi
echo "scan-images: no HIGH or CRITICAL vulnerability with a fix in $(printf '%s\n' "$images" | wc -l | tr -d ' ') images"
