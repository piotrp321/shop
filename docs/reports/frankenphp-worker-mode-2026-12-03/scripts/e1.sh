#!/bin/sh
# E1: dead connections. Warm 16 threads, terminate every backend of fpw-api, 2 x 64 requests; then restart Postgres, 2 x 64.
set -eu
. "$(dirname "$0")/lib.sh"
echo "warm: $(burst 64 /api/v1/products/$SLUG)"; echo "backends: $(backends)"
echo "terminated: $(P "select count(pg_terminate_backend(pid)) from pg_stat_activity where client_addr = '$(IP)'")"
echo "after: $(burst 64 /api/v1/products/$SLUG)"; echo "after2: $(burst 64 /api/v1/products/$SLUG)"; echo "backends: $(backends)"
docker restart fpworker-postgres-1 >/dev/null; until docker exec fpworker-postgres-1 pg_isready -q -U postgres; do sleep 1; done; sleep 2
echo "pg restarted, after: $(burst 64 /api/v1/products/$SLUG)"; echo "after2: $(burst 64 /api/v1/products/$SLUG)"; echo "backends: $(backends)"
echo "listing: $(burst 32 '/api/v1/products?category=buty')"
