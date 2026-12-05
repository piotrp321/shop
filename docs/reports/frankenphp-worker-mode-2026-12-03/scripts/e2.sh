#!/bin/sh
# E2: the session of every request is reset. 100 product + 50 category tree + 50 cart create requests, 16 in parallel;
# DISCARD ALL and the connects counted by pg_stat_statements against the requests.
set -eu
. "$(dirname "$0")/lib.sh"
docker exec fpworker-postgres-1 psql -U postgres -d postgres -Atc "select pg_stat_statements_reset()" >/dev/null
docker run --rm --network fpworker_default --entrypoint sh curlimages/curl:8.11.1 -c "
 for b in 1 2 3 4 5 6 7 8 9 10 11 12; do
  for i in \$(seq 1 16); do
   case \$((i % 4)) in 0) u=/api/v1/categories; m=GET;; 1) u=/api/v1/guest-carts; m=POST;; *) u=/api/v1/products/$SLUG; m=GET;; esac
   curl -s -o /dev/null -X \$m -H 'Content-Type: application/json' -H \"CF-Connecting-IP: 10.7.\$b.\$i\" --data-binary '{}' -w '%{http_code}\n' http://fpw-api\$u &
  done; wait
 done" | sort | uniq -c | tr -s ' \n' ' '; echo
docker exec fpworker-postgres-1 psql -U postgres -d postgres -Atc "select calls, query from pg_stat_statements where dbid = (select oid from pg_database where datname = 'shop') and query ~* '^(DISCARD|ROLLBACK|SET NAMES)' order by query"
echo "backends: $(backends)"
