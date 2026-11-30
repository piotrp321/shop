#!/bin/sh
# Tests of ci-verified.sh in a scratch git repository with a fake `gh` that answers from files: the verified commit and every
# way to a refusal (each must exit non-zero with its own code), including the attempts to pass off an artifact that does not count.
set -u
here="$(cd "$(dirname "$0")" && pwd)"
tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT
mkdir -p "$tmp/bin" "$tmp/data" "$tmp/repo"
git -C "$tmp/repo" init -q
g() { git -C "$tmp/repo" -c user.name=t -c user.email=t@t "$@"; }
mkdir -p "$tmp/repo/.github/workflows"
# commit: the verified commit (ci.yml X). same_ci: another tree with the same ci.yml. changed_ci: another ci.yml (Y).
echo X > "$tmp/repo/.github/workflows/ci.yml"; g add -A; g commit -q -m one
commit="$(g rev-parse HEAD)"
tree="$(g rev-parse 'HEAD^{tree}')"
blob_x="$(g rev-parse HEAD:.github/workflows/ci.yml)"
echo more > "$tmp/repo/file"; g add -A; g commit -q -m two
same_ci="$(g rev-parse HEAD)"
echo Y > "$tmp/repo/.github/workflows/ci.yml"; g add -A; g commit -q -m three
changed_ci="$(g rev-parse HEAD)"
blob_y="$(g rev-parse HEAD:.github/workflows/ci.yml)"
tree_changed="$(g rev-parse 'HEAD^{tree}')"
# The tests run on the first commit (the verified one) in the worktree.
g checkout -q "$commit"
other=0123456789abcdef0123456789abcdef01234567
# artifacts: the answer of the list; run-<id>: the answer for a run; GH_FAIL: a path fragment for which gh fails.
cat > "$tmp/bin/gh" <<'GH'
#!/bin/sh
[ "$1" = api ] || exit 9
path="$2"
if [ -n "${GH_FAIL:-}" ]; then case "$path" in *"$GH_FAIL"*) echo "gh: network" >&2; exit 1 ;; esac; fi
case "$path" in
  *"/actions/artifacts?"*) cat "$DATA/artifacts" ;;
  *"/actions/runs/"*) cat "$DATA/run-${path##*/}" 2> /dev/null || exit 1 ;;
  *"/git/commits/"*) cat "$DATA/commit-${path##*/}" 2> /dev/null || exit 1 ;;
  *"/contents/"*) cat "$DATA/contents-${path##*=}" 2> /dev/null || exit 1 ;;
esac
exit 0
GH
chmod +x "$tmp/bin/gh"

failures=0
# check <name> <expected exit> <args...>; WANT is a text the stderr must hold
check() {
  name="$1" expected="$2"; shift 2
  (cd "$tmp/repo" && PATH="$tmp/bin:$PATH" DATA="$tmp/data" REPO=o/r sh "$here/ci-verified.sh" "$@") > "$tmp/out" 2>&1
  status=$?
  if [ "$status" = "$expected" ] && { [ -z "${WANT:-}" ] || grep -q "$WANT" "$tmp/out"; }; then echo "ok: $name"; else echo "FAIL: $name: exit $status, expected $expected"; cat "$tmp/out"; failures=$((failures + 1)); fi
  WANT=
}
# artifact <id> <run id> <expired> [name]
artifact() { printf '{"id":%s,"name":"%s","expired":%s,"workflow_run":{"id":%s}}' "$1" "${4:-ci-verified-$tree}" "$3" "$2"; }
# listing <artifact>...
listing() { printf '{"total_count":1,"artifacts":[%s]}' "$(echo "$*" | sed 's/} {/},{/g')" > "$tmp/data/artifacts"; }
# run <id> <path> <status> <conclusion> <repository> <head repository> [event [head sha]]: head sha $commit and push by default
run() { printf '{"id":%s,"path":"%s","status":"%s","conclusion":%s,"repository":{"full_name":"%s"},"head_repository":{"full_name":"%s"},"event":"%s","head_sha":"%s"}' "$1" "$2" "$3" "$4" "$5" "$6" "${7:-push}" "${8:-$commit}" > "$tmp/data/run-$1"; }
# What the API says about a commit that is not in the checkout: commit_api <sha> <tree>; contents_api <sha> <blob>
commit_api() { printf '{"sha":"%s","tree":{"sha":"%s"}}' "$1" "$2" > "$tmp/data/commit-$1"; }
contents_api() { printf '{"type":"file","path":".github/workflows/ci.yml","sha":"%s"}' "$2" > "$tmp/data/contents-$1"; }
ci=.github/workflows/ci.yml
reset() { rm -f "$tmp"/data/*; GH_FAIL=; export GH_FAIL; }

reset; listing "$(artifact 1 11 false)"; run 11 $ci completed '"success"' o/r o/r
WANT="verified" check "an artifact of the tree from a green run of ci.yml" 0 "$commit"

reset; listing "$(artifact 1 11 false)"; run 11 $ci@refs/heads/main completed '"success"' O/R o/R
check "the path with a ref and another case of the names" 0 "$commit"

reset; listing "$(artifact 1 11 false) $(artifact 2 12 false)"; run 11 $ci completed '"failure"' o/r o/r; run 12 $ci completed '"success"' o/r o/r
check "a failed run and a later green one" 0 "$commit"

# The ways to refuse (exit 1: no evidence)
reset; listing; printf '{"total_count":0,"artifacts":[]}' > "$tmp/data/artifacts"
WANT="no artifact" check "no artifact" 1 "$commit"

reset; listing "$(artifact 1 11 true)"; run 11 $ci completed '"success"' o/r o/r
WANT="no artifact" check "an expired artifact" 1 "$commit"

reset; listing "$(artifact 1 11 false "ci-verified-$other")"; run 11 $ci completed '"success"' o/r o/r
check "an artifact of another tree that the list returned anyway" 1 "$commit"

reset; listing "$(artifact 1 11 false "not-ci-verified-$tree")"; run 11 $ci completed '"success"' o/r o/r
check "an artifact with a longer name" 1 "$commit"

reset; listing "$(artifact 1 11 false)"; run 11 $ci in_progress null o/r o/r
WANT="in_progress" check "the run is still in progress" 1 "$commit"

reset; listing "$(artifact 1 11 false)"; run 11 $ci completed '"failure"' o/r o/r
WANT="failure" check "the run failed" 1 "$commit"

reset; listing "$(artifact 1 11 false)"; run 11 $ci completed '"cancelled"' o/r o/r
check "the run was cancelled" 1 "$commit"

reset; listing "$(artifact 1 11 false)"; run 11 $ci completed '"skipped"' o/r o/r
check "the run was skipped" 1 "$commit"

reset; listing "$(artifact 1 11 false)"; run 11 $ci completed '"success"' o/r attacker/r
WANT="fork" check "a run of a fork (the head repository is another)" 1 "$commit"

reset; listing "$(artifact 1 11 false)"; run 11 $ci completed '"success"' other/r other/r
WANT="fork" check "a run of another repository" 1 "$commit"

reset; listing "$(artifact 1 11 false)"; run 11 .github/workflows/other.yml completed '"success"' o/r o/r
WANT="other.yml" check "an artifact of a run of another workflow file" 1 "$commit"

reset; listing "$(artifact 1 11 false)"; run 11 .github/workflows/ci.yml.evil completed '"success"' o/r o/r
check "a path that only starts with ci.yml" 1 "$commit"

reset; listing "$(artifact 1 11 false)"; run 11 evil/.github/workflows/ci.yml completed '"success"' o/r o/r
check "a path that only ends with ci.yml" 1 "$commit"

reset; listing "$(artifact 1 11 false)"; run 12 $ci completed '"success"' o/r o/r; cp "$tmp/data/run-12" "$tmp/data/run-11"
check "the answer is for another run than the artifact names" 1 "$commit"

# What a run tested (F1): the events and what each must have tested
reset; listing "$(artifact 1 11 false)"; run 11 $ci completed '"success"' o/r o/r push "$commit"
WANT="verified" check "a push run that tested the commit itself" 0 "$commit"

reset; listing "$(artifact 1 11 false)"; run 11 $ci completed '"success"' o/r o/r workflow_dispatch "$commit"
check "a manual run that tested the commit itself" 0 "$commit"

reset; listing "$(artifact 1 11 false)"; run 11 $ci completed '"success"' o/r o/r push "$changed_ci"
WANT="whose tree is not" check "a push run of another tree (a branch with a changed ci.yml that uploaded the artifact)" 1 "$commit"

reset; listing "$(artifact 1 11 false)"; run 11 $ci completed '"success"' o/r o/r workflow_dispatch "$changed_ci"
WANT="whose tree is not" check "a manual run of another tree" 1 "$commit"

reset; listing "$(artifact 1 11 false)"; run 11 $ci completed '"success"' o/r o/r workflow_dispatch "$same_ci"
check "a manual run of a commit with the same ci.yml but another tree" 1 "$commit"

reset; listing "$(artifact 1 11 false)"; run 11 $ci completed '"success"' o/r o/r push "$other"; commit_api "$other" "$tree"
check "a push run of a commit that is not in the checkout whose tree the API gives equal" 0 "$commit"

reset; listing "$(artifact 1 11 false)"; run 11 $ci completed '"success"' o/r o/r push "$other"; commit_api "$other" "$tree_changed"
check "the same, with another tree from the API" 1 "$commit"

reset; listing "$(artifact 1 11 false)"; run 11 $ci completed '"success"' o/r o/r push "$other"
check "a push run of a commit that neither the checkout nor the API knows" 3 "$commit"

reset; listing "$(artifact 1 11 false)"; run 11 $ci completed '"success"' o/r o/r push "$other"; commit_api "$other" "$tree"; GH_FAIL=/git/commits/; export GH_FAIL
check "the API fails on the commit of the run" 3 "$commit"

reset; listing "$(artifact 1 11 false)"; run 11 $ci completed '"success"' o/r o/r push "$other"; echo '{"sha":"x"' > "$tmp/data/commit-$other"
check "a malformed answer for the commit of the run" 3 "$commit"

reset; listing "$(artifact 1 11 false)"; run 11 $ci completed '"success"' o/r o/r push "$other"; commit_api "$changed_ci" "$tree"; cp "$tmp/data/commit-$changed_ci" "$tmp/data/commit-$other"
check "the API answers for another commit than asked" 3 "$commit"

reset; listing "$(artifact 1 11 false)"; run 11 $ci completed '"success"' o/r o/r pull_request "$same_ci"
WANT="verified" check "a pull request run whose head has the same ci.yml (local)" 0 "$commit"

reset; listing "$(artifact 1 11 false)"; run 11 $ci completed '"success"' o/r o/r pull_request "$commit"
check "a pull request run of the commit itself" 0 "$commit"

reset; listing "$(artifact 1 11 false)"; run 11 $ci completed '"success"' o/r o/r pull_request "$changed_ci"
WANT="another .github/workflows/ci.yml" check "a pull request run whose head has a changed ci.yml" 1 "$commit"

reset; listing "$(artifact 1 11 false)"; run 11 $ci completed '"success"' o/r o/r pull_request "$other"; contents_api "$other" "$blob_x"
check "a pull request run, head not local, the API gives the same ci.yml" 0 "$commit"

reset; listing "$(artifact 1 11 false)"; run 11 $ci completed '"success"' o/r o/r pull_request "$other"; contents_api "$other" "$blob_y"
check "a pull request run, head not local, the API gives another ci.yml" 1 "$commit"

reset; listing "$(artifact 1 11 false)"; run 11 $ci completed '"success"' o/r o/r pull_request "$other"
check "a pull request run, head known to nobody" 3 "$commit"

reset; listing "$(artifact 1 11 false)"; run 11 $ci completed '"success"' o/r o/r pull_request "$other"; contents_api "$other" "$blob_x"; GH_FAIL=/contents/; export GH_FAIL
check "the API fails on the ci.yml of the head" 3 "$commit"

reset; listing "$(artifact 1 11 false)"; run 11 $ci completed '"success"' o/r o/r pull_request "$other"; printf '{"type":"dir","path":".github/workflows/ci.yml","sha":"%s"}' "$blob_x" > "$tmp/data/contents-$other"
check "the API answers a directory for the ci.yml" 3 "$commit"

for event in workflow_run schedule pull_request_target repository_dispatch release; do
  reset; listing "$(artifact 1 11 false)"; run 11 $ci completed '"success"' o/r o/r "$event" "$commit"
  WANT="the event" check "a run started by the event '$event'" 1 "$commit"
done

reset; listing "$(artifact 1 11 false)"; printf '{"id":11,"path":"%s","status":"completed","conclusion":"success","repository":{"full_name":"o/r"},"head_repository":{"full_name":"o/r"},"head_sha":"%s"}' "$ci" "$commit" > "$tmp/data/run-11"
check "a run without an event" 3 "$commit"

reset; listing "$(artifact 1 11 false)"; run 11 $ci completed '"success"' o/r o/r push nothex
check "a run with a head_sha that is not a sha" 3 "$commit"

# Several candidate runs (F4): a failed lookup of one does not hide another that counts
reset; listing "$(artifact 1 11 false) $(artifact 2 12 false)"; run 12 $ci completed '"success"' o/r o/r push "$commit"
check "the first run cannot be read, the second counts" 0 "$commit"

reset; listing "$(artifact 1 11 false) $(artifact 2 12 false)"; run 11 $ci completed '"success"' o/r o/r push "$other"; run 12 $ci completed '"success"' o/r o/r push "$commit"
check "the tree of the first cannot be read, the second counts" 0 "$commit"

reset; listing "$(artifact 1 11 false) $(artifact 2 12 false)"; run 12 $ci completed '"failure"' o/r o/r push "$commit"
WANT="some could not be checked" check "the first cannot be read, the second failed" 3 "$commit"

reset; listing "$(artifact 1 11 false) $(artifact 2 12 false)"; run 11 $ci completed '"failure"' o/r o/r push "$commit"
WANT="some could not be checked" check "the first failed, the second cannot be read" 3 "$commit"

reset; listing "$(artifact 1 11 false) $(artifact 2 12 false)"; run 11 $ci completed '"failure"' o/r o/r push "$commit"; run 12 $ci completed '"cancelled"' o/r o/r push "$commit"
check "two runs that do not count and none failed to read" 1 "$commit"

# Could not tell (exit 3)
reset; listing "$(artifact 1 11 false)"; run 11 $ci completed '"success"' o/r o/r; GH_FAIL=/actions/artifacts; export GH_FAIL
WANT="no network or gh failed" check "gh fails on the list of artifacts" 3 "$commit"

reset; listing "$(artifact 1 11 false)"; run 11 $ci completed '"success"' o/r o/r; GH_FAIL=/actions/runs/; export GH_FAIL
WANT="cannot read it" check "gh fails on the run" 3 "$commit"

reset; listing "$(artifact 1 11 false)"
check "no answer for the run" 3 "$commit"

reset; echo '{' > "$tmp/data/artifacts"
WANT="malformed" check "malformed list of artifacts" 3 "$commit"

reset; echo '[]' > "$tmp/data/artifacts"
check "the list is not an object" 3 "$commit"

reset; echo '{"artifacts":null}' > "$tmp/data/artifacts"
check "the artifacts are null" 3 "$commit"

reset; listing "$(artifact 1 11 false)"; echo 'not json' > "$tmp/data/run-11"
WANT="malformed" check "malformed run" 3 "$commit"

reset; listing "$(artifact 1 11 false)"; echo '{"id":11}' > "$tmp/data/run-11"
check "a run without the fields" 3 "$commit"

reset; listing "$(artifact 1 11 false)"; run 11 $ci completed '"success"' o/r o/r
WANT="no such commit" check "a commit that is not in the checkout" 3 "$other"

# Usage (exit 2)
check "no argument" 2
check "an empty argument" 2 ""
check "two arguments" 2 "$commit" "$commit"
check "a short sha" 2 "${commit%??????????}"
check "a branch name" 2 HEAD
check "an option" 2 --help

[ "$failures" = 0 ] || { echo "$failures failed"; exit 1; }
echo "all passed"
