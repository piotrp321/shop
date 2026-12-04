#!/bin/sh
# E3: a transaction left open on one worker thread (num 1): locks, the state of the backend, the next requests, restarts.
set -u
. "$(dirname "$0")/lib.sh"
one() { docker run --rm --network fpworker_default curlimages/curl:8.11.1 -s -o /dev/null -m 20 -w '%{http_code}' -H "X-E3: $1" -H "CF-Connecting-IP: 10.6.0.$2" http://fpw-api/api/v1/products/$SLUG; }
locks() { P "select count(*) from pg_locks where locktype = 'advisory' and objid = 7"; }
echo "hold: lock during the request: $( (sleep 1; locks) & one hold 1; wait)"
for m in leave throw fatal exit; do
  c=$(one $m 2); sleep 1
  echo "$m: code=$c locks=$(locks) backends=$(backends) next=$(burst 10 /api/v1/products/$SLUG) locks=$(locks) $(metric 'worker_(crashes|restarts)')"
done
