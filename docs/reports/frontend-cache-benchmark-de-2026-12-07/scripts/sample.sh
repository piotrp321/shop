#!/bin/sh
# sample.sh <out-dir>: every 15 s one line per container of the perf-server project (samples.txt: epoch service cpu_usage_usec
# memory_current), the process metrics of every store replica from its port 9464 (proc.txt: epoch service rss heap_used heap_total
# external) and the depth of the messenger queues (queues.txt); until <out-dir>/stop exists.
out=$1
P=perf-server
while [ ! -e "$out/stop" ]; do
  ts=$(date +%s)
  docker ps --filter label=com.docker.compose.project=$P --format '{{.ID}} {{.Label "com.docker.compose.service"}}' |
  while read -r id svc; do
    case "$svc" in store|store-2|store-3|store-4|varnish|redis-cache|api|worker|worker-relay|worker-indexing|worker-commands|elasticsearch|postgres|rabbitmq|redis)
      v=$(docker exec "$id" sh -c 'awk "/^usage_usec/{print \$2}" /sys/fs/cgroup/cpu.stat; cat /sys/fs/cgroup/memory.current' 2>/dev/null | tr '\n' ' ')
      echo "$ts $svc $v" >> "$out/samples.txt"
      case "$svc" in store*)
        m=$(docker exec "$id" wget -qO- http://127.0.0.1:9464/metrics 2>/dev/null |
          awk '/^process_resident_memory_bytes /{r=$2} /^nodejs_heap_used_bytes /{u=$2} /^nodejs_heap_total_bytes /{t=$2} /^nodejs_external_memory_bytes /{e=$2} END{print r, u, t, e}')
        echo "$ts $svc $m" >> "$out/proc.txt" ;;
      esac ;;
    esac
  done
  q=$(docker compose -p $P exec -T postgres psql -U postgres -d shop -Atc "select queue_name, count(*) from messenger_messages group by 1 union all select 'scheduled_due', count(*) from messenger_messages where queue_name = 'scheduled' and available_at < now() and delivered_at is null" 2>/dev/null | tr '\n' ' ')
  echo "$ts $q" >> "$out/queues.txt"
  sleep 15
done
