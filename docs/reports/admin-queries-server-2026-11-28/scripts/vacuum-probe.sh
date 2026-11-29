#!/bin/sh
# The VACUUM experiment of the server acceptance of PERF-7: the cold cut of the sitemap boundaries (M1, the code of the
# branch, load/sitemap-cold-cut.sh), M0 (one row_number() query) and one step of the phrase walk (budget 2 000 000,
# `nurkowania`), each with the block counters of catalog_product and its indexes (pg_statio_user_tables) and the heap
# fetches. Run from the perf-server worktree: sh <this> LABEL OUTDIR
set -eu
label="$1"; out="$2"; mkdir -p "$out"
psql() { docker compose exec -T postgres psql -U postgres -d shop -At "$@"; }
counters() { sleep 2; psql -F ' ' -c "select heap_blks_read, heap_blks_hit, idx_blks_read, idx_blks_hit from pg_statio_user_tables where relname='catalog_product'"; }
# The first line of every measure of a plan: the buffers and the I/O of the root, the heap fetches, the time.
pick() { awk '/Buffers: shared/&&!b{print;b=1} /I\/O Timings: shared/&&!i{print;i=1} /Heap Fetches/&&!h{print;h=1} /Execution Time/{print}'; }
delta() { echo "$1 $2" | awk '{printf "heap read %d hit %d, index read %d hit %d\n", $5-$1, $6-$2, $7-$3, $8-$4}'; }
{
  echo "== $label $(TZ=Europe/Warsaw date +%T)"
  psql -c "select 'visibility '||relallvisible||'/'||relpages from pg_class where relname='catalog_product'" -c "select 'dead '||n_dead_tup from pg_stat_user_tables where relname='catalog_product'"
  a=$(counters); RUNS=1 sh load/sitemap-cold-cut.sh; b=$(counters); echo "M1 blocks: $(delta "$a" "$b")"
  printf 'set track_io_timing=on;\nexplain (analyze, buffers) SELECT id FROM (SELECT id, row_number() OVER (ORDER BY id) AS rn FROM catalog_product) t WHERE rn %% 10000 = 0;\n' | psql | pick | sed 's/^/M0 /'
  printf "set track_io_timing=on;\nexplain (analyze, buffers) SELECT p.id, p.name, p.tax_class, p.updated_at FROM (SELECT w0.id, w0.name FROM catalog_product w0 ORDER BY w0.name ASC, w0.id ASC LIMIT 2000000) w JOIN catalog_product p ON p.id = w.id WHERE w.name ILIKE '%%nurkowania%%' ORDER BY w.name ASC, w.id ASC LIMIT 2;\n" | psql | pick | sed 's/^/walk /'
} 2>&1 | tee -a "$out/vacuum-probe.txt"
