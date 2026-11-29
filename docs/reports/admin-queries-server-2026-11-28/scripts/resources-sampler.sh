#!/bin/sh
# Every 10 s until the file $2 appears, one line per container of the stack: the cgroup of the container (PSI some avg10 of the CPU,
# the memory and the I/O; anon and file of memory.stat; oom_kill of memory.events), docker stats (CPU, memory, block I/O), and for
# Elasticsearch the heap and the GC of the JVM. Run from the worktree of the stack:  resources-sampler.sh OUT STOPFILE
out="$1"; stop="$2"
while [ ! -e "$stop" ]; do
  now=$(date +%s)
  docker stats --no-stream --format '{{.Name}} {{.CPUPerc}} {{.MemUsage}} {{.BlockIO}}' $(docker compose ps -q) 2>/dev/null | sed "s/^/$now stats /" >> "$out"
  for c in elasticsearch postgres api store; do
    docker compose exec -T "$c" sh -c 'printf "cpu %s | mem %s | io %s | anon %s file %s | oom %s\n" "$(head -1 /sys/fs/cgroup/cpu.pressure | cut -d" " -f2)" "$(head -1 /sys/fs/cgroup/memory.pressure | cut -d" " -f2)" "$(head -1 /sys/fs/cgroup/io.pressure | cut -d" " -f2)" "$(grep "^anon " /sys/fs/cgroup/memory.stat | cut -d" " -f2)" "$(grep "^file " /sys/fs/cgroup/memory.stat | cut -d" " -f2)" "$(grep oom_kill /sys/fs/cgroup/memory.events | cut -d" " -f2)"' 2>/dev/null | sed "s/^/$now cg $c /" >> "$out"
  done
  docker compose exec -T elasticsearch curl -s "localhost:9200/_nodes/stats/jvm?filter_path=nodes.*.jvm.mem.heap_used_percent,nodes.*.jvm.gc.collectors" 2>/dev/null | sed "s/^/$now jvm /" >> "$out"
  echo >> "$out"
  sleep 10
done
