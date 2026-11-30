#!/bin/sh
# window1.sh: throughput and latency of the variants classic, persistent, worker on the stack perf-server.
# For each variant: warm-up, then for each kind N=1 (20 s) and N=32 (30 s), three repetitions in rotation of the variants.
set -u
S=$(cd "$(dirname "$0")" && pwd); OUT=$S/out/window1.tsv; mkdir -p "$S/out"
for rep in 1 2; do
  for v in classic persistent worker; do
    "$S/start.sh" $v || { echo "start $v failed" >>"$OUT"; continue; }
    "$S/run.sh" warm-$v product 8 10s >/dev/null 2>&1 || true
    for k in product cart_read cart_write listing; do
      NS="1 32"; [ $k = listing ] && NS="1 16"
      for n in $NS; do
        d=30s; [ $n = 1 ] && d=20s
        line=$("$S/run.sh" "$v-r$rep" $k $n $d 2>&1 | tail -1)
        echo "$(date +%H:%M:%S)	$line	alive=$(docker inspect -f {{.State.Running}} p4-api)" | tee -a "$OUT"; [ "$(docker inspect -f {{.State.Running}} p4-api)" = true ] || "$S/start.sh" $v
      done
    done
    docker exec perf-server-postgres-1 psql -U shop -d shop -Atc "select '$v-r$rep pg_conns_from_p4_api='||count(*) from pg_stat_activity where client_addr=(select inet '$(docker inspect p4-api --format '{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}')')" >>"$OUT" 2>&1
  done
done
