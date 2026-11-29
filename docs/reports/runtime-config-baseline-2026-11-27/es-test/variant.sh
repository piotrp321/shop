#!/bin/sh
# Usage: variant.sh MEM HEAP  (e.g. 5g 2g). Recreates only the ES container of perf-server with that memory and heap,
# waits for green/yellow, then drops the page cache of the Docker VM and the ES caches. Data volume untouched.
set -eu
MEM=$1; HEAP=$2; D=$(dirname "$0"); P=/Users/pp/Development/claude/shop/.claude/worktrees/perf-server
cat > "$D/es-variant.yaml" <<Y
services:
  elasticsearch:
    mem_limit: $MEM
    memswap_limit: $MEM
    environment: { ES_JAVA_OPTS: -Xms$HEAP -Xmx$HEAP }
Y
docker compose -p perf-server --project-directory "$P" -f "$P/compose.yaml" -f "$P/docker-compose.override.yml" -f "$D/es-variant.yaml" up -d --no-deps elasticsearch >/dev/null
for i in $(seq 1 120); do
  s=$(docker exec perf-server-elasticsearch-1 curl -s 'localhost:9200/_cluster/health?filter_path=status' 2>/dev/null || true)
  case "$s" in *green*|*yellow*) break;; esac; sleep 5
done
case "$s" in *green*|*yellow*) ;; *) echo "ES not healthy: $s" >&2; exit 1;; esac
docker exec perf-server-elasticsearch-1 curl -s -XPOST 'localhost:9200/_cache/clear' >/dev/null
docker run --rm --privileged alpine:3 sh -c 'sync; echo 3 > /proc/sys/vm/drop_caches'
m=$(docker inspect perf-server-elasticsearch-1 --format '{{.HostConfig.Memory}}')
h=$(docker exec perf-server-elasticsearch-1 curl -s 'localhost:9200/_nodes/_local/stats/jvm?filter_path=**.heap_max_in_bytes')
echo "variant mem=$m heap=$h"
