#!/bin/sh
# The experiment of the narrow projection of PERF-7 on the server profile: a prototype table of the columns of the
# product list only (id, name, updated_at, status, primary_category_id, has_images), its trigram GIN, bigram GIN and the
# indexes of the two sorts, in the schema `proto` (dropped by `drop`). Measures the exact page and the bounded count of
# phrases by the GIN candidates of the narrow table, cold (the page cache flushed by reading 9.3 GB of other tables) and
# repeated, against the same statements on catalog_product.
# Usage, from the worktree of the stack: sh <this> build|measure|drop OUTDIR
set -eu
cmd="$1"; out="${2:-.}"
psql() { docker compose exec -T postgres psql -U postgres -d shop -At "$@"; }
flush() { psql -c "select count(*) from pricing_price_history" -c "select count(*) from inventory_stock_movement" > /dev/null; }

case "$cmd" in
build)
  psql <<'SQL'
\timing on
CREATE SCHEMA IF NOT EXISTS proto;
DROP TABLE IF EXISTS proto.product_list;
CREATE TABLE proto.product_list AS
  SELECT p.id, p.name, p.updated_at, p.status, p.primary_category_id, (p.images = '[]'::jsonb) AS without_images
  FROM catalog_product p;
ALTER TABLE proto.product_list ADD PRIMARY KEY (id);
CREATE INDEX product_list_name_trgm ON proto.product_list USING gin (name gin_trgm_ops);
CREATE INDEX product_list_name_bigrams ON proto.product_list USING gin (catalog_name_bigrams(name));
CREATE INDEX product_list_name_id ON proto.product_list (name, id);
CREATE INDEX product_list_updated_id ON proto.product_list (updated_at, id);
VACUUM ANALYZE proto.product_list;
SELECT 'size ' || pg_size_pretty(pg_relation_size('proto.product_list')) || ', total ' || pg_size_pretty(pg_total_relation_size('proto.product_list'));
SQL
  ;;
measure)
  for table in catalog_product proto.product_list; do
    for phrase in nurkowania rowerowa termos pro ka er bagażnik zupa; do
      for sort in "name ASC, id ASC" "updated_at DESC, id DESC"; do
        for state in cold repeated; do
          [ "$state" = cold ] && flush
          printf 'set track_io_timing=on;\nbegin;\nSELECT set_config('"'"'enable_seqscan'"'"', '"'"'off'"'"', true), set_config('"'"'enable_indexscan'"'"', '"'"'off'"'"', true), set_config('"'"'enable_indexonlyscan'"'"', '"'"'off'"'"', true);\nexplain (analyze, buffers) WITH m AS MATERIALIZED (SELECT p.id, p.name, p.updated_at FROM %s p WHERE p.name ILIKE %s) SELECT c.id FROM m c ORDER BY c.%s LIMIT 26;\nexplain (analyze, buffers) WITH m AS MATERIALIZED (SELECT 1 FROM %s p WHERE p.name ILIKE %s) SELECT count(*) FROM (SELECT * FROM m LIMIT 10001) bounded;\nrollback;\n' \
            "$table" "'%$phrase%'" "$sort" "$table" "'%$phrase%'" \
            | psql | awk -v t="$table" -v p="$phrase" -v s="$sort" -v st="$state" 'BEGIN { n = 0 }
                /Buffers: shared/ && !b[n] { buf[n]=$0; b[n]=1 }
                /Execution Time/ { gsub(/.*: /, ""); time[n]=$0; n++ }
                END { printf "%s | %s | %s | %s | page %s | count %s | %s\n", t, p, s, st, time[0], time[1], buf[0] }'
        done
      done
    done
  done | tee -a "$out/narrow-projection.txt"
  ;;
drop)
  psql -c "DROP SCHEMA proto CASCADE"
  ;;
*)
  echo "usage: $0 build|measure|drop OUTDIR" >&2; exit 2 ;;
esac
