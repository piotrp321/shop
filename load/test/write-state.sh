#!/bin/sh
# make load-logic: the tests of the state of the writes scenario (load/lib/write-state.js, load/test/write-state.js) and of its
# initial values and restore (load/lib/restore-state.js, load/test/restore-state.js), of settleAll (load/test/settle.js), of the sample read against a fake API (load/test/write-sample.sh) in the k6
# container of load/k6.sh, without a
# network and without the stack.
# The scripts writes.js, writes-snapshot.js, writes-restore.js and index-check.js are also run up to their init, on the paths that refuse to
# start.
# Exit code: 0 when every case passes, 99 when a case failed, another one (k6 or Docker) when the test could not run.
set -eu

here="$(cd "$(dirname "$0")" && pwd)"
# k6.sh takes the directory of the scripts from its caller: that is load/, not load/test/.
LOAD_DIR="$(cd "$here/.." && pwd)"
# shellcheck source=../k6.sh
. "$here/../k6.sh"

command -v docker > /dev/null 2>&1 || { echo "load-logic: docker is not installed" >&2; exit 2; }
k6_run none "" test/write-state.js
k6_run none "" test/restore-state.js
k6_run none "" test/index-check-state.js
k6_run none "" test/settle.js
# The sample and the initial values read several at once, against a fake API (load/test/write-sample.sh).
sh "$here/write-sample.sh" || exit $?

# The scripts that read the initial values stop before any request when the file is missing, not JSON or not complete, and a
# restore without the initial values or an unknown value of a flag is refused (exit 107 of k6, the reason in the log).
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
printf '{not json' > "$work/broken.json"
printf '{"runId": "writes-x", "variants": []}' > "$work/empty.json"
failed=0
refused() {
  name="$1" expected="$2" script="$3"
  shift 3
  set +e
  output="$(k6_run none "" "$script" -v "$work:/w:ro" -e API_URL=http://api.invalid -e KEYCLOAK_URL=http://kc.invalid "$@" 2>&1)"
  code=$?
  set -e
  if [ "$code" -eq 107 ] && printf '%s' "$output" | grep -qF -- "$expected"; then
    echo "ok   $name"
  else
    echo "FAIL $name (exit $code, expected 107 and '$expected')"
    printf '%s\n' "$output" | tail -5
    failed=1
  fi
}
refused "restore: no initial values file" "/w/missing.json cannot be read" writes-restore.js -e WRITE_SNAPSHOT=/w/missing.json
refused "restore: initial values not JSON" "/w/broken.json are not JSON" writes-restore.js -e WRITE_SNAPSHOT=/w/broken.json
refused "restore: initial values without variants" "/w/empty.json cannot be restored from" writes-restore.js -e WRITE_SNAPSHOT=/w/empty.json
refused "restore: WRITE_LOGOUT other than 0 or 1" "WRITE_LOGOUT must be 0 or 1" writes-restore.js -e WRITE_SNAPSHOT=/w/missing.json -e WRITE_LOGOUT=yes
refused "writes: restore without initial values" "WRITE_SNAPSHOT" writes.js -e WRITE_RATE=1 -e WRITE_RESTORE=1
refused "writes: broken initial values" "/w/broken.json are not JSON" writes.js -e WRITE_RATE=1 -e WRITE_SNAPSHOT=/w/broken.json
refused "snapshot: no file to write to" "SNAPSHOT_FILE" writes-snapshot.js -e WRITE_RATE=1
printf 'p1\n' > "$work/ordered-bad.txt"
printf '\n' > "$work/ordered-empty.txt"
refused "index check: no ordered products file" "/w/missing.txt cannot be read" index-check.js -e ORDERED_FILE=/w/missing.txt
refused "index check: a malformed line" "line 1 of the ordered products" index-check.js -e ORDERED_FILE=/w/ordered-bad.txt
refused "index check: no ordered product" "no ordered product to check" index-check.js -e ORDERED_FILE=/w/ordered-empty.txt
[ "$failed" -eq 0 ] || exit 99
echo "load-logic: ok"
