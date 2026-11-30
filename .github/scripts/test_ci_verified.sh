#!/bin/sh
# Tests of ci-verified.sh in a scratch git repository with a fake `gh` that answers from files: the verified commit and every
# way to a refusal (each must exit non-zero with its own code), including the attempts to pass off an artifact that does not count.
set -u
here="$(cd "$(dirname "$0")" && pwd)"
tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT
mkdir -p "$tmp/bin" "$tmp/data" "$tmp/repo"
git -C "$tmp/repo" init -q
git -C "$tmp/repo" -c user.name=t -c user.email=t@t commit -q --allow-empty -m one
commit="$(git -C "$tmp/repo" rev-parse HEAD)"
tree="$(git -C "$tmp/repo" rev-parse 'HEAD^{tree}')"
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
# run <id> <path> <status> <conclusion> <repository> <head repository>
run() { printf '{"id":%s,"path":"%s","status":"%s","conclusion":%s,"repository":{"full_name":"%s"},"head_repository":{"full_name":"%s"}}' "$1" "$2" "$3" "$4" "$5" "$6" > "$tmp/data/run-$1"; }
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

# Could not tell (exit 3)
reset; listing "$(artifact 1 11 false)"; run 11 $ci completed '"success"' o/r o/r; GH_FAIL=/actions/artifacts; export GH_FAIL
WANT="no network or gh failed" check "gh fails on the list of artifacts" 3 "$commit"

reset; listing "$(artifact 1 11 false)"; run 11 $ci completed '"success"' o/r o/r; GH_FAIL=/actions/runs/; export GH_FAIL
WANT="gh failed" check "gh fails on the run" 3 "$commit"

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
