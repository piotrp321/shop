#!/bin/sh
# sample.sh <out-dir>: every 15 s one line per container of the perf-server project: epoch service cpu_usage_usec memory_current,
# plus the depth of the messenger queues; until <out-dir>/stop exists.
out=$1
P=perf-server
while [ ! -e "$out/stop" ]; do
  ts=$(date +%s)
  docker ps --filter label=com.docker.compose.project=$P --format '{{.ID}} {{.Label "com.docker.compose.service"}}' |
  while read -r id svc; do
    case "$svc" in store|varnish|redis-cache|api|worker|worker-relay|worker-indexing|worker-commands|elasticsearch|postgres|rabbitmq|redis)
      v=$(docker exec "$id" sh -c 'awk "/^usage_usec/{print \$2}" /sys/fs/cgroup/cpu.stat; cat /sys/fs/cgroup/memory.current' 2>/dev/null | tr '\n' ' ')
      echo "$ts $svc $v" ;;
    esac
  done >> "$out/samples.txt"
  q=$(docker compose -p $P exec -T postgres psql -U postgres -d shop -Atc "select queue_name, count(*) from messenger_messages group by 1 union all select 'scheduled_due', count(*) from messenger_messages where queue_name = 'scheduled' and available_at < now() and delivered_at is null" 2>/dev/null | tr '\n' ' ')
  echo "$ts $q" >> "$out/queues.txt"
  sleep 15
done
