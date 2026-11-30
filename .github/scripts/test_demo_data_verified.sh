#!/bin/sh
# Tests of demo-data-verified.sh with a fake `gh` that answers from files (the output after --jq): the verified commit and every
# way to a refusal, each of which must exit non-zero (a gh error and no network included).
set -u
here="$(cd "$(dirname "$0")" && pwd)"
tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT
sha=0123456789abcdef0123456789abcdef01234567
mkdir -p "$tmp/bin" "$tmp/data"
# runs: ids; jobs-<run>-generator / jobs-<run>-orders: the conclusions; GH_FAIL: a path fragment for which gh fails.
cat > "$tmp/bin/gh" <<'GH'
#!/bin/sh
[ "$1" = api ] || exit 9
path="$2"
case "$path" in *"$GH_FAIL"*) [ -z "${GH_FAIL:-}" ] || { echo "gh: network" >&2; exit 1; } ;; esac
case "$path" in
  *"actions/runs?head_sha="*) cat "$DATA/runs" ;;
  *"/actions/runs/"*"/jobs"*)
    run="${path#*/actions/runs/}"; run="${run%%/*}"
    case "$*" in *generator*) cat "$DATA/jobs-$run-generator" 2> /dev/null ;; *orders*) cat "$DATA/jobs-$run-orders" 2> /dev/null ;; esac ;;
esac
exit 0
GH
chmod +x "$tmp/bin/gh"

failures=0
# check <name> <expected exit> <args...>
check() {
  name="$1" expected="$2"; shift 2
  PATH="$tmp/bin:$PATH" DATA="$tmp/data" REPO=o/r sh "$here/demo-data-verified.sh" "$@" > "$tmp/out" 2>&1
  status=$?
  if [ "$status" = "$expected" ] && { [ -z "${WANT:-}" ] || grep -q "$WANT" "$tmp/out"; }; then echo "ok: $name"; else echo "FAIL: $name: exit $status, expected $expected"; cat "$tmp/out"; failures=$((failures + 1)); fi
  WANT=
}
reset() { rm -f "$tmp"/data/*; unset GH_FAIL; }
export GH_FAIL=

reset; echo 11 > "$tmp/data/runs"; echo success > "$tmp/data/jobs-11-generator"; echo success > "$tmp/data/jobs-11-orders"
check "both suites succeeded" 0 "$sha"

reset; printf '11\n12\n' > "$tmp/data/runs"; echo failure > "$tmp/data/jobs-11-generator"; echo success > "$tmp/data/jobs-11-orders"
echo success > "$tmp/data/jobs-12-generator"; echo success > "$tmp/data/jobs-12-orders"
check "a failed run and a later green one" 0 "$sha"

reset; echo 11 > "$tmp/data/runs"; echo success > "$tmp/data/jobs-11-generator"; echo failure > "$tmp/data/jobs-11-orders"
check "one suite failed" 1 "$sha"

reset; echo 11 > "$tmp/data/runs"; echo success > "$tmp/data/jobs-11-generator"
check "one suite is missing" 1 "$sha"

reset; echo 11 > "$tmp/data/runs"; echo success > "$tmp/data/jobs-11-generator"; echo skipped > "$tmp/data/jobs-11-orders"
check "one suite was skipped" 1 "$sha"

reset; echo 11 > "$tmp/data/runs"
check "a run without the jobs (the standard CI)" 1 "$sha"

reset; : > "$tmp/data/runs"
check "no run of the commit" 1 "$sha"

reset; echo 11 > "$tmp/data/runs"; echo success > "$tmp/data/jobs-11-generator"; echo success > "$tmp/data/jobs-11-orders"; GH_FAIL=actions/runs?head_sha; export GH_FAIL
WANT="no network or gh failed"; check "gh fails on the list of runs" 1 "$sha"

reset; echo 11 > "$tmp/data/runs"; echo success > "$tmp/data/jobs-11-generator"; echo success > "$tmp/data/jobs-11-orders"; GH_FAIL=/jobs; export GH_FAIL
WANT="gh failed"; check "gh fails on the jobs" 1 "$sha"

check "no argument" 2
check "a short sha" 2 0123456
check "a branch name" 2 main

[ "$failures" = 0 ] || { echo "$failures failed"; exit 1; }
echo "all passed"
