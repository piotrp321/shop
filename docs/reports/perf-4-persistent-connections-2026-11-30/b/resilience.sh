#!/bin/sh
# resilience.sh: on the running p4-api. (1) 32 parallel product requests warm the threads, every Postgres backend of
# p4-api (by its address, nothing else of the stack) is terminated, then 2 x 64 parallel requests: status codes.
# (2) the same for the Redis clients of p4-api with 64 parallel cart writes (the limiter path).
set -eu
S=$(cd "$(dirname "$0")" && pwd)
IP=$(docker inspect p4-api --format '{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}')
SLUG=$(cut -d, -f1 "$S/slugs.txt")
burst() { docker run --rm --network perf-server_default --entrypoint sh curlimages/curl:8.11.1 -c "for i in \$(seq 1 $1); do curl -s -o /dev/null -w '%{http_code}\n' -H \"CF-Connecting-IP: 10.9.\$((i%250)).\$((i%250+1))\" $2 & done; wait" | sort | uniq -c | tr -s ' \n' ' '; }
echo "pg warm: $(burst 32 http://p4-api/api/v1/products/$SLUG)"
echo "pg backends of p4-api: $(docker exec perf-server-postgres-1 psql -U postgres -d shop -Atc "select count(*) from pg_stat_activity where client_addr = '$IP'")"
echo "pg terminated: $(docker exec perf-server-postgres-1 psql -U postgres -d shop -Atc "select count(pg_terminate_backend(pid)) from pg_stat_activity where client_addr = '$IP'")"
echo "pg after: $(burst 64 http://p4-api/api/v1/products/$SLUG)"
echo "pg after2: $(burst 64 http://p4-api/api/v1/products/$SLUG)"
echo "pg backends of p4-api after: $(docker exec perf-server-postgres-1 psql -U postgres -d shop -Atc "select count(*) from pg_stat_activity where client_addr = '$IP'")"
