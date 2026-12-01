#!/bin/sh
# Part of make load-logic: the sample and the initial values of the writes scenario (load/lib/write-sample.js, restore.js,
# variant-query.js, read several at once by getJsonAll and findAll) through writes-snapshot.js against fake_api.py, in Docker on a
# network of its own (no stack). The snapshot must hold exactly the variants that fit (no reservation, the price of the panel equal
# to the offer, every query in the window), the reads must go several at once, the queries at the other prices read one page, and an error of one read must stop the run.
# Exit code: 0 when every case passes, 99 when a case failed, 2 when the test could not run.
set -u

here="$(cd "$(dirname "$0")" && pwd)"
# k6.sh takes the directory of the scripts from its caller: that is load/, not load/test/.
# shellcheck disable=SC2034 # read by k6.sh
LOAD_DIR="$(cd "$here/.." && pwd)"
# shellcheck source=../k6.sh
. "$here/../k6.sh"

fail() { echo "write-sample: $*" >&2; exit 2; }
command -v docker > /dev/null 2>&1 || fail "docker is not installed"
network="load-write-sample-$$"
work="$(mktemp -d)"
chmod 777 "$work"
servers=""
cleanup() {
  for s in $servers; do docker rm -f "$s" > /dev/null 2>&1 || true; done
  docker network rm "$network" > /dev/null 2>&1 || true
  rm -rf "$work"
}
trap cleanup EXIT
docker network create "$network" > /dev/null || fail "cannot create a docker network"

# serve <name> [<path answered 500>]: fake_api.py of 100 products, 40 ms a request.
serve() {
  docker run -d --name "$1" --network "$network" -v "$here/fake_api.py:/fake_api.py:ro" python:3.13-alpine \
    python /fake_api.py 100 40 ${2:+"$2"} > /dev/null || fail "cannot start the fake API"
  servers="$servers $1"
  tries=0
  until docker run --rm --network "$network" python:3.13-alpine \
    python -c "import urllib.request; urllib.request.urlopen('http://$1:8080/stats')" > /dev/null 2>&1; do
    tries=$((tries + 1))
    [ "$tries" -lt 30 ] || fail "the fake API does not answer"
    sleep 1
  done
}

# snapshot <server> <output file>: writes-snapshot.js of 40 variants (4 without stock) against the server; its exit code.
snapshot() {
  k6_run "$network" "$work" writes-snapshot.js -e "API_URL=http://$1:8080" -e "KEYCLOAK_URL=http://$1:8080" \
    -e ADMIN_CLIENT_SECRET=fake -e WRITE_RATE=1 -e WRITE_SAMPLE=40 -e WRITE_UNSTOCKED_SHARE=0.1 -e WRITE_DISCOVER_PRODUCTS=100 \
    -e SNAPSHOT_FILE=/out/initial.json > "$2" 2>&1
}

failed=0
server="write-sample-ok-$$"
serve "$server"
if snapshot "$server" "$work/ok.log"; then
  stats="$(docker run --rm --network "$network" python:3.13-alpine \
    python -c "import urllib.request; print(urllib.request.urlopen('http://$server:8080/stats').read().decode())")"
  # The variants that fit: purchasable unless i % 10 == 0, no reservation (i % 7 == 3), the price of the panel of the offer
  # (i % 11 == 5) and, for a purchasable one, the query at the price + 1 grosz in the window (i % 13 == 6).
  if verdict="$(docker run --rm -i -v "$work:/w:ro" python:3.13-alpine python -c '
import json, sys
snapshot = json.load(open("/w/initial.json"))
stats = json.loads(sys.argv[1])
problems = []
variants = snapshot["variants"]
if len(variants) != 40:
    problems.append(f"{len(variants)} variants, 40 expected")
if len({v["variantId"] for v in variants}) != len(variants):
    problems.append("a variant twice")
for v in variants:
    vid, initial, part = v["variantId"], v["initial"], v["part"]
    i = int(vid[1:])
    stocked = i % 10 != 0
    if i % 7 == 3 or i % 11 == 5 or (stocked and i % 13 == 6):
        problems.append(f"{vid} does not fit")
    if v["initial"] != {"gross": 1000 + i, "priceVersion": 7, "physical": 5 if stocked else 0, "reserved": 0, "stockVersion": 3, "purchasable": stocked}:
        problems.append(f"{vid}: initial {initial}")
    if (v["part"] == "unstocked") == stocked:
        problems.append(f"{vid} in the part {part}")
if sum(v["part"] == "unstocked" for v in variants) != 4:
    problems.append("not 4 variants without stock")
at_once = stats["maxInFlight"]
if at_once < 6:
    problems.append(f"at most {at_once} requests at once, the reads are not parallel")
if stats["otherPricePages"] > 0:
    problems.append("the queries at the other prices read past their first page")
print("; ".join(problems) or "ok " + str(stats))
sys.exit(1 if problems else 0)
' "$stats")"; then
    echo "ok   snapshot: the 40 variants that fit, read several at once ($verdict)"
  else
    echo "FAIL snapshot: $verdict"
    failed=1
  fi
else
  echo "FAIL snapshot: exit $?"
  tail -5 "$work/ok.log"
  failed=1
fi

# An error of one read of a candidate stops the run: no snapshot (k6 exit 107), the request named.
broken="write-sample-500-$$"
serve "$broken" "/api/v1/products/p0002"
rm -f "$work/initial.json"
snapshot "$broken" "$work/broken.log"
code=$?
if [ "$code" -eq 107 ] && grep -qF "GET /api/v1/products/p0002 answered 500" "$work/broken.log" && [ ! -e "$work/initial.json" ]; then
  echo "ok   snapshot: an error of one read stops the run"
else
  echo "FAIL snapshot: an error of one read (exit $code, expected 107 and the request named, no file)"
  tail -5 "$work/broken.log"
  failed=1
fi

[ "$failed" -eq 0 ] || exit 99
echo "write-sample: ok"
