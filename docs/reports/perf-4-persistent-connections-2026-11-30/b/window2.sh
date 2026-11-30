#!/bin/sh
# window2.sh: (1) resilience of classic and persistent; (2) #992: cart writes N=32 for classic, persistent, persistent-redis,
# two repetitions; (3) orders with a doubled Idempotency-Key, persistent and classic, with the consistency check around them;
# (4) memory of the Postgres backends of p4-api.
set -u
S=$(cd "$(dirname "$0")" && pwd); OUT=$S/out/window2.txt; mkdir -p "$S/out"
log() { echo "$(date +%H:%M:%S) $*" | tee -a "$OUT"; }
PGQ() { docker exec perf-server-postgres-1 psql -U postgres -d shop -Atc "$1"; }
for v in classic persistent; do
  "$S/start.sh" $v && log "resilience $v: $("$S/resilience.sh" 2>&1 | tr '\n' ';')"
done
log "failed before: $(PGQ "select count(*) from messenger_messages where queue_name='failed'")"
for v in persistent classic; do
  "$S/start.sh" $v || continue
  "$S/w13.sh" "$S/out/w13-before-$v.tsv"
  MARK=$(date +%s); export MARK
  log "$("$S/run.sh" "$v" order 8 20s 2>&1 | tail -1)"
  log "orders $v: $("$S/w13.sh" "$S/out/w13-after-$v.tsv" | tr '\n' ' ')"
  log "stock $v: $(python3 - "$S/out/w13-before-$v.tsv" "$S/out/w13-after-$v.tsv" <<'PY'
import sys
def rd(p): return {r[0]:tuple(map(int,r[1:])) for r in (l.split('\t') for l in open(p).read().split('\n') if l)}
b,a=rd(sys.argv[1]),rd(sys.argv[2])
drift=sum(1 for k in a if (a[k][1]-a[k][2])!=(b[k][1]-b[k][2]))
bad=sum(1 for k in a if not (0<=a[k][1]<=a[k][0]))
print(f"variants={len(a)} reserved_minus_active_changed={drift} bounds_violated={bad} reserved_delta={sum(a[k][1]-b[k][1] for k in a)}")
PY
)"
done
log "failed after: $(PGQ "select count(*) from messenger_messages where queue_name='failed'")"
"$S/start.sh" persistent && "$S/run.sh" mem-persistent product 32 20s >/dev/null 2>&1
IP=$(docker inspect p4-api --format '{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}')
log "pg backends persistent: $(PGQ "select count(*)||' backends, states '||string_agg(distinct state, ',') from pg_stat_activity where client_addr='$IP'")"
for pid in $(PGQ "select pid from pg_stat_activity where client_addr='$IP'"); do
  docker exec perf-server-postgres-1 sh -c "grep -E '^(Rss|Pss|Private_Dirty)' /proc/$pid/smaps_rollup 2>/dev/null | tr -s ' ' | tr '\n' ' '"; echo
done | tee -a "$OUT"
