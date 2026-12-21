#!/bin/sh
# make load-logic: the test of the draws and of the models of the traffic (load/lib/random.js, load/lib/mix.js, the pool of
# load/lib/data.js; load/test/traffic.js) in the k6 container of load/k6.sh, without a network and without the stack: once per
# model, once with another RUN_SEED, once with the pool of a file (POOL_FILE), and the refusal of a file read with another seed.
# Exit code: 0 when every case passes, 99 when a case failed, another one (k6 or Docker) when the test could not run.
set -eu

here="$(cd "$(dirname "$0")" && pwd)"
# k6.sh takes the directory of the scripts from its caller: that is load/, not load/test/.
LOAD_DIR="$(cd "$here/.." && pwd)"
# shellcheck source=../k6.sh
. "$here/../k6.sh"

command -v docker > /dev/null 2>&1 || { echo "load-logic: docker is not installed" >&2; exit 2; }
pool="$(mktemp -d)"
trap 'rm -rf "$pool"' EXIT
# The file load/pool.js writes, of a catalog of 9620 products read whole with LOAD_SEED=1, with the facets of traffic.js.
{
  printf '{"meta":{"seed":1,"catalog":9620,"complete":true,"size":9620},"products":['
  seq 0 9619 | awk '{ printf "%s\"/p%s-s%s\"", (NR > 1 ? "," : ""), $1 + 1, $1 }'
  big='"pages":416,"price":[10,2000],"available":true,"options":[["Kolor",["czarny","biały","czerwony"]],["Rozmiar",["40","41","42"]]],"categories":["r0/m0/l0","r0/m0/l1"]'
  small='"pages":2,"price":null,"available":false,"options":[],"categories":[]'
  printf '],"phrases":["buty","kurtka","czapka"],"phraseFacets":[{%s},{%s}],' "$big" "$small"
  printf '"categoryFacets":[{"path":"r0",%s},{"path":"r0/m0",%s}]}' "$big" "$small"
} > "$pool/pool.json"
chmod -R a+rX "$pool"

addresses="-e STORE_URL=http://store.invalid -e API_URL=http://api.invalid"
# shellcheck disable=SC2086 # the options of docker are separate words
k6_run none "" test/traffic.js $addresses -e TRAFFIC=realistic
# shellcheck disable=SC2086
k6_run none "" test/traffic.js $addresses -e TRAFFIC=realistic -e RUN_SEED=7
# shellcheck disable=SC2086
k6_run none "" test/traffic.js $addresses -e TRAFFIC=uniform
# shellcheck disable=SC2086
k6_run none "$pool" test/traffic.js $addresses -e TRAFFIC=realistic -e POOL_FILE=/out/pool.json
# shellcheck disable=SC2086
if refused="$(k6_run none "$pool" test/traffic.js $addresses -e POOL_FILE=/out/pool.json -e LOAD_SEED=2 2>&1)"; then
  echo "load-logic: a pool read with LOAD_SEED=1 was taken by a run with LOAD_SEED=2" >&2
  exit 99
fi
printf '%s' "$refused" | grep -q 'was read with LOAD_SEED=1' || { printf '%s\n' "$refused" >&2; echo "load-logic: the run with another seed failed for another reason" >&2; exit 99; }
echo "load-logic: traffic ok"
