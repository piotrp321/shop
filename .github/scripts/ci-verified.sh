#!/bin/sh
# Whether the content of a commit passed the full CI: a run of .github/workflows/ci.yml at the full level that ended with both
# gates `checks` and `e2e` green uploads the artifact `ci-verified-<tree>`, <tree> being the git tree of the commit it tested
# (for a pull request the merge commit GitHub tested). Another commit with the same tree (the merge of the same change into
# main) needs no second run.
#   ci-verified.sh <commit>   exit 0 only when the tree of <commit> has such an artifact that is not expired and belongs to a
#                             run of this repository (not of a fork) of the workflow file .github/workflows/ci.yml that is
#                             completed with the conclusion success. Anything else is "not verified", never exit 0 on doubt:
#                               1  no evidence (no artifact, expired, run unfinished or failed, a fork, another workflow)
#                               2  usage error (no or an empty argument, not a full commit sha)
#                               3  could not tell (a git object is missing, gh or the network failed, the answer is malformed)
#                             The message on stderr says which, and how to get the verification.
# REPO (default GITHUB_REPOSITORY, else the repository of the checkout) selects the repository.
# The artifact name carries the tree, its content is for people only; the run is what is trusted.
set -u

[ $# -eq 1 ] && [ -n "$1" ] || { echo "usage: ci-verified.sh <commit sha>" >&2; exit 2; }
commit="$1"
printf '%s\n' "$commit" | grep -Eqx '[0-9a-f]{40}' || { echo "ci-verified.sh: '$commit' is not a full commit sha" >&2; exit 2; }

hint="verify it with: gh workflow run ci.yml --ref main (the full CI on main records the evidence)"
refuse() {
  echo "ci-verified.sh: not verified: $1" >&2
  echo "ci-verified.sh: $hint" >&2
  exit 1
}
unknown() {
  echo "ci-verified.sh: cannot tell whether $commit is verified: $1 (refused)" >&2
  exit 3
}

tree="$(git rev-parse --verify --quiet "$commit^{tree}")" || unknown "no such commit in this checkout"
printf '%s\n' "$tree" | grep -Eqx '[0-9a-f]{40}' || unknown "git did not give a tree"

repo="${REPO:-${GITHUB_REPOSITORY:-}}"
if [ -z "$repo" ]; then
  repo="$(gh repo view --json nameWithOwner --jq .nameWithOwner)" || unknown "cannot tell the repository (gh failed)"
fi
[ -n "$repo" ] || unknown "cannot tell the repository"

name="ci-verified-$tree"
artifacts="$(gh api "repos/$repo/actions/artifacts?name=$name&per_page=100")" || unknown "cannot list the artifacts (no network or gh failed)"

# The ids of the runs that uploaded an artifact of exactly this name that has not expired. The filter of the API is not trusted.
runs="$(printf '%s' "$artifacts" | python3 -I -c '
import json, sys
name = sys.argv[1]
data = json.load(sys.stdin)
ids = []
for artifact in data["artifacts"]:
    run = artifact.get("workflow_run") or {}
    if artifact.get("name") == name and artifact.get("expired") is False and isinstance(run.get("id"), int) and run["id"] not in ids:
        ids.append(run["id"])
print(" ".join(str(i) for i in ids))
' "$name")" || unknown "the list of artifacts is malformed"
[ -n "$runs" ] || refuse "no artifact $name (or it has expired)"

reasons=""
for run in $runs; do
  info="$(gh api "repos/$repo/actions/runs/$run")" || unknown "cannot read the run $run (gh failed)"
  # Prints "ok" or why the run does not count; a malformed answer fails.
  verdict="$(printf '%s' "$info" | python3 -I -c '
import json, sys
repo, run_id = sys.argv[1].lower(), int(sys.argv[2])
run = json.load(sys.stdin)
path = run["path"]
if run["id"] != run_id:
    print("the answer is for another run")
elif path != ".github/workflows/ci.yml" and not path.startswith(".github/workflows/ci.yml@"):
    print("the run is of the workflow " + path)
elif (run.get("repository") or {}).get("full_name", "").lower() != repo or (run.get("head_repository") or {}).get("full_name", "").lower() != repo:
    print("the run is not of this repository (a fork)")
elif run["status"] != "completed":
    print("the run is " + str(run["status"]))
elif run["conclusion"] != "success":
    print("the run concluded with " + str(run["conclusion"]))
else:
    print("ok")
' "$repo" "$run")" || unknown "the run $run is malformed"
  if [ "$verdict" = ok ]; then
    echo "ci-verified.sh: verified: the tree $tree of $commit passed the full CI (run $run)"
    exit 0
  fi
  reasons="$reasons run $run: $verdict;"
done
refuse "the evidence does not count:$reasons"
