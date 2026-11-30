#!/bin/sh
# Whether the content of a commit passed the full CI: a run of .github/workflows/ci.yml at the full level that ended with both
# gates `checks` and `e2e` green uploads the artifact `ci-verified-<tree>`, <tree> being the git tree of the commit it tested
# (for a pull request the merge commit GitHub tested). Another commit with the same tree (the merge of the same change into
# main) needs no second run.
#   ci-verified.sh <commit>   exit 0 only when the tree of <commit> has such an artifact that is not expired and belongs to a
#                             run of this repository (not of a fork) of the workflow file .github/workflows/ci.yml that is
#                             completed with the conclusion success, and that run is one that tested what <commit> holds (below).
#                             Anything else is "not verified", never exit 0 on doubt:
#                               1  no evidence (no artifact, expired, run unfinished or failed, a fork, another workflow, a run
#                                  that did not test this content)
#                               2  usage error (no or an empty argument, not a full commit sha)
#                               3  could not tell (a git object is missing, gh or the network failed, the answer is malformed;
#                                  with several candidate runs: none counted and at least one could not be looked up)
#                             The message on stderr says which, and how to get the verification.
# What counts as a run, from fields that GitHub sets (the artifact itself, its name and content, can be uploaded by any run of
# any branch whose ci.yml was changed, so they prove nothing). The event of the run is push, workflow_dispatch or pull_request:
#   push, workflow_dispatch   the run tested its head_sha with the ci.yml of that commit: the tree of head_sha must be the tree of
#                             <commit>, so the ci.yml that ran is the one inside the verified tree.
#   pull_request              the run tested the merge commit of GitHub, which the API does not show: the blob of
#                             .github/workflows/ci.yml at head_sha must equal that of <commit> (a branch that changes ci.yml is
#                             refused). What stays trusted is a pull request run whose head carries the same ci.yml as the
#                             verified commit: the same assurance as a required check of that pull request.
# The tree and the blob of head_sha come from the local repository when it has the object, else from the API (a depth-1 checkout
# has no other commit; the branch of a squash-merged pull request is gone). If neither answers, that run does not count.
# REPO (default GITHUB_REPOSITORY, else the repository of the checkout) selects the repository.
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

workflow=.github/workflows/ci.yml

# The tree of a commit: the local repository first, else the API. Fails when neither answers or the answer is not that commit.
tree_of() {
  if t="$(git rev-parse --verify --quiet "$1^{tree}" 2> /dev/null)" && printf '%s\n' "$t" | grep -Eqx '[0-9a-f]{40}'; then
    printf '%s\n' "$t"
    return 0
  fi
  out="$(gh api "repos/$repo/git/commits/$1")" || return 1
  printf '%s' "$out" | python3 -I -c '
import json, re, sys
data = json.load(sys.stdin)
tree = data["tree"]["sha"]
if data["sha"] != sys.argv[1] or not re.fullmatch("[0-9a-f]{40}", tree):
    raise ValueError("not the commit asked for")
print(tree)
' "$1"
}

# The blob of the workflow file at a commit: the local repository first, else the API.
blob_of() {
  if b="$(git rev-parse --verify --quiet "$1:$workflow" 2> /dev/null)" && printf '%s\n' "$b" | grep -Eqx '[0-9a-f]{40}'; then
    printf '%s\n' "$b"
    return 0
  fi
  out="$(gh api "repos/$repo/contents/$workflow?ref=$1")" || return 1
  printf '%s' "$out" | python3 -I -c '
import json, re, sys
data = json.load(sys.stdin)
if data["type"] != "file" or data["path"] != sys.argv[1] or not re.fullmatch("[0-9a-f]{40}", data["sha"]):
    raise ValueError("not the workflow file")
print(data["sha"])
' "$workflow"
}

# What is the run: prints "ok <event> <head sha>" or why it does not count; a malformed answer fails.
judge() {
  printf '%s' "$1" | python3 -I -c '
import json, re, sys
repo, run_id, workflow = sys.argv[1].lower(), int(sys.argv[2]), sys.argv[3]
run = json.load(sys.stdin)
path = run["path"]
if run["id"] != run_id:
    print("no the answer is for another run")
elif path != workflow and not path.startswith(workflow + "@"):
    print("no the run is of the workflow " + path)
elif (run.get("repository") or {}).get("full_name", "").lower() != repo or (run.get("head_repository") or {}).get("full_name", "").lower() != repo:
    print("no the run is not of this repository (a fork)")
elif run["status"] != "completed":
    print("no the run is " + str(run["status"]))
elif run["conclusion"] != "success":
    print("no the run concluded with " + str(run["conclusion"]))
elif run["event"] not in ("push", "workflow_dispatch", "pull_request"):
    print("no the run was started by the event " + str(run["event"]))
elif not re.fullmatch("[0-9a-f]{40}", run["head_sha"]):
    raise ValueError("head_sha")
else:
    print("ok " + run["event"] + " " + run["head_sha"])
' "$repo" "$2" "$workflow"
}

reasons=""
lookups_failed=""
for run in $runs; do
  info="$(gh api "repos/$repo/actions/runs/$run")" || { lookups_failed="$lookups_failed $run"; reasons="$reasons run $run: cannot read it;"; continue; }
  verdict="$(judge "$info" "$run")" || { lookups_failed="$lookups_failed $run"; reasons="$reasons run $run: malformed;"; continue; }
  case "$verdict" in
    "no "*) reasons="$reasons run $run: ${verdict#no };"; continue ;;
  esac
  event="$(printf '%s' "$verdict" | cut -d' ' -f2)"
  head="$(printf '%s' "$verdict" | cut -d' ' -f3)"
  case "$event" in
    push | workflow_dispatch)
      if ! tested="$(tree_of "$head")"; then
        lookups_failed="$lookups_failed $run"; reasons="$reasons run $run: cannot read the tree of $head;"; continue
      fi
      if [ "$tested" != "$tree" ]; then
        reasons="$reasons run $run: it tested $head, whose tree is not that of $commit;"; continue
      fi ;;
    pull_request)
      if ! mine="$(git rev-parse --verify --quiet "$commit:$workflow")"; then
        reasons="$reasons run $run: $commit has no $workflow;"; continue
      fi
      if ! tested="$(blob_of "$head")"; then
        lookups_failed="$lookups_failed $run"; reasons="$reasons run $run: cannot read $workflow at $head;"; continue
      fi
      if [ "$tested" != "$mine" ]; then
        reasons="$reasons run $run: its head $head has another $workflow than $commit;"; continue
      fi ;;
  esac
  echo "ci-verified.sh: verified: the tree $tree of $commit passed the full CI (run $run, $event)"
  exit 0
done
[ -z "$lookups_failed" ] || unknown "no run counted and some could not be checked:$reasons"
refuse "the evidence does not count:$reasons"
