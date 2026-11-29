#!/bin/sh
# Usage: sampler.sh OUT  — every 5 s raw cgroup + ES node stats of perf-server ES, until killed.
OUT=$1
while :; do
  docker exec perf-server-elasticsearch-1 sh -c 'echo "@@ $(date -u +%H:%M:%S)"; echo "## memory.current $(cat /sys/fs/cgroup/memory.current)"; grep -E "^(anon|file|active_file|inactive_file|shmem) " /sys/fs/cgroup/memory.stat; echo "## io"; cat /sys/fs/cgroup/io.stat; echo "## cpu"; grep usage_usec /sys/fs/cgroup/cpu.stat; echo "## psi"; head -1 /sys/fs/cgroup/memory.pressure; head -1 /sys/fs/cgroup/io.pressure; echo "## es"; curl -s "localhost:9200/_nodes/_local/stats/jvm,breaker,thread_pool,indices?filter_path=nodes.*.jvm.mem.heap_used_in_bytes,nodes.*.jvm.mem.pools.old.used_in_bytes,nodes.*.jvm.gc,nodes.*.breakers.*.tripped,nodes.*.breakers.parent.estimated_size_in_bytes,nodes.*.thread_pool.search,nodes.*.indices.search.query_total,nodes.*.indices.search.query_time_in_millis,nodes.*.indices.search.fetch_time_in_millis"; echo' >> "$OUT" 2>/dev/null
  sleep 5
done
