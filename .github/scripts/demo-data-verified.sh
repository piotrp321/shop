#!/bin/sh
# Whether the full test suites of the demo data generator passed for a commit (docs/features/ci-duration/spec.md, D2):
#   demo-data-verified.sh <sha>     exit 0 only when some Actions run of exactly that commit (a deployment, or demo-data.yml
#                                   started by hand) has both jobs "demo data generator full" and "demo data orders full"
#                                   (under the caller's prefix in a deployment) concluded with success. Anything else is a
#                                   refusal: not verified, failed, no run, no network, an error of gh. Exit 1, the message says
#                                   how to verify; usage errors exit 2.
# REPO (default GITHUB_REPOSITORY, else the repository of the checkout) selects the repository.
set -u

[ $# -eq 1 ] || { echo "usage: demo-data-verified.sh <sha>" >&2; exit 2; }
sha="$1"
printf '%s\n' "$sha" | grep -Eqx '[0-9a-f]{40}' || { echo "demo-data-verified.sh: '$sha' is not a full commit sha" >&2; exit 2; }

repo="${REPO:-${GITHUB_REPOSITORY:-}}"
if [ -z "$repo" ]; then
  repo="$(gh repo view --json nameWithOwner --jq .nameWithOwner)" || { echo "demo-data-verified.sh: cannot tell the repository (gh failed): refused" >&2; exit 1; }
fi

refuse() {
  echo "demo-data-verified.sh: the full demo data suites are not verified for $sha: $1" >&2
  echo "demo-data-verified.sh: verify them with: gh workflow run demo-data.yml --ref <branch of this commit> (a deployment of the commit runs them too)" >&2
  exit 1
}

runs="$(gh api "repos/$repo/actions/runs?head_sha=$sha&per_page=100" --jq '.workflow_runs[].id')" ||
  { echo "demo-data-verified.sh: cannot read the runs of $sha (no network or gh failed): refused" >&2; exit 1; }
[ -n "$runs" ] || refuse "no run of Actions for this commit"

seen=0
for run in $runs; do
  generator="$(gh api "repos/$repo/actions/runs/$run/jobs?per_page=100" --jq '.jobs[] | select(.name | test("demo data generator full$")) | .conclusion')" ||
    { echo "demo-data-verified.sh: cannot read the jobs of run $run (gh failed): refused" >&2; exit 1; }
  orders="$(gh api "repos/$repo/actions/runs/$run/jobs?per_page=100" --jq '.jobs[] | select(.name | test("demo data orders full$")) | .conclusion')" ||
    { echo "demo-data-verified.sh: cannot read the jobs of run $run (gh failed): refused" >&2; exit 1; }
  [ -n "$generator$orders" ] && seen=1
  if [ "$generator" = success ] && [ "$orders" = success ]; then
    echo "demo-data-verified.sh: verified for $sha (run $run)"
    exit 0
  fi
done
[ "$seen" = 1 ] && refuse "the suites ran but did not both succeed"
refuse "no run of this commit has the suites"
